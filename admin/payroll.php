<?php
/**
 * Staff salaries (lib/Payroll.php, migration 077, decision F31): how each
 * staff member is paid, each month's run (worked out from the profiles,
 * hours and unpaid leave; a bonus or advance with a note; final locks it),
 * and paying each slip, which puts a Salaries expense on the book. The part
 * money.payroll is shut for admins until the super admin opens it.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('payroll');

$me = Auth::user();
$tab = ($_GET['tab'] ?? '') === 'profiles' ? 'profiles' : 'months';
$runId = (int)($_GET['run'] ?? $_POST['run'] ?? 0);
$errors = [];

if (!Payroll::ready()) {
    $errors[] = 'Run migration 077 first (pn_db_update.php).';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        switch ($action) {
            case 'profile':
                Payroll::setProfile($me, (int)($_POST['staff_id'] ?? 0), $_POST);
                flash('Salary profile saved.');
                redirect('admin/payroll.php?tab=profiles');
            case 'start':
                $runId = Payroll::startRun($me, (string)($_POST['month'] ?? ''));
                flash('Worked out as a draft. Check each slip, add any bonus or advance, then make it final.');
                redirect('admin/payroll.php?run=' . $runId);
            case 'refresh':
                Payroll::refresh($me, $runId);
                flash('Worked out again.');
                redirect('admin/payroll.php?run=' . $runId);
            case 'adjust':
                Payroll::adjust($me, (int)($_POST['slip'] ?? 0), (string)($_POST['bonus'] ?? ''), (string)($_POST['advance'] ?? ''), (string)($_POST['note'] ?? ''));
                flash('Slip changed.');
                redirect('admin/payroll.php?run=' . $runId);
            case 'final':
                Payroll::finalise($me, $runId);
                flash('The month is final. Mark each slip paid when the money goes.');
                redirect('admin/payroll.php?run=' . $runId);
            case 'delete':
                Payroll::deleteRun($me, $runId);
                flash('Draft deleted.');
                redirect('admin/payroll.php');
            case 'paid':
                $entry = Payroll::markPaid($me, (int)($_POST['slip'] ?? 0), $_POST);
                flash($entry ? 'Marked paid, and entered on the income and expense book.' : 'Marked paid. (Not entered on the book: it is switched off, or has no Salaries head.)');
                redirect('admin/payroll.php?run=' . $runId);
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$run = $runId ? Payroll::run($runId) : null;
$slips = $run ? Payroll::slips($runId) : [];
$staff = Payroll::ready() ? Payroll::staff() : [];

// The salary profile form is a window (1.93.0), open again with what was typed when its save came back refused.
$formOpen = $errors && ($_POST['action'] ?? '') === 'profile';
$typed = $formOpen ? $_POST : [];

$pageTitle = $run ? 'Salaries: ' . date('F Y', (int)strtotime($run['month'] . '-01')) : 'Salaries';
$area      = AREA_ADMIN;
$navKey    = 'payroll';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>
<div class="tabs" role="tablist" style="margin-bottom: var(--space-4); display: flex; gap: 8px;">
    <a class="btn <?= $tab === 'months' ? 'btn-primary' : '' ?>" href="<?= e(url('admin/payroll.php')) ?>">Months</a>
    <a class="btn <?= $tab === 'profiles' ? 'btn-primary' : '' ?>" href="<?= e(url('admin/payroll.php?tab=profiles')) ?>">How each is paid</a>
    <?php if ($tab === 'profiles' && Payroll::ready()): ?><span style="flex: 1;"></span><a class="btn btn-primary" href="<?= e(url('admin/payroll.php?tab=profiles&open=profile')) ?>#pp-profile" data-pp="pp-profile">+ A salary profile</a><?php endif; ?>
</div>

<?php if ($tab === 'months' && $run): ?>
    <p><a href="<?= e(url('admin/payroll.php')) ?>">← Every month</a></p>
    <div class="panel">
        <div class="panel-head"><?= e(date('F Y', (int)strtotime($run['month'] . '-01'))) ?> <span class="pill<?= $run['status'] === 'final' ? ' pill-live' : '' ?>"><?= $run['status'] === 'final' ? 'Final' : 'Draft' ?></span>
            · <?= count($slips) ?> slip<?= count($slips) === 1 ? '' : 's' ?> · <?= e(Fees::money((int)array_sum(array_column($slips, 'net_paise')))) ?></div>
        <?php if ($run['status'] === 'draft'): ?>
            <div class="panel-body" style="display: flex; gap: 8px; flex-wrap: wrap;">
                <form method="post" action="payroll.php" class="inline-form"><?= csrf_field() ?><input type="hidden" name="run" value="<?= (int)$run['id'] ?>"><input type="hidden" name="action" value="refresh"><button type="submit" class="btn">Work it out again</button></form>
                <form method="post" action="payroll.php" class="inline-form" onsubmit="return confirm('Make this month final? Its figures are then locked.');"><?= csrf_field() ?><input type="hidden" name="run" value="<?= (int)$run['id'] ?>"><input type="hidden" name="action" value="final"><button type="submit" class="btn btn-primary">Make it final</button></form>
                <form method="post" action="payroll.php" class="inline-form" onsubmit="return confirm('Delete this draft?');"><?= csrf_field() ?><input type="hidden" name="run" value="<?= (int)$run['id'] ?>"><input type="hidden" name="action" value="delete"><button type="submit" class="btn btn-danger">Delete the draft</button></form>
            </div>
        <?php endif; ?>
        <?php if (!$slips): ?>
            <div class="panel-body"><span class="cell-sub">No slips: nobody you can see had a salary profile in force this month.</span></div>
        <?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Staff</th><th>Worked out</th><th>Additions</th><th>Cuts</th><th>Net</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($slips as $s): ?>
                    <tr>
                        <td class="cell-main"><?= e((string)$s['display_name']) ?><span class="cell-sub" style="display: block;"><?= e(Payroll::KINDS[$s['kind']]) ?>
                            <?= $s['kind'] === 'hourly' ? '· ' . e((string)(float)$s['units']) . ' h' : ($s['kind'] === 'per_class' ? '· ' . (int)$s['units'] . ' classes' : '') ?></span></td>
                        <td><?= e(Fees::money((int)$s['base_paise'])) ?></td>
                        <td class="cell-sub"><?= e(implode(' · ', array_filter([(int)$s['allowances_paise'] ? 'allowances ' . Fees::money((int)$s['allowances_paise']) : '', (int)$s['bonus_paise'] ? 'bonus ' . Fees::money((int)$s['bonus_paise']) : '']))) ?: '—' ?></td>
                        <td class="cell-sub"><?= e(implode(' · ', array_filter([(int)$s['deductions_paise'] ? 'deductions ' . Fees::money((int)$s['deductions_paise']) : '',
                            (int)$s['leave_paise'] ? 'unpaid leave ' . (float)$s['leave_days'] . ' d ' . Fees::money((int)$s['leave_paise']) : '', (int)$s['advance_paise'] ? 'advance ' . Fees::money((int)$s['advance_paise']) : '']))) ?: '—' ?>
                            <?php if ($s['note']): ?><span style="display: block;"><?= e((string)$s['note']) ?></span><?php endif; ?></td>
                        <td><b><?= e(Fees::money((int)$s['net_paise'])) ?></b>
                            <?php if ($s['paid_on']): ?><span class="cell-sub" style="display: block;">Paid <?= e(date('j M Y', (int)strtotime((string)$s['paid_on']))) ?></span><?php endif; ?></td>
                        <td class="actions">
                            <a class="btn btn-sm" href="<?= e(url('admin/payroll_slip.php?id=' . (int)$s['id'])) ?>" target="_blank" rel="noopener">Slip</a>
                            <?php if ($run['status'] === 'draft'): ?>
                                <details><summary class="btn btn-sm">Bonus / advance</summary>
                                    <form method="post" action="payroll.php" style="margin-top: 6px; display: grid; gap: 6px; min-width: 220px;"><?= csrf_field() ?><input type="hidden" name="run" value="<?= (int)$run['id'] ?>"><input type="hidden" name="action" value="adjust"><input type="hidden" name="slip" value="<?= (int)$s['id'] ?>">
                                        <label class="cell-sub" for="bn<?= (int)$s['id'] ?>">Bonus (₹)</label><input type="text" id="bn<?= (int)$s['id'] ?>" name="bonus" class="form-control" inputmode="decimal" value="<?= (int)$s['bonus_paise'] ? e((string)((int)$s['bonus_paise'] / 100)) : '' ?>">
                                        <label class="cell-sub" for="ad<?= (int)$s['id'] ?>">Advance recovered (₹)</label><input type="text" id="ad<?= (int)$s['id'] ?>" name="advance" class="form-control" inputmode="decimal" value="<?= (int)$s['advance_paise'] ? e((string)((int)$s['advance_paise'] / 100)) : '' ?>">
                                        <label class="cell-sub" for="nt<?= (int)$s['id'] ?>">What for</label><input type="text" id="nt<?= (int)$s['id'] ?>" name="note" class="form-control" maxlength="200" value="<?= e((string)$s['note']) ?>">
                                        <button type="submit" class="btn btn-sm">Save</button></form>
                                </details>
                            <?php elseif (!$s['paid_on']): ?>
                                <details><summary class="btn btn-sm btn-primary">Mark paid</summary>
                                    <form method="post" action="payroll.php" style="margin-top: 6px; display: grid; gap: 6px; min-width: 220px;"><?= csrf_field() ?><input type="hidden" name="run" value="<?= (int)$run['id'] ?>"><input type="hidden" name="action" value="paid"><input type="hidden" name="slip" value="<?= (int)$s['id'] ?>">
                                        <label class="cell-sub" for="pd<?= (int)$s['id'] ?>">Paid on</label><input type="date" id="pd<?= (int)$s['id'] ?>" name="paid_on" class="form-control" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>">
                                        <label class="cell-sub" for="pm<?= (int)$s['id'] ?>">How</label><select id="pm<?= (int)$s['id'] ?>" name="method" class="form-control"><?php foreach (Ledger::METHODS as $k => $label): ?><option value="<?= e($k) ?>" <?= $k === 'bank' ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
                                        <label class="cell-sub" for="pr<?= (int)$s['id'] ?>">Reference</label><input type="text" id="pr<?= (int)$s['id'] ?>" name="reference" class="form-control" maxlength="80">
                                        <button type="submit" class="btn btn-sm btn-primary">Mark paid</button></form>
                                </details>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'months' && Payroll::ready()): ?>
    <form method="post" action="payroll.php" class="panel"><div class="panel-body field-row" style="align-items: flex-end;">
        <?= csrf_field() ?><input type="hidden" name="action" value="start">
        <div class="form-group"><label class="form-label" for="pr-m">Month</label><input type="month" id="pr-m" name="month" class="form-control" max="<?= date('Y-m') ?>" value="<?= date('Y-m', strtotime('first day of last month')) ?>" required></div>
        <div class="form-group"><button type="submit" class="btn btn-primary">Work out the month</button></div>
        <span class="cell-sub">From each staff member's salary profile, their taught classes and hours, and unpaid leave approved.</span>
    </div></form>
    <?php $runs = Payroll::runs(); if ($runs): ?>
        <div class="panel"><div class="table-wrap"><table class="table">
            <thead><tr><th>Month</th><th>State</th><th>Slips</th><th>Total</th><th>Paid</th></tr></thead>
            <tbody>
            <?php foreach ($runs as $r): ?>
                <tr><td class="cell-main"><a href="<?= e(url('admin/payroll.php?run=' . (int)$r['id'])) ?>"><?= e(date('F Y', (int)strtotime($r['month'] . '-01'))) ?></a></td>
                    <td><span class="pill<?= $r['status'] === 'final' ? ' pill-live' : '' ?>"><?= $r['status'] === 'final' ? 'Final' : 'Draft' ?></span></td>
                    <td><?= (int)$r['slips'] ?></td><td><?= e(Fees::money((int)$r['total'])) ?></td><td><?= (int)$r['paid'] ?> of <?= (int)$r['slips'] ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div></div>
    <?php endif; ?>

<?php elseif ($tab === 'profiles' && Payroll::ready()): ?>
    <div class="panel"><div class="table-wrap"><table class="table">
        <thead><tr><th>Staff</th><th>Paid now</th><th>Since</th></tr></thead>
        <tbody>
        <?php foreach ($staff as $s): $p = Payroll::profile((int)$s['id'], date('Y-m-d')); ?>
            <tr><td class="cell-main"><?= e((string)$s['display_name']) ?> <span class="cell-sub"><?= e((string)$s['role']) ?></span></td>
                <td><?= $p ? e(Payroll::KINDS[$p['kind']] . ', ' . Fees::money((int)$p['rate_paise']) . ((int)$p['allowances_paise'] ? ' + ' . Fees::money((int)$p['allowances_paise']) : '') . ((int)$p['deductions_paise'] ? ' − ' . Fees::money((int)$p['deductions_paise']) : '')) : '<span class="cell-sub">No profile</span>' ?></td>
                <td class="cell-sub"><?= $p ? e(date('j M Y', (int)strtotime((string)$p['starts_on']))) : '' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div></div>
    <?= pp_open('profile', 'A salary profile from a day on', 'How someone is paid from that day; a later profile replaces it, and months already worked out keep theirs.', $formOpen, 'wide') ?>
    <form method="post" action="payroll.php?tab=profiles">
        <div class="pp-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="profile">
            <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
            <div class="pp-grid">
                <div class="form-group"><label class="form-label" for="sp-s">Staff</label><select id="sp-s" name="staff_id" class="form-control"><?php foreach ($staff as $s): ?><option value="<?= (int)$s['id'] ?>"<?= (int)($typed['staff_id'] ?? 0) === (int)$s['id'] ? ' selected' : '' ?>><?= e((string)$s['display_name']) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="form-label" for="sp-k">Paid</label><select id="sp-k" name="kind" class="form-control"><?php foreach (Payroll::KINDS as $k => $label): ?><option value="<?= e($k) ?>"<?= ($typed['kind'] ?? '') === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="form-label" for="sp-r">Amount (₹ a month, an hour or a class)</label><input type="text" id="sp-r" name="rate" class="form-control" inputmode="decimal" required value="<?= e((string)($typed['rate'] ?? '')) ?>"></div>
                <div class="form-group"><label class="form-label" for="sp-d">From</label><input type="date" id="sp-d" name="starts_on" class="form-control" required value="<?= e((string)($typed['starts_on'] ?? date('Y-m-01'))) ?>"></div>
                <div class="form-group"><label class="form-label" for="sp-a">Allowances a month (₹)</label><input type="text" id="sp-a" name="allowances" class="form-control" inputmode="decimal" value="<?= e((string)($typed['allowances'] ?? '')) ?>"></div>
                <div class="form-group"><label class="form-label" for="sp-x">Deductions a month (₹)</label><input type="text" id="sp-x" name="deductions" class="form-control" inputmode="decimal" value="<?= e((string)($typed['deductions'] ?? '')) ?>"></div>
            </div>
            <div class="form-group"><label class="form-label" for="sp-n">Note</label><input type="text" id="sp-n" name="note" class="form-control" maxlength="255" value="<?= e((string)($typed['note'] ?? '')) ?>"></div>
            <label class="check-inline"><input type="checkbox" name="cut_unpaid_leave" value="1"<?= !$typed || !empty($typed['cut_unpaid_leave']) ? ' checked' : '' ?>> <span>Cut approved unpaid leave (a fixed monthly salary only: a day's pay is the month's pay over its days)</span></label>
            <p class="cell-sub" style="margin: 0;">PF, ESI, TDS and professional tax are not worked out here.</p>
        </div>
        <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('admin/payroll.php?tab=profiles')) ?>">Cancel</a><button type="submit" class="btn btn-primary">Save the profile</button></div>
    </form>
    <?= pp_close() ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
