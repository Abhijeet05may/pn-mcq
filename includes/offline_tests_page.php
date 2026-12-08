<?php
/**
 * Offline tests, the list and the form to add one (lib/OfflineTest.php,
 * migration 058), shared by teacher/offline_tests.php and
 * admin/offline_tests.php. The page has signed the person in and set:
 *   $listPage   its own path ('teacher/offline_tests.php')
 *   $sheetPage  where one test's marks are typed ('teacher/offline_test.php')
 *   $area, $navKey for the header.
 *
 * The add form is a window (1.94.0, includes/popup.php), open again with what
 * was typed when its save came back refused.
 */
require_once __DIR__ . '/popup.php';
$me = Auth::user();
$isTeacher = Auth::role() === ROLE_TEACHER;
$errors = [];
$batches = $isTeacher
    ? array_values(array_filter(Batch::ofTeacher((int)$me['id']), static fn($b) => (int)$b['is_active'] === 1))
    : Db::all('SELECT b.id, b.name FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
$blank = ['batch_id' => (int)($_GET['batch'] ?? 0), 'subject_id' => 0, 'title' => '', 'held_on' => date('Y-m-d'), 'max_marks' => '', 'note' => ''];
$form = $blank;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form = array_merge($blank, array_intersect_key($_POST, $blank));
    try {
        $id = OfflineTest::create($me, $form);
        flash('Test added. Type the marks below; students see nothing until you publish.');
        redirect($sheetPage . '?id=' . $id);
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$subjects = Db::all('SELECT id, name FROM subjects ORDER BY name');
$mySubjects = $isTeacher ? Teacher::subjects((int)$me['id']) : null;
if ($mySubjects !== null) {
    $subjects = array_values(array_filter($subjects, static fn($s) => in_array((int)$s['id'], $mySubjects, true)));
}
$filter = $isTeacher ? 0 : (int)($_GET['batch'] ?? 0);
$list = $isTeacher ? OfflineTest::listForTeacher((int)$me['id']) : OfflineTest::listForAdmin($filter);

$formOpen = (bool)$errors;
$pageTitle = 'Offline tests';
require __DIR__ . '/header.php';
?>
<?= pp_assets() ?>

<?php if ($batches): ?>
<?= pp_open('offline', 'Add a test sat on paper', 'Its marks are typed next; students see nothing until you publish.', $formOpen, 'wide') ?>
            <form method="post" action="<?= e(basename($listPage)) ?>">
                <?= csrf_field() ?>
              <div class="pp-body">
                <?php foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; ?>
                <div class="pp-grid">
                    <div class="form-group">
                        <label class="form-label" for="o-batch">Batch</label>
                        <select id="o-batch" name="batch_id" class="form-control" required>
                            <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <?php if (count($subjects) > 1 || ($mySubjects === null && $subjects)): ?>
                        <div class="form-group">
                            <label class="form-label" for="o-subject">Subject <span class="cell-sub">optional</span></label>
                            <select id="o-subject" name="subject_id" class="form-control">
                                <option value="0">—</option>
                                <?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$form['subject_id'] === (int)$s['id'] ? 'selected' : '' ?>><?= e((string)$s['name']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    <?php elseif ($subjects): ?>
                        <input type="hidden" name="subject_id" value="<?= (int)$subjects[0]['id'] ?>">
                    <?php endif; ?>
                </div>
                    <div class="form-group">
                        <label class="form-label" for="o-title">Title</label>
                        <input type="text" id="o-title" name="title" class="form-control" maxlength="160" required placeholder="Unit test 3: Laws of motion" value="<?= e((string)$form['title']) ?>">
                    </div>
                <div class="pp-grid">
                    <div class="form-group">
                        <label class="form-label" for="o-day">Held on</label>
                        <input type="date" id="o-day" name="held_on" class="form-control" required max="<?= e(date('Y-m-d')) ?>" value="<?= e((string)$form['held_on']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="o-max">Out of</label>
                        <input type="number" id="o-max" name="max_marks" class="form-control" min="1" max="10000" step="0.5" required value="<?= e((string)$form['max_marks']) ?>">
                    </div>
                </div>
                    <div class="form-group">
                        <label class="form-label" for="o-note">Syllabus or a note <span class="cell-sub">optional, students see it</span></label>
                        <input type="text" id="o-note" name="note" class="form-control" maxlength="2000" placeholder="Chapters 4 and 5" value="<?= e((string)$form['note']) ?>">
                    </div>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="<?= e(basename($listPage)) ?>">Cancel</a><button type="submit" class="btn btn-primary">Add and type marks</button></div>
            </form>
<?= pp_close() ?>
<?php endif; ?>

<div class="panel">
    <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;">
        <span><?= $isTeacher ? 'Tests of your batches' : 'Every batch\'s tests' ?></span>
        <span style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
        <?php if ($batches): ?><a class="btn btn-sm btn-primary" href="<?= e(basename($listPage)) ?>?open=offline#pp-offline" data-pp="pp-offline">+ Add a test sat on paper</a><?php else: ?><span class="cell-sub"><?= $isTeacher ? 'You have no batch yet.' : 'There is no active batch yet.' ?></span><?php endif; ?>
        <?php if (!$isTeacher && $batches): ?>
            <form method="get" action="<?= e(basename($listPage)) ?>" class="inline-form">
                <select name="batch" class="form-control" onchange="this.form.submit()" aria-label="Batch">
                    <option value="0">All batches</option>
                    <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $filter === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                </select>
                <noscript><button type="submit" class="btn btn-sm">Show</button></noscript>
            </form>
        <?php endif; ?>
        </span>
    </div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub">None yet.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Test</th><th>Batch</th><th>Held on</th><th>Marks typed</th><th>Average</th><th>Results</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($list as $t): ?>
                    <tr>
                        <td class="cell-main">
                            <a href="<?= e(url($sheetPage . '?id=' . (int)$t['id'])) ?>"><?= e((string)$t['title']) ?></a>
                            <span class="cell-sub" style="display: block;"><?= e(implode(' · ', array_filter([(string)($t['subject_name'] ?? ''), 'Out of ' . OfflineTest::num((float)$t['max_marks']), 'Added by ' . (string)($t['teacher_name'] ?? 'staff')]))) ?></span>
                        </td>
                        <td><?= e((string)$t['batch_name']) ?></td>
                        <td><?= e(date('j M Y', (int)strtotime((string)$t['held_on']))) ?></td>
                        <td><?= (int)$t['entered'] ?> / <?= (int)$t['students'] ?></td>
                        <td><?= $t['average'] !== null ? e(OfflineTest::num((float)$t['average'])) : '<span class="cell-sub">—</span>' ?></td>
                        <td><?= $t['results_at'] !== null ? '<span class="pill pill-ok">Published</span>' : ((int)$t['entered'] > 0 ? '<span class="pill pill-warn">Not published</span>' : '<span class="cell-sub">No marks yet</span>') ?></td>
                        <td class="actions"><a class="btn btn-sm btn-primary" href="<?= e(url($sheetPage . '?id=' . (int)$t['id'])) ?>"><?= $t['results_at'] !== null ? 'Open' : 'Type marks' ?></a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/footer.php'; ?>
