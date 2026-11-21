<?php
/**
 * A teacher's classes week by week (lib/Timetable.php, Phase 2.3): the
 * timetable's classes named for them, and those of their batches with no
 * teacher named. Each is marked taught (chapter and topic), cancelled (a
 * word for the students) or left scheduled, and carries its live class
 * link. An extra class is added here too.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('timetable');

$me = Auth::user();
$tid = (int)$me['id'];
$errors = [];
$monday = Timetable::monday((string)($_GET['week'] ?? $_POST['week'] ?? ''));
$sunday = date('Y-m-d', strtotime($monday . ' +6 days'));
$batches = array_filter(Batch::ofTeacher($tid), static fn($b) => (int)$b['is_active'] === 1);
$extra = ['batch_id' => 0, 'date' => date('Y-m-d'), 'starts_at' => '', 'ends_at' => '', 'subject_id' => 0, 'room' => '', 'live_link' => '', 'note' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'mark') {
            Timetable::mark($me, (string)($_POST['key'] ?? ''), (string)($_POST['status'] ?? ''), [
                'chapter_id' => (int)($_POST['chapter_id'] ?? 0), 'topic' => (string)($_POST['topic'] ?? ''),
                'note' => (string)($_POST['note'] ?? ''), 'live_link' => (string)($_POST['live_link'] ?? ''),
            ]);
            flash('Saved.');
            redirect('teacher/classes.php?week=' . $monday);
        }
        if ($action === 'extra') {
            $extra = array_merge($extra, array_intersect_key($_POST, $extra));
            $id = Timetable::addExtra($me, $extra);
            flash('Extra class added. The batch\'s students see it in their timetable.');
            redirect('teacher/classes.php?week=' . Timetable::monday((string)$extra['date']));
        }
        if ($action === 'zoom') {
            // A Zoom meeting for the class (lib/Zoom.php, migration 057): its link becomes the class's live link.
            try {
                Zoom::forClass($me, (string)($_POST['key'] ?? ''));
                flash('Zoom meeting made. Its link is on the class for the students; it records to the cloud.');
            } catch (RuntimeException $e) {
                flash(error_text($e), 'error');
            }
            redirect('teacher/classes.php?week=' . $monday);
        }
        if ($action === 'remove') {
            Timetable::deleteExtra($tid, (int)($_POST['id'] ?? 0));
            flash('Extra class removed.');
            redirect('teacher/classes.php?week=' . $monday);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$classes = Timetable::forTeacher($tid, $monday, $sunday);
$zoomOn = Zoom::on();
$byDay = [];
foreach ($classes as $c) {
    $byDay[$c['date']][] = $c;
}
// Chapters to pick from, per batch: its course's, in the teacher's subjects.
$chapters = [];
foreach ($classes as $c) {
    $chapters[$c['batch_id']] ??= Timetable::syllabus($c['batch_id'], Teacher::subjects($tid, $c['batch_id']));
}
$mySubjects = Teacher::subjects($tid);
$subjects = Db::all('SELECT id, name FROM subjects ORDER BY name');
if ($mySubjects !== null) {
    $subjects = array_values(array_filter($subjects, static fn($s) => in_array((int)$s['id'], $mySubjects, true)));
}
$today = date('Y-m-d');
// Students' attendance is its own part (migration 050).
$attendance = Features::on('attendance') && Attendance::ready() && StaffAccess::allowsPage('teacher/attendance.php');
$pill =static fn(string $s): string => match ($s) {
    'done' => '<span class="pill pill-ok">Taught</span>',
    'cancelled' => '<span class="pill pill-danger">Cancelled</span>',
    default => '',
};

$pageTitle = 'My classes';
$area      = AREA_TEACHER;
$navKey    = 'teacher-classes';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
        <span>Week of <?= e(date('j M Y', (int)strtotime($monday))) ?></span>
        <span style="display: flex; gap: 6px;">
            <a class="btn btn-sm" href="<?= e(url('teacher/classes.php?week=' . date('Y-m-d', strtotime($monday . ' -7 days')))) ?>">← Earlier</a>
            <a class="btn btn-sm" href="<?= e(url('teacher/classes.php')) ?>">This week</a>
            <a class="btn btn-sm" href="<?= e(url('teacher/classes.php?week=' . date('Y-m-d', strtotime($monday . ' +7 days')))) ?>">Later →</a>
        </span>
    </div>
    <?php if (!$classes): ?>
        <div class="panel-body"><span class="cell-sub">No classes this week. The admin sets each batch's timetable; you can add an extra class below.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Day</th><th>Time</th><th>Class</th><th>What happened</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($byDay as $date => $list): foreach ($list as $i => $c): ?>
                    <tr<?= $date === $today ? ' style="background: var(--accent-soft);"' : '' ?>>
                        <td><?php if ($i === 0): ?><b><?= e(date('D j M', (int)strtotime($date))) ?></b><?= $date === $today ? ' <span class="pill pill-live">today</span>' : '' ?><?php endif; ?></td>
                        <td><?= e(Timetable::time($c['starts_at']) . ' – ' . Timetable::time($c['ends_at'])) ?></td>
                        <td class="cell-main"><?= e((string)$c['batch_name']) ?>
                            <span class="cell-sub" style="display: block;"><?= e(implode(' · ', array_filter([(string)($c['subject_name'] ?? ''), (string)($c['room'] ?? ''), $c['extra'] ? 'Extra class' : '',
                                ($c['cover_id'] ?? null) === $tid ? 'Covering for ' . ($c['teacher_name'] ?? 'a teacher on leave') : '']))) ?></span>
                            <?php if ($c['live_link']): ?><a class="cell-sub" href="<?= e($c['live_link']) ?>" target="_blank" rel="noopener noreferrer">Live class link</a><?php endif; ?>
                        </td>
                        <td><?= $pill($c['status']) ?>
                            <?php if ($c['status'] === 'done'): ?><span class="cell-sub" style="display: block;"><?= e(implode(' · ', array_filter([(string)($c['chapter_name'] ?? ''), (string)($c['topic'] ?? '')]))) ?></span><?php endif; ?>
                            <?php if ($c['note']): ?><span class="cell-sub" style="display: block;"><?= e((string)$c['note']) ?></span><?php endif; ?>
                        </td>
                        <td class="actions">
                            <?php if ($zoomOn && $c['status'] !== 'cancelled' && empty($c['zoom_meeting_id']) && $date >= $today): ?>
                                <form method="post" action="classes.php" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="zoom"><input type="hidden" name="key" value="<?= e($c['key']) ?>">
                                    <button type="submit" class="btn btn-sm">Make a Zoom meeting</button></form>
                            <?php endif; ?>
                            <?php if ($attendance && $c['status'] !== 'cancelled' && $date <= $today): ?>
                                <a class="btn btn-sm<?= $date === $today ? ' btn-primary' : '' ?>" href="<?= e(url('teacher/attendance.php?key=' . rawurlencode($c['key']))) ?>">Attendance</a>
                            <?php endif; ?>
                            <details class="tt-mark">
                                <summary class="btn btn-sm">Mark</summary>
                                <form method="post" action="classes.php" class="tt-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="mark"><input type="hidden" name="key" value="<?= e($c['key']) ?>"><input type="hidden" name="week" value="<?= e($monday) ?>">
                                    <?php if ($chapters[$c['batch_id']]): ?>
                                        <label class="cell-sub">Chapter taught
                                            <select name="chapter_id" class="form-control">
                                                <option value="0">—</option>
                                                <?php foreach ($chapters[$c['batch_id']] as $ch): ?><option value="<?= (int)$ch['id'] ?>" <?= (int)$c['chapter_id'] === (int)$ch['id'] ? 'selected' : '' ?>><?= e((string)$ch['name']) ?></option><?php endforeach; ?>
                                            </select>
                                        </label>
                                    <?php endif; ?>
                                    <label class="cell-sub">Topic <input type="text" name="topic" class="form-control" maxlength="255" value="<?= e((string)$c['topic']) ?>" placeholder="Projectile motion: range and height"></label>
                                    <label class="cell-sub">Word for the students <span>(needed to cancel)</span> <input type="text" name="note" class="form-control" maxlength="500" value="<?= e((string)$c['note']) ?>"></label>
                                    <label class="cell-sub">Live class link <input type="url" name="live_link" class="form-control" maxlength="500" value="<?= e((string)$c['live_link']) ?>" placeholder="https://"></label>
                                    <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                                        <?php if ($date <= $today): ?><button type="submit" name="status" value="done" class="btn btn-sm btn-primary">Taught</button><?php endif; ?>
                                        <button type="submit" name="status" value="cancelled" class="btn btn-sm btn-danger">Cancel class</button>
                                        <button type="submit" name="status" value="scheduled" class="btn btn-sm">Save as scheduled</button>
                                    </div>
                                </form>
                            </details>
                            <?php if ($c['extra'] && $c['status'] !== 'done'): ?>
                                <form method="post" action="classes.php" class="inline-form" onsubmit="return confirm('Remove this extra class?');">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="id" value="<?= (int)$c['session_id'] ?>"><input type="hidden" name="week" value="<?= e($monday) ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Remove</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="panel">
    <div class="panel-head">Add an extra class</div>
    <div class="panel-body">
        <?php if (!$batches): ?>
            <span class="cell-sub">You have no batch yet.</span>
        <?php else: ?>
            <form method="post" action="classes.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="extra">
                <div class="field-row">
                    <div class="form-group">
                        <label class="form-label" for="x-batch">Batch</label>
                        <select id="x-batch" name="batch_id" class="form-control" required>
                            <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$extra['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <?php if (count($subjects) > 1): ?>
                        <div class="form-group">
                            <label class="form-label" for="x-subject">Subject</label>
                            <select id="x-subject" name="subject_id" class="form-control">
                                <option value="0">—</option>
                                <?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$extra['subject_id'] === (int)$s['id'] ? 'selected' : '' ?>><?= e((string)$s['name']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div class="form-group">
                        <label class="form-label" for="x-date">Day</label>
                        <input type="date" id="x-date" name="date" class="form-control" required min="<?= e($today) ?>" value="<?= e((string)$extra['date']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="x-start">From</label>
                        <input type="time" id="x-start" name="starts_at" class="form-control" required value="<?= e((string)$extra['starts_at']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="x-end">To</label>
                        <input type="time" id="x-end" name="ends_at" class="form-control" required value="<?= e((string)$extra['ends_at']) ?>">
                    </div>
                </div>
                <div class="field-row">
                    <div class="form-group">
                        <label class="form-label" for="x-room">Room <span class="cell-sub">optional</span></label>
                        <input type="text" id="x-room" name="room" class="form-control" maxlength="60" value="<?= e((string)$extra['room']) ?>">
                    </div>
                    <div class="form-group grow-2">
                        <label class="form-label" for="x-link">Live class link <span class="cell-sub">optional</span></label>
                        <input type="url" id="x-link" name="live_link" class="form-control" maxlength="500" placeholder="https://" value="<?= e((string)$extra['live_link']) ?>">
                    </div>
                    <div class="form-group grow-2">
                        <label class="form-label" for="x-note">Word for the students <span class="cell-sub">optional</span></label>
                        <input type="text" id="x-note" name="note" class="form-control" maxlength="500" placeholder="Doubt class before the test" value="<?= e((string)$extra['note']) ?>">
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">Add class</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<style>
    .tt-mark { display: inline-block; text-align: left; }
    .tt-mark summary { list-style: none; cursor: pointer; }
    .tt-mark summary::-webkit-details-marker { display: none; }
    .tt-form { display: flex; flex-direction: column; gap: 6px; margin-top: 8px; min-width: 260px; }
</style>

<?php require __DIR__ . '/../includes/footer.php'; ?>
