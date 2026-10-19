<?php
require_once __DIR__ . '/../config/config.php';

if (!isset($_SESSION['student'])) {
    redirect('student/info.php');
}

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
$closedReason = Pattern::closedReason($pattern, $_SESSION['student']['phone'] ?? null);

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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Instructions - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(url('assets/css/tokens.css')) ?>">
    <style>
        body {
            font-family: var(--font-ui);
            background-color: var(--s-page);
            background-image: radial-gradient(circle at 100% 0%, var(--s-primary-soft), transparent 40%),
                              radial-gradient(circle at 0% 100%, var(--s-primary-soft), transparent 40%);
            color: var(--s-ink);
            margin: 0;
            padding: var(--space-4) 0;
            min-height: 100vh;
        }
        .container {
            max-width: 800px;
            margin: 0 auto;
            background: var(--s-card);
            padding: 40px;
            border-radius: var(--s-radius-lg);
            box-shadow: var(--shadow-md);
            border: 1px solid var(--s-line-soft);
        }
        .title {
            margin-top: 0;
            margin-bottom: var(--space-5);
            padding-bottom: var(--space-4);
            border-bottom: 1px solid var(--s-line-soft);
            font-size: 24px;
            font-weight: 700;
            background: linear-gradient(135deg, var(--s-primary), var(--accent));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }
        .meta-row {
            display: flex;
            gap: var(--space-6);
            margin-bottom: var(--space-6);
            font-size: 16px;
        }
        .meta-item {
            display: flex;
            flex-direction: column;
        }
        .meta-label {
            font-size: 13px;
            color: var(--s-ink-faint);
            text-transform: uppercase;
            font-weight: 600;
            margin-bottom: 4px;
            letter-spacing: 0.5px;
        }
        .meta-value {
            font-weight: 600;
            color: var(--s-ink);
        }
        .section-box {
            border: 1px solid var(--s-line-soft);
            border-radius: var(--s-radius);
            padding: var(--space-4) var(--space-5);
            margin-bottom: var(--space-4);
            background: var(--s-sunken);
            transition: border-color 0.2s ease;
        }
        .section-box:hover {
            border-color: var(--s-primary-soft);
        }
        .section-title {
            font-weight: 600;
            margin-bottom: var(--space-2);
            color: var(--s-ink);
        }
        .section-desc {
            font-size: 14px;
            color: var(--s-ink-dim);
        }
        .palette-legend {
            display: flex;
            flex-wrap: wrap;
            gap: var(--space-4);
            margin-top: var(--space-4);
            margin-bottom: var(--space-6);
        }
        .legend-item {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 14px;
            color: var(--s-ink-dim);
        }
        .pal-box {
            width: 24px;
            height: 24px;
            border-radius: 4px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 12px;
            font-weight: 700;
            color: white;
            box-shadow: var(--shadow-sm);
        }
        .pal-answered { background: var(--cbt-answered-bg); }
        .pal-not-answered { background: var(--cbt-not-answered-bg); }
        .pal-marked { background: var(--cbt-marked-bg); }
        .pal-marked-answered { background: var(--cbt-marked-bg); position: relative; }
        .pal-marked-answered::after {
            content: "";
            position: absolute;
            bottom: 2px;
            right: 2px;
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: var(--cbt-marked-dot);
        }
        .pal-not-visited {
            background: var(--cbt-not-visited-bg);
            border: 1px solid var(--cbt-not-visited-border);
            color: var(--cbt-not-visited-text);
        }
        .form-check {
            margin-bottom: var(--space-6);
            display: flex;
            align-items: flex-start;
            gap: 12px;
            background: var(--s-primary-soft);
            padding: var(--space-4);
            border-radius: var(--s-radius);
            border-left: 4px solid var(--s-primary);
        }
        .form-check span {
            color: var(--s-ink);
            font-size: 14px;
            line-height: 1.5;
        }
        .form-check input {
            margin-top: 4px;
            transform: scale(1.2);
            cursor: pointer;
        }
        .btn {
            background: var(--s-primary);
            color: var(--s-on-primary);
            border: none;
            padding: 16px;
            border-radius: var(--s-radius);
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            width: 100%;
            transition: all 0.2s ease;
            letter-spacing: 0.5px;
        }
        .btn:disabled {
            opacity: 0.5;
            cursor: not-allowed;
            transform: none;
            box-shadow: none;
        }
        .btn:hover:not(:disabled) {
            background: var(--s-primary-hover);
            transform: translateY(-2px);
            box-shadow: var(--shadow-sm);
        }
    </style>
</head>
<body>
    <div class="container">
        <h2 class="title">General Instructions</h2>
        
        <div class="meta-row">
            <div class="meta-item">
                <span class="meta-label">Test Name</span>
                <span class="meta-value">
                    <?= $mode === 'practice' ? e($chapter['name']) . ' Practice' : e($pattern['name']) ?>
                </span>
            </div>
            <div class="meta-item">
                <span class="meta-label">Duration</span>
                <span class="meta-value"><?= (int)$durationMin ?> Minutes</span>
            </div>
            <div class="meta-item">
                <span class="meta-label">Questions</span>
                <span class="meta-value"><?= (int)min($availableQ, $totalQ) ?></span>
            </div>
        </div>

        <?php if ($closedReason !== null): ?>
            <div class="section-box" style="border-left: 3px solid var(--s-danger);">
                <div class="section-title"><?= e($closedReason) ?></div>
                <div class="section-desc">
                    <a href="<?= e(url('student/info.php')) ?>">Change my details</a> ·
                    <a href="<?= e(url('student/select.php')) ?>">Choose a different test</a>
                </div>
            </div>
        <?php elseif (Pattern::scheduleLabel($pattern) !== null): ?>
            <div class="section-box">
                <div class="section-desc"><?= e(Pattern::scheduleLabel($pattern)) ?>. The test ends for everyone at the closing time, even if you started late.</div>
            </div>
        <?php endif; ?>

        <?php if ($availableQ === 0): ?>
            <div class="section-box" style="border-left: 3px solid var(--s-danger);">
                <div class="section-title">There are no questions for this selection yet.</div>
                <div class="section-desc">
                    <a href="<?= e(url('student/select.php')) ?>">Choose a different test</a>
                </div>
            </div>
        <?php elseif ($availableQ < $totalQ): ?>
            <div class="section-box" style="border-left: 3px solid var(--s-warn);">
                <div class="section-title">This paper will have <?= (int)$availableQ ?> questions, not <?= (int)$totalQ ?>.</div>
                <div class="section-desc">The question bank does not hold enough for the full paper yet. Marks are counted out of the questions you are given.</div>
            </div>
        <?php endif; ?>

        <?php if (!empty($pattern['instructions'])): ?>
            <div style="margin-bottom: var(--space-6);">
                <?= nl2br(e($pattern['instructions'])) ?>
            </div>
        <?php endif; ?>

        <h3 style="margin-bottom: var(--space-3);">Marking Scheme</h3>
        <?php foreach ($sections as $s): ?>
            <div class="section-box">
                <div class="section-title"><?= e($s['name']) ?> (<?= $s['question_count'] ?> Questions)</div>
                <div class="section-desc"><?= e(Scorer::describe($s)) ?></div>
            </div>
        <?php endforeach; ?>

        <h3 style="margin-top: var(--space-6); margin-bottom: var(--space-3);">Question Palette Legend</h3>
        <p style="font-size: 14px; margin-top: 0; color: var(--s-ink-dim);">
            The palette on the right side of screen will show the status of each question using one of the following symbols:
        </p>
        <div class="palette-legend">
            <div class="legend-item"><div class="pal-box pal-not-visited">1</div> Not visited</div>
            <div class="legend-item"><div class="pal-box pal-not-answered">2</div> Not answered</div>
            <div class="legend-item"><div class="pal-box pal-answered">3</div> Answered</div>
            <div class="legend-item"><div class="pal-box pal-marked">4</div> Marked for review</div>
            <div class="legend-item"><div class="pal-box pal-marked-answered">5</div> Marked & answered</div>
        </div>

        <form method="post" action="start.php">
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

            <label class="form-check">
                <input type="checkbox" id="agree-check" required>
                <span>I have read and understood the instructions. I agree that my answers will be automatically saved, and the test will be automatically submitted when time expires.</span>
            </label>

            <?php if ($availableQ > 0 && $closedReason === null): ?>
                <button type="submit" class="btn" id="start-btn" disabled>Start Test</button>
            <?php endif; ?>
        </form>
    </div>

    <script>
        document.getElementById('agree-check').addEventListener('change', function() {
            var btn = document.getElementById('start-btn');
            if (btn) btn.disabled = !this.checked;
        });
    </script>
</body>
</html>
