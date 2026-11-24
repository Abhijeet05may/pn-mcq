<?php
/**
 * Institute at a glance (lib/Glance.php; Phase 17, decision F81): one page
 * for the owner with the month's admissions, money, attendance and results,
 * each linking to the page it comes from. Reads only; kept to the admin's
 * branches; a part shows only while its feature is on and the person may
 * open its page.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$month = Glance::month($_GET['month'] ?? null);
$g = Glance::build($month);
$prev = date('Y-m', (int)strtotime($month . '-01 -1 month'));
$next = date('Y-m', (int)strtotime($month . '-01 +1 month'));
$isNow = $month === date('Y-m');
$money = static fn(int $p): string => Plans::money($p);
$scoped = Branch::scope() !== null;

$pageTitle = 'Institute at a glance';
$area      = AREA_ADMIN;
$navKey    = 'institute';
$uiShadcn  = true;
require __DIR__ . '/../includes/header.php';
?>
<style>
    .gl-month { display: flex; align-items: center; gap: var(--space-2); flex-wrap: wrap; }
    .gl-month b { min-width: 130px; text-align: center; }
    .gl-sections { display: grid; gap: 20px; }
    .gl-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 12px; }
    .gl-tile { border: 1px solid var(--border); border-radius: var(--radius); padding: 14px 16px; background: var(--surface-raised); min-width: 0; }
    .gl-label { margin: 0; font-size: 13px; color: var(--text-secondary); }
    .gl-num { margin: 4px 0 0; font-size: 26px; font-weight: 650; color: var(--text-primary); font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
    .gl-sub { margin: 2px 0 0; font-size: 13px; color: var(--text-muted); }
    .gl-two { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; margin-top: 20px; }
    .gl-h3 { margin: 0 0 10px; font-size: 14px; font-weight: 600; color: var(--text-primary); }
    .gl-bars { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
    .gl-bars li { display: grid; grid-template-columns: minmax(90px, 34%) 1fr auto; gap: var(--space-2); align-items: center; font-size: 13px; }
    .gl-bars .gl-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--text-secondary); }
    .gl-track { height: 10px; border-radius: 4px; background: var(--surface-sunken); border: 1px solid var(--border); overflow: hidden; }
    .gl-fill { display: block; height: 100%; min-width: 2px; background: var(--accent); }
    .gl-fill.is-low { background: var(--state-warning); }
    .gl-val { font-variant-numeric: tabular-nums; color: var(--text-primary); white-space: nowrap; }
    .gl-trend { display: grid; grid-template-columns: repeat(<?= Glance::TREND_MONTHS ?>, 1fr); gap: 10px; align-items: end; height: 150px; border-bottom: 1px solid var(--border); padding-top: 18px; }
    .gl-col { display: flex; flex-direction: column; justify-content: flex-end; align-items: center; height: 100%; min-width: 0; }
    .gl-col span { font-size: 12px; color: var(--text-primary); font-variant-numeric: tabular-nums; margin-bottom: 4px; }
    .gl-col i { display: block; width: min(36px, 70%); background: var(--accent); border-radius: 4px 4px 0 0; min-height: 2px; }
    .gl-col.is-now i { background: var(--text-primary); }
    .gl-col .gl-none { color: var(--text-muted); }
    .gl-axis { display: grid; grid-template-columns: repeat(<?= Glance::TREND_MONTHS ?>, 1fr); gap: 10px; margin-top: 6px; font-size: 12px; color: var(--text-muted); text-align: center; }
    .gl-head-link { font-size: 14px; font-weight: 500; }
</style>

<div class="ui-head">
    <div>
        <h1>Institute at a glance</h1>
        <p><?= $scoped ? 'Your branches, ' : '' ?><?= e(date('F Y', (int)strtotime($month . '-01'))) ?><?= $isNow ? ' so far' : '' ?>. Each figure comes from its own page; open it for the detail.</p>
    </div>
    <div class="ui-head-actions gl-month">
        <a class="btn btn-sm" href="institute.php?month=<?= e($prev) ?>" aria-label="Month before">&lsaquo;</a>
        <b><?= e(date('M Y', (int)strtotime($month . '-01'))) ?></b>
        <?php if (!$isNow): ?><a class="btn btn-sm" href="institute.php?month=<?= e($next) ?>" aria-label="Month after">&rsaquo;</a>
        <a class="btn btn-sm" href="institute.php">This month</a><?php endif; ?>
    </div>
</div>

<div class="gl-sections">
<?php if ($a = $g['admission']): ?>
    <section class="ui-card" aria-label="Admissions">
        <div class="ui-card-header"><div><h2 class="ui-card-title">Admissions</h2></div><a class="gl-head-link" href="<?= e(url('admin/students.php')) ?>">Students</a></div>
        <div class="ui-card-content">
            <div class="gl-grid">
                <div class="gl-tile"><p class="gl-label">Institute students</p><p class="gl-num"><?= number_format($a['students']) ?></p><p class="gl-sub">active now</p></div>
                <div class="gl-tile"><p class="gl-label">New students</p><p class="gl-num"><?= number_format($a['new_students']) ?></p><p class="gl-sub">accounts made this month</p></div>
                <?php if ($a['enquiries'] !== null): $q = $a['enquiries']; ?>
                    <div class="gl-tile"><p class="gl-label">Enquiries</p><p class="gl-num"><?= number_format($q['made']) ?></p>
                        <p class="gl-sub"><?= (int)$q['admitted'] ?> admitted<?= $q['made'] > 0 ? ' (' . (int)round(100 * $q['admitted'] / $q['made']) . '%)' : '' ?> · <?= (int)$q['lost'] ?> lost</p></div>
                    <div class="gl-tile"><p class="gl-label">Follow-ups due</p><p class="gl-num"><?= number_format($q['due']) ?></p><p class="gl-sub"><a href="<?= e(url('admin/enquiries.php')) ?>">today or earlier</a></p></div>
                <?php endif; ?>
                <?php if ($a['users'] !== null): ?>
                    <div class="gl-tile"><p class="gl-label">Users (own accounts)</p><p class="gl-num"><?= number_format($a['users']) ?></p><p class="gl-sub"><?= number_format($a['new_users']) ?> new this month</p></div>
                <?php endif; ?>
            </div>
        </div>
    </section>
<?php endif; ?>

<?php if ($m = $g['money']): ?>
    <section class="ui-card" aria-label="Money">
        <div class="ui-card-header"><div><h2 class="ui-card-title">Money</h2></div>
            <a class="gl-head-link" href="<?= e(url($m['book'] ? 'admin/ledger.php?tab=month&m=' . $month : 'admin/fees.php')) ?>"><?= $m['book'] ? 'Statement' : 'Fees' ?></a></div>
        <div class="ui-card-content">
            <div class="gl-grid">
                <?php if ($f = $m['fees']): ?>
                    <div class="gl-tile"><p class="gl-label">Fees received</p><p class="gl-num"><?= e($money($f['received'])) ?></p><p class="gl-sub"><?= e($money($f['prev'])) ?> the month before</p></div>
                    <div class="gl-tile"><p class="gl-label">Fees still to pay</p><p class="gl-num"><?= e($money($f['owed'])) ?></p><p class="gl-sub">on open accounts, today</p></div>
                    <div class="gl-tile"><p class="gl-label">Overdue</p><p class="gl-num"><?= e($money($f['overdue'])) ?></p><p class="gl-sub"><a href="<?= e(url('admin/fees.php?state=overdue')) ?>"><?= (int)$f['late_accounts'] ?> account<?= (int)$f['late_accounts'] === 1 ? '' : 's' ?> late</a></p></div>
                <?php endif; ?>
                <?php if ($p = $m['plans']): ?>
                    <div class="gl-tile"><p class="gl-label">Plans sold</p><p class="gl-num"><?= e($money($p['income'])) ?></p><p class="gl-sub"><?= (int)$p['sales'] ?> sale<?= $p['sales'] === 1 ? '' : 's' ?> to <?= (int)$p['payers'] ?> user<?= $p['payers'] === 1 ? '' : 's' ?></p></div>
                <?php endif; ?>
                <?php if ($b = $m['book']): ?>
                    <div class="gl-tile"><p class="gl-label">Income</p><p class="gl-num"><?= e($money($b['income'])) ?></p><p class="gl-sub">fees, plans and other income</p></div>
                    <div class="gl-tile"><p class="gl-label">Expenses</p><p class="gl-num"><?= e($money($b['expense'])) ?></p><p class="gl-sub">from the book</p></div>
                    <div class="gl-tile"><p class="gl-label">Left over</p><p class="gl-num"><?= e(($b['net'] < 0 ? '−' : '') . $money(abs($b['net']))) ?></p><p class="gl-sub"><?= e(($b['prev_net'] < 0 ? '−' : '') . $money(abs($b['prev_net']))) ?> the month before</p></div>
                <?php endif; ?>
            </div>
            <?php if (!empty($b['expense_lines'])): ?>
                <div class="gl-two"><div>
                    <h3 class="gl-h3">Largest expenses</h3>
                    <?php $top = max(1, max(array_column($b['expense_lines'], 'paise'))); ?>
                    <ul class="gl-bars">
                        <?php foreach ($b['expense_lines'] as $line): ?>
                            <li><span class="gl-name" title="<?= e($line['head']) ?>"><?= e($line['head']) ?></span>
                                <span class="gl-track" aria-hidden="true"><span class="gl-fill" style="width: <?= (int)round(100 * $line['paise'] / $top) ?>%"></span></span>
                                <span class="gl-val"><?= e($money((int)$line['paise'])) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                </div></div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($t = $g['attendance']): ?>
    <section class="ui-card" aria-label="Attendance">
        <div class="ui-card-header"><div><h2 class="ui-card-title">Attendance</h2></div><a class="gl-head-link" href="<?= e(url('admin/attendance.php')) ?>">Attendance</a></div>
        <div class="ui-card-content">
            <div class="gl-grid">
                <div class="gl-tile"><p class="gl-label">Students in class</p><p class="gl-num"><?= $t['pct'] !== null ? (int)$t['pct'] . '%' : '—' ?></p>
                    <p class="gl-sub"><?= $t['marked'] > 0 ? number_format($t['marked']) . ' marks this month' : 'no attendance taken this month' ?></p></div>
                <div class="gl-tile"><p class="gl-label">Batches below <?= Glance::LOW_ATTENDANCE ?>%</p><p class="gl-num"><?= (int)$t['low'] ?></p><p class="gl-sub">this month</p></div>
                <?php if ($t['teachers'] !== null): ?>
                    <div class="gl-tile"><p class="gl-label">Teachers punched in</p><p class="gl-num"><?= (int)$t['teachers']['in'] ?> of <?= (int)$t['teachers']['all'] ?></p><p class="gl-sub">today</p></div>
                <?php endif; ?>
                <?php if ($t['classes'] !== null): ?>
                    <div class="gl-tile"><p class="gl-label">Classes today</p><p class="gl-num"><?= (int)$t['classes']['all'] ?></p>
                        <p class="gl-sub"><?= (int)$t['classes']['taught'] ?> marked taught · <?= (int)$t['classes']['cancelled'] ?> cancelled</p></div>
                <?php endif; ?>
            </div>
            <?php if ($t['batches']): ?>
                <div class="gl-two"><div>
                    <h3 class="gl-h3">Batches, lowest attendance first</h3>
                    <ul class="gl-bars">
                        <?php foreach ($t['batches'] as $r): $low = $r['pct'] < Glance::LOW_ATTENDANCE; ?>
                            <li><span class="gl-name" title="<?= e((string)$r['name']) ?>"><?= e((string)$r['name']) ?></span>
                                <span class="gl-track" aria-hidden="true"><span class="gl-fill<?= $low ? ' is-low' : '' ?>" style="width: <?= (int)$r['pct'] ?>%"></span></span>
                                <span class="gl-val"><?= (int)$r['pct'] ?>%<?= $low ? ' · low' : '' ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                </div></div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($r = $g['results']): ?>
    <section class="ui-card" aria-label="Results">
        <div class="ui-card-header"><div><h2 class="ui-card-title">Results</h2></div><a class="gl-head-link" href="<?= e(url('admin/reports.php')) ?>">Reports</a></div>
        <div class="ui-card-content">
            <div class="gl-grid">
                <div class="gl-tile"><p class="gl-label">Tests finished</p><p class="gl-num"><?= number_format($r['tests']) ?></p><p class="gl-sub"><?= number_format($r['students']) ?> student<?= $r['students'] === 1 ? '' : 's' ?> with an account</p></div>
                <div class="gl-tile"><p class="gl-label">Average score</p><p class="gl-num"><?= $r['pct'] !== null ? (int)$r['pct'] . '%' : '—' ?></p><p class="gl-sub">of each paper's marks</p></div>
                <?php if ($r['waiting'] !== null): ?>
                    <div class="gl-tile"><p class="gl-label">Class tests to publish</p><p class="gl-num"><?= (int)$r['waiting'] ?></p><p class="gl-sub"><a href="<?= e(url('admin/teacher_tests.php')) ?>">closed, results not out</a></p></div>
                <?php endif; ?>
            </div>
            <div class="gl-two">
                <div>
                    <h3 class="gl-h3">Average score, last <?= Glance::TREND_MONTHS ?> months</h3>
                    <div class="gl-trend" role="img" aria-label="<?= e(implode(', ', array_map(static fn($x) => date('M', (int)strtotime($x['month'] . '-01')) . ' ' . ($x['pct'] !== null ? $x['pct'] . '%' : 'no tests'), $r['trend']))) ?>">
                        <?php foreach ($r['trend'] as $x): ?>
                            <div class="gl-col<?= $x['month'] === $month ? ' is-now' : '' ?>" title="<?= (int)$x['tests'] ?> tests">
                                <?php if ($x['pct'] !== null): ?><span><?= (int)$x['pct'] ?>%</span><i style="height: <?= max(1, (int)$x['pct']) ?>%"></i>
                                <?php else: ?><span class="gl-none">no tests</span><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="gl-axis" aria-hidden="true"><?php foreach ($r['trend'] as $x): ?><span><?= e(date('M', (int)strtotime($x['month'] . '-01'))) ?></span><?php endforeach; ?></div>
                </div>
                <?php if ($r['batches']): ?>
                    <div>
                        <h3 class="gl-h3">Batches, lowest average first</h3>
                        <ul class="gl-bars">
                            <?php foreach ($r['batches'] as $bt): ?>
                                <li><span class="gl-name" title="<?= e((string)$bt['name']) ?>"><?= e((string)$bt['name']) ?></span>
                                    <span class="gl-track" aria-hidden="true"><span class="gl-fill" style="width: <?= max(0, min(100, (int)$bt['pct'])) ?>%"></span></span>
                                    <span class="gl-val"><?= (int)$bt['pct'] ?>% · <?= (int)$bt['tests'] ?> test<?= (int)$bt['tests'] === 1 ? '' : 's' ?></span></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </section>
<?php endif; ?>

<?php if (!$g['admission'] && !$g['money'] && !$g['attendance'] && !$g['results']): ?>
    <div class="notice notice-info">None of the parts this page draws from is open to you.</div>
<?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
