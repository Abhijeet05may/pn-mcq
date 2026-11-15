<?php

/**
 * Revenue (super admin): who paid, how much, and which plan sells most,
 * for a period. Every figure comes from lib/Revenue.php, which reads only.
 * Test-mode payments are left out unless "Include test payments" is on;
 * plans given by redeem code or by staff are not income.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

$valid = static fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
$today = date('Y-m-d');
$from = (string)($_GET['from'] ?? '');
$to   = (string)($_GET['to'] ?? '');
$from = $valid($from) ? $from : date('Y-m-01');
$to   = $valid($to) ? $to : $today;
if ($from > $to) {
    [$from, $to] = [$to, $from];
}
$withTest = ($_GET['test'] ?? '') === '1';
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
$page = max(1, (int)($_GET['page'] ?? 1));

$sum = Revenue::summary($from, $to, $withTest);
$plans = Revenue::byPlan($from, $to, $withTest);
$best = $plans[0] ?? null;
$list = Revenue::payments($from, $to, $withTest, $q, $page);
$money = static fn(int $p): string => Plans::money($p);

// Days for two months, weeks for a year, months beyond.
$spanDays = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
$unit = $spanDays <= 62 ? 'day' : ($spanDays <= 400 ? 'week' : 'month');
$bucketOf = static fn(string $day): string => match ($unit) {
    'day'   => date('Y-m-d', strtotime($day)),
    'week'  => date('Y-m-d', strtotime('monday this week', strtotime($day))),
    default => date('Y-m-01', strtotime($day)),
};
$series = [];
for ($t = strtotime($bucketOf($from)), $end = strtotime($to); $t <= $end; $t = strtotime($unit === 'day' ? '+1 day' : ($unit === 'week' ? '+1 week' : '+1 month'), $t)) {
    $series[date('Y-m-d', $t)] = ['income' => 0, 'sales' => 0, 'users' => 0];
}
foreach (Revenue::daily($from, $to, $withTest) as $d => $v) {
    $k = $bucketOf($d);
    if (isset($series[$k])) {
        foreach ($v as $f => $n) {
            $series[$k][$f] += $n;
        }
    }
}
$points = [];
foreach ($series as $k => $v) {
    $ts = strtotime($k);
    $points[] = $v + [
        'short' => $unit === 'month' ? date('M Y', $ts) : date('j M', $ts),
        'long'  => match ($unit) { 'day' => date('D j M Y', $ts), 'week' => 'Week of ' . date('j M Y', $ts), default => date('F Y', $ts) },
    ];
}
$labelEvery = max(1, (int)ceil(count($points) / 7));
$unitWord = $unit;

/** A round top for an axis: 1, 2 or 5 times a power of ten. */
$niceMax = static function (float $v): float {
    if ($v <= 0) {
        return 1;
    }
    $p = 10 ** floor(log10($v));
    foreach ([1, 2, 5, 10] as $m) {
        if ($v <= $m * $p) {
            return $m * $p;
        }
    }
    return 10 * $p;
};
/** "₹1.2K", "₹35K", "₹2.4L": short rupees for an axis. */
$short = static function (float $rupees): string {
    if ($rupees >= 100000) {
        return '₹' . rtrim(rtrim(number_format($rupees / 100000, 1), '0'), '.') . 'L';
    }
    if ($rupees >= 1000) {
        return '₹' . rtrim(rtrim(number_format($rupees / 1000, 1), '0'), '.') . 'K';
    }
    return '₹' . number_format($rupees);
};

$first = Revenue::firstDay();
$presets = [
    'This month'   => date('Y-m-01'),
    'Last 30 days' => date('Y-m-d', strtotime('-29 days')),
    'Last 90 days' => date('Y-m-d', strtotime('-89 days')),
    'This year'    => date('Y-01-01'),
    'All time'     => min($first, date('Y-m-01')),
];
$keep = array_filter(['test' => $withTest ? '1' : null]);
$base = ['from' => $from, 'to' => $to] + $keep;
$avg = $sum['payers'] > 0 ? (int)round($sum['income'] / $sum['payers']) : 0;
$discount = max(0, $sum['list'] - $sum['income']);
$conversion = $sum['new_users'] > 0 ? $sum['new_payers'] / $sum['new_users'] * 100 : null;
$freeTotal = $sum['free_redeem'] + $sum['free_staff'];
$incomeAll = array_sum(array_column($plans, 'income'));

$pageTitle = 'Revenue';
$area      = AREA_SUPER;
$navKey    = 'super-revenue';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/charts.css')) ?>">
<script>
document.documentElement.classList.add('rc-js');
setTimeout(function () { document.querySelectorAll('.rc-anim').forEach(function (c) { c.classList.add('is-in'); }); }, 4000);
</script>
<style>
    .rv-tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: var(--space-4); margin-bottom: var(--space-4); }
    .rv-tile { position: relative; padding: var(--space-4) var(--space-5); background: var(--surface-raised); border: 1px solid var(--border); border-radius: var(--radius-lg); box-shadow: var(--shadow-sm); overflow: hidden; }
    .rv-tile .lbl { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--text-muted); }
    .rv-tile .lbl svg { width: 16px; height: 16px; color: var(--accent); }
    .rv-tile .val { font-size: 30px; font-weight: 600; color: var(--text-primary); line-height: 1.2; margin-top: 6px; overflow-wrap: anywhere; }
    .rv-tile .sub { font-size: 12px; color: var(--text-muted); margin-top: 4px; }
    .rv-tile.is-main { border-color: var(--accent); }
    .rv-tile.is-main::after { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 3px; background: var(--accent); }
    .rv-tile.is-best .val { font-size: 22px; }
    .rv-crown { display: inline-block; padding: 1px 8px; border-radius: var(--radius-pill); background: var(--accent-soft); color: var(--accent); font-size: 11px; font-weight: 700; letter-spacing: .03em; }
    .rv-small { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: var(--space-3); margin-bottom: var(--space-4); }
    .rv-small div { padding: var(--space-3) var(--space-4); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); }
    .rv-small b { display: block; font-size: 18px; color: var(--text-primary); font-weight: 600; }
    .rv-small span { font-size: 12px; color: var(--text-muted); }
    .rv-test { display: inline-flex; align-items: center; gap: 8px; font-size: 13px; color: var(--text-secondary); margin: 0 0 6px; font-weight: 400; cursor: pointer; }
    .rv-note { margin: 0 0 var(--space-4); padding: var(--space-2) var(--space-3); border-radius: var(--radius); background: var(--state-warning-soft); color: var(--state-warning); font-size: 13px; }
    .rv-best { display: inline-block; margin-left: 6px; }
    .rv-pay td { vertical-align: middle; }
    .rv-who b { display: block; color: var(--text-primary); font-weight: 600; }
    .rv-who span { font-size: 12px; color: var(--text-muted); }
    .rv-off { font-size: 12px; color: var(--text-muted); }
    .rv-off s { color: var(--text-faint); }
    .rv-search { display: flex; gap: var(--space-2); align-items: center; flex-wrap: wrap; }
    .rv-search .form-control { width: auto; min-width: 220px; }
</style>

<div class="panel">
    <div class="rp-filters">
        <div class="rp-presets" aria-label="Period">
            <?php $marked = false; foreach ($presets as $label => $start): $on = !$marked && $from === $start && $to === $today; $marked = $marked || $on; ?>
                <a class="rp-preset<?= $on ? ' is-on' : '' ?>" href="revenue.php?<?= e(http_build_query(['from' => $start, 'to' => $today] + $keep)) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
        <form method="get" action="revenue.php" class="rp-form">
            <div class="form-group">
                <label class="form-label" for="rv-from">From</label>
                <input type="date" id="rv-from" name="from" class="form-control" value="<?= e($from) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="rv-to">To</label>
                <input type="date" id="rv-to" name="to" class="form-control" value="<?= e($to) ?>">
            </div>
            <label class="rv-test"><input type="checkbox" name="test" value="1"<?= $withTest ? ' checked' : '' ?>> Include test payments</label>
            <button type="submit" class="btn btn-primary">Show</button>
            <span class="grow"></span>
            <a class="btn" href="<?= e(url('admin/payments.php')) ?>">All payments</a>
            <a class="btn" href="<?= e(url('admin/plans.php')) ?>">Plans</a>
        </form>
    </div>
</div>

<?php if ($withTest): ?>
    <p class="rv-note">Test payments are included: they are not real money. Switch "Include test payments" off for true income.</p>
<?php endif; ?>

<p class="rp-lede"><?= e(date('j M Y', strtotime($from))) ?> to <?= e(date('j M Y', strtotime($to))) ?>:
    <b><?= $money($sum['income']) ?></b> from <b><?= number_format($sum['payers']) ?></b> paying <?= $sum['payers'] === 1 ? 'user' : 'users' ?><?= $sum['sales'] !== $sum['payers'] ? ' (' . number_format($sum['sales']) . ' purchases)' : '' ?>.</p>

<div class="rv-tiles">
    <div class="rv-tile is-main">
        <div class="lbl"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-7 7-7s7 3 7 7M17 11l2 2 4-4"/></svg>Paying users</div>
        <div class="val" data-count="<?= $sum['payers'] ?>"><?= number_format($sum['payers']) ?></div>
        <div class="sub">Accounts that paid for a plan in this period</div>
    </div>
    <div class="rv-tile is-main">
        <div class="lbl"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 4h12M6 9h12M14 20 6 9h3a5 5 0 0 0 0-10"/></svg>Total income</div>
        <div class="val" data-count="<?= number_format($sum['income'] / 100, 2, '.', '') ?>" data-dec="<?= $sum['income'] % 100 === 0 ? 0 : 2 ?>" data-prefix="₹"><?= $money($sum['income']) ?></div>
        <div class="sub"><?= number_format($sum['sales']) ?> paid <?= $sum['sales'] === 1 ? 'purchase' : 'purchases' ?><?= $sum['refunds'] ? ' · ' . $money($sum['refunded']) . ' refunded, not counted' : '' ?></div>
    </div>
    <div class="rv-tile is-best">
        <div class="lbl"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7l4 4 5-7 5 7 4-4-2 12H5z"/></svg>Best-selling plan</div>
        <?php if ($best): ?>
            <div class="val"><?= e((string)$best['name']) ?></div>
            <div class="sub">Sold <?= number_format((int)$best['sales']) ?> <?= (int)$best['sales'] === 1 ? 'time' : 'times' ?> · <?= $money((int)$best['income']) ?><?= $incomeAll > 0 ? ' · ' . number_format((int)$best['income'] / $incomeAll * 100, 0) . '% of income' : '' ?></div>
        <?php else: ?>
            <div class="val" style="color: var(--text-muted);">None sold yet</div>
            <div class="sub">No paid plan in this period</div>
        <?php endif; ?>
    </div>
    <div class="rv-tile">
        <div class="lbl"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-7 7-7s7 3 7 7M19 8v6M16 11h6"/></svg>New users</div>
        <div class="val" data-count="<?= $sum['new_users'] ?>"><?= number_format($sum['new_users']) ?></div>
        <div class="sub">Accounts made by sign-up or Google</div>
    </div>
</div>

<div class="rv-small">
    <div><b><?= $money($avg) ?></b><span>Average per paying user</span></div>
    <div><b><?= $conversion === null ? '—' : number_format($conversion, 1) . '%' ?></b><span><?= number_format($sum['new_payers']) ?> of the new users paid</span></div>
    <div><b><?= $money($discount) ?></b><span>Given off with offer codes and sales</span></div>
    <div><b><?= number_format($freeTotal) ?></b><span>Plans given free (<?= number_format($sum['free_redeem']) ?> by redeem code, <?= number_format($sum['free_staff']) ?> by staff)</span></div>
    <?php if ($sum['refunds']): ?><div><b><?= $money($sum['refunded']) ?></b><span><?= number_format($sum['refunds']) ?> refunded <?= $sum['refunds'] === 1 ? 'payment' : 'payments' ?></span></div><?php endif; ?>
</div>

<?php
$maxIncome = max(array_column($points, 'income') ?: [0]);
$topI = $niceMax($maxIncome / 100);
$peakI = $maxIncome > 0 ? array_search($maxIncome, array_column($points, 'income'), true) : null;
$maxUsers = max(array_column($points, 'users') ?: [0]);
$topU = $niceMax((float)$maxUsers);
$peakU = $maxUsers > 0 ? array_search($maxUsers, array_column($points, 'users'), true) : null;
?>
<div class="rp-row">
    <div class="panel rc-anim">
        <div class="rp-chart-head"><div><h3>Income each <?= e($unitWord) ?></h3><p><?= $peakI !== null ? 'Best: ' . e($points[$peakI]['long']) . ', ' . $money($maxIncome) : 'No income in this period' ?></p></div></div>
        <div class="rp-chart-body">
            <div class="rc-plot">
                <div class="rc-grid" aria-hidden="true"><?php foreach ([0, $topI / 2, $topI] as $tk): ?><span style="bottom: <?= $tk / $topI * 100 ?>%;"><em><?= e($short($tk)) ?></em></span><?php endforeach; ?></div>
                <div class="rc-cols" role="list" aria-label="Income each <?= e($unitWord) ?>">
                    <?php foreach ($points as $i => $pt): $h = $pt['income'] / 100 / $topI * 100; ?>
                        <div class="rc-col" role="listitem" tabindex="0" style="--i: <?= $i ?>;" data-v="<?= e($money($pt['income'])) ?>" data-l="<?= e($pt['long'] . ' · ' . $pt['sales'] . ($pt['sales'] === 1 ? ' purchase' : ' purchases')) ?>" aria-label="<?= e($pt['long'] . ': ' . $money($pt['income'])) ?>">
                            <i class="<?= $pt['income'] === 0 ? 'is-zero' : '' ?>" style="height: <?= $h ?>%;"></i>
                            <?php if ($i === $peakI): ?><span class="rc-cap" style="bottom: calc(<?= $h ?>% + 4px);"><?= e($money($maxIncome)) ?></span><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="rc-x" aria-hidden="true"><?php foreach ($points as $i => $pt): if ($i % $labelEvery !== 0) continue; ?><span style="left: <?= ($i + .5) / count($points) * 100 ?>%;"><?= e($pt['short']) ?></span><?php endforeach; ?></div>
        </div>
        <details class="rp-table-toggle"><summary>Show as a table</summary>
            <div class="table-wrap"><table class="table"><thead><tr><th><?= e(ucfirst($unitWord)) ?></th><th class="num">Purchases</th><th class="num">Income</th><th class="num">New users</th></tr></thead><tbody>
                <?php foreach ($points as $pt): ?><tr><td><?= e($pt['long']) ?></td><td class="num"><?= number_format($pt['sales']) ?></td><td class="num"><?= e($money($pt['income'])) ?></td><td class="num"><?= number_format($pt['users']) ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
        </details>
    </div>

    <div class="panel rc-anim">
        <div class="rp-chart-head"><div><h3>New users each <?= e($unitWord) ?></h3><p><?= number_format($sum['new_users']) ?> in all<?= $peakU !== null ? ' · most on ' . e($points[$peakU]['long']) : '' ?></p></div></div>
        <div class="rp-chart-body">
            <div class="rc-plot">
                <div class="rc-grid" aria-hidden="true"><?php foreach (fmod($topU, 2) == 0 ? [0, $topU / 2, $topU] : [0, $topU] as $tk): ?><span style="bottom: <?= $tk / $topU * 100 ?>%;"><em><?= e(number_format($tk, $tk == (int)$tk ? 0 : 1)) ?></em></span><?php endforeach; ?></div>
                <div class="rc-cols" role="list" aria-label="New users each <?= e($unitWord) ?>">
                    <?php foreach ($points as $i => $pt): $h = $pt['users'] / $topU * 100; ?>
                        <div class="rc-col" role="listitem" tabindex="0" style="--i: <?= $i ?>;" data-v="<?= e(number_format($pt['users']) . ($pt['users'] === 1 ? ' new user' : ' new users')) ?>" data-l="<?= e($pt['long']) ?>" aria-label="<?= e($pt['long'] . ': ' . $pt['users'] . ' new users') ?>">
                            <i class="<?= $pt['users'] === 0 ? 'is-zero' : '' ?>" style="height: <?= $h ?>%;"></i>
                            <?php if ($i === $peakU): ?><span class="rc-cap" style="bottom: calc(<?= $h ?>% + 4px);"><?= number_format($maxUsers) ?></span><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="rc-x" aria-hidden="true"><?php foreach ($points as $i => $pt): if ($i % ($labelEvery * 2) !== 0) continue; ?><span style="left: <?= ($i + .5) / count($points) * 100 ?>%;"><?= e($pt['short']) ?></span><?php endforeach; ?></div>
        </div>
    </div>
</div>

<div class="panel rp-card rc-anim">
    <div class="rp-chart-head"><div><h3>Plans by sales</h3><p>Paid purchases only, most sold first. Plans given free are not counted.</p></div></div>
    <div class="rp-chart-body">
        <?php if (!$plans): ?>
            <p class="hint" style="margin: 0;">No plan was paid for in this period.</p>
        <?php else: $maxSales = max(array_map(static fn($r) => (int)$r['sales'], $plans)); ?>
            <div class="rb-list">
                <?php foreach ($plans as $i => $pl): ?>
                    <div class="rb-row" tabindex="0" style="--i: <?= $i ?>;"
                         data-v="<?= e(number_format((int)$pl['sales']) . ((int)$pl['sales'] === 1 ? ' sale' : ' sales') . ' · ' . $money((int)$pl['income'])) ?>"
                         data-l="<?= e($pl['name'] . ' · ' . number_format((int)$pl['payers']) . ' paying ' . ((int)$pl['payers'] === 1 ? 'user' : 'users') . ($incomeAll > 0 ? ' · ' . number_format((int)$pl['income'] / $incomeAll * 100, 0) . '% of income' : '')) ?>">
                        <span class="rb-name"><?= e((string)$pl['name']) ?><?= $i === 0 ? ' <span class="rv-crown rv-best">Best seller</span>' : '' ?><?= !(int)$pl['is_active'] ? ' <span class="pill">Off</span>' : '' ?><small><?= e($money((int)$pl['income'])) ?> · <?= number_format((int)$pl['payers']) ?> <?= (int)$pl['payers'] === 1 ? 'user' : 'users' ?></small></span>
                        <span class="rb-track"><i style="width: <?= (int)$pl['sales'] / max(1, $maxSales) * 100 ?>%;"></i></span>
                        <span class="rb-val"><?= number_format((int)$pl['sales']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($plans): ?>
        <details class="rp-table-toggle"><summary>Show as a table</summary>
            <div class="table-wrap"><table class="table"><thead><tr><th>Plan</th><th class="num">Sales</th><th class="num">Paying users</th><th class="num">Income</th><th class="num">Share of income</th></tr></thead><tbody>
                <?php foreach ($plans as $pl): ?><tr><td><?= e((string)$pl['name']) ?></td><td class="num"><?= number_format((int)$pl['sales']) ?></td><td class="num"><?= number_format((int)$pl['payers']) ?></td><td class="num"><?= e($money((int)$pl['income'])) ?></td><td class="num"><?= $incomeAll > 0 ? number_format((int)$pl['income'] / $incomeAll * 100, 0) . '%' : '—' ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
        </details>
    <?php endif; ?>
</div>

<div class="panel rp-card" id="payments">
    <div class="panel-head rp-find">
        <span>Who paid <span class="cell-sub"><?= number_format($list['total']) ?> <?= $list['total'] === 1 ? 'payment' : 'payments' ?></span></span>
        <form method="get" action="revenue.php#payments" class="rv-search">
            <?php foreach ($base as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e((string)$v) ?>"><?php endforeach; ?>
            <input type="search" name="q" class="form-control" value="<?= e($q) ?>" placeholder="Name, email, phone, plan or order" aria-label="Find a payment">
            <button type="submit" class="btn btn-sm">Find</button>
            <?php if ($q !== ''): ?><a class="btn btn-sm" href="revenue.php?<?= e(http_build_query($base)) ?>#payments">Clear</a><?php endif; ?>
        </form>
    </div>
    <?php if (!$list['rows']): ?>
        <div class="panel-body"><p class="hint" style="margin: 0;"><?= $q !== '' ? 'No payment matches.' : 'Nobody paid in this period.' ?></p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table rv-pay">
                <thead><tr><th>User</th><th>Plan</th><th class="num">Paid</th><th>Paid on</th><th>Order</th><th class="actions"></th></tr></thead>
                <tbody>
                    <?php foreach ($list['rows'] as $r): $gone = $r['deleted_at'] !== null || $r['student_id'] === null; ?>
                        <tr>
                            <td class="rv-who"><b><?= e($gone ? 'Deleted account' : (string)$r['student_name']) ?></b><?php if (!$gone): ?><span><?= e((string)($r['email'] ?: $r['phone'] ?: '')) ?></span><?php endif; ?></td>
                            <td><?= e((string)$r['plan_name']) ?></td>
                            <td class="num">
                                <strong><?= e($money((int)$r['amount_paise'])) ?></strong>
                                <?php if ((int)$r['list_paise'] > (int)$r['amount_paise']): ?><div class="rv-off"><s><?= e($money((int)$r['list_paise'])) ?></s><?= $r['coupon_code'] ? ' · ' . e((string)$r['coupon_code']) : '' ?></div><?php endif; ?>
                            </td>
                            <td style="white-space: nowrap;"><?= e(fmt_datetime((string)$r['paid_at'])) ?></td>
                            <td><span class="cell-sub" style="font-family: var(--font-mono);"><?= e((string)$r['order_ref']) ?></span><?= $r['mode'] === 'test' ? ' <span class="pill pill-warn">Test</span>' : '' ?><div class="cell-sub"><?= e(Payments::GATEWAYS[(string)$r['gateway']] ?? (string)$r['gateway']) ?></div></td>
                            <td class="actions"><?php if (!$gone): ?><a class="btn btn-sm" href="<?= e(url('admin/student_edit.php?id=' . (int)$r['student_id'])) ?>">Open</a><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($list['pages'] > 1): ?>
            <div class="pager">
                <?php $link = static fn(int $p): string => 'revenue.php?' . http_build_query($base + array_filter(['q' => $q, 'page' => $p > 1 ? $p : null])) . '#payments';
                if ($list['page'] > 1): ?><a class="btn btn-sm" href="<?= e($link($list['page'] - 1)) ?>">&lsaquo; Previous</a><?php endif;
                $prev = null;
                foreach (page_window($list['page'], $list['pages']) as $pg):
                    if ($prev !== null && $pg > $prev + 1): ?><span class="pager-gap">…</span><?php endif; ?>
                    <a class="btn btn-sm <?= $pg === $list['page'] ? 'btn-primary' : '' ?>" href="<?= e($link($pg)) ?>"<?= $pg === $list['page'] ? ' aria-current="page"' : '' ?>><?= $pg ?></a>
                <?php $prev = $pg; endforeach;
                if ($list['page'] < $list['pages']): ?><a class="btn btn-sm" href="<?= e($link($list['page'] + 1)) ?>">Next &rsaquo;</a><?php endif; ?>
                <span class="pager-count">Page <?= $list['page'] ?> of <?= $list['pages'] ?></span>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="rc-tip" id="rc-tip" role="status" hidden></div>
<script src="<?= e(asset_url('assets/js/report-charts.js')) ?>"></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
