<?php
/**
 * DPP: daily practice problems. Two parts, each a tab when both are there:
 * DPPs a teacher set online for the student's batches (lib/TeacherTest.php,
 * kind 'dpp', migration 097), done through instructions.php like any test,
 * with no clock and the result at once; and the study library's DPP files
 * (student/notes.php, Notes::PAGES), which keeps its own addresses.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/dpp_tabs.php';

Student::requireStudent();
$sid = (int)Student::id();
$online = $sid > 0 && Features::on('dpp') && TeacherTest::ready() && TeacherTest::kindReady() && Batch::idsOf($sid);
$filesOn = Notes::enabled() && (Notes::pageCounts()['dpp'] ?? 0) > 0;
$wantsFiles = ($_GET['tab'] ?? '') === 'files' || isset($_GET['class']) || isset($_GET['subject']) || isset($_GET['chapter']) || isset($_GET['q']);

if (!$online || ($filesOn && $wantsFiles)) {
    // The files, as before; with the tabs when the teacher's DPPs are there too.
    $dppTabs = $online ? dpp_tabs('files', TeacherTest::openCount($sid, 'dpp')) : null;
    $notesPage = 'dpp';
    require __DIR__ . '/notes.php';
    return;
}

$all = TeacherTest::forStudent($sid, 'dpp');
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
$openCount = count(array_filter($now, static fn($t) => $t['attempt_id'] === null));
$showResults = get_setting('show_result_to_student') === '1';

/** One DPP as a card, with what the student may do. */
$card = static function (array $t) use ($showResults): void {
    $state = TeacherTest::state($t);
    $sat = $t['attempt_id'] !== null && $t['attempt_status'] !== 'in_progress';
    $untimed = TeacherTest::untimed($t);
    $pill = match (true) {
        $sat && !$t['result_hidden'] && $showResults => ['ok', 'Done'],
        $sat => ['live', 'Handed in'],
        $t['attempt_id'] !== null => ['warn', 'In progress'],
        $state === 'open' => ['warn', 'To do'],
        $state === 'upcoming' => ['', 'Opens later'],
        default => ['bad', 'Missed'],
    }; ?>
    <section class="s-card ct">
        <div class="ct-top">
            <b><?= e((string)$t['title']) ?></b>
            <span class="s-pill <?= $pill[0] ?>"><?= e($pill[1]) ?></span>
        </div>
        <p class="s-small s-muted" style="margin: 0;">
            <?= (int)$t['items'] ?> questions · <?= $untimed ? 'no time limit' : (int)$t['duration_min'] . ' minutes' ?><?= $t['teacher_name'] ? ' · ' . e((string)$t['teacher_name']) : '' ?><br>
            <?= $state === 'upcoming' ? 'Opens ' . e(fmt_datetime((string)$t['opens_at'])) . ' · ' : '' ?>Hand in by <?= e(fmt_datetime((string)$t['closes_at'])) ?>
        </p>
        <?php if ($sat): ?>
            <?php if (!$t['result_hidden'] && $showResults): ?>
                <div class="ct-row">
                    <span class="ct-score"><?= e(TeacherTest::num((float)$t['score'])) ?> <small>/ <?= e(TeacherTest::num((float)$t['max_score'])) ?></small></span>
                    <form method="post" action="<?= e(url('student/open_attempt.php')) ?>">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$t['attempt_id'] ?>">
                        <button type="submit" class="s-btn">See answers and solutions</button>
                    </form>
                </div>
            <?php endif; ?>
        <?php elseif ($t['attempt_id'] !== null): ?>
            <form method="post" action="<?= e(url('student/open_attempt.php')) ?>">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$t['attempt_id'] ?>">
                <button type="submit" class="s-btn">Carry on</button>
            </form>
        <?php elseif ($state === 'open'): ?>
            <a class="s-btn" href="<?= e(url('student/instructions.php?mode=teacher&t=' . (int)$t['id'])) ?>">Start the DPP</a>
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
student_shell_start('DPP', 'dpp', ['head' => ob_get_clean()]);
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>DPP</h1>
        <p>Daily practice problems from your teachers. Do each one before it closes; there is no clock, and you see your marks and the solutions as soon as you hand it in.</p>
    </div>
    <?php if ($filesOn): ?><?= dpp_tabs('teacher', $openCount) ?><?php endif; ?>

    <?php if (!$all): ?>
        <section class="s-card"><p class="s-muted">No DPP yet. When a teacher sets one for your batch, it shows here.</p></section>
    <?php endif; ?>

    <?php if ($now): ?>
        <h2 class="s-label" style="margin: 8px 0 0;">To do · <?= count($now) ?></h2>
        <div class="ct-list"><?php foreach ($now as $t) { $card($t); } ?></div>
    <?php endif; ?>

    <?php if ($later): ?>
        <h2 class="s-label" style="margin: 8px 0 0;">Coming up</h2>
        <div class="ct-list"><?php foreach ($later as $t) { $card($t); } ?></div>
    <?php endif; ?>

    <?php if ($done): ?>
        <h2 class="s-label" style="margin: 8px 0 0;">Done and earlier</h2>
        <div class="ct-list"><?php foreach ($done as $t) { $card($t); } ?></div>
    <?php endif; ?>
</main>
<?php student_shell_end(); ?>
