<?php
/**
 * A teacher's homework (lib/Homework.php, Phase 2.2): set work for one of
 * their batches, with an optional sheet, a due time and marks; see how many
 * handed it in and how many wait to be checked. Every teacher of a batch
 * sees its work and may check it; only who set it changes or deletes it.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_TEACHER);
Features::guard('homework');

$me = Auth::user();
$tid = (int)$me['id'];
$errors = [];
$batches = array_filter(Batch::ofTeacher($tid), static fn($b) => (int)$b['is_active'] === 1);
$blank = ['batch_id' => 0, 'subject_id' => 0, 'title' => '', 'instructions' => '', 'due' => date('Y-m-d', strtotime('+2 days')) . 'T21:00', 'allow_late' => 1, 'max_marks' => '', 'student_ids' => []];
$form = $blank;
$editId = (int)($_GET['edit'] ?? 0);
$editing = $editId ? Homework::forTeacher($tid, $editId) : null;
if ($editing && (int)$editing['created_by_id'] !== $tid) {
    $editing = null;
}
if ($editing) {
    $form = ['batch_id' => (int)$editing['batch_id'], 'subject_id' => (int)$editing['subject_id'], 'title' => (string)$editing['title'],
        'instructions' => (string)$editing['instructions'], 'due' => date('Y-m-d\TH:i', (int)strtotime((string)$editing['due_at'])),
        'allow_late' => (int)$editing['allow_late'], 'max_marks' => $editing['max_marks'] !== null ? Homework::num((float)$editing['max_marks']) : '',
        'student_ids' => Homework::studentIds((int)$editing['id'])];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $errors[] = 'The sheet is larger than this server takes (' . Notes::size(Homework::maxBytes()) . '). Nothing was saved.';
    } else {
        csrf_check();
        $action = (string)($_POST['action'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        try {
            if ($action === 'save') {
                $form = array_merge($blank, array_intersect_key($_POST, $blank), ['allow_late' => empty($_POST['allow_late']) ? 0 : 1,
                    'student_ids' => array_map('intval', (array)($_POST['student_ids'] ?? []))]);
                if ($id > 0) {
                    Homework::update($tid, $id, $form);
                    flash('Homework changed.');
                } else {
                    Homework::create($me, $form, $_FILES['sheet'] ?? null);
                    flash('Homework set. The batch\'s students see it under Homework.');
                }
                redirect('teacher/homework.php');
            }
            if ($action === 'close' || $action === 'open') {
                Homework::setOpen($tid, $id, $action === 'open');
                flash($action === 'open' ? 'Open again for handing in.' : 'Closed: no more handing in.');
                redirect('teacher/homework.php');
            }
            if ($action === 'delete') {
                Homework::delete($tid, $id);
                flash('Deleted, with everything handed in for it.');
                redirect('teacher/homework.php');
            }
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        } catch (RuntimeException $e) {
            $errors[] = error_text($e);
        }
        if ($id > 0) {
            $editing = Homework::forTeacher($tid, $id);
        }
    }
}

$mySubjects = Teacher::subjects($tid);
$subjects = Db::all('SELECT id, name FROM subjects ORDER BY name');
if ($mySubjects !== null) {
    $subjects = array_values(array_filter($subjects, static fn($s) => in_array((int)$s['id'], $mySubjects, true)));
} elseif ($batches) {
    // Teaching every subject: the subjects their batches' courses teach (2.10.5), keeping one already chosen.
    $taught = [];
    foreach ($batches as $b) {
        $taught += Subject::forBatch((int)$b['id']);
    }
    $subjects = array_values(array_filter($subjects, static fn($s) => isset($taught[(int)$s['id']]) || (int)$s['id'] === (int)$form['subject_id']));
}
// Which batches each subject is for (its course teaches it), so the list follows the batch chosen (2.10.5).
$subjectFor = [];
foreach ($batches as $b) {
    foreach (array_keys(Subject::forBatch((int)$b['id'])) as $sjId) {
        $subjectFor[$sjId][] = (int)$b['id'];
    }
}
$list = Homework::listForTeacher($tid);
// Each batch's students, for "Only some students" (migration 067).
$rosters = [];
foreach ($batches as $b) {
    if (!$editing || (int)$b['id'] === (int)$form['batch_id']) {
        $rosters[(int)$b['id']] = ['name' => (string)$b['name'], 'students' => Batch::members((int)$b['id'])];
    }
}

// The form is a window (1.94.0): open while homework is being changed, or a save came back refused
// (a sheet too large for the server arrives with no action at all).
$formOpen = ($errors && ($_POST['action'] ?? 'save') === 'save') || ($_SERVER['REQUEST_METHOD'] === 'GET' && $editing !== null);

$pageTitle = 'Homework';
$area      = AREA_TEACHER;
$navKey    = 'teacher-homework';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<?php if ($batches): ?>
<?= pp_open('homework', $editing ? 'Change homework' : 'Set homework for one of your batches', 'Students hand in photos or a PDF, or write the answer, until the due time.', $formOpen, 'xwide') ?>
            <form method="post" action="homework.php" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="<?= $editing ? (int)$editing['id'] : 0 ?>">
              <div class="pp-body">
                <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
              <div class="pp-cols"><div class="pp-col">
                <div class="pp-grid">
                    <div class="form-group">
                        <label class="form-label" for="h-batch">Batch</label>
                        <select id="h-batch" name="batch_id" class="form-control" required <?= $editing ? 'disabled' : '' ?>>
                            <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                        </select>
                        <?php if ($editing): ?><input type="hidden" name="batch_id" value="<?= (int)$form['batch_id'] ?>"><?php endif; ?>
                    </div>
                    <?php if (count($subjects) > 1 || $mySubjects === null): ?>
                        <div class="form-group">
                            <label class="form-label" for="h-subject">Subject <span class="cell-sub">optional</span></label>
                            <select id="h-subject" name="subject_id" class="form-control">
                                <option value="0">—</option>
                                <?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>" data-for="<?= e(implode(',', $subjectFor[(int)$s['id']] ?? [])) ?>" <?= (int)$form['subject_id'] === (int)$s['id'] ? 'selected' : '' ?>><?= e((string)$s['name']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <script>
                            // Only the subjects the chosen batch's course teaches; with one, it is chosen (2.10.5).
                            (function () {
                                var batch = document.getElementById('h-batch'), subj = document.getElementById('h-subject');
                                if (!batch || !subj) return;
                                function sync(first) {
                                    var shown = [];
                                    [].forEach.call(subj.options, function (o) {
                                        if (o.value === '0') return;
                                        var f = o.getAttribute('data-for') || '';
                                        var on = f === '' || f.split(',').indexOf(batch.value) !== -1;
                                        o.hidden = !on;
                                        o.disabled = !on;
                                        if (on) shown.push(o);
                                    });
                                    var cur = subj.options[subj.selectedIndex];
                                    if (cur && cur.disabled) subj.value = '0';
                                    if (shown.length === 1 && subj.value === '0' && (!first || <?= $editing ? 'false' : 'true' ?>)) subj.value = shown[0].value;
                                }
                                batch.addEventListener('change', function () { sync(false); });
                                sync(true);
                            })();
                        </script>
                    <?php elseif ($subjects): ?>
                        <input type="hidden" name="subject_id" value="<?= (int)$subjects[0]['id'] ?>">
                    <?php endif; ?>
                </div>
                    <div class="form-group">
                        <label class="form-label" for="h-title">Title</label>
                        <input type="text" id="h-title" name="title" class="form-control" maxlength="160" required placeholder="NCERT exercise 3.1, questions 1 to 10" value="<?= e((string)$form['title']) ?>">
                    </div>
                <div class="form-group">
                    <label class="form-label" for="h-ins">What to do <span class="cell-sub">optional</span></label>
                    <textarea id="h-ins" name="instructions" class="form-control" rows="3" maxlength="5000" placeholder="Solve in your notebook and hand in a clear photo of each page."><?= e((string)$form['instructions']) ?></textarea>
                </div>
                <div class="pp-grid">
                    <div class="form-group">
                        <label class="form-label" for="h-due">Due</label>
                        <input type="datetime-local" id="h-due" name="due" class="form-control" required value="<?= e((string)$form['due']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="h-marks">Marks out of <span class="cell-sub">optional</span></label>
                        <input type="number" id="h-marks" name="max_marks" class="form-control" min="1" max="1000" step="0.5" value="<?= e((string)$form['max_marks']) ?>">
                    </div>
                    <?php if (!$editing): ?>
                        <div class="form-group">
                            <label class="form-label" for="h-sheet">Sheet <span class="cell-sub">optional: PDF, Word or a picture, up to <?= e(Notes::size(Homework::maxBytes())) ?></span></label>
                            <input type="file" id="h-sheet" name="sheet" class="form-control" accept=".pdf,.docx,.jpg,.jpeg,.png,.webp">
                        </div>
                    <?php endif; ?>
                </div>
                <label class="check-inline"><input type="checkbox" name="allow_late" value="1" <?= !empty($form['allow_late']) ? 'checked' : '' ?>> <span>Take it after the due time, marked late (off: handing in stops then)</span></label>
              </div><div class="pp-col">
                <?php if (Homework::assignReady() && $rosters):
                    require_once __DIR__ . '/../includes/pick_students.php';
                    pick_students($rosters, (array)$form['student_ids'], 'Leave all unticked for everyone in the batch. Ticked students must be in the batch chosen above.');
                endif; ?>
              </div></div>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('teacher/homework.php')) ?>">Cancel</a><button type="submit" class="btn btn-primary"><?= $editing ? 'Save changes' : 'Set homework' ?></button></div>
            </form>
<?= pp_close() ?>
<?php endif; ?>

<div class="panel">
    <div class="panel-head panel-head-split"><span>Homework in your batches</span><?php if ($batches): ?><a class="btn btn-sm btn-primary" href="homework.php?open=homework#pp-homework"<?= $editing ? '' : ' data-pp="pp-homework"' ?>>+ Set homework</a><?php else: ?><span class="cell-sub">You have no batch yet.</span><?php endif; ?></div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub">None yet.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Homework</th><th>Batch</th><th>Due</th><th>Handed in</th><th>To check</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($list as $h):
                    $mine = (int)$h['created_by_id'] === $tid;
                    $over = strtotime((string)$h['due_at']) < time(); ?>
                    <tr>
                        <td class="cell-main">
                            <a href="<?= e(url('teacher/homework_view.php?id=' . (int)$h['id'])) ?>"><?= e((string)$h['title']) ?></a>
                            <span class="cell-sub" style="display: block;">
                                <?= e(implode(' · ', array_filter([(string)($h['subject_name'] ?? ''), $mine ? '' : 'Set by ' . (string)($h['teacher_name'] ?? 'staff'), $h['file_name'] ? 'Sheet attached' : '']))) ?>
                            </span>
                        </td>
                        <td><?= e((string)$h['batch_name']) ?></td>
                        <td><?= e(fmt_datetime((string)$h['due_at'])) ?><?php if ((int)$h['is_active'] !== 1): ?> <span class="pill">closed</span><?php elseif ($over): ?> <span class="pill"><?= (int)$h['allow_late'] ? 'late taken' : 'over' ?></span><?php endif; ?></td>
                        <td><?= (int)$h['handed_in'] ?> / <?= (int)$h['students'] ?></td>
                        <td><?= (int)$h['to_check'] > 0 ? '<span class="pill pill-warn">' . (int)$h['to_check'] . '</span>' : '<span class="cell-sub">0</span>' ?></td>
                        <td class="actions">
                            <a class="btn btn-sm btn-primary" href="<?= e(url('teacher/homework_view.php?id=' . (int)$h['id'])) ?>">Check</a>
                            <?php if ($mine): ?>
                                <a class="btn btn-sm" href="<?= e(url('teacher/homework.php?edit=' . (int)$h['id'])) ?>">Change</a>
                                <form method="post" action="homework.php" class="inline-form">
                                    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$h['id'] ?>">
                                    <input type="hidden" name="action" value="<?= (int)$h['is_active'] === 1 ? 'close' : 'open' ?>">
                                    <button type="submit" class="btn btn-sm"><?= (int)$h['is_active'] === 1 ? 'Close' : 'Open' ?></button>
                                </form>
                                <form method="post" action="homework.php" class="inline-form" onsubmit="return confirm('Delete this homework and everything handed in for it?');">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$h['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
