<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);

$id = (int)($_GET['id'] ?? 0);
$chapter = Chapter::find($id);

if (!$chapter) {
    flash('Chapter not found.', 'error');
    redirect('qbank/chapters.php');
}

$pageTitle = 'Publish: ' . $chapter['name'];
$area      = AREA_QBANK;
$navKey    = 'chapters';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
    <div class="panel-body">
        <h2><?= e($chapter['name']) ?> &rarr; <?= e(SYNC_URL ? (string)parse_url(SYNC_URL, PHP_URL_HOST) : 'the live site') ?></h2>
        <p class="hint">Category: <?= e($chapter['category']) ?></p>

        <div id="publish-status" class="publish-status">
            <p>Ready to check before publishing.</p>
        </div>

        <div id="publish-warnings" class="publish-warnings"></div>

        <div class="form-group">
            <button type="button" class="btn btn-primary" id="btn-check">Run checks</button>
            <button type="button" class="btn btn-primary is-hidden" id="btn-publish" disabled>Publish</button>
            <a href="<?= e(url('qbank/chapters.php')) ?>" class="btn">Cancel</a>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const chapterId = <?= $id ?>;
    const csrf = <?= json_encode(csrf_token()) ?>;
    const btnCheck = document.getElementById('btn-check');
    const btnPublish = document.getElementById('btn-publish');
    const statusDiv = document.getElementById('publish-status');
    const warningsDiv = document.getElementById('publish-warnings');
    
    let allQuestionIds = [];
    let postMaxSize = 8388608;
    let maxFileUploads = 20;

    function formatBytes(bytes, decimals = 2) {
        if (!+bytes) return '0 Bytes';
        const k = 1024;
        const dm = decimals < 0 ? 0 : decimals;
        const sizes = ['Bytes', 'KB', 'MB', 'GB', 'TB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return `${parseFloat((bytes / Math.pow(k, i)).toFixed(dm))} ${sizes[i]}`;
    }

    function line(text, kind) {
        const el = document.createElement('div');
        if (kind) el.className = 'notice notice-' + kind;
        el.textContent = text;
        return el;
    }

    btnCheck.addEventListener('click', async () => {
        btnCheck.disabled = true;
        btnCheck.textContent = 'Checking...';
        statusDiv.replaceChildren(line('Running local and live checks...'));
        warningsDiv.replaceChildren();
        btnPublish.classList.add('is-hidden');
        btnPublish.disabled = true;

        try {
            const formData = new FormData();
            formData.append('action', 'checks');
            formData.append('chapter_id', chapterId);
            formData.append('_csrf', csrf);

            const res = await fetch('publish_api.php', {
                method: 'POST',
                body: formData
            });

            const data = await res.json();
            if (data.error) throw new Error(data.error);

            statusDiv.innerHTML = `
                <table class="table table-publish-preview">
                    <tr><td>Questions in this chapter</td><td class="num">${data.total}</td></tr>
                    <tr><td>New, to add on live</td><td class="num">${data.new ?? 0}</td></tr>
                    <tr><td>Changed here, to update on live</td><td class="num">${data.changed ?? 0}</td></tr>
                    <tr><td>Same on live, skipped</td><td class="num">${data.same ?? data.skipped}</td></tr>
                    <tr><td>Same text as another in the chapter, skipped</td><td class="num">${data.duplicate ?? 0}</td></tr>
                    <tr><td>No longer here, to hide on live</td><td class="num">${data.to_hide ?? 0}</td></tr>
                    <tr><td>New chapter to create</td><td class="num">${data.create_chapter ? 'yes' : 'no'}</td></tr>
                    <tr><td>Images in the chapter</td><td class="num">${data.images_count} &nbsp;&nbsp; <span class="hint">${formatBytes(data.images_size)} · only new and changed questions send theirs</span></td></tr>
                </table>
            `;

            if (data.warnings.key_changed && data.warnings.key_changed.length > 0) {
                warningsDiv.appendChild(line(`⚠ ${data.warnings.key_changed.length} question(s) have a different answer key since this chapter was last published: `
                    + data.warnings.key_changed.map(id => '#' + id).join(', ')
                    + `. Future papers will be marked with the new key; papers already submitted keep their marks.`, 'warn'));
            }
            if (data.warnings.hidden > 0) {
                warningsDiv.appendChild(line(`⚠ ${data.warnings.hidden} question(s) are hidden — they will arrive hidden`, 'warn'));
            }
            if (data.warnings.missing_figure > 0) {
                warningsDiv.appendChild(line(`⚠ ${data.warnings.missing_figure} question(s) have no figure but mention one`, 'warn'));
            }

            if (data.errors && data.errors.length > 0) {
                const errBox = document.createElement('div');
                errBox.className = 'notice notice-error';
                const strong = document.createElement('strong');
                strong.textContent = 'Cannot publish due to errors:';
                errBox.appendChild(strong);
                const ul = document.createElement('ul');
                data.errors.forEach(e => {
                    const li = document.createElement('li');
                    li.textContent = e;
                    ul.appendChild(li);
                });
                errBox.appendChild(ul);
                warningsDiv.appendChild(errBox);

                btnCheck.textContent = 'Run checks again';
                btnCheck.disabled = false;
            } else {
                postMaxSize = data.post_max_size;
                maxFileUploads = data.max_file_uploads || 20;
                btnCheck.textContent = 'Checks passed';
                btnPublish.classList.remove('is-hidden');
                btnPublish.disabled = false;
            }

        } catch (e) {
            statusDiv.replaceChildren(line(`Check failed: ${e.message}`, 'error'));
            btnCheck.textContent = 'Run checks';
            btnCheck.disabled = false;
        }
    });

    btnPublish.addEventListener('click', async () => {
        btnPublish.disabled = true;
        btnCheck.disabled = true;

        function post(action, extra) {
            const fd = new FormData();
            fd.append('action', action);
            fd.append('chapter_id', chapterId);
            fd.append('_csrf', csrf);
            for (const k in (extra || {})) fd.append(k, extra[k]);
            return fetch('publish_api.php', { method: 'POST', body: fd }).then(r => r.json());
        }

        try {
            const idsRes = await post('question_ids');
            if (idsRes.error) throw new Error(idsRes.error);

            // Only new and changed questions come back; the rest are on live
            // as they are here. Hiding and verifying still run.
            const ids = idsRes.ids || [];

            const CHUNK = 25;
            const chunks = [];
            for (let i = 0; i < ids.length; i += CHUNK) chunks.push(ids.slice(i, i + CHUNK));

            let saved = 0, updated = 0, skipped = 0, hidden = 0;
            const failed = [];

            for (let i = 0; i < chunks.length; i++) {
                statusDiv.replaceChildren(
                    line('Sending batch ' + (i + 1) + ' of ' + chunks.length + '…')
                );

                const b = await post('publish_batch', { ids: chunks[i].join(','), max_files: maxFileUploads });

                // A transport failure stops everything — the next batch would
                // fail the same way. Questions that failed validation do not:
                // the server kept the ones that worked, and a retry skips them
                // by fingerprint, so carrying on is right.
                if (b.error) throw new Error('Batch ' + (i + 1) + ': ' + b.error);

                saved   += b.saved   || 0;
                updated += b.updated || 0;
                skipped += b.skipped || 0;
                (b.failed || []).forEach(f => failed.push(f));
            }

            statusDiv.replaceChildren(line('Hiding on live what this chapter no longer has…'));
            const h = await post('hide');
            if (h.error) throw new Error('Hiding: ' + h.error);
            hidden = h.hidden || 0;

            statusDiv.replaceChildren(line('Verifying against the live server…'));
            const v = await post('verify');
            if (v.error) throw new Error(v.error);

            const out = document.createElement('div');
            out.appendChild(line(
                (ids.length === 0 && hidden === 0 ? 'Live already matches this chapter. ' : '')
                + saved + ' added, ' + updated + ' updated, ' + hidden + ' hidden, '
                + (idsRes.total - ids.length + skipped) + ' already up to date, ' + failed.length + ' failed.',
                v.ok && failed.length === 0 ? 'success' : 'warn'
            ));

            if (v.missing > 0) {
                let msg = v.missing + ' question(s) did not arrive. Live has ' + v.live_count +
                    ', this chapter has ' + v.local_count + '. Publish again — anything ' +
                    'already there is skipped.';
                if (v.missing_ids && v.missing_ids.length > 0) {
                    msg += ' Missing IDs: ' + v.missing_ids.join(', ');
                }
                out.appendChild(line(msg, 'error'));
            }
            if (v.stale > 0) {
                out.appendChild(line(v.stale + ' question(s) on live are still an older version. Publish again. IDs: '
                    + v.stale_ids.join(', '), 'error'));
            }
            if (v.unlinked > 0) {
                out.appendChild(line(v.unlinked + ' question(s) shown on live in this chapter are not linked to any question here '
                    + '(published before updates existed and edited or deleted here since, or added on live). They were left as they are; '
                    + 'check them on live.', 'warn'));
            }

            if (v.duplicates > 0) {
                out.appendChild(line(
                    v.duplicates + ' question(s) here repeat another in this chapter, so live ' +
                    'holds one copy of each. IDs: ' + v.duplicate_ids.join(', '), 'warn'));
            }

            if (v.missing_figures > 0) {
                out.appendChild(line(
                    v.missing_figures + ' question(s) on live point at a figure that is not ' +
                    'on the server. Check those before letting students see the chapter.', 'error'));
            }

            if (!v.is_visible) {
                out.appendChild(line(
                    'This chapter is hidden on live. A published chapter arrives hidden so ' +
                    'somebody can look at it first — turn it on from Chapters when you are ready.',
                    'warn'));
            }

            failed.forEach(f => out.appendChild(
                line('Question #' + f.position + ': ' + f.reason, 'error')));

            statusDiv.replaceChildren(out);

        } catch (e) {
            statusDiv.appendChild(line(e.message, 'error'));
            btnPublish.disabled = false;
            btnCheck.disabled = false;
        }
    });

});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
