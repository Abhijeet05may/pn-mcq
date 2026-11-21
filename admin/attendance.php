<?php
/**
 * Attendance for the admin (lib/Attendance.php, Phase 3): teachers'
 * punches with their place (away from the branch and without a location
 * stand out), corrections teachers asked for, teaching hours by month
 * (and as a sheet), and students' attendance by batch. An admin kept to
 * some branches sees their staff and batches only.
 *
 * Since 1.38.0 each class's start and end punch shows with the day's, the
 * hours count real class minutes where a class was punched, and the admin
 * sets how many minutes make a class late or early (decision F39).
 *
 * Since 1.40.0 the Teacher report tab shows one teacher's month in one place
 * (lib/TeacherReport.php), the same page the teacher sees as My report;
 * only teachers this admin may see can be chosen.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('attendance');

$me = Auth::user();
$tabs = ['punches' => 'Punches', 'requests' => 'Corrections', 'hours' => 'Teaching hours', 'teacher' => 'Teacher report', 'students' => 'Students'];
$tab = (string)($_GET['tab'] ?? 'punches');
if (!isset($tabs[$tab])) {
    $tab = 'punches';
}
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'slack') {
    csrf_check();
    try {
        Attendance::setSlack($me, (int)($_POST['late'] ?? -1), (int)($_POST['early'] ?? -1));
        flash('Saved.');
        redirect('admin/attendance.php?tab=punches');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        $approve = ($_POST['decision'] ?? '') === 'approve';
        Attendance::decide($me, (int)($_POST['id'] ?? 0), $approve, (string)($_POST['note'] ?? ''));
        flash($approve ? 'Approved and applied.' : 'Refused. The teacher sees why.');
        redirect('admin/attendance.php?tab=requests');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
        $tab = 'requests';
    }
}

$month = (string)($_GET['month'] ?? date('Y-m'));
[$mFrom, $mTo] = Attendance::monthRange($month);
$month = substr($mFrom, 0, 7);

if ($tab === 'hours' && isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="teaching-hours-' . $month . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Teacher', 'Classes taught', 'Teaching minutes', 'Taught without a class punch', 'Classes started late', 'Classes ended early',
        'Days punched in', 'Minutes at work', 'Punches away or without location', 'Days on leave']);
    $safe = static fn(string $v): string => preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v;
    foreach (Attendance::hoursAll($month) as $r) {
        fputcsv($out, [$safe($r['name']), $r['classes'], $r['class_minutes'], $r['no_punch'], $r['late'], $r['early'], $r['days'], $r['work_minutes'], $r['flags'], $r['leave_days']]);
    }
    fclose($out);
    exit;
}

$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? (string)$_GET['from'] : date('Y-m-d', strtotime('-6 days'));
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? (string)$_GET['to'] : date('Y-m-d');
$staffId = (int)($_GET['staff'] ?? 0);
$flagged = !empty($_GET['flagged']);
$batches = Db::all('SELECT b.id, b.name FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
$batchId = (int)($_GET['batch'] ?? ($batches[0]['id'] ?? 0));
if ($batchId && !in_array($batchId, array_map('intval', array_column($batches, 'id')), true)) {
    $batchId = (int)($batches[0]['id'] ?? 0);
}

$pageTitle = 'Attendance';
$area      = AREA_ADMIN;
$navKey    = 'attendance';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<nav aria-label="Attendance" style="display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 14px;">
    <?php foreach ($tabs as $k => $label):
        $n = $k === 'requests' ? Attendance::pendingCount() : 0; ?>
        <a class="btn btn-sm<?= $k === $tab ? ' btn-primary' : '' ?>" href="<?= e(url('admin/attendance.php?tab=' . $k)) ?>"<?= $k === $tab ? ' aria-current="page"' : '' ?>><?= e($label) ?><?= $n ? ' (' . $n . ')' : '' ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($tab === 'punches'): $rows = Attendance::punchesForAdmin($from, $to, $staffId, $flagged); ?>
    <form method="get" action="attendance.php" class="panel"><div class="panel-body">
        <input type="hidden" name="tab" value="punches">
        <div class="field-row" style="align-items: flex-end;">
            <div class="form-group"><label class="form-label" for="f-from">From</label><input type="date" id="f-from" name="from" class="form-control" value="<?= e($from) ?>"></div>
            <div class="form-group"><label class="form-label" for="f-to">To</label><input type="date" id="f-to" name="to" class="form-control" value="<?= e($to) ?>"></div>
            <div class="form-group"><label class="form-label" for="f-staff">Teacher</label>
                <select id="f-staff" name="staff" class="form-control"><option value="0">Everyone</option>
                    <?php foreach (Attendance::teachers() as $t): ?><option value="<?= (int)$t['id'] ?>" <?= $staffId === (int)$t['id'] ? 'selected' : '' ?>><?= e((string)$t['display_name']) ?></option><?php endforeach; ?>
                </select></div>
            <div class="form-group"><label class="check-inline"><input type="checkbox" name="flagged" value="1" <?= $flagged ? 'checked' : '' ?>> <span>Only away or without location</span></label></div>
            <div class="form-group"><button type="submit" class="btn">Show</button></div>
        </div>
    </div></form>
    <div class="panel">
        <div class="panel-head">Punches</div>
        <?php if (!$rows): ?>
            <div class="panel-body"><span class="cell-sub">None in these days.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>When</th><th>Teacher</th><th>Punch</th><th>Place</th><th>Note</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $p): $flag = in_array($p['place'], ['outside', 'no_location'], true); ?>
                        <tr>
                            <td><?= e(fmt_datetime((string)$p['punched_at'])) ?></td>
                            <td><?= e((string)$p['staff_name']) ?></td>
                            <td><?php if (!empty($p['session_id'])):
                                    $late = $p['kind'] === 'in' && $p['class_date'] && Attendance::isLate((string)$p['class_date'], (string)$p['class_starts'], (string)$p['punched_at']);
                                    $early = $p['kind'] === 'out' && $p['class_date'] && Attendance::isEarly((string)$p['class_date'], (string)$p['class_ends'], (string)$p['punched_at']); ?>
                                    <?= $p['kind'] === 'in' ? 'Class start' : 'Class end' ?><?= $late ? ' <span class="pill pill-warn">Late</span>' : '' ?><?= $early ? ' <span class="pill pill-warn">Early</span>' : '' ?>
                                    <span class="cell-sub" style="display: block;"><?= e((string)$p['class_batch']) ?><?= $p['class_starts'] ? ', ' . e(Timetable::time(substr((string)$p['class_starts'], 0, 5)) . ' – ' . Timetable::time(substr((string)$p['class_ends'], 0, 5))) : '' ?></span>
                                <?php else: ?><?= $p['kind'] === 'in' ? 'In' : 'Out' ?><?php endif; ?></td>
                            <td><span class="pill<?= $flag ? ' pill-warn' : ($p['place'] === 'inside' ? ' pill-ok' : '') ?>"><?= e(Attendance::PLACES[$p['place']] ?? '') ?></span>
                                <span class="cell-sub" style="display: block;"><?= e(implode(' · ', array_filter([(string)($p['branch_name'] ?? ''),
                                    $p['distance_m'] !== null ? number_format((int)$p['distance_m']) . ' m away' : '',
                                    $p['accuracy_m'] !== null ? '±' . (int)$p['accuracy_m'] . ' m' : '']))) ?></span>
                                <?php if ($p['latitude'] !== null): ?><a class="cell-sub" href="<?= e('https://www.openstreetmap.org/?mlat=' . (float)$p['latitude'] . '&mlon=' . (float)$p['longitude'] . '#map=17/' . (float)$p['latitude'] . '/' . (float)$p['longitude']) ?>" target="_blank" rel="noopener noreferrer">Map</a><?php endif; ?></td>
                            <td class="cell-sub"><?= e((string)$p['note']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <?php if (Attendance::classReady()): ?>
    <form method="post" action="attendance.php?tab=punches" class="panel"><div class="panel-body">
        <?= csrf_field() ?><input type="hidden" name="action" value="slack">
        <div class="field-row" style="align-items: flex-end;">
            <div class="form-group"><label class="form-label" for="sl-late">A class started late after (minutes)</label>
                <input type="number" id="sl-late" name="late" class="form-control" min="0" max="<?= Attendance::SLACK_MAX ?>" value="<?= Attendance::lateMinutes() ?>"></div>
            <div class="form-group"><label class="form-label" for="sl-early">A class ended early before its end by (minutes)</label>
                <input type="number" id="sl-early" name="early" class="form-control" min="0" max="<?= Attendance::SLACK_MAX ?>" value="<?= Attendance::earlyMinutes() ?>"></div>
            <div class="form-group"><button type="submit" class="btn">Save</button></div>
        </div>
        <span class="cell-sub">Teachers start and end each class on their punch page. These minutes only mark a class late or early; nothing is refused.</span>
    </div></form>
    <?php endif; ?>

<?php elseif ($tab === 'requests'): $rows = Attendance::requests(''); ?>
    <div class="panel">
        <div class="panel-head">Corrections teachers asked for</div>
        <?php if (!$rows): ?>
            <div class="panel-body"><span class="cell-sub">None yet.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Asked</th><th>Teacher</th><th>Change</th><th>Why</th><th>Answer</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td><?= e(fmt_datetime((string)$r['created_at'])) ?></td>
                            <td><?= e((string)$r['staff_name']) ?></td>
                            <td><?php if ($r['kind'] === 'punch' && $r['session_id'] !== null): ?>
                                    Class <?= $r['punch_kind'] === 'in' ? 'start' : 'end' ?> at <?= e(fmt_datetime((string)$r['punch_at'])) ?>
                                    <span class="cell-sub" style="display: block;"><?= e((string)$r['batch_name']) ?>, <?= e(date('j M', (int)strtotime((string)$r['class_date']))) ?> <?= e(Timetable::time(substr((string)$r['starts_at'], 0, 5))) ?></span>
                                <?php elseif ($r['kind'] === 'punch'): ?>
                                    Punch <?= $r['punch_kind'] === 'in' ? 'in' : 'out' ?> at <?= e(fmt_datetime((string)$r['punch_at'])) ?>
                                <?php else: ?>
                                    <?= e((string)$r['student_name']) ?> <span class="cell-sub"><?= e((string)$r['roll_no']) ?></span>:
                                    <?= e(Attendance::STATUS[$r['new_status']] ?? '') ?>
                                    <span class="cell-sub" style="display: block;"><?= e((string)$r['batch_name']) ?>, <?= e(date('j M', (int)strtotime((string)$r['class_date']))) ?></span>
                                <?php endif; ?></td>
                            <td><?= e((string)$r['reason']) ?></td>
                            <td>
                                <?php if ($r['status'] === 'pending'): ?>
                                    <form method="post" action="attendance.php?tab=requests" style="display: flex; gap: 6px; flex-wrap: wrap;">
                                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                        <input type="text" name="note" class="form-control" maxlength="255" placeholder="Word for the teacher" style="max-width: 200px;" aria-label="Word for the teacher">
                                        <button type="submit" name="decision" value="approve" class="btn btn-sm btn-primary">Approve</button>
                                        <button type="submit" name="decision" value="reject" class="btn btn-sm btn-danger">Refuse</button>
                                    </form>
                                <?php else: ?>
                                    <span class="pill <?= $r['status'] === 'approved' ? 'pill-ok' : 'pill-danger' ?>"><?= $r['status'] === 'approved' ? 'Approved' : 'Refused' ?></span>
                                    <span class="cell-sub" style="display: block;"><?= e(implode(' · ', array_filter([(string)($r['decided_by'] ?? ''), (string)($r['decision_note'] ?? '')]))) ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'hours'): $rows = Attendance::hoursAll($month); ?>
    <div class="panel">
        <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
            <span>Teaching hours, <?= e(date('F Y', (int)strtotime($mFrom))) ?></span>
            <span style="display: flex; gap: 6px;">
                <a class="btn btn-sm" href="<?= e(url('admin/attendance.php?tab=hours&month=' . date('Y-m', strtotime($mFrom . ' -1 month')))) ?>">← Earlier</a>
                <?php if ($month < date('Y-m')): ?><a class="btn btn-sm" href="<?= e(url('admin/attendance.php?tab=hours&month=' . date('Y-m', strtotime($mFrom . ' +1 month')))) ?>">Later →</a><?php endif; ?>
                <a class="btn btn-sm" href="<?= e(url('admin/attendance.php?tab=hours&csv=1&month=' . $month)) ?>">Download sheet</a>
            </span>
        </div>
        <?php if (!$rows): ?>
            <div class="panel-body"><span class="cell-sub">No teachers yet.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Teacher</th><th>Classes taught</th><th>Teaching hours</th><th>Late / early</th><th>Days punched in</th><th>Time at work</th><th>Leave</th><th>Flags</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td class="cell-main"><a href="<?= e(url('admin/attendance.php?tab=punches&staff=' . $r['id'] . '&from=' . $mFrom . '&to=' . min($mTo, date('Y-m-d')))) ?>"><?= e($r['name']) ?></a></td>
                            <td><?= $r['classes'] ?></td>
                            <td><?= e(Attendance::duration($r['class_minutes'])) ?><?php if ($r['no_punch']): ?><span class="cell-sub" style="display: block;"><?= $r['no_punch'] ?> without a class punch</span><?php endif; ?></td>
                            <td><?= $r['late'] || $r['early'] ? '<span class="pill pill-warn">' . $r['late'] . ' / ' . $r['early'] . '</span>' : '<span class="cell-sub">0 / 0</span>' ?></td>
                            <td><?= $r['days'] ?></td>
                            <td><?= e(Attendance::duration($r['work_minutes'])) ?></td>
                            <td><?= $r['leave_days'] ? e(rtrim(rtrim(number_format($r['leave_days'], 1), '0'), '.')) . ' d' : '<span class="cell-sub">0</span>' ?></td>
                            <td><?= $r['flags'] ? '<span class="pill pill-warn">' . $r['flags'] . '</span>' : '<span class="cell-sub">0</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'teacher'):
    require_once __DIR__ . '/../includes/teacher_report_view.php';
    $mine = Attendance::teachers();
    $pick = (int)($_GET['staff'] ?? ($mine[0]['id'] ?? 0));
    if (!in_array($pick, array_map('intval', array_column($mine, 'id')), true)) {
        $pick = (int)($mine[0]['id'] ?? 0);
    } ?>
    <form method="get" action="attendance.php" class="panel"><div class="panel-body">
        <input type="hidden" name="tab" value="teacher">
        <div class="field-row" style="align-items: flex-end;">
            <div class="form-group"><label class="form-label" for="tr-staff">Teacher</label>
                <select id="tr-staff" name="staff" class="form-control">
                    <?php foreach ($mine as $t): ?><option value="<?= (int)$t['id'] ?>" <?= $pick === (int)$t['id'] ? 'selected' : '' ?>><?= e((string)$t['display_name']) ?></option><?php endforeach; ?>
                </select></div>
            <div class="form-group"><label class="form-label" for="tr-month">Month</label><input type="month" id="tr-month" name="month" class="form-control" value="<?= e($month) ?>" max="<?= e(date('Y-m')) ?>"></div>
            <div class="form-group"><button type="submit" class="btn">Show</button></div>
        </div>
    </div></form>
    <?php if (!$pick): ?>
        <div class="panel"><div class="panel-body"><span class="cell-sub">No teachers yet.</span></div></div>
    <?php else: teacher_report_view(TeacherReport::month($pick, $month)); endif; ?>

<?php else: $rows = $batchId ? Attendance::batchSummary($batchId, $from, $to) : []; ?>
    <form method="get" action="attendance.php" class="panel"><div class="panel-body">
        <input type="hidden" name="tab" value="students">
        <div class="field-row" style="align-items: flex-end;">
            <div class="form-group"><label class="form-label" for="s-batch">Batch</label>
                <select id="s-batch" name="batch" class="form-control">
                    <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $batchId === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                </select></div>
            <div class="form-group"><label class="form-label" for="s-from">From</label><input type="date" id="s-from" name="from" class="form-control" value="<?= e($from) ?>"></div>
            <div class="form-group"><label class="form-label" for="s-to">To</label><input type="date" id="s-to" name="to" class="form-control" value="<?= e($to) ?>"></div>
            <div class="form-group"><button type="submit" class="btn">Show</button></div>
        </div>
    </div></form>
    <div class="panel">
        <div class="panel-head">Students' attendance</div>
        <?php if (!$rows): ?>
            <div class="panel-body"><span class="cell-sub">No students, or no batch yet.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Student</th><th>Classes marked</th><th>Attended</th><th>Absent</th><th>Share</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td class="cell-main"><?= e((string)$r['name']) ?><span class="cell-sub" style="display: block;"><?= e((string)$r['roll_no']) ?></span></td>
                            <td><?= (int)$r['marked'] ?></td>
                            <td><?= (int)$r['attended'] ?></td>
                            <td><?= (int)$r['absent'] ?></td>
                            <td><?= $r['pct'] === null ? '<span class="cell-sub">—</span>' : '<span class="pill' . ($r['pct'] < 75 ? ' pill-warn' : ' pill-ok') . '">' . $r['pct'] . '%</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="panel-body"><span class="cell-sub">Present and late count as attended; excused classes are left out. Under 75% is marked.</span></div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
