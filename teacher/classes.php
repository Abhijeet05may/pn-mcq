<?php
/**
 * A teacher's classes week by week (lib/Timetable.php, Phase 2.3): the
 * timetable's classes named for them, and those of their batches with no
 * teacher named. Each is marked taught (chapter and topic), cancelled (a
 * word for the students) or left scheduled, and carries its live class
 * link. An extra class is added here too.
 *
 * A class still to come can be asked to move or to have a substitute
 * (lib/ClassChange.php, migration 066); the admin decides. Today's classes
 * are started and ended on the punch page.
 *
 * After a class its runner leaves notes for the students: a word and photos
 * or PDFs (lib/ClassNotes.php, migration 099), in a window of its own.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_TEACHER);
Features::guard('timetable');

$me = Auth::user();
$tid = (int)$me['id'];
$errors = [];
$monday = Timetable::monday((string)($_GET['week'] ?? $_POST['week'] ?? ''));
$sunday = date('Y-m-d', strtotime($monday . ' +6 days'));
$batches = array_filter(Batch::ofTeacher($tid), static fn($b) => (int)$b['is_active'] === 1);
// The dashboard's "Mark" opens that class's form (?mark=<key>) and saving goes back there.
$markKey = (string)($_GET['mark'] ?? '');
// The dashboard's "Notes" opens that class's notes window (?notes=<key>), and saving goes back there.
$notesKey = (string)($_GET['notes'] ?? '');
$notesHome = isset($_GET['notes']) || ($_POST['back'] ?? '') === 'home';
$notesOn = ClassNotes::mayWrite();
$notesError = null;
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
            // "Mark" on the dashboard's list of today's classes comes back there.
            redirect(($_POST['back'] ?? '') === 'home' ? 'teacher/index.php#today' : 'teacher/classes.php?week=' . $monday);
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
        if ($action === 'ask') {
            ClassChange::ask($me, (string)($_POST['key'] ?? ''), [
                'kind' => (string)($_POST['kind'] ?? ''), 'reason' => (string)($_POST['reason'] ?? ''),
                'new_date' => (string)($_POST['new_date'] ?? ''), 'new_starts_at' => (string)($_POST['new_starts_at'] ?? ''),
                'new_ends_at' => (string)($_POST['new_ends_at'] ?? ''), 'new_room' => (string)($_POST['new_room'] ?? ''),
                'cover_id' => (int)($_POST['cover_id'] ?? 0),
            ]);
            flash('Sent to the admin. You will see the answer here and in your bell.');
            redirect('teacher/classes.php?week=' . $monday . '#requests');
        }
        if ($action === 'withdraw') {
            ClassChange::withdraw($tid, (int)($_POST['id'] ?? 0));
            flash('Request withdrawn.');
            redirect('teacher/classes.php?week=' . $monday . '#requests');
        }
        if ($action === 'notes' || $action === 'notes_delete') {
            StaffAccess::guard('teach.class_notes');
            if (!ClassNotes::on()) {
                throw new InvalidArgumentException('Class notes are switched off.');
            }
            $back = ($_POST['back'] ?? '') === 'home' ? 'teacher/index.php#today' : 'teacher/classes.php?week=' . $monday . '#c-' . (string)($_POST['key'] ?? '');
            try {
                if ($action === 'notes') {
                    ClassNotes::save($me, (string)($_POST['key'] ?? ''), (string)($_POST['body'] ?? ''),
                        array_map('intval', (array)($_POST['keep'] ?? [])), Homework::uploads($_FILES['files'] ?? null));
                    flash('Notes saved. The batch\'s students see them on their Classes page.');
                } else {
                    ClassNotes::delete($me, (string)($_POST['key'] ?? ''));
                    flash('Notes deleted.');
                }
                redirect($back);
            } catch (InvalidArgumentException $e) {
                // The window opens again with the reason inside it.
                $notesError = $e->getMessage();
                $notesKey = (string)($_POST['key'] ?? '');
            }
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
// A refusal for a class whose notes window is not drawn this week (one still
// to come, another week's) is shown at the top, or nobody would see it.
if ($notesError !== null && !array_filter($classes, static fn($c) => $c['key'] === $notesKey && ClassNotes::whyNot($tid, $c) === null)) {
    $errors[] = $notesError;
    $notesError = null;
}
// Opened at a class's notes (?notes=<key>, an old link) that cannot take them
// yet, or any more: say why instead of opening nothing.
if ($notesOn && $notesError === null && $notesKey !== '' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    foreach ($classes as $c) {
        if ($c['key'] === $notesKey && ($why = ClassNotes::whyNot($tid, $c)) !== null) {
            $errors[] = $why;
        }
    }
}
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
// Requests to move a class or have a substitute (migration 066), and the punch for each class.
$asking = ClassChange::ready();
$requests = $asking ? ClassChange::of($tid) : [];
$waiting = [];
foreach ($requests as $r) {
    if ($r['status'] === 'pending') {
        $waiting[(int)$r['session_id']] = true;
    }
}
// Notes already on these classes (migration 099).
$notes = $notesOn ? ClassNotes::forClasses($classes) : [];
$colleagues = $asking ? Db::all("SELECT id, display_name FROM admin_users WHERE role = 'teacher' AND is_active = 1 AND id <> ? ORDER BY display_name", [$tid]) : [];
$punchHere = Attendance::classReady() && Features::on('attendance') && StaffAccess::allowsPage('teacher/punch.php');
// Students' attendance is its own part (migration 050).
$attendance = Features::on('attendance') && Attendance::ready() && StaffAccess::allowsPage('teacher/attendance.php');
$pill = static fn(string $s): string => match ($s) {
    'done' => '<span class="pill pill-ok">Taught</span>',
    'cancelled' => '<span class="pill pill-danger">Cancelled</span>',
    default => '',
};

$pageTitle = 'My classes';
$area      = AREA_TEACHER;
$navKey    = 'teacher-classes';
// The extra class form is a window (1.94.0), open again with what was typed when it came back refused.
$formOpen = $errors && ($_POST['action'] ?? '') === 'extra';
// Each class's Mark and Ask to change forms are windows too (2.9.3), printed after the table.
$windows = [];
// An admin in the teacher panel sets the timetable themselves: the way to it (2.10.5).
$ttLink = Auth::teaching() && Features::on('timetable') && StaffAccess::allowsPage('admin/timetable.php', Auth::realUser()) ? url('admin/timetable.php') : null;
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<div class="panel">
    <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
        <span>Week of <?= e(date('j M Y', (int)strtotime($monday))) ?></span>
        <span style="display: flex; gap: 6px;">
            <a class="btn btn-sm" href="<?= e(url('teacher/classes.php?week=' . date('Y-m-d', strtotime($monday . ' -7 days')))) ?>">← Earlier</a>
            <a class="btn btn-sm" href="<?= e(url('teacher/classes.php')) ?>">This week</a>
            <a class="btn btn-sm" href="<?= e(url('teacher/classes.php?week=' . date('Y-m-d', strtotime($monday . ' +7 days')))) ?>">Later →</a>
            <?php if ($ttLink): ?><a class="btn btn-sm" href="<?= e($ttLink) ?>">Weekly timetable</a><?php endif; ?>
            <?php if ($batches): ?><a class="btn btn-sm btn-primary" href="classes.php?open=extra#pp-extra" data-pp="pp-extra">+ Add an extra class</a><?php endif; ?>
        </span>
    </div>
    <?php if (!$classes): ?>
        <div class="panel-body"><span class="cell-sub">No classes this week. <?php if ($ttLink): ?>Set the weekly classes in the <a href="<?= e($ttLink) ?>">timetable</a> (admin panel)<?php else: ?>The admin sets each batch's timetable<?php endif; ?>; you can add an extra class with the button above.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Day</th><th>Time</th><th>Class</th><th>What happened</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($byDay as $date => $list): foreach ($list as $i => $c): ?>
                    <tr id="c-<?= e($c['key']) ?>"<?= $date === $today ? ' style="background: var(--accent-soft);"' : '' ?>>
                        <td><?php if ($i === 0): ?><b><?= e(date('D j M', (int)strtotime($date))) ?></b><?= $date === $today ? ' <span class="pill pill-live">today</span>' : '' ?><?php endif; ?></td>
                        <td><?= e(Timetable::time($c['starts_at']) . ' – ' . Timetable::time($c['ends_at'])) ?></td>
                        <td class="cell-main"><?= e((string)$c['batch_name']) ?>
                            <span class="cell-sub" style="display: block;"><?= e(implode(' · ', array_filter([(string)($c['subject_name'] ?? ''), (string)($c['room'] ?? ''), $c['extra'] ? 'Extra class' : '',
                                ($c['cover_id'] ?? null) === $tid ? 'Covering for ' . ($c['teacher_name'] ?? 'a teacher on leave') : '']))) ?></span>
                            <?php if ($c['live_link']): ?><a class="cell-sub" href="<?= e($c['live_link']) ?>" target="_blank" rel="noopener noreferrer">Live class link</a><?php endif; ?>
                        </td>
                        <td><?= !empty($c['holiday']) ? '<span class="pill">Holiday</span>' : $pill($c['status']) ?>
                            <?php if ($c['status'] === 'done'): ?><span class="cell-sub" style="display: block;"><?= e(implode(' · ', array_filter([(string)($c['chapter_name'] ?? ''), (string)($c['topic'] ?? '')]))) ?></span><?php endif; ?>
                            <?php if ($c['note']): ?><span class="cell-sub" style="display: block;"><?= e((string)$c['note']) ?></span><?php endif; ?>
                            <?php if ($c['session_id'] && isset($notes[$c['session_id']])): $cn = $notes[$c['session_id']]; ?>
                                <span class="pill pill-ok" style="margin-top: 4px;">Notes<?= $cn['files'] ? ' · ' . count($cn['files']) . ' file' . (count($cn['files']) === 1 ? '' : 's') : '' ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="actions">
                            <?php if ($zoomOn && $c['status'] !== 'cancelled' && empty($c['zoom_meeting_id']) && $date >= $today): ?>
                                <form method="post" action="classes.php" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="zoom"><input type="hidden" name="key" value="<?= e($c['key']) ?>">
                                    <button type="submit" class="btn btn-sm">Make a Zoom meeting</button></form>
                            <?php endif; ?>
                            <?php if ($punchHere && $date === $today && $c['status'] !== 'cancelled'): ?>
                                <a class="btn btn-sm" href="<?= e(url('teacher/punch.php')) ?>#classes">Start / end</a>
                            <?php endif; ?>
                            <?php if ($attendance && $c['status'] !== 'cancelled' && $date <= $today): ?>
                                <a class="btn btn-sm<?= $date === $today ? ' btn-primary' : '' ?>" href="<?= e(url('teacher/attendance.php?key=' . rawurlencode($c['key']))) ?>">Attendance</a>
                            <?php endif; ?>
                            <?php if ($notesOn && ClassNotes::whyNot($tid, $c) === null): ?>
                                <?= pp_button('n-' . $c['key'], $c['session_id'] && isset($notes[$c['session_id']]) ? 'Edit notes' : 'Add notes', 'btn btn-sm') ?>
                                <?php $windows[] = ['notes', $c, $date]; ?>
                            <?php endif; ?>
                            <?php if (empty($c['holiday'])): ?>
                            <?= pp_button('m-' . $c['key'], 'Mark', 'btn btn-sm') ?>
                            <?php // The window is printed after the table (a form inside a table row is drawn badly). ?>
                            <?php $windows[] = ['mark', $c, $date]; ?>
                            <?php endif; ?>
                            <?php if ($asking && $c['status'] === 'scheduled' && strtotime($c['date'] . ' ' . $c['starts_at']) > time()): ?>
                                <?php if ($c['session_id'] && isset($waiting[$c['session_id']])): ?>
                                    <span class="pill">Request waiting</span>
                                <?php else: ?>
                                    <?= pp_button('a-' . $c['key'], 'Ask to change', 'btn btn-sm') ?>
                                    <?php $windows[] = ['ask', $c, $date]; ?>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php // Only the teacher who added an extra class removes it; a class the admin moved here stays. ?>
                            <?php if ($c['extra'] && ($c['created_by'] ?? null) === $tid && $c['status'] !== 'done'): ?>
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

<?php foreach ($windows as [$kind, $c, $date]):
    $when = (string)$c['batch_name'] . ' · ' . date('D j M', (int)strtotime($date)) . ' · '
        . Timetable::time($c['starts_at']) . ' – ' . Timetable::time($c['ends_at'])
        . (($c['subject_name'] ?? '') !== '' ? ' · ' . $c['subject_name'] : '');
    $wid = ['mark' => 'm-', 'ask' => 'a-', 'notes' => 'n-'][$kind] . $c['key']; ?>
<?php if ($kind === 'notes'):
    $cn = $c['session_id'] ? ($notes[$c['session_id']] ?? null) : null;
    $notesHere = $notesKey === $c['key'];
    $typed = $notesHere && $notesError !== null ? (string)($_POST['body'] ?? '') : (string)($cn['body'] ?? ''); ?>
<?= pp_open($wid, $cn ? 'Notes of this class' : 'Add notes for the students', $when, $notesHere) ?>
    <form method="post" action="classes.php" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="notes"><input type="hidden" name="key" value="<?= e($c['key']) ?>"><input type="hidden" name="week" value="<?= e($monday) ?>">
        <?php if ($notesHere && $notesHome): ?><input type="hidden" name="back" value="home"><?php endif; ?>
        <div class="pp-body">
            <?php if ($notesHere && $notesError !== null): ?><div class="notice notice-error" style="margin: 0;"><?= e($notesError) ?></div><?php endif; ?>
            <p class="cell-sub" style="margin: 0;">The students of <?= e((string)$c['batch_name']) ?> see these on their Classes page as soon as you save. Parents do not.</p>
            <div class="form-group">
                <label class="form-label" for="<?= e($wid) ?>-body">Note <span class="cell-sub">optional with a file</span></label>
                <textarea id="<?= e($wid) ?>-body" name="body" class="form-control" rows="4" maxlength="<?= ClassNotes::BODY_MAX ?>" placeholder="Today: projectile motion, range and height. Do questions 4 to 10 of the sheet before Friday."><?= e($typed) ?></textarea>
            </div>
            <?php if ($cn && $cn['files']): ?>
                <div class="form-group">
                    <span class="form-label">Files on it <span class="cell-sub">untick to take one off</span></span>
                    <?php foreach ($cn['files'] as $i => $f): ?>
                        <label style="display: flex; gap: 8px; align-items: center;">
                            <input type="checkbox" name="keep[]" value="<?= (int)$i ?>" checked>
                            <a href="<?= e(url('teacher/class_note_file.php?n=' . (int)$cn['id'] . '&i=' . (int)$i)) ?>" target="_blank" rel="noopener"><?= e((string)$f['name']) ?></a>
                        </label>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="form-group">
                <label class="form-label" for="<?= e($wid) ?>-files">Add photos or PDFs <span class="cell-sub">up to <?= ClassNotes::MAX_FILES ?> on a class, <?= e(Notes::size(Homework::maxBytes())) ?> each</span></label>
                <input type="file" id="<?= e($wid) ?>-files" name="files[]" class="form-control" multiple accept="image/jpeg,image/png,image/webp,application/pdf" data-cn-files data-max="<?= ClassNotes::MAX_FILES ?>">
                <span class="cell-sub" data-cn-say aria-live="polite"></span>
            </div>
        </div>
        <div class="pp-foot">
            <?php if ($cn): ?><button type="submit" form="<?= e($wid) ?>-del" class="btn btn-danger" style="margin-right: auto;" onclick="return confirm('Delete these notes? The students will no longer see them.');">Delete notes</button><?php endif; ?>
            <?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save notes</button>
        </div>
    </form>
    <?php if ($cn): ?>
        <form method="post" action="classes.php" id="<?= e($wid) ?>-del" hidden>
            <?= csrf_field() ?><input type="hidden" name="action" value="notes_delete"><input type="hidden" name="key" value="<?= e($c['key']) ?>"><input type="hidden" name="week" value="<?= e($monday) ?>">
            <?php if ($notesHere && $notesHome): ?><input type="hidden" name="back" value="home"><?php endif; ?>
        </form>
    <?php endif; ?>
<?= pp_close() ?>
<?php elseif ($kind === 'mark'): $markHere = $markKey === $c['key']; ?>
<?= pp_open($wid, 'Mark this class', $when, $markHere) ?>
    <form method="post" action="classes.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="mark"><input type="hidden" name="key" value="<?= e($c['key']) ?>"><input type="hidden" name="week" value="<?= e($monday) ?>">
        <?php if ($markHere): ?><input type="hidden" name="back" value="home"><?php endif; ?>
        <div class="pp-body">
            <?php if ($chapters[$c['batch_id']]): ?>
                <div class="form-group">
                    <label class="form-label" for="<?= e($wid) ?>-ch">Chapter taught</label>
                    <select id="<?= e($wid) ?>-ch" name="chapter_id" class="form-control">
                        <option value="0">—</option>
                        <?php foreach ($chapters[$c['batch_id']] as $ch): ?><option value="<?= (int)$ch['id'] ?>" <?= (int)$c['chapter_id'] === (int)$ch['id'] ? 'selected' : '' ?>><?= e((string)$ch['name']) ?></option><?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="form-group">
                <label class="form-label" for="<?= e($wid) ?>-topic">Topic</label>
                <input type="text" id="<?= e($wid) ?>-topic" name="topic" class="form-control" maxlength="255" value="<?= e((string)$c['topic']) ?>" placeholder="Projectile motion: range and height">
            </div>
            <div class="form-group">
                <label class="form-label" for="<?= e($wid) ?>-note">Word for the students <span class="cell-sub">needed to cancel</span></label>
                <input type="text" id="<?= e($wid) ?>-note" name="note" class="form-control" maxlength="500" value="<?= e((string)$c['note']) ?>" placeholder="Class moved to Saturday">
            </div>
            <div class="form-group">
                <label class="form-label" for="<?= e($wid) ?>-link">Live class link <span class="cell-sub">optional</span></label>
                <input type="url" id="<?= e($wid) ?>-link" name="live_link" class="form-control" maxlength="500" value="<?= e((string)$c['live_link']) ?>" placeholder="https://">
            </div>
        </div>
        <div class="pp-foot">
            <button type="submit" name="status" value="cancelled" class="btn btn-danger" style="margin-right: auto;">Cancel class</button>
            <button type="submit" name="status" value="scheduled" class="btn">Save as scheduled</button>
            <?php if ($date <= $today): ?><button type="submit" name="status" value="done" class="btn btn-primary">Taught</button><?php endif; ?>
        </div>
    </form>
<?= pp_close() ?>
<?php else: ?>
<?= pp_open($wid, 'Ask to change this class', $when) ?>
    <form method="post" action="classes.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="ask"><input type="hidden" name="key" value="<?= e($c['key']) ?>"><input type="hidden" name="week" value="<?= e($monday) ?>">
        <div class="pp-body">
            <div class="form-group">
                <label class="form-label" for="<?= e($wid) ?>-kind">What</label>
                <select id="<?= e($wid) ?>-kind" name="kind" class="form-control">
                    <option value="reschedule">Move it to another time</option>
                    <option value="substitute">A substitute takes it</option>
                </select>
            </div>
            <div class="pp-grid">
                <div class="form-group">
                    <label class="form-label" for="<?= e($wid) ?>-day">New day <span class="cell-sub">to move</span></label>
                    <input type="date" id="<?= e($wid) ?>-day" name="new_date" class="form-control" min="<?= e($today) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="<?= e($wid) ?>-from">From</label>
                    <input type="time" id="<?= e($wid) ?>-from" name="new_starts_at" class="form-control">
                </div>
                <div class="form-group">
                    <label class="form-label" for="<?= e($wid) ?>-to">To</label>
                    <input type="time" id="<?= e($wid) ?>-to" name="new_ends_at" class="form-control">
                </div>
                <div class="form-group">
                    <label class="form-label" for="<?= e($wid) ?>-room">Room <span class="cell-sub">optional</span></label>
                    <input type="text" id="<?= e($wid) ?>-room" name="new_room" class="form-control" maxlength="60">
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="<?= e($wid) ?>-cover">Substitute <span class="cell-sub">for a substitute</span></label>
                <select id="<?= e($wid) ?>-cover" name="cover_id" class="form-control">
                    <option value="0">Let the admin choose</option>
                    <?php foreach ($colleagues as $t): ?><option value="<?= (int)$t['id'] ?>"><?= e((string)$t['display_name']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="<?= e($wid) ?>-why">Why</label>
                <input type="text" id="<?= e($wid) ?>-why" name="reason" class="form-control" maxlength="500" required placeholder="Board exam duty that morning">
            </div>
        </div>
        <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Ask the admin</button></div>
    </form>
<?= pp_close() ?>
<?php endif; ?>
<?php endforeach; ?>

<?php if ($requests): ?>
<div class="panel" id="requests">
    <div class="panel-head">My requests</div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Class</th><th>Asked for</th><th>Why</th><th>Answer</th></tr></thead>
            <tbody>
            <?php foreach ($requests as $r): ?>
                <tr>
                    <td class="cell-main"><?= e((string)$r['batch_name']) ?><span class="cell-sub" style="display: block;"><?= e(ClassChange::when($r)) ?></span></td>
                    <td><?= e(ClassChange::asked($r)) ?></td>
                    <td class="cell-sub"><?= e((string)$r['reason']) ?></td>
                    <td>
                        <span class="pill<?= $r['status'] === 'approved' ? ' pill-ok' : ($r['status'] === 'rejected' ? ' pill-danger' : '') ?>"><?= e(ClassChange::STATUS[$r['status']] ?? '') ?></span>
                        <?php if ($r['decision_note']): ?><span class="cell-sub" style="display: block;"><?= e((string)$r['decision_note']) ?></span><?php endif; ?>
                        <?php if ($r['status'] === 'pending'): ?>
                            <form method="post" action="classes.php" class="inline-form">
                                <?= csrf_field() ?><input type="hidden" name="action" value="withdraw"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="week" value="<?= e($monday) ?>">
                                <button type="submit" class="btn btn-sm">Withdraw</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php if ($batches): ?>
<?= pp_open('extra', 'Add an extra class', 'A class outside the timetable: a doubt class, a revision class. Never on a holiday or over another class.', $formOpen, 'wide') ?>
            <form method="post" action="classes.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="extra">
              <div class="pp-body">
                <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
                <div class="pp-grid">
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
                <div class="pp-grid">
                    <div class="form-group">
                        <label class="form-label" for="x-room">Room <span class="cell-sub">optional</span></label>
                        <input type="text" id="x-room" name="room" class="form-control" maxlength="60" value="<?= e((string)$extra['room']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="x-link">Live class link <span class="cell-sub">optional</span></label>
                        <input type="url" id="x-link" name="live_link" class="form-control" maxlength="500" placeholder="https://" value="<?= e((string)$extra['live_link']) ?>">
                    </div>
                </div>
                    <div class="form-group">
                        <label class="form-label" for="x-note">Word for the students <span class="cell-sub">optional</span></label>
                        <input type="text" id="x-note" name="note" class="form-control" maxlength="500" placeholder="Doubt class before the test" value="<?= e((string)$extra['note']) ?>">
                    </div>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('teacher/classes.php')) ?>">Cancel</a><button type="submit" class="btn btn-primary">Add class</button></div>
            </form>
<?= pp_close() ?>
<?php endif; ?>

<?php if ($notesOn): ?><script src="<?= e(asset_url('assets/js/class-notes.js')) ?>" defer></script><?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
