<?php
/**
 * The two pages before an Exam Center paper: the general instructions,
 * then the test's own instructions with the declaration. Laid out like
 * the computer-based exam's own; the words are ours (ExamCenterText).
 *
 * Included by student/instructions.php, which has already decided that
 * this paper may start. Expects $testName, $durationMin, $sections,
 * $pattern and $startFields (the hidden fields start.php needs).
 */
require_once __DIR__ . '/ec_shell.php';

$T = static fn(string $k, array $v = []): string => ExamCenterText::t($k, $v);
$candidateName = (string)($_SESSION['student']['name'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($T('title.instructions')) ?> - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/exam_center.css')) ?>">
</head>
<body class="ec ec-pre-page">
    <?php
    // The clock has not started, so going back to the Modern instructions
    // of the same test is a plain link.
    $modernLink = in_array(ExamUi::MODERN, $uiAllowed, true)
        ? '<a class="ec-btn ec-btn-primary" href="' . e(url('student/instructions.php?' . http_build_query($startFields + ['ui' => ExamUi::MODERN]))) . '">'
            . e($T('phone.switch')) . '</a>'
        : null;
    echo ec_phone_block($T('phone.text'), $modernLink);
    ?>
    <?= ec_brand($testName) ?>
    <div class="ec-pre">
        <main class="ec-pre-main">
            <section id="ec-page-1" class="ec-pre-page-panel" aria-labelledby="ec-t1">
                <h1 class="ec-title-band" id="ec-t1" tabindex="-1"><?= e($T('title.instructions')) ?></h1>
                <div class="ec-pre-scroll">
                    <div class="ec-viewin">
                        <label for="ec-lang-1"><?= e($T('view_in')) ?> :</label>
                        <select id="ec-lang-1" disabled>
                            <?php foreach (ExamCenterText::LANGUAGES as $code => $name): ?>
                                <option value="<?= e($code) ?>"><?= e($name) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php
                    $docSections = array_map(static fn(array $s): array => [
                        'name' => $s['name'], 'count' => (int)$s['question_count'], 'describe' => Scorer::describe($s),
                    ], $sections);
                    require __DIR__ . '/ec_instructions_doc.php';
                    ?>
                </div>
                <div class="ec-pre-foot">
                    <span></span>
                    <button type="button" class="ec-btn" id="ec-next"><?= e($T('btn.next')) ?> <span aria-hidden="true">&rsaquo;</span></button>
                </div>
            </section>

            <section id="ec-page-2" class="ec-pre-page-panel" aria-labelledby="ec-t2" hidden>
                <h1 class="ec-title-band" id="ec-t2" tabindex="-1"><?= e($T('title.other')) ?></h1>
                <div class="ec-pre-scroll">
                    <div class="ec-viewin">
                        <label for="ec-lang-2"><?= e($T('view_in')) ?> :</label>
                        <select id="ec-lang-2" disabled>
                            <?php foreach (ExamCenterText::LANGUAGES as $code => $name): ?>
                                <option value="<?= e($code) ?>"><?= e($name) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="ec-doc">
                        <?php if (trim((string)($pattern['instructions'] ?? '')) !== ''): ?>
                            <p><?= nl2br(e($pattern['instructions'])) ?></p>
                        <?php else: ?>
                            <p><?= e($T('other.none')) ?></p>
                        <?php endif; ?>
                        <?php if (Attempt::strictReady() && !empty($pattern['strict_mode'])): ?>
                            <p><?= $T('other.strict') ?></p>
                        <?php endif; ?>
                    </div>
                </div>
                <form method="post" action="start.php" class="ec-declare" id="ec-start-form">
                    <?= csrf_field() ?>
                    <?php foreach ($startFields as $k => $v): ?>
                        <input type="hidden" name="<?= e($k) ?>" value="<?= e((string)$v) ?>">
                    <?php endforeach; ?>
                    <input type="hidden" name="ui_mode" value="exam_center">
                    <input type="hidden" name="ec_ready" value="1">
                    <div class="ec-lang-row">
                        <label for="ec-lang"><?= e($T('lang.choose')) ?> :</label>
                        <select id="ec-lang" name="lang">
                            <?php foreach (ExamCenterText::LANGUAGES as $code => $name): ?>
                                <option value="<?= e($code) ?>" selected><?= e($name) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <p class="ec-lang-note"><?= e($T('lang.note')) ?></p>
                    <label class="ec-declare-check">
                        <input type="checkbox" id="ec-agree" required>
                        <span><?= e($T('declare')) ?></span>
                    </label>
                    <div class="ec-pre-foot">
                        <button type="button" class="ec-btn" id="ec-prev"><span aria-hidden="true">&lsaquo;</span> <?= e($T('btn.previous')) ?></button>
                        <button type="submit" class="ec-btn ec-btn-primary" id="ec-ready" disabled><?= e($T('btn.ready')) ?></button>
                        <span></span>
                    </div>
                </form>
            </section>
        </main>
        <aside class="ec-pre-side">
            <div class="ec-pre-side-band"></div>
            <?= ec_candidate($candidateName) ?>
        </aside>
    </div>
    <script>
        (function () {
            var p1 = document.getElementById('ec-page-1');
            var p2 = document.getElementById('ec-page-2');
            document.getElementById('ec-next').addEventListener('click', function () {
                p1.hidden = true; p2.hidden = false; window.scrollTo(0, 0);
                document.getElementById('ec-t2').focus();
            });
            document.getElementById('ec-prev').addEventListener('click', function () {
                p2.hidden = true; p1.hidden = false; window.scrollTo(0, 0);
                document.getElementById('ec-t1').focus();
            });
            document.getElementById('ec-agree').addEventListener('change', function () {
                document.getElementById('ec-ready').disabled = !this.checked;
            });
        })();
    </script>
</body>
</html>
