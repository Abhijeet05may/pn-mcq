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
        <h2><?= e($chapter['name']) ?> &rarr; physicsnavigator.com</h2>
        <p class="hint">Category: <?= e($chapter['category']) ?></p>

        <div id="publish-status" style="margin: 20px 0;">
            <p>Ready to check before publishing.</p>
        </div>

        <div id="publish-warnings" style="margin-bottom: 20px;"></div>

        <div class="form-group">
            <button type="button" class="btn btn-primary" id="btn-check">Run checks</button>
            <button type="button" class="btn btn-success is-hidden" id="btn-publish" disabled>Publish</button>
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

    function formatBytes(bytes, decimals = 2) {
        if (!+bytes) return '0 Bytes';
        const k = 1024;
        const dm = decimals < 0 ? 0 : decimals;
        const sizes = ['Bytes', 'KB', 'MB', 'GB', 'TB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return `${parseFloat((bytes / Math.pow(k, i)).toFixed(dm))} ${sizes[i]}`;
    }

    btnCheck.addEventListener('click', async () => {
        btnCheck.disabled = true;
        btnCheck.textContent = 'Checking...';
        statusDiv.innerHTML = '<p>Running local and live checks...</p>';
        warningsDiv.innerHTML = '';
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

            let html = `
                <table class="table" style="max-width: 400px;">
                    <tr><td>Questions to send</td><td class="num">${data.total}</td></tr>
                    <tr><td>Already on live, skipped</td><td class="num">${data.skipped}</td></tr>
                    <tr><td>New chapter to create</td><td class="num">${data.create_chapter ? 'yes' : 'no'}</td></tr>
                    <tr><td>Images to upload</td><td class="num">${data.images_count} &nbsp;&nbsp; <span class="hint">${formatBytes(data.images_size)}</span></td></tr>
                </table>
            `;

            let warnHtml = '';
            if (data.warnings.hidden > 0) {
                warnHtml += `<div class="notice notice-warn">⚠ ${data.warnings.hidden} question(s) are hidden — they will arrive hidden</div>`;
            }
            if (data.warnings.missing_figure > 0) {
                warnHtml += `<div class="notice notice-warn">⚠ ${data.warnings.missing_figure} question(s) have no figure but mention one</div>`;
            }

            if (data.errors && data.errors.length > 0) {
                warnHtml += `<div class="notice notice-error"><strong>Cannot publish due to errors:</strong><ul>`;
                data.errors.forEach(e => {
                    warnHtml += `<li>${e}</li>`;
                });
                warnHtml += `</ul></div>`;
                btnCheck.textContent = 'Run checks again';
                btnCheck.disabled = false;
            } else {
                postMaxSize = data.post_max_size;
                btnCheck.textContent = 'Checks passed';
                btnPublish.classList.remove('is-hidden');
                btnPublish.disabled = false;
            }

            statusDiv.innerHTML = html;
            warningsDiv.innerHTML = warnHtml;

        } catch (e) {
            statusDiv.innerHTML = `<div class="notice notice-error">Check failed: ${e.message}</div>`;
            btnCheck.textContent = 'Run checks';
            btnCheck.disabled = false;
        }
    });

    btnPublish.addEventListener('click', async () => {
        btnPublish.disabled = true;
        btnCheck.disabled = true;
        
        try {
            // Get all IDs
            const formData = new FormData();
            formData.append('action', 'question_ids');
            formData.append('chapter_id', chapterId);
            formData.append('_csrf', csrf);
            const res = await fetch('publish_api.php', { method: 'POST', body: formData });
            allQuestionIds = await res.json();
            
            if (allQuestionIds.error) throw new Error(allQuestionIds.error);

            // Chunk size
            const CHUNK_SIZE = 25; // Can be reduced dynamically based on postMaxSize if we calculate payload size, but 25 is safe for 8M usually.
            let chunks = [];
            for (let i = 0; i < allQuestionIds.length; i += CHUNK_SIZE) {
                chunks.push(allQuestionIds.slice(i, i + CHUNK_SIZE));
            }

            let totalSuccess = 0;
            let totalSkipped = 0;

            for (let i = 0; i < chunks.length; i++) {
                statusDiv.innerHTML = `<p>Publishing batch ${i+1} of ${chunks.length}...</p>`;
                
                const batchData = new FormData();
                batchData.append('action', 'publish_batch');
                batchData.append('chapter_id', chapterId);
                batchData.append('_csrf', csrf);
                batchData.append('ids', chunks[i].join(','));
                
                const batchRes = await fetch('publish_api.php', { method: 'POST', body: batchData });
                const bData = await batchRes.json();
                
                if (bData.error) {
                    throw new Error(`Batch ${i+1} failed: ` + bData.error);
                }
                
                totalSuccess += bData.success_count || 0;
                totalSkipped += bData.skipped_count || 0;
                
                if (bData.errors && Object.keys(bData.errors).length > 0) {
                    let errs = [];
                    for(let k in bData.errors) errs.push(bData.errors[k]);
                    throw new Error(`Batch ${i+1} had errors: ` + errs.join('; '));
                }
            }

            statusDiv.innerHTML = `<p>Verifying with server...</p>`;
            const vData = new FormData();
            vData.append('action', 'verify');
            vData.append('chapter_id', chapterId);
            vData.append('_csrf', csrf);
            const vRes = await fetch('publish_api.php', { method: 'POST', body: vData });
            const verifyData = await vRes.json();
            
            if (verifyData.error) throw new Error(verifyData.error);

            statusDiv.innerHTML = `<p><strong>Publish complete!</strong><br>${totalSuccess} published, ${totalSkipped} skipped, 0 failed.</p>`;

        } catch (e) {
            statusDiv.innerHTML += `<div class="notice notice-error">${e.message}</div>`;
            btnPublish.disabled = false;
        }
    });

});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
