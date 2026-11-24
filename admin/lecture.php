<?php
/**
 * One recorded lecture for the admin (lib/Lectures.php, migration 081): the
 * player with the admin's name over it, approving or sending back a
 * teacher's lecture, and who of the batch watched how much. Kept to the
 * admin's branches.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/lecture_staff.php';

Auth::require(AREA_ADMIN);
Features::guard('videos');

$me = Auth::user();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$l = Lectures::forAdminOne($id);
if (!$l) {
    flash('That lecture is not one you can open.', 'error');
    redirect('admin/lectures.php');
}
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'approve' || $action === 'reject') {
            Lectures::review($id, $action === 'approve', (string)($_POST['note'] ?? ''), $me);
            flash($action === 'approve' ? 'Approved. The batch\'s students see it under Lectures.' : 'Sent back to the teacher with your note.');
            redirect('admin/lecture.php?id=' . $id);
        }
        if ($action === 'hide' || $action === 'show') {
            Lectures::setShown($id, $action === 'show');
            redirect('admin/lecture.php?id=' . $id);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$pageTitle = (string)$l['title'];
$navKey    = 'lectures';
require __DIR__ . '/../includes/header.php';
?>
<p><a href="<?= e(url('admin/lectures.php')) ?>">&lsaquo; All lectures</a></p>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-head"><?= e((string)$l['title']) ?> <?= lecture_state_pill($l) ?></div>
    <div class="panel-body">
        <p class="cell-sub" style="margin-top: 0;">
            For <?= e((string)($l['batch_name'] ?? 'every institute student')) ?>
            · <?= e(Lectures::PROVIDERS[$l['provider']] ?? $l['provider']) ?>
            <?= $l['chapter_name'] ? ' · ' . e((string)$l['chapter_name']) : '' ?>
            <?= $l['duration_sec'] ? ' · ' . e(Lectures::clock((int)$l['duration_sec'])) . ' long' : '' ?>
            · added <?= e(fmt_datetime((string)$l['created_at'])) ?><?= $l['added_by'] ? ' by ' . e((string)$l['added_by']) . ($l['added_role'] === ROLE_TEACHER ? ' (teacher)' : '') : '' ?>
        </p>
        <?php if ($l['status'] === 'rejected' && $l['review_note']): ?>
            <div class="notice notice-warn">Sent back: <?= e((string)$l['review_note']) ?></div>
        <?php endif; ?>
        <?php if ($l['status'] === 'pending'): ?>
            <div class="lec-review" style="margin-bottom: var(--space-4);">
                <form method="post" action="lecture.php" class="inline-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
                    <input type="hidden" name="action" value="approve"><button type="submit" class="btn btn-primary">Approve</button></form>
                <form method="post" action="lecture.php" class="lec-review" style="flex: 1 1 320px;"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
                    <input type="hidden" name="action" value="reject">
                    <input type="text" name="note" class="form-control" maxlength="500" required minlength="3" placeholder="What should change" aria-label="What should change">
                    <button type="submit" class="btn">Send back</button></form>
            </div>
        <?php elseif (in_array($l['status'], ['published', 'hidden'], true)): ?>
            <form method="post" action="lecture.php" style="margin-bottom: var(--space-4);"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
                <input type="hidden" name="action" value="<?= $l['status'] === 'hidden' ? 'show' : 'hide' ?>"><button type="submit" class="btn btn-sm"><?= $l['status'] === 'hidden' ? 'Show to students' : 'Hide from students' ?></button></form>
        <?php endif; ?>
        <?php lecture_staff_player($l, (string)($me['name'] ?? '')); ?>
    </div>
</div>

<?php if (in_array($l['status'], ['published', 'hidden'], true)) {
    lecture_watchers_table($l, Lectures::watchers($l));
} ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
