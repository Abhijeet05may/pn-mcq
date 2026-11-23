<?php
/**
 * The Exam Center test screen: the computer-based exam's layout, drawn by
 * assets/js/ui_exam_center.js on top of the same engine as the Modern
 * screen (quiz_engine.js), so saving, timing, resuming and handing in are
 * identical. Expects what includes/quiz_screen.php expects, plus
 * $durationMin for the Instructions window.
 *
 * Nothing about any answer is on this page: $sections comes from
 * QuizScreen::sections(), which carries no key.
 */
require_once __DIR__ . '/ec_shell.php';

$screenTitle = $screenTitle ?? 'Test';
$T = static fn(string $k, array $v = []): string => ExamCenterText::t($k, $v);
$S = ExamCenterText::forScreen();
$docSections = array_map(static fn(array $s): array => [
    'name' => $s['name'], 'count' => count($s['questions']), 'describe' => $s['marks'],
], $sections);
$legend = [
    ['answered', 'count-ans', $S['answered']],
    ['not-answered', 'count-not-ans', $S['not_answered']],
    ['not-visited', 'count-not-vis', $S['not_visited']],
    ['marked', 'count-mark', $S['marked']],
    ['marked-answered', 'count-mark-ans', $S['marked_answered']],
];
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
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/exam_center.css')) ?>">
    <?php /* Not deferred, for the reason given in includes/quiz_screen.php. */ ?>
    <script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
    <script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
</head>

<body class="ec ec-test">
    <?= ec_phone_block($T('phone.text_test'), !empty($canSwitch)
        ? '<form method="post" action="switch_ui.php">' . csrf_field()
            . '<button type="submit" class="ec-btn ec-btn-primary" id="ec-to-modern">' . e($T('phone.switch')) . '</button></form>'
        : null) ?>
    <?= ec_brand($screenTitle) ?>
    <div class="ec-topbar">
        <span class="ec-topbar-title"><?= e($screenTitle) ?></span>
        <span class="ec-topbar-links">
            <button type="button" id="ec-open-instr"><i class="ec-ico ec-ico-info" aria-hidden="true">i</i><?= e($S['instructions']) ?></button>
            <button type="button" id="ec-open-paper"><i class="ec-ico ec-ico-paper" aria-hidden="true"></i><?= e($S['paper']) ?></button>
        </span>
    </div>

    <div class="ec-body">
        <main class="ec-main">
            <div class="ec-exam-row">
                <span class="ec-exam-pill"><?= e($screenTitle) ?> <i class="ec-ico ec-ico-info ec-ico-light" aria-hidden="true">i</i></span>
            </div>
            <div class="ec-sections-row">
                <span><?= e($S['sections']) ?></span>
                <span class="ec-time"><span id="timer-label"><?= e($S['time_left']) ?></span> : <span id="timer-display">--:--</span></span>
            </div>
            <div class="ec-tabs" id="ec-tabs" role="tablist" aria-label="<?= e($S['sections']) ?>">
                <?php foreach ($sections as $i => $s): ?>
                    <button type="button" class="section-tab ec-tab<?= $i === 0 ? ' active' : '' ?>" data-sec="<?= $i ?>" role="tab"
                            aria-describedby="ec-tip-<?= $i ?>"><?= e($s['name']) ?> <i class="ec-ico ec-ico-info" aria-hidden="true">i</i><span class="ec-tip" id="ec-tip-<?= $i ?>" role="tooltip"></span></button>
                <?php endforeach; ?>
            </div>
            <div class="ec-qhead">
                <span><?= e($S['question_type']) ?>: <b id="ec-qtype"></b></span>
                <span class="ec-marks" id="ec-marks"></span>
            </div>
            <div class="ec-band">
                <label><?= e($T('view_in')) ?> :
                    <select disabled>
                        <?php foreach (ExamCenterText::LANGUAGES as $code => $name): ?>
                            <option value="<?= e($code) ?>"><?= e($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
<?php if (!empty($demoNotice)): ?>
            <div class="ec-sync" role="status"><?= $demoNotice ?></div>
<?php endif; ?>
            <div class="ec-sync" id="sync-banner" role="status" hidden></div>

            <div class="ec-qwrap">
                <div class="ec-qscroll" id="ec-qscroll">
                    <div class="ec-qno"><?= e($S['question_no']) ?> <span id="ec-qno"></span></div>
                    <div class="ec-qarea" id="question-area"></div>
                </div>
                <button type="button" class="ec-round ec-round-down" id="ec-to-bottom" aria-label="<?= e($S['bottom']) ?>"></button>
                <button type="button" class="ec-round ec-round-up" id="ec-to-top" aria-label="<?= e($S['top']) ?>"></button>
                <button type="button" class="ec-collapse" id="ec-collapse" aria-controls="ec-panel" aria-expanded="true" aria-label="<?= e($S['collapse']) ?>"></button>
            </div>

            <div class="ec-actions">
                <div class="ec-actions-left">
                    <button type="button" class="ec-btn" id="btn-mark-next"><?= e($S['mark_next']) ?></button>
                    <button type="button" class="ec-btn" id="btn-clear"><?= e($S['clear']) ?></button>
                </div>
                <div class="ec-last-note" id="ec-last-note" role="status" hidden><?= e($S['last']) ?></div>
                <div class="ec-actions-right">
                    <button type="button" class="ec-btn ec-palette-btn" id="ec-palette-open" aria-controls="ec-panel"><?= e($S['palette']) ?></button>
                    <button type="button" class="ec-btn ec-btn-primary" id="btn-save-next"><?= e($S['save_next']) ?></button>
                </div>
            </div>
        </main>

        <div class="ec-scrim" id="ec-scrim"></div>
        <aside class="ec-panel" id="ec-panel">
            <div class="ec-panel-top">
                <?= ec_avatar() ?>
                <div class="ec-candidate-name"><?= e($candidateName) ?></div>
            </div>
            <div class="ec-legend">
                <?php foreach ($legend as [$state, $id, $label]): ?>
                    <div class="ec-legend-item<?= $state === 'marked-answered' ? ' wide' : '' ?>">
                        <span class="ec-sym ec-sym-sm ec-<?= e($state) ?>"><span id="<?= e($id) ?>">0</span><i class="ec-tick"></i></span>
                        <span><?= e($label) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="ec-panel-sec" id="ec-panel-sec"></div>
            <div class="ec-panel-scroll">
                <div class="ec-choose"><?= e($S['choose']) ?></div>
                <div class="ec-grid" id="palette-grid"></div>
            </div>
            <div class="ec-panel-foot">
                <form method="post" action="<?= e($submitAction) ?>" id="submit-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="items" id="submit-items" value="">
                    <input type="hidden" name="tab_switches" id="submit-tabs" value="0">
                    <input type="hidden" name="fullscreen_exits" id="submit-fs" value="0">
                    <button type="button" class="ec-submit" id="btn-submit-test"><?= e($S['submit']) ?></button>
                </form>
            </div>
        </aside>
    </div>

    <div class="ec-modal" id="submit-summary" role="dialog" aria-modal="true" aria-labelledby="summary-title" hidden>
        <div class="ec-modal-box">
            <div class="ec-modal-head" id="summary-title"><?= e($S['summary_title']) ?></div>
            <div class="ec-modal-body">
                <table class="ec-summary">
                    <thead>
                        <tr>
                            <th><?= e($S['summary_section']) ?></th>
                            <th><?= e($S['summary_total']) ?></th>
                            <?php foreach ($legend as [$state, , $label]): ?>
                                <th><?= ec_symbol($state, '') ?><span><?= e($label) ?></span></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody id="summary-body"></tbody>
                </table>
                <p class="ec-summary-note" id="summary-note"></p>
            </div>
            <div class="ec-modal-foot">
                <button type="button" class="ec-btn" id="summary-cancel"><?= e($S['summary_no']) ?></button>
                <button type="button" class="ec-btn ec-btn-primary" id="summary-confirm"><?= e($S['summary_yes']) ?></button>
            </div>
        </div>
    </div>

    <div class="ec-modal" id="ec-instr-modal" role="dialog" aria-modal="true" aria-labelledby="ec-instr-title" hidden>
        <div class="ec-modal-box ec-modal-wide">
            <div class="ec-modal-head"><span id="ec-instr-title"><?= e($S['instructions']) ?></span>
                <button type="button" class="ec-modal-x" data-close aria-label="<?= e($S['close']) ?>">&times;</button></div>
            <div class="ec-modal-body"><?php require __DIR__ . '/ec_instructions_doc.php'; ?></div>
        </div>
    </div>

    <div class="ec-modal" id="ec-paper-modal" role="dialog" aria-modal="true" aria-labelledby="ec-paper-title" hidden>
        <div class="ec-modal-box ec-modal-wide">
            <div class="ec-modal-head"><span id="ec-paper-title"><?= e($S['paper']) ?></span>
                <button type="button" class="ec-modal-x" data-close aria-label="<?= e($S['close']) ?>">&times;</button></div>
            <div class="ec-modal-body"><p class="ec-paper-note"><?= e($S['paper_note']) ?></p><div id="ec-paper-body"></div></div>
        </div>
    </div>

    <div class="ec-modal" id="timeup-overlay" role="alertdialog" aria-live="assertive" hidden>
        <div class="ec-modal-box">
            <div class="ec-modal-head timeup-title"></div>
            <div class="ec-modal-body timeup-text"></div>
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
            sections: <?= json_encode($sections, JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            answers: <?= json_encode($quizData['answers'], JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            timing: <?= json_encode($quizData['timing'] ?? null) ?>,
            csrfToken: <?= json_encode(csrf_token()) ?>,
            uploadUrl: <?= json_encode(url('')) ?>
        };
        const QUIZ_UI = {
            strictSave: <?= ExamUi::strictSave() ? 'true' : 'false' ?>,
            keypadOnly: <?= ExamUi::keypadOnly() ? 'true' : 'false' ?>,
            showConfidence: <?= ExamUi::showConfidence() ? 'true' : 'false' ?>,
            ladder: <?= json_encode(Scorer::PARTIAL_LADDER) ?>,
            text: <?= json_encode($S, JSON_HEX_TAG | JSON_HEX_AMP) ?>
        };
    </script>
    <script src="<?= e(asset_url('assets/js/quiz_engine.js')) ?>"></script>
    <script src="<?= e(asset_url('assets/js/ui_exam_center.js')) ?>"></script>
<?php if (!empty($quizData['strict']) && empty($quizData['demo'])): ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/strict.css')) ?>">
    <script src="<?= e(asset_url('assets/js/strict_mode.js')) ?>"></script>
<?php endif; ?>
</body>

</html>
