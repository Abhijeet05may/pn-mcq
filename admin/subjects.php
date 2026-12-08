<?php

/**
 * The subjects the institute teaches.
 *
 * The app began as Physics only. Adding a subject here is what lets a
 * chapter be filed under it and a paper section be drawn from it.
 * The admin's since 1.13.0 (decision F20), with courses. A subject shapes
 * the student's very first choice, so the super admin can lock this for
 * admins under Control access (academic.courses).
 *
 * 1.97.0 (owner's request): a press adds a common subject, a subject says
 * which courses teach it, "Set these up" joins each known course to its
 * usual subjects, and each subject leads on to its chapters and questions.
 * Written for a teacher: plain words, the next step always in view.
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
            $in = ['name' => (string)($_POST['name'] ?? ''), 'sort_order' => (string)($_POST['sort_order'] ?? ''), 'is_active' => !empty($_POST['is_active'])];
            // The form always sends its course boxes; a one-press add sends none and joins no course.
            if (isset($_POST['courses_sent'])) {
                $in['course_ids'] = (array)($_POST['course_ids'] ?? []);
            }
            $saved = Subject::save($in, $id);
            flash($id > 0 ? 'Subject saved.' : '"' . (string)Subject::find($saved)['name'] . '" added. Next, add its chapters.');
        }
        if ($action === 'quick') {
            $name = (string)($_POST['name'] ?? '');
            if (!in_array($name, Subject::SUGGESTED, true)) {
                throw new InvalidArgumentException('Choose one of the subjects offered, or press Add a subject and type its name.');
            }
            $saved = Subject::save(['name' => $name, 'is_active' => 1]);
            flash('"' . $name . '" added. Next, add its chapters.');
        }
        if ($action === 'setup') {
            $n = Subject::applySetup();
            flash($n > 0 ? 'Done. ' . $n . ' subject' . ($n === 1 ? ' was' : 's were') . ' joined to their courses.' : 'Every course already has its subjects.');
        }
        if ($action === 'delete') {
            Subject::delete($id);
            flash('Subject deleted.');
        }
        redirect('admin/subjects.php');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$subjects = Subject::all();
$courses = Course::all();
$courseName = array_column($courses, 'short_name', 'id');
$teaches = [];
foreach ($subjects as $sb) {
    $teaches[(int)$sb['id']] = Course::ofSubject((int)$sb['id']);
}
$plan = Subject::setupPlan();
$have = array_map(static fn($sb) => mb_strtolower((string)$sb['name']), $subjects);
$quick = array_values(array_filter(Subject::SUGGESTED, static fn($n) => !in_array(mb_strtolower($n), $have, true)));
$canChapters = StaffAccess::allowsPage('qbank/chapters.php');
$canQuestions = StaffAccess::allowsPage('qbank/questions.php');
$canWrite = StaffAccess::allowsPage('qbank/question_edit.php');

// The form: a subject to edit (?edit=), what a refused save sent, or a new one.
$editId = (int)($_GET['edit'] ?? 0);
$editing = null;
foreach ($subjects as $sb) {
    if ((int)$sb['id'] === $editId) {
        $editing = $sb;
    }
}
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$form = $isPost && $errors && ($_POST['action'] ?? '') === 'save' ? [
    'id' => (int)($_POST['id'] ?? 0), 'name' => (string)($_POST['name'] ?? ''),
    'sort_order' => (int)($_POST['sort_order'] ?? 0), 'is_active' => !empty($_POST['is_active']) ? 1 : 0,
    'courses' => array_map('intval', (array)($_POST['course_ids'] ?? [])),
] : ($editing ? ['id' => (int)$editing['id'], 'name' => (string)$editing['name'], 'sort_order' => (int)$editing['sort_order'],
    'is_active' => (int)$editing['is_active'], 'courses' => $teaches[(int)$editing['id']] ?? []]
    : ['id' => 0, 'name' => '', 'sort_order' => count($subjects) + 1, 'is_active' => 1, 'courses' => []]);
$formOpen = ($isPost && $errors && ($_POST['action'] ?? '') === 'save') || $editing !== null;
$chapters = array_sum(array_map(static fn($sb) => (int)$sb['chapter_count'], $subjects));
$questions = array_sum(array_map(static fn($sb) => (int)$sb['question_count'], $subjects));

$pageTitle = 'Subjects';
$area      = AREA_ADMIN;
$uiShadcn  = true;
$navKey    = 'subjects';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';
?>
<?= pp_assets() ?>
<style>
    .sj-quick { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0 0 var(--space-4); }
    .sj-quick > span { font-size: 14px; color: var(--text-secondary); margin-right: 4px; }
    .sj-quick form { margin: 0; }
    .sj-quick button { height: 34px; padding: 0 14px; border: 1px dashed var(--border-strong); border-radius: var(--radius-pill); background: var(--surface-raised); color: var(--text-primary); font: inherit; font-size: 14px; cursor: pointer; }
    .sj-quick button:hover, .sj-quick button:focus-visible { border-style: solid; border-color: var(--accent); color: var(--accent); }
    .sj-setup { display: flex; gap: var(--space-4); align-items: flex-start; flex-wrap: wrap; margin-bottom: var(--space-4); padding: var(--space-4) var(--space-5); border: 1px solid var(--accent); border-radius: var(--radius-lg); background: var(--accent-soft); }
    .sj-setup .grow { flex: 1; min-width: 260px; }
    .sj-setup h3 { margin: 0 0 4px; font-size: 16px; }
    .sj-setup p { margin: 0 0 8px; font-size: 14px; color: var(--text-secondary); }
    .sj-setup ul { margin: 0; padding-left: 18px; font-size: 14px; display: grid; gap: 2px; }
    .sj-setup form { margin: 0; align-self: center; }
    .sj-cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: var(--space-4); margin-bottom: var(--space-4); }
    .sj-card { display: flex; flex-direction: column; border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); box-shadow: var(--shadow-sm); }
    .sj-card.is-off { opacity: .75; }
    .sj-card-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; padding: var(--space-4) var(--space-4) 0; }
    .sj-card-head h3 { margin: 0; font-size: 18px; }
    .sj-nums { display: flex; gap: var(--space-5); padding: var(--space-3) var(--space-4); }
    .sj-nums b { display: block; font-size: 22px; font-weight: 700; line-height: 1.2; font-variant-numeric: tabular-nums; }
    .sj-nums span { font-size: 13px; color: var(--text-muted); }
    .sj-courses { padding: 0 var(--space-4) var(--space-3); font-size: 13px; color: var(--text-secondary); }
    .sj-courses .pill { margin: 2px 4px 2px 0; }
    .sj-empty { margin: 0 var(--space-4) var(--space-3); padding: 10px 12px; border-radius: var(--radius); background: var(--state-warning-soft); color: var(--state-warning); font-size: 13px; }
    .sj-card-foot { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-top: auto; padding: var(--space-3) var(--space-4); border-top: 1px solid var(--border); background: var(--surface-sunken); border-radius: 0 0 var(--radius-lg) var(--radius-lg); }
    .sj-card-foot .grow { flex: 1; }
    .sj-card-foot form { margin: 0; }
    .sj-name-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
    .sj-name-chips button { padding: 3px 10px; border: 1px solid var(--border); border-radius: var(--radius-pill); background: var(--surface-raised); color: var(--text-secondary); font: inherit; font-size: 13px; cursor: pointer; }
    .sj-name-chips button:hover { border-color: var(--accent); color: var(--accent); }
    .sj-course-ticks { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 6px 12px; }
</style>

<?php foreach ($errors as $err): ?>
    <?php if (!$formOpen): ?><div class="notice notice-error"><?= e($err) ?></div><?php endif; ?>
<?php endforeach; ?>

<div class="ps-head">
    <div class="grow">
        <h2>Subjects</h2>
        <p>What the institute teaches: Physics, Chemistry, Biology or any other. Add a subject, then add its chapters, then its questions. Students choose a subject once more than one has chapters.</p>
    </div>
    <div class="ps-actions">
        <a class="btn" href="<?= e(url('admin/courses.php')) ?>">Courses</a>
        <a class="btn btn-primary" href="subjects.php?open=subject#pp-subject" data-pp="pp-subject" id="sub-add">+ Add a subject</a>
    </div>
</div>

<?php if ($quick): ?>
    <div class="sj-quick">
        <span>Add with one press:</span>
        <?php foreach ($quick as $name): ?>
            <form method="post" action="subjects.php">
                <?= csrf_field() ?><input type="hidden" name="action" value="quick"><input type="hidden" name="name" value="<?= e($name) ?>">
                <button type="submit">+ <?= e($name) ?></button>
            </form>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($plan): ?>
    <div class="sj-setup">
        <div class="grow">
            <h3>Set up subjects for your courses</h3>
            <p>These courses usually teach more subjects than they have here. One press adds them; nothing is removed.</p>
            <ul>
                <?php foreach ($plan as $row): ?>
                    <li><b><?= e(Course::label($row['course'])) ?></b>: <?= e(implode(', ', array_map(static fn($m) => $m['name'] . ($m['new'] ? ' (new subject)' : ''), $row['missing']))) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <form method="post" action="subjects.php">
            <?= csrf_field() ?><input type="hidden" name="action" value="setup">
            <button type="submit" class="btn btn-primary">Set these up</button>
        </form>
    </div>
<?php endif; ?>

<div class="ps-figs">
    <div class="ps-fig"><b><?= count($subjects) ?></b><span><?= count($subjects) === 1 ? 'Subject' : 'Subjects' ?></span></div>
    <div class="ps-fig"><b><?= number_format($chapters) ?></b><span>Chapters</span></div>
    <div class="ps-fig"><b><?= number_format($questions) ?></b><span>Questions</span></div>
</div>

<div class="sj-cards">
    <?php foreach ($subjects as $sub):
        $sid = (int)$sub['id'];
        $isFirst = $sid === Subject::DEFAULT_ID;
        $nCh = (int)$sub['chapter_count']; ?>
        <section class="sj-card<?= $sub['is_active'] ? '' : ' is-off' ?>">
            <div class="sj-card-head">
                <h3><?= e($sub['name']) ?></h3>
                <span class="pill <?= $sub['is_active'] ? 'pill-ok' : 'pill-warn' ?>"><?= $sub['is_active'] ? 'In use' : 'Switched off' ?></span>
            </div>
            <div class="sj-nums">
                <div><b><?= number_format($nCh) ?></b><span><?= $nCh === 1 ? 'chapter' : 'chapters' ?></span></div>
                <div><b><?= number_format((int)$sub['question_count']) ?></b><span>questions</span></div>
            </div>
            <div class="sj-courses">
                <?php if ($teaches[$sid] ?? []): ?>
                    Taught in <?php foreach ($teaches[$sid] as $cid): ?><span class="pill"><?= e((string)($courseName[$cid] ?? '')) ?></span><?php endforeach; ?>
                <?php else: ?>
                    Not joined to a course yet. Edit to tick its courses.
                <?php endif; ?>
            </div>
            <?php if ($nCh === 0 && $sub['is_active']): ?>
                <p class="sj-empty">No chapters yet. Add the first chapter, then its questions.</p>
            <?php endif; ?>
            <div class="sj-card-foot">
                <?php if ($canChapters && $sub['is_active']): ?>
                    <a class="btn btn-sm <?= $nCh === 0 ? 'btn-primary' : '' ?>" href="<?= e(url('qbank/chapters.php?subject=' . $sid . '&open=chapter')) ?>">+ Add a chapter</a>
                <?php endif; ?>
                <?php if ($canQuestions && $nCh > 0): ?>
                    <a class="btn btn-sm" href="<?= e(url('qbank/questions.php?subject_id=' . $sid)) ?>">Questions</a>
                <?php endif; ?>
                <?php if ($canWrite && $nCh > 0 && $sub['is_active']): ?>
                    <a class="btn btn-sm" href="<?= e(url('qbank/question_edit.php?subject=' . $sid)) ?>">+ Add a question</a>
                <?php endif; ?>
                <span class="grow"></span>
                <a class="btn btn-sm js-sub-edit" href="subjects.php?edit=<?= $sid ?>"
                   data-id="<?= $sid ?>" data-name="<?= e($sub['name']) ?>" data-sort="<?= (int)$sub['sort_order'] ?>"
                   data-active="<?= (int)$sub['is_active'] ?>" data-courses="<?= e(implode(',', $teaches[$sid] ?? [])) ?>">Edit</a>
                <?php if (!$isFirst && $nCh === 0): ?>
                    <form method="post" action="subjects.php" data-confirm="Delete <?= e($sub['name']) ?>? No chapter uses it.">
                        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $sid ?>">
                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                    </form>
                <?php endif; ?>
            </div>
        </section>
    <?php endforeach; ?>
</div>
<p class="hint">Switching a subject off takes it out of the lists staff and students choose from; its chapters and questions are kept. A subject with chapters cannot be deleted: move its chapters first, or switch it off.</p>

<?= pp_open('subject', $form['id'] > 0 ? 'Edit subject' : 'Add a subject', 'Then add its chapters under Question bank → Chapters.', $formOpen, 'wide') ?>
<form method="post" action="subjects.php" id="subject-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="courses_sent" value="1">
    <input type="hidden" name="id" id="sub-id" value="<?= $form['id'] ?: '' ?>">
    <div class="pp-body">
        <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
        <div class="pp-grid" style="grid-template-columns: minmax(0, 3fr) 100px;">
            <div class="form-group">
                <label class="form-label" for="sub-name">Name</label>
                <input type="text" id="sub-name" name="name" class="form-control" maxlength="80" required placeholder="Chemistry" value="<?= e($form['name']) ?>">
                <?php if ($quick): ?>
                    <div class="sj-name-chips" id="sub-chips" aria-label="Common subjects">
                        <?php foreach ($quick as $name): ?><button type="button" data-name="<?= e($name) ?>"><?= e($name) ?></button><?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="sub-sort">Order</label>
                <input type="number" id="sub-sort" name="sort_order" class="form-control" value="<?= (int)$form['sort_order'] ?>">
            </div>
        </div>
        <?php if ($courses): ?>
            <div class="form-group">
                <span class="form-label">Taught in these courses</span>
                <div class="sj-course-ticks">
                    <?php foreach ($courses as $c): if ((int)$c['id'] <= 0) continue; ?>
                        <label class="check-inline"><input type="checkbox" name="course_ids[]" value="<?= (int)$c['id'] ?>" class="js-sub-course"<?= in_array((int)$c['id'], $form['courses'], true) ? ' checked' : '' ?>> <span><?= e(Course::pickerLabel($c)) ?></span></label>
                    <?php endforeach; ?>
                </div>
                <span class="hint" style="margin-top: 4px; display: block;">A course page and its plans list the subjects ticked here.</span>
            </div>
        <?php endif; ?>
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
    // A common subject's button writes its name into the box.
    document.querySelectorAll('#sub-chips button').forEach(function (b) {
        b.addEventListener('click', function () { var n = document.getElementById('sub-name'); n.value = b.dataset.name; n.focus(); });
    });
    // Edit fills the window from the card; Add empties it. Without script both are links.
    var dlg = document.getElementById('pp-subject');
    if (!dlg || typeof dlg.showModal !== 'function') return;
    var title = document.getElementById('pp-subject-title'), save = document.getElementById('sub-save'), chips = document.getElementById('sub-chips');
    function fill(d) {
        document.getElementById('sub-id').value = d.id || '';
        document.getElementById('sub-name').value = d.name || '';
        document.getElementById('sub-sort').value = d.sort || <?= count($subjects) + 1 ?>;
        document.getElementById('sub-active').checked = d.active !== '0';
        var mine = (d.courses || '').split(',');
        document.querySelectorAll('.js-sub-course').forEach(function (c) { c.checked = mine.indexOf(c.value) !== -1; });
        if (chips) chips.hidden = !!d.id;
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
