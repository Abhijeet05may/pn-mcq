<?php
/**
 * One piece of homework: every student of the batch, what each handed in,
 * and the teacher's check (marks and a word, or "do again"). Any teacher of
 * the batch may check. Name and roll number only (decision F8).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('homework');

$me = Auth::user();
$tid = (int)$me['id'];
$hw = Homework::forTeacher($tid, (int)($_GET['id'] ?? $_POST['homework_id'] ?? 0));
if (!$hw) {
    flash('That homework is not in one of your batches.', 'error');
    redirect('teacher/homework.php');
}
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        Homework::check($tid, $hw, (int)($_POST['submission_id'] ?? 0), (string)($_POST['status'] ?? ''),
            (string)($_POST['marks'] ?? ''), (string)($_POST['feedback'] ?? ''));
        flash(($_POST['status'] ?? '') === 'redo' ? 'Sent back to do again.' : 'Checked.');
        redirect('teacher/homework_view.php?id=' . (int)$hw['id'] . '#s' . (int)($_POST['submission_id'] ?? 0));
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$roster = Homework::roster($hw);
$handed = count(array_filter($roster, static fn($r) => $r['id'] !== null));
$file = static fn(int $sid, int $i, bool $dl = false): string => url('teacher/homework_file.php?s=' . $sid . '&i=' . $i . ($dl ? '&dl=1' : ''));

$pageTitle = $hw['title'];
$area      = AREA_TEACHER;
$navKey    = 'teacher-homework';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<p><a href="<?= e(url('teacher/homework.php')) ?>">← Homework</a></p>

<div class="panel">
    <div class="panel-head"><?= e((string)$hw['title']) ?></div>
    <div class="panel-body">
        <p class="cell-sub" style="margin-top: 0;">
            <?= e(implode(' · ', array_filter([(string)$hw['batch_name'], (string)($hw['subject_name'] ?? ''), 'Due ' . fmt_datetime((string)$hw['due_at']),
                $hw['max_marks'] !== null ? 'Out of ' . Homework::num((float)$hw['max_marks']) : '', (int)$hw['is_active'] === 1 ? '' : 'Closed',
                'Set by ' . (string)($hw['teacher_name'] ?? 'staff')]))) ?>
        </p>
        <?php if ($hw['instructions']): ?><p style="white-space: pre-wrap;"><?= e((string)$hw['instructions']) ?></p><?php endif; ?>
        <?php if ($hw['file_name']): ?><p><a href="<?= e(url('teacher/homework_file.php?h=' . (int)$hw['id'])) ?>" target="_blank" rel="noopener">Sheet: <?= e((string)$hw['file_name']) ?></a></p><?php endif; ?>
        <p style="margin-bottom: 0;"><b><?= $handed ?></b> of <?= count($roster) ?> handed in.</p>
    </div>
</div>

<div class="panel">
    <div class="panel-head">Students</div>
    <?php if (!$roster): ?>
        <div class="panel-body"><span class="cell-sub">No student is in this batch.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Student</th><th>Handed in</th><th>Work</th><th>Check</th></tr></thead>
                <tbody>
                <?php foreach ($roster as $r): ?>
                    <tr id="s<?= (int)$r['id'] ?>">
                        <td class="cell-main"><?= e((string)$r['name']) ?><span class="cell-sub" style="display: block;"><?= e((string)$r['roll_no']) ?></span></td>
                        <?php if ($r['id'] === null): ?>
                            <td colspan="3"><span class="cell-sub">Not handed in</span></td>
                        <?php else: ?>
                            <td>
                                <?= e(fmt_datetime((string)$r['submitted_at'])) ?>
                                <?php if ((int)$r['is_late']): ?> <span class="pill pill-warn">late</span><?php endif; ?>
                                <span class="cell-sub" style="display: block;"><?= e(Homework::STATUS[$r['status']] ?? '') ?><?= $r['checked_by'] ? ' · ' . e((string)$r['checked_by']) : '' ?></span>
                            </td>
                            <td style="max-width: 360px;">
                                <?php if ($r['body']): ?><div style="white-space: pre-wrap; margin-bottom: 6px;"><?= e(mb_strimwidth((string)$r['body'], 0, 1200, '…')) ?></div><?php endif; ?>
                                <?php foreach ($r['files'] as $i => $f): ?>
                                    <a href="<?= e($file((int)$r['id'], $i)) ?>" target="_blank" rel="noopener" style="display: block;"><?= e($f['name']) ?></a>
                                <?php endforeach; ?>
                            </td>
                            <td>
                                <form method="post" action="homework_view.php" style="display: flex; flex-direction: column; gap: 6px; min-width: 220px;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="homework_id" value="<?= (int)$hw['id'] ?>">
                                    <input type="hidden" name="submission_id" value="<?= (int)$r['id'] ?>">
                                    <?php if ($hw['max_marks'] !== null): ?>
                                        <label class="cell-sub">Marks out of <?= e(Homework::num((float)$hw['max_marks'])) ?>
                                            <input type="number" name="marks" class="form-control" min="0" max="<?= e(Homework::num((float)$hw['max_marks'])) ?>" step="0.5" value="<?= $r['marks'] !== null ? e(Homework::num((float)$r['marks'])) : '' ?>">
                                        </label>
                                    <?php endif; ?>
                                    <textarea name="feedback" class="form-control" rows="2" maxlength="3000" placeholder="A word for the student"><?= e((string)$r['feedback']) ?></textarea>
                                    <div style="display: flex; gap: 6px;">
                                        <button type="submit" name="status" value="checked" class="btn btn-sm btn-primary">Checked</button>
                                        <button type="submit" name="status" value="redo" class="btn btn-sm">Do again</button>
                                    </div>
                                </form>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
