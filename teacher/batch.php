<?php
/**
 * One of the teacher's batches: its students with their tests and average
 * over the last Teacher::DAYS days (lib/Teacher.php). Name and roll number
 * only, never a mobile or an email (F8). With "Put students in their
 * batches" open (decision F5), the teacher adds institute students by roll
 * number and takes students out.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_TEACHER);

$tid = (int)Auth::user()['id'];
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$batch = Batch::find($id);
if (!$batch || !Teacher::hasBatch($tid, $id)) {
    flash('That batch is not one of yours.', 'error');
    redirect('teacher/index.php');
}
$self = 'teacher/batch.php?id=' . $id;
$canAssign = StaffAccess::allows('teach.assign');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    StaffAccess::guard('teach.assign');
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'add_rolls') {
        $r = Teacher::addByRolls($tid, $id, (string)($_POST['rolls'] ?? ''));
        $msg = $r['added'] . ' ' . ($r['added'] === 1 ? 'student' : 'students') . ' added.';
        if ($r['unknown']) {
            $msg .= ' Not found: ' . implode(', ', array_slice($r['unknown'], 0, 20)) . '.';
        }
        if ($r['skipped']) {
            $msg .= ' Not institute students, so not added: ' . implode(', ', array_slice($r['skipped'], 0, 20)) . '.';
        }
        flash($msg, $r['unknown'] || $r['skipped'] ? 'warn' : 'success');
    } elseif ($action === 'remove') {
        $n = Teacher::remove($tid, $id, (array)($_POST['ids'] ?? []));
        flash($n . ' ' . ($n === 1 ? 'student' : 'students') . ' taken out of the batch. Their accounts and results are kept.');
    }
    redirect($self);
}

$students = Teacher::students($tid, $id);
$canReport = StaffAccess::allows('teach.reports');
$subjects = (string)(array_values(array_filter(Batch::ofTeacher($tid), static fn($b) => (int)$b['id'] === $id))[0]['subjects'] ?? '');

$pageTitle = (string)$batch['name'];
$area      = AREA_TEACHER;
$navKey    = 'teacher-home';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .tb-top { display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: center; margin-bottom: var(--space-3); }
    .tb-sub { display: block; font-size: 12px; color: var(--text-muted); }
    .tb-rolls textarea { width: 100%; min-height: 160px; font-family: var(--font-mono); font-size: 13px; }
</style>
<?= pp_assets() ?>

<div class="tb-top">
    <a class="btn btn-sm" href="<?= e(url('teacher/index.php')) ?>">← My batches</a>
    <?php if ($canReport): ?><a class="btn btn-sm" href="<?= e(url('teacher/report.php?id=' . $id)) ?>">Batch report</a><?php endif; ?>
    <span class="cell-sub"><?= e($subjects) ?><?= !empty($batch['session_label']) ? ' · ' . e((string)$batch['session_label']) : '' ?> · <?= count($students) ?> <?= count($students) === 1 ? 'student' : 'students' ?></span>
    <?php if ($canAssign): ?><span style="flex: 1;"></span><a class="btn btn-sm btn-primary" href="batch.php?id=<?= $id ?>&amp;open=rolls#pp-rolls" data-pp="pp-rolls">+ Add students</a><?php endif; ?>
</div>

<div class="panel">
    <?php if (!$students): ?>
        <div class="panel-body"><div class="empty-state"><strong>No students yet</strong><?= $canAssign ? 'Press Add students and give their roll numbers.' : 'The admin puts students in this batch.' ?></div></div>
    <?php else: ?>
        <form method="post" action="batch.php" id="tb-remove" onsubmit="return confirm('Take the ticked students out of this batch? Their accounts and results are kept.');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="remove">
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <?php if ($canAssign): ?><th style="width: 36px;"></th><?php endif; ?>
                            <th>Student</th><th class="num">Tests</th><th class="num">Average</th><th>Last test</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($students as $s): ?>
                        <tr>
                            <?php if ($canAssign): ?><td><input type="checkbox" name="ids[]" value="<?= (int)$s['id'] ?>" aria-label="<?= e('Select ' . $s['name']) ?>"></td><?php endif; ?>
                            <td>
                                <a href="<?= e(url('teacher/student.php?id=' . (int)$s['id'])) ?>"><?= e((string)$s['name']) ?></a>
                                <span class="tb-sub">Roll <?= e((string)$s['roll_no']) ?><?= $s['is_active'] ? '' : ' · account switched off' ?></span>
                            </td>
                            <td class="num"><?= (int)$s['tests'] ?></td>
                            <td class="num"><?= $s['avg_pct'] !== null ? e((string)round((float)$s['avg_pct'], 1)) . '%' : '<span class="cell-sub">—</span>' ?></td>
                            <td><?= $s['last_at'] ? e(date('j M Y', (int)strtotime((string)$s['last_at']))) : '<span class="cell-sub">None in ' . Teacher::DAYS . ' days</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($canAssign): ?>
                <div class="panel-body"><button type="submit" class="btn btn-sm btn-danger">Take ticked students out of the batch</button></div>
            <?php endif; ?>
        </form>
    <?php endif; ?>
</div>
<p class="hint">Tests and averages count finished papers of the last <?= Teacher::DAYS ?> days.</p>

<?php if ($canAssign): ?>
    <?= pp_open('rolls', 'Add institute students by roll number', 'Only institute students; an account a person made themselves is the admin\'s to file.', false, 'wide') ?>
            <form method="post" action="batch.php" class="tb-rolls">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_rolls">
                <input type="hidden" name="id" value="<?= $id ?>">
              <div class="pp-body">
                <div class="form-group">
                <label class="form-label" for="tb-rolls">One per line, or separated by commas</label>
                <textarea id="tb-rolls" name="rolls" class="form-control" placeholder="PN2027001&#10;PN2027002"></textarea>
                </div>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="batch.php?id=<?= $id ?>">Cancel</a><button type="submit" class="btn btn-primary">Add these</button></div>
            </form>
    <?= pp_close() ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
