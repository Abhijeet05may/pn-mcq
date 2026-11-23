<?php
/**
 * One finished paper of one of the teacher's students, question by
 * question (lib/Teacher.php): the choice, the key, the marks, the time,
 * how sure they were and what they say went wrong. Like the admin's
 * attempt page, without the student's phone or email (F8).
 *
 * Only a closed paper opens (Teacher::attempt()), so answers reach this
 * page only as they would the admin's: rule 1 holds.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);

$tid = (int)Auth::user()['id'];
$id = (int)($_GET['id'] ?? 0);
$attempt = Teacher::attempt($tid, $id);
if (!$attempt) {
    flash('That paper is not open to you: it belongs to another batch, or it is not finished yet.', 'error');
    redirect('teacher/index.php');
}

$questions = Attempt::questions($id, true);
// A class test's written answers (migration 053).
$writtenFiles = ($attempt['mode'] ?? '') === 'teacher' ? TeacherTest::files($id) : [];
$writtenChecks = ($attempt['mode'] ?? '') === 'teacher' ? TeacherTest::checks($id) : [];
$writtenFilePage = 'teacher/answer_file.php';
$answers   = Attempt::answers($id, true);
$passages  = Attempt::passages($questions);
$mistakes  = [];
foreach (Db::all('SELECT question_id, mistake_type FROM attempt_answers WHERE attempt_id = ? AND mistake_type IS NOT NULL', [$id]) as $r) {
    $mistakes[(int)$r['question_id']] = (string)$r['mistake_type'];
}
$student = Db::one('SELECT id, name, roll_no FROM students WHERE id = ?', [(int)$attempt['student_id']]);
$showSolutions = get_setting('show_solutions_after') !== '0';
$sure = ['sure' => 'Sure', 'unsure' => '50-50', 'guess' => 'Guess'];
$total = max(1, (int)$attempt['total_questions']);
$tabs = (int)($attempt['tab_switches'] ?? 0);

$pageTitle = Attempt::title($attempt);
$area      = AREA_TEACHER;
$navKey    = 'teacher-home';
if (!empty($attempt['student_id'])) {
    // Opening a student's paper is logged for the super admin (migration 068).
    StudentRecord::viewed(Auth::user(), (int)$attempt['student_id'], 'teacher/attempt.php');
}
require __DIR__ . '/../includes/header.php';
?>

<p><a class="btn btn-sm" href="<?= e(url('teacher/student.php?id=' . (int)$student['id'])) ?>">← <?= e((string)$student['name']) ?></a></p>

<div class="panel">
    <div class="panel-body attempt-head">
        <div>
            <h2><?= e((string)$student['name']) ?> <span class="cell-sub">Roll <?= e((string)$student['roll_no']) ?></span></h2>
            <p class="hint">
                Started <?= e(fmt_datetime($attempt['started_at'])) ?>
                <?php if ($attempt['submitted_at']): ?> · handed in <?= e(fmt_datetime($attempt['submitted_at'])) ?><?php endif; ?>
                <?php if ($attempt['status'] === 'expired'): ?> · closed when the clock ran out<?php endif; ?>
            </p>
            <p class="hint">Left the test screen <?= $tabs === 0 ? 'never' : ($tabs === 1 ? 'once' : $tabs . ' times') ?><?php if ($tabs > 0): ?> (a call or a locked screen counts too)<?php endif; ?><?php if (Attempt::isStrict($attempt)): $fs = (int)($attempt['fullscreen_exits'] ?? 0); ?> · strict mode: left full screen <?= $fs === 0 ? 'never' : ($fs === 1 ? 'once' : $fs . ' times') ?><?php endif; ?></p>
        </div>
        <div class="attempt-score">
            <div class="score-big"><?= (float)$attempt['score'] ?><span class="score-max"> / <?= (float)$attempt['max_score'] ?></span></div>
            <div class="cell-sub">
                <span class="tally-correct"><?= (int)$attempt['correct_count'] ?></span> correct
                <?php if ((int)$attempt['partial_count'] > 0): ?> · <span class="tally-partial"><?= (int)$attempt['partial_count'] ?></span> partial<?php endif; ?>
                · <span class="tally-wrong"><?= (int)$attempt['wrong_count'] ?></span> wrong
                · <?= max(0, $total - (int)$attempt['attempted_count']) ?> left blank
            </div>
        </div>
    </div>
</div>

<?php
$currentSection = false;
$running = 0.0;
foreach ($questions as $idx => $q):
    $qid     = (int)$q['id'];
    $ans     = $answers[$qid] ?? null;
    $awarded = $ans !== null ? (float)$ans['marks_awarded'] : (float)$q['marks_unattempted'];
    $running += $awarded;
    $given    = $ans['answer_value'] ?? null;
    $correct  = parse_options((string)($q['correct_options'] ?? ''));
    $chosen   = parse_options((string)($given ?? ''));
    $inFigure = !empty($q['options_in_figure']);

    if ($q['section_id'] !== $currentSection):
        $currentSection = $q['section_id']; ?>
        <div class="section-head">
            <h3><?= e($q['section_name'] ?: 'Questions') ?></h3>
            <p class="hint">Correct +<?= (float)$q['marks_correct'] ?> · wrong <?= (float)$q['marks_wrong'] ?> · blank <?= (float)$q['marks_unattempted'] ?></p>
        </div>
    <?php endif; ?>

    <div class="panel review-q">
        <div class="panel-head review-head">
            <div>
                Question <?= $idx + 1 ?>
                <span class="pill pill-type-<?= e($q['question_type']) ?>"><?= e(QUESTION_TYPES[$q['question_type']] ?? (TeacherTest::TYPES[$q['question_type']] ?? $q['question_type'])) ?></span>
                <?php if ($ans && $ans['is_marked']): ?><span class="pill pill-warn">Marked for review</span><?php endif; ?>
                <?php if (!empty($ans['time_spent_sec'])): ?><span class="cell-sub"><?= e(fmt_duration((int)$ans['time_spent_sec'])) ?></span><?php endif; ?>
                <?php if (!empty($ans['confidence']) && isset($sure[$ans['confidence']])): ?><span class="cell-sub">· <?= e($sure[$ans['confidence']]) ?></span><?php endif; ?>
                <?php if (isset($mistakes[$qid], Notebook::MISTAKE_TYPES[$mistakes[$qid]])): ?><span class="pill">They say: <?= e(Notebook::MISTAKE_TYPES[$mistakes[$qid]][0]) ?></span><?php endif; ?>
            </div>
            <div class="review-marks">
                <span class="<?= $awarded > 0 ? 'tally-correct' : ($awarded < 0 ? 'tally-wrong' : '') ?>"><?= $awarded > 0 ? '+' : '' ?><?= $awarded ?></span>
                <span class="cell-sub">running <?= round($running, 2) ?></span>
            </div>
        </div>
        <div class="panel-body">
            <?php if (!empty($q['passage_id']) && isset($passages[(int)$q['passage_id']])): $p = $passages[(int)$q['passage_id']]; ?>
                <div class="passage-box">
                    <div class="cell-sub">Passage</div>
                    <div class="tex"><?= rich($p['content'], true) ?></div>
                    <?php if (!empty($p['image'])): ?><img class="review-img" src="<?= e(image_url($p['image'])) ?>" alt="Passage figure"><?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="tex review-text"><?= rich($q['question'], true) ?></div>
            <?php if (!empty($q['image'])): ?><img class="review-img" src="<?= e(image_url($q['image'])) ?>" alt="Question figure"><?php endif; ?>

            <?php if ($q['question_type'] === 'subjective'): ?>
                <?php require __DIR__ . '/../includes/written_answer_staff.php'; ?>
            <?php elseif ($q['question_type'] === 'numerical'): ?>
                <div class="numeric-compare">
                    <div class="numeric-box">
                        <div class="cell-sub">Their answer</div>
                        <div class="numeric-val <?= $given === null ? '' : (($ans['result'] ?? '') === 'correct' ? 'tally-correct' : 'tally-wrong') ?>"><?= $given === null ? 'Not answered' : e($given) ?></div>
                    </div>
                    <div class="numeric-box">
                        <div class="cell-sub">Correct answer</div>
                        <div class="numeric-val tally-correct"><?= e(Question::answerLabel($q)) ?></div>
                    </div>
                </div>
            <?php else: ?>
                <ol class="review-options">
                    <?php $count = $inFigure ? MIN_OPTIONS : max(MIN_OPTIONS, count(question_options($q)));
                    for ($n = 1; $n <= $count; $n++):
                        $isCorrect = in_array($n, $correct, true);
                        $isChosen  = in_array($n, $chosen, true);
                        $class = 'review-option' . ($isCorrect ? ' is-correct' : '') . ($isChosen ? ($isCorrect ? ' is-right' : ' is-wrong') : '');
                        $text = trim((string)($q["option$n"] ?? ''));
                        $img  = $inFigure ? null : ($q["option{$n}_image"] ?? null); ?>
                        <li class="<?= $class ?>">
                            <span class="opt-letter"><?= e(strtoupper(option_letter($n))) ?></span>
                            <span class="opt-body">
                                <?php if ($text !== '' && !$inFigure): ?><span class="tex"><?= rich($text, true) ?></span><?php endif; ?>
                                <?php if ($img): ?><img class="opt-img" src="<?= e(image_url($img)) ?>" alt="Option <?= e(strtoupper(option_letter($n))) ?>"><?php endif; ?>
                            </span>
                            <span class="opt-tags">
                                <?php if ($isCorrect): ?><span class="tag tag-ok">Correct answer</span><?php endif; ?>
                                <?php if ($isChosen): ?><span class="tag">Chosen</span><?php endif; ?>
                            </span>
                        </li>
                    <?php endfor; ?>
                </ol>
                <?php if ($chosen === []): ?><p class="hint">Not answered.</p><?php endif; ?>
            <?php endif; ?>

            <?php if ($showSolutions && (!empty($q['solution']) || !empty($q['solution_image']))): ?>
                <details class="solution-box">
                    <summary class="cell-sub" style="cursor: pointer;">Solution</summary>
                    <?php if (!empty($q['solution'])): ?><div class="tex"><?= rich($q['solution'], true) ?></div><?php endif; ?>
                    <?php if (!empty($q['solution_image'])): ?><img class="review-img" src="<?= e(image_url($q['solution_image'])) ?>" alt="Solution figure"><?php endif; ?>
                </details>
            <?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
    document.querySelectorAll('.tex').forEach(function (el) {
        try { renderMathInElement(el, { delimiters: [{ left: '$', right: '$', display: false }], throwOnError: false }); } catch (e) {}
    });
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
