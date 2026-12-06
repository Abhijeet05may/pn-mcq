<?php
/**
 * Teachers' uploads waiting for review (decision F26, lib/Notes.php).
 * An admin or an editor opens each file, then approves it (students see
 * it, within its batch and from its time) or sends it back with what to
 * change. Each decision is a line in the staff audit.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('notes');

$me = Auth::user();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    $approve = ($_POST['action'] ?? '') === 'approve';
    try {
        Notes::review($id, $approve, (string)($_POST['note'] ?? ''), $me);
        flash($approve ? 'Approved. Students it is for see it now (or from its time).' : 'Sent back to the teacher with your note.');
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
    }
    redirect('qbank/notes_review.php');
}

$rows = Notes::pending();
$viewable = static fn(array $n): bool => in_array($n['file_ext'], ['pdf', 'jpg', 'png', 'webp'], true);

$pageTitle = 'Uploads to review';
$area      = AREA_QBANK;
$navKey    = 'notes-review';
require __DIR__ . '/../includes/header.php';
?>
<?php if (!$rows): ?>
    <div class="panel"><div class="panel-body"><div class="empty-state"><strong>Nothing waiting</strong>Teachers' uploads show here until someone approves or sends them back.</div></div></div>
<?php endif; ?>

<?php foreach ($rows as $n): ?>
    <div class="panel">
        <div class="panel-head panel-head-split">
            <span><?= e((string)$n['title']) ?> <span class="cell-sub"><?= e(Notes::KINDS[$n['kind']] ?? 'Notes') ?> · <?= e(Notes::typeLabel((string)$n['file_ext'])) ?>, <?= e(Notes::size((float)$n['file_bytes'])) ?></span></span>
            <span class="cell-sub"><?= e((string)($n['uploader'] ?? 'A teacher')) ?> · <?= e(fmt_datetime((string)$n['created_at'])) ?></span>
        </div>
        <div class="panel-body">
            <p class="hint" style="margin-top: 0;">
                <?= e($n['class_name'] . ' › ' . $n['subject_name'] . ' › ' . ($n['chapter_name'] ?? 'whole subject')) ?>
                · For <?= $n['batch_name'] ? e((string)$n['batch_name']) . ' only' : 'everyone who may read notes' ?>
                <?php if (!empty($n['opens_at'])): ?> · from <?= e(fmt_datetime((string)$n['opens_at'])) ?><?php endif; ?>
                · <?= $n['allow_download'] ? 'may be downloaded' : 'view only' ?>
            </p>
            <?php if ($n['description'] !== ''): ?><p style="white-space: pre-wrap;"><?= e((string)$n['description']) ?></p><?php endif; ?>
            <p>
                <a class="btn btn-sm" href="<?= e(url('qbank/note_file.php?id=' . (int)$n['id'] . ($viewable($n) ? '' : '&dl=1'))) ?>" target="_blank" rel="noopener"><?= $viewable($n) ? 'Open the file' : 'Download the file' ?></a>
                <?php if (Notes::hasKey($n)): ?><a class="btn btn-sm" href="<?= e(url('qbank/note_file.php?id=' . (int)$n['id'] . '&key=1')) ?>" target="_blank" rel="noopener">Open the answer key</a><?php endif; ?>
            </p>
            <form method="post" action="notes_review.php" style="display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: flex-end;">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                <div class="form-group" style="flex: 1; min-width: 240px; margin: 0;">
                    <label class="form-label" for="rv-<?= (int)$n['id'] ?>">Note to the teacher <span class="cell-sub">needed to send back</span></label>
                    <input type="text" id="rv-<?= (int)$n['id'] ?>" name="note" class="form-control" maxlength="255" placeholder="Page 3 has the wrong answer to Q.7">
                </div>
                <button type="submit" name="action" value="approve" class="btn btn-primary">Approve</button>
                <button type="submit" name="action" value="reject" class="btn">Send back</button>
            </form>
        </div>
    </div>
<?php endforeach; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
