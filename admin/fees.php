<?php
/**
 * Institute fees for the admin (lib/Fees.php, Phase 6): every student's
 * account with what is paid, left and overdue, and the money received
 * between two days (the day book), each with a CSV, and the fees paid online
 * (migration 074): what came in, what failed, refunds. Kept to the admin's
 * branches.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('fees');

$tab = match ($_GET['tab'] ?? '') { 'received' => 'received', 'online' => Fees::onlineReady() ? 'online' : 'accounts', default => 'accounts' };
$onStatus = in_array($_GET['status'] ?? '', ['created', 'paid', 'failed', 'refunded'], true) ? (string)$_GET['status'] : '';

// Online payments (migration 074): a paid one the account missed, or a refund made at the payment company.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if (($_POST['action'] ?? '') === 'record') {
            Fees::recordMissing(Auth::user(), (int)($_POST['payment'] ?? 0));
            flash('The payment is on the account, with a receipt.');
        } elseif (($_POST['action'] ?? '') === 'refund') {
            Fees::refundOnline(Auth::user(), (int)($_POST['payment'] ?? 0), (string)($_POST['reason'] ?? ''));
            flash('Reversed and marked refunded.');
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash(error_text($e), 'error');
    }
    redirect('admin/fees.php?tab=online');
}
$batchId = (int)($_GET['batch'] ?? 0);
$state = in_array($_GET['state'] ?? '', ['overdue', 'due', 'paid'], true) ? (string)$_GET['state'] : '';
$q = trim((string)($_GET['q'] ?? ''));
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? (string)$_GET['from'] : date('Y-m-01');
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? (string)$_GET['to'] : date('Y-m-d');
$csv = ($_GET['csv'] ?? '') === '1';

if ($tab === 'accounts') {
    $rows = Fees::overview($batchId, $state, $q);
    if ($csv) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="fees-' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Student', 'Roll', 'Fee', 'Total', 'Discount', 'Payable', 'Paid', 'Balance', 'Overdue', 'Next due', 'Status']);
        foreach ($rows as $a) {
            fputcsv($out, [$a['student_name'], $a['roll_no'], $a['title'], $a['total_paise'] / 100, $a['discount_paise'] / 100, $a['payable'] / 100,
                $a['paid'] / 100, $a['balance'] / 100, $a['overdue'] / 100, $a['next']['due_on'] ?? '', $a['status']]);
        }
        exit;
    }
    $sum = ['payable' => 0, 'paid' => 0, 'balance' => 0, 'overdue' => 0];
    foreach ($rows as $a) {
        foreach ($sum as $k => $v) {
            $sum[$k] += (int)$a[$k];
        }
    }
} elseif ($tab === 'online') {
    $rows = Fees::onlinePayments($onStatus);
    $over = Fees::overpaid();
} else {
    $rows = Fees::received($from, $to);
    if ($csv) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="fees-received-' . $from . '-to-' . $to . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Date', 'Receipt', 'Student', 'Roll', 'Fee', 'Amount', 'Method', 'Reference', 'Note']);
        foreach ($rows as $p) {
            fputcsv($out, [$p['paid_on'], $p['receipt_no'], $p['student_name'], $p['roll_no'], $p['title'], $p['amount_paise'] / 100, Fees::METHODS[$p['method']] ?? $p['method'], $p['reference'], $p['note']]);
        }
        exit;
    }
    $byMethod = [];
    foreach ($rows as $p) {
        $byMethod[$p['method']] = ($byMethod[$p['method']] ?? 0) + (int)$p['amount_paise'];
    }
}
$batches = Db::all('SELECT b.id, b.name FROM batches b WHERE 1=1' . Branch::andIn('b') . ' ORDER BY b.is_active DESC, b.name');
$stateLabel = ['overdue' => 'Overdue', 'due' => 'Something left to pay', 'paid' => 'Paid in full'];
$csvLink = url('admin/fees.php?' . http_build_query(array_merge($_GET, ['csv' => 1])));

$pageTitle = 'Fees';
$navKey    = 'fees';
$pageActions = '<a class="btn" href="' . e(url('admin/fee_structures.php')) . '">Fee structures</a>';
require __DIR__ . '/../includes/header.php';
?>
<div class="tabs" role="tablist" style="margin-bottom: var(--space-4); display: flex; gap: 8px;">
    <a class="btn <?= $tab === 'accounts' ? 'btn-primary' : '' ?>" href="<?= e(url('admin/fees.php')) ?>">Students' accounts</a>
    <a class="btn <?= $tab === 'received' ? 'btn-primary' : '' ?>" href="<?= e(url('admin/fees.php?tab=received')) ?>">Money received</a>
    <?php if (Fees::onlineReady()): ?><a class="btn <?= $tab === 'online' ? 'btn-primary' : '' ?>" href="<?= e(url('admin/fees.php?tab=online')) ?>">Paid online</a><?php endif; ?>
</div>

<?php if ($tab === 'accounts'): ?>
    <div class="panel">
        <div class="panel-body">
            <form method="get" action="fees.php" class="field-row" style="align-items: flex-end;">
                <div class="form-group">
                    <label class="form-label" for="f-b">Batch</label>
                    <select id="f-b" name="batch" class="form-control"><option value="0">Every batch</option>
                        <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $batchId === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?></select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="f-s">Show</label>
                    <select id="f-s" name="state" class="form-control"><option value="">Every account</option>
                        <?php foreach ($stateLabel as $k => $label): ?><option value="<?= e($k) ?>" <?= $state === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
                </div>
                <div class="form-group grow-2">
                    <label class="form-label" for="f-q">Student or fee</label>
                    <input type="search" id="f-q" name="q" class="form-control" value="<?= e($q) ?>" maxlength="80">
                </div>
                <div class="form-group"><button type="submit" class="btn">Show</button></div>
            </form>
            <div style="display: flex; gap: 24px; flex-wrap: wrap; margin-top: 8px;">
                <div><div class="cell-sub">To be paid</div><b style="font-size: 20px;"><?= e(Fees::money($sum['payable'])) ?></b></div>
                <div><div class="cell-sub">Received</div><b style="font-size: 20px;"><?= e(Fees::money($sum['paid'])) ?></b></div>
                <div><div class="cell-sub">Left</div><b style="font-size: 20px;"><?= e(Fees::money($sum['balance'])) ?></b></div>
                <div><div class="cell-sub">Overdue</div><b style="font-size: 20px; color: <?= $sum['overdue'] ? 'var(--state-danger)' : 'inherit' ?>;"><?= e(Fees::money($sum['overdue'])) ?></b></div>
            </div>
        </div>
    </div>
    <div class="panel">
        <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center;">
            <span><?= count($rows) ?> account<?= count($rows) === 1 ? '' : 's' ?></span>
            <?php if ($rows): ?><a class="btn btn-sm" href="<?= e($csvLink) ?>">Download CSV</a><?php endif; ?>
        </div>
        <?php if (!$rows): ?>
            <div class="panel-body"><span class="cell-sub">No fee accounts<?= $state || $q || $batchId ? ' match' : ' yet. Make a fee structure for a batch and apply it, or add a fee on a student\'s fee page' ?>.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Student</th><th>Fee</th><th>Payable</th><th>Paid</th><th>Left</th><th>Next due</th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $a): ?>
                        <tr class="<?= $a['status'] === 'closed' ? 'row-muted' : '' ?>">
                            <td class="cell-main"><?= e((string)$a['student_name']) ?><?php if ($a['roll_no']): ?> <span class="cell-sub"><?= e((string)$a['roll_no']) ?></span><?php endif; ?></td>
                            <td><?= e((string)$a['title']) ?><?= $a['status'] === 'closed' ? ' <span class="pill">closed</span>' : '' ?></td>
                            <td><?= e(Fees::money($a['payable'])) ?></td>
                            <td><?= e(Fees::money($a['paid'])) ?></td>
                            <td><?= $a['balance'] > 0 ? e(Fees::money($a['balance'])) : '<span class="pill pill-ok">Paid</span>' ?><?= $a['overdue'] > 0 ? ' <span class="pill pill-danger">' . e(Fees::money($a['overdue'])) . ' overdue</span>' : '' ?></td>
                            <td class="cell-sub"><?= $a['next'] ? e(date('j M Y', (int)strtotime((string)$a['next']['due_on']))) . ' · ' . e(Fees::money($a['next']['owed'])) : '—' ?></td>
                            <td class="actions"><a class="btn btn-sm" href="<?= e(url('admin/fee_student.php?id=' . (int)$a['student_id'])) ?>#fee<?= (int)$a['id'] ?>">Open</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php elseif ($tab === 'online'): ?>
    <?php if (!Fees::onlineOn()): ?>
        <div class="notice">Students and parents cannot pay online now: <?= !Payments::ready() ? 'the payment gateway is not set up (Payment settings)' : 'Online fees is switched off in the Control Panel' ?>. Payments already started still arrive here.</div>
    <?php endif; ?>
    <?php if ($over): ?>
        <div class="panel">
            <div class="panel-head">More received than due: to return</div>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Student</th><th>Fee</th><th>Extra</th></tr></thead>
                <tbody>
                <?php foreach ($over as $o): ?>
                    <tr><td class="cell-main"><a href="<?= e(url('admin/fee_student.php?id=' . (int)$o['student_id'])) ?>"><?= e((string)$o['student_name']) ?></a> <span class="cell-sub"><?= e((string)$o['roll_no']) ?></span></td>
                        <td><?= e((string)$o['title']) ?></td><td><b><?= e(Fees::money((int)$o['extra_paise'])) ?></b></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <p class="panel-body cell-sub" style="margin: 0;">Return the extra from the payment company's dashboard (or in cash), then reverse the online payment below with the refund's reference.</p>
        </div>
    <?php endif; ?>
    <div class="panel">
        <div class="panel-body">
            <form method="get" action="fees.php" class="field-row" style="align-items: flex-end;">
                <input type="hidden" name="tab" value="online">
                <div class="form-group"><label class="form-label" for="o-st">Status</label>
                    <select id="o-st" name="status" class="form-control">
                        <option value="">Every one</option>
                        <?php foreach (['paid' => 'Received', 'created' => 'Started, not finished', 'failed' => 'Failed', 'refunded' => 'Refunded'] as $k => $label): ?><option value="<?= e($k) ?>" <?= $onStatus === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                    </select></div>
                <div class="form-group"><button type="submit" class="btn">Show</button></div>
            </form>
        </div>
        <?php if (!$rows): ?>
            <div class="panel-body"><span class="cell-sub">No online fee payments yet.</span></div>
        <?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Started</th><th>Student and fee</th><th>Paid by</th><th>Amount</th><th>Status</th><th>Receipt</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $p): ?>
                    <tr>
                        <td><?= e(fmt_datetime((string)$p['created_at'])) ?><span class="cell-sub" style="display: block;"><?= e((string)$p['order_ref']) ?><?= $p['mode'] === 'test' ? ' · test' : '' ?></span></td>
                        <td class="cell-main"><a href="<?= e(url('admin/fee_student.php?id=' . (int)$p['student_id'])) ?>"><?= e((string)$p['student_name']) ?></a>
                            <span class="cell-sub" style="display: block;"><?= e((string)$p['title']) ?></span></td>
                        <td><?= e((string)($p['payer_name'] ?? '')) ?> <span class="cell-sub">(<?= $p['payer_kind'] === 'parent' ? 'parent' : 'student' ?>)</span></td>
                        <td><b><?= e(Fees::money((int)$p['amount_paise'])) ?></b></td>
                        <td><span class="pill<?= $p['status'] === 'paid' ? ' pill-live' : ($p['status'] === 'failed' ? ' pill-danger' : '') ?>"><?= e(['paid' => 'Received', 'created' => 'Not finished', 'failed' => 'Failed', 'refunded' => 'Refunded'][$p['status']] ?? $p['status']) ?></span>
                            <?php if ($p['error']): ?><span class="cell-sub" style="display: block;"><?= e((string)$p['error']) ?></span><?php endif; ?>
                            <?php if ($p['gateway_payment_id']): ?><span class="cell-sub" style="display: block;"><?= e(Payments::GATEWAYS[$p['gateway']] ?? '') ?> <?= e((string)$p['gateway_payment_id']) ?></span><?php endif; ?>
                            <?php if ($p['note']): ?><span class="cell-sub" style="display: block;"><?= e((string)$p['note']) ?></span><?php endif; ?></td>
                        <td><?php if ($p['fee_payment_id']): ?><a href="<?= e(url('admin/fee_receipt.php?id=' . (int)$p['fee_payment_id'])) ?>" target="_blank" rel="noopener"><?= e((string)$p['receipt_no']) ?></a><?= $p['reversed'] ? ' <span class="pill">reversed</span>' : '' ?><?php endif; ?></td>
                        <td class="actions">
                            <?php if ($p['status'] === 'paid' && !$p['fee_payment_id']): ?>
                                <form method="post" action="fees.php?tab=online" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="record"><input type="hidden" name="payment" value="<?= (int)$p['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-primary">Put on the account</button></form>
                            <?php elseif ($p['status'] === 'paid' && !$p['reversed']): ?>
                                <details><summary class="btn btn-sm">Refunded</summary>
                                    <form method="post" action="fees.php?tab=online" style="margin-top: 6px; display: grid; gap: 6px;"><?= csrf_field() ?><input type="hidden" name="action" value="refund"><input type="hidden" name="payment" value="<?= (int)$p['id'] ?>">
                                        <label class="cell-sub" for="rf-<?= (int)$p['id'] ?>">Refund reference and reason</label>
                                        <input type="text" id="rf-<?= (int)$p['id'] ?>" name="reason" class="form-control" maxlength="200" required>
                                        <button type="submit" class="btn btn-sm btn-danger">Reverse and mark refunded</button></form>
                                </details>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="panel">
        <div class="panel-body">
            <form method="get" action="fees.php" class="field-row" style="align-items: flex-end;">
                <input type="hidden" name="tab" value="received">
                <div class="form-group"><label class="form-label" for="r-from">From</label><input type="date" id="r-from" name="from" class="form-control" value="<?= e($from) ?>"></div>
                <div class="form-group"><label class="form-label" for="r-to">To</label><input type="date" id="r-to" name="to" class="form-control" value="<?= e($to) ?>"></div>
                <div class="form-group"><button type="submit" class="btn">Show</button></div>
            </form>
            <div style="display: flex; gap: 24px; flex-wrap: wrap; margin-top: 8px;">
                <div><div class="cell-sub">Total received</div><b style="font-size: 20px;"><?= e(Fees::money((int)array_sum($byMethod))) ?></b></div>
                <?php foreach ($byMethod as $m => $v): ?><div><div class="cell-sub"><?= e(Fees::METHODS[$m] ?? $m) ?></div><b style="font-size: 20px;"><?= e(Fees::money($v)) ?></b></div><?php endforeach; ?>
            </div>
            <p class="cell-sub" style="margin-bottom: 0;">Reversals show as minus amounts and are taken off the totals.</p>
        </div>
    </div>
    <div class="panel">
        <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center;">
            <span><?= count($rows) ?> entr<?= count($rows) === 1 ? 'y' : 'ies' ?></span>
            <?php if ($rows): ?><a class="btn btn-sm" href="<?= e($csvLink) ?>">Download CSV</a><?php endif; ?>
        </div>
        <?php if (!$rows): ?>
            <div class="panel-body"><span class="cell-sub">Nothing received in these days.</span></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Date</th><th>Receipt</th><th>Student</th><th>Fee</th><th>Amount</th><th>How</th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $p): ?>
                        <tr>
                            <td><?= e(date('j M Y', (int)strtotime((string)$p['paid_on']))) ?></td>
                            <td><?= e((string)$p['receipt_no']) ?></td>
                            <td class="cell-main"><?= e((string)$p['student_name']) ?></td>
                            <td><?= e((string)$p['title']) ?></td>
                            <td style="<?= (int)$p['amount_paise'] < 0 ? 'color: var(--state-danger);' : '' ?>"><?= e(Fees::money((int)$p['amount_paise'])) ?></td>
                            <td class="cell-sub"><?= e(Fees::METHODS[$p['method']] ?? $p['method']) ?><?= $p['reference'] ? ' · ' . e((string)$p['reference']) : '' ?></td>
                            <td class="actions"><a class="btn btn-sm" href="<?= e(url('admin/fee_receipt.php?id=' . (int)$p['id'])) ?>" target="_blank" rel="noopener">Receipt</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
