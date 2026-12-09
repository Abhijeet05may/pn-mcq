<?php
/**
 * The teacher's punch in and out (lib/Attendance.php, Phase 3, decision
 * F24). The phone is asked for its location once, at the press
 * (assets/js/punch.js); a punch without one is still kept, as "No
 * location", for the admin to see. A forgotten punch is asked for here
 * and added only when the admin approves it.
 *
 * Today's classes are punched here too (migration 066, decision F38):
 * "Start class" and "End class", taken the same way, by whoever runs the
 * class. Late and early are worked out against the class's own times.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('attendance');

$me = Auth::user();
$tid = (int)$me['id'];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    // A punch pressed on the dashboard goes back there, a refusal with it.
    $home = ($_POST['back'] ?? '') === 'home' && in_array($action, ['punch', 'class'], true);
    $back = $home ? 'teacher/index.php' : 'teacher/punch.php';
    try {
        if ($action === 'punch') {
            $lat = is_numeric($_POST['lat'] ?? null) ? (float)$_POST['lat'] : null;
            $lng = is_numeric($_POST['lng'] ?? null) ? (float)$_POST['lng'] : null;
            $acc = is_numeric($_POST['acc'] ?? null) ? (int)$_POST['acc'] : null;
            $why = trim((string)($_POST['geo_error'] ?? ''));
            $note = trim((string)($_POST['note'] ?? ''));
            if ($lat === null && $why === '') {
                $why = 'Location not sent';
            }
            $row = Attendance::punch($me, (string)($_POST['kind'] ?? ''), $lat, $lng, $acc,
                implode(' · ', array_filter([$lat === null ? mb_substr($why, 0, 80) : '', $note])));
            $word = $row['kind'] === 'in' ? 'Punched in' : 'Punched out';
            flash($word . ' at ' . date('g:i a', strtotime($row['punched_at'])) . match ($row['place']) {
                'inside' => ', at the branch.',
                'outside' => ', away from the branch. The admin will see where you were.',
                'no_location' => ', without a location. The admin will see that.',
                default => '.',
            });
            redirect($back);
        }
        if ($action === 'class') {
            $lat = is_numeric($_POST['lat'] ?? null) ? (float)$_POST['lat'] : null;
            $lng = is_numeric($_POST['lng'] ?? null) ? (float)$_POST['lng'] : null;
            $acc = is_numeric($_POST['acc'] ?? null) ? (int)$_POST['acc'] : null;
            $why = trim((string)($_POST['geo_error'] ?? ''));
            if ($lat === null && $why === '') {
                $why = 'Location not sent';
            }
            $row = Attendance::classPunch($me, (string)($_POST['key'] ?? ''), (string)($_POST['kind'] ?? ''), $lat, $lng, $acc, $lat === null ? mb_substr($why, 0, 80) : '');
            flash(($row['kind'] === 'in' ? 'Class started' : 'Class ended') . ' at ' . date('g:i a', strtotime($row['punched_at']))
                . ($row['late'] ? ', late.' : ($row['early'] ? ', before its time.' : '.'))
                . match ($row['place']) {
                    'outside' => ' Away from the branch: the admin will see where you were.',
                    'no_location' => ' Without a location: the admin will see that.',
                    default => '',
                });
            redirect($back . ($home ? '#today' : ''));
        }
        if ($action === 'ask_class') {
            Attendance::askClassPunch($me, (string)($_POST['key'] ?? ''), (string)($_POST['punch_kind'] ?? ''), (string)($_POST['punch_time'] ?? ''), (string)($_POST['reason'] ?? ''));
            flash('Sent to the admin. It is added when they approve it.');
            redirect('teacher/punch.php');
        }
        if ($action === 'ask') {
            Attendance::askPunch($me, (string)($_POST['punch_kind'] ?? ''), (string)($_POST['punch_at'] ?? ''), (string)($_POST['reason'] ?? ''));
            flash('Sent to the admin. It is added when they approve it.');
            redirect('teacher/punch.php');
        }
    } catch (InvalidArgumentException $e) {
        if ($home) {
            flash($e->getMessage(), 'error');
            redirect($back);
        }
        $errors[] = $e->getMessage();
    }
}

$last = Attendance::lastToday($tid);
$in = $last && $last['kind'] === 'in';
$recent = Attendance::punches($tid, date('Y-m-d', strtotime('-13 days')), date('Y-m-d'));
$requests = array_filter(Attendance::requestsOf($tid), static fn($r) => $r['kind'] === 'punch');
// A punch for each class needs the timetable and migration 066.
$classPunch = Attendance::classReady() && Features::on('timetable') && Timetable::ready();
$todayClasses = $classPunch ? array_values(array_filter(Timetable::forTeacher($tid, date('Y-m-d'), date('Y-m-d')), static fn($c) => $c['status'] !== 'cancelled')) : [];
$state = $classPunch ? Attendance::classState($tid, array_filter(array_column($todayClasses, 'session_id'))) : [];
$askable = $classPunch ? array_reverse(array_values(array_filter(Timetable::forTeacher($tid, date('Y-m-d', strtotime('-7 days')), date('Y-m-d')),
    static fn($c) => $c['status'] !== 'cancelled' && strtotime($c['date'] . ' ' . $c['starts_at']) <= time()))) : [];

$pageTitle = 'Punch in and out';
$area      = AREA_TEACHER;
$navKey    = 'teacher-punch';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-head">Today, <?= e(date('l j M')) ?></div>
    <div class="panel-body">
        <p style="margin-top: 0;">
            <?php if (!$last): ?>
                You have not punched in today.
            <?php elseif ($in): ?>
                Punched in at <b><?= e(date('g:i a', strtotime((string)$last['punched_at']))) ?></b>.
            <?php else: ?>
                Punched out at <b><?= e(date('g:i a', strtotime((string)$last['punched_at']))) ?></b>.
            <?php endif; ?>
        </p>
        <form method="post" action="punch.php" id="punch-form" data-punch>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="punch">
            <input type="hidden" name="kind" value="">
            <input type="hidden" name="lat" value=""><input type="hidden" name="lng" value=""><input type="hidden" name="acc" value="">
            <input type="hidden" name="geo_error" value="">
            <div class="form-group" style="max-width: 420px;">
                <label class="form-label" for="p-note">Note <span class="cell-sub">optional</span></label>
                <input type="text" id="p-note" name="note" class="form-control" maxlength="150" placeholder="At the school visit, Sector 12">
            </div>
            <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
                <?php if ($in): ?>
                    <button type="submit" name="kind" value="out" class="btn btn-primary">Punch out</button>
                <?php else: ?>
                    <button type="submit" name="kind" value="in" class="btn btn-primary">Punch in</button>
                <?php endif; ?>
                <span id="punch-status" class="cell-sub punch-status" aria-live="polite"></span>
            </div>
        </form>
        <p class="cell-sub" style="margin-bottom: 0; max-width: 70ch;">
            When you press the button, this page asks your phone for its location once, at that moment, to check you were at your branch.
            Nothing is taken at any other time. The admin sees each punch and its place; the location is cleared after
            <?= Privacy::PUNCH_LOCATION_MONTHS ?> months, the time of the punch stays. You may refuse: the punch is then kept as "No location".
        </p>
    </div>
</div>

<?php if ($classPunch): ?>
<div class="panel" id="classes">
    <div class="panel-head">Today's classes</div>
    <?php if (!$todayClasses): ?>
        <div class="panel-body"><span class="cell-sub">No classes for you today.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Time</th><th>Class</th><th>Started</th><th>Ended</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($todayClasses as $c):
                    $st = $c['session_id'] ? ($state[$c['session_id']] ?? []) : [];
                    $kind = empty($st['in']) ? 'in' : (empty($st['out']) ? 'out' : '');
                    $why = $kind !== '' ? Attendance::whyNotClassPunch($tid, $c, $kind) : null; ?>
                    <tr>
                        <td><?= e(Timetable::time($c['starts_at']) . ' – ' . Timetable::time($c['ends_at'])) ?></td>
                        <td class="cell-main"><?= e((string)$c['batch_name']) ?><span class="cell-sub" style="display: block;"><?= e(implode(' · ', array_filter([(string)($c['subject_name'] ?? ''), (string)($c['room'] ?? '')]))) ?></span></td>
                        <td><?php if (!empty($st['in'])): ?><?= e(date('g:i a', strtotime($st['in']))) ?><?= Attendance::isLate($c['date'], $c['starts_at'], $st['in']) ? ' <span class="pill pill-warn">Late</span>' : '' ?><?php else: ?><span class="cell-sub">—</span><?php endif; ?></td>
                        <td><?php if (!empty($st['out'])): ?><?= e(date('g:i a', strtotime($st['out']))) ?><?= Attendance::isEarly($c['date'], $c['ends_at'], $st['out']) ? ' <span class="pill pill-warn">Early</span>' : '' ?><?php else: ?><span class="cell-sub">—</span><?php endif; ?></td>
                        <td class="actions">
                            <?php if ($kind !== '' && $why === null): ?>
                                <form method="post" action="punch.php" class="inline-form" data-punch>
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="class"><input type="hidden" name="key" value="<?= e($c['key']) ?>">
                                    <input type="hidden" name="lat" value=""><input type="hidden" name="lng" value=""><input type="hidden" name="acc" value=""><input type="hidden" name="geo_error" value="">
                                    <button type="submit" name="kind" value="<?= $kind ?>" class="btn btn-sm btn-primary"><?= $kind === 'in' ? 'Start class' : 'End class' ?></button>
                                    <span class="cell-sub punch-status" aria-live="polite"></span>
                                </form>
                            <?php elseif ($kind !== ''): ?>
                                <span class="cell-sub"><?= e($why) ?></span>
                            <?php else: ?>
                                <span class="pill pill-ok">Done</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="panel-body"><span class="cell-sub">A start more than <?= Attendance::lateMinutes() ?> minutes after the class's time is late; an end more than <?= Attendance::earlyMinutes() ?> minutes before it is early. The location is taken at the press, as for your day's punch. Marking the class Taught works with or without these punches.</span></div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="panel">
    <div class="panel-head">Last two weeks</div>
    <?php if (!$recent): ?>
        <div class="panel-body"><span class="cell-sub">No punches yet.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>When</th><th>Punch</th><th>Place</th><th>Note</th></tr></thead>
                <tbody>
                <?php foreach ($recent as $p): $flag = in_array($p['place'], ['outside', 'no_location'], true); ?>
                    <tr>
                        <td><?= e(fmt_datetime((string)$p['punched_at'])) ?></td>
                        <td><?php if (!empty($p['session_id'])): ?><?= $p['kind'] === 'in' ? 'Class start' : 'Class end' ?><span class="cell-sub" style="display: block;"><?= e((string)$p['class_batch']) ?></span><?php else: ?><?= $p['kind'] === 'in' ? 'In' : 'Out' ?><?php endif; ?></td>
                        <td><span class="pill<?= $flag ? ' pill-warn' : ($p['place'] === 'inside' ? ' pill-ok' : '') ?>"><?= e(Attendance::PLACES[$p['place']] ?? '') ?></span>
                            <?php if ($p['branch_name']): ?><span class="cell-sub" style="display: block;"><?= e((string)$p['branch_name']) ?><?= $p['distance_m'] !== null ? ' · ' . (int)$p['distance_m'] . ' m' : '' ?></span><?php endif; ?></td>
                        <td class="cell-sub"><?= e((string)$p['note']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="panel">
    <div class="panel-head">Forgot to punch?</div>
    <div class="panel-body">
        <form method="post" action="punch.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="ask">
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="a-kind">Punch</label>
                    <select id="a-kind" name="punch_kind" class="form-control"><option value="in">In</option><option value="out">Out</option></select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="a-at">When</label>
                    <input type="datetime-local" id="a-at" name="punch_at" class="form-control" required max="<?= e(date('Y-m-d\TH:i')) ?>">
                </div>
                <div class="form-group grow-2">
                    <label class="form-label" for="a-reason">Why</label>
                    <input type="text" id="a-reason" name="reason" class="form-control" maxlength="500" required placeholder="Phone battery was flat when I arrived">
                </div>
            </div>
            <button type="submit" class="btn">Ask the admin</button>
        </form>
        <?php if ($askable): ?>
            <form method="post" action="punch.php" style="margin-top: 14px;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="ask_class">
                <div class="field-row">
                    <div class="form-group grow-2">
                        <label class="form-label" for="c-key">A class's start or end</label>
                        <select id="c-key" name="key" class="form-control">
                            <?php foreach ($askable as $c): ?><option value="<?= e($c['key']) ?>"><?= e(date('D j M', (int)strtotime($c['date'])) . ', ' . Timetable::time($c['starts_at']) . ' · ' . $c['batch_name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="c-kind">Punch</label>
                        <select id="c-kind" name="punch_kind" class="form-control"><option value="in">Start</option><option value="out">End</option></select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="c-time">Time</label>
                        <input type="time" id="c-time" name="punch_time" class="form-control" required>
                    </div>
                    <div class="form-group grow-2">
                        <label class="form-label" for="c-reason">Why</label>
                        <input type="text" id="c-reason" name="reason" class="form-control" maxlength="500" required placeholder="Started on time, the network was down">
                    </div>
                </div>
                <button type="submit" class="btn">Ask the admin</button>
            </form>
        <?php endif; ?>
        <?php if ($requests): ?>
            <div class="table-wrap" style="margin-top: 12px;">
                <table class="table">
                    <thead><tr><th>Asked</th><th>Punch</th><th>Why</th><th>Answer</th></tr></thead>
                    <tbody>
                    <?php foreach ($requests as $r): ?>
                        <tr>
                            <td><?= e(fmt_datetime((string)$r['created_at'])) ?></td>
                            <td><?= $r['session_id'] !== null ? ($r['punch_kind'] === 'in' ? 'Class start' : 'Class end') : ($r['punch_kind'] === 'in' ? 'In' : 'Out') ?>, <?= e(fmt_datetime((string)$r['punch_at'])) ?></td>
                            <td><?= e((string)$r['reason']) ?></td>
                            <td><?= match ($r['status']) { 'approved' => '<span class="pill pill-ok">Approved</span>', 'rejected' => '<span class="pill pill-danger">Refused</span>', default => '<span class="pill">Waiting</span>' } ?>
                                <?php if ($r['decision_note']): ?><span class="cell-sub" style="display: block;"><?= e((string)$r['decision_note']) ?></span><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="<?= e(asset_url('assets/js/punch.js')) ?>" defer></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
