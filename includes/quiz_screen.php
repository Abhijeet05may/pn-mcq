<?php
/**
 * The test screen (NTA CBT layout), shared by student/quiz.php and the
 * staff demo test (qbank/demo_test.php). Expects:
 *   $sections       from QuizScreen::sections() — no answers in it
 *   $quizData       attemptId, secondsLeft, tabSwitches, answers, and
 *                   demo => true for the staff demo; untimed and dueText
 *                   for a paper with no clock (a DPP), shown as "Hand in by"
 *   $candidateName  shown in the candidate panel
 *   $submitAction   where the hand-in form posts
 *   $screenTitle    optional, 'Quiz' by default
 *   $demoNotice     optional line shown above the question
 */
$screenTitle = $screenTitle ?? 'Quiz';
$demoNotice = $demoNotice ?? null;
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($screenTitle) ?> - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student.css')) ?>">

    <?php /*
      Not deferred, and above the quiz scripts on purpose. A deferred script
      runs after parsing, so the screen would render the first question before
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
            <div><?= e(brand_name()) ?></div>
            <div class="text-size" role="group" aria-label="Text size">
                <button type="button" data-size="-1" aria-label="Smaller text">A&minus;</button>
                <button type="button" data-size="0" aria-label="Normal text">A</button>
                <button type="button" data-size="1" aria-label="Larger text">A+</button>
            </div>
            <div class="time-left">
                <span id="timer-label"><?= !empty($quizData['untimed']) ? 'Hand in by' : 'Time Left' ?></span>
                <span id="timer-display" class="timer-digits<?= !empty($quizData['untimed']) ? ' is-due' : '' ?>"><?= !empty($quizData['untimed']) ? e((string)$quizData['dueText']) : '--:--:--' ?></span>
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
<?php if ($demoNotice !== null): ?>
                <div class="sync-banner" role="status"><?= $demoNotice ?></div>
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
                        <?php /* Phone only: Submit is otherwise inside the
                                 palette sheet, out of sight. Hands its click
                                 to #btn-submit-test, so it asks the same. */ ?>
                        <button type="button" class="btn-submit-bar" id="btn-submit-bar">Submit</button>
                    </div>
                </div>
            </div>

            <!-- Right: Panel -->
            <div class="palette-scrim" id="palette-scrim"></div>
            <div class="quiz-panel">
                <div class="candidate-box">
                    <img src="<?= e(avatar_url()) ?>" alt="Candidate" onerror="this.src='data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCIgZmlsbD0iI2NjYyI+PHBhdGggZD0iTTEyIDEyYzIuMjEgMCA0LTEuNzkgNC00cy0xLjc5LTQtNC00LTQgMS43OS00IDRzMS43OSA0IDQgNHptMCAyYy0yLjY3IDAtOCAxLjM0LTggNHYySDB2LTJjMC0yLjY2IDUuMzMtNCA4LTR6Ii8+PC9zdmc+'">
                    <div class="candidate-name"><?= e($candidateName) ?></div>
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
                    <form method="post" action="<?= e($submitAction) ?>" id="submit-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="items" id="submit-items" value="">
                        <input type="hidden" name="tab_switches" id="submit-tabs" value="0">
                        <input type="hidden" name="fullscreen_exits" id="submit-fs" value="0">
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
            attemptId: <?= (int)$quizData['attemptId'] ?>,
            secondsLeft: <?= (int)$quizData['secondsLeft'] ?>,
            tabSwitches: <?= (int)$quizData['tabSwitches'] ?>,
            strict: <?= !empty($quizData['strict']) && empty($quizData['demo']) ? 'true' : 'false' ?>,
            fullscreenExits: <?= (int)($quizData['fullscreenExits'] ?? 0) ?>,
<?php if (!empty($quizData['demo'])): ?>
            demo: true,
<?php endif; ?>
            <?php /* JSON_HEX_TAG: a question containing "</script>" would
                     otherwise end this block and spill the rest of the
                     paper onto the page as text. */ ?>
            sections: <?= json_encode($sections, JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            answers: <?= json_encode($quizData['answers'], JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            timing: <?= json_encode($quizData['timing'] ?? null) ?>,
            untimed: <?= !empty($quizData['untimed']) ? 'true' : 'false' ?>,
            dueText: <?= json_encode((string)($quizData['dueText'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            csrfToken: <?= json_encode(csrf_token()) ?>,
            uploadUrl: <?= json_encode(url('')) ?>
        };
    </script>
    <script src="<?= e(asset_url('assets/js/quiz_engine.js')) ?>"></script>
    <script src="<?= e(asset_url('assets/js/ui_modern.js')) ?>"></script>
<?php if (!empty($quizData['strict']) && empty($quizData['demo'])): ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/strict.css')) ?>">
    <script src="<?= e(asset_url('assets/js/strict_mode.js')) ?>"></script>
<?php endif; ?>
</body>

</html>
