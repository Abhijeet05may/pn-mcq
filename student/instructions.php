<?php
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();

$mode = $_GET['mode'] ?? 'practice';
$chapterId = isset($_GET['chapter_id']) ? (int)$_GET['chapter_id'] : null;
$patternId = isset($_GET['pattern_id']) ? (int)$_GET['pattern_id'] : null;
$category  = $_GET['category'] ?? '';
$level = isset($_GET['level']) ? trim($_GET['level']) : null;
// Practice only; a mock is always the full paper.
$count = $mode === 'practice' && in_array((int)($_GET['count'] ?? 0), Attempt::PRACTICE_COUNTS, true)
    ? (int)$_GET['count'] : null;

$pattern = null;
$chapter = null;

if ($mode === 'practice') {
    if (!$chapterId) redirect('student/select.php');
    $chapter = Db::one('SELECT * FROM chapters WHERE id = ?', [$chapterId]);
    if (!$chapter) redirect('student/select.php');
    $category = $chapter['category'];
    $pattern = Pattern::resolvePracticePattern($category) ?? Pattern::byCode(Pattern::PRACTICE_CODE);
} else {
    if (!$patternId || !$category) redirect('student/select.php');
    $pattern = Pattern::find($patternId);
    // An address is easy to edit. Only a mock pattern that is switched
    // on may be opened this way.
    if ($pattern && (empty($pattern['is_active']) || $pattern['mode'] !== 'mock')) {
        $pattern = null;
    }
    if ($pattern && !empty($pattern['category']) && $pattern['category'] !== $category) {
        $pattern = null;
    }
}

if (!$pattern) {
    redirect('student/select.php');
}

$patternSections = Pattern::sections((int)$pattern['id']);
$sections = Attempt::scaleSections($patternSections, $count);
$totalQ = 0;
foreach ($sections as $s) {
    $totalQ += $s['question_count'];
}
if ($count !== null) {
    $totalQ = min($totalQ, $count);
}

// Not open yet, already closed, or this student has had their turn.
$closedReason = Pattern::closedReason($pattern, $_SESSION['student']['phone'] ?? null, Student::id());

// What the bank can actually supply for this choice. A pattern that
// asks for more is dealt short, and the student should learn that
// here rather than part-way through a paper with the clock running.
$practiceLevel = in_array($level, ['easy', 'medium', 'hard', 'mixed'], true) ? $level : null;
$availableQ = $mode === 'practice'
    ? Attempt::countAvailable((int)$pattern['id'], $chapterId, $category, $practiceLevel, $count)
    : Attempt::countAvailable((int)$pattern['id'], null, $category, null);
// The clock is set from the questions actually dealt, so a short
// chapter gives a short paper and the time to match.
$durationMin = $count === null
    ? (int)$pattern['duration_min']
    : Attempt::minutesFor($pattern, $patternSections, min($availableQ, $count));
$testName = $mode === 'practice' ? $chapter['name'] . ' practice' : $pattern['name'];
$canStart = $availableQ > 0 && $closedReason === null;
$levelNames = ['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard', 'mixed' => 'Mixed'];

require_once __DIR__ . '/../includes/student_shell.php';
student_shell_start('Instructions', $mode === 'practice' ? 'practice' : 'mock');
?>
<main class="s-main">
    <div class="s-head">
        <a class="s-back" href="<?= e(url('student/select.php?mode=' . ($mode === 'practice' ? 'practice' : 'mock'))) ?>">&lsaquo; Choose a different test</a>
        <h1><?= e($testName) ?></h1>
        <p>Read these before you start. The clock starts when you press Start.</p>
    </div>

    <form method="post" action="start.php" class="s-cols" id="start-form">
        <?= csrf_field() ?>
        <input type="hidden" name="mode" value="<?= e($mode) ?>">
        <?php if ($mode === 'practice'): ?>
            <input type="hidden" name="chapter_id" value="<?= $chapterId ?>">
            <?php if ($level): ?>
                <input type="hidden" name="level" value="<?= e($level) ?>">
            <?php endif; ?>
            <?php if ($count !== null): ?>
                <input type="hidden" name="count" value="<?= (int)$count ?>">
            <?php endif; ?>
        <?php else: ?>
            <input type="hidden" name="pattern_id" value="<?= $patternId ?>">
        <?php endif; ?>
        <input type="hidden" name="category" value="<?= e($category) ?>">

        <div class="s-grid">
            <div class="s-stats">
                <div class="s-stat"><div class="s-stat-val"><?= (int)$durationMin ?> <small>min</small></div><div class="s-stat-lbl">Duration</div></div>
                <div class="s-stat"><div class="s-stat-val"><?= (int)min($availableQ, $totalQ) ?></div><div class="s-stat-lbl">Questions</div></div>
                <div class="s-stat"><div class="s-stat-val"><?= count($sections) ?></div><div class="s-stat-lbl">Section<?= count($sections) === 1 ? '' : 's' ?></div></div>
            </div>

            <?php if ($closedReason !== null): ?>
                <div class="s-note bad">
                    <strong><?= e($closedReason) ?></strong>
                    <?php if (Student::id() === null): ?>
                        <a href="<?= e(url('student/info.php')) ?>">Change my details</a> ·
                    <?php endif; ?>
                    <a href="<?= e(url('student/select.php')) ?>">Choose a different test</a>
                </div>
            <?php elseif (Pattern::scheduleLabel($pattern) !== null): ?>
                <div class="s-note">
                    <?= e(Pattern::scheduleLabel($pattern)) ?>. The test ends for everyone at the closing time, even if you started late.
                </div>
            <?php endif; ?>

            <?php if ($availableQ === 0): ?>
                <div class="s-note bad">
                    <strong>There are no questions for this selection yet.</strong>
                    <a href="<?= e(url('student/select.php')) ?>">Choose a different test</a>
                </div>
            <?php elseif ($availableQ < $totalQ): ?>
                <div class="s-note warn">
                    <strong>This paper will have <?= (int)$availableQ ?> questions, not <?= (int)$totalQ ?>.</strong>
                    The question bank does not hold enough for the full paper yet. Marks are counted out of the questions you are given.
                </div>
            <?php endif; ?>

            <?php if (!empty($pattern['instructions'])): ?>
                <section class="s-card">
                    <h2>About this paper</h2>
                    <div class="s-muted" style="color: var(--s-ink);"><?= nl2br(e($pattern['instructions'])) ?></div>
                </section>
            <?php endif; ?>

            <section class="s-card">
                <h2>Marking</h2>
                <ul class="s-list">
                    <?php foreach ($sections as $s): ?>
                        <li>
                            <div>
                                <div class="s-row-title"><?= e($s['name']) ?></div>
                                <div class="s-row-sub"><?= e(Scorer::describe($s)) ?></div>
                            </div>
                            <span class="s-pill"><?= (int)$s['question_count'] ?> Q</span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>

            <section class="s-card">
                <h2>The question palette</h2>
                <p class="s-muted" style="margin-bottom: 12px;">Each question number shows where you are with it:</p>
                <div class="s-legend">
                    <span><i class="nv">1</i> Not visited</span>
                    <span><i class="na">2</i> Not answered</span>
                    <span><i class="an">3</i> Answered</span>
                    <span><i class="mk">4</i> Marked for review</span>
                    <span><i class="ma">5</i> Marked and answered</span>
                </div>
            </section>

            <section class="s-card">
                <h2>Good to know</h2>
                <ul class="s-small" style="margin: 0; padding-left: 18px; display: grid; gap: 6px; color: var(--s-ink);">
                    <li>Your answer is saved the moment you pick it. If the internet drops, it is kept on your phone and sent when the connection returns.</li>
                    <li>If you close the page, come back and the test resumes where you left it. The clock keeps running meanwhile.</li>
                    <li>When time runs out the test is submitted for you, with every answer you have given.</li>
                </ul>
            </section>
        </div>

        <aside class="s-side">
            <div class="s-card" style="display: flex; flex-direction: column; gap: 14px;">
                <div>
                    <div class="s-label">You are about to start</div>
                    <div class="s-row-title"><?= e($testName) ?></div>
                    <div class="s-row-sub">
                        <?= (int)min($availableQ, $totalQ) ?> questions · <?= (int)$durationMin ?> min
                        <?= $mode === 'practice' && isset($levelNames[$level]) ? ' · ' . $levelNames[$level] : '' ?>
                    </div>
                </div>
                <label class="s-check">
                    <input type="checkbox" id="agree-check" <?= $canStart ? 'required' : 'disabled' ?>>
                    <span>I have read the instructions. I understand the test is submitted automatically when time runs out.</span>
                </label>
                <div class="s-actionbar">
                    <button type="submit" class="s-btn block" id="start-btn" disabled>
                        <?= $canStart ? 'Start test' : 'Not available' ?>
                    </button>
                </div>
            </div>
        </aside>
    </form>
</main>
<script>
    document.getElementById('agree-check').addEventListener('change', function () {
        document.getElementById('start-btn').disabled = !this.checked;
    });
</script>
<?php student_shell_end(); ?>
