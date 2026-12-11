<?php

/**
 * Batches: the classes students sit in (lib/Batch.php, migration 042).
 * Each has an optional course, session and dates; a student may be in
 * several. Who is in a batch is on admin/batch_students.php.
 *
 * Deleting a batch leaves its students in place; it never deletes an
 * account. One whose main batch it was moves to another of theirs.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);

$errors = [];
$editId = (int)($_GET['edit'] ?? 0);
$edit = $editId > 0 ? Batch::find($editId) : null;
// An admin kept to some branches touches only theirs (lib/Branch.php).
if ($edit && !Branch::allows(isset($edit['branch_id']) ? (int)$edit['branch_id'] : null)) {
    $edit = null;
    $editId = 0;
}
$branchesOn = Branch::on();
$blank = ['name' => '', 'category' => '', 'session_label' => '', 'starts_on' => '', 'ends_on' => '', 'description' => '', 'is_active' => 1]
    + ($branchesOn ? ['branch_id' => ''] : []);
$form = $edit ? array_merge($blank, array_intersect_key(array_map(static fn($v) => $v ?? '', $edit), $blank)) : $blank;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);
    try {
        if ($id > 0 && ($b = Batch::find($id)) && !Branch::allows(isset($b['branch_id']) ? (int)$b['branch_id'] : null)) {
            throw new InvalidArgumentException('That batch belongs to another branch.');
        }
        if ($action === 'save') {
            $form = array_merge($blank, array_intersect_key($_POST, $blank));
            $form['is_active'] = !empty($_POST['is_active']) ? 1 : 0;
            Batch::save($form, $id);
            flash($id > 0 ? 'Batch saved.' : 'Batch added. Put students in it with Students.');
            redirect('admin/batches.php');
        }
        if ($action === 'delete' && $id > 0) {
            Batch::delete($id);
            flash('Batch deleted. Its students are kept.');
            redirect('admin/batches.php');
        }
        redirect('admin/batches.php');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
        $editId = $id;
    }
}

$batches = Batch::all();
// Who teaches each batch now (2.6.0), and the filter for active batches nobody teaches.
$teacherMap = Batch::teacherMap(array_map(static fn($b) => (int)$b['id'], $batches));
$teachersOn = Batch::teachersReady();
$noTeacher = $teachersOn ? array_values(array_filter($batches, static fn($b) => (int)$b['is_active'] === 1 && empty($teacherMap[(int)$b['id']]))) : [];
$show = ($_GET['show'] ?? '') === 'noteacher' && $teachersOn ? 'noteacher' : '';
$listed = $show === 'noteacher' ? $noTeacher : $batches;
$courses = Course::all();
$ready = Batch::ready();
$fmtDate = static fn(?string $d): string => $d ? date('j M Y', (int)strtotime($d)) : '';
// The form is a window (1.93.0): open while a batch is being changed, or a save came back refused.
$formOpen = ($errors && ($_POST['action'] ?? '') === 'save') || ($_SERVER['REQUEST_METHOD'] === 'GET' && $editId > 0);

$pageTitle = 'Batches';
$area      = AREA_ADMIN;
$navKey    = 'batches';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .bt-sub { display: block; font-size: 12px; color: var(--text-muted); margin-top: 2px; }
    .bt-badge { display: inline-block; font-size: 11px; font-weight: 700; padding: 1px 7px; border-radius: var(--radius-pill); background: var(--accent-soft); color: var(--accent); margin-left: 6px; vertical-align: 1px; }
    .bt-form .form-group { min-width: 160px; }
    .bt-tabs { display: flex; flex-wrap: wrap; gap: 6px; padding: 10px 12px; border-bottom: 1px solid var(--border); }
    .bt-tabs a { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: var(--radius-pill); border: 1px solid var(--border); color: var(--text-secondary); text-decoration: none; font-size: 13px; }
    .bt-tabs a.is-on { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); }
    .bt-tabs a b { font-weight: 700; }
    .bt-tabs a.is-warn b { color: var(--state-warning); }
    .bt-teachers { list-style: none; margin: 0; padding: 0; display: grid; gap: 2px; font-size: 13px; }
    .bt-teachers .cell-sub { font-size: 12px; }
    .bt-gap { display: block; font-size: 12px; color: var(--state-warning); margin-top: 3px; }
</style>

<?= pp_assets() ?>
<?php if (!empty($_GET['teach']) && Teaching::mayTeach()): ?>
    <div class="notice notice-info">To teach a batch yourself, open it below and press <b>I will teach this batch</b>. Then the Teacher panel button at the top takes you to its classes, attendance, homework and tests.</div>
<?php endif; ?>
<div class="ps-head">
    <a class="btn btn-sm" href="<?= e(url('admin/students.php')) ?>">← Back to students</a>
    <span class="grow"></span>
    <a class="btn btn-primary" href="batches.php?open=batch#pp-batch"<?= $editId > 0 ? '' : ' data-pp="pp-batch"' ?>>+ Add a batch</a>
</div>

<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<?php if (!$ready): ?>
    <div class="notice notice-warn">The database update for this version has not run yet (migration 042), so course, session and dates cannot be saved, and a student is in one batch only. Run pn_db_update.php.</div>
<?php endif; ?>

<?= pp_open('batch', $editId > 0 ? 'Change batch' : 'Add a batch', 'A class students sit in: its course, session and dates.', $formOpen, 'wide') ?>
        <form method="post" action="batches.php<?= $editId > 0 ? '?edit=' . $editId : '' ?>" class="bt-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= $editId ?>">
          <div class="pp-body">
            <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
            <div class="pp-grid">
                <div class="form-group grow-2">
                    <label class="form-label" for="b-name">Name</label>
                    <input type="text" id="b-name" name="name" class="form-control" maxlength="80" required placeholder="JEE 2027 Morning" value="<?= e((string)$form['name']) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="b-course">Course <span class="cell-sub">optional</span></label>
                    <select id="b-course" name="category" class="form-control">
                        <option value="">Any course</option>
                        <?php foreach ($courses as $c): ?>
                            <option value="<?= e((string)$c['name']) ?>" <?= (string)$form['category'] === (string)$c['name'] ? 'selected' : '' ?>><?= e(Course::pickerLabel($c)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="b-session">Session <span class="cell-sub">optional</span></label>
                    <input type="text" id="b-session" name="session_label" class="form-control" maxlength="40" placeholder="2026-27" value="<?= e((string)$form['session_label']) ?>">
                </div>
                <?php if ($branchesOn): ?>
                    <div class="form-group">
                        <label class="form-label" for="b-branch">Branch</label>
                        <select id="b-branch" name="branch_id" class="form-control">
                            <?php if (!Branch::limited()): ?><option value="">No branch</option><?php endif; ?>
                            <?php foreach (Branch::options() as $brId => $brName): ?>
                                <option value="<?= (int)$brId ?>" <?= (int)$form['branch_id'] === $brId ? 'selected' : '' ?>><?= e($brName) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            </div>
            <div class="pp-grid">
                <div class="form-group">
                    <label class="form-label" for="b-start">Starts</label>
                    <input type="date" id="b-start" name="starts_on" class="form-control" value="<?= e((string)$form['starts_on']) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="b-end">Ends</label>
                    <input type="date" id="b-end" name="ends_on" class="form-control" value="<?= e((string)$form['ends_on']) ?>">
                </div>
            </div>
                <div class="form-group">
                    <label class="form-label" for="b-desc">Note for staff <span class="cell-sub">optional</span></label>
                    <input type="text" id="b-desc" name="description" class="form-control" maxlength="255" placeholder="Mon, Wed, Fri · 7 to 9 am" value="<?= e((string)$form['description']) ?>">
                </div>
                <label class="check-inline">
                    <input type="checkbox" name="is_active" value="1" <?= (int)$form['is_active'] === 1 ? 'checked' : '' ?>>
                    <span>Active: students can be put in it</span>
                </label>
          </div>
          <div class="pp-foot"><a class="btn pp-close" href="batches.php">Cancel</a><button type="submit" class="btn btn-primary"><?= $editId > 0 ? 'Save changes' : 'Add batch' ?></button></div>
        </form>
<?= pp_close() ?>

<div class="panel">
    <?php if ($teachersOn && $batches): ?>
        <nav class="bt-tabs" aria-label="Show">
            <a href="batches.php"<?= $show === '' ? ' class="is-on" aria-current="page"' : '' ?>>All batches <b><?= count($batches) ?></b></a>
            <a href="batches.php?show=noteacher" class="<?= $show === 'noteacher' ? 'is-on' : '' ?><?= $noTeacher ? ' is-warn' : '' ?>"<?= $show === 'noteacher' ? ' aria-current="page"' : '' ?>>No teacher <b><?= count($noTeacher) ?></b></a>
        </nav>
    <?php endif; ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Batch</th><th>Session and dates</th><?php if ($teachersOn): ?><th>Teachers</th><?php endif; ?><th class="num">Students</th><th>Status</th><th class="actions">Actions</th></tr>
            </thead>
            <tbody>
                <?php if (!$batches): ?>
                    <tr><td colspan="6"><div class="empty-state"><strong>No batches yet</strong>Press Add a batch, or let a CSV import create them.</div></td></tr>
                <?php elseif (!$listed): ?>
                    <tr><td colspan="6"><div class="empty-state"><strong>Every active batch has a teacher</strong><a href="batches.php">Show all batches</a></div></td></tr>
                <?php endif; ?>
                <?php foreach ($listed as $b):
                    $dates = match (true) {
                        !empty($b['starts_on']) && !empty($b['ends_on']) => $fmtDate($b['starts_on']) . ' – ' . $fmtDate($b['ends_on']),
                        !empty($b['starts_on']) => 'From ' . $fmtDate($b['starts_on']),
                        !empty($b['ends_on']) => 'Until ' . $fmtDate($b['ends_on']),
                        default => '',
                    }; ?>
                    <tr>
                        <td class="cell-main">
                            <?= e($b['name']) ?><?php if (!empty($b['category'])): ?><span class="bt-badge" title="<?= e((string)$b['category']) ?>"><?= e(Course::label((string)$b['category'])) ?></span><?php endif; ?>
                            <?php if (!empty($b['description'])): ?><span class="bt-sub"><?= e((string)$b['description']) ?></span><?php endif; ?>
                            <?php if ($branchesOn && !empty($b['branch_id'])): ?><span class="bt-sub">Branch: <?= e(Branch::name((int)$b['branch_id'])) ?></span><?php endif; ?>
                        </td>
                        <td>
                            <?= e((string)($b['session_label'] ?? '')) ?: '<span class="cell-sub">—</span>' ?>
                            <?php if ($dates !== ''): ?><span class="bt-sub"><?= e($dates) ?></span><?php endif; ?>
                        </td>
                        <?php if ($teachersOn):
                            $bTeachers = $teacherMap[(int)$b['id']] ?? [];
                            $gaps = $bTeachers ? Batch::subjectsWithoutTeacher($b, $bTeachers) : []; ?>
                            <td>
                                <?php if ($bTeachers): ?>
                                    <ul class="bt-teachers">
                                        <?php foreach ($bTeachers as $t): ?>
                                            <li><?= e($t['name']) ?> <span class="cell-sub">· <?= $t['subject_id'] === 0 ? 'Every subject' : e((string)($t['subject_name'] ?? 'A removed subject')) ?></span></li>
                                        <?php endforeach; ?>
                                    </ul>
                                    <?php if ($gaps): ?><span class="bt-gap">No teacher for <?= e(implode(', ', $gaps)) ?></span><?php endif; ?>
                                <?php else: ?>
                                    <a class="pill pill-warn" href="<?= e(url('admin/batch_students.php?id=' . (int)$b['id'] . '&open=teacher')) ?>#teachers" title="Add a teacher to this batch">No teacher</a>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <td class="num">
                            <a href="<?= e(url('admin/batch_students.php?id=' . (int)$b['id'])) ?>"><?= (int)$b['student_count'] ?></a>
                        </td>
                        <td>
                            <?php if ($b['is_active']): ?>
                                <span class="pill pill-ok">Active</span>
                            <?php else: ?>
                                <span class="pill pill-warn">Switched off</span>
                            <?php endif; ?>
                        </td>
                        <td class="actions">
                            <div class="actions-wrap">
                                <a class="btn btn-sm" href="<?= e(url('admin/batch_students.php?id=' . (int)$b['id'])) ?>">Students</a>
                                <?php if ($teachersOn): ?><a class="btn btn-sm" href="<?= e(url('admin/batch_students.php?id=' . (int)$b['id'])) ?>#teachers">Teachers</a><?php endif; ?>
                                <a class="btn btn-sm" href="batches.php?edit=<?= (int)$b['id'] ?>">Edit</a>
                                <?php if (Ai::enabled()): ?>
                                    <button type="button" class="btn btn-sm js-ai-batch" data-id="<?= (int)$b['id'] ?>">AI summary</button>
                                <?php endif; ?>
                                <form method="post" action="batches.php" class="inline-form"
                                      onsubmit="return confirm('Delete this batch? Its students are kept.');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="panel" id="ai-batch-panel" hidden>
    <div class="panel-head">AI summary <span class="cell-sub">last 60 days · check the numbers before acting</span></div>
    <div class="panel-body" id="ai-batch-out" style="white-space: pre-wrap;"></div>
</div>

<script>
document.querySelectorAll('.js-ai-batch').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var panel = document.getElementById('ai-batch-panel');
        var out = document.getElementById('ai-batch-out');
        var fd = new FormData();
        fd.append('_csrf', <?= json_encode(csrf_token()) ?>);
        fd.append('action', 'batch_summary');
        fd.append('batch_id', btn.getAttribute('data-id'));
        btn.disabled = true;
        panel.hidden = false;
        out.textContent = 'The AI is reading the batch\'s results…';
        panel.scrollIntoView({ behavior: 'smooth' });
        fetch(<?= json_encode(url('admin/ai_tools.php')) ?>, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { ok: false, error: 'Could not reach the server.' }; })
            .then(function (res) { btn.disabled = false; out.textContent = res.ok ? res.text : res.error; });
    });
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
