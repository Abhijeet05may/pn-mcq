<?php

/**
 * One attempt, question by question.
 *
 * This is the screen that settles an argument with a student, so it
 * shows everything: what they chose, what was right, what each answer
 * was worth, and a running total. Somebody has to be able to add the
 * marks up from this page and reach the stored total — that is how the
 * marking was verified, and it needs to stay possible.
 *
 * Answers are visible here because the attempt is closed. This is the
 * one place Attempt::questions($id, true) is allowed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$id      = (int)($_GET['id'] ?? 0);
$attempt = Attempt::find($id);

if (!$attempt) {
    flash('That attempt no longer exists.', 'error');
    redirect('admin/attempts.php');
}

$questions = Attempt::questions($id, true);
$answers   = Attempt::answers($id, true);
$passages  = Attempt::passages($questions);

// find() reads quiz_attempts alone, so the names have to be looked up.
$chapterName = $attempt['chapter_id']
    ? Db::value('SELECT name FROM chapters WHERE id = ?', [$attempt['chapter_id']])
    : null;
$patternName = $attempt['pattern_id']
    ? Db::value('SELECT name FROM exam_patterns WHERE id = ?', [$attempt['pattern_id']])
    : null;

$showSolutions = get_setting('show_solutions_after') !== '0';

$pageTitle = 'Attempt #' . (int)$attempt['id'];
$area      = AREA_ADMIN;
$navKey    = 'attempts';
require __DIR__ . '/../includes/header.php';
?>

<p><a class="btn btn-sm" href="<?= e(url('admin/attempts.php')) ?>">← Back to attempts</a></p>

<div class="panel">
    <div class="panel-body attempt-head">
        <div>
            <h2><?= e($attempt['student_name']) ?></h2>
            <p class="hint">
                <?= e($attempt['phone'] ?: 'No phone') ?> ·
                <?= e($attempt['email'] ?: 'No email') ?>
            </p>
            <p>
                <span class="pill"><?= e(ucfirst($attempt['mode'])) ?></span>
                <span class="cell-sub">
                    <?= e($attempt['mode'] === 'practice'
                        ? ($chapterName ?: '—')
                        : ($patternName ?: '—')) ?>
                </span>
            </p>
            <p class="hint">
                Started <?= e(fmt_datetime($attempt['started_at'])) ?>
                <?php if ($attempt['submitted_at']): ?>
                    · submitted <?= e(fmt_datetime($attempt['submitted_at'])) ?>
                <?php endif; ?>
                <?php if ($attempt['status'] === 'expired'): ?>
                    · closed automatically when the clock ran out
                <?php endif; ?>
            </p>
        </div>

        <div class="attempt-score">
            <div class="score-big">
                <?= (float)$attempt['score'] ?><span class="score-max"> / <?= (float)$attempt['max_score'] ?></span>
            </div>
            <div class="cell-sub">
                <span class="tally-correct"><?= (int)$attempt['correct_count'] ?></span> correct
                <?php if ((int)$attempt['partial_count'] > 0): ?>
                    · <span class="tally-partial"><?= (int)$attempt['partial_count'] ?></span> partial
                <?php endif; ?>
                · <span class="tally-wrong"><?= (int)$attempt['wrong_count'] ?></span> wrong
            </div>
            <div class="cell-sub">
                <?= (int)$attempt['attempted_count'] ?> of <?= (int)$attempt['total_questions'] ?> attempted
            </div>
        </div>
    </div>
</div>

<?php
$currentSection = false;
$running        = 0.0;

foreach ($questions as $idx => $q):
    $qid     = (int)$q['id'];
    $ans     = $answers[$qid] ?? null;
    $awarded = $ans !== null
        ? (float)$ans['marks_awarded']
        : (float)$q['marks_unattempted'];
    $running += $awarded;

    $given    = $ans['answer_value'] ?? null;
    $correct  = parse_options((string)($q['correct_options'] ?? ''));
    $chosen   = parse_options((string)($given ?? ''));
    $inFigure = !empty($q['options_in_figure']);

    if ($q['section_id'] !== $currentSection):
        $currentSection = $q['section_id'];
?>
        <div class="section-head">
            <h3><?= e($q['section_name'] ?: 'Questions') ?></h3>
            <p class="hint">
                Correct +<?= (float)$q['marks_correct'] ?> ·
                wrong <?= (float)$q['marks_wrong'] ?> ·
                blank <?= (float)$q['marks_unattempted'] ?>
                <?= ($q['partial_scheme'] ?? 'none') === 'jee_adv_partial'
                    ? ' · JEE Advanced partial credit' : '' ?>
            </p>
        </div>
    <?php endif; ?>

    <div class="panel review-q">
        <div class="panel-head review-head">
            <div>
                Question <?= $idx + 1 ?>
                <span class="pill pill-type-<?= e($q['question_type']) ?>">
                    <?= e(QUESTION_TYPES[$q['question_type']] ?? $q['question_type']) ?>
                </span>
                <?php if ($ans && $ans['is_marked']): ?>
                    <span class="pill pill-warn">Flagged for review</span>
                <?php endif; ?>
            </div>
            <div class="review-marks">
                <span class="<?= $awarded > 0 ? 'tally-correct' : ($awarded < 0 ? 'tally-wrong' : '') ?>">
                    <?= $awarded > 0 ? '+' : '' ?><?= $awarded ?>
                </span>
                <span class="cell-sub">running <?= round($running, 2) ?></span>
            </div>
        </div>

        <div class="panel-body">
            <?php if (!empty($q['passage_id']) && isset($passages[(int)$q['passage_id']])):
                $p = $passages[(int)$q['passage_id']]; ?>
                <div class="passage-box">
                    <div class="cell-sub">Passage</div>
                    <div class="tex"><?= e($p['content']) ?></div>
                    <?php if (!empty($p['image'])): ?>
                        <img class="review-img" src="<?= e(image_url($p['image'])) ?>" alt="Passage figure">
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="tex review-text"><?= e($q['question']) ?></div>

            <?php if (!empty($q['image'])): ?>
                <img class="review-img" src="<?= e(image_url($q['image'])) ?>" alt="Question figure">
            <?php endif; ?>

            <?php if ($q['question_type'] === 'numerical'): ?>
                <div class="numeric-compare">
                    <div class="numeric-box">
                        <div class="cell-sub">Their answer</div>
                        <div class="numeric-val <?= $given === null ? '' : (($ans['result'] ?? '') === 'correct' ? 'tally-correct' : 'tally-wrong') ?>">
                            <?= $given === null ? 'Not answered' : e($given) ?>
                        </div>
                    </div>
                    <div class="numeric-box">
                        <div class="cell-sub">Correct answer</div>
                        <div class="numeric-val tally-correct">
                            <?= e(Question::answerLabel($q)) ?>
                        </div>
                    </div>
                </div>

            <?php else: ?>
                <ol class="review-options">
                    <?php
                    // With the choices inside the question's own figure there is
                    // no option text worth showing — the labels are all there is,
                    // and any per-option picture on the row is a leftover Phase 2
                    // deliberately keeps rather than deletes.
                    $count = $inFigure ? MIN_OPTIONS : max(MIN_OPTIONS, count(question_options($q)));

                    for ($n = 1; $n <= $count; $n++):
                        $isCorrect = in_array($n, $correct, true);
                        $isChosen  = in_array($n, $chosen, true);

                        $class = 'review-option';
                        if ($isCorrect) $class .= ' is-correct';
                        if ($isChosen)  $class .= $isCorrect ? ' is-right' : ' is-wrong';

                        $text = trim((string)($q["option$n"] ?? ''));
                        $img  = $inFigure ? null : ($q["option{$n}_image"] ?? null);
                    ?>
                        <li class="<?= $class ?>">
                            <span class="opt-letter"><?= e(strtoupper(option_letter($n))) ?></span>
                            <span class="opt-body">
                                <?php if ($text !== '' && !$inFigure): ?>
                                    <span class="tex"><?= e($text) ?></span>
                                <?php endif; ?>
                                <?php if ($img): ?>
                                    <img class="opt-img" src="<?= e(image_url($img)) ?>"
                                        alt="Option <?= e(strtoupper(option_letter($n))) ?>">
                                <?php endif; ?>
                            </span>
                            <span class="opt-tags">
                                <?php if ($isCorrect): ?><span class="tag tag-ok">Correct answer</span><?php endif; ?>
                                <?php if ($isChosen): ?><span class="tag">Chosen</span><?php endif; ?>
                            </span>
                        </li>
                    <?php endfor; ?>
                </ol>

                <?php if ($chosen === []): ?>
                    <p class="hint">Not answered.</p>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($showSolutions && (!empty($q['solution']) || !empty($q['solution_image']))): ?>
                <div class="solution-box">
                    <div class="cell-sub">Solution</div>
                    <?php if (!empty($q['solution'])): ?>
                        <div class="tex"><?= e($q['solution']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($q['solution_image'])): ?>
                        <img class="review-img" src="<?= e(image_url($q['solution_image'])) ?>" alt="Solution figure">
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-body attempt-head">
        <div><strong>Total from the questions above</strong></div>
        <div class="score-big"><?= round($running, 2) ?></div>
    </div>
    <?php if (abs($running - (float)$attempt['score']) > 0.001): ?>
        <div class="panel-body">
            <div class="notice notice-error">
                This adds up to <?= round($running, 2) ?>, but the attempt stores
                <?= (float)$attempt['score'] ?>. Those should never differ — both
                read the same marks written at submit time. Report this before
                trusting any result sheet.
            </div>
        </div>
    <?php endif; ?>
</div>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
    document.querySelectorAll('.tex').forEach(function(el) {
        try {
            renderMathInElement(el, {
                delimiters: [{
                    left: '$',
                    right: '$',
                    display: false
                }],
                throwOnError: false
            });
        } catch (e) {
            /* leave the plain text in place */ }
    });
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>