<?php
/**
 * The topics of a chapter: what the AI question generator can be told
 * to write about. Add them one per line, rename, reorder or delete.
 * "Suggest with AI" only fills the box; Save is what stores them.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/chapter_options.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_QBANK);

$chapterId = (int)($_GET['chapter'] ?? $_POST['chapter'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'suggest') {
        header('Content-Type: application/json');
        @set_time_limit(90);
        try {
            echo json_encode(['ok' => true, 'topics' => Topic::suggest($chapterId)], JSON_UNESCAPED_UNICODE);
        } catch (RuntimeException $e) {
            echo json_encode(['ok' => false, 'error' => error_text($e)], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    try {
        switch ($action) {
            case 'add':
                $n = Topic::addMany($chapterId, preg_split('/\R/u', (string)($_POST['names'] ?? '')));
                flash($n ? $n . ' topic' . ($n === 1 ? '' : 's') . ' added.' : 'Nothing new to add: those topics are already listed.', $n ? 'success' : 'info');
                break;
            case 'rename':
                Topic::rename((int)($_POST['id'] ?? 0), (string)($_POST['name'] ?? ''));
                flash('Topic renamed.', 'success');
                break;
            case 'move':
                Topic::move((int)($_POST['id'] ?? 0), (int)($_POST['sort_order'] ?? 0));
                break;
            case 'delete':
                Topic::delete((int)($_POST['id'] ?? 0));
                flash('Topic deleted.', 'success');
                break;
        }
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
    }
    redirect('qbank/topics.php?chapter=' . $chapterId);
}

$chapters = Db::all(
    'SELECT c.id, c.name, c.category, c.subject_id, s.name AS subject_name, COUNT(t.id) AS topic_count
       FROM chapters c LEFT JOIN topics t ON t.chapter_id = c.id LEFT JOIN subjects s ON s.id = c.subject_id
      GROUP BY c.id, c.name, c.category, c.sort_order, c.subject_id, s.name, s.sort_order
      ORDER BY COALESCE(s.sort_order, 9999), s.name, c.category, c.sort_order, c.name'
);
$chapter = $chapterId ? Chapter::find($chapterId) : null;
$topics = $chapter ? Topic::forChapter($chapterId) : [];
$canSuggest = AiGenerator::enabled();

$pageTitle = 'Topics';
$area      = AREA_QBANK;
$navKey    = 'topics';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>

<form method="get" class="panel">
    <div class="panel-body field-row" style="margin-bottom: 0; align-items: flex-end;">
        <div class="form-group grow-2">
            <label class="form-label" for="t-ch">Chapter</label>
            <select id="t-ch" name="chapter" class="form-control" onchange="this.form.submit()">
                <option value="">Choose a chapter…</option>
                <?php $cat = null; foreach ($chapters as $c): ?>
                    <?php if (chapter_group($c) !== $cat): ?>
                        <?php if ($cat !== null): ?></optgroup><?php endif; $cat = chapter_group($c); ?>
                        <optgroup label="<?= e($cat) ?>">
                    <?php endif; ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $chapterId === (int)$c['id'] ? 'selected' : '' ?>>
                        <?= e($c['name']) ?> (<?= (int)$c['topic_count'] ?> topic<?= (int)$c['topic_count'] === 1 ? '' : 's' ?>)
                    </option>
                <?php endforeach; ?>
                <?php if ($cat !== null): ?></optgroup><?php endif; ?>
            </select>
        </div>
        <noscript><div class="form-group col-auto"><button type="submit" class="btn">Open</button></div></noscript>
    </div>
</form>

<?php if ($chapter): ?>
    <div class="panel">
        <div class="panel-head panel-head-split">
            <span><?= e($chapter['name']) ?> · <?= e($chapter['category']) ?></span>
            <span style="display: flex; gap: var(--space-2); align-items: center;"><span class="pill"><?= count($topics) ?> topic<?= count($topics) === 1 ? '' : 's' ?></span><a class="btn btn-sm btn-primary" href="topics.php?chapter=<?= $chapterId ?>&amp;open=topics#pp-topics" data-pp="pp-topics">+ Add topics</a></span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th class="col-narrow">Order</th><th>Topic</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php if (!$topics): ?>
                    <tr><td colspan="3"><div class="empty-state"><strong>No topics yet</strong>Press Add topics and write them one per line<?= $canSuggest ? ', or let the AI suggest a list' : '' ?>.</div></td></tr>
                <?php endif; ?>
                <?php foreach ($topics as $t): ?>
                    <tr>
                        <td>
                            <form method="post" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="move">
                                <input type="hidden" name="chapter" value="<?= $chapterId ?>">
                                <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                <input type="number" name="sort_order" class="form-control" style="width: 5em;" value="<?= (int)$t['sort_order'] ?>"
                                       aria-label="Order of <?= e($t['name']) ?>" onchange="this.form.submit()">
                            </form>
                        </td>
                        <td>
                            <form method="post" class="inline-form" style="display: flex; gap: var(--space-2);">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="rename">
                                <input type="hidden" name="chapter" value="<?= $chapterId ?>">
                                <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                <input type="text" name="name" class="form-control" maxlength="<?= Topic::MAX_NAME ?>" value="<?= e($t['name']) ?>" aria-label="Topic name" required>
                                <button type="submit" class="btn btn-sm">Rename</button>
                            </form>
                        </td>
                        <td class="actions">
                            <form method="post" class="inline-form" onsubmit="return confirm('Delete this topic? AI drafts written for it are kept.');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="chapter" value="<?= $chapterId ?>">
                                <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?= pp_open('topics', 'Add topics', 'To ' . $chapter['name'] . '. Topics already in the list are skipped.', false, 'wide') ?>
    <form method="post" id="add-form">
        <div class="pp-body">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add">
            <input type="hidden" name="chapter" value="<?= $chapterId ?>">
            <div class="form-group">
                <label class="form-label" for="t-names">One topic per line</label>
                <textarea id="t-names" name="names" class="form-control" rows="10" placeholder="Projectile motion&#10;Relative velocity&#10;Uniform circular motion"></textarea>
            </div>
            <div style="display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: center;">
                <?php if ($canSuggest): ?>
                    <button type="button" class="btn" id="t-suggest">Suggest with AI</button>
                <?php endif; ?>
                <span class="hint" id="t-msg" aria-live="polite"></span>
            </div>
        </div>
        <div class="pp-foot"><a class="btn pp-close" href="topics.php?chapter=<?= $chapterId ?>">Cancel</a><button type="submit" class="btn btn-primary">Save topics</button></div>
    </form>
    <?= pp_close() ?>
<?php endif; ?>

<?php if ($chapter && $canSuggest): ?>
<script>
(function () {
    var btn = document.getElementById('t-suggest');
    var box = document.getElementById('t-names');
    var msg = document.getElementById('t-msg');
    btn.addEventListener('click', function () {
        var fd = new FormData();
        fd.append('_csrf', document.querySelector('#add-form input[name="_csrf"]').value);
        fd.append('action', 'suggest');
        fd.append('chapter', '<?= $chapterId ?>');
        btn.disabled = true;
        msg.textContent = 'Asking the AI…';
        fetch('topics.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { ok: false, error: 'Could not reach the server.' }; })
            .then(function (r) {
                btn.disabled = false;
                if (!r.ok) { msg.textContent = r.error; return; }
                if (!r.topics.length) { msg.textContent = 'The AI had nothing to add to this list.'; return; }
                var current = box.value.trim();
                box.value = (current ? current + '\n' : '') + r.topics.join('\n');
                msg.textContent = r.topics.length + ' suggested. Edit the list, then press Save topics. Nothing is saved until then.';
                box.focus();
            });
    });
})();
</script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
