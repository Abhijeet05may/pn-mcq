<?php
require_once __DIR__ . '/../config/config.php';

if (empty($_SESSION['student']) || empty($_SESSION['attempt_id'])) {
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

$showResult = get_setting('show_result_to_student') === '1';
$showSolutions = get_setting('show_solutions_after') === '1';

$questions = [];
$answers = [];
$passages = [];
if ($showResult) {
    $questions = Attempt::questions($attemptId, true);
    $answers = Attempt::answers($attemptId, true);
    $passages = Attempt::passages($questions);
}

// Which questions this student has already reported, so the form is
// offered once and then replaced by a thank-you.
$reported = [];
foreach (Db::all('SELECT question_id FROM question_reports WHERE attempt_id = ?', [$attemptId]) as $row) {
    $reported[(int)$row['question_id']] = true;
}

/** "1,3" as the student knows it: "(a), (c)". */
function answer_letters(?string $stored): string
{
    return implode(', ', array_map(
        static fn(int $n): string => '(' . option_letter($n) . ')',
        parse_options($stored)
    ));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Result - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
    <script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
    <script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="if(window.renderMathInElement) renderMathInElement(document.body, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '\\[', right: '\\]', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false });"></script>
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
            max-width: 900px;
            margin: 0 auto;
            padding: 0 var(--space-4);
        }
        .card {
            background: var(--s-card);
            padding: var(--space-6);
            border-radius: var(--s-radius-lg);
            box-shadow: var(--shadow-sm);
            margin-bottom: var(--space-4);
            border: 1px solid var(--s-line-soft);
        }
        .score-card {
            display: flex;
            justify-content: space-around;
            align-items: center;
            text-align: center;
            background: var(--s-card);
            padding: var(--space-6);
            border-radius: var(--s-radius-lg);
            box-shadow: var(--shadow-sm);
            margin-bottom: var(--space-6);
            flex-wrap: wrap;
            gap: var(--space-4);
            border: 1px solid var(--s-line-soft);
        }
        .score-huge {
            font-size: 48px;
            font-weight: 700;
            background: linear-gradient(135deg, var(--s-primary), var(--accent));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }
        .stat-box {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .stat-val {
            font-size: 24px;
            font-weight: 700;
        }
        .stat-lbl {
            font-size: 13px;
            color: var(--s-ink-dim);
            text-transform: uppercase;
            font-weight: 600;
            letter-spacing: 0.5px;
        }
        .q-review {
            border: 1px solid var(--s-line-soft);
            border-radius: var(--s-radius);
            margin-bottom: var(--space-6);
            background: var(--s-card);
            overflow: hidden;
            box-shadow: var(--shadow-sm);
        }
        .q-header {
            display: flex;
            justify-content: space-between;
            padding: var(--space-4) var(--space-5);
            background: var(--s-sunken);
            border-bottom: 1px solid var(--s-line-soft);
            font-weight: 700;
            color: var(--s-ink);
        }
        .res-correct { color: var(--s-ok); font-weight: 700; }
        .res-wrong { color: var(--s-danger); font-weight: 700; }
        .res-partial { color: var(--s-warn); font-weight: 700; }
        .res-unattempted { color: var(--s-ink-dim); font-weight: 700; }
        
        .q-body {
            padding: var(--space-5);
            color: var(--s-ink);
        }
        .q-img img {
            max-width: 100%;
            margin-top: var(--space-3);
            border-radius: var(--s-radius);
            border: 1px solid var(--s-line-soft);
        }
        .ans-block {
            margin-top: var(--space-5);
            padding: var(--space-4);
            background: var(--s-sunken);
            border-radius: var(--s-radius);
            border-left: 4px solid var(--s-line);
        }
        .sol-block {
            margin-top: var(--space-4);
            padding: var(--space-4);
            background: var(--s-primary-soft);
            border-radius: var(--s-radius);
            border-left: 4px solid var(--s-primary);
        }
        .btn {
            background: var(--s-primary);
            color: var(--s-on-primary);
            border: none;
            padding: var(--space-3) var(--space-5);
            border-radius: var(--s-radius);
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            font-weight: 600;
            transition: all 0.2s ease;
        }
        .report-box {
            margin-top: var(--space-4);
            font-size: 14px;
        }
        .report-box summary {
            cursor: pointer;
            color: var(--s-ink-dim);
        }
        .report-box form {
            display: grid;
            gap: var(--space-2);
            margin-top: var(--space-3);
            padding: var(--space-4);
            background: var(--s-sunken);
            border-radius: var(--s-radius);
        }
        .report-box select,
        .report-box textarea {
            width: 100%;
            box-sizing: border-box;
            padding: var(--space-2) var(--space-3);
            font: inherit;
            color: var(--s-ink);
            background: var(--s-card);
            border: 1px solid var(--s-line-soft);
            border-radius: var(--s-radius);
        }
        .report-box .btn {
            justify-self: start;
        }
        .report-done {
            margin: var(--space-4) 0 0;
            font-size: 14px;
            color: var(--s-ok);
        }
        .btn:hover {
            background: var(--s-primary-hover);
            transform: translateY(-2px);
            box-shadow: var(--shadow-sm);
        }
    </style>
</head>
<body>
    <div class="container">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-6);">
            <h1 style="margin: 0;">Test Result</h1>
            <a href="select.php" class="btn">Take Another Test</a>
        </div>

        <?php if (!$showResult): ?>
            <div class="card" style="text-align: center;">
                <h2>Test Submitted Successfully</h2>
                <p>Your answers have been recorded. Results are currently hidden by the institute.</p>
            </div>
        <?php else: ?>
            <div class="score-card">
                <div class="stat-box">
                    <div class="score-huge"><?= (float)$attempt['score'] ?></div>
                    <div class="stat-lbl">Out of <?= (float)$attempt['max_score'] ?></div>
                </div>
                <div class="stat-box">
                    <div class="stat-val" style="color: var(--s-ink);"><?= (int)$attempt['attempted_count'] ?></div>
                    <div class="stat-lbl">Attempted</div>
                </div>
                <div class="stat-box">
                    <div class="stat-val res-correct"><?= (int)$attempt['correct_count'] ?></div>
                    <div class="stat-lbl">Correct</div>
                </div>
                <?php if ($attempt['partial_count'] > 0): ?>
                <div class="stat-box">
                    <div class="stat-val res-partial"><?= (int)$attempt['partial_count'] ?></div>
                    <div class="stat-lbl">Partial</div>
                </div>
                <?php endif; ?>
                <div class="stat-box">
                    <div class="stat-val res-wrong"><?= (int)$attempt['wrong_count'] ?></div>
                    <div class="stat-lbl">Wrong</div>
                </div>
                <div class="stat-box">
                    <div class="stat-val res-unattempted"><?= $attempt['total_questions'] - $attempt['attempted_count'] ?></div>
                    <div class="stat-lbl">Skipped</div>
                </div>
            </div>

            <h2 style="margin-bottom: var(--space-2);">Review Answers</h2>
            <p style="margin: 0 0 var(--space-4); font-size: 14px; color: var(--s-ink-dim);">
                Each question shows your answer, the correct answer and the marks you got for it.
                If you think a question or its answer is wrong, use "Report a mistake in this question" under it and a teacher will check.
            </p>
            
            <?php foreach ($questions as $idx => $q): 
                $ans = $answers[(int)$q['id']] ?? null;
                $resClass = 'res-unattempted';
                if ($ans && $ans['result'] === 'correct') $resClass = 'res-correct';
                if ($ans && $ans['result'] === 'wrong') $resClass = 'res-wrong';
                if ($ans && $ans['result'] === 'partial') $resClass = 'res-partial';
                
                $marks = $ans ? (float)$ans['marks_awarded'] : 0.0;
                $given = $ans ? $ans['answer_value'] : '';
            ?>
                <div class="q-review" id="q-<?= (int)$q['id'] ?>">
                    <div class="q-header" style="align-items: flex-start;">
                        <div>
                            <div style="font-size: 16px; font-weight: 700; color: var(--text-primary);">Question <?= $idx + 1 ?></div>
                            <div style="font-size: 13px; color: var(--text-muted); margin-top: 4px; font-weight: normal;">
                                <?= e($q['section_name'] ?? 'Section') ?> &middot; <?= e(QUESTION_TYPES[$q['question_type']] ?? $q['question_type']) ?>
                            </div>
                        </div>
                        <div class="<?= $resClass ?>" style="margin-top: 2px;">
                            <?= strtoupper($ans['result'] ?? 'unattempted') ?> 
                            (<?= $marks > 0 ? '+'.$marks : $marks ?> marks)
                        </div>
                    </div>
                    <div class="q-body">
                        <?php if (!empty($q['passage_id']) && isset($passages[(int)$q['passage_id']])):
                            $p = $passages[(int)$q['passage_id']]; ?>
                            <div class="ans-block" style="margin: 0 0 var(--space-4);">
                                <div style="font-weight: 600; margin-bottom: 8px;">Passage</div>
                                <div><?= e($p['content']) ?></div>
                                <?php if (!empty($p['image'])): ?>
                                    <div class="q-img"><img src="<?= e(image_url($p['image'])) ?>" alt="Passage figure"></div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <div><?= e($q['question']) ?></div>
                        <?php if ($q['image']): ?>
                            <div class="q-img"><img src="<?= e(image_url($q['image'])) ?>" alt="Figure"></div>
                        <?php endif; ?>

                        <?php if ($q['options_in_figure'] == 1): ?>
                            <div style="margin-top: 12px; color: var(--s-ink-dim);">The choices are labelled inside the figure.</div>
                        <?php elseif ($q['question_type'] !== 'numerical'): ?>
                            <ul style="list-style: none; padding: 0; margin-top: 16px;">
                                <?php for ($o=1; $o<=6; $o++):
                                    $opt = $q["option$o"];
                                    $img = $q["option{$o}_image"];
                                    if ((!$opt || trim($opt) === '') && !$img) continue;
                                ?>
                                    <li style="margin-bottom: 8px;">
                                        <strong>(<?= e(option_letter($o)) ?>)</strong> 
                                        <?php if ($img): ?>
                                            <img src="<?= e(image_url($img)) ?>" alt="Option <?= e(option_letter($o)) ?>" style="max-height: 80px; vertical-align: top;">
                                        <?php else: ?>
                                            <?= e($opt) ?>
                                        <?php endif; ?>
                                    </li>
                                <?php endfor; ?>
                            </ul>
                        <?php endif; ?>

                        <div class="ans-block">
                            <div style="margin-bottom: 8px;">
                                <strong>Your Answer:</strong> 
                                <?php if ($given === '' || $given === null): ?>
                                    <span class="res-unattempted">None</span>
                                <?php else: ?>
                                    <?= e($q['question_type'] === 'numerical' ? $given : answer_letters($given)) ?>
                                <?php endif; ?>
                            </div>
                            <div>
                                <strong>Correct Answer:</strong> 
                                <?php
                                if ($q['question_type'] === 'numerical') {
                                    echo e((float)$q['numerical_answer']) . ' &plusmn; ' . e((float)$q['numerical_tolerance']);
                                } else {
                                    echo e(answer_letters($q['correct_options']) ?: 'None specified');
                                }
                                ?>
                            </div>
                        </div>

                        <?php if ($showSolutions && ($q['solution'] || $q['solution_image'])): ?>
                            <div class="sol-block">
                                <div style="font-weight: 600; margin-bottom: 8px;">Solution:</div>
                                <?php if ($q['solution']): ?>
                                    <div><?= e($q['solution']) ?></div>
                                <?php endif; ?>
                                <?php if ($q['solution_image']): ?>
                                    <div class="q-img"><img src="<?= e(image_url($q['solution_image'])) ?>" alt="Solution figure"></div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <?php /* The one place a student sees the answer key
                                 is the one place they can tell it is wrong. */ ?>
                        <?php if (isset($reported[(int)$q['id']])): ?>
                            <p class="report-done">Reported. Thank you — a teacher will look at this question.</p>
                        <?php else: ?>
                            <details class="report-box">
                                <summary>Report a mistake in this question</summary>
                                <form method="post" action="report_question.php">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="question_id" value="<?= (int)$q['id'] ?>">
                                    <label for="rr-<?= (int)$q['id'] ?>">What is wrong?</label>
                                    <select id="rr-<?= (int)$q['id'] ?>" name="reason" required>
                                        <option value="answer">The answer marked correct is wrong</option>
                                        <option value="question">The question is unclear or incomplete</option>
                                        <option value="figure">The figure is missing or wrong</option>
                                        <option value="options">There is a mistake in the options</option>
                                        <option value="other">Something else</option>
                                    </select>
                                    <label for="rn-<?= (int)$q['id'] ?>">Anything to add (optional)</label>
                                    <textarea id="rn-<?= (int)$q['id'] ?>" name="note" rows="2" maxlength="300"></textarea>
                                    <button type="submit" class="btn">Send report</button>
                                </form>
                            </details>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</body>
</html>
