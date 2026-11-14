<?php

/**
 * Super admin: the courses this copy teaches. A course is an exam or a
 * class (JEE Mains, NEET, Class 10, SSC CGL): what a chapter is filed
 * under, what a student prepares for, and the badge in the student menu.
 *
 * Kept to the super admin because the list shapes every page a student
 * sees, and setting it up is part of preparing a copy for a client.
 * All rules live in lib/Course.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

$errors = [];
$editId = (int)($_GET['edit'] ?? 0);
$edit = $editId > 0 ? Course::byId($editId) : null;
if ($editId > 0 && !$edit) {
    flash('That course no longer exists.', 'error');
    redirect('super/courses.php');
}

$form = $edit ? [
    'name' => (string)$edit['name'], 'short_name' => (string)$edit['short_name'], 'badge' => (string)$edit['badge'],
    'colour' => (string)$edit['colour'], 'group_label' => (string)$edit['group_label'], 'description' => (string)$edit['description'],
    'sort_order' => (int)$edit['sort_order'], 'is_active' => (int)$edit['is_active'],
    'subject_ids' => array_map('intval', array_column(Course::subjects((int)$edit['id']), 'id')),
] : [
    'name' => '', 'short_name' => '', 'badge' => '', 'colour' => 'blue', 'group_label' => '', 'description' => '',
    'sort_order' => count(Course::all()) + 1, 'is_active' => 1, 'subject_ids' => [Subject::DEFAULT_ID],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    try {
        if ($action === 'save') {
            $form = [
                'name' => (string)($_POST['name'] ?? ''), 'short_name' => (string)($_POST['short_name'] ?? ''),
                'badge' => (string)($_POST['badge'] ?? ''), 'colour' => (string)($_POST['colour'] ?? 'grey'),
                'group_label' => (string)($_POST['group_label'] ?? ''), 'description' => (string)($_POST['description'] ?? ''),
                'sort_order' => (int)($_POST['sort_order'] ?? 0), 'is_active' => !empty($_POST['is_active']) ? 1 : 0,
                'subject_ids' => array_map('intval', (array)($_POST['subject_ids'] ?? [])),
            ];
            $before = $id > 0 ? Course::byId($id) : null;
            $saved = Course::save($form, $id);
            $after = Course::byId($saved);
            flash($id > 0
                ? ($before && $after && $before['name'] !== $after['name']
                    ? 'Course renamed to "' . $after['name'] . '" everywhere it is used.'
                    : 'Course saved.')
                : 'Course added. File chapters under it from Question bank, Chapters.', 'success');
            redirect('super/courses.php');
        }
        if ($action === 'delete') {
            Course::delete($id);
            flash('Course deleted.', 'success');
            redirect('super/courses.php');
        }
    } catch (Exception $e) {
        $errors[] = error_text($e);
        if ($id > 0) {
            $edit = Course::byId($id);
            $editId = $id;
        }
    }
}

$courses = Course::all();
$usage = [];
foreach ($courses as $c) {
    $usage[(int)$c['id']] = Course::usage((string)$c['name']);
}
$subjects = Subject::all();
$subjectNames = array_column($subjects, 'name', 'id');
$groups = array_values(array_unique(array_filter(array_map(static fn($c) => (string)$c['group_label'], $courses))));
$editUse = $edit ? array_sum($usage[(int)$edit['id']] ?? []) : 0;

$pageTitle = 'Courses';
$area      = AREA_SUPER;
$navKey    = 'super-courses';
require __DIR__ . '/../includes/header.php';

$chip = static fn(string $colour, string $text): string =>
    '<span class="course-chip" style="background: var(--s-x-' . e($colour) . '-soft); color: var(--s-x-' . e($colour) . ');">' . e($text) . '</span>';
?>
<style>
    .course-chip { display: inline-grid; place-items: center; min-width: 34px; height: 24px; padding: 0 6px; border-radius: 7px;
                   font-size: 11px; font-weight: 800; letter-spacing: .02em; vertical-align: middle; margin-right: 8px; }
    .course-subjects { display: flex; flex-wrap: wrap; gap: 4px 16px; }
    .course-subjects label { font-weight: 400; display: inline-flex; gap: 6px; align-items: center; }
</style>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel" id="course-form">
    <div class="panel-head"><?= $edit ? 'Edit "' . e($edit['name']) . '"' : 'Add a course' ?></div>
    <div class="panel-body">
        <form method="post" action="courses.php<?= $edit ? '?edit=' . (int)$edit['id'] : '' ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">

            <div class="field-row">
                <div class="form-group grow-2">
                    <label class="form-label" for="c-name">Name</label>
                    <input type="text" id="c-name" name="name" class="form-control" maxlength="60" required
                           value="<?= e($form['name']) ?>" placeholder="IIT-JEE Mains, Class 10, SSC CGL">
                    <?php if ($edit && $editUse > 0): ?>
                        <p class="hint">Used in <?= number_format($editUse) ?> place<?= $editUse === 1 ? "" : "s" ?>. Changing the name changes it in all of them at once.</p>
                    <?php else: ?>
                        <p class="hint">The full name, as students know the exam or class.</p>
                    <?php endif; ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="c-short">Short name</label>
                    <input type="text" id="c-short" name="short_name" class="form-control" maxlength="30"
                           value="<?= e($form['short_name']) ?>" placeholder="JEE Mains">
                    <p class="hint">For menus. Empty: the name.</p>
                </div>
                <div class="form-group col-narrow">
                    <label class="form-label" for="c-badge">Badge</label>
                    <input type="text" id="c-badge" name="badge" class="form-control" maxlength="3"
                           value="<?= e($form['badge']) ?>" placeholder="JM">
                    <p class="hint">2–3 letters.</p>
                </div>
            </div>

            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="c-colour">Colour</label>
                    <select id="c-colour" name="colour" class="form-control">
                        <?php foreach (Course::COLOURS as $key => $label): ?>
                            <option value="<?= e($key) ?>" <?= $form['colour'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="hint">Only tells courses apart in the student menu.</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="c-group">Group</label>
                    <input type="text" id="c-group" name="group_label" class="form-control" maxlength="60" list="c-groups"
                           value="<?= e($form['group_label']) ?>" placeholder="Engineering, School, Govt exams">
                    <datalist id="c-groups"><?php foreach ($groups as $g): ?><option value="<?= e($g) ?>"><?php endforeach; ?></datalist>
                    <p class="hint">Optional.</p>
                </div>
                <div class="form-group col-narrow">
                    <label class="form-label" for="c-order">Order</label>
                    <input type="number" id="c-order" name="sort_order" class="form-control" value="<?= (int)$form['sort_order'] ?>">
                    <p class="hint">Lower first.</p>
                </div>
                <div class="form-group col-auto">
                    <label class="form-label">Students</label>
                    <label class="check-inline">
                        <input type="checkbox" name="is_active" value="1" <?= $form['is_active'] ? 'checked' : '' ?>>
                        <span>Shown</span>
                    </label>
                    <p class="hint">Off: hidden from students.</p>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label" for="c-desc">Description</label>
                <input type="text" id="c-desc" name="description" class="form-control" maxlength="255"
                       value="<?= e($form['description']) ?>" placeholder="Optional. One line about who the course is for.">
            </div>

            <div class="form-group">
                <span class="form-label">Subjects it teaches</span>
                <div class="course-subjects">
                    <?php foreach ($subjects as $s): ?>
                        <label>
                            <input type="checkbox" name="subject_ids[]" value="<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $form['subject_ids'], true) ? 'checked' : '' ?>>
                            <?= e($s['name']) ?><?= $s['is_active'] ? '' : ' (off)' ?>
                        </label>
                    <?php endforeach; ?>
                </div>
                <p class="hint">Add a missing subject on <a href="<?= e(url('super/subjects.php')) ?>">Subjects</a> first.</p>
            </div>

            <div class="row">
                <button type="submit" class="btn btn-primary"><?= $edit ? 'Save changes' : 'Add course' ?></button>
                <?php if ($edit): ?><a class="btn" href="courses.php">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head">Courses · <?= count($courses) ?></div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th class="col-narrow">Order</th>
                    <th>Course</th>
                    <th>Group</th>
                    <th>Subjects</th>
                    <th class="num">Chapters</th>
                    <th class="num">Papers</th>
                    <th class="num">Tests sat</th>
                    <th>Students</th>
                    <th class="actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$courses): ?>
                    <tr><td colspan="9" class="empty-state">No courses yet. Add the first one above.</td></tr>
                <?php endif; ?>
                <?php foreach ($courses as $c):
                    $u = $usage[(int)$c['id']] ?? [];
                    $subs = array_map(static fn($s) => (string)$s['name'], Course::subjects((int)$c['id'])); ?>
                    <tr>
                        <td class="num"><?= (int)$c['sort_order'] ?></td>
                        <td>
                            <?= $chip((string)$c['colour'], (string)$c['badge']) ?><span class="cell-main"><?= e($c['name']) ?></span>
                            <?php if ($c['short_name'] !== $c['name']): ?><span class="cell-sub"><?= e($c['short_name']) ?></span><?php endif; ?>
                        </td>
                        <td><?= e($c['group_label'] ?: '—') ?></td>
                        <td><?= $subs ? e(implode(', ', $subs)) : '<span class="cell-sub">None</span>' ?></td>
                        <td class="num"><?= number_format($u['chapters'] ?? 0) ?></td>
                        <td class="num"><?= number_format($u['exam_patterns'] ?? 0) ?></td>
                        <td class="num"><?= number_format($u['quiz_attempts'] ?? 0) ?></td>
                        <td><span class="pill <?= $c['is_active'] ? 'pill-ok' : 'pill-warn' ?>"><?= $c['is_active'] ? 'Shown' : 'Switched off' ?></span></td>
                        <td class="actions">
                            <div class="actions-wrap">
                                <a class="btn btn-sm" href="?edit=<?= (int)$c['id'] ?>#course-form">Edit</a>
                                <?php if (array_sum($u) === 0): ?>
                                    <form method="post" action="courses.php" class="inline-form" onsubmit="return confirm('Delete this course?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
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
    <div class="panel-body">
        <p class="hint">A course with chapters, papers or results cannot be deleted; switch it off instead. Students stop seeing it, and nothing is lost.</p>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
