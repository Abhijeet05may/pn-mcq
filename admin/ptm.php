<?php
/**
 * Parent-teacher meetings (lib/Ptm.php, migration 073). A day for every
 * batch or one, its teachers and their hours (the times parents book are
 * worked out from those), opened to parents (who are emailed), called off
 * with a word, and every booking. Kept to the admin's branches.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('ptm');

$me = Auth::user();
$errors = [];
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$blank = ['title' => '', 'held_on' => '', 'branch_id' => 0, 'batch_id' => 0, 'slot_min' => 10, 'mode' => 'in_person', 'place' => '', 'link' => '', 'instructions' => '', 'book_until' => ''];
$form = $blank;

if (!Ptm::ready()) {
    $errors[] = 'Run migration 073 first (pn_db_update.php).';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            $form = array_merge($blank, array_intersect_key($_POST, $blank));
            $new = Ptm::save($me, $id, $_POST);
            flash($id ? 'Saved.' : 'Meeting day made as a draft. Add the teachers and their hours, then open it to parents.');
            redirect('admin/ptm.php?id=' . $new);
        } elseif ($action === 'teacher') {
            Ptm::setTeacher($me, $id, (int)($_POST['teacher_id'] ?? 0), (string)($_POST['starts_at'] ?? ''), (string)($_POST['ends_at'] ?? ''), (string)($_POST['room'] ?? ''), (string)($_POST['t_link'] ?? ''));
            flash('Teacher\'s hours saved.');
            redirect('admin/ptm.php?id=' . $id);
        } elseif ($action === 'untea') {
            Ptm::removeTeacher($me, $id, (int)($_POST['teacher_id'] ?? 0));
            flash('Teacher taken off this day.');
            redirect('admin/ptm.php?id=' . $id);
        } elseif ($action === 'open') {
            $n = Ptm::open($me, $id);
            flash('Open for booking. ' . $n . ' parent' . ($n === 1 ? '' : 's') . ' emailed.');
            redirect('admin/ptm.php?id=' . $id);
        } elseif ($action === 'cancel') {
            Ptm::cancel($me, $id, (string)($_POST['note'] ?? ''));
            flash('Called off. Parents who booked are told.');
            redirect('admin/ptm.php?id=' . $id);
        } elseif ($action === 'unbook') {
            Ptm::removeBooking($me, (int)($_POST['booking'] ?? 0));
            flash('Booking taken off.');
            redirect('admin/ptm.php?id=' . $id);
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$day = $id ? Ptm::find($id) : null;
if ($day && !Ptm::mayManage($day)) {
    $day = null;
}
if ($day && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $form = array_merge($blank, array_intersect_key($day, $blank));
    $form['book_until'] = date('Y-m-d\TH:i', (int)strtotime((string)$day['book_until']));
}
$days = Ptm::ready() ? Ptm::forAdmin() : [];
$batches = Db::all('SELECT b.id, b.name FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
$branches = Branch::on() ? Branch::options() : [];
$limited = Branch::scope() !== null;
$teachers = $day ? Ptm::teachers((int)$day['id']) : [];
$allTeachers = $day ? Attendance::teachers() : [];
// A day for one batch lists that batch's teachers first (2.11.2): parents
// see only their child's teachers, so another teacher there is rarely meant.
$ofBatch = $day && $day['batch_id'] !== null ? array_column(Batch::teacherMap([(int)$day['batch_id']])[(int)$day['batch_id']] ?? [], 'id') : [];
$teacherGroups = ['' => $allTeachers];
if ($ofBatch) {
    $mine = array_values(array_filter($allTeachers, static fn(array $t): bool => in_array((int)$t['id'], $ofBatch, true)));
    $rest = array_values(array_filter($allTeachers, static fn(array $t): bool => !in_array((int)$t['id'], $ofBatch, true)));
    $teacherGroups = $mine && $rest ? ['Teach this batch' => $mine, 'Other teachers' => $rest] : ['' => array_merge($mine, $rest)];
}
$bookings = $day ? Ptm::bookings((int)$day['id']) : [];
$changeable = $day && $day['status'] !== 'cancelled' && (string)$day['held_on'] >= date('Y-m-d');

// The day's form is a window (1.93.0), open again when its save came back refused.
$formOpen = $errors && ($_POST['action'] ?? '') === 'save';
$ptmHere = 'ptm.php' . ($day ? '?id=' . (int)$day['id'] : '');

$pageTitle = $day ? 'Meeting day: ' . $day['title'] : 'Parent meetings';
$area      = AREA_ADMIN;
$navKey    = 'ptm';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<?php if (Ptm::ready() && (!$day || $changeable)): ?>
    <div class="ps-head">
        <?php if ($day): ?><a href="<?= e(url('admin/ptm.php')) ?>">← Every meeting day</a><?php endif; ?>
        <span class="grow"></span>
        <a class="btn <?= $day ? '' : 'btn-primary' ?>" href="<?= e($ptmHere . ($day ? '&' : '?') . 'open=ptm') ?>#pp-ptm" data-pp="pp-ptm"><?= $day ? 'Change the day' : '+ A new meeting day' ?></a>
    </div>
<?php elseif ($day): ?>
    <p><a href="<?= e(url('admin/ptm.php')) ?>">← Every meeting day</a></p>
<?php endif; ?>

<?php if ($day): ?>
    <div class="panel">
        <div class="panel-head"><?= e((string)$day['title']) ?> · <?= e(date('l j M Y', (int)strtotime((string)$day['held_on']))) ?>
            <span class="pill<?= $day['status'] === 'open' ? ' pill-live' : '' ?>"><?= e(Ptm::STATUS[$day['status']]) ?></span></div>
        <div class="panel-body">
            <p class="cell-sub" style="margin-top: 0;"><?= e(Ptm::scopeLabel($day)) ?> · <?= e(Ptm::MODES[$day['mode']]) ?><?= $day['place'] ? ', ' . e((string)$day['place']) : '' ?>
                · <?= (int)$day['slot_min'] ?> minutes each · booking closes <?= e(fmt_datetime((string)$day['book_until'])) ?></p>
            <?php if ($day['status'] === 'cancelled'): ?><p>Called off: <?= e((string)$day['cancel_note']) ?></p><?php endif; ?>
            <?php if ($changeable && $day['status'] === 'draft'): ?>
                <form method="post" action="ptm.php" class="inline-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$day['id'] ?>"><input type="hidden" name="action" value="open">
                    <button type="submit" class="btn btn-primary" onclick="return confirm('Open it to parents now? They are emailed.');">Open to parents</button></form>
            <?php endif; ?>
            <?php if ($day['status'] !== 'cancelled'): ?>
                <details style="margin-top: 10px;"><summary class="btn btn-sm btn-danger">Call it off</summary>
                    <form method="post" action="ptm.php" style="margin-top: 8px;"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$day['id'] ?>"><input type="hidden" name="action" value="cancel">
                        <div class="form-group"><label class="form-label" for="pt-note">A word for the parents</label><input type="text" id="pt-note" name="note" class="form-control" maxlength="500" required></div>
                        <button type="submit" class="btn btn-danger">Call it off</button></form>
                </details>
            <?php endif; ?>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">Teachers and their hours</div>
        <?php if ($teachers): ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Teacher</th><th>Hours</th><th>Room or link</th><th>Booked</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($teachers as $t): ?>
                    <tr>
                        <td class="cell-main"><?= e((string)$t['display_name']) ?></td>
                        <td><?= e(Timetable::time(substr((string)$t['starts_at'], 0, 5)) . ' – ' . Timetable::time(substr((string)$t['ends_at'], 0, 5))) ?>
                            <span class="cell-sub">(<?= count(Ptm::slots($day, $t)) ?> times)</span></td>
                        <td class="cell-sub"><?= e((string)($t['room'] ?: ($t['link'] ?: ''))) ?></td>
                        <td><?= (int)$t['booked'] ?></td>
                        <td class="actions"><?php if ($changeable && !(int)$t['booked']): ?>
                            <form method="post" action="ptm.php" class="inline-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$day['id'] ?>"><input type="hidden" name="action" value="untea"><input type="hidden" name="teacher_id" value="<?= (int)$t['teacher_id'] ?>">
                                <button type="submit" class="btn btn-sm">Remove</button></form>
                        <?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
        <?php if ($changeable): ?>
            <form method="post" action="ptm.php" class="panel-body field-row" style="align-items: flex-end;">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$day['id'] ?>"><input type="hidden" name="action" value="teacher">
                <div class="form-group grow-2"><label class="form-label" for="pt-t">Teacher</label>
                    <select id="pt-t" name="teacher_id" class="form-control"><?php foreach ($teacherGroups as $gLabel => $gRows): ?><?php if ($gLabel !== ''): ?><optgroup label="<?= e($gLabel) ?>"><?php endif; ?><?php foreach ($gRows as $t): ?><option value="<?= (int)$t['id'] ?>"><?= e((string)$t['display_name']) ?></option><?php endforeach; ?><?php if ($gLabel !== ''): ?></optgroup><?php endif; ?><?php endforeach; ?></select></div>
                <div class="form-group"><label class="form-label" for="pt-s">From</label><input type="time" id="pt-s" name="starts_at" class="form-control" required value="10:00"></div>
                <div class="form-group"><label class="form-label" for="pt-e">To</label><input type="time" id="pt-e" name="ends_at" class="form-control" required value="13:00"></div>
                <div class="form-group"><label class="form-label" for="pt-r">Room</label><input type="text" id="pt-r" name="room" class="form-control" maxlength="60"></div>
                <?php if ($day['mode'] === 'online'): ?><div class="form-group grow-2"><label class="form-label" for="pt-l">Their own link <span class="cell-sub">(else the day's)</span></label><input type="url" id="pt-l" name="t_link" class="form-control" maxlength="500" placeholder="https://"></div><?php endif; ?>
                <div class="form-group"><button type="submit" class="btn">Save hours</button></div>
            </form>
            <p class="panel-body cell-sub" style="margin: 0; padding-top: 0;">Choosing a teacher already listed changes their hours. Parents see only the teachers of their child's batches.</p>
        <?php endif; ?>
    </div>

    <?php if ($bookings): ?>
        <div class="panel">
            <div class="panel-head">Bookings (<?= count($bookings) ?>)</div>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Teacher</th><th>Time</th><th>Student</th><th>Parent</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($bookings as $k): ?>
                    <tr>
                        <td><?= e((string)$k['teacher_name']) ?></td>
                        <td><?= e(Timetable::time(substr((string)$k['slot_at'], 0, 5))) ?></td>
                        <td class="cell-main"><?= e((string)$k['student_name']) ?> <span class="cell-sub"><?= e((string)$k['roll_no']) ?></span></td>
                        <td><?= e((string)$k['parent_name']) ?></td>
                        <td class="actions"><?php if ($changeable): ?>
                            <form method="post" action="ptm.php" class="inline-form" onsubmit="return confirm('Take this booking off?');"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$day['id'] ?>"><input type="hidden" name="action" value="unbook"><input type="hidden" name="booking" value="<?= (int)$k['id'] ?>">
                                <button type="submit" class="btn btn-sm">Remove</button></form>
                        <?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php if (Ptm::ready() && (!$day || $changeable)): ?>
    <?= pp_open('ptm', $day ? 'Change the day' : 'A new meeting day', $day ? 'The meeting length is fixed once a parent has booked.' : 'Made as a draft: add the teachers and their hours, then open it to parents.', $formOpen, 'xwide') ?>
    <form method="post" action="ptm.php">
        <div class="pp-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $day ? (int)$day['id'] : 0 ?>">
            <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
            <div class="pp-grid">
                <div class="form-group grow-2"><label class="form-label" for="pm-title">Name</label>
                    <input type="text" id="pm-title" name="title" class="form-control" maxlength="<?= Ptm::TITLE_MAX ?>" required value="<?= e((string)$form['title']) ?>" placeholder="Parent-teacher meeting, term 1"></div>
                <div class="form-group"><label class="form-label" for="pm-day">Day</label>
                    <input type="date" id="pm-day" name="held_on" class="form-control" required value="<?= e((string)$form['held_on']) ?>"></div>
                <div class="form-group"><label class="form-label" for="pm-until">Booking closes</label>
                    <input type="datetime-local" id="pm-until" name="book_until" class="form-control" required value="<?= e((string)$form['book_until']) ?>"></div>
            </div>
            <div class="pp-grid">
                <div class="form-group"><label class="form-label" for="pm-batch">For a batch</label>
                    <select id="pm-batch" name="batch_id" class="form-control">
                        <option value="0">— Every batch —</option>
                        <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                    </select></div>
                <?php if ($branches): ?>
                    <div class="form-group"><label class="form-label" for="pm-branch">Branch</label>
                        <select id="pm-branch" name="branch_id" class="form-control">
                            <?php if (!$limited): ?><option value="0">Every branch</option><?php endif; ?>
                            <?php foreach ($branches as $bid => $bn): ?><option value="<?= (int)$bid ?>" <?= (int)$form['branch_id'] === (int)$bid ? 'selected' : '' ?>><?= e($bn) ?></option><?php endforeach; ?>
                        </select></div>
                <?php endif; ?>
                <div class="form-group"><label class="form-label" for="pm-slot">Each meeting</label>
                    <select id="pm-slot" name="slot_min" class="form-control">
                        <?php foreach (Ptm::SLOT_MIN as $m): ?><option value="<?= $m ?>" <?= (int)$form['slot_min'] === $m ? 'selected' : '' ?>><?= $m ?> minutes</option><?php endforeach; ?>
                    </select></div>
                <div class="form-group"><label class="form-label" for="pm-mode">Where</label>
                    <select id="pm-mode" name="mode" class="form-control">
                        <?php foreach (Ptm::MODES as $k => $label): ?><option value="<?= e($k) ?>" <?= $form['mode'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                    </select></div>
            </div>
            <div class="pp-grid">
                <div class="form-group"><label class="form-label" for="pm-place">Place <span class="cell-sub">(at the institute)</span></label>
                    <input type="text" id="pm-place" name="place" class="form-control" maxlength="150" value="<?= e((string)$form['place']) ?>"></div>
                <div class="form-group"><label class="form-label" for="pm-link">Online link <span class="cell-sub">(online)</span></label>
                    <input type="url" id="pm-link" name="link" class="form-control" maxlength="500" value="<?= e((string)$form['link']) ?>" placeholder="https://"></div>
            </div>
            <div class="form-group"><label class="form-label" for="pm-ins">A word for parents <span class="cell-sub">(optional)</span></label>
                <textarea id="pm-ins" name="instructions" class="form-control" rows="2" maxlength="2000"><?= e((string)$form['instructions']) ?></textarea></div>
        </div>
        <div class="pp-foot"><a class="btn pp-close" href="<?= e($ptmHere) ?>">Cancel</a><button type="submit" class="btn btn-primary"><?= $day ? 'Save' : 'Make the draft' ?></button></div>
    </form>
    <?= pp_close() ?>
<?php endif; ?>

<?php if (!$day && $days): ?>
    <div class="panel">
        <div class="panel-head">Meeting days</div>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Day</th><th>Name</th><th>For</th><th>Teachers</th><th>Booked</th><th>State</th></tr></thead>
            <tbody>
            <?php foreach ($days as $d): ?>
                <tr>
                    <td><?= e(date('D j M Y', (int)strtotime((string)$d['held_on']))) ?></td>
                    <td class="cell-main"><a href="<?= e(url('admin/ptm.php?id=' . (int)$d['id'])) ?>"><?= e((string)$d['title']) ?></a></td>
                    <td class="cell-sub"><?= e(Ptm::scopeLabel($d)) ?></td>
                    <td><?= (int)$d['teachers'] ?></td>
                    <td><?= (int)$d['bookings'] ?></td>
                    <td><span class="pill<?= $d['status'] === 'open' ? ' pill-live' : '' ?>"><?= e(Ptm::STATUS[$d['status']]) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
