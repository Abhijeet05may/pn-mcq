<?php

/**
 * The test screen.
 *
 * What is deliberately not sent to the browser: correct_options,
 * numerical_answer, solution, solution_image. The payload below is
 * built field by field for that reason — handing the query rows
 * straight to json_encode is how View Source became the answer key in
 * the old app, and it stays that way silently the day someone adds a
 * column.
 */

declare(strict_types=1);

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

// Not isOver(): a reload in the seconds after time runs out must still
// reach this page, because answers saved on the phone but not yet sent
// are sent from here.
if (!Attempt::acceptsAnswers($attempt)) {
    redirect('student/result.php');
}

$questions   = Attempt::questions($attemptId, false);
$answers     = Attempt::answers($attemptId);
$passages    = Attempt::passages($questions);
$secondsLeft = Attempt::secondsLeft($attempt);

// Group into sections, and whitelist every field on the way out.
$sections = [];
foreach ($questions as $q) {
    $secId = (int)($q['section_id'] ?? 0);

    if (!isset($sections[$secId])) {
        $sections[$secId] = [
            'id'        => $secId,
            'name'      => $q['section_name'] ?? 'Questions',
            'marks'     => Scorer::describe($q),
            'questions' => [],
        ];
    }

    $inFigure = !empty($q['options_in_figure']);

    // Options five and six are usually empty; only what exists is
    // sent, so a four-option question and a six-option one differ by
    // the length of this array and nothing else.
    $options = [];
    for ($i = 1; $i <= MAX_OPTIONS; $i++) {
        $text = trim((string)($q["option$i"] ?? ''));
        $img  = $q["option{$i}_image"] ?? null;

        // With the choices inside the question's own figure, the text
        // columns hold bare labels and any per-option picture is a
        // leftover that Phase 2 deliberately does not delete. Checking
        // the flag first is what keeps a stale picture off the screen.
        if ($inFigure) {
            $img = null;
        }

        if ($text === '' && $img === null) {
            continue;
        }
        $options[] = [
            'n'     => $i,
            'text'  => $text,
            'html'  => rich($text),
            'image' => $inFigure ? null : image_url($img),
        ];
    }

    $passage = null;
    if (!empty($q['passage_id']) && isset($passages[(int)$q['passage_id']])) {
        $p = $passages[(int)$q['passage_id']];
        $passage = [
            'text'  => $p['content'],
            'html'  => rich($p['content']),
            'image' => image_url($p['image'] ?? null),
        ];
    }

    $sections[$secId]['questions'][] = [
        'id'              => (int)$q['id'],
        'question_type'   => $q['question_type'],
        'question'        => $q['question'],
        // Built here by the same renderer as every other page, so a
        // picture or table sits where it does in the Word file.
        'question_html'   => rich($q['question']),
        'image'           => image_url($q['image'] ?? null),
        'options_in_figure' => $inFigure ? 1 : 0,
        'options'         => $options,
        'passage'         => $passage,
        'marks'           => Scorer::describe($q),
    ];
}
$sections = array_values($sections); // index 0, 1, 2...
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quiz - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student.css')) ?>">

    <?php /*
      Not deferred, and above quiz.js on purpose. A deferred script runs
      after parsing, so quiz.js would render the first question before
      KaTeX existed and that one question would show raw LaTeX for the
      whole paper. This exact bug has been fixed once already.
    */ ?>
    <script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
    <script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
</head>

<body>
    <div id="toast-container"></div>

    <div class="quiz-layout">
        <!-- Header -->
        <div class="quiz-header">
            <div><?= e(get_setting('institute_name') ?? 'Physics Navigator') ?></div>
            <div class="text-size" role="group" aria-label="Text size">
                <button type="button" data-size="-1" aria-label="Smaller text">A&minus;</button>
                <button type="button" data-size="0" aria-label="Normal text">A</button>
                <button type="button" data-size="1" aria-label="Larger text">A+</button>
            </div>
            <div class="time-left">
                <span>Time Left</span>
                <span id="timer-display" class="timer-digits">--:--:--</span>
            </div>
        </div>

        <div class="quiz-body">
            <!-- Left: Main Content -->
            <div class="quiz-main">
                <!-- Section Tabs -->
                <?php if (count($sections) > 1): ?>
                    <div class="section-tabs" id="section-tabs">
                        <?php foreach ($sections as $i => $s): ?>
                            <button class="section-tab <?= $i === 0 ? 'active' : '' ?>" data-sec="<?= $i ?>"><?= e($s['name']) ?></button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="sync-banner" id="sync-banner" role="status" hidden></div>

                <!-- Question Area -->
                <div class="question-area" id="question-area">
                    <!-- JavaScript will inject questions here -->
                </div>

                <!-- Footer / Actions -->
                <div class="quiz-footer">
                    <div>
                        <button type="button" class="btn-cbt" id="btn-mark-next">Mark for Review & Next</button>
                        <button type="button" class="btn-cbt" id="btn-clear">Clear Response</button>
                    </div>
                    <div>
                        <button type="button" class="btn-cbt btn-cbt-primary" id="btn-save-next">Save & Next</button>
                        <button type="button" class="palette-open-btn" id="palette-open">
                          <span id="palette-open-label">Questions</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Right: Panel -->
            <div class="palette-scrim" id="palette-scrim"></div>
            <div class="quiz-panel">
                <div class="candidate-box">
                    <img src="<?= e(avatar_url()) ?>" alt="Candidate" onerror="this.src='data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCIgZmlsbD0iI2NjYyI+PHBhdGggZD0iTTEyIDEyYzIuMjEgMCA0LTEuNzkgNC00cy0xLjc5LTQtNC00LTQgMS43OS00IDRzMS43OSA0IDQgNHptMCAyYy0yLjY3IDAtOCAxLjM0LTggNHYySDB2LTJjMC0yLjY2IDUuMzMtNCA4LTR6Ii8+PC9zdmc+'">
                    <div class="candidate-name"><?= e($_SESSION['student']['name']) ?></div>
                </div>

                <div class="palette-counts">
                    <div class="count-item">
                        <div class="pal-box pal-answered" id="count-ans">0</div> Answered
                    </div>
                    <div class="count-item">
                        <div class="pal-box pal-not-answered" id="count-not-ans">0</div> Not answered
                    </div>
                    <div class="count-item">
                        <div class="pal-box pal-marked" id="count-mark">0</div> Marked
                    </div>
                    <div class="count-item">
                        <div class="pal-box pal-marked-answered" id="count-mark-ans">0</div> Marked+answered
                    </div>
                    <div class="count-item">
                        <div class="pal-box pal-not-visited" id="count-not-vis">0</div> Not visited
                    </div>
                </div>

                <div class="palette-grid" id="palette-grid">
                    <!-- JS renders palette grid per section -->
                </div>

                <div class="panel-footer">
                    <form method="post" action="submit.php" id="submit-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="items" id="submit-items" value="">
                        <input type="hidden" name="tab_switches" id="submit-tabs" value="0">
                        <button type="button" class="btn-submit" id="btn-submit-test">Submit test</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <div class="timeup-overlay" id="submit-summary" role="dialog" aria-modal="true" aria-labelledby="summary-title" hidden>
        <div class="timeup-box summary-box">
            <div class="timeup-title" id="summary-title">Submit the test?</div>
            <div class="summary-scroll">
                <table class="summary-table">
                    <thead>
                        <tr>
                            <th>Section</th>
                            <th>Questions</th>
                            <th><span class="pal-box pal-answered"></span>Answered</th>
                            <th><span class="pal-box pal-not-answered"></span>Not answered</th>
                            <th><span class="pal-box pal-marked"></span>Marked</th>
                            <th><span class="pal-box pal-marked-answered"></span>Marked + answered</th>
                            <th><span class="pal-box pal-not-visited"></span>Not visited</th>
                        </tr>
                    </thead>
                    <tbody id="summary-body"></tbody>
                </table>
            </div>
            <p class="summary-note" id="summary-note"></p>
            <div class="summary-actions">
                <button type="button" class="btn-cbt" id="summary-cancel">Go back to the test</button>
                <button type="button" class="btn-cbt btn-cbt-primary" id="summary-confirm">Submit test</button>
            </div>
        </div>
    </div>

    <div class="timeup-overlay" id="timeup-overlay" role="alertdialog" aria-live="assertive" hidden>
        <div class="timeup-box">
            <div class="timeup-title"></div>
            <div class="timeup-text"></div>
        </div>
    </div>

    <script>
        const QUIZ_DATA = {
            attemptId: <?= $attemptId ?>,
            secondsLeft: <?= $secondsLeft ?>,
            tabSwitches: <?= (int)($attempt['tab_switches'] ?? 0) ?>,
            <?php /* JSON_HEX_TAG: a question containing "</script>" would
                     otherwise end this block and spill the rest of the
                     paper onto the page as text. */ ?>
            sections: <?= json_encode($sections, JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            answers: <?= json_encode($answers, JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            csrfToken: <?= json_encode(csrf_token()) ?>,
            uploadUrl: <?= json_encode(url('')) ?>
        };
    </script>
    <script src="<?= e(asset_url('assets/js/quiz.js')) ?>"></script>
</body>

</html>