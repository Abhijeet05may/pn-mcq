<?php
/**
 * Marks of tests the student sat on paper (lib/OfflineTest.php, migration
 * 058): each published test with the marks, rank among those who sat it,
 * the class average and the teacher's remark. Nothing shows before the
 * results are published, nor while results are hidden from students.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('offline_tests');
$sid = (int)Student::id();
if ($sid === 0) {
    flash('Test marks are for students of a batch. Sign in to see yours.', 'error');
    redirect('student/select.php');
}
$rows = OfflineTest::forStudent($sid);
$hidden = get_setting('show_result_to_student') !== '1';

ob_start(); ?>
<style>
    .om { display: flex; flex-direction: column; gap: 8px; }
    .om-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
    .om-score { font-size: 24px; font-weight: 800; color: var(--s-primary); font-variant-numeric: tabular-nums; }
    .om-score small { font-size: 14px; color: var(--s-ink-dim); font-weight: 600; }
    .om-facts { display: flex; gap: 16px; flex-wrap: wrap; }
    .om-list { display: flex; flex-direction: column; gap: 10px; }
    .om-remark { margin: 0; padding: 8px 10px; border-radius: 8px; background: var(--s-primary-soft); }
</style>
<?php
student_shell_start('Test marks', 'offline-marks', ['head' => ob_get_clean()]);
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>Test marks</h1>
        <p>Tests you sat on paper in class. Marks show once your teacher publishes them.</p>
    </div>

    <?php if ($hidden): ?>
        <section class="s-card"><p class="s-muted">Results are not shown to students at the moment.</p></section>
    <?php elseif (!$rows): ?>
        <section class="s-card"><p class="s-muted">No marks yet. When your teacher publishes a test's marks, they show here.</p></section>
    <?php else: ?>
        <div class="om-list">
            <?php foreach ($rows as $r):
                $pct = !$r['absent'] && (float)$r['max_marks'] > 0 ? round((float)$r['marks'] / (float)$r['max_marks'] * 100) : null; ?>
                <section class="s-card om">
                    <div class="om-top">
                        <div>
                            <b><?= e((string)$r['title']) ?></b>
                            <p class="s-small s-muted" style="margin: 2px 0 0;"><?= e(implode(' · ', array_filter([(string)($r['subject_name'] ?? ''), date('j M Y', (int)strtotime((string)$r['held_on'])), (string)$r['batch_name']]))) ?></p>
                        </div>
                        <?php if ($r['absent']): ?>
                            <span class="s-pill bad">Absent</span>
                        <?php else: ?>
                            <span class="om-score"><?= e(OfflineTest::num((float)$r['marks'])) ?> <small>/ <?= e(OfflineTest::num((float)$r['max_marks'])) ?></small></span>
                        <?php endif; ?>
                    </div>
                    <div class="om-facts s-small">
                        <?php if ($pct !== null): ?><span><b><?= $pct ?>%</b></span><?php endif; ?>
                        <?php if ($r['rank_no'] !== null && Access::allows('leaderboard')): ?><span>Rank <b><?= (int)$r['rank_no'] ?></b> of <?= (int)$r['sat'] ?></span><?php endif; ?>
                        <?php if ($r['average'] !== null): ?><span>Class average <b><?= e(OfflineTest::num((float)$r['average'])) ?></b></span><?php endif; ?>
                    </div>
                    <?php if ($r['remark']): ?>
                        <p class="om-remark s-small"><span class="s-muted">From your teacher:</span> <?= e((string)$r['remark']) ?></p>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>
<?php student_shell_end(); ?>
