<?php

/**
 * The subjects the institute teaches.
 *
 * The app began as Physics only. Adding a subject here is what lets a
 * chapter be filed under it and a paper section be drawn from it.
 * The admin's since 1.13.0 (decision F20), with courses. A subject shapes
 * the student's very first choice, so the super admin can lock this for
 * admins under Control access (academic.courses).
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

        redirect('admin/subjects.php');
    } catch (RuntimeException $e) {
        if ($e instanceof PDOException) {
            throw $e;
        }
        $errors[] = $e->getMessage();
    }
}

$subjects = Subject::all();
// The form: a subject to edit (?edit=), what a refused save sent, or a new one.
$editId = (int)($_GET['edit'] ?? 0);
$editing = null;
foreach ($subjects as $sb) {
    if ((int)$sb['id'] === $editId) {
        $editing = $sb;
    }
}
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$form = $isPost && $errors ? [
    'id' => (int)($_POST['id'] ?? 0), 'name' => (string)($_POST['name'] ?? ''),
    'sort_order' => (int)($_POST['sort_order'] ?? 0), 'is_active' => !empty($_POST['is_active']) ? 1 : 0,
] : ($editing ? ['id' => (int)$editing['id'], 'name' => (string)$editing['name'], 'sort_order' => (int)$editing['sort_order'], 'is_active' => (int)$editing['is_active']]
    : ['id' => 0, 'name' => '', 'sort_order' => count($subjects) + 1, 'is_active' => 1]);
$formOpen = ($isPost && $errors && ($_POST['action'] ?? '') === 'save') || $editing !== null;
$active = count(array_filter($subjects, static fn($sb) => (int)$sb['is_active'] === 1));
$chapters = array_sum(array_map(static fn($sb) => (int)$sb['chapter_count'], $subjects));

$pageTitle = 'Subjects';
$area      = AREA_ADMIN;
$uiShadcn  = true;
$navKey    = 'subjects';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';
?>
<?= pp_assets() ?>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="ps-head">
    <div class="grow">
        <h2>Subjects</h2>
        <p>What the institute teaches. A chapter is filed under a subject, a mock section can draw from one, and students pick a subject once more than one has chapters they can see.</p>
    </div>
    <div class="ps-actions">
        <a class="btn" href="<?= e(url('admin/courses.php')) ?>">Courses</a>
        <a class="btn btn-primary" href="subjects.php?open=subject#pp-subject" data-pp="pp-subject" id="sub-add">+ Add a subject</a>
    </div>
</div>

<div class="ps-figs">
    <div class="ps-fig"><b><?= count($subjects) ?></b><span><?= count($subjects) === 1 ? 'Subject' : 'Subjects' ?></span></div>
    <div class="ps-fig"><b><?= $active ?></b><span>In use</span></div>
    <div class="ps-fig"><b><?= number_format($chapters) ?></b><span>Chapters filed under them</span></div>
</div>

<div class="panel">
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th class="col-narrow">Order</th><th>Subject</th><th class="num">Chapters</th><th>Status</th><th class="actions"></th></tr>
            </thead>
            <tbody>
                <?php foreach ($subjects as $sub):
                    $isFirst = (int)$sub['id'] === Subject::DEFAULT_ID; ?>
                    <tr>
                        <td class="num"><?= (int)$sub['sort_order'] ?></td>
                        <td>
                            <span class="cell-main"><?= e($sub['name']) ?></span>
                            <?php if ($isFirst): ?><div class="cell-sub">Where a chapter goes when no subject is chosen</div><?php endif; ?>
                        </td>
                        <td class="num"><?= (int)$sub['chapter_count'] ?></td>
                        <td><span class="pill <?= $sub['is_active'] ? 'pill-ok' : 'pill-warn' ?>"><?= $sub['is_active'] ? 'Active' : 'Switched off' ?></span></td>
                        <td class="actions">
                            <div class="actions-wrap">
                                <a class="btn btn-sm js-sub-edit" href="subjects.php?edit=<?= (int)$sub['id'] ?>"
                                   data-id="<?= (int)$sub['id'] ?>" data-name="<?= e($sub['name']) ?>"
                                   data-sort="<?= (int)$sub['sort_order'] ?>" data-active="<?= (int)$sub['is_active'] ?>">Edit</a>
                                <?php if (!$isFirst && (int)$sub['chapter_count'] === 0): ?>
                                    <form method="post" action="subjects.php" class="inline-form" data-confirm="Delete this subject? No chapter uses it.">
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
<p class="hint">Switching a subject off takes it out of the lists staff and students choose from; its chapters and questions are kept, and a mock section set to "any subject" still draws from them.</p>

<?= pp_open('subject', $form['id'] > 0 ? 'Edit subject' : 'Add a subject', 'Chapters are filed under it from Question bank → Chapters.', $formOpen, 'small') ?>
<form method="post" action="subjects.php" id="subject-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" id="sub-id" value="<?= $form['id'] ?: '' ?>">
    <div class="pp-body">
        <div class="pp-grid" style="grid-template-columns: minmax(0, 3fr) 100px;">
            <div class="form-group">
                <label class="form-label" for="sub-name">Name</label>
                <input type="text" id="sub-name" name="name" class="form-control" maxlength="80" required placeholder="Chemistry" value="<?= e($form['name']) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="sub-sort">Order</label>
                <input type="number" id="sub-sort" name="sort_order" class="form-control" value="<?= (int)$form['sort_order'] ?>">
            </div>
        </div>
        <label class="ui-switch-row">
            <span><b>In use</b><small>Off takes it out of the lists; nothing is lost.</small></span>
            <span class="ui-switch"><input type="checkbox" id="sub-active" name="is_active" value="1"<?= $form['is_active'] ? ' checked' : '' ?>><span class="track" aria-hidden="true"></span></span>
        </label>
    </div>
    <div class="pp-foot"><a class="btn pp-close" href="subjects.php">Cancel</a><button type="submit" class="btn btn-primary" id="sub-save"><?= $form['id'] > 0 ? 'Save changes' : 'Add subject' ?></button></div>
</form>
<?= pp_close() ?>

<script>
(function () {
    // Edit fills the window from the row; Add empties it. Without script both are links.
    var dlg = document.getElementById('pp-subject');
    if (!dlg || typeof dlg.showModal !== 'function') return;
    var title = document.getElementById('pp-subject-title'), save = document.getElementById('sub-save');
    function fill(d) {
        document.getElementById('sub-id').value = d.id || '';
        document.getElementById('sub-name').value = d.name || '';
        document.getElementById('sub-sort').value = d.sort || <?= count($subjects) + 1 ?>;
        document.getElementById('sub-active').checked = d.active !== '0';
        title.textContent = d.id ? 'Edit subject' : 'Add a subject';
        save.textContent = d.id ? 'Save changes' : 'Add subject';
    }
    document.querySelectorAll('.js-sub-edit').forEach(function (a) {
        a.addEventListener('click', function (e) {
            e.preventDefault();
            fill(a.dataset);
            dlg.showModal();
            document.getElementById('sub-name').focus();
        });
    });
    document.getElementById('sub-add').addEventListener('click', function () { fill({}); }, true);
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
