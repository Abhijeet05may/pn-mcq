<?php
/**
 * Class tests from the student's batches (lib/TeacherTest.php, Phase 4):
 * what is open, what comes later, and the result once the teacher has
 * published it. Starting goes through instructions.php like any test.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('class_tests');
$sid = (int)Student::id();
if ($sid === 0) {
    flash('Class tests are for students of a batch. Sign in to see yours.', 'error');
    redirect('student/select.php');
}

$all = TeacherTest::forStudent($sid);
$now = [];
$later = [];
$done = [];
foreach ($all as $t) {
    $state = TeacherTest::state($t);
    if ($t['attempt_id'] !== null && $t['attempt_status'] !== 'in_progress') {
        $done[] = $t;
    } elseif ($state === 'open' || $t['attempt_id'] !== null) {
        $now[] = $t;
    } elseif ($state === 'upcoming') {
        $later[] = $t;
    } else {
        $done[] = $t;
    }
}
$showResults = get_setting('show_result_to_student') === '1';

/** One test as a card, with what the student may do. */
$card = static function (array $t) use ($showResults): void {
    $state = TeacherTest::state($t);
    $sat = $t['attempt_id'] !== null && $t['attempt_status'] !== 'in_progress';
    $pill = match (true) {
        $sat && !$t['result_hidden'] && $showResults => ['ok', 'Result out'],
        $sat => ['live', 'Handed in'],
        $t['attempt_id'] !== null => ['warn', 'In progress'],
        $state === 'open' => ['warn', 'Open now'],
        $state === 'upcoming' => ['', 'Opens later'],
        default => ['bad', 'Missed'],
    }; ?>
    <section class="s-card ct">
        <div class="ct-top">
            <b><?= e((string)$t['title']) ?></b>
            <span class="s-pill <?= $pill[0] ?>"><?= e($pill[1]) ?></span>
        </div>
        <p class="s-small s-muted" style="margin: 0;">
            <?= (int)$t['items'] ?> questions · <?= (int)$t['duration_min'] ?> minutes<?= $t['teacher_name'] ? ' · ' . e((string)$t['teacher_name']) : '' ?><br>
            Open <?= e(fmt_datetime((string)$t['opens_at'])) ?> to <?= e(fmt_datetime((string)$t['closes_at'])) ?>
        </p>
        <?php if ($sat): ?>
            <?php if (!$t['result_hidden'] && $showResults): ?>
                <div class="ct-row">
                    <span class="ct-score"><?= e(TeacherTest::num((float)$t['score'])) ?> <small>/ <?= e(TeacherTest::num((float)$t['max_score'])) ?></small></span>
                    <form method="post" action="<?= e(url('student/open_attempt.php')) ?>">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$t['attempt_id'] ?>">
                        <button type="submit" class="s-btn">See the result</button>
                    </form>
                </div>
            <?php elseif ($t['result_hidden']): ?>
                <p class="s-small" style="margin: 0;">Your answers are in. Your teacher will publish the result.</p>
            <?php endif; ?>
        <?php elseif ($t['attempt_id'] !== null): ?>
            <form method="post" action="<?= e(url('student/open_attempt.php')) ?>">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$t['attempt_id'] ?>">
                <button type="submit" class="s-btn">Carry on</button>
            </form>
        <?php elseif ($state === 'open'): ?>
            <a class="s-btn" href="<?= e(url('student/instructions.php?mode=teacher&t=' . (int)$t['id'])) ?>">Start the test</a>
            <?php if (TeacherTest::minutesNow($t) < (int)$t['duration_min']): ?>
                <p class="s-small s-muted" style="margin: 0;">It closes soon: you would have <?= TeacherTest::minutesNow($t) ?> minutes.</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php };

ob_start(); ?>
<style>
    .ct { display: flex; flex-direction: column; gap: 10px; }
    .ct-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
    .ct .s-btn { align-self: flex-start; }
    .ct-row { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
    .ct-score { font-size: 24px; font-weight: 800; color: var(--s-primary); font-variant-numeric: tabular-nums; }
    .ct-score small { font-size: 14px; color: var(--s-ink-dim); font-weight: 600; }
    .ct-list { display: flex; flex-direction: column; gap: 10px; }
</style>
<?php
student_shell_start('Class tests', 'class-tests', ['head' => ob_get_clean()]);
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>Class tests</h1>
        <p>Tests your teachers set for your batches. Each can be sat once while it is open; the result shows when your teacher publishes it.</p>
    </div>

    <?php if (!$all): ?>
        <section class="s-card"><p class="s-muted">No class tests yet. When a teacher sets one for your batch, it shows here.</p></section>
    <?php endif; ?>

    <?php if ($now): ?>
        <h2 class="s-label" style="margin: 8px 0 0;">Open now · <?= count($now) ?></h2>
        <div class="ct-list"><?php foreach ($now as $t) { $card($t); } ?></div>
    <?php endif; ?>

    <?php if ($later): ?>
        <h2 class="s-label" style="margin: 8px 0 0;">Coming up</h2>
        <div class="ct-list"><?php foreach ($later as $t) { $card($t); } ?></div>
    <?php endif; ?>

    <?php if ($done): ?>
        <h2 class="s-label" style="margin: 8px 0 0;">Sat and earlier</h2>
        <div class="ct-list"><?php foreach ($done as $t) { $card($t); } ?></div>
    <?php endif; ?>
</main>
<?php student_shell_end(); ?>
