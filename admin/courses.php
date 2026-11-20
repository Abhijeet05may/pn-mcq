<?php

/**
 * The courses this copy teaches. A course is an exam or a class (JEE
 * Mains, NEET, Class 10, SSC CGL): what a chapter and a batch are filed
 * under, what a student prepares for, and the badge in the student menu.
 *
 * The admin's since 1.13.0 (owner's decision F20: the institute admin
 * runs courses); it was the super admin's alone. The list shapes every
 * page a student sees, so the super admin can lock it for admins under
 * Control access (academic.courses). All rules live in lib/Course.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$errors = [];
$editId = (int)($_GET['edit'] ?? 0);
$edit = $editId > 0 ? Course::byId($editId) : null;
if ($editId > 0 && !$edit) {
    flash('That course no longer exists.', 'error');
    redirect('admin/courses.php');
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
            redirect('admin/courses.php');
        }
        if ($action === 'delete') {
            Course::delete($id);
            flash('Course deleted.', 'success');
            redirect('admin/courses.php');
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
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
// The form opens itself to edit, or when a save came back; a refused delete only says why.
$formOpen = ($errors && ($_POST['action'] ?? '') === 'save') || (!$isPost && $edit !== null);
$active = count(array_filter($courses, static fn($c) => (int)$c['is_active'] === 1));

$pageTitle = 'Courses';
$area      = AREA_ADMIN;
$uiShadcn  = true;
$navKey    = 'courses';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';

$chip = static fn(string $colour, string $text): string =>
    '<span class="course-chip" style="background: var(--s-x-' . e($colour) . '-soft); color: var(--s-x-' . e($colour) . ');">' . e($text) . '</span>';
?>
<?= pp_assets() ?>
<style>
    .course-chip { display: inline-grid; place-items: center; min-width: 38px; height: 28px; padding: 0 7px; border-radius: 8px; font-size: 12px; font-weight: 800; letter-spacing: .02em; vertical-align: middle; }
    .cs-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: var(--space-4); }
    .cs-card { border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); box-shadow: var(--shadow-sm); display: flex; flex-direction: column; overflow: hidden; }
    .cs-card.is-off { background: var(--surface-sunken); }
    .cs-card.is-off .cs-name { color: var(--text-secondary); }
    .cs-top { display: flex; align-items: flex-start; gap: var(--space-3); padding: var(--space-4); }
    .cs-top .grow { flex: 1; min-width: 0; }
    .cs-name { margin: 0; font-size: 16px; font-weight: 600; color: var(--text-primary); }
    .cs-meta { margin: 2px 0 0; font-size: 13px; color: var(--text-muted); }
    .cs-order { font-size: 12px; color: var(--text-faint); font-variant-numeric: tabular-nums; }
    .cs-desc { margin: 0 var(--space-4) var(--space-3); font-size: 14px; color: var(--text-secondary); }
    .cs-subs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 var(--space-4) var(--space-3); }
    .cs-subs span { font-size: 12px; padding: 2px 9px; border-radius: var(--radius-pill); border: 1px solid var(--border); background: var(--surface-sunken); color: var(--text-secondary); }
    .cs-nums { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); margin: 0 var(--space-4) var(--space-4); border: 1px solid var(--border); border-radius: var(--radius); }
    .cs-nums div { padding: 8px; text-align: center; }
    .cs-nums div + div { border-left: 1px solid var(--border); }
    .cs-nums b { display: block; font-size: 17px; color: var(--text-primary); font-variant-numeric: tabular-nums; }
    .cs-nums span { font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted); }
    .cs-foot { margin-top: auto; display: flex; align-items: center; gap: var(--space-2); padding: var(--space-3) var(--space-4); border-top: 1px solid var(--border); background: var(--surface-sunken); }
    .cs-foot .grow { flex: 1; }
    .cs-colours { display: flex; flex-wrap: wrap; gap: var(--space-2); }
    .cs-colours label { margin: 0; cursor: pointer; }
    .cs-colours input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .cs-colours span { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px 4px 6px; border: 1px solid var(--border); border-radius: var(--radius-pill); font-size: 13px; font-weight: 400; color: var(--text-secondary); }
    .cs-colours span i { width: 16px; height: 16px; border-radius: 50%; }
    .cs-colours input:checked + span { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); color: var(--text-primary); }
    .cs-colours input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: 2px; }
    .cs-preview { display: flex; align-items: center; gap: var(--space-3); padding: var(--space-3) var(--space-4); border: 1px dashed var(--border-strong); border-radius: var(--radius); }
    .cs-preview b { color: var(--text-primary); }
    .cs-subjects { display: flex; flex-wrap: wrap; gap: var(--space-2); }
    .cs-subjects label { margin: 0; cursor: pointer; font-weight: 400; }
    .cs-subjects input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .cs-subjects span { display: inline-block; padding: 5px 12px; border-radius: var(--radius-pill); border: 1px solid var(--border); font-size: 13px; color: var(--text-secondary); }
    .cs-subjects input:checked + span { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); font-weight: 600; }
    .cs-subjects input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: 2px; }
    .cs-switch { display: flex; gap: var(--space-3); align-items: flex-start; margin: 0; cursor: pointer; font-weight: 400; }
    .cs-switch input { margin-top: 4px; width: 18px; height: 18px; }
    .cs-switch b { display: block; color: var(--text-primary); }
    .cs-switch small { color: var(--text-muted); font-size: 13px; }
</style>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="ps-head">
    <div class="grow">
        <h2>Courses · <?= count($courses) ?></h2>
        <p>Every exam or class this copy teaches: what a chapter is filed under, what a student prepares for, and the badge in the student menu. <?= $active ?> shown to students.</p>
    </div>
    <div class="ps-actions">
        <a class="btn" href="<?= e(url('admin/subjects.php')) ?>">Subjects</a>
        <a class="btn btn-primary" href="courses.php?open=course#pp-course" data-pp="pp-course" id="cs-add">+ Add a course</a>
    </div>
</div>

<?php if (!$courses): ?>
    <div class="panel"><div class="panel-body" style="text-align: center; padding: var(--space-7);"><p class="hint">No courses yet. Add the first one.</p></div></div>
<?php else: ?>
    <div class="cs-grid">
        <?php foreach ($courses as $c):
            $u = $usage[(int)$c['id']] ?? [];
            $subs = array_map(static fn($s) => (string)$s['name'], Course::subjects((int)$c['id'])); ?>
            <article class="cs-card<?= $c['is_active'] ? '' : ' is-off' ?>">
                <div class="cs-top">
                    <?= $chip((string)$c['colour'], (string)$c['badge']) ?>
                    <div class="grow">
                        <h3 class="cs-name"><?= e($c['name']) ?></h3>
                        <p class="cs-meta"><?= $c['short_name'] !== $c['name'] ? e($c['short_name']) . ' · ' : '' ?><?= e($c['group_label'] ?: 'No group') ?></p>
                    </div>
                    <span class="cs-order" title="Order">#<?= (int)$c['sort_order'] ?></span>
                </div>
                <?php if ((string)$c['description'] !== ''): ?><p class="cs-desc"><?= e((string)$c['description']) ?></p><?php endif; ?>
                <div class="cs-subs"><?php if ($subs): foreach ($subs as $sn): ?><span><?= e($sn) ?></span><?php endforeach; else: ?><span>No subject</span><?php endif; ?></div>
                <div class="cs-nums">
                    <div><b><?= number_format($u['chapters'] ?? 0) ?></b><span>Chapters</span></div>
                    <div><b><?= number_format($u['exam_patterns'] ?? 0) ?></b><span>Papers</span></div>
                    <div><b><?= number_format($u['quiz_attempts'] ?? 0) ?></b><span>Tests sat</span></div>
                </div>
                <div class="cs-foot">
                    <span class="pill <?= $c['is_active'] ? 'pill-ok' : 'pill-warn' ?>"><?= $c['is_active'] ? 'Shown' : 'Switched off' ?></span>
                    <span class="grow"></span>
                    <?php if (array_sum($u) === 0): ?>
                        <form method="post" action="courses.php" style="margin: 0;" data-confirm="Delete this course? Nothing uses it.">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                            <button type="submit" class="btn btn-sm">Delete</button>
                        </form>
                    <?php endif; ?>
                    <a class="btn btn-sm btn-primary" href="?edit=<?= (int)$c['id'] ?>">Edit</a>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
    <p class="hint" style="margin-top: var(--space-4);">A course with chapters, papers or results cannot be deleted; switch it off instead. Students stop seeing it, and nothing is lost.</p>
<?php endif; ?>

<?= pp_open('course', $edit ? 'Edit "' . $edit['name'] . '"' : 'Add a course', $edit && $editUse > 0 ? 'Used in ' . number_format($editUse) . ' place' . ($editUse === 1 ? '' : 's') . '. Changing the name changes it in all of them at once.' : 'An exam or a class, as students know it.', $formOpen, 'wide') ?>
<form method="post" action="courses.php<?= $edit ? '?edit=' . (int)$edit['id'] : '' ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
    <div class="pp-body">
        <div class="pp-grid" style="grid-template-columns: minmax(0, 2fr) minmax(140px, 1fr) 100px;">
            <div class="form-group">
                <label class="form-label" for="c-name">Name</label>
                <input type="text" id="c-name" name="name" class="form-control" maxlength="60" required value="<?= e($form['name']) ?>" placeholder="IIT-JEE Mains, Class 10, SSC CGL">
            </div>
            <div class="form-group">
                <label class="form-label" for="c-short">Short name</label>
                <input type="text" id="c-short" name="short_name" class="form-control" maxlength="30" value="<?= e($form['short_name']) ?>" placeholder="JEE Mains">
                <span class="pp-sub">For menus. Empty: the name.</span>
            </div>
            <div class="form-group">
                <label class="form-label" for="c-badge">Badge</label>
                <input type="text" id="c-badge" name="badge" class="form-control" maxlength="3" value="<?= e($form['badge']) ?>" placeholder="JM">
                <span class="pp-sub">2–3 letters.</span>
            </div>
        </div>
        <div>
            <span class="form-label">Colour</span>
            <div class="cs-colours" role="radiogroup" aria-label="Colour">
                <?php foreach (Course::COLOURS as $key => $label): ?>
                    <label><input type="radio" name="colour" value="<?= e($key) ?>"<?= $form['colour'] === $key ? ' checked' : '' ?>><span><i style="background: var(--s-x-<?= e($key) ?>);"></i><?= e($label) ?></span></label>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="cs-preview" aria-live="polite">
            <span class="course-chip" id="cs-chip" style="background: var(--s-x-<?= e($form['colour']) ?>-soft); color: var(--s-x-<?= e($form['colour']) ?>);"><?= e($form['badge'] ?: '…') ?></span>
            <span>In the student menu: <b id="cs-pv-name"><?= e($form['short_name'] ?: ($form['name'] ?: 'the course')) ?></b></span>
        </div>
        <div class="pp-grid" style="grid-template-columns: minmax(0, 2fr) 110px;">
            <div class="form-group">
                <label class="form-label" for="c-group">Group</label>
                <input type="text" id="c-group" name="group_label" class="form-control" maxlength="60" list="c-groups" value="<?= e($form['group_label']) ?>" placeholder="Engineering, School, Govt exams">
                <datalist id="c-groups"><?php foreach ($groups as $g): ?><option value="<?= e($g) ?>"><?php endforeach; ?></datalist>
            </div>
            <div class="form-group">
                <label class="form-label" for="c-order">Order</label>
                <input type="number" id="c-order" name="sort_order" class="form-control" value="<?= (int)$form['sort_order'] ?>">
                <span class="pp-sub">Lower first.</span>
            </div>
        </div>
        <div class="form-group">
            <label class="form-label" for="c-desc">Description</label>
            <input type="text" id="c-desc" name="description" class="form-control" maxlength="255" value="<?= e($form['description']) ?>" placeholder="Optional. One line about who the course is for.">
        </div>
        <div>
            <span class="form-label">Subjects it teaches</span>
            <div class="cs-subjects">
                <?php foreach ($subjects as $sb): ?>
                    <label><input type="checkbox" name="subject_ids[]" value="<?= (int)$sb['id'] ?>"<?= in_array((int)$sb['id'], $form['subject_ids'], true) ? ' checked' : '' ?>><span><?= e($sb['name']) ?><?= $sb['is_active'] ? '' : ' (off)' ?></span></label>
                <?php endforeach; ?>
            </div>
            <span class="pp-sub">Add a missing subject on <a href="<?= e(url('admin/subjects.php')) ?>">Subjects</a> first.</span>
        </div>
        <label class="cs-switch">
            <input type="checkbox" name="is_active" value="1"<?= $form['is_active'] ? ' checked' : '' ?>>
            <span><b>Shown to students</b><small>Off hides it from students; nothing is lost.</small></span>
        </label>
    </div>
    <div class="pp-foot"><a class="btn pp-close" href="courses.php">Cancel</a><button type="submit" class="btn btn-primary"><?= $edit ? 'Save changes' : 'Add course' ?></button></div>
</form>
<?= pp_close() ?>

<script>
(function () {
    'use strict';
    var f = document.querySelector('#pp-course form');
    if (!f) return;
    var chip = document.getElementById('cs-chip'), nm = document.getElementById('cs-pv-name');
    function draw() {
        var c = (f.querySelector('input[name=colour]:checked') || {}).value || 'grey';
        chip.style.background = 'var(--s-x-' + c + '-soft)';
        chip.style.color = 'var(--s-x-' + c + ')';
        chip.textContent = f.elements['badge'].value.trim() || '…';
        nm.textContent = f.elements['short_name'].value.trim() || f.elements['name'].value.trim() || 'the course';
    }
    f.addEventListener('input', draw);
    f.addEventListener('change', draw);
    // Editing one course: "Add a course" goes to a blank form.
    <?php if ($edit): ?>document.getElementById('cs-add').removeAttribute('data-pp');<?php endif; ?>
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
