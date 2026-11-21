<?php
/**
 * One teacher's class test for the admin (lib/TeacherTest.php): its paper
 * with answers, its results, and publishing them if the teacher has not.
 * Kept to the admin's branches (TeacherTest::mayManage()).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('class_tests');

$me = Auth::user();
$id = (int)($_GET['id'] ?? 0);
$test = TeacherTest::find($id);
if (!$test || !TeacherTest::mayManage($me, $test)) {
    flash('That test is not one you can open.', 'error');
    redirect('admin/teacher_tests.php');
}
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if (($_POST['action'] ?? '') === 'publish') {
            $n = TeacherTest::publish($me, $id);
            flash('Results published. ' . $n . ' student' . ($n === 1 ? '' : 's') . ' can now see their marks and answers.');
            redirect('admin/teacher_test.php?id=' . $id);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
    $test = TeacherTest::find($id);
}

$state = TeacherTest::state($test);
$items = TeacherTest::items($id);
$counts = TeacherTest::counts($items);
$stateLabel = ['draft' => 'Draft: no student sees it', 'cancelled' => 'Cancelled', 'upcoming' => 'Sent: opens later', 'open' => 'Open now', 'closed' => 'Closed'];
if ($test['status'] === 'sent') {
    $roster = TeacherTest::roster($test);
    $sum = TeacherTest::summary($roster);
    $publishBlock = TeacherTest::publishBlock($test);
}

$pageTitle = (string)$test['title'];
$navKey    = 'class-tests';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="document.querySelectorAll('.tt-math').forEach(function (el) { renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false }); });"></script>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-body">
        <span class="pill <?= $state === 'open' ? 'pill-ok' : ($state === 'cancelled' ? 'pill-danger' : '') ?>"><?= e($stateLabel[$state] ?? $state) ?></span>
        <?php if ($test['results_at']): ?><span class="pill pill-ok">Results published</span><?php endif; ?>
        <p style="margin: 8px 0 0;">By <?= e((string)($test['teacher_name'] ?? 'a teacher')) ?> · <?= e(TeacherTest::batchNames($id)) ?> · <?= e(fmt_datetime((string)$test['opens_at'])) ?> to <?= e(fmt_datetime((string)$test['closes_at'])) ?> · <?= (int)$test['duration_min'] ?> minutes</p>
        <p class="cell-sub" style="margin: 4px 0 0;">
            <?= count($items) ?> question<?= count($items) === 1 ? '' : 's' ?><?php foreach ($counts as $type => $n): ?> · <?= $n ?> <?= e(mb_strtolower(TeacherTest::TYPES[$type])) ?> (<?= e(TeacherTest::marking($test, $type)) ?>)<?php endforeach; ?>
        </p>
    </div>
</div>

<?php if ($test['status'] === 'sent'): ?>
    <div class="panel" id="results">
        <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
            <span>Results: <?= $sum['sat'] ?> of <?= $sum['students'] ?> sat it<?= $sum['avg'] !== null ? ', average ' . e(TeacherTest::num(round($sum['avg'], 1))) . ' / ' . e(TeacherTest::num($sum['max'])) : '' ?></span>
            <?php if (!$test['results_at']): ?>
                <?php if ($publishBlock === null): ?>
                    <form method="post" action="teacher_test.php?id=<?= $id ?>" class="inline-form" onsubmit="return confirm('Publish the results? Every student sees their marks and answers, and is emailed.');">
                        <?= csrf_field() ?><input type="hidden" name="action" value="publish">
                        <button type="submit" class="btn btn-primary btn-sm">Publish results</button>
                    </form>
                <?php else: ?>
                    <span class="cell-sub"><?= e($publishBlock) ?></span>
                <?php endif; ?>
            <?php else: ?>
                <span class="cell-sub">Published <?= e(fmt_datetime((string)$test['results_at'])) ?></span>
            <?php endif; ?>
        </div>
        <div class="panel-body" style="padding-top: 0;">
            <?php if ($written = TeacherTest::writtenQuestions($test)): $waiting = TeacherTest::pendingCount($id); ?>
                <p style="margin: 12px 0 0;"><a class="btn btn-sm <?= $waiting ? 'btn-primary' : '' ?>" href="<?= e(url('admin/teacher_test_check.php?id=' . $id)) ?>">Check written answers</a>
                    <span class="cell-sub"><?= $waiting ? $waiting . ' waiting for marks; results can be published once all are checked.' : 'Every written answer handed in so far is checked.' ?></span></p>
            <?php endif; ?>
        </div>
        <?php if ($roster): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Rank</th><th>Student</th><th>Paper</th><th>Score</th><th>Right / wrong / blank</th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($roster as $r): ?>
                        <tr>
                            <td><?= $r['rank'] !== null ? (int)$r['rank'] : '<span class="cell-sub">—</span>' ?></td>
                            <td class="cell-main"><?= e((string)$r['name']) ?><?php if ($r['roll_no']): ?> <span class="cell-sub"><?= e((string)$r['roll_no']) ?></span><?php endif; ?></td>
                            <td><?php if ($r['status'] === null): ?><span class="cell-sub">Not started</span><?php elseif ($r['status'] === 'in_progress'): ?><span class="pill pill-warn">Sitting it</span><?php else: ?><?= e(fmt_datetime((string)$r['submitted_at'])) ?><?php endif; ?></td>
                            <td><?= $r['rank'] !== null ? '<b>' . e(TeacherTest::num((float)$r['score'])) . '</b> / ' . e(TeacherTest::num((float)$r['max_score'])) : '' ?><?php if ((int)($r['to_check'] ?? 0) > 0): ?> <span class="pill pill-warn"><?= (int)$r['to_check'] ?> to check</span><?php endif; ?></td>
                            <td><?= $r['rank'] !== null ? (int)$r['correct_count'] . ' / ' . (int)$r['wrong_count'] . ' / ' . max(0, (int)$r['total_questions'] - (int)$r['attempted_count']) : '' ?></td>
                            <td class="actions"><?php if ($r['rank'] !== null): ?><a class="btn btn-sm" href="<?= e(url('admin/attempt_view.php?id=' . (int)$r['attempt_id'])) ?>">Paper</a><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="panel" id="paper">
    <div class="panel-head">The paper</div>
    <?php if (!$items): ?>
        <div class="panel-body"><span class="cell-sub">No questions yet.</span></div>
    <?php else: ?>
        <?php $paperItems = $items; $paperRemove = null; require __DIR__ . '/../includes/teacher_test_paper.php'; ?>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
