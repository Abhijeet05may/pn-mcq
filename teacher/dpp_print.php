<?php
/**
 * A DPP printed or saved as PDF (migration 097): its own document, always
 * light, A4 in two columns, maths drawn with the self-hosted KaTeX. Only the
 * DPP's own teacher opens it. ?key=1 adds the answers and the solutions.
 * "PDF" is the browser's Save as PDF: the host runs no PDF library.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('dpp');

$tid = (int)Auth::user()['id'];
$id = (int)($_GET['id'] ?? 0);
try {
    $t = TeacherTest::own($tid, $id);
} catch (InvalidArgumentException $e) {
    flash('That DPP is not yours.', 'error');
    redirect('teacher/dpp.php');
}
if (TeacherTest::kindOf($t) !== 'dpp') {
    redirect(TeacherTest::teacherPage($t) . $id);
}
$keyMode = !empty($_GET['key']);
$items = array_values(array_filter(TeacherTest::items($id), static fn($it) => $it['q'] !== null));
$batches = TeacherTest::batchNames($id);
$logo = brand_logo_url();
$self = 'dpp_print.php?id=' . $id;

/** Short options sit two to a row; long ones or pictures one to a row. */
$twoUp = static function (array $q): bool {
    for ($o = 1; $o <= 4; $o++) {
        if (!empty($q['option' . $o . '_image']) || mb_strlen(RichText::plain((string)($q['option' . $o] ?? ''))) > 38) {
            return false;
        }
    }
    return true;
};
$answer = static function (array $q): string {
    if ($q['question_type'] === 'numerical') {
        return TeacherTest::num((float)$q['numerical_answer']);
    }
    return implode(', ', array_map(static fn(int $n): string => '(' . option_letter($n) . ')', parse_options((string)$q['correct_options'])));
};
?><!doctype html>
<html lang="en" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= e(trim((string)preg_replace('/[\\\\\/:*?"<>|]+/', ' ', (string)$t['title']))) ?><?= $keyMode ? ' - Answers' : '' ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
    <style>
        @page { size: A4; margin: 12mm 11mm 16mm; }
        * { box-sizing: border-box; }
        html, body { margin: 0; background: var(--surface-sunken); color: var(--text-primary); }
        body { font: 10.5pt/1.45 "Segoe UI", Roboto, Arial, sans-serif; }
        .bar { position: sticky; top: 0; z-index: 2; display: flex; gap: 8px; flex-wrap: wrap; align-items: center; justify-content: center;
               padding: 10px 16px; background: var(--surface-raised); border-bottom: 1px solid var(--border); }
        .bar a, .bar button { font: inherit; padding: 6px 12px; border: 1px solid var(--border-strong); border-radius: 6px; background: var(--surface-raised); color: var(--text-primary); text-decoration: none; cursor: pointer; }
        .bar .go { background: var(--accent); border-color: var(--accent); color: var(--text-on-accent); }
        .bar .hint { color: var(--text-muted); font-size: 9.5pt; }
        .sheet { width: 210mm; max-width: 100%; margin: 16px auto; padding: 12mm 11mm; background: var(--surface-raised); box-shadow: var(--shadow-sm); }
        .top { text-align: center; border-bottom: 2px solid var(--text-primary); padding-bottom: 6px; margin-bottom: 8px; }
        .top img { max-height: 16mm; max-width: 60mm; }
        .top .inst { font-size: 15pt; font-weight: 700; letter-spacing: .02em; }
        .top .title { font-size: 12.5pt; font-weight: 600; margin-top: 2px; }
        .meta { display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; font-size: 9.5pt; margin-top: 4px; }
        .who { display: flex; gap: 16px; font-size: 9.5pt; margin: 6px 0 10px; }
        .who span { flex: 1; border-bottom: 1px solid var(--text-muted); padding-bottom: 2px; }
        .cols { column-count: 2; column-gap: 8mm; column-rule: 1px solid var(--border); }
        .q { break-inside: avoid; margin: 0 0 10px; display: flex; gap: 6px; }
        .q-n { font-weight: 700; min-width: 2.2em; }
        .q-body { flex: 1; min-width: 0; }
        .q-body p { margin: 0 0 3px; }
        .fig img, .opts img, .q-body img { max-width: 100%; max-height: 55mm; }
        .opts { list-style: none; margin: 3px 0 0; padding: 0; display: grid; gap: 1px 10px; }
        .opts.two { grid-template-columns: 1fr 1fr; }
        .opts li { display: flex; gap: 4px; align-items: baseline; }
        .opts b { font-weight: 600; }
        .num-ans { margin-top: 3px; font-size: 9.5pt; }
        .h2 { font-weight: 700; font-size: 10.5pt; text-transform: uppercase; letter-spacing: .04em; border-bottom: 1px solid var(--border-strong); margin: 10px 0 6px; padding-bottom: 2px; }
        .key { display: grid; grid-template-columns: repeat(auto-fill, minmax(30mm, 1fr)); gap: 2px 8px; font-size: 10pt; margin: 4px 0 10px; }
        .key div { border-bottom: 1px dotted var(--border); padding: 2px 0; }
        .sol { break-inside: avoid; margin: 0 0 9px; }
        .sol-a { font-size: 9.5pt; color: var(--text-secondary); }
        .foot { text-align: center; font-size: 8pt; color: var(--text-muted); margin-top: 10px; }
        table { border-collapse: collapse; max-width: 100%; font-size: 9.5pt; }
        td, th { border: 1px solid var(--border-strong); padding: 2px 5px; }
        @media screen and (max-width: 760px) {
            .sheet { margin: 0; padding: 14px 12px; box-shadow: none; }
            .cols { column-count: 1; }
            .opts.two { grid-template-columns: 1fr; }
        }
        @media print {
            html, body { background: none; }
            .bar { display: none; }
            .sheet { width: auto; margin: 0; padding: 0; box-shadow: none; }
        }
    </style>
</head>
<body>
<div class="bar">
    <button type="button" class="go" onclick="window.print()">Print or save as PDF</button>
    <a href="<?= e($self . ($keyMode ? '' : '&key=1')) ?>"><?= $keyMode ? 'Without answers' : 'With answers and solutions' ?></a>
    <a href="<?= e(url('teacher/dpp_paper.php?id=' . $id)) ?>">Back to the DPP</a>
    <span class="hint">In the print window choose "Save as PDF" for a file.</span>
</div>
<div class="sheet">
    <div class="top">
        <?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php endif; ?>
        <div class="inst"><?= e(brand_name()) ?></div>
        <div class="title"><?= e((string)$t['title']) ?><?= $keyMode ? ' · Answers' : '' ?></div>
        <div class="meta">
            <span><?= e($batches) ?></span>
            <span><?= count($items) ?> question<?= count($items) === 1 ? '' : 's' ?></span>
            <span>Hand in by <?= e(fmt_datetime((string)$t['closes_at'])) ?></span>
        </div>
    </div>
    <?php if (!$keyMode): ?>
        <div class="who"><span>Name</span><span>Roll no.</span><span>Date</span></div>
    <?php endif; ?>
    <?php if (!$items): ?>
        <p>This DPP has no questions yet.</p>
    <?php else: ?>
        <div class="cols">
            <?php foreach ($items as $n => $it):
                $q = $it['q']; ?>
                <div class="q">
                    <span class="q-n"><?= $n + 1 ?>.</span>
                    <div class="q-body">
                        <?= rich((string)$q['question'], true) ?>
                        <?php if (!empty($q['image'])): ?><div class="fig"><img src="<?= e(image_url((string)$q['image'])) ?>" alt="Figure"></div><?php endif; ?>
                        <?php if ($q['question_type'] === 'numerical'): ?>
                            <div class="num-ans">Answer: ____________</div>
                        <?php elseif (!(int)($q['options_in_figure'] ?? 0)): ?>
                            <ul class="opts <?= $twoUp($q) ? 'two' : '' ?>">
                                <?php for ($o = 1; $o <= 4; $o++):
                                    $text = (string)($q['option' . $o] ?? '');
                                    $pic = (string)($q['option' . $o . '_image'] ?? '');
                                    if ($text === '' && $pic === '') continue; ?>
                                    <li><b>(<?= e(option_letter($o)) ?>)</b> <span><?= $text !== '' ? rich($text, true) : '' ?><?php if ($pic !== ''): ?><img src="<?= e(image_url($pic)) ?>" alt="Option <?= e(option_letter($o)) ?>"><?php endif; ?></span></li>
                                <?php endfor; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if ($keyMode): ?>
            <div class="h2">Answers</div>
            <div class="key">
                <?php foreach ($items as $n => $it): ?><div><b><?= $n + 1 ?>.</b> <?= e($answer($it['q'])) ?></div><?php endforeach; ?>
            </div>
            <div class="h2">Solutions</div>
            <div class="cols">
                <?php foreach ($items as $n => $it):
                    $q = $it['q'];
                    if (trim((string)($q['solution'] ?? '')) === '' && empty($q['solution_image'])) continue; ?>
                    <div class="sol">
                        <b><?= $n + 1 ?>.</b> <span class="sol-a">Answer <?= e($answer($q)) ?></span>
                        <?= rich((string)$q['solution'], true) ?>
                        <?php if (!empty($q['solution_image'])): ?><div class="fig"><img src="<?= e(image_url((string)$q['solution_image'])) ?>" alt="Solution figure"></div><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
    <div class="foot"><?= e(brand_name()) ?> · <?= e((string)$t['title']) ?></div>
</div>
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
    if (window.renderMathInElement) {
        renderMathInElement(document.body, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false });
    }
</script>
</body>
</html>
