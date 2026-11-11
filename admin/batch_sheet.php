<?php

/**
 * Batch result sheet: one mock paper's results for a batch, ranked, to
 * print, save as PDF from the browser, or download for Excel.
 *
 * Admin only. The sheet carries names and roll numbers but no phone
 * numbers or emails, because it is made to be handed to parents.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$tests = BatchSheet::tests();
$batches = Student::batchOptions();

$patternId = (int)($_GET['test'] ?? ($tests[0]['id'] ?? 0));
$batchRaw = (string)($_GET['batch'] ?? '');
$batchId = (int)$batchRaw > 0 && isset($batches[(int)$batchRaw]) ? (int)$batchRaw : null;
$which = ($_GET['count'] ?? '') === BatchSheet::BEST ? BatchSheet::BEST : BatchSheet::FIRST;

$sheet = $patternId > 0 ? BatchSheet::build($patternId, $batchId, $which) : null;
$batchLabel = $batchId !== null ? $batches[$batchId] : 'All batches';
$num = static fn($v): string => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');

// ---- download ------------------------------------------------------------
if ($sheet && $sheet['test'] && ($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="result-sheet-' . $patternId . '-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $head = ['Rank', 'Roll no.', 'Name', 'Batch', 'Score', 'Out of', 'Percent', 'Correct', 'Wrong', 'Blank'];
    foreach ($sheet['sections'] as $s) {
        $head[] = $s['name'];
    }
    $head[] = 'Time taken';
    fputcsv($out, $head);
    // A name opened in a spreadsheet must never run as a formula there.
    $safe = static fn($c) => is_string($c) && $c !== '' && in_array($c[0], ['=', '+', '-', '@'], true) && !is_numeric($c) ? "'" . $c : $c;
    foreach ($sheet['rows'] as $r) {
        $line = [$r['rank'], $r['roll_no'], $r['name'], $r['batch_name'], $num($r['score']), $num($r['max_score']), $r['pct'],
                 $r['correct_count'], $r['wrong_count'], $r['blank']];
        foreach ($sheet['sections'] as $s) {
            $line[] = $num($r['sections'][(int)$s['id']] ?? 0);
        }
        $line[] = $r['seconds'] !== null ? fmt_duration((int)$r['seconds']) : '';
        fputcsv($out, array_map($safe, $line));
    }
    foreach ($sheet['absent'] as $a) {
        fputcsv($out, array_map($safe, ['Absent', $a['roll_no'], $a['name'], $a['batch_name']]));
    }
    fclose($out);
    exit;
}

$qs = array_filter(['test' => $patternId ?: null, 'batch' => $batchId, 'count' => $which === BatchSheet::BEST ? $which : null]);

$pageTitle = 'Result sheet';
$area      = AREA_ADMIN;
$navKey    = 'batch-sheet';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel no-print">
    <div class="panel-body">
        <?php if (!$tests): ?>
            <p class="hint" style="margin: 0;">No mock paper has been sat by a student with an account yet. Sheets are made from those sittings.</p>
        <?php else: ?>
            <form method="get" action="batch_sheet.php" class="filter-bar">
                <div class="form-group">
                    <label class="form-label" for="s-test">Mock paper</label>
                    <select id="s-test" name="test" class="form-control">
                        <?php foreach ($tests as $tst): ?>
                            <option value="<?= (int)$tst['id'] ?>" <?= (int)$tst['id'] === $patternId ? 'selected' : '' ?>>
                                <?= e($tst['name']) ?> (<?= (int)$tst['sittings'] ?> sitting<?= (int)$tst['sittings'] === 1 ? '' : 's' ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="s-batch">Batch</label>
                    <select id="s-batch" name="batch" class="form-control">
                        <option value="">All batches</option>
                        <?php foreach ($batches as $bid => $bname): ?>
                            <option value="<?= (int)$bid ?>" <?= $batchId === $bid ? 'selected' : '' ?>><?= e($bname) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="s-count">A student who sat it twice</label>
                    <select id="s-count" name="count" class="form-control">
                        <option value="first">Their first sitting</option>
                        <option value="best" <?= $which === BatchSheet::BEST ? 'selected' : '' ?>>Their best sitting</option>
                    </select>
                </div>
                <div class="filter-actions">
                    <button type="submit" class="btn btn-primary">Show</button>
                    <?php if ($sheet && $sheet['rows']): ?>
                        <button type="button" class="btn" onclick="window.print()">Print or save as PDF</button>
                        <a class="btn" href="batch_sheet.php?<?= e(http_build_query($qs + ['export' => 'csv'])) ?>">Download as CSV</a>
                    <?php endif; ?>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($sheet && $sheet['test']): $sum = $sheet['summary']; ?>
    <div class="panel result-sheet">
        <div class="panel-body">
            <div class="sheet-head">
                <div>
                    <div class="sheet-brand"><?= e(brand_name()) ?></div>
                    <h2 class="sheet-title"><?= e($sheet['test']['name']) ?></h2>
                    <div class="hint">
                        <?= e($batchLabel) ?>
                        <?php if ($sum['first_at']): ?>
                            · sat <?= e(date('j M Y', strtotime((string)$sum['first_at']))) ?><?= date('Y-m-d', strtotime((string)$sum['first_at'])) !== date('Y-m-d', strtotime((string)$sum['last_at'])) ? ' to ' . e(date('j M Y', strtotime((string)$sum['last_at']))) : '' ?>
                        <?php endif; ?>
                        · <?= $which === BatchSheet::BEST ? 'best sitting of each student' : 'first sitting of each student' ?>
                    </div>
                </div>
                <dl class="sheet-stats">
                    <div><dt>Sat the paper</dt><dd><?= (int)$sum['sat'] ?><?= $sum['of'] > $sum['sat'] ? ' of ' . (int)$sum['of'] : '' ?></dd></div>
                    <div><dt>Average</dt><dd><?= $sum['avg_pct'] !== null ? e($num($sum['avg_pct'])) . '%' : '—' ?></dd></div>
                    <div><dt>Highest</dt><dd><?= $sum['top_pct'] !== null ? e($num($sum['top_pct'])) . '%' : '—' ?></dd></div>
                </dl>
            </div>
        </div>

        <?php if (!$sheet['rows']): ?>
            <div class="panel-body"><p class="hint">Nobody in <?= e($batchLabel) ?> has sat this paper yet.</p></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table sheet-table">
                    <thead>
                        <tr>
                            <th class="num">Rank</th>
                            <th>Roll no.</th>
                            <th>Name</th>
                            <?php if ($batchId === null): ?><th>Batch</th><?php endif; ?>
                            <th class="num">Score</th>
                            <th class="num">%</th>
                            <th class="num" title="Correct / wrong / left blank">✓ / ✗ / –</th>
                            <?php foreach ($sheet['sections'] as $s): ?>
                                <th class="num"><?= e($s['name']) ?></th>
                            <?php endforeach; ?>
                            <th class="num">Time</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sheet['rows'] as $r): ?>
                            <tr>
                                <td class="num-strong"><?= (int)$r['rank'] ?></td>
                                <td><?= e($r['roll_no']) ?></td>
                                <td class="cell-main"><?= e($r['name']) ?></td>
                                <?php if ($batchId === null): ?><td><?= e($r['batch_name'] ?: '—') ?></td><?php endif; ?>
                                <td class="num"><strong><?= e($num($r['score'])) ?></strong> / <?= e($num($r['max_score'])) ?></td>
                                <td class="num"><?= $r['pct'] !== null ? e($num($r['pct'])) : '—' ?></td>
                                <td class="num"><?= (int)$r['correct_count'] ?> / <?= (int)$r['wrong_count'] ?> / <?= (int)$r['blank'] ?></td>
                                <?php foreach ($sheet['sections'] as $s): ?>
                                    <td class="num"><?= e($num($r['sections'][(int)$s['id']] ?? 0)) ?></td>
                                <?php endforeach; ?>
                                <td class="num"><?= $r['seconds'] !== null ? e(fmt_duration((int)$r['seconds'])) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <?php if ($sheet['absent']): ?>
            <div class="panel-body">
                <h3 class="sheet-sub">Did not sit (<?= count($sheet['absent']) ?>)</h3>
                <p class="sheet-absent">
                    <?php foreach ($sheet['absent'] as $i => $a): ?>
                        <?= $i ? ' · ' : '' ?><?= e($a['roll_no']) ?> <?= e($a['name']) ?><?= $batchId === null && $a['batch_name'] ? ' (' . e($a['batch_name']) . ')' : '' ?>
                    <?php endforeach; ?>
                </p>
            </div>
        <?php endif; ?>

        <div class="panel-body sheet-foot hint">
            Equal scores share a rank. Made on <?= e(date('j M Y, g:i a')) ?>.
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
