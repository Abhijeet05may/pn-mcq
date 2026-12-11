<?php
/**
 * Each batch's weekly timetable (lib/Timetable.php, Phase 2.3): the day,
 * time, subject, teacher, room and live class link of every class, and the
 * days it holds. Teachers mark each class taught or cancelled; this page
 * also shows the week as it went, and the batch's syllabus progress. An
 * admin kept to some branches plans their batches only.
 *
 * Since 1.38.0: teachers' requests to move a class or have a substitute
 * are decided here (lib/ClassChange.php), a class that would clash with
 * another (same batch, teacher, or room of a branch) is refused, and
 * clashes already in the next two weeks are listed.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('timetable');

$me = Auth::user();
$errors = [];
// Putting a teacher on a batch is the batches part's (2.6.0); without it the timetable only names them.
$mayJoin = Batch::teachersReady() && StaffAccess::allows('people.batches');
$batches = Db::all('SELECT b.id, b.name, b.category FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
$batchId = (int)($_GET['batch'] ?? $_POST['batch'] ?? ($batches[0]['id'] ?? 0));
$batch = $batchId ? Timetable::adminBatch($batchId) : null;
if (!$batch && $batches) {
    $batch = Timetable::adminBatch((int)$batches[0]['id']);
}
$batchId = $batch ? (int)$batch['id'] : 0;
$blank = ['weekday' => 1, 'starts_at' => '', 'ends_at' => '', 'subject_id' => 0, 'teacher_id' => 0, 'room' => '', 'live_link' => '', 'valid_from' => '', 'valid_to' => '', 'is_active' => 1];
$form = $blank;
$editId = (int)($_GET['edit'] ?? 0);
if ($editId && ($s = Timetable::slot($editId)) && (int)$s['batch_id'] === $batchId) {
    $form = array_intersect_key($s, $blank);
    $form['starts_at'] = substr((string)$s['starts_at'], 0, 5);
    $form['ends_at'] = substr((string)$s['ends_at'], 0, 5);
} else {
    $editId = 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            $form = array_merge($blank, array_intersect_key($_POST, $blank), ['is_active' => empty($_POST['is_active']) ? 0 : 1]);
            Timetable::saveSlot((int)$me['id'], (int)($_POST['id'] ?? 0), $form + ['batch_id' => $batchId]);
            $msg = (int)($_POST['id'] ?? 0) ? 'Class changed.' : 'Class added to the timetable.';
            // A teacher named who is not on the batch joins it too when ticked (2.6.0), for the class's subject.
            $tid = (int)$form['teacher_id'];
            if ($tid > 0 && !empty($_POST['add_to_batch']) && $mayJoin && !Teacher::hasBatch($tid, $batchId)) {
                Batch::addTeacher($batchId, $tid, (int)$form['subject_id'], $me);
                $msg .= ' The teacher is now on this batch too.';
            }
            flash($msg);
            redirect('admin/timetable.php?batch=' . $batchId);
        }
        if ($action === 'join') {
            // A weekly class's teacher who is not on its batch (2.6.0): put them on it, for the class's subject.
            $slot = Timetable::slot((int)($_POST['id'] ?? 0));
            if (!$mayJoin || !$slot || $slot['teacher_id'] === null || !Timetable::adminBatch((int)$slot['batch_id'])) {
                throw new InvalidArgumentException('That class is not one you plan.');
            }
            Batch::addTeacher((int)$slot['batch_id'], (int)$slot['teacher_id'], (int)($slot['subject_id'] ?? 0), $me);
            flash('The teacher is now on the batch: its students, homework and tests are theirs too.');
            redirect('admin/timetable.php?batch=' . (int)$slot['batch_id']);
        }
        if ($action === 'decide') {
            $approve = ($_POST['decision'] ?? '') === 'approve';
            ClassChange::decide($me, (int)($_POST['id'] ?? 0), $approve, (string)($_POST['note'] ?? ''), (int)($_POST['cover_id'] ?? 0));
            flash($approve ? 'Approved and done. The teacher sees it; the students see the change in their timetable.' : 'Refused. The teacher sees why.');
            redirect('admin/timetable.php?batch=' . $batchId . '#requests');
        }
        if ($action === 'delete') {
            Timetable::deleteSlot((int)($_POST['id'] ?? 0));
            flash('Removed from the timetable. Classes already marked keep their record.');
            redirect('admin/timetable.php?batch=' . $batchId);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
        // Only a slot form keeps its slot open; other forms post other ids.
        $editId = $action === 'save' ? (int)($_POST['id'] ?? 0) : $editId;
    }
}

$requests = ClassChange::list('', 30);
$requests = array_values(array_filter($requests, static fn($r) => $r['status'] === 'pending' || strtotime((string)$r['decided_at']) > strtotime('-14 days')));
$clashes = Timetable::clashesAhead(array_map('intval', array_column($batches, 'id')));
$slots = $batchId ? Timetable::slots($batchId) : [];
$monday = Timetable::monday((string)($_GET['week'] ?? ''));
$week = $batchId ? Timetable::classes([$batchId], $monday, date('Y-m-d', strtotime($monday . ' +6 days'))) : [];
$summary = $batchId ? Timetable::summary($batchId) : [];
// The subjects of the batch's course (2.10.5), keeping one a saved class already names.
$subjects = [];
foreach (($batchId ? Subject::forBatch($batchId) : Subject::options()) as $sjId => $sjName) {
    $subjects[] = ['id' => $sjId, 'name' => $sjName];
}
if ((int)$form['subject_id'] && !in_array((int)$form['subject_id'], array_column($subjects, 'id'), true)
    && ($sjName = Db::value('SELECT name FROM subjects WHERE id = ?', [(int)$form['subject_id']]))) {
    $subjects[] = ['id' => (int)$form['subject_id'], 'name' => (string)$sjName];
}
// The batch's own teachers (on duty now) first, then every other teacher.
$teachers = Db::all(
    "SELECT au.id, IF(au.role = 'admin', CONCAT(au.display_name, ' (admin)'), au.display_name) AS display_name, MAX(bt.batch_id IS NOT NULL) AS here
       FROM admin_users au LEFT JOIN batch_teachers bt ON bt.admin_user_id = au.id AND bt.batch_id = ?"
        . (Batch::teachersReady() ? ' AND ' . Teacher::onDutySql('bt') : '') . "
      WHERE au.is_active = 1 AND (au.role = 'teacher' OR (au.role = 'admin' AND bt.batch_id IS NOT NULL))
      GROUP BY au.id, au.display_name, au.role ORDER BY here DESC, au.display_name", [$batchId]);
$teachersHere = array_values(array_filter($teachers, static fn($t) => (int)$t['here'] === 1));
$teachersElse = array_values(array_filter($teachers, static fn($t) => (int)$t['here'] !== 1));
// Weekly classes whose teacher is not on the batch (2.6.0), across this admin's batches.
$offBatch = Timetable::offBatchSlots(array_map('intval', array_column($batches, 'id')));

// The class form is a window (1.93.0): open while a class is being changed, or its save came back refused.
$formOpen = ($errors && ($_POST['action'] ?? '') === 'save') || ($_SERVER['REQUEST_METHOD'] === 'GET' && $editId > 0);

$pageTitle = 'Timetable';
$area      = AREA_ADMIN;
$navKey    = 'timetable';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<?php if (!$batches): ?>
    <div class="panel"><div class="panel-body"><span class="cell-sub">Make a batch first, under Batches.</span></div></div>
<?php else: ?>
    <form method="get" action="timetable.php" style="margin-bottom: 12px; display: flex; gap: 8px; align-items: center;">
        <label class="cell-sub" for="t-batch">Batch</label>
        <select id="t-batch" name="batch" class="form-control" style="max-width: 280px;" onchange="this.form.submit()">
            <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $batchId === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="btn btn-sm">Show</button></noscript>
    </form>

    <?php if ($clashes): ?>
        <div class="notice notice-warn">
            <b>Clashes in the next two weeks.</b> Change a class below, or put a substitute on it.
            <ul style="margin: 6px 0 0;"><?php foreach ($clashes as $cl): ?><li><?= e($cl) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <?php if ($offBatch): ?>
        <div class="notice notice-warn" id="off-batch">
            <b>Teachers who take a class but are not on its batch.</b> They can mark the class, but its students, homework and tests are not theirs. Put them on the batch, or change the class.
            <ul class="tt-off">
                <?php foreach ($offBatch as $ob): ?>
                    <li>
                        <span><b><?= e((string)$ob['teacher_name']) ?></b> · <?= e((string)$ob['batch_name']) ?> · <?= e((Timetable::DAYS[(int)$ob['weekday']] ?? '') . ' ' . Timetable::time(substr((string)$ob['starts_at'], 0, 5))) ?><?= $ob['subject_name'] ? ' · ' . e((string)$ob['subject_name']) : '' ?></span>
                        <span class="tt-off-do">
                            <?php if ($mayJoin): ?>
                                <form method="post" action="timetable.php" class="inline-form">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="join"><input type="hidden" name="batch" value="<?= $batchId ?>"><input type="hidden" name="id" value="<?= (int)$ob['id'] ?>">
                                    <button type="submit" class="btn btn-sm">Put on the batch</button>
                                </form>
                            <?php endif; ?>
                            <a class="btn btn-sm" href="<?= e(url('admin/timetable.php?batch=' . (int)$ob['batch_id'] . '&edit=' . (int)$ob['id'])) ?>">Change the class</a>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <style>
            .tt-off { list-style: none; margin: 8px 0 0; padding: 0; display: grid; gap: 6px; }
            .tt-off li { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; }
            .tt-off-do { display: flex; gap: 6px; flex-wrap: wrap; }
        </style>
    <?php endif; ?>

    <?php if ($requests): ?>
    <div class="panel" id="requests">
        <div class="panel-head">Teachers' requests</div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Teacher</th><th>Class</th><th>Asked for</th><th>Why</th><th>Answer</th></tr></thead>
                <tbody>
                <?php foreach ($requests as $r): ?>
                    <tr>
                        <td class="cell-main"><?= e((string)$r['staff_name']) ?></td>
                        <td><?= e((string)$r['batch_name']) ?><span class="cell-sub" style="display: block;"><?= e(ClassChange::when($r) . ($r['subject_name'] ? ' · ' . $r['subject_name'] : '')) ?></span></td>
                        <td><?= e(ClassChange::asked($r)) ?></td>
                        <td class="cell-sub"><?= e((string)$r['reason']) ?></td>
                        <td>
                            <?php if ($r['status'] === 'pending'): ?>
                                <form method="post" action="timetable.php" style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center;">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="decide"><input type="hidden" name="batch" value="<?= $batchId ?>"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                    <?php if ($r['kind'] === 'substitute'): ?>
                                        <select name="cover_id" class="form-control" style="max-width: 180px;" aria-label="Substitute">
                                            <option value="0"><?= $r['cover_id'] ? 'As asked: ' . e((string)$r['cover_name']) : 'Choose the substitute' ?></option>
                                            <?php foreach ($teachers as $t): if ((int)$t['id'] === (int)$r['staff_id']) continue; ?><option value="<?= (int)$t['id'] ?>"><?= e((string)$t['display_name']) ?></option><?php endforeach; ?>
                                        </select>
                                    <?php endif; ?>
                                    <input type="text" name="note" class="form-control" maxlength="255" placeholder="Word for the teacher" style="max-width: 180px;" aria-label="Word for the teacher">
                                    <button type="submit" name="decision" value="approve" class="btn btn-sm btn-primary">Approve</button>
                                    <button type="submit" name="decision" value="reject" class="btn btn-sm btn-danger">Refuse</button>
                                </form>
                            <?php else: ?>
                                <span class="pill<?= $r['status'] === 'approved' ? ' pill-ok' : ($r['status'] === 'rejected' ? ' pill-danger' : '') ?>"><?= e(ClassChange::STATUS[$r['status']] ?? '') ?></span>
                                <span class="cell-sub" style="display: block;"><?= e(implode(' · ', array_filter([(string)($r['decided_by'] ?? ''), (string)($r['decision_note'] ?? '')]))) ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <div class="panel">
        <div class="panel-head panel-head-split"><span>Weekly timetable of <?= e((string)$batch['name']) ?></span><a class="btn btn-sm btn-primary" href="<?= e(url('admin/timetable.php?batch=' . $batchId . '&open=slot')) ?>#pp-slot"<?= $editId ? '' : ' data-pp="pp-slot"' ?>>+ Add a class</a></div>
        <?php if (!$slots): ?>
            <div class="panel-body"><span class="cell-sub">No classes yet. Press Add a class.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Day</th><th>Time</th><th>Subject</th><th>Teacher</th><th>Room and link</th><th>Holds</th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($slots as $s): ?>
                        <tr<?= (int)$s['is_active'] !== 1 ? ' class="row-muted"' : '' ?>>
                            <td><?= e(Timetable::DAYS[(int)$s['weekday']] ?? '') ?><?= (int)$s['is_active'] !== 1 ? ' <span class="pill">off</span>' : '' ?></td>
                            <td><?= e(Timetable::time(substr((string)$s['starts_at'], 0, 5)) . ' – ' . Timetable::time(substr((string)$s['ends_at'], 0, 5))) ?></td>
                            <td><?= e((string)($s['subject_name'] ?? '—')) ?></td>
                            <td><?= $s['teacher_name'] ? e((string)$s['teacher_name']) : '<span class="cell-sub">Any teacher of the batch</span>' ?></td>
                            <td><?= e((string)($s['room'] ?? '')) ?><?php if ($s['live_link']): ?><span class="cell-sub" style="display: block;">Live link set</span><?php endif; ?></td>
                            <td class="cell-sub"><?= e($s['valid_from'] || $s['valid_to']
                                ? ($s['valid_from'] ? 'From ' . date('j M Y', (int)strtotime((string)$s['valid_from'])) : '') . ($s['valid_to'] ? ' until ' . date('j M Y', (int)strtotime((string)$s['valid_to'])) : '')
                                : 'Every week') ?></td>
                            <td class="actions">
                                <a class="btn btn-sm" href="<?= e(url('admin/timetable.php?batch=' . $batchId . '&edit=' . (int)$s['id'])) ?>">Change</a>
                                <form method="post" action="timetable.php" class="inline-form" onsubmit="return confirm('Remove this class from the timetable?');">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="batch" value="<?= $batchId ?>"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Remove</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?= pp_open('slot', $editId ? 'Change a class' : 'Add a class to the timetable', 'A weekly class of ' . $batch['name'] . ': day, time, subject and teacher.', $formOpen, 'wide') ?>
            <form method="post" action="timetable.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save"><input type="hidden" name="batch" value="<?= $batchId ?>"><input type="hidden" name="id" value="<?= $editId ?>">
              <div class="pp-body">
                <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
                <div class="pp-grid">
                    <div class="form-group">
                        <label class="form-label" for="s-day">Day</label>
                        <select id="s-day" name="weekday" class="form-control">
                            <?php foreach (Timetable::DAYS as $n => $d): ?><option value="<?= $n ?>" <?= (int)$form['weekday'] === $n ? 'selected' : '' ?>><?= e($d) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="s-start">From</label>
                        <input type="time" id="s-start" name="starts_at" class="form-control" required value="<?= e((string)$form['starts_at']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="s-end">To</label>
                        <input type="time" id="s-end" name="ends_at" class="form-control" required value="<?= e((string)$form['ends_at']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="s-subject">Subject</label>
                        <select id="s-subject" name="subject_id" class="form-control">
                            <option value="0">—</option>
                            <?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$form['subject_id'] === (int)$s['id'] ? 'selected' : '' ?>><?= e((string)$s['name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="pp-grid">
                    <div class="form-group">
                        <label class="form-label" for="s-teacher">Teacher</label>
                        <select id="s-teacher" name="teacher_id" class="form-control">
                            <option value="0">Any teacher of the batch</option>
                            <?php if ($teachersHere): ?>
                                <optgroup label="Teachers of this batch">
                                    <?php foreach ($teachersHere as $t): ?><option value="<?= (int)$t['id'] ?>" data-here="1" <?= (int)$form['teacher_id'] === (int)$t['id'] ? 'selected' : '' ?>><?= e((string)$t['display_name']) ?></option><?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                            <?php if ($teachersElse): ?>
                                <optgroup label="Other teachers (not on this batch)">
                                    <?php foreach ($teachersElse as $t): ?><option value="<?= (int)$t['id'] ?>" data-here="0" <?= (int)$form['teacher_id'] === (int)$t['id'] ? 'selected' : '' ?>><?= e((string)$t['display_name']) ?></option><?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                        </select>
                        <?php if ($mayJoin && $teachersElse): ?>
                            <label class="check-inline" id="s-join" style="margin-top: 6px;">
                                <input type="checkbox" name="add_to_batch" value="1" checked>
                                <span>Also put this teacher on <?= e((string)$batch['name']) ?>, so its students, homework and tests are theirs</span>
                            </label>
                        <?php endif; ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="s-room">Room <span class="cell-sub">optional</span></label>
                        <input type="text" id="s-room" name="room" class="form-control" maxlength="60" value="<?= e((string)$form['room']) ?>">
                    </div>
                </div>
                    <div class="form-group">
                        <label class="form-label" for="s-link">Live class link <span class="cell-sub">optional: Zoom, Meet, YouTube</span></label>
                        <input type="url" id="s-link" name="live_link" class="form-control" maxlength="500" placeholder="https://" value="<?= e((string)$form['live_link']) ?>">
                    </div>
                <div class="pp-grid">
                    <div class="form-group">
                        <label class="form-label" for="s-from">First day <span class="cell-sub"><?= $editId ? 'optional' : 'empty: from today' ?></span></label>
                        <input type="date" id="s-from" name="valid_from" class="form-control" value="<?= e((string)$form['valid_from']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="s-to">Last day <span class="cell-sub">optional</span></label>
                        <input type="date" id="s-to" name="valid_to" class="form-control" value="<?= e((string)$form['valid_to']) ?>">
                    </div>
                </div>
                <label class="check-inline"><input type="checkbox" name="is_active" value="1" <?= !empty($form['is_active']) ? 'checked' : '' ?>> <span>On (off: kept here, not shown to anyone)</span></label>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('admin/timetable.php?batch=' . $batchId)) ?>">Cancel</a><button type="submit" class="btn btn-primary"><?= $editId ? 'Save changes' : 'Add class' ?></button></div>
            </form>
    <?= pp_close() ?>

    <div class="panel">
        <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
            <span>Week of <?= e(date('j M Y', (int)strtotime($monday))) ?></span>
            <span style="display: flex; gap: 6px;">
                <a class="btn btn-sm" href="<?= e(url('admin/timetable.php?batch=' . $batchId . '&week=' . date('Y-m-d', strtotime($monday . ' -7 days')))) ?>">← Earlier</a>
                <a class="btn btn-sm" href="<?= e(url('admin/timetable.php?batch=' . $batchId)) ?>">This week</a>
                <a class="btn btn-sm" href="<?= e(url('admin/timetable.php?batch=' . $batchId . '&week=' . date('Y-m-d', strtotime($monday . ' +7 days')))) ?>">Later →</a>
            </span>
        </div>
        <?php if (!$week): ?>
            <div class="panel-body"><span class="cell-sub">No classes this week.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Day</th><th>Time</th><th>Subject</th><th>Teacher</th><th>What happened</th></tr></thead>
                    <tbody>
                    <?php foreach ($week as $c): ?>
                        <tr>
                            <td><?= e(date('D j M', (int)strtotime($c['date']))) ?></td>
                            <td><?= e(Timetable::time($c['starts_at']) . ' – ' . Timetable::time($c['ends_at'])) ?></td>
                            <td><?= e((string)($c['subject_name'] ?? '—')) ?><?= $c['extra'] ? ' <span class="pill">extra</span>' : '' ?></td>
                            <td><?= e((string)($c['teacher_name'] ?? '—')) ?><?php if ($c['cover_name']): ?><span class="cell-sub" style="display: block;">Substitute: <?= e((string)$c['cover_name']) ?></span><?php endif; ?></td>
                            <td><?= match ($c['status']) { 'done' => '<span class="pill pill-ok">Taught</span>', 'cancelled' => '<span class="pill pill-danger">Cancelled</span>', default => '<span class="cell-sub">Scheduled</span>' } ?>
                                <span class="cell-sub" style="display: block;"><?= e(implode(' · ', array_filter([(string)($c['chapter_name'] ?? ''), (string)($c['topic'] ?? ''), (string)($c['note'] ?? '')]))) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="panel">
        <div class="panel-head">Syllabus progress</div>
        <div class="panel-body">
            <?php if (empty($batch['category'])): ?>
                <span class="cell-sub">Give the batch a course under Batches to follow its syllabus.</span>
            <?php elseif (!$summary): ?>
                <span class="cell-sub">The course has no chapters yet.</span>
            <?php else: ?>
                <?php foreach ($summary as $s): $pct = $s['total'] ? (int)round(100 * $s['done'] / $s['total']) : 0; ?>
                    <div style="margin-bottom: 10px;">
                        <div style="display: flex; justify-content: space-between;"><b><?= e($s['subject']) ?></b><span class="cell-sub"><?= $s['done'] ?> of <?= $s['total'] ?> done<?= $s['going'] ? ', ' . $s['going'] . ' in progress' : '' ?></span></div>
                        <div class="tt-bar"><span style="width: <?= $pct ?>%;"></span></div>
                    </div>
                <?php endforeach; ?>
                <span class="cell-sub">Teachers mark chapters on their Syllabus page.</span>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<script>
// "Also put this teacher on the batch" shows only for a teacher not on it (2.6.0).
(function () {
    var sel = document.getElementById('s-teacher');
    var join = document.getElementById('s-join');
    if (!sel || !join) return;
    function sync() {
        var o = sel.options[sel.selectedIndex];
        join.style.display = o && o.getAttribute('data-here') === '0' ? '' : 'none';
    }
    sel.addEventListener('change', sync);
    sync();
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
