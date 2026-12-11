<?php
/**
 * Every teacher's class tests (lib/TeacherTest.php, Phase 4), kept to the
 * admin's branches.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('class_tests');

$list = TeacherTest::forAdmin();
$stateLabel = ['draft' => 'Draft', 'cancelled' => 'Cancelled', 'upcoming' => 'Opens later', 'open' => 'Open now', 'closed' => 'Closed'];

$pageTitle = 'Class tests';
$navKey    = 'class-tests';
require __DIR__ . '/../includes/header.php';
?>
<?php if (Teaching::allowed()): // An admin who teaches makes class tests as a teacher (2.10.5). ?>
    <div class="notice notice-info">You teach a batch. To make a class test for it, open the <a href="<?= e(url('teacher/tests.php')) ?>">Teacher panel's Class tests</a>.</div>
<?php endif; ?>
<div class="panel">
    <div class="panel-head">Teachers' class tests</div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub">No teacher has made a class test yet. Teachers make them under Class tests in their own menu.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Test</th><th>Teacher</th><th>Batches</th><th>Open</th><th>Questions</th><th>Sat</th><th>Results</th></tr></thead>
                <tbody>
                <?php foreach ($list as $t):
                    $state = TeacherTest::state($t); ?>
                    <tr>
                        <td class="cell-main"><?php if (TeacherTest::kindOf($t) === 'dpp'): ?><span class="pill">DPP</span> <?php endif; ?><a href="<?= e(url('admin/teacher_test.php?id=' . (int)$t['id'])) ?>"><?= e((string)$t['title']) ?></a>
                            <span class="cell-sub" style="display: block;"><?= e($stateLabel[$state] ?? $state) ?> · <?= TeacherTest::untimed($t) ? 'no time limit' : (int)$t['duration_min'] . ' min' ?></span></td>
                        <td><?= e((string)($t['teacher_name'] ?? '')) ?></td>
                        <td><?= e((string)$t['batch_names']) ?></td>
                        <td class="cell-sub"><?= e(fmt_datetime((string)$t['opens_at'])) ?> to<br><?= e(fmt_datetime((string)$t['closes_at'])) ?></td>
                        <td><?= (int)$t['items'] ?></td>
                        <td><?= (int)$t['sat'] ?></td>
                        <td><?php if (TeacherTest::kindOf($t) === 'dpp'): ?><span class="cell-sub">When handed in</span><?php elseif ($t['results_at']): ?><span class="pill pill-ok">Published</span><?php elseif ($state === 'closed'): ?><span class="pill pill-warn">Not published</span><?php else: ?><span class="cell-sub">—</span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
