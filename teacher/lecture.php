<?php
/**
 * One lecture for a teacher (lib/Lectures.php, migration 081): their own, or
 * a published one of a batch they are on duty in. The player with their name
 * over it, why it was sent back, and who of the batch watched how much (name
 * and roll number only, F8).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/lecture_staff.php';

Auth::require(AREA_TEACHER);
Features::guard('videos');

$me = Auth::user();
$tid = (int)$me['id'];
$l = Lectures::forTeacherOne((int)($_GET['id'] ?? 0), $tid);
if (!$l) {
    flash('That lecture is not one of your batches\'.', 'error');
    redirect('teacher/lectures.php');
}

$pageTitle = (string)$l['title'];
$area      = AREA_TEACHER;
$navKey    = 'teacher-lectures';
require __DIR__ . '/../includes/header.php';
?>
<p><a href="<?= e(url('teacher/lectures.php')) ?>">&lsaquo; All lectures</a></p>

<div class="panel">
    <div class="panel-head"><?= e((string)$l['title']) ?> <?= lecture_state_pill($l) ?></div>
    <div class="panel-body">
        <p class="cell-sub" style="margin-top: 0;">
            <?= e((string)$l['batch_name']) ?> · <?= e(Lectures::PROVIDERS[$l['provider']] ?? $l['provider']) ?>
            <?= $l['chapter_name'] ? ' · ' . e((string)$l['chapter_name']) : '' ?>
            <?= $l['duration_sec'] ? ' · ' . e(Lectures::clock((int)$l['duration_sec'])) . ' long' : '' ?>
        </p>
        <?php if ($l['status'] === 'pending'): ?>
            <div class="notice notice-info">Waiting for an admin to approve it. Students do not see it yet.</div>
        <?php elseif ($l['status'] === 'rejected'): ?>
            <div class="notice notice-warn">Sent back: <?= e((string)$l['review_note']) ?> Delete it and add it again once it is fixed.</div>
        <?php elseif ($l['status'] === 'hidden'): ?>
            <div class="notice notice-info">An admin has hidden it from students.</div>
        <?php endif; ?>
        <?php lecture_staff_player($l, (string)($me['name'] ?? '')); ?>
    </div>
</div>

<?php if (in_array($l['status'], ['published', 'hidden'], true)) {
    lecture_watchers_table($l, Lectures::watchers($l));
} ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
