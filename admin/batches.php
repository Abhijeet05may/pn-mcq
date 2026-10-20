<?php

/**
 * Batches: the class groups students are filed under.
 *
 * Deleting a batch leaves its students in place with no batch; it never
 * deletes an account.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);

    try {
        if ($action === 'save') {
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 80);
            if ($name === '') {
                throw new RuntimeException('A batch needs a name.');
            }
            $data = ['name' => $name, 'is_active' => !empty($_POST['is_active']) ? 1 : 0];
            try {
                if ($id > 0) {
                    Db::update('batches', $data, 'id = ?', [$id]);
                    flash('Batch saved.');
                } else {
                    Db::insert('batches', $data);
                    flash('Batch added.');
                }
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    throw new RuntimeException('There is already a batch with that name.');
                }
                throw $e;
            }
        }

        if ($action === 'delete' && $id > 0) {
            Db::run('DELETE FROM batches WHERE id = ?', [$id]);
            flash('Batch deleted. Its students are kept, with no batch.');
        }

        redirect('admin/batches.php');
    } catch (RuntimeException $e) {
        if ($e instanceof PDOException) {
            throw $e;
        }
        $errors[] = $e->getMessage();
    }
}

$batches = Db::all(
    'SELECT b.*, (SELECT COUNT(*) FROM students s WHERE s.batch_id = b.id) AS student_count
       FROM batches b ORDER BY b.name'
);

$pageTitle = 'Batches';
$area      = AREA_ADMIN;
$navKey    = 'students';
require __DIR__ . '/../includes/header.php';
?>

<p><a class="btn btn-sm" href="<?= e(url('admin/students.php')) ?>">← Back to students</a></p>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-head">Add a batch</div>
    <div class="panel-body">
        <form method="post" action="batches.php" class="field-row" id="batch-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" id="b-id" value="">
            <div class="form-group grow-2">
                <label class="form-label" for="b-name">Name</label>
                <input type="text" id="b-name" name="name" class="form-control" maxlength="80" required placeholder="JEE 2027 Morning">
            </div>
            <div class="form-group col-auto">
                <label class="form-label">In use</label>
                <label class="check-inline">
                    <input type="checkbox" id="b-active" name="is_active" value="1" checked>
                    <span>Active</span>
                </label>
            </div>
            <div class="form-group col-auto">
                <button type="submit" class="btn btn-primary" id="b-save">Add batch</button>
                <button type="button" class="btn is-hidden" id="b-cancel">Cancel</button>
            </div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Batch</th><th class="num">Students</th><th>Status</th><th class="actions">Actions</th></tr>
            </thead>
            <tbody>
                <?php if (!$batches): ?>
                    <tr><td colspan="4"><div class="empty-state"><strong>No batches yet</strong>Add one above, or let a CSV import create them.</div></td></tr>
                <?php endif; ?>
                <?php foreach ($batches as $b): ?>
                    <tr>
                        <td class="cell-main"><?= e($b['name']) ?></td>
                        <td class="num">
                            <a href="<?= e(url('admin/students.php?batch=' . (int)$b['id'])) ?>"><?= (int)$b['student_count'] ?></a>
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
                                <button type="button" class="btn btn-sm js-b-edit"
                                        data-id="<?= (int)$b['id'] ?>" data-name="<?= e($b['name']) ?>"
                                        data-active="<?= (int)$b['is_active'] ?>">Edit</button>
                                <?php if (Ai::enabled()): ?>
                                    <button type="button" class="btn btn-sm js-ai-batch" data-id="<?= (int)$b['id'] ?>">AI summary</button>
                                <?php endif; ?>
                                <form method="post" action="batches.php" class="inline-form"
                                      onsubmit="return confirm('Delete this batch? Its students are kept, with no batch.');">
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
(function () {
    var save = document.getElementById('b-save');
    var cancel = document.getElementById('b-cancel');
    document.querySelectorAll('.js-b-edit').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('b-id').value = btn.dataset.id;
            document.getElementById('b-name').value = btn.dataset.name;
            document.getElementById('b-active').checked = btn.dataset.active === '1';
            save.textContent = 'Save changes';
            cancel.classList.remove('is-hidden');
            document.getElementById('b-name').focus();
        });
    });
    cancel.addEventListener('click', function () {
        document.getElementById('batch-form').reset();
        document.getElementById('b-id').value = '';
        save.textContent = 'Add batch';
        cancel.classList.add('is-hidden');
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
