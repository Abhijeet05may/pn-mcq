<?php
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
if (empty($_SESSION['attempt_id'])) {
    redirect('student/info.php');
}

$attemptId = (int)$_SESSION['attempt_id'];
$attempt = Attempt::find($attemptId);

if (!$attempt) {
    redirect('student/info.php');
}

// Inside the grace window the test screen is the one that closes the
// paper, after sending whatever answers it is still holding.
if (Attempt::acceptsAnswers($attempt)) {
    redirect('student/quiz.php');
}

// Ensure it is marked as submitted if deadline passed but it wasn't submitted explicitly
if ($attempt['status'] === 'in_progress') {
    Attempt::submit($attemptId, true);
    $attempt = Attempt::find($attemptId);
}

// The institute's setting, and for a class test its teacher's publishing.
$showResult = Attempt::resultShown($attempt);
$waitsForTeacher = get_setting('show_result_to_student') === '1' && !$showResult && $attempt['mode'] === 'teacher';
// The institute's setting, and then what this person's account or plan includes.
// Solutions and rank as the student's plan gives them for this paper's course.
$showSolutions = get_setting('show_solutions_after') === '1' && Access::allows('solutions', null, (string)($attempt['category'] ?? ''));
$showRank = Access::allows('leaderboard', null, (string)($attempt['category'] ?? ''));

$questions = [];
$answers = [];
$passages = [];
if ($showResult) {
    $questions = Attempt::questions($attemptId, true);
    $answers = Attempt::answers($attemptId, true);
    $passages = Attempt::passages($questions);
    $report = Attempt::report($attempt, $questions, $answers);
    if (!$showRank) {
        $report['rank'] = null;
    }
}
// Keys put right after the paper closed, and the window to challenge one
// (lib/Rescore.php, lib/KeyChallenge.php, migration 079).
$rescores = $showResult ? Rescore::forAttempt($attemptId) : [];
$keyWindow = $showResult ? KeyChallenge::window($attempt) : null;
$provisional = $keyWindow !== null && KeyChallenge::provisional($attempt);
$myChallenges = $keyWindow !== null ? KeyChallenge::forAttempt($attemptId) : [];
$challengesLeft = KeyChallenge::MAX_PER_PAPER - count($myChallenges);
$retryable = $showResult && !in_array($attempt['mode'], ['teacher', 'dpp'], true)
    && (int)$attempt['total_questions'] > (int)$attempt['correct_count']
    && Access::allows('retry_practice', null, (string)($attempt['category'] ?? ''));

// Which questions this student has already reported, so the form is
// offered once and then replaced by a thank-you.
$reported = [];
foreach (Db::all('SELECT question_id FROM question_reports WHERE attempt_id = ?', [$attemptId]) as $row) {
    $reported[(int)$row['question_id']] = true;
}

$aiOn = $showResult && Ai::forStudent(Student::id());
// Each question's level, and how the other students who sat it did (2.3.0).
// Written answers are checked by a person, so they have no share to show.
$statsOn = $showResult && Features::on('result_stats');
$qStats = $statsOn
    ? ItemStats::forResult($attempt, array_column(array_filter($questions, static fn(array $q): bool => $q['question_type'] !== 'subjective'), 'id'))
    : [];
/** A wrong or part-right answer to a question most students got: worth a look first. */
$easyMiss = static function (array $q, string $result) use ($qStats): bool {
    if (!in_array($result, ['wrong', 'partial'], true)) {
        return false;
    }
    $st = $qStats[(int)$q['id']] ?? null;
    return $st !== null ? $st['right'] >= ItemStats::MOST_AT : ($q['difficulty'] ?? '') === 'easy';
};
// A class test's written answers: the photos and the teacher's marks and word (migration 053).
$answerFiles = $showResult && $attempt['mode'] === 'teacher' ? TeacherTest::files($attemptId) : [];
$answerChecks = $showResult && $attempt['mode'] === 'teacher' ? TeacherTest::checks($attemptId) : [];
// A guest's way back to this result (and the email with it, sent once).
$resultLink = Student::id() === null ? ResultLink::ensure($attempt) : null;
$bookmarked = [];
if (Student::id() !== null) {
    foreach (Db::all('SELECT question_id FROM student_questions WHERE student_id = ? AND bookmarked = 1', [Student::id()]) as $row) {
        $bookmarked[(int)$row['question_id']] = true;
    }
}

/** "1,3" as the student knows it: "(a), (c)". */
function answer_letters(?string $stored): string
{
    return implode(', ', array_map(
        static fn(int $n): string => '(' . option_letter($n) . ')',
        parse_options($stored)
    ));
}
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/mistake_chips.php';

$testTitle = $attempt['mode'] === 'mock'
    ? (Db::value('SELECT name FROM exam_patterns WHERE id = ?', [(int)$attempt['pattern_id']]) ?: 'Mock test')
    : (in_array($attempt['mode'], ['daily', 'group', 'teacher', 'dpp'], true) ? Attempt::title($attempt)
    : Attempt::chapterLabel((string)(Db::value('SELECT name FROM chapters WHERE id = ?', [(int)$attempt['chapter_id']]) ?: ''), $attempt['chapter_ids'] ?? null) . ' practice');
// What the student said went wrong with each wrong answer (Notebook::MISTAKE_TYPES).
$mistakeTypes = Student::id() !== null && $showResult
    ? array_column(Db::all('SELECT question_id, mistake_type FROM attempt_answers WHERE attempt_id = ?', [$attemptId]), 'mistake_type', 'question_id')
    : [];
$skipped = max(0, (int)$attempt['total_questions'] - (int)$attempt['attempted_count']);
$resultLabel = ['correct' => 'Correct', 'partial' => 'Partly right', 'wrong' => 'Wrong', 'unattempted' => 'Skipped', 'pending' => 'Being checked'];
$resultPill  = ['correct' => 'ok', 'partial' => 'warn', 'wrong' => 'bad', 'unattempted' => ''];

ob_start(); ?>
<?= Student::id() !== null && $showResult ? mistake_chips_script() : '' ?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="if(window.renderMathInElement) renderMathInElement(document.body, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '\\[', right: '\\]', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false });"></script>
<style>
    .score-hero { display: flex; align-items: center; gap: 16px; flex-wrap: wrap; }
    .score-big { font-size: 40px; font-weight: 800; color: var(--s-primary); line-height: 1; font-variant-numeric: tabular-nums; }
    .score-big small { font-size: 18px; color: var(--s-ink-dim); font-weight: 600; }
    .score-side { display: flex; gap: 20px; margin-left: auto; }
    .score-side div { text-align: center; }
    .score-side b { display: block; font-size: 22px; }
    .q-card { padding: 0; overflow: hidden; }
    .q-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px;
             padding: 12px 16px; background: var(--s-sunken); border-bottom: 1px solid var(--s-line-soft); }
    .q-body { padding: 16px; display: flex; flex-direction: column; gap: 12px; overflow-wrap: anywhere; }
    /* Word figures arrive at print size; a fixed cap keeps one graph from filling the screen. */
    /* In the flex column a picture would stretch to the full width and, held to 320px tall, be squashed:
       it keeps its own size, at the start, and never loses its shape. */
    .q-body img { display: block; max-width: 100%; max-height: 320px; width: auto; height: auto; align-self: flex-start; object-fit: contain; border-radius: var(--s-radius); border: 1px solid var(--s-line-soft); }
    .opts { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; }
    .opts li { display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border-radius: var(--s-radius);
               border: 1px solid var(--s-line-soft); }
    .opts li.is-correct { border-color: var(--s-ok); background: var(--s-ok-soft); }
    .opts li.is-wrong { border-color: var(--s-danger); background: var(--s-danger-soft); }
    .opts .tag { margin-left: auto; font-size: 12px; font-weight: 600; white-space: nowrap; }
    .opts img { max-height: 90px; }
    .ans-line { display: grid; grid-template-columns: auto 1fr; gap: 4px 12px; font-size: 14px;
                background: var(--s-sunken); border-radius: var(--s-radius); padding: 10px 12px; }
    .ans-line dt { color: var(--s-ink-dim); }
    .ans-line dd { margin: 0; font-weight: 600; }
    .sol { background: var(--s-primary-soft); border-radius: var(--s-radius); padding: 12px 14px; }
    .passage { background: var(--s-sunken); border-radius: var(--s-radius); padding: 12px 14px; font-size: 14px; }
    .written-mine, .written-check { display: grid; gap: 8px; }
    .written-text { padding: 10px 12px; background: var(--s-sunken); border-radius: var(--s-radius); }
    .written-shots { display: flex; gap: 8px; flex-wrap: wrap; }
    .written-shots img { width: 120px; height: 120px; object-fit: cover; border-radius: var(--s-radius); border: 1px solid var(--s-line); background: var(--s-figure-bg); }
    .written-check { padding: 10px 12px; border-radius: var(--s-radius); background: var(--s-ok-soft); }
    .written-check .s-label { display: block; }
    .report summary { cursor: pointer; color: var(--s-ink-dim); font-size: 14px; }
    .key-window { padding: 12px 16px; border-left: 4px solid var(--s-ok); }
    .key-window.is-provisional { border-left-color: var(--s-warn); background: var(--s-warn-soft); }
    .key-note { margin: 0; padding: 8px 10px; border-radius: var(--s-radius); background: var(--s-sunken); }
    .report form { display: grid; gap: 8px; margin-top: 10px; padding: 12px; background: var(--s-sunken); border-radius: var(--s-radius); }
    .report textarea { font: inherit; padding: 8px 10px; border: 1px solid var(--s-line); border-radius: var(--s-radius); width: 100%; }
    .filter { display: flex; flex-wrap: wrap; gap: 8px; }
    .filter button { border: 1px solid var(--s-line); background: var(--s-card); color: var(--s-ink-dim); border-radius: 999px;
                     padding: 6px 14px; font: inherit; font-size: 14px; cursor: pointer; min-height: 36px; }
    .filter button.is-active { border-color: var(--s-primary); background: var(--s-primary-soft); color: var(--s-primary); font-weight: 600; }
    .bd-row { display: grid; grid-template-columns: minmax(0, 1fr) 90px 44px; align-items: center; gap: 10px; padding: 9px 0;
              border-bottom: 1px solid var(--s-line-soft); font-size: 14px; }
    .bd-row:last-child { border-bottom: none; }
    .bd-row .s-bar { width: 100%; }
    .bd-row .s-bar.low > span { background: var(--s-warn); }
    .bd-pct { text-align: right; font-weight: 600; }
    /* A question's level and how the others did (2.3.0). The level is told by
       its bars and its word, never by a colour: green, red and amber mean an answer here. */
    .q-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; margin-top: 8px; }
    .lvl { display: inline-flex; align-items: center; gap: 6px; padding: 2px 10px 2px 8px; border-radius: 999px;
           border: 1px solid var(--s-line); background: var(--s-card); color: var(--s-ink); font-size: 12px; font-weight: 600; }
    .lvl-bars { display: inline-flex; align-items: flex-end; gap: 2px; height: 11px; }
    .lvl-bars i { width: 3px; border-radius: 1px; background: var(--s-line); }
    .lvl-bars i:nth-child(1) { height: 5px; }
    .lvl-bars i:nth-child(2) { height: 8px; }
    .lvl-bars i:nth-child(3) { height: 11px; }
    .lvl-easy .lvl-bars i:nth-child(1),
    .lvl-medium .lvl-bars i:nth-child(-n+2),
    .lvl-hard .lvl-bars i { background: var(--s-primary); }
    .q-share { font-size: 13px; color: var(--s-ink-dim); }
    .q-share b { color: var(--s-ink); font-variant-numeric: tabular-nums; }
    .q-chip { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; }
    .q-chip.is-tough { background: var(--s-primary-soft); color: var(--s-primary); }
    .q-chip.is-easy { background: var(--s-warn-soft); color: var(--s-ink); }
    @media print {
        .report, .filter, .q-card[hidden] { display: none !important; }
        .q-card { break-inside: avoid; }
    }
</style>
<?php
student_shell_start('Result', Student::id() !== null ? 'results' : '', ['head' => ob_get_clean()]);
?>
<main class="s-main">
    <div class="s-head-row">
        <div class="s-head">
            <?php if (Student::id() !== null): ?>
                <a class="s-back no-print" href="<?= e(url('student/home.php')) ?>">&lsaquo; Dashboard</a>
            <?php endif; ?>
            <h1><?= e($testTitle) ?></h1>
            <p>Submitted <?= e(fmt_datetime($attempt['submitted_at'])) ?><?= $attempt['status'] === 'expired' ? ' · time ran out' : '' ?>
                · Test screen: <?= e(ExamUi::label(ExamUi::ofAttempt($attempt))) ?></p>
        </div>
        <div class="s-head-actions no-print">
            <?php if ($retryable): ?>
                <form method="post" action="retry.php" class="inline">
                    <?= csrf_field() ?>
                    <button type="submit" class="s-btn">Retry the <?= (int)$attempt['total_questions'] - (int)$attempt['correct_count'] ?> I missed</button>
                </form>
            <?php endif; ?>
            <?php if ($attempt['mode'] === 'dpp' && OwnDpp::offered(Student::id())): ?>
                <a class="s-btn" href="<?= e(url('student/dpp.php?tab=new')) ?>">Make another DPP</a>
            <?php endif; ?>
            <?php if ($showResult): ?>
                <button type="button" class="s-btn outline" onclick="window.print()">Print / PDF</button>
            <?php endif; ?>
            <?php if ($attempt['mode'] === 'group' && ($resultGroup = GroupTest::find((int)$attempt['group_test_id']))): ?>
                <a class="s-btn outline" href="<?= e(url(GroupTest::path($resultGroup))) ?>">Group standings</a>
            <?php endif; ?>
            <?php // A guest who came by their result link after guests were closed cannot start one. ?>
            <?php if (Student::id() !== null || Student::loginMode() !== Student::LOGIN_REQUIRED): ?>
                <a class="s-btn quiet" href="<?= e(url('student/select.php')) ?>">Another test</a>
            <?php endif; ?>
        </div>
    </div>

<?php if ($resultLink !== null): ?>
    <section class="s-card no-print" aria-label="Your result link" style="display: flex; flex-direction: column; gap: 10px;">
        <h2 style="margin: 0;">Keep this result</h2>
        <p class="s-small" style="margin: 0;">
            <?= trim((string)$attempt['email']) !== '' ? 'We have emailed you this link. ' : '' ?>It opens this result at any time, after you type the name and the email or mobile number you used here.
        </p>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <input type="text" class="s-input" id="result-link" value="<?= e($resultLink) ?>" readonly aria-label="Your result link" style="flex: 1; min-width: 0;">
            <button type="button" class="s-btn outline" data-copy="result-link">Copy link</button>
        </div>
        <?php if (Student::signupOpen()): ?>
            <p class="s-small" style="margin: 0;">Want every result, your mistakes and your progress in one place? <a href="<?= e(url('student/signup.php')) ?>">Create a free account</a> with the same email: this test joins it.</p>
        <?php endif; ?>
        <details>
            <summary class="s-small" style="cursor: pointer;">Delete my details</summary>
            <form method="post" action="<?= e(url('r.php')) ?>" style="margin-top: 8px;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="forget">
                <p class="s-small" style="margin: 0 0 8px;">Removes your name, email and mobile from every test you sat as a guest, and stops your result links working. Your marks stay without a name, so other students' ranks do not change. This cannot be undone.</p>
                <button type="submit" class="s-btn quiet sm danger">Delete my details</button>
            </form>
        </details>
    </section>
    <script>
        document.addEventListener('click', function (ev) {
            var b = ev.target.closest ? ev.target.closest('[data-copy]') : null;
            if (!b) return;
            var input = document.getElementById(b.getAttribute('data-copy'));
            input.select();
            var done = function () { b.textContent = 'Copied'; setTimeout(function () { b.textContent = 'Copy link'; }, 2000); };
            if (navigator.clipboard) { navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); }); }
            else { document.execCommand('copy'); done(); }
        });
    </script>
<?php endif; ?>

<?php if (!$showResult): ?>
    <div class="s-card">
        <h2>Test submitted</h2>
        <p class="s-muted"><?= $waitsForTeacher ? 'Your answers have been recorded. Your teacher will publish the result; you will see it here and under Class tests.' : 'Your answers have been recorded. Your institute shares results separately.' ?></p>
    </div>
<?php else: ?>
    <section class="s-card score-hero" aria-label="Score">
        <div>
            <div class="s-label">Your score</div>
            <div class="score-big"><?= e((string)(float)$attempt['score']) ?> <small>/ <?= e((string)(float)$attempt['max_score']) ?></small></div>
        </div>
        <?php if ($report['rank']): ?>
            <div class="score-side">
                <div><b><?= (int)$report['rank']['rank'] ?></b><span class="s-small">Rank of <?= (int)$report['rank']['total'] ?></span></div>
                <div><b><?= e(number_format($report['rank']['percentile'], 1)) ?></b><span class="s-small">Percentile</span></div>
            </div>
        <?php endif; ?>
    </section>

    <div class="s-stats four">
        <div class="s-stat ok"><div class="s-stat-val"><?= (int)$attempt['correct_count'] ?><?= (int)$attempt['partial_count'] ? ' <small>+' . (int)$attempt['partial_count'] . ' part</small>' : '' ?></div><div class="s-stat-lbl">Correct</div></div>
        <div class="s-stat bad"><div class="s-stat-val"><?= (int)$attempt['wrong_count'] ?></div><div class="s-stat-lbl">Wrong</div></div>
        <div class="s-stat"><div class="s-stat-val"><?= $skipped ?></div><div class="s-stat-lbl">Skipped</div></div>
        <div class="s-stat">
            <div class="s-stat-val"><?= e(fmt_duration((int)$report['taken'])) ?></div>
            <div class="s-stat-lbl">Time taken<?php if ($report['spent'] > 0): ?> · <?= e(fmt_duration((int)round($report['spent'] / max(1, (int)$attempt['total_questions'])))) ?> average per question<?php endif; ?></div>
        </div>
    </div>
    <?php if ($report['rank']): ?>
        <p class="s-small" style="margin: -4px 0 0;">Rank and percentile count every finished sitting of this test so far, and change as more students take it.</p>
    <?php endif; ?>
    <?php if ($keyWindow !== null): ?>
        <div class="s-card key-window <?= $provisional ? 'is-provisional' : 'is-final' ?>" role="status">
            <?php if ($keyWindow['open']): ?>
                <strong>Provisional result.</strong> If you think a key is wrong, challenge it under that question until <?= e(fmt_datetime($keyWindow['until'])) ?> (up to <?= KeyChallenge::MAX_PER_PAPER ?> a paper). Your marks may change after the challenges are looked at.
            <?php elseif ($provisional): ?>
                <strong>Provisional result.</strong> The time to challenge keys is over; some challenges are still being looked at.
            <?php else: ?>
                <strong>Final result.</strong> The keys were open to challenge until <?= e(fmt_datetime($keyWindow['until'])) ?>.
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($rescores): ?>
        <div class="s-card key-window is-final" role="status">
            <strong><?= count($rescores) ?> question<?= count($rescores) === 1 ? ' was' : 's were' ?> marked again after the paper closed.</strong> The reason is under each one; your score above includes it.
        </div>
    <?php endif; ?>

    <?php if ($aiOn): ?>
        <section class="s-card no-print">
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap;">
                <div>
                    <h2 style="margin: 0;">AI coach</h2>
                    <p class="s-small" style="margin: 2px 0 0;">A short review of this test and what to do next. <?= Ai::remaining((int)Student::id()) ?> AI answers left today.</p>
                </div>
                <button type="button" class="s-btn outline sm" data-ai="summary" data-attempt="<?= $attemptId ?>" data-target="ai-summary">Review my test</button>
            </div>
            <div id="ai-summary" hidden style="margin-top: 12px;"></div>
        </section>
    <?php endif; ?>

    <?php
    // Best score per student in the batch, for a mock. Names only.
    if ($attempt['mode'] === 'mock' && Student::id() !== null && StudentStats::leaderboardOn() && $showRank):
        $myBatch = (int)Db::value('SELECT batch_id FROM students WHERE id = ?', [Student::id()]) ?: null;
        $board = StudentStats::leaderboard((int)$attempt['pattern_id'], $myBatch, (int)Student::id());
        if ($board['total'] >= 2): ?>
            <section class="s-card">
                <h2>Leaderboard<?= $myBatch ? ' · your batch' : '' ?></h2>
                <ul class="s-list">
                    <?php foreach ($board['rows'] as $r): ?>
                        <li<?= (int)$r['id'] === (int)Student::id() ? ' style="font-weight:700;"' : '' ?>>
                            <span><?= (int)$r['rank'] ?>. <?= e($r['name']) ?></span>
                            <span><?= e((string)(float)$r['best']) ?> / <?= e((string)(float)$r['max_score']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($board['me'] && (int)$board['me']['rank'] > count($board['rows'])): ?>
                    <p class="s-small" style="margin: 8px 0 0;">You are <?= (int)$board['me']['rank'] ?> of <?= (int)$board['total'] ?> with your best score.</p>
                <?php endif; ?>
            </section>
        <?php endif;
    endif; ?>

    <?php
    $lost = $report['lost'];
    $anyLost = $lost['guess'][0] + $lost['rushed'][0] + $lost['concept'][0] > 0;
    if ($anyLost || $report['guesses']['count'] > 0):
        // In plain words (2.10.6): "1 question · 5 marks lost", never "1 Q · −5".
        $lostLine = static function (array $l): string {
            $m = round((float)$l[1], 2);
            return $l[0] . ' question' . ($l[0] === 1 ? '' : 's') . ' · ' . $m . ' mark' . ($m == 1 ? '' : 's') . ' lost';
        }; ?>
        <section class="s-card">
            <h2>Where the marks went</h2>
            <ul class="s-list">
                <?php if ($lost['rushed'][0]): ?>
                    <?php // "Not fully right": wrong, or part marks (a JEE Advanced multiple, a written answer). ?>
                    <li><span>Rushed, not fully right <span class="s-small">— answered much faster than your average</span></span>
                        <b><?= e($lostLine($lost['rushed'])) ?></b></li>
                <?php endif; ?>
                <?php if ($lost['concept'][0]): ?>
                    <li><span>Not fully right <span class="s-small">— a topic to revise</span></span>
                        <b><?= e($lostLine($lost['concept'])) ?></b></li>
                <?php endif; ?>
                <?php if ($lost['guess'][0]): ?>
                    <li><span>Guessed, not fully right</span>
                        <b><?= e($lostLine($lost['guess'])) ?></b></li>
                <?php endif; ?>
                <?php if ($report['guesses']['count'] > 0):
                    $net = round($report['guesses']['net'], 2); ?>
                    <li><span>Your guesses: <?= (int)$report['guesses']['right'] ?> of <?= (int)$report['guesses']['count'] ?> right</span>
                        <b>net <?= $net > 0 ? '+' : '' ?><?= e((string)$net) ?></b></li>
                <?php endif; ?>
            </ul>
            <p class="s-small" style="margin: 8px 0 0;">Marks lost are the marks a question could have given you, plus any cut for a wrong answer: for example, with +4 for right and −1 for wrong, one wrong answer loses 5. Questions you left blank are not counted here. Tag questions Sure, 50-50 or Guess during the test to see more here.</p>
        </section>
    <?php endif;

    $showSections = count($report['sections']) > 1;
    $showChapters = count($report['chapters']) > 1;
    if ($showSections || $showChapters): ?>
        <div class="<?= $showSections && $showChapters ? 's-cols even' : '' ?>" style="display: grid; gap: 14px;">
            <?php if ($showSections): ?>
                <section class="s-card">
                    <h2>By section</h2>
                    <div class="s-table-wrap">
                        <table class="s-table">
                            <thead><tr><th>Section</th><th>Right</th><th>Wrong</th><th>Skip</th><th>Marks</th></tr></thead>
                            <tbody>
                            <?php foreach ($report['sections'] as $s): ?>
                                <tr>
                                    <td><?= e($s['name']) ?></td>
                                    <td><?= (int)$s['correct'] ?><?= $s['partial'] ? ' +' . (int)$s['partial'] : '' ?></td>
                                    <td><?= (int)$s['wrong'] ?></td>
                                    <td><?= (int)$s['skipped'] ?></td>
                                    <td><?= e((string)(float)$s['marks']) ?>/<?= e((string)(float)$s['max']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>
            <?php if ($showChapters): ?>
                <section class="s-card">
                    <h2>By chapter</h2>
                    <p class="s-small" style="margin: -4px 0 6px;">Weakest first: fully correct out of attempted.</p>
                    <?php foreach ($report['chapters'] as $c):
                        $acc = $c['attempted'] ? (int)round(100 * $c['correct'] / $c['attempted']) : null; ?>
                        <div class="bd-row">
                            <div>
                                <div><?= e($c['name']) ?></div>
                                <div class="s-small"><?= (int)$c['correct'] ?> right · <?= (int)$c['wrong'] ?> wrong · <?= (int)$c['skipped'] ?> skipped<?= $c['time'] ? ' · ' . e(fmt_duration((int)$c['time'])) : '' ?></div>
                            </div>
                            <span class="s-bar<?= $acc !== null && $acc < 50 ? ' low' : '' ?>" aria-hidden="true"><span style="width: <?= (int)$acc ?>%"></span></span>
                            <span class="bd-pct"><?= $acc === null ? '—' : $acc . '%' ?></span>
                        </div>
                    <?php endforeach; ?>
                </section>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php // By subject (1.98.0): a paper of more than one subject.
    if (count($report['subjects'] ?? []) > 1): ?>
        <section class="s-card">
            <h2>By subject</h2>
            <p class="s-small" style="margin: -4px 0 6px;">Weakest first: fully correct out of attempted.</p>
            <?php foreach ($report['subjects'] as $sj):
                $acc = $sj['attempted'] ? (int)round(100 * $sj['correct'] / $sj['attempted']) : null; ?>
                <div class="bd-row">
                    <div>
                        <div><?= e($sj['name']) ?></div>
                        <div class="s-small"><?= (int)$sj['correct'] ?> right · <?= (int)$sj['wrong'] ?> wrong · <?= (int)$sj['skipped'] ?> skipped<?= $sj['max'] > 0 ? ' · ' . e(rtrim(rtrim(number_format((float)$sj['marks'], 2, '.', ''), '0'), '.')) . ' of ' . e(rtrim(rtrim(number_format((float)$sj['max'], 2, '.', ''), '0'), '.')) . ' marks' : '' ?></div>
                    </div>
                    <span class="s-bar<?= $acc !== null && $acc < 50 ? ' low' : '' ?>" aria-hidden="true"><span style="width: <?= (int)$acc ?>%"></span></span>
                    <span class="bd-pct"><?= $acc === null ? '—' : $acc . '%' ?></span>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php // By topic, for the questions that have one (migration 061); two or more say something.
    if (count($report['topics'] ?? []) > 1): ?>
        <section class="s-card">
            <h2>By topic</h2>
            <p class="s-small" style="margin: -4px 0 6px;">Weakest first: fully correct out of attempted.</p>
            <?php foreach ($report['topics'] as $tp):
                $acc = $tp['attempted'] ? (int)round(100 * $tp['correct'] / $tp['attempted']) : null; ?>
                <div class="bd-row">
                    <div>
                        <div><?= e($tp['name']) ?></div>
                        <div class="s-small"><?= e($tp['chapter']) ?> · <?= (int)$tp['correct'] ?> right · <?= (int)$tp['wrong'] ?> wrong · <?= (int)$tp['skipped'] ?> skipped</div>
                    </div>
                    <span class="s-bar<?= $acc !== null && $acc < 50 ? ' low' : '' ?>" aria-hidden="true"><span style="width: <?= (int)$acc ?>%"></span></span>
                    <span class="bd-pct"><?= $acc === null ? '—' : $acc . '%' ?></span>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php
    // Study notes for this paper's chapters, weakest first (lib/Notes.php).
    // A student without notes is shown the links too: the notes page says how to get them.
    $noteLinks = Student::id() ? Notes::forBankChapters(array_column($questions, 'chapter_id')) : [];
    if ($noteLinks):
        $bankNames = array_column($questions, 'chapter_name', 'chapter_id');
        $weak = array_flip(array_column($report['chapters'], 'name'));
        uksort($noteLinks, static fn($a, $b) => ($weak[$bankNames[$a] ?? ''] ?? 999) <=> ($weak[$bankNames[$b] ?? ''] ?? 999));
        $noteLinks = array_slice($noteLinks, 0, 4, true);
        $canNotes = Notes::canRead(); ?>
        <section class="s-card no-print">
            <h2>Read the notes</h2>
            <p class="s-small" style="margin: -4px 0 8px;"><?= $canNotes ? 'Your teachers\' notes for the chapters in this paper, weakest first.' : 'Notes for these chapters come with a plan.' ?></p>
            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                <?php foreach ($noteLinks as $nl): ?>
                    <a class="s-btn quiet sm" href="<?= e(url('student/notes.php?chapter=' . (int)$nl['id'])) ?>"><?= e($nl['name']) ?> · <?= (int)$nl['notes'] ?> <?= (int)$nl['notes'] === 1 ? 'note' : 'notes' ?></a>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php
    $byResult =['wrong' => 0, 'partial' => 0, 'unattempted' => 0, 'correct' => 0];
    $easyMissed = 0;
    $withoutShare = 0;
    foreach ($questions as $q) {
        $r = $answers[(int)$q['id']]['result'] ?? 'unattempted';
        if (isset($byResult[$r])) $byResult[$r]++;
        $easyMissed += $statsOn && $easyMiss($q, $r) ? 1 : 0;
        $withoutShare += $q['question_type'] !== 'subjective' && !isset($qStats[(int)$q['id']]) ? 1 : 0;
    }
    ?>
    <div class="s-head" style="margin-top: 8px;">
        <h1 style="font-size: 20px;">Review answers</h1>
        <?php if ($attempt['mode'] === 'dpp'): /* A student's own DPP (2.8.0): their questions alone, never the bank's. */ ?>
            <p>Your answer, the correct one and the marks for each question. The AI wrote these questions for you and a second AI checked each one; a teacher has not. If one looks wrong, ask a doubt.</p>
        <?php else: ?>
            <p>Your answer, the correct one and the marks for each question. If a question or its answer looks wrong, report it and a teacher will check.</p>
        <?php endif; ?>
        <?php if ($statsOn && $attempt['mode'] !== 'dpp'): ?>
            <p class="s-small">Each question shows its level and how the other students who sat it did.<?php if ($withoutShare): ?> The shares show once enough students have sat a question.<?php endif; ?></p>
        <?php endif; ?>
    </div>
    <div class="filter no-print" role="group" aria-label="Show questions">
        <button type="button" class="is-active" data-filter="all">All <?= count($questions) ?></button>
        <?php if ($easyMissed): ?>
            <button type="button" data-filter="easy" title="Wrong or part right, though the question is easy or most students got it">Easy ones missed <?= $easyMissed ?></button>
        <?php endif; ?>
        <button type="button" data-filter="wrong">Wrong <?= $byResult['wrong'] ?></button>
        <?php if ($byResult['partial']): ?>
            <button type="button" data-filter="partial">Partly right <?= $byResult['partial'] ?></button>
        <?php endif; ?>
        <button type="button" data-filter="unattempted">Skipped <?= $byResult['unattempted'] ?></button>
        <button type="button" data-filter="correct">Correct <?= $byResult['correct'] ?></button>
    </div>

    <?php foreach ($questions as $idx => $q):
        $ans    = $answers[(int)$q['id']] ?? null;
        $result = $ans['result'] ?? 'unattempted';
        $marks  = $ans ? (float)$ans['marks_awarded'] : 0.0;
        $given  = $ans ? $ans['answer_value'] : '';
        $chosen = parse_options((string)$given);
        $right  = parse_options((string)($q['correct_options'] ?? ''));
        $st     = $qStats[(int)$q['id']] ?? null;
        $level  = (string)($q['difficulty'] ?? '');
    ?>
        <article class="s-card q-card" id="q-<?= (int)$q['id'] ?>" data-result="<?= e($result) ?>"<?= $statsOn && $easyMiss($q, $result) ? ' data-easy="1"' : '' ?>>
            <div class="q-top">
                <div>
                    <div class="s-row-title">Question <?= $idx + 1 ?></div>
                    <div class="s-small">
                        <?php // A section whose name already says its type ("Section A Single correct") says it once.
                        $qSec = (string)($q['section_name'] ?? 'Section');
                        $qKind = $q['question_type'] === 'subjective' ? 'Written answer' : (string)(QUESTION_TYPES[$q['question_type']] ?? $q['question_type']); ?>
                        <?= e($qSec) ?><?= stripos($qSec, $qKind) === false ? ' · ' . e($qKind) : '' ?>
                        <?php if (!empty($ans['time_spent_sec'])): ?> · <?= e(fmt_duration((int)$ans['time_spent_sec'])) ?><?php endif; ?>
                    </div>
                    <?php if ($statsOn && isset(ItemStats::LEVELS[$level])): ?>
                        <div class="q-meta">
                            <span class="lvl lvl-<?= e($level) ?>"><span class="lvl-bars" aria-hidden="true"><i></i><i></i><i></i></span><?= e(ItemStats::LEVELS[$level]) ?></span>
                            <?php if ($st): ?>
                                <span class="q-share">Of <?= $st['sitters'] ?> <?= $st['from'] === 'test' ? 'who sat this test' : 'students who met it' ?>: <b><?= $st['attempted'] ?>%</b> attempted, <b><?= $st['right'] ?>%</b> got it right<?php if ($st['partly'] > 0): ?>, <?= $st['partly'] ?>% partly<?php endif; ?></span>
                                <?php if ($st['hint'] !== null && $st['hint'] !== $level): ?>
                                    <span class="q-share">Students found it <?= e(strtolower(ItemStats::LEVELS[$st['hint']])) ?></span>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($st && $result === 'correct' && $st['right'] <= ItemStats::TOUGH_AT): ?>
                                <span class="q-chip is-tough">Only <?= $st['right'] ?>% got this right. You did.</span>
                            <?php elseif ($easyMiss($q, $result)): ?>
                                <span class="q-chip is-easy"><?= $st ? 'Most students got this right' : 'An easy one' ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <span class="s-pill <?= $resultPill[$result] ?? '' ?>"><?= e($resultLabel[$result] ?? ucfirst($result)) ?> · <?= $marks > 0 ? '+' : '' ?><?= e((string)$marks) ?></span>
            </div>
            <div class="q-body">
                <?php if (!empty($q['passage_id']) && isset($passages[(int)$q['passage_id']])):
                    $p = $passages[(int)$q['passage_id']]; ?>
                    <div class="passage">
                        <div class="s-label">Passage</div>
                        <div><?= rich($p['content']) ?></div>
                        <?php if (!empty($p['image'])): ?>
                            <img src="<?= e(image_url($p['image'])) ?>" alt="Passage figure">
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div><?= rich($q['question']) ?></div>
                <?php if ($q['image']): ?>
                    <img src="<?= e(image_url($q['image'])) ?>" alt="Figure">
                <?php endif; ?>

                <?php if ($q['question_type'] === 'subjective'):
                    $check = $answerChecks[(int)$q['id']] ?? null;
                    $photos = $answerFiles[(int)$q['id']] ?? []; ?>
                    <div class="written-mine">
                        <div class="s-label">Your answer</div>
                        <?php if (trim((string)$given) !== ''): ?><div class="written-text"><?= nl2br(e((string)$given)) ?></div><?php endif; ?>
                        <?php if ($photos): ?>
                            <div class="written-shots">
                                <?php foreach ($photos as $i => $f): ?>
                                    <a href="<?= e(url('student/answer_file.php?id=' . (int)$f['id'])) ?>" target="_blank" rel="noopener"><img src="<?= e(url('student/answer_file.php?id=' . (int)$f['id'])) ?>" alt="Photo <?= $i + 1 ?> of your working" loading="lazy"></a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (trim((string)$given) === '' && !$photos): ?><p class="s-small" style="margin: 0;">You did not answer this one.</p><?php endif; ?>
                    </div>
                    <?php if ($check): ?>
                        <div class="written-check">
                            <b><?= e(TeacherTest::num((float)$check['marks'])) ?> of <?= e(TeacherTest::num((float)$q['marks_correct'])) ?> marks</b>
                            <?php if (trim((string)$check['feedback']) !== ''): ?><div><span class="s-label">From your teacher</span><?= nl2br(e((string)$check['feedback'])) ?></div><?php endif; ?>
                        </div>
                    <?php endif; ?>
                <?php elseif ($q['question_type'] === 'numerical'): ?>
                    <dl class="ans-line">
                        <dt>Your answer</dt><dd><?= $given === '' || $given === null ? 'None' : e($given) ?></dd>
                        <dt>Correct</dt><dd><?= e((float)$q['numerical_answer'] . ' ± ' . (float)$q['numerical_tolerance']) ?></dd>
                    </dl>
                <?php else: ?>
                    <?php if ($q['options_in_figure'] == 1): ?>
                        <p class="s-small" style="margin: 0;">The choices are labelled inside the figure.</p>
                    <?php endif; ?>
                    <ul class="opts">
                        <?php for ($o = 1; $o <= 6; $o++):
                            $opt = trim((string)($q["option$o"] ?? ''));
                            $img = $q['options_in_figure'] == 1 ? null : ($q["option{$o}_image"] ?? null);
                            if ($opt === '' && !$img && !($q['options_in_figure'] == 1 && $o <= 4)) continue;
                            $isRight = in_array($o, $right, true);
                            $isMine  = in_array($o, $chosen, true);
                            $cls = $isRight ? 'is-correct' : ($isMine ? 'is-wrong' : '');
                        ?>
                            <li class="<?= $cls ?>">
                                <strong>(<?= e(option_letter($o)) ?>)</strong>
                                <span>
                                    <?php if ($img): ?>
                                        <img src="<?= e(image_url($img)) ?>" alt="Option <?= e(option_letter($o)) ?>">
                                    <?php elseif ($q['options_in_figure'] != 1): ?>
                                        <?= rich($opt) ?>
                                    <?php endif; ?>
                                </span>
                                <?php if ($isRight || $isMine): ?>
                                    <span class="tag"><?= $isRight && $isMine ? 'Your answer · correct' : ($isRight ? 'Correct answer' : 'Your answer') ?></span>
                                <?php endif; ?>
                            </li>
                        <?php endfor; ?>
                    </ul>
                    <?php if (!$chosen): ?>
                        <p class="s-small" style="margin: 0;">You did not answer this one. Correct: <?= e(answer_letters($q['correct_options']) ?: 'none specified') ?></p>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if (!empty($q['key_note'])): ?>
                    <p class="s-small key-note"><?= e((string)$q['key_note']) ?></p>
                <?php endif; ?>
                <?php foreach ($rescores[(int)$q['id']] ?? [] as $rs): ?>
                    <p class="s-small key-note"><?= e(Rescore::changeWords($rs, (string)$q['question_type'])) ?></p>
                <?php endforeach; ?>
                <?php if ($keyWindow !== null && $q['question_type'] !== 'subjective'):
                    $mine = $myChallenges[(int)$q['id']] ?? null; ?>
                    <?php if ($mine): ?>
                        <p class="s-small key-note">
                            You challenged this key: <?= e(KeyChallenge::REASONS[$mine['reason']] ?? '') ?>.
                            <?= $mine['status'] === 'open' ? 'It is being looked at.' : ($mine['status'] === 'accepted' ? 'Accepted.' : 'The key stands.') ?>
                            <?php if ($mine['reply']): ?><br>Answer: <?= e((string)$mine['reply']) ?><?php endif; ?>
                        </p>
                    <?php elseif ($keyWindow['open'] && $challengesLeft > 0): ?>
                        <details class="report no-print">
                            <summary>Challenge this key</summary>
                            <form method="post" action="challenge.php">
                                <?= csrf_field() ?>
                                <input type="hidden" name="question_id" value="<?= (int)$q['id'] ?>">
                                <label class="s-label" for="kc-reason-<?= (int)$q['id'] ?>">What is wrong</label>
                                <select name="reason" id="kc-reason-<?= (int)$q['id'] ?>" class="s-input" required>
                                    <?php foreach (KeyChallenge::REASONS as $rk => $rl): ?><option value="<?= e($rk) ?>"><?= e($rl) ?></option><?php endforeach; ?>
                                </select>
                                <label class="s-label" for="kc-note-<?= (int)$q['id'] ?>">Why, and what you think is right</label>
                                <textarea name="note" id="kc-note-<?= (int)$q['id'] ?>" class="s-input" rows="3" minlength="<?= KeyChallenge::NOTE_MIN ?>" maxlength="<?= KeyChallenge::NOTE_MAX ?>" required></textarea>
                                <button type="submit" class="s-btn sm">Send the challenge</button>
                                <span class="s-small"><?= $challengesLeft ?> left for this paper.</span>
                            </form>
                        </details>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($showSolutions && ($q['solution'] || $q['solution_image'])): ?>
                    <div class="sol">
                        <div class="s-label"><?= $q['question_type'] === 'subjective' ? 'Model answer' : 'Solution' ?></div>
                        <?php if ($q['solution']): ?>
                            <div><?= rich($q['solution']) ?></div>
                        <?php endif; ?>
                        <?php if ($q['solution_image']): ?>
                            <img src="<?= e(image_url($q['solution_image'])) ?>" alt="Solution figure">
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if (Student::id() !== null && in_array($result, ['wrong', 'partial'], true)): ?>
                    <?= mistake_chips($attemptId, (int)$q['id'], $mistakeTypes[(int)$q['id']] ?? null) ?>
                <?php endif; ?>

                <?php if (Student::id() !== null): ?>
                    <div class="no-print" style="display: flex; gap: 8px; flex-wrap: wrap;">
                        <?php if (Features::on('notebook')): ?>
                        <form method="post" action="notebook_action.php" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="question_id" value="<?= (int)$q['id'] ?>">
                            <input type="hidden" name="flag" value="bookmarked">
                            <input type="hidden" name="on" value="<?= isset($bookmarked[(int)$q['id']]) ? 0 : 1 ?>">
                            <input type="hidden" name="back" value="student/result.php">
                            <button type="submit" class="s-btn quiet sm"><?= isset($bookmarked[(int)$q['id']]) ? 'Bookmarked ✓' : 'Bookmark' ?></button>
                        </form>
                        <?php endif; ?>
                        <?php if (Features::on('doubts')): ?>
                        <a class="s-btn quiet sm" href="<?= e(url('student/doubts.php?question_id=' . (int)$q['id'] . '&attempt_id=' . $attemptId)) ?>">Ask a doubt</a>
                        <?php endif; ?>
                        <?php if ($aiOn && $result !== 'correct'): ?>
                            <button type="button" class="s-btn outline sm" data-ai="explain" data-question="<?= (int)$q['id'] ?>"
                                    data-attempt="<?= $attemptId ?>" data-target="ai-<?= (int)$q['id'] ?>">Why? Explain with AI</button>
                            <button type="button" class="s-btn quiet sm" data-ai="similar" data-question="<?= (int)$q['id'] ?>"
                                    data-target="ai-<?= (int)$q['id'] ?>">Practise a similar one</button>
                        <?php endif; ?>
                    </div>
                    <div id="ai-<?= (int)$q['id'] ?>" hidden></div>
                <?php endif; ?>

                <?php /* The one place a student sees the answer key
                         is the one place they can tell it is wrong. */ ?>
                <?php if (($q['source'] ?? '') === 'teacher'): ?>
                    <?php /* A class test's own question: the teacher hears of a mistake through a doubt. */ ?>
                <?php elseif (($q['source'] ?? '') === 'dpp'): ?>
                    <p class="s-small s-muted" style="margin: 0;">Written by the AI for your DPP and solved again by a second AI. A teacher has not checked it: if it looks wrong, ask a doubt.</p>
                <?php elseif (isset($reported[(int)$q['id']])): ?>
                    <p class="s-small" style="margin: 0; color: var(--s-ok);">Reported. Thank you — a teacher will look at this question.</p>
                <?php else: ?>
                    <details class="report">
                        <summary>Report a mistake in this question</summary>
                        <form method="post" action="report_question.php">
                            <?= csrf_field() ?>
                            <input type="hidden" name="question_id" value="<?= (int)$q['id'] ?>">
                            <label class="s-small" for="rr-<?= (int)$q['id'] ?>">What is wrong?</label>
                            <select class="s-select" id="rr-<?= (int)$q['id'] ?>" name="reason" required>
                                <option value="answer">The answer marked correct is wrong</option>
                                <option value="question">The question is unclear or incomplete</option>
                                <option value="figure">The figure is missing or wrong</option>
                                <option value="options">There is a mistake in the options</option>
                                <option value="other">Something else</option>
                            </select>
                            <label class="s-small" for="rn-<?= (int)$q['id'] ?>">Anything to add (optional)</label>
                            <textarea id="rn-<?= (int)$q['id'] ?>" name="note" rows="2" maxlength="300"></textarea>
                            <button type="submit" class="s-btn sm" style="justify-self: start;">Send report</button>
                        </form>
                    </details>
                <?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>
    <p class="s-muted" id="filter-empty" hidden>No questions of this kind.</p>
<?php endif; ?>
</main>
<script>
    (function () {
        var bar = document.querySelector('.filter');
        if (!bar) return;
        bar.addEventListener('click', function (ev) {
            var b = ev.target.closest('button');
            if (!b) return;
            var f = b.getAttribute('data-filter');
            bar.querySelectorAll('button').forEach(function (x) { x.classList.toggle('is-active', x === b); });
            var shown = 0;
            document.querySelectorAll('.q-card').forEach(function (q) {
                var on = f === 'all' || (f === 'easy' ? q.getAttribute('data-easy') === '1' : q.getAttribute('data-result') === f);
                q.hidden = !on;
                if (on) shown++;
            });
            document.getElementById('filter-empty').hidden = shown > 0;
        });
        // Printing a filtered list would lose the rest of the paper.
        window.addEventListener('beforeprint', function () {
            bar.querySelector('[data-filter="all"]').click();
        });
    })();
</script>
<?php student_shell_end(); ?>
