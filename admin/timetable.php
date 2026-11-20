<?php
/**
 * Each batch's weekly timetable (lib/Timetable.php, Phase 2.3): the day,
 * time, subject, teacher, room and live class link of every class, and the
 * days it holds. Teachers mark each class taught or cancelled; this page
 * also shows the week as it went, and the batch's syllabus progress. An
 * admin kept to some branches plans their batches only.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('timetable');

$me = Auth::user();
$errors = [];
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
            flash((int)($_POST['id'] ?? 0) ? 'Class changed.' : 'Class added to the timetable.');
            redirect('admin/timetable.php?batch=' . $batchId);
        }
        if ($action === 'delete') {
            Timetable::deleteSlot((int)($_POST['id'] ?? 0));
            flash('Removed from the timetable. Classes already marked keep their record.');
            redirect('admin/timetable.php?batch=' . $batchId);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
        $editId = (int)($_POST['id'] ?? 0);
    }
}

$slots = $batchId ? Timetable::slots($batchId) : [];
$monday = Timetable::monday((string)($_GET['week'] ?? ''));
$week = $batchId ? Timetable::classes([$batchId], $monday, date('Y-m-d', strtotime($monday . ' +6 days'))) : [];
$summary = $batchId ? Timetable::summary($batchId) : [];
$subjects = Db::all('SELECT id, name FROM subjects ORDER BY name');
// The batch's own teachers first, then every other teacher.
$teachers = Db::all(
    "SELECT au.id, au.display_name, MAX(bt.batch_id IS NOT NULL) AS here
       FROM admin_users au LEFT JOIN batch_teachers bt ON bt.admin_user_id = au.id AND bt.batch_id = ?
      WHERE au.role = 'teacher' AND au.is_active = 1
      GROUP BY au.id, au.display_name ORDER BY here DESC, au.display_name", [$batchId]);

$pageTitle = 'Timetable';
$area      = AREA_ADMIN;
$navKey    = 'timetable';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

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

    <div class="panel">
        <div class="panel-head">Weekly timetable of <?= e((string)$batch['name']) ?></div>
        <?php if (!$slots): ?>
            <div class="panel-body"><span class="cell-sub">No classes yet. Add the first below.</span></div>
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
                                <a class="btn btn-sm" href="<?= e(url('admin/timetable.php?batch=' . $batchId . '&edit=' . (int)$s['id'])) ?>#slot">Change</a>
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

    <div class="panel" id="slot">
        <div class="panel-head"><?= $editId ? 'Change a class' : 'Add a class to the timetable' ?></div>
        <div class="panel-body">
            <form method="post" action="timetable.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save"><input type="hidden" name="batch" value="<?= $batchId ?>"><input type="hidden" name="id" value="<?= $editId ?>">
                <div class="field-row">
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
                <div class="field-row">
                    <div class="form-group">
                        <label class="form-label" for="s-teacher">Teacher</label>
                        <select id="s-teacher" name="teacher_id" class="form-control">
                            <option value="0">Any teacher of the batch</option>
                            <?php foreach ($teachers as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)$form['teacher_id'] === (int)$t['id'] ? 'selected' : '' ?>><?= e((string)$t['display_name']) ?><?= (int)$t['here'] ? '' : ' (not on this batch)' ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="s-room">Room <span class="cell-sub">optional</span></label>
                        <input type="text" id="s-room" name="room" class="form-control" maxlength="60" value="<?= e((string)$form['room']) ?>">
                    </div>
                    <div class="form-group grow-2">
                        <label class="form-label" for="s-link">Live class link <span class="cell-sub">optional: Zoom, Meet, YouTube</span></label>
                        <input type="url" id="s-link" name="live_link" class="form-control" maxlength="500" placeholder="https://" value="<?= e((string)$form['live_link']) ?>">
                    </div>
                </div>
                <div class="field-row">
                    <div class="form-group">
                        <label class="form-label" for="s-from">First day <span class="cell-sub">optional</span></label>
                        <input type="date" id="s-from" name="valid_from" class="form-control" value="<?= e((string)$form['valid_from']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="s-to">Last day <span class="cell-sub">optional</span></label>
                        <input type="date" id="s-to" name="valid_to" class="form-control" value="<?= e((string)$form['valid_to']) ?>">
                    </div>
                </div>
                <label class="check-inline"><input type="checkbox" name="is_active" value="1" <?= !empty($form['is_active']) ? 'checked' : '' ?>> <span>On (off: kept here, not shown to anyone)</span></label>
                <div style="margin-top: 12px; display: flex; gap: 8px;">
                    <button type="submit" class="btn btn-primary"><?= $editId ? 'Save changes' : 'Add class' ?></button>
                    <?php if ($editId): ?><a class="btn" href="<?= e(url('admin/timetable.php?batch=' . $batchId)) ?>">Cancel</a><?php endif; ?>
                </div>
            </form>
        </div>
    </div>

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

<?php require __DIR__ . '/../includes/footer.php'; ?>
