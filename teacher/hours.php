<?php
/**
 * The teacher's month (lib/Attendance.php): classes they marked taught and
 * their hours, and each day's first punch in to last punch out. Since
 * 1.38.0 each class's own punches: real minutes, late and early.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('attendance');

$tid = (int)Auth::user()['id'];
[$from] = Attendance::monthRange((string)($_GET['month'] ?? ''));
$month = substr($from, 0, 7);
$h = Attendance::hours($tid, $month);
$prev = date('Y-m', strtotime($from . ' -1 month'));
$next = date('Y-m', strtotime($from . ' +1 month'));

$pageTitle = 'My hours';
$area      = AREA_TEACHER;
$navKey    = 'teacher-hours';
require __DIR__ . '/../includes/header.php';
?>
<div class="panel">
    <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
        <span><?= e(date('F Y', (int)strtotime($from))) ?></span>
        <span style="display: flex; gap: 6px;">
            <a class="btn btn-sm" href="<?= e(url('teacher/hours.php?month=' . $prev)) ?>">← Earlier</a>
            <?php if ($month < date('Y-m')): ?><a class="btn btn-sm" href="<?= e(url('teacher/hours.php?month=' . $next)) ?>">Later →</a><?php endif; ?>
        </span>
    </div>
    <div class="panel-body">
        <div class="stat-row" style="display: flex; gap: 24px; flex-wrap: wrap;">
            <div><div class="cell-sub">Classes taught</div><b style="font-size: 22px;"><?= $h['classes'] ?></b></div>
            <div><div class="cell-sub">Teaching hours</div><b style="font-size: 22px;"><?= e(Attendance::duration($h['class_minutes'])) ?></b></div>
            <div><div class="cell-sub">Days punched in</div><b style="font-size: 22px;"><?= count(array_filter($h['days'], static fn($d) => $d['in'] !== null)) ?></b></div>
            <div><div class="cell-sub">Time at work</div><b style="font-size: 22px;"><?= e(Attendance::duration($h['work_minutes'])) ?></b></div>
            <?php if ($h['late'] || $h['early']): ?><div><div class="cell-sub">Started late / ended early</div><b style="font-size: 22px;"><?= $h['late'] ?> / <?= $h['early'] ?></b></div><?php endif; ?>
            <?php if ($h['leave_days']): ?><div><div class="cell-sub">Days on leave</div><b style="font-size: 22px;"><?= e(rtrim(rtrim(number_format($h['leave_days'], 1), '0'), '.')) ?></b></div><?php endif; ?>
        </div>
        <p class="cell-sub" style="margin-bottom: 0;">Teaching hours count the classes you marked Taught on My classes: the time from Start class to End class where you punched both, the timetable's time otherwise<?= $h['no_punch'] ? ' (' . $h['no_punch'] . ' this month)' : '' ?>. Time at work runs from the day's first punch in to its last punch out.</p>
    </div>
</div>

<?php if ($h['log']): ?>
<div class="panel">
    <div class="panel-head">Class by class</div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Day</th><th>Class</th><th>Started</th><th>Ended</th><th>Counted</th></tr></thead>
            <tbody>
            <?php foreach ($h['log'] as $l): ?>
                <tr>
                    <td><?= e(date('D j M', (int)strtotime($l['date']))) ?><span class="cell-sub" style="display: block;"><?= e(Timetable::time($l['starts_at']) . ' – ' . Timetable::time($l['ends_at'])) ?></span></td>
                    <td><?= e($l['batch_name']) ?><?= $l['taught'] ? '' : ' <span class="pill">' . ($l['status'] === 'cancelled' ? 'cancelled' : 'not marked taught') . '</span>' ?></td>
                    <td><?= $l['in'] ? e(date('g:i a', (int)strtotime($l['in']))) . ($l['late'] ? ' <span class="pill pill-warn">Late</span>' : '') : '<span class="cell-sub">—</span>' ?></td>
                    <td><?= $l['out'] ? e(date('g:i a', (int)strtotime($l['out']))) . ($l['early'] ? ' <span class="pill pill-warn">Early</span>' : '') : '<span class="cell-sub">—</span>' ?></td>
                    <td><?= $l['taught'] ? e(Attendance::duration($l['minutes'])) . ($l['punched'] ? '' : ' <span class="cell-sub">timetable</span>') : '<span class="cell-sub">—</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<div class="panel">
    <div class="panel-head">Day by day</div>
    <?php if (!$h['days']): ?>
        <div class="panel-body"><span class="cell-sub">No punches this month.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Day</th><th>In</th><th>Out</th><th>Time</th><th></th></tr></thead>
                <tbody>
                <?php foreach (array_reverse($h['days']) as $d): ?>
                    <tr>
                        <td><?= e(date('D j M', (int)strtotime($d['day']))) ?></td>
                        <td><?= $d['in'] ? e(date('g:i a', (int)strtotime($d['in']))) : '<span class="cell-sub">—</span>' ?></td>
                        <td><?= $d['out'] ? e(date('g:i a', (int)strtotime($d['out']))) : '<span class="cell-sub">—</span>' ?></td>
                        <td><?= $d['minutes'] ? e(Attendance::duration($d['minutes'])) : '<span class="cell-sub">—</span>' ?></td>
                        <td><?php if ($d['flags']): ?><span class="pill pill-warn"><?= $d['flags'] ?> away or no location</span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
