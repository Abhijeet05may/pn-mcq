<?php
/**
 * Report cards laid out to print, one A4 page each (lib/ReportCard.php,
 * migration 060). Shared by the staff, student and parent print pages; each
 * has checked who is asking first and set:
 *   $term   the term (ReportCard::find())
 *   $cards  the cards to print (ReportCard::cards() values)
 *   $back   where "Back" goes
 * A remark is printed without its writer's name, as students see teachers'
 * words everywhere else.
 */
$logo = brand_logo_url();
$draft = $term['published_at'] === null;
$issued = $draft ? null : date('j F Y', (int)strtotime((string)$term['published_at']));
$kinds = ['class' => 'Class test', 'paper' => 'On paper'];
?><!doctype html>
<html lang="en" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= e(count($cards) === 1 ? (string)reset($cards)['student']['name'] . ' · ' : '') ?><?= e((string)$term['title']) ?> · report card</title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(url('assets/css/tokens.css')) ?>">
    <style>
        @page { size: A4; margin: 12mm; }
        * { box-sizing: border-box; }
        html, body { margin: 0; background: var(--surface-sunken); color: var(--text-primary); }
        body { font: 10.5pt/1.45 "Segoe UI", Roboto, Arial, sans-serif; }
        .bar { position: sticky; top: 0; z-index: 2; display: flex; gap: 8px; flex-wrap: wrap; align-items: center; justify-content: center;
               padding: 10px 16px; background: var(--surface-raised); border-bottom: 1px solid var(--border); }
        .bar a, .bar button { font: inherit; padding: 6px 12px; border: 1px solid var(--border-strong); border-radius: 6px; background: var(--surface-raised); color: var(--text-primary); text-decoration: none; cursor: pointer; }
        .bar .go { background: var(--accent); border-color: var(--accent); color: var(--text-on-accent); }
        .bar .hint { color: var(--text-muted); font-size: 9.5pt; }
        .card { width: 210mm; max-width: 100%; margin: 16px auto; padding: 12mm; background: var(--surface-raised); box-shadow: var(--shadow-sm); break-after: page; page-break-after: always; }
        .card:last-child { break-after: auto; page-break-after: auto; }
        .top { display: flex; align-items: center; gap: 12px; border-bottom: 2px solid var(--text-primary); padding-bottom: 8px; }
        .top img { max-height: 16mm; max-width: 40mm; }
        .top .inst { font-size: 15pt; font-weight: 700; }
        .top .what { font-size: 11pt; color: var(--text-secondary); }
        .top .draft { margin-left: auto; font-weight: 700; color: var(--state-warning); border: 1px solid currentColor; border-radius: 4px; padding: 2px 8px; font-size: 9pt; }
        .who { display: grid; grid-template-columns: 1fr 1fr; gap: 4px 16px; margin: 10px 0; font-size: 10pt; }
        .who b { font-weight: 600; }
        .tiles { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; margin: 10px 0 12px; }
        .tile { border: 1px solid var(--border-strong); border-radius: 6px; padding: 6px 8px; text-align: center; }
        .tile .v { font-size: 15pt; font-weight: 700; }
        .grade { display: inline-block; margin-left: 4px; padding: 0 6px; border: 1px solid var(--border-strong); border-radius: 4px; font-size: 12pt; }
        .tile .l { font-size: 8.5pt; color: var(--text-secondary); }
        h2 { font-size: 10.5pt; text-transform: uppercase; letter-spacing: .04em; margin: 12px 0 4px; }
        table { width: 100%; border-collapse: collapse; font-size: 9.5pt; }
        th, td { border: 1px solid var(--border-strong); padding: 3px 6px; text-align: left; }
        th { background: var(--surface-sunken); font-weight: 600; }
        td.n, th.n { text-align: right; white-space: nowrap; }
        .muted { color: var(--text-muted); }
        .remark { border: 1px solid var(--border-strong); border-radius: 6px; padding: 8px 10px; min-height: 18mm; white-space: pre-wrap; }
        .note { font-size: 9.5pt; margin-top: 8px; }
        .signs { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16mm; margin-top: 18mm; font-size: 9pt; text-align: center; }
        .signs span { border-top: 1px solid var(--text-primary); padding-top: 3px; }
        .foot { margin-top: 8px; font-size: 8pt; color: var(--text-muted); text-align: center; }
        @media screen and (max-width: 760px) {
            .card { margin: 0 0 12px; padding: 14px 12px; box-shadow: none; }
            .tiles { grid-template-columns: repeat(2, 1fr); }
            .who { grid-template-columns: 1fr; }
            .table-wrap { overflow-x: auto; }
        }
        @media print {
            html, body { background: none; }
            .bar { display: none; }
            .card { width: auto; margin: 0; padding: 0; box-shadow: none; }
        }
    </style>
</head>
<body>
<div class="bar">
    <a href="<?= e($back) ?>">Back</a>
    <button type="button" class="go" onclick="window.print()">Print or save as PDF</button>
    <span class="hint"><?= count($cards) ?> card<?= count($cards) === 1 ? '' : 's' ?>, one a page.</span>
</div>

<?php foreach ($cards as $c):
    $s = $c['student']; ?>
    <section class="card">
        <div class="top">
            <?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php endif; ?>
            <div>
                <div class="inst"><?= e(brand_name()) ?></div>
                <div class="what">Report card · <?= e((string)$term['title']) ?></div>
            </div>
            <?php if ($draft): ?><span class="draft">Draft: not published</span><?php endif; ?>
        </div>

        <div class="who">
            <div><b>Student:</b> <?= e((string)$s['name']) ?></div>
            <div><b>Roll no.:</b> <?= e((string)$s['roll_no']) ?></div>
            <div><b>Batch:</b> <?= e((string)$term['batch_name']) ?><?= $term['session_label'] ? ' (' . e((string)$term['session_label']) . ')' : '' ?></div>
            <div><b>Term:</b> <?= e(date('j M Y', (int)strtotime((string)$term['starts_on']))) ?> to <?= e(date('j M Y', (int)strtotime((string)$term['ends_on']))) ?></div>
        </div>

        <div class="tiles">
            <div class="tile"><div class="v"><?= $c['overall']['pct'] !== null ? e(ReportCard::num($c['overall']['pct'])) . '%' : '—' ?><?= !empty($c['overall']['grade']) ? ' <span class="grade">' . e((string)$c['overall']['grade']) . '</span>' : '' ?></div><div class="l">Marks in the term<?= !empty($c['overall']['grade']) ? ' · grade' : '' ?></div></div>
            <div class="tile"><div class="v"><?= $c['rank'] !== null ? (int)$c['rank'] . '<span class="muted" style="font-size: 10pt;"> / ' . (int)$c['ranked'] . '</span>' : '—' ?></div><div class="l">Rank in the batch</div></div>
            <div class="tile"><div class="v"><?= $c['attendance']['pct'] !== null ? (int)$c['attendance']['pct'] . '%' : '—' ?></div><div class="l">Attendance<?= $c['attendance']['marked'] > 0 ? ' · ' . (int)$c['attendance']['attended'] . ' of ' . (int)$c['attendance']['marked'] : '' ?></div></div>
            <div class="tile"><div class="v"><?= (int)$c['homework']['handed'] ?><span class="muted" style="font-size: 10pt;"> / <?= (int)$c['homework']['set'] ?></span></div><div class="l">Homework handed in</div></div>
        </div>

        <?php if ($c['subjects']): ?>
            <h2>By subject</h2>
            <table>
                <?php $graded = ReportCard::gradeBands() !== []; ?>
                <thead><tr><th>Subject</th><th class="n">Tests</th><th class="n">Marks</th><th class="n">Out of</th><th class="n">Share</th><?php if ($graded): ?><th class="n">Grade</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($c['subjects'] as $name => $sj): ?>
                    <tr><td><?= e((string)$name) ?></td><td class="n"><?= (int)$sj['tests'] ?></td><td class="n"><?= e(ReportCard::num($sj['marks'])) ?></td><td class="n"><?= e(ReportCard::num($sj['out_of'])) ?></td><td class="n"><?= e(ReportCard::num($sj['pct'])) ?>%</td><?php if ($graded): ?><td class="n"><?= e((string)($sj['grade'] ?? '')) ?></td><?php endif; ?></tr>
                <?php endforeach; ?>
                <tr><td><b>All subjects</b></td><td class="n"><?= array_sum(array_column($c['subjects'], 'tests')) ?></td><td class="n"><b><?= e(ReportCard::num($c['overall']['marks'])) ?></b></td><td class="n"><?= e(ReportCard::num($c['overall']['out_of'])) ?></td><td class="n"><b><?= e(ReportCard::num((float)$c['overall']['pct'])) ?>%</b></td><?php if ($graded): ?><td class="n"><b><?= e((string)($c['overall']['grade'] ?? '')) ?></b></td><?php endif; ?></tr>
                </tbody>
            </table>
        <?php endif; ?>

        <h2>Tests</h2>
        <?php if (!$c['tests']): ?>
            <p class="muted">No test with published results in these days.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Date</th><th>Test</th><th>Subject</th><th>Kind</th><th class="n">Marks</th><th class="n">Share</th></tr></thead>
                    <tbody>
                    <?php foreach ($c['tests'] as $t): ?>
                        <tr>
                            <td><?= e(date('j M', (int)strtotime((string)$t['day']))) ?></td>
                            <td><?= e((string)$t['title']) ?></td>
                            <td><?= e((string)$t['subject']) ?></td>
                            <td><?= e($kinds[$t['kind']]) ?></td>
                            <td class="n"><?= $t['state'] === 'sat' ? e(ReportCard::num((float)$t['marks'])) . ($t['out_of'] !== null ? ' / ' . e(ReportCard::num((float)$t['out_of'])) : '') : '<span class="muted">' . ($t['state'] === 'absent' ? 'Absent' : 'Not sat') . '</span>' ?></td>
                            <td class="n"><?= $t['pct'] !== null ? e(ReportCard::num($t['pct'])) . '%' : '—' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="muted" style="font-size: 8.5pt; margin: 3px 0 0;">The share counts the tests sat; an absence or a test not sat is not counted.<?= ($gradeScale = ReportCard::gradeBands()) ? ' Grades: ' . e(ReportCard::bandsWords($gradeScale)) . '.' : '' ?></p>
        <?php endif; ?>

        <h2>Teacher's remark</h2>
        <div class="remark"><?= $c['remark'] !== null ? e((string)$c['remark']) : '<span class="muted">—</span>' ?></div>
        <?php if ($term['note']): ?><p class="note"><?= e((string)$term['note']) ?></p><?php endif; ?>

        <div class="signs"><span>Class teacher</span><span>Head of the institute</span><span>Parent or guardian</span></div>
        <div class="foot"><?= e(brand_name()) ?> · <?= $issued ? 'Issued ' . e($issued) : 'Draft' ?> · A computer-made report card.</div>
    </section>
<?php endforeach; ?>
</body>
</html>
