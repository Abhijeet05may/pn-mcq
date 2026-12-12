<?php
/**
 * A paper as printed (lib/PrintPaper.php, migration 059): an A4 page in two
 * columns, maths drawn with the self-hosted KaTeX, printed or saved as PDF
 * from the browser. Shared by qbank/print_paper_out.php and
 * teacher/print_paper_out.php; the page has signed the person in and set
 * $listPage. Staff only: ?key=1 prints the answer key and the solutions.
 *
 *   ?set=B   the questions of each section and the options in another order
 *   ?key=1   the answer key of that set, then the solutions
 *
 * The paper's own print choices (migration 095, PrintPaper::options()): the
 * test date, room to work after each question, each section on a new page,
 * the key with or without solutions, and per section the marks lost for a
 * wrong answer and a line under its heading. NULL prints as before.
 */
// A teacher user prints through tutor/paper_out.php, which sets $printAs (migration 064).
$me = $printAs ?? Auth::user();
$id = (int)($_GET['id'] ?? 0);
$paper = PrintPaper::forStaff($me, $id);
if (!$paper) {
    flash('That paper is not one you can open.', 'error');
    redirect($listPage);
}
$set = ($_GET['set'] ?? 'A') === 'B' ? 'B' : 'A';
$keyMode = !empty($_GET['key']);
$L = PrintPaper::layout($paper, $set);
$byTutor = ($paper['owner_kind'] ?? 'staff') === 'tutor';
// A teacher user's Paper design (1.80.0): a line under the name, a footer line, columns and font. Staff papers keep the one look.
$design = $byTutor ? Tutor::design($paper['owner_design'] ?? null) : null;
$bodyClass = trim((!empty($printFreeView) ? 'free-view ' : '') . ($design && $design['columns'] === 1 ? 'pd-one ' : '') . ($design && $design['font'] === 'large' ? 'pd-large' : ''));
// A teacher user's paper carries their own institute and logo, never ours.
$logo = $byTutor ? (!empty($paper['owner_logo']) ? image_url((string)$paper['owner_logo']) : null) : brand_logo_url();
$head = (string)($paper['header_name'] ?: ($byTutor ? ($paper['owner_institute'] ?: $paper['owner_name']) : brand_name()));
$showMarks = (int)$paper['show_marks'] === 1;
$opt = PrintPaper::optionsReady() ? PrintPaper::options($paper) : PrintPaper::OPTION_DEFAULTS;
// What the instructions add about wrong answers: one sentence for the whole paper, or a pointer to the sections.
$negs = [];
foreach ($L['sections'] as $sx) {
    $negs[] = $opt['sections'][$sx['name']]['neg'] ?? null;
}
$negLine = '';
if (array_filter($negs, static fn($n) => $n !== null)) {
    $one = array_values(array_unique(array_map(static fn($n) => $n === null ? 'none' : PrintPaper::num((float)$n), $negs)));
    $negLine = count($one) === 1
        ? 'Each wrong answer loses ' . $one[0] . ' mark' . ($one[0] === '1' ? '' : 's') . '; a question left blank loses none.'
        : 'Some sections take marks off for a wrong answer, as their headings say; a question left blank loses none.';
}
$self = basename($_SERVER['SCRIPT_NAME'] ?? 'print_paper_out.php') . '?id=' . $id;

/** Short options sit two to a row; long ones or pictures one to a row. */
$twoUp = static function (array $q, array $order): bool {
    foreach ($order as $o) {
        if (!empty($q['option' . $o . '_image']) || mb_strlen(RichText::plain((string)($q['option' . $o] ?? ''))) > 38) {
            return false;
        }
    }
    return true;
};
?><!doctype html>
<html lang="en" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <?php if (!empty($printGuide)): /* The browser names a saved PDF after the title: the paper's name, nothing more. */ ?>
    <title><?= e(trim(preg_replace('/[\\\\\/:*?"<>|]+/', ' ', (string)$paper['title']))) ?><?= $set === 'B' ? ' - Set B' : '' ?><?= $keyMode ? ' - Answer key' : '' ?></title>
    <?php else: ?>
    <title><?= e((string)$paper['title']) ?><?= $keyMode ? ' · answer key' : '' ?> · Set <?= $set ?></title>
    <?php endif; ?>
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
        .who { display: flex; gap: 16px; font-size: 9.5pt; margin: 6px 0 8px; }
        .who span { flex: 1; border-bottom: 1px solid var(--text-muted); padding-bottom: 2px; }
        .ins { font-size: 9.5pt; margin: 0 0 8px; padding: 6px 8px 6px 22px; border: 1px solid var(--border-strong); border-radius: 4px; }
        .ins li { margin: 1px 0; }
        .cols { column-count: 2; column-gap: 8mm; column-rule: 1px solid var(--border); }
        .sec { break-after: avoid; page-break-after: avoid; font-weight: 700; font-size: 10.5pt; text-transform: uppercase; letter-spacing: .04em; border-bottom: 1px solid var(--border-strong); margin: 8px 0 6px; padding-bottom: 2px; }
        .q { break-inside: avoid; margin: 0 0 9px; }
        .psg { break-inside: avoid; break-after: avoid; page-break-after: avoid; margin: 0 0 6px; padding: 4px 6px; border: 1px solid var(--border-strong); border-radius: 3px; font-size: 9.5pt; }
        .psg-h { font-weight: 700; font-size: 9pt; text-transform: uppercase; letter-spacing: .03em; margin-bottom: 2px; }
        .psg p { margin: 0 0 3px; }
        .q-line { display: flex; gap: 6px; }
        .q-n { font-weight: 700; min-width: 2.2em; }
        .q-body { flex: 1; min-width: 0; }
        .q-mk { font-size: 8.5pt; color: var(--text-secondary); white-space: nowrap; }
        .q-body p { margin: 0 0 3px; }
        .fig { margin: 3px 0; }
        .fig img, .opts img, .q-body img { max-width: 100%; max-height: 55mm; }
        .opts { list-style: none; margin: 3px 0 0; padding: 0; display: grid; gap: 1px 10px; }
        .opts.two { grid-template-columns: 1fr 1fr; }
        .opts li { display: flex; gap: 4px; align-items: baseline; }
        .opts b { font-weight: 600; }
        .room { break-inside: avoid; }
        .room-small { height: 14mm; }
        .room-large { height: 34mm; }
        .sec-mk { font-weight: 600; text-transform: none; letter-spacing: 0; font-size: 9pt; color: var(--text-secondary); margin-left: 6px; }
        .sec-note { font-size: 9.5pt; font-style: italic; margin: -3px 0 6px; color: var(--text-secondary); }
        .new-page { break-before: page; page-break-before: always; }
        .write { height: 32mm; border: 1px dashed var(--border-strong); border-radius: 3px; margin-top: 4px; }
        .num-ans { margin-top: 3px; font-size: 9.5pt; }
        .key { display: grid; grid-template-columns: repeat(auto-fill, minmax(34mm, 1fr)); gap: 2px 8px; font-size: 10pt; margin: 4px 0 10px; }
        .key div { border-bottom: 1px dotted var(--border); padding: 2px 0; }
        .sol { break-inside: avoid; margin: 0 0 9px; }
        .sol-a { font-size: 9.5pt; color: var(--text-secondary); }
        .foot { text-align: center; font-size: 8pt; color: var(--text-muted); margin-top: 10px; }
        .top .tag { font-size: 9.5pt; color: var(--text-secondary); margin-top: 1px; }
        .pfoot { text-align: center; font-weight: 600; margin-top: 10px; }
        body.pd-large { font-size: 12pt; }
        body.pd-one .cols { column-count: 1; column-rule: none; }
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
        .guide { width: 210mm; max-width: calc(100% - 24px); margin: 12px auto 0; padding: 10px 16px; background: var(--surface-raised);
                 border: 1px solid var(--border); border-radius: 8px; font-size: 10pt; }
        .guide summary { cursor: pointer; font-weight: 600; color: var(--accent); }
        .guide-cols { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 8px 18px; margin-top: 8px; }
        .guide ol { margin: 4px 0 0; padding-left: 18px; }
        .guide li { margin: 2px 0; }
        .guide-note { margin: 8px 0 2px; color: var(--text-muted); font-size: 9.5pt; }
        @media print { .guide { display: none; } }
        /* A teacher user's free trial: across every page, on screen and on paper (fixed repeats per printed page). */
        .trial-mark { position: fixed; inset: 0; z-index: 1; display: grid; place-items: center; pointer-events: none; overflow: hidden; }
        .trial-mark span { transform: rotate(-32deg); font-size: 44pt; font-weight: 800; letter-spacing: 0.04em; white-space: nowrap;
                           color: var(--text-muted); opacity: 0.16; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        /* A teacher user on the free plan (1.79.0): their details across the paper on screen; any print or PDF is the notice alone. */
        body.free-view { background: var(--surface-raised); }
        body.free-view .sheet { position: relative; overflow: hidden; margin: 0 auto; box-shadow: none; -webkit-user-select: none; user-select: none; }
        .fv-mark { position: absolute; inset: 0; z-index: 3; pointer-events: none; overflow: hidden; }
        .fv-mark div { position: absolute; left: -70%; top: -30%; width: 240%; transform: rotate(-24deg); transform-origin: center; }
        .fv-mark p { margin: 0 0 54px; white-space: nowrap; font-size: 12pt; font-weight: 700; letter-spacing: 0.03em; color: var(--text-muted); opacity: 0.22; }
        .nts { display: none; }
        @media print {
            body.free-view > *:not(.nts) { display: none !important; }
            body.free-view .nts { display: block; text-align: center; padding-top: 70mm; color: var(--text-primary); }
            .nts h1 { font-size: 46pt; margin: 0 0 8mm; letter-spacing: 0.06em; }
            .nts p { font-size: 13pt; margin: 0 0 4mm; }
        }
    </style>
</head>
<body<?= $bodyClass !== '' ? ' class="' . e($bodyClass) . '"' : '' ?><?= !empty($printFreeView) ? ' oncontextmenu="return false"' : '' ?>>
<?php if (!empty($printFreeView)):
    $fvLine = 'NOT TO BE SOLD · ' . $printFreeView['name'] . ' · ' . $printFreeView['email'] . ($printFreeView['phone'] !== '' ? ' · ' . $printFreeView['phone'] : '');
    $fvRows = max(14, 8 + 3 * array_sum(array_map(static fn($s) => count($s['rows'] ?? []), $L['sections'] ?? [])));
    $fvUrl = function_exists('public_url') ? public_url('tutor/products.php') : ''; ?>
    <div class="nts" role="note">
        <h1>NOT TO BE SOLD</h1>
        <p>This paper was made on a free account and cannot be printed or downloaded.</p>
        <p>Account: <?= e($printFreeView['name']) ?> · <?= e($printFreeView['email']) ?></p>
        <p>Buy a plan on <?= e(brand_name()) ?><?= $fvUrl !== '' ? ' (' . e($fvUrl) . ')' : '' ?> to download and print your papers.</p>
    </div>
<?php endif; ?>
<?php if (!empty($printTrialMark)): ?><div class="trial-mark" aria-hidden="true"><span><?= e((string)$printTrialMark) ?></span></div><?php endif; ?>
<?php if (empty($printFreeView)): ?>
<div class="bar">
    <?php
    // A teacher user's preview is not a download (tutor/paper_out.php records only one with
    // download=1), so its button opens the same page as a download, which prints by itself.
    $goDownload = !empty($printGuide) && empty($printDownload)
        ? $self . ($set === 'B' ? '&set=B' : '') . ($keyMode ? '&key=1' : '') . '&download=1' : ''; ?>
    <button type="button" class="go" data-download="<?= e($goDownload) ?>" onclick="if (this.dataset.download) { location.href = this.dataset.download; } else { window.print(); }"><?= !empty($printGuide) ? 'Download PDF / Print' : 'Print or save as PDF' ?></button>
    <a href="<?= e($self . ($keyMode ? '&key=1' : '')) ?>"<?= $set === 'A' ? ' aria-current="page"' : '' ?>>Set A</a>
    <a href="<?= e($self . '&set=B' . ($keyMode ? '&key=1' : '')) ?>"<?= $set === 'B' ? ' aria-current="page"' : '' ?>>Set B</a>
    <a href="<?= e($self . ($set === 'B' ? '&set=B' : '') . ($keyMode ? '' : '&key=1')) ?>"><?= $keyMode ? 'The paper' : 'Answer key' ?></a>
    <span class="hint">In the print window choose "Save as PDF" for a file.</span>
</div>
<?php endif; ?>
<?php if (!empty($printGuide)): /* A teacher user's guide to saving the PDF (1.78.0); open the first time, then folded. */ ?>
<details class="guide" id="pdf-guide">
    <summary>How to save this as a PDF</summary>
    <div class="guide-cols">
        <div><b>On a computer</b>
            <ol><li>Press <i>Download PDF / Print</i>; a print window opens.</li><li>Set <i>Destination</i> (or <i>Printer</i>) to <i>Save as PDF</i>.</li><li>Press <i>Save</i> and choose a folder. The file is named after the paper.</li></ol></div>
        <div><b>On an Android phone</b>
            <ol><li>Press <i>Download PDF / Print</i>.</li><li>At the top, choose <i>Save as PDF</i> in place of a printer.</li><li>Tap the round PDF button and then <i>Save</i>; it goes to Downloads.</li></ol></div>
        <div><b>On an iPhone or iPad</b>
            <ol><li>Press <i>Download PDF / Print</i>.</li><li>Tap the <i>Share</i> button at the top of the print screen.</li><li>Choose <i>Save to Files</i>, or send it straight on WhatsApp.</li></ol></div>
    </div>
    <p class="guide-note">To print on paper, choose your printer in the same window. Set B and the answer key save the same way.</p>
</details>
<?php endif; ?>

<div class="sheet tex">
    <?php if (!empty($printFreeView)): ?><div class="fv-mark" aria-hidden="true"><div><?php for ($i = 0; $i < $fvRows; $i++): ?><p><?= e($fvLine . '     ' . $fvLine) ?></p><?php endfor; ?></div></div><?php endif; ?>
    <div class="top">
        <?php if ($logo): ?><div><img src="<?= e($logo) ?>" alt=""></div><?php endif; ?>
        <div class="inst"><?= e($head) ?></div>
        <?php if ($design && $design['tagline'] !== ''): ?><div class="tag"><?= e($design['tagline']) ?></div><?php endif; ?>
        <div class="title"><?= e((string)$paper['title']) ?><?= $keyMode ? ' · Answer key' : '' ?></div>
        <div class="meta">
            <span><?= e(PrintPaper::KINDS[$paper['kind']] ?? '') ?> · Set <?= $set ?></span>
            <span><?= $L['count'] ?> question<?= $L['count'] === 1 ? '' : 's' ?><?= $paper['duration_min'] ? ' · Time: ' . (int)$paper['duration_min'] . ' min' : '' ?><?= $opt['date'] !== '' ? ' · Date: ' . e(date('j M Y', (int)strtotime($opt['date']))) : '' ?><?= $L['total'] > 0 ? ' · Maximum marks: ' . e(PrintPaper::num($L['total'])) : '' ?></span>
        </div>
    </div>

    <?php if (!$keyMode): ?>
        <div class="who"><span>Name:</span><span>Roll no.:</span><span>Batch:</span></div>
        <?php $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string)$paper['instructions']) ?: [])));
        if ($negLine !== '') {
            $lines[] = $negLine;
        }
        if ($lines): ?>
            <ol class="ins"><?php foreach ($lines as $l): ?><li><?= e($l) ?></li><?php endforeach; ?></ol>
        <?php endif; ?>

        <?php foreach ($L['sections'] as $si => $s):
            $so = $opt['sections'][$s['name']] ?? ['neg' => null, 'note' => ''];
            $mk = PrintPaper::markingLine($s['rows'], $so['neg']);
            $brk = $si > 0 && $opt['section_page'] ? ' new-page' : ''; ?>
            <?php if ($s['name'] !== ''): ?><div class="sec<?= $brk ?>"><?= e($s['name']) ?><?php if ($mk !== ''): ?><span class="sec-mk">(<?= e($mk) ?>)</span><?php endif; ?></div>
            <?php elseif ($brk !== '' || $mk !== ''): ?><div class="sec-note<?= $brk ?>"><?= e($mk) ?></div><?php endif; ?>
            <?php if ($so['note'] !== ''): ?><div class="sec-note"><?= e($so['note']) ?></div><?php endif; ?>
            <div class="cols">
                <?php foreach ($s['rows'] as $r):
                    $q = $r['q']; ?>
                    <?php if (!empty($r['passage'])): ?>
                        <div class="psg">
                            <div class="psg-h">Passage for question<?= $r['passage']['from'] === $r['passage']['to'] ? ' ' . $r['passage']['from'] : 's ' . $r['passage']['from'] . '–' . $r['passage']['to'] ?></div>
                            <?= rich((string)$r['passage']['content'], true) ?>
                            <?php if (!empty($r['passage']['image'])): ?><div class="fig"><img src="<?= e(image_url((string)$r['passage']['image'])) ?>" alt="Figure for the passage"></div><?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <div class="q">
                        <div class="q-line">
                            <span class="q-n"><?= $r['n'] ?>.</span>
                            <div class="q-body">
                                <?= rich((string)$q['question'], true) ?>
                                <?php if (!empty($q['image'])): ?><div class="fig"><img src="<?= e(image_url((string)$q['image'])) ?>" alt="Figure for question <?= $r['n'] ?>"></div><?php endif; ?>
                                <?php if ($r['order']): ?>
                                    <ul class="opts<?= $twoUp($q, $r['order']) ? ' two' : '' ?>">
                                        <?php foreach ($r['order'] as $pos => $o):
                                            $text = (string)($q['option' . $o] ?? '');
                                            $pic = (string)($q['option' . $o . '_image'] ?? ''); ?>
                                            <li><b>(<?= e(option_letter($pos + 1)) ?>)</b> <span><?= $text !== '' ? rich($text, true) : '' ?><?php if ($pic !== ''): ?><img src="<?= e(image_url($pic)) ?>" alt="Option <?= e(option_letter($pos + 1)) ?>"><?php endif; ?></span></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php elseif ($q['question_type'] === 'numerical'): ?>
                                    <div class="num-ans">Answer: ____________</div>
                                <?php elseif ($q['question_type'] === 'subjective'): ?>
                                    <div class="write" aria-hidden="true"></div>
                                <?php endif; ?>
                                <?php if ($opt['space'] !== 'none' && $q['question_type'] !== 'subjective'): ?><div class="room room-<?= e($opt['space']) ?>" aria-hidden="true"></div><?php endif; ?>
                            </div>
                            <?php if ($showMarks && $r['marks'] !== null): ?><span class="q-mk">[<?= e(PrintPaper::num($r['marks'])) ?>]</span><?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    <?php else: ?>
        <div class="sec" style="margin-top: 0;">Answer key · Set <?= $set ?></div>
        <div class="key"><?php foreach ($L['key'] as $n => $a): ?><div><b><?= (int)$n ?>.</b> <?= e($a) ?></div><?php endforeach; ?></div>
        <?php if ($opt['key'] === 'solutions'): ?>
        <div class="sec">Solutions</div>
        <div class="cols">
            <?php foreach ($L['sections'] as $s): foreach ($s['rows'] as $r):
                $q = $r['q'];
                $hasSol = trim((string)($q['solution'] ?? '')) !== '' || !empty($q['solution_image']); ?>
                <div class="sol">
                    <div class="q-line">
                        <span class="q-n"><?= $r['n'] ?>.</span>
                        <div class="q-body">
                            <div class="sol-a">Answer: <?= e($L['key'][$r['n']]) ?></div>
                            <?php if ($hasSol): ?>
                                <?= rich((string)$q['solution'], true) ?>
                                <?php if (!empty($q['solution_image'])): ?><div class="fig"><img src="<?= e(image_url((string)$q['solution_image'])) ?>" alt="Solution figure for question <?= $r['n'] ?>"></div><?php endif; ?>
                            <?php else: ?>
                                <div class="sol-a">No worked solution.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; endforeach; ?>
        </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($design && $design['footer'] !== ''): ?><div class="pfoot"><?= e($design['footer']) ?></div><?php endif; ?>
    <div class="foot"><?= e($head) ?> · Paper <?= $id ?> · Set <?= $set ?><?php if ($byTutor): ?> · Licensed to <?= e((string)$paper['owner_name']) ?> (<?= e((string)$paper['owner_email']) ?>) by <?= e(brand_name()) ?><?php endif; ?><?php if (!empty($printTrialMark)): ?> · Made on a free trial<?php endif; ?></div>
</div>

<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
    if (window.renderMathInElement) {
        renderMathInElement(document.querySelector('.tex'), { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}, {left: '\\[', right: '\\]', display: true}], throwOnError: false });
    }
</script>
<?php if (!empty($printGuide)): ?>
<script>
    (function () {
        // The guide opens the first time on this device, then stays folded.
        var g = document.getElementById('pdf-guide');
        try {
            if (g && !localStorage.getItem('pn-pdf-guide')) { g.open = true; localStorage.setItem('pn-pdf-guide', '1'); }
        } catch (e) { if (g) { g.open = true; } }
        <?php if (!empty($printDownload)): ?>
        // "Download PDF": once the maths, fonts and pictures are drawn, open the print window by itself.
        window.addEventListener('load', function () {
            var go = function () { setTimeout(function () { window.print(); }, 250); };
            if (document.fonts && document.fonts.ready) { document.fonts.ready.then(go); } else { go(); }
        });
        <?php endif; ?>
    })();
</script>
<?php endif; ?>
</body>
</html>
