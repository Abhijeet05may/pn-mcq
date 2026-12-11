<?php

/**
 * Who is in one batch (lib/Batch.php, migration 042): the list, taking
 * students out (they "left" today; the record stays for attendance and
 * fees later), and putting institute students in, by ticking them or by
 * pasting roll numbers. A student may be in several batches.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$batch = Batch::find($id);
// An admin kept to some branches opens only theirs (lib/Branch.php).
if ($batch && !Branch::allows(isset($batch['branch_id']) ? (int)$batch['branch_id'] : null)) {
    $batch = null;
}
if (!$batch) {
    flash('That batch no longer exists.', 'error');
    redirect('admin/batches.php');
}
$self = 'admin/batch_students.php?id=' . $id;
$by = (int)(Auth::user()['id'] ?? 0) ?: null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'add') {
            $n = Batch::add($id, (array)($_POST['ids'] ?? []), $by);
            flash($n === 0 ? 'Nobody new was added.' : $n . ' ' . ($n === 1 ? 'student' : 'students') . ' added to ' . $batch['name'] . '.', $n ? 'success' : 'info');
        } elseif ($action === 'add_rolls') {
            $found = Batch::idsForRolls((string)($_POST['rolls'] ?? ''));
            $n = $found['ids'] ? Batch::add($id, $found['ids'], $by) : 0;
            flash($n . ' ' . ($n === 1 ? 'student' : 'students') . ' added.' . ($found['unknown']
                ? ' Not found: ' . implode(', ', array_slice($found['unknown'], 0, 20)) . (count($found['unknown']) > 20 ? ' and ' . (count($found['unknown']) - 20) . ' more' : '') . '.'
                : ''), $found['unknown'] ? 'warn' : 'success');
        } elseif ($action === 'remove') {
            $n = Batch::remove($id, (array)($_POST['ids'] ?? []));
            flash($n . ' ' . ($n === 1 ? 'student' : 'students') . ' taken out of ' . $batch['name'] . '. Their accounts and results are kept.');
        } elseif ($action === 'teacher_add') {
            Batch::addTeacher($id, (int)($_POST['teacher_id'] ?? 0), (int)($_POST['subject_id'] ?? 0), Auth::user(),
                trim((string)($_POST['starts_on'] ?? '')) ?: null, trim((string)($_POST['ends_on'] ?? '')) ?: null);
            flash('Teacher added. They see this batch\'s students on their next page.');
        } elseif ($action === 'teacher_remove') {
            Batch::removeTeacher($id, (int)($_POST['teacher_id'] ?? 0), (int)($_POST['subject_id'] ?? 0), Auth::user());
            flash('Teacher taken off this batch.');
        } elseif ($action === 'teach_self') {
            // An admin who teaches (2.7.0): only themselves, with the part.
            if (!Teaching::mayTeach()) {
                throw new InvalidArgumentException('Teaching batches is locked for you under Control access.');
            }
            Batch::addTeacher($id, (int)Auth::user()['id'], (int)($_POST['subject_id'] ?? 0), Auth::user());
            flash('You teach this batch now. Open the Teacher panel from the top bar to take its classes, attendance, homework and tests.');
        } elseif ($action === 'hand_over') {
            // Their own place, or any admin's for the super admin (2.7.0).
            $from = (int)($_POST['teacher_id'] ?? 0);
            if ($from !== (int)Auth::user()['id'] && !Auth::isSuper()) {
                throw new InvalidArgumentException('You can give only your own place.');
            }
            Batch::handOver($id, $from, (int)($_POST['subject_id'] ?? 0), (int)($_POST['to_id'] ?? 0), Auth::user());
            flash('Handed over. The teacher has the batch and its classes still to come; classes already taught keep who taught them.');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect($self . (isset($_POST['q']) && $_POST['q'] !== '' ? '&q=' . rawurlencode((string)$_POST['q']) . '&open=add' : ''));
}

$members = Batch::members($id);
$teachers = Batch::teachers($id);
// Subjects of the batch's course nobody on duty teaches (2.6.0).
$onDuty = Batch::teacherMap([$id])[$id] ?? [];
$teacherGaps = $onDuty ? Batch::subjectsWithoutTeacher($batch, $onDuty) : [];
// The super admin may put an admin who teaches on a batch too (2.7.0).
$teacherOptions = Batch::teacherOptions(Auth::isSuper());
$plainTeachers = Batch::teacherOptions();
$meId = (int)(Auth::user()['id'] ?? 0);
// The subjects of the batch's course only (2.10.5).
$subjectOptions = Subject::forBatch($batch);
// Already teaching it: every subject leaves nothing to join; some subjects leave the others (2.10.5).
$mySubjects = array_map(static fn($t) => (int)$t['subject_id'], array_filter($teachers, static fn($t) => (int)$t['admin_user_id'] === $meId));
$selfSubjects = array_diff_key($subjectOptions, array_flip($mySubjects));
$mayTeachSelf = Teaching::mayTeach() && !in_array(0, $mySubjects, true) && (!$mySubjects || $selfSubjects);
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
$candidates = Batch::candidates($id, $q, 100);

// Adding students and teachers are windows (1.95.0); a search in the window comes back with it open (?open=add).
$pageTitle = $batch['name'];
$area      = AREA_ADMIN;
$navKey    = 'batches';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .bs-sub { display: block; font-size: 12px; color: var(--text-muted); }
    .bs-bar { display: flex; gap: var(--space-2); align-items: center; flex-wrap: wrap; padding: var(--space-3) var(--space-4); border-bottom: 1px solid var(--border); }
    .bs-list { max-height: 420px; overflow: auto; }
    .bs-find { display: flex; gap: var(--space-2); }
    .bs-pick { border: 1px solid var(--border); border-radius: var(--radius); }
    .bs-pick .bs-list { max-height: 340px; }
    .bs-find input { flex: 1; min-width: 0; }
    .bs-rolls textarea { width: 100%; min-height: 90px; font-family: var(--font-mono); font-size: 13px; }
    .bs-teachers { list-style: none; margin: 0; padding: 0; }
    .bs-teachers li { display: flex; gap: var(--space-3); align-items: center; justify-content: space-between; padding: 8px 0; border-top: 1px solid var(--border); }
    .bs-teachers li:first-child { border-top: 0; }
    .bs-teachers li { flex-wrap: wrap; }
    .bs-hand { display: inline-flex; gap: 6px; align-items: center; }
    .bs-hand select { width: auto; min-width: 170px; }
</style>

<?= pp_assets() ?>
<p>
    <a class="btn btn-sm" href="<?= e(url('admin/batches.php')) ?>">← All batches</a>
    <a class="btn btn-sm" href="<?= e(url('admin/batches.php?edit=' . $id)) ?>">Edit batch</a>
</p>
<p class="cell-sub" style="margin-top: 0;">
    <?= !empty($batch['category']) ? e((string)$batch['category']) . ' · ' : '' ?><?= !empty($batch['session_label']) ? e((string)$batch['session_label']) . ' · ' : '' ?><?= count($members) ?> <?= count($members) === 1 ? 'student' : 'students' ?><?= $batch['is_active'] ? '' : ' · switched off' ?>
</p>

<?php if (Batch::teachersReady()): ?>
<div class="panel" id="teachers">
    <div class="panel-head panel-head-split"><span>Teachers <span class="cell-sub">they see this batch's students: name, roll number and marks, never a mobile or an email</span></span>
        <span style="display: flex; gap: 6px; flex-wrap: wrap;">
            <?php if ($mySubjects && Teaching::allowed()): ?><a class="btn btn-sm" href="<?= e(url('teacher/index.php')) ?>">Open the Teacher panel</a><?php endif; ?>
            <?php if ($mayTeachSelf): ?><a class="btn btn-sm" href="<?= e(url($self . '&open=teachme')) ?>#pp-teachme" data-pp="pp-teachme"><?= $mySubjects ? 'Teach another subject' : 'I will teach this batch' ?></a><?php endif; ?>
            <?php if ($teacherOptions): ?><a class="btn btn-sm btn-primary" href="<?= e(url($self . '&open=teacher')) ?>#pp-teacher" data-pp="pp-teacher">+ Add a teacher</a><?php endif; ?>
        </span></div>
    <div class="panel-body">
        <?php if ($teachers): ?>
            <ul class="bs-teachers">
                <?php foreach ($teachers as $t):
                    $isAdminRow = ($t['role'] ?? '') === ROLE_ADMIN;
                    $mayHand = $isAdminRow && $plainTeachers && ((int)$t['admin_user_id'] === $meId || Auth::isSuper()); ?>
                    <li>
                        <span><b><?= e((string)($t['display_name'] ?: $t['username'])) ?></b><?= $isAdminRow ? ' <span class="pill">admin</span>' : '' ?><?= (int)$t['admin_user_id'] === $meId ? ' <span class="pill pill-live">you</span>' : '' ?> · <?= (int)$t['subject_id'] === 0 ? 'Every subject' : e((string)($t['subject_name'] ?? 'A removed subject')) ?><?= $t['is_active'] ? '' : ' · account switched off' ?><?php if ($t['starts_on'] || $t['ends_on']): ?> <span class="cell-sub">· substitute <?= e($t['starts_on'] ? date('j M', (int)strtotime((string)$t['starts_on'])) : 'now') ?> to <?= e($t['ends_on'] ? date('j M Y', (int)strtotime((string)$t['ends_on'])) : 'open') ?><?= $t['ends_on'] && $t['ends_on'] < date('Y-m-d') ? ' (ended)' : '' ?></span><?php endif; ?></span>
                        <span style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center;">
                        <?php if ($mayHand): ?>
                            <form method="post" action="batch_students.php" class="inline-form bs-hand" data-confirm="Give this place to the teacher chosen? The batch and its classes still to come move to them.">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="hand_over">
                                <input type="hidden" name="id" value="<?= $id ?>">
                                <input type="hidden" name="teacher_id" value="<?= (int)$t['admin_user_id'] ?>">
                                <input type="hidden" name="subject_id" value="<?= (int)$t['subject_id'] ?>">
                                <select name="to_id" class="form-control" required aria-label="Teacher who takes the batch">
                                    <option value=""><?= (int)$t['admin_user_id'] === $meId ? 'Give my place to…' : 'Give their place to…' ?></option>
                                    <?php foreach ($plainTeachers as $ptid => $ptname): ?><option value="<?= (int)$ptid ?>"><?= e($ptname) ?></option><?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-sm">Hand over</button>
                            </form>
                        <?php endif; ?>
                        <form method="post" action="batch_students.php" class="inline-form" onsubmit="return confirm('Take this teacher off the batch?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="teacher_remove">
                            <input type="hidden" name="id" value="<?= $id ?>">
                            <input type="hidden" name="teacher_id" value="<?= (int)$t['admin_user_id'] ?>">
                            <input type="hidden" name="subject_id" value="<?= (int)$t['subject_id'] ?>">
                            <button type="submit" class="btn btn-sm btn-danger">Take off</button>
                        </form>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="cell-sub" style="margin-top: 0;">No teacher yet.</p>
        <?php endif; ?>
        <?php if ($teacherGaps): ?>
            <div class="notice notice-warn" style="margin: 8px 0 0;">No teacher for <?= e(implode(', ', $teacherGaps)) ?>, which <?= e(Course::label((string)$batch['category'])) ?> teaches. Add one with + Add a teacher.</div>
        <?php endif; ?>
        <?php if ($teacherOptions): ?>
          <?= pp_open('teacher', 'Add a teacher to ' . $batch['name'], 'For one subject or every subject; a substitute for some days only.', false, 'wide') ?>
            <form method="post" action="batch_students.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="teacher_add">
                <input type="hidden" name="id" value="<?= $id ?>">
              <div class="pp-body"><div class="pp-grid">
                <div class="form-group">
                    <label class="form-label" for="bt-teacher">Teacher</label>
                    <select id="bt-teacher" name="teacher_id" class="form-control" required>
                        <option value="">Choose…</option>
                        <?php foreach ($teacherOptions as $tid => $tname): ?><option value="<?= (int)$tid ?>"><?= e($tname) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="bt-subject">Subject</label>
                    <select id="bt-subject" name="subject_id" class="form-control">
                        <option value="0">Every subject</option>
                        <?php foreach ($subjectOptions as $sid => $sname): ?><option value="<?= (int)$sid ?>"><?= e($sname) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <?php if (Batch::teacherDatesReady()): ?>
                    <div class="form-group"><label class="form-label" for="bt-from">From <span class="cell-sub">substitute only</span></label><input type="date" id="bt-from" name="starts_on" class="form-control"></div>
                    <div class="form-group"><label class="form-label" for="bt-to">Until</label><input type="date" id="bt-to" name="ends_on" class="form-control"></div>
                <?php endif; ?>
              </div></div>
              <div class="pp-foot"><a class="btn pp-close" href="<?= e(url($self)) ?>">Cancel</a><button type="submit" class="btn btn-primary">Add teacher</button></div>
            </form>
          <?= pp_close() ?>
        <?php else: ?>
            <p class="cell-sub">No teacher accounts yet. Add one under <a href="<?= e(url('admin/staff.php')) ?>">Staff</a> with the role Teacher<?= $mayTeachSelf ? ', or teach it yourself' : '' ?>.</p>
        <?php endif; ?>
        <?php if ($mayTeachSelf): ?>
          <?= pp_open('teachme', ($mySubjects ? 'Teach another subject of ' : 'I will teach ') . $batch['name'], 'You join it as its teacher and work in the Teacher panel: its classes, attendance, homework, class tests and DPPs. Your admin pages stay as they are.', false) ?>
            <form method="post" action="batch_students.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="teach_self">
                <input type="hidden" name="id" value="<?= $id ?>">
              <div class="pp-body">
                <div class="form-group">
                    <label class="form-label" for="tm-subject">Subject</label>
                    <select id="tm-subject" name="subject_id" class="form-control">
                        <?php if (!$mySubjects): ?><option value="0">Every subject</option><?php endif; ?>
                        <?php foreach ($selfSubjects as $sid => $sname): ?><option value="<?= (int)$sid ?>"><?= e($sname) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <p class="cell-sub" style="margin: 0;">When a teacher comes, give them your place with Hand over: the batch and its classes still to come move to them.</p>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="<?= e(url($self)) ?>">Cancel</a><button type="submit" class="btn btn-primary">I will teach it</button></div>
            </form>
          <?= pp_close() ?>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

    <div class="panel">
        <div class="panel-head panel-head-split"><span>In this batch</span><a class="btn btn-sm btn-primary" href="<?= e(url($self . '&open=add')) ?>#pp-add" data-pp="pp-add">+ Add students</a></div>
        <?php if (!$members): ?>
            <div class="panel-body"><div class="empty-state"><strong>Nobody yet</strong>Press Add students.</div></div>
        <?php else: ?>
            <form method="post" action="batch_students.php" id="bs-remove" onsubmit="return confirm('Take the ticked students out of this batch? Their accounts and results are kept.');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="remove">
                <input type="hidden" name="id" value="<?= $id ?>">
                <div class="bs-bar">
                    <label class="check-inline"><input type="checkbox" id="bs-all-in"><span>All</span></label>
                    <button type="submit" class="btn btn-sm btn-danger">Take out of the batch</button>
                </div>
                <div class="table-wrap bs-list">
                    <table class="table">
                        <thead><tr><th style="width: 36px;"></th><th>Student</th><th>Joined</th></tr></thead>
                        <tbody>
                        <?php foreach ($members as $m): ?>
                            <tr>
                                <td><input type="checkbox" name="ids[]" value="<?= (int)$m['id'] ?>" class="bs-in" aria-label="<?= e('Select ' . $m['name']) ?>"></td>
                                <td>
                                    <a href="<?= e(url('admin/student_edit.php?id=' . (int)$m['id'])) ?>"><?= e((string)$m['name']) ?></a>
                                    <span class="bs-sub">Roll <?= e((string)$m['roll_no']) ?><?= (int)$m['is_main'] === 1 ? '' : ' · main batch elsewhere' ?><?= $m['is_active'] ? '' : ' · account switched off' ?></span>
                                </td>
                                <td><?= e(date('j M Y', (int)strtotime((string)$m['joined_at']))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </form>
        <?php endif; ?>
    </div>

    <?= pp_open('add', 'Add students to ' . $batch['name'], 'Institute students only. A student may be in several batches.', false, 'xwide') ?>
      <div class="pp-body">
      <div class="pp-cols"><div class="pp-col">
            <span class="form-label" style="margin: 0;">Find and tick</span>
            <form method="get" action="batch_students.php" class="bs-find">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="open" value="add">
                <label class="visually-hidden" for="bs-q">Name or roll number</label>
                <input type="search" id="bs-q" name="q" class="form-control" value="<?= e($q) ?>" placeholder="Name or roll number">
                <button type="submit" class="btn">Find</button>
            </form>
            <?php if (!$candidates): ?>
                <span class="cell-sub"><?= $q !== '' ? 'Nobody matches, or they are in this batch already.' : 'Every institute student is in this batch already.' ?></span>
            <?php else: ?>
                <form method="post" action="batch_students.php" class="bs-pick">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <input type="hidden" name="q" value="<?= e($q) ?>">
                    <div class="bs-bar">
                        <label class="check-inline"><input type="checkbox" id="bs-all-out"><span>All shown</span></label>
                        <button type="submit" class="btn btn-sm btn-primary">Add to the batch</button>
                    </div>
                    <div class="table-wrap bs-list">
                        <table class="table">
                            <tbody>
                            <?php foreach ($candidates as $c): ?>
                                <tr>
                                    <td style="width: 36px;"><input type="checkbox" name="ids[]" value="<?= (int)$c['id'] ?>" class="bs-out" aria-label="<?= e('Select ' . $c['name']) ?>"></td>
                                    <td><?= e((string)$c['name']) ?><span class="bs-sub">Roll <?= e((string)$c['roll_no']) ?><?= $c['is_active'] ? '' : ' · switched off' ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </form>
                <?php if (count($candidates) >= 100): ?><span class="cell-sub">The first 100 are shown. Search to narrow the list.</span><?php endif; ?>
            <?php endif; ?>
      </div><div class="pp-col bs-rolls">
            <span class="form-label" style="margin: 0;">Or by roll number</span>
                <form method="post" action="batch_students.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_rolls">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <label class="form-label" for="bs-rolls">One per line, or separated by commas</label>
                    <textarea id="bs-rolls" name="rolls" class="form-control" rows="8" placeholder="PN2027001&#10;PN2027002"></textarea>
                    <p style="margin: var(--space-2) 0 0;"><button type="submit" class="btn btn-primary">Add these</button></p>
                </form>
      </div></div>
      </div>
      <div class="pp-foot"><a class="btn pp-close" href="<?= e(url($self)) ?>">Done</a></div>
    <?= pp_close() ?>

<script>
(function () {
    function tickAll(boxId, cls) {
        var all = document.getElementById(boxId);
        if (!all) return;
        all.addEventListener('change', function () {
            document.querySelectorAll('.' + cls).forEach(function (cb) { cb.checked = all.checked; });
        });
    }
    tickAll('bs-all-in', 'bs-in');
    tickAll('bs-all-out', 'bs-out');
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
