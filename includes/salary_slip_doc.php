<?php
/**
 * A salary slip laid out to print on A4 (lib/Payroll.php, migration 077).
 * Shared by the admin's print page and each staff member's own; each has
 * checked who is asking first and set:
 *   $slip  the slip (Payroll::slip())
 *   $back  where "Back" goes
 * Always light, like every printed page.
 */
$logo = brand_logo_url();
$monthName = date('F Y', (int)strtotime($slip['month'] . '-01'));
$lines = [
    [Payroll::KINDS[$slip['kind']] . ($slip['kind'] === 'hourly' ? ': ' . rtrim(rtrim(number_format((float)$slip['units'], 2), '0'), '.') . ' hours at ' . Fees::money((int)$slip['rate_paise'])
        : ($slip['kind'] === 'per_class' ? ': ' . (int)$slip['units'] . ' classes at ' . Fees::money((int)$slip['rate_paise']) : '')), (int)$slip['base_paise'], 1],
    ['Allowances', (int)$slip['allowances_paise'], 1],
    ['Bonus', (int)$slip['bonus_paise'], 1],
    ['Deductions', (int)$slip['deductions_paise'], -1],
    ['Unpaid leave' . ((float)$slip['leave_days'] > 0 ? ' (' . rtrim(rtrim(number_format((float)$slip['leave_days'], 1), '0'), '.') . ' days)' : ''), (int)$slip['leave_paise'], -1],
    ['Advance recovered', (int)$slip['advance_paise'], -1],
];
?><!doctype html>
<html lang="en" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= e((string)$slip['display_name']) ?> · salary slip · <?= e($monthName) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(url('assets/css/tokens.css')) ?>">
    <style>
        @page { size: A4; margin: 14mm; }
        * { box-sizing: border-box; }
        html, body { margin: 0; background: var(--surface-sunken); color: var(--text-primary); }
        body { font: 10.5pt/1.5 "Segoe UI", Roboto, Arial, sans-serif; }
        .bar { position: sticky; top: 0; display: flex; gap: 8px; flex-wrap: wrap; align-items: center; justify-content: center;
               padding: 10px 16px; background: var(--surface-raised); border-bottom: 1px solid var(--border); }
        .bar a, .bar button { font: inherit; padding: 6px 12px; border: 1px solid var(--border-strong); border-radius: 6px; background: var(--surface-raised); color: var(--text-primary); text-decoration: none; cursor: pointer; }
        .bar .go { background: var(--accent); border-color: var(--accent); color: var(--text-on-accent); }
        .sheet { width: 210mm; max-width: 100%; margin: 16px auto; padding: 14mm; background: var(--surface-raised); box-shadow: var(--shadow-sm); }
        .top { display: flex; align-items: center; gap: 12px; border-bottom: 2px solid var(--text-primary); padding-bottom: 8px; }
        .top img { max-height: 16mm; max-width: 40mm; }
        .inst { font-size: 15pt; font-weight: 700; }
        .what { color: var(--text-secondary); }
        .who { display: grid; grid-template-columns: 1fr 1fr; gap: 4px 16px; margin: 12px 0; }
        .who span { color: var(--text-muted); }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid var(--border); }
        td.n { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        tr.total td { border-top: 2px solid var(--text-primary); border-bottom: 0; font-weight: 700; font-size: 12pt; }
        .words { margin-top: 6px; color: var(--text-secondary); }
        .foot { margin-top: 18px; color: var(--text-muted); font-size: 9pt; }
        @media (max-width: 640px) { .sheet { padding: 16px; } .who { grid-template-columns: 1fr; } }
        @media print { html, body { background: none; } .bar { display: none; } .sheet { width: auto; margin: 0; padding: 0; box-shadow: none; } }
    </style>
</head>
<body>
<div class="bar">
    <a href="<?= e($back) ?>">Back</a>
    <button type="button" class="go" onclick="window.print()">Print or save as PDF</button>
</div>
<div class="sheet">
    <div class="top">
        <?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php endif; ?>
        <div><div class="inst"><?= e(brand_name()) ?></div><div class="what">Salary slip · <?= e($monthName) ?></div></div>
    </div>
    <div class="who">
        <div><span>Name</span><br><b><?= e((string)$slip['display_name']) ?></b></div>
        <div><span>Month</span><br><b><?= e($monthName) ?></b></div>
        <div><span>Paid on</span><br><b><?= $slip['paid_on'] ? e(date('j M Y', (int)strtotime((string)$slip['paid_on']))) . ' · ' . e(Ledger::METHODS[$slip['paid_method']] ?? (string)$slip['paid_method']) : 'Not paid yet' ?></b></div>
        <div><span>Reference</span><br><b><?= e((string)($slip['paid_reference'] ?? '')) ?: '—' ?></b></div>
    </div>
    <table>
        <thead><tr><th>Item</th><th style="text-align: right;">Amount</th></tr></thead>
        <tbody>
        <?php foreach ($lines as [$label, $paise, $sign]): if ($paise === 0 && $label !== $lines[0][0]) continue; ?>
            <tr><td><?= e($label) ?></td><td class="n"><?= $sign < 0 ? '− ' : '' ?><?= e(Fees::money($paise)) ?></td></tr>
        <?php endforeach; ?>
        <tr class="total"><td>Net pay</td><td class="n"><?= e(Fees::money((int)$slip['net_paise'])) ?></td></tr>
        </tbody>
    </table>
    <div class="words"><?= e(Fees::words((int)$slip['net_paise'])) ?> only.</div>
    <?php if ($slip['note']): ?><p><?= e((string)$slip['note']) ?></p><?php endif; ?>
    <p class="foot">A slip from the institute's own records. Taxes and contributions (PF, ESI, TDS) are not worked out here.</p>
</div>
</body>
</html>
