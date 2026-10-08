<?php

/**
 * Super admin: the subjects the institute teaches.
 *
 * The app began as Physics only. Adding a subject here is what lets a
 * chapter be filed under it and a paper section be drawn from it.
 * Kept to the super admin because a subject shapes the student's very
 * first choice, and a stray one shows up there for everybody.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);

    try {
        if ($action === 'save') {
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 80);
            if ($name === '') {
                throw new RuntimeException('A subject needs a name.');
            }
            $data = [
                'name'       => $name,
                'sort_order' => (int)($_POST['sort_order'] ?? 0),
                'is_active'  => !empty($_POST['is_active']) ? 1 : 0,
            ];

            // Physics is where every chapter went before there were
            // subjects, and where one lands when no subject is given.
            // Switched off, new chapters would file under a subject
            // nobody can pick.
            if ($id === Subject::DEFAULT_ID && $data['is_active'] === 0) {
                throw new RuntimeException('The first subject cannot be switched off. It is where a chapter goes when no subject is chosen. Rename it instead.');
            }

            try {
                if ($id > 0) {
                    Db::update('subjects', $data, 'id = ?', [$id]);
                    flash('Subject saved.');
                } else {
                    Db::insert('subjects', $data);
                    flash('Subject added. Chapters can now be filed under it.');
                }
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    throw new RuntimeException('There is already a subject with that name.');
                }
                throw $e;
            }
        }

        if ($action === 'delete') {
            if ($id === Subject::DEFAULT_ID) {
                throw new RuntimeException('The first subject cannot be deleted.');
            }
            $chapters = (int)Db::value('SELECT COUNT(*) FROM chapters WHERE subject_id = ?', [$id]);
            if ($chapters > 0) {
                throw new RuntimeException("That subject still holds $chapters chapter" . ($chapters === 1 ? '' : 's') . '. Move them to another subject first, or switch the subject off.');
            }
            Db::run('DELETE FROM subjects WHERE id = ?', [$id]);
            flash('Subject deleted.');
        }

        redirect('super/subjects.php');
    } catch (RuntimeException $e) {
        if ($e instanceof PDOException) {
            throw $e;
        }
        $errors[] = $e->getMessage();
    }
}

$subjects = Subject::all();

$pageTitle = 'Subjects';
$area      = AREA_SUPER;
$navKey    = 'super-subjects';
require __DIR__ . '/../includes/header.php';
?>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-head">Add a subject</div>
    <div class="panel-body">
        <form method="post" action="subjects.php" class="field-row" id="subject-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" id="sub-id" value="">

            <div class="form-group grow-2">
                <label class="form-label" for="sub-name">Name</label>
                <input type="text" id="sub-name" name="name" class="form-control" maxlength="80" required placeholder="Chemistry">
            </div>
            <div class="form-group col-narrow">
                <label class="form-label" for="sub-sort">Order</label>
                <input type="number" id="sub-sort" name="sort_order" class="form-control" value="<?= count($subjects) + 1 ?>">
            </div>
            <div class="form-group col-auto">
                <label class="form-label">In use</label>
                <label class="check-inline">
                    <input type="checkbox" id="sub-active" name="is_active" value="1" checked>
                    <span>Active</span>
                </label>
            </div>
            <div class="form-group col-auto">
                <button type="submit" class="btn btn-primary" id="sub-save">Add subject</button>
                <button type="button" class="btn is-hidden" id="sub-cancel">Cancel</button>
            </div>
        </form>
        <p class="hint">
            A chapter is filed under a subject from Question bank → Chapters. A section of a mock paper can be
            tied to a subject from Marking. Students are asked to pick a subject only once more than one has
            chapters they can see. Switching a subject off takes it out of the lists staff and students choose
            from; its chapters and questions are kept, and a mock section set to "any subject" still draws from them.
        </p>
    </div>
</div>

<div class="panel">
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th class="col-narrow">Order</th>
                    <th>Subject</th>
                    <th class="num">Chapters</th>
                    <th>Status</th>
                    <th class="actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($subjects as $sub):
                    $isFirst = (int)$sub['id'] === Subject::DEFAULT_ID; ?>
                    <tr>
                        <td class="num"><?= (int)$sub['sort_order'] ?></td>
                        <td>
                            <span class="cell-main"><?= e($sub['name']) ?></span>
                            <?php if ($isFirst): ?>
                                <span class="cell-sub">Where a chapter goes when no subject is chosen</span>
                            <?php endif; ?>
                        </td>
                        <td class="num"><?= (int)$sub['chapter_count'] ?></td>
                        <td>
                            <?php if ($sub['is_active']): ?>
                                <span class="pill pill-ok">Active</span>
                            <?php else: ?>
                                <span class="pill pill-warn">Switched off</span>
                            <?php endif; ?>
                        </td>
                        <td class="actions">
                            <div class="actions-wrap">
                                <button type="button" class="btn btn-sm js-sub-edit"
                                    data-id="<?= (int)$sub['id'] ?>"
                                    data-name="<?= e($sub['name']) ?>"
                                    data-sort="<?= (int)$sub['sort_order'] ?>"
                                    data-active="<?= (int)$sub['is_active'] ?>">Edit</button>
                                <?php if (!$isFirst && (int)$sub['chapter_count'] === 0): ?>
                                    <form method="post" action="subjects.php" class="inline-form" onsubmit="return confirm('Delete this subject?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int)$sub['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
(function () {
    var save = document.getElementById('sub-save');
    var cancel = document.getElementById('sub-cancel');
    document.querySelectorAll('.js-sub-edit').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var d = btn.dataset;
            document.getElementById('sub-id').value = d.id;
            document.getElementById('sub-name').value = d.name;
            document.getElementById('sub-sort').value = d.sort;
            document.getElementById('sub-active').checked = d.active === '1';
            save.textContent = 'Save changes';
            cancel.classList.remove('is-hidden');
            document.getElementById('sub-name').focus();
        });
    });
    cancel.addEventListener('click', function () {
        document.getElementById('subject-form').reset();
        document.getElementById('sub-id').value = '';
        save.textContent = 'Add subject';
        cancel.classList.add('is-hidden');
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
