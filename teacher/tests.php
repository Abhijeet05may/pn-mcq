<?php
/**
 * A teacher's class tests (lib/TeacherTest.php, Phase 4): make one for their
 * batches, then build and send it on teacher/test.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_TEACHER);
Features::guard('class_tests');

$tid = (int)Auth::user()['id'];
$errors = [];
$batches = array_filter(Batch::ofTeacher($tid), static fn($b) => (int)$b['is_active'] === 1);
$form = TeacherTest::blank();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form = array_merge($form, array_intersect_key($_POST, $form), [
        'kind' => 'test',
        'multi_partial' => empty($_POST['multi_partial']) ? 0 : 1,
        'shuffle' => empty($_POST['shuffle']) ? 0 : 1,
        'batch_ids' => array_map('intval', (array)($_POST['batch_ids'] ?? [])),
        'student_ids' => array_map('intval', (array)($_POST['student_ids'] ?? [])),
    ]);
    try {
        $id = TeacherTest::save($tid, $form);
        flash('Test made as a draft. Add its questions, then send it.');
        redirect('teacher/test.php?id=' . $id);
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$list = TeacherTest::forTeacher($tid);
// Each batch's students, for "Only some students" (migration 067).
$rosters = [];
foreach ($batches as $b) {
    $rosters[(int)$b['id']] = ['name' => (string)$b['name'], 'students' => Batch::members((int)$b['id'])];
}
$stateLabel = ['draft' => 'Draft', 'cancelled' => 'Cancelled', 'upcoming' => 'Opens later', 'open' => 'Open now', 'closed' => 'Closed'];

// The new test form is a window (1.94.0), open again with what was typed when its save came back refused.
$formOpen = (bool)$errors;
$formErrors = $errors;

$pageTitle = 'Class tests';
$area      = AREA_TEACHER;
$navKey    = 'teacher-tests';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>

<div class="panel">
    <div class="panel-head panel-head-split"><span>Your class tests</span><?php if ($batches): ?><a class="btn btn-sm btn-primary" href="tests.php?open=test#pp-test" data-pp="pp-test">+ New class test</a><?php else: ?><span class="cell-sub">You have no batch yet.</span><?php endif; ?></div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub">None yet. Press New class test.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Test</th><th>Batches</th><th>Open</th><th>Questions</th><th>Sat</th><th>Results</th></tr></thead>
                <tbody>
                <?php foreach ($list as $t):
                    $state = TeacherTest::state($t); ?>
                    <tr>
                        <td class="cell-main"><a href="<?= e(url('teacher/test.php?id=' . (int)$t['id'])) ?>"><?= e((string)$t['title']) ?></a>
                            <span class="cell-sub" style="display: block;"><?= e($stateLabel[$state] ?? $state) ?> · <?= (int)$t['duration_min'] ?> min</span></td>
                        <td><?= e((string)$t['batch_names']) ?></td>
                        <td class="cell-sub"><?= e(fmt_datetime((string)$t['opens_at'])) ?> to<br><?= e(fmt_datetime((string)$t['closes_at'])) ?></td>
                        <td><?= (int)$t['items'] ?></td>
                        <td><?= (int)$t['sat'] ?></td>
                        <td><?php if ($t['results_at']): ?><span class="pill pill-ok">Published</span><?php elseif ($state === 'closed'): ?><span class="pill pill-warn">To publish</span><?php else: ?><span class="cell-sub">—</span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php if ($batches): ?>
    <?= pp_open('test', 'New class test', 'Made as a draft: add its questions, then send it to the batches.', $formOpen, 'xwide') ?>
    <?php require __DIR__ . '/../includes/teacher_test_form.php'; ?>
    <?= pp_close() ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
