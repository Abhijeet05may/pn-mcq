<?php
/**
 * Attendance for one class (?key= from teacher/classes.php; lib/Attendance.php).
 * Whoever runs the class marks each student of the batch present, absent,
 * late or excused, on its day and Attendance::EDIT_DAYS after. Later, a
 * change goes to the admin as a request. Name and roll number only (F8).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('attendance');

$me = Auth::user();
$tid = (int)$me['id'];
$key = (string)($_GET['key'] ?? $_POST['key'] ?? '');
$c = Timetable::byKey($key);
if (!$c || !Timetable::mayRun($tid, $c)) {
    flash('That class is not one of yours.', 'error');
    redirect('teacher/classes.php');
}
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if (($_POST['action'] ?? '') === 'ask') {
            Attendance::askStudent($me, $key, (int)($_POST['student_id'] ?? 0), (string)($_POST['status'] ?? ''), (string)($_POST['reason'] ?? ''));
            flash('Sent to the admin. The change is made when they approve it.');
        } else {
            $n = Attendance::mark($me, $key, (array)($_POST['mark'] ?? []));
            flash("Attendance saved ($n students).");
        }
        // The class may have a row of its own now: come back to it by that key.
        $c = Timetable::byKey($key) ?? $c;
        redirect('teacher/attendance.php?key=' . rawurlencode($c['session_id'] ? 'session-' . $c['session_id'] : $key));
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$why = Attendance::whyNotMark($tid, $c);
$roster = Attendance::roster($c);
$marked = count(array_filter($roster, static fn($r) => $r['status'] !== null));

$pageTitle = 'Attendance';
$area      = AREA_TEACHER;
$navKey    = 'teacher-classes';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<p><a href="<?= e(url('teacher/classes.php?week=' . Timetable::monday($c['date']))) ?>">← My classes</a></p>

<div class="panel">
    <div class="panel-head"><?= e((string)$c['batch_name']) ?> · <?= e(date('D j M', (int)strtotime($c['date']))) ?>, <?= e(Timetable::time($c['starts_at'])) ?></div>
    <div class="panel-body">
        <p class="cell-sub" style="margin: 0;"><?= e(implode(' · ', array_filter([(string)($c['subject_name'] ?? ''), (string)($c['room'] ?? ''),
            $marked ? $marked . ' of ' . count($roster) . ' marked' : 'Not marked yet']))) ?></p>
        <?php if ($why !== null): ?><div class="notice" style="margin: 10px 0 0;"><?= e($why) ?></div><?php endif; ?>
    </div>
</div>

<?php if (!$roster): ?>
    <div class="panel"><div class="panel-body"><span class="cell-sub">No student is in this batch.</span></div></div>
<?php elseif ($why === null): ?>
    <form method="post" action="attendance.php" class="panel">
        <?= csrf_field() ?>
        <input type="hidden" name="key" value="<?= e($key) ?>">
        <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">
            <span>Students</span>
            <button type="button" class="btn btn-sm" data-all-present>All present</button>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Student</th><?php foreach (Attendance::STATUS as $label): ?><th style="text-align: center;"><?= e($label) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($roster as $r): ?>
                    <tr>
                        <td class="cell-main"><?= e((string)$r['name']) ?><span class="cell-sub" style="display: block;"><?= e((string)$r['roll_no']) ?></span></td>
                        <?php foreach (Attendance::STATUS as $st => $label): ?>
                            <td style="text-align: center;"><input type="radio" name="mark[<?= (int)$r['id'] ?>]" value="<?= $st ?>" aria-label="<?= e($label . ': ' . $r['name']) ?>"
                                <?= ($r['status'] ?? null) === $st ? 'checked' : '' ?>></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="panel-body"><button type="submit" class="btn btn-primary">Save attendance</button></div>
    </form>
    <script>
        // Every student to Present, marks already ticked included: the teacher then changes the few who were not.
        // Nothing is saved until Save attendance.
        document.querySelector('[data-all-present]').addEventListener('click', function () {
            document.querySelectorAll('input[type=radio][value=present]').forEach(function (r) { r.checked = true; });
        });
    </script>
<?php elseif ($c['status'] !== 'cancelled' && $c['date'] <= date('Y-m-d')): ?>
    <div class="panel">
        <div class="panel-head">Students</div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Student</th><th>Marked</th><th>Ask the admin to change it</th></tr></thead>
                <tbody>
                <?php foreach ($roster as $r): ?>
                    <tr>
                        <td class="cell-main"><?= e((string)$r['name']) ?><span class="cell-sub" style="display: block;"><?= e((string)$r['roll_no']) ?></span></td>
                        <td><?= $r['status'] ? e(Attendance::STATUS[$r['status']]) : '<span class="cell-sub">Not marked</span>' ?></td>
                        <td>
                            <form method="post" action="attendance.php" style="display: flex; gap: 6px; flex-wrap: wrap;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="ask"><input type="hidden" name="key" value="<?= e($key) ?>"><input type="hidden" name="student_id" value="<?= (int)$r['id'] ?>">
                                <select name="status" class="form-control" style="max-width: 130px;" aria-label="New mark for <?= e((string)$r['name']) ?>">
                                    <?php foreach (Attendance::STATUS as $st => $label): ?><option value="<?= $st ?>"><?= e($label) ?></option><?php endforeach; ?>
                                </select>
                                <input type="text" name="reason" class="form-control" maxlength="500" required placeholder="Why" style="max-width: 240px;" aria-label="Why, for <?= e((string)$r['name']) ?>">
                                <button type="submit" class="btn btn-sm">Ask</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
