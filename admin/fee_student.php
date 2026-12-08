<?php
/**
 * One student's fees for the admin (lib/Fees.php, Phase 6): each account's
 * instalments and payments, recording money received (with a receipt),
 * reversing a payment made by mistake, the discount, closing an account,
 * and a fee added by hand. Kept to the admin's branches.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('fees');

$me = Auth::user();
$sid = (int)($_GET['id'] ?? 0);
$student = Db::one('SELECT id, name, roll_no, deleted_at FROM students WHERE id = ?', [$sid]);
if (!$student || !Branch::allowsStudent($sid)) {
    flash('That student is not one you can see.', 'error');
    redirect('admin/fees.php');
}
$errors = [];
$open = (int)($_POST['fee_id'] ?? 0);
$rupeesOf = static fn($p): string => $p !== null && (int)$p > 0 ? rtrim(rtrim(number_format((int)$p / 100, 2, '.', ''), '0'), '.') : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $back = 'admin/fee_student.php?id=' . $sid;
    try {
        switch ($action) {
            case 'pay':
                $pid = Fees::pay($me, $open, $_POST);
                flash('Payment recorded: receipt ' . Db::value('SELECT receipt_no FROM fee_payments WHERE id = ?', [$pid]) . '.');
                redirect($back . '&receipt=' . $pid . '#fee' . $open);
            case 'reverse':
                Fees::reverse($me, (int)($_POST['payment_id'] ?? 0), (string)($_POST['reason'] ?? ''));
                flash('Payment reversed. Both entries stay on the record.');
                redirect($back . '#fee' . $open);
            case 'discount':
                Fees::setDiscount($me, $open, (string)($_POST['discount'] ?? ''), (string)($_POST['discount_note'] ?? ''));
                flash('Discount saved.');
                redirect($back . '#fee' . $open);
            case 'close':
            case 'reopen':
                Fees::setOpen($me, $open, $action === 'reopen');
                flash($action === 'reopen' ? 'Account open again.' : 'Account closed: nothing more is asked for on it.');
                redirect($back . '#fee' . $open);
            case 'delete':
                Fees::delete($me, $open);
                flash('Fee account deleted.');
                redirect($back);
            case 'waive':
                Fees::waive($me, (int)($_POST['charge_id'] ?? 0), (string)($_POST['reason'] ?? ''));
                flash('Late fee waived. Both entries stay on the record.');
                redirect($back . '#fee' . $open);
            case 'late_rule':
                Fees::setLateRule($me, $open, $_POST);
                flash('Late-fee rule saved. Late fees already added stay.');
                redirect($back . '#fee' . $open);
            case 'add':
                $fid = Fees::addManual($me, $sid, $_POST);
                flash('Fee added.');
                redirect($back . '#fee' . $fid);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$accounts = Fees::accountsOf($sid);
$justPaid = (int)($_GET['receipt'] ?? 0);
$stateLabel = ['paid' => ['ok', 'Paid'], 'part' => ['warn', 'Part paid'], 'due' => ['', 'Due'], 'overdue' => ['danger', 'Overdue']];
$feeRows = [];

// Adding a fee by hand is a window (1.95.0), open again with the reason when it came back refused.
$formOpen = $errors && ($_POST['action'] ?? '') === 'add';
$pageTitle = 'Fees: ' . $student['name'];
$navKey    = 'fees';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>
<?php if ($justPaid): ?>
    <div class="notice notice-success">Receipt ready: <a href="<?= e(url('admin/fee_receipt.php?id=' . $justPaid)) ?>" target="_blank" rel="noopener">open and print it</a>.</div>
<?php endif; ?>

<p style="margin-top: 0;"><a href="<?= e(url('admin/fees.php')) ?>">&lsaquo; All fees</a> · <a href="<?= e(url('admin/student_edit.php?id=' . $sid)) ?>">Student's page</a><?= $student['roll_no'] ? ' · Roll ' . e((string)$student['roll_no']) : '' ?><?php if ($student['deleted_at'] === null): ?> · <a class="btn btn-sm btn-primary" href="fee_student.php?id=<?= $sid ?>&amp;open=add#pp-add" data-pp="pp-add">+ Add a fee by hand</a><?php endif; ?></p>

<?php if (!$accounts): ?>
    <div class="panel"><div class="panel-body"><span class="cell-sub">No fee for this student yet. Apply a batch's fee structure, or press Add a fee by hand.</span></div></div>
<?php endif; ?>

<?php foreach ($accounts as $a): $fid = (int)$a['id']; ?>
    <div class="panel" id="fee<?= $fid ?>">
        <div class="panel-head" style="display: flex; justify-content: space-between; gap: 8px; flex-wrap: wrap; align-items: center;">
            <span><?= e((string)$a['title']) ?><?= $a['batch_name'] ? ' <span class="cell-sub">' . e((string)$a['batch_name']) . '</span>' : '' ?><?= $a['status'] === 'closed' ? ' <span class="pill">closed</span>' : '' ?></span>
            <span>
                <b><?= e(Fees::money($a['paid'])) ?></b> paid of <?= e(Fees::money($a['payable'])) ?>
                <?= $a['balance'] > 0 ? ' · <b>' . e(Fees::money($a['balance'])) . '</b> left' : ' · <span class="pill pill-ok">Paid in full</span>' ?>
                <?= $a['overdue'] > 0 ? ' <span class="pill pill-danger">' . e(Fees::money($a['overdue'])) . ' overdue</span>' : '' ?>
            </span>
        </div>
        <div class="panel-body">
            <?php if ((int)$a['discount_paise'] > 0): ?><p class="cell-sub" style="margin-top: 0;">Total <?= e(Fees::money((int)$a['total_paise'])) ?>, discount <?= e(Fees::money((int)$a['discount_paise'])) ?>: <?= e((string)$a['discount_note']) ?></p><?php endif; ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Instalment</th><th>Due</th><th>Amount</th><th>Paid</th><th>State</th></tr></thead>
                    <tbody>
                    <?php foreach ($a['installments'] as $i): $st = $stateLabel[$i['state']]; ?>
                        <tr><td><?= e((string)$i['label']) ?></td><td><?= e(date('j M Y', (int)strtotime((string)$i['due_on']))) ?></td>
                            <td><?= e(Fees::money($i['payable'])) ?><?= $i['payable'] !== (int)$i['amount_paise'] ? ' <span class="cell-sub">(of ' . e(Fees::money((int)$i['amount_paise'])) . ')</span>' : '' ?></td>
                            <td><?= e(Fees::money($i['paid'])) ?></td><td><span class="pill <?= $st[0] ? 'pill-' . $st[0] : '' ?>"><?= e($st[1]) ?></span></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if (Fees::lateReady() && $a['charges']): ?>
                <h4 style="margin: 16px 0 6px;">Late fees</h4>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>For</th><th>Charged</th><th>Amount</th><th>Paid</th><th>State</th><th class="actions"></th></tr></thead>
                        <tbody>
                        <?php foreach ($a['charges'] as $c): ?>
                            <tr><td><?= e((string)$c['label']) ?><span class="cell-sub" style="display: block;"><?= e((string)$c['reason']) ?></span></td>
                                <td><?= e(date('j M Y', (int)strtotime((string)$c['charged_on']))) ?></td>
                                <td><?= e(Fees::money((int)$c['amount_paise'])) ?></td><td><?= e(Fees::money($c['paid'])) ?></td>
                                <td><?php if ($c['waived']): ?><span class="pill">Waived</span><span class="cell-sub" style="display: block;"><?= e((string)$c['waived']['reason']) ?></span>
                                    <?php else: $st = $stateLabel[$c['state']]; ?><span class="pill <?= $st[0] ? 'pill-' . $st[0] : '' ?>"><?= e($st[1]) ?></span><?php endif; ?></td>
                                <td class="actions"><?php if (!$c['waived']): ?>
                                    <details><summary class="btn btn-sm">Waive</summary>
                                        <form method="post" action="fee_student.php?id=<?= $sid ?>" class="fee-mini">
                                            <?= csrf_field() ?><input type="hidden" name="action" value="waive"><input type="hidden" name="fee_id" value="<?= $fid ?>"><input type="hidden" name="charge_id" value="<?= (int)$c['id'] ?>">
                                            <input type="text" name="reason" class="form-control" maxlength="200" required placeholder="Why it is waived" aria-label="Why it is waived">
                                            <button type="submit" class="btn btn-sm">Waive it</button>
                                        </form>
                                    </details>
                                <?php endif; ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php if (Fees::lateReady()): $lr = $rupeesOf; ?>
                <details style="margin-top: 10px;">
                    <summary class="cell-sub" style="cursor: pointer;">Late fee: <?= e(Fees::lateRuleText($a) ?: 'none') ?></summary>
                    <form method="post" action="fee_student.php?id=<?= $sid ?>" class="field-row" style="align-items: flex-end; margin-top: 8px;">
                        <?= csrf_field() ?><input type="hidden" name="action" value="late_rule"><input type="hidden" name="fee_id" value="<?= $fid ?>">
                        <div class="form-group"><label class="form-label" for="lf<?= $fid ?>">Per instalment (₹)</label><input type="text" id="lf<?= $fid ?>" name="late_fee" class="form-control" inputmode="decimal" value="<?= e($lr($a['late_fee_paise'])) ?>" placeholder="None"></div>
                        <div class="form-group"><label class="form-label" for="ld<?= $fid ?>">Days after due</label><input type="number" id="ld<?= $fid ?>" name="late_days" class="form-control" min="0" max="365" value="<?= e((string)(int)$a['late_grace_days']) ?>"></div>
                        <div class="form-group"><label class="form-label" for="lc<?= $fid ?>">At most (₹)</label><input type="text" id="lc<?= $fid ?>" name="late_cap" class="form-control" inputmode="decimal" value="<?= e($lr($a['late_cap_paise'])) ?>" placeholder="No limit"></div>
                        <div class="form-group"><button type="submit" class="btn">Save rule</button></div>
                    </form>
                </details>
            <?php endif; ?>

            <?php if ($a['payments']): ?>
                <h4 style="margin: 16px 0 6px;">Payments</h4>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Receipt</th><th>Date</th><th>Amount</th><th>How</th><th>Recorded by</th><th class="actions"></th></tr></thead>
                        <tbody>
                        <?php foreach ($a['payments'] as $p): $neg = (int)$p['amount_paise'] < 0; ?>
                            <tr class="<?= $p['reversed_by'] ? 'row-muted' : '' ?>">
                                <td><?= e((string)$p['receipt_no']) ?></td>
                                <td><?= e(date('j M Y', (int)strtotime((string)$p['paid_on']))) ?></td>
                                <td style="<?= $neg ? 'color: var(--state-danger);' : '' ?>"><?= e(Fees::money((int)$p['amount_paise'])) ?></td>
                                <td class="cell-sub"><?= $neg ? 'Reversal of ' . e((string)$p['reference']) . ': ' . e((string)$p['note']) : e(Fees::METHODS[$p['method']] ?? $p['method']) . ($p['reference'] ? ' · ' . e((string)$p['reference']) : '') . ($p['note'] ? ' · ' . e((string)$p['note']) : '') ?><?= $p['reversed_by'] ? ' <span class="pill">reversed</span>' : '' ?></td>
                                <td class="cell-sub"><?= e((string)($p['recorded_name'] ?? '')) ?></td>
                                <td class="actions">
                                    <a class="btn btn-sm" href="<?= e(url('admin/fee_receipt.php?id=' . (int)$p['id'])) ?>" target="_blank" rel="noopener">Receipt</a>
                                    <?php if (!$neg && !$p['reversed_by']): ?>
                                        <details class="inline-details"><summary class="btn btn-sm">Reverse</summary>
                                            <form method="post" action="fee_student.php?id=<?= $sid ?>" class="fee-mini">
                                                <?= csrf_field() ?><input type="hidden" name="action" value="reverse"><input type="hidden" name="fee_id" value="<?= $fid ?>"><input type="hidden" name="payment_id" value="<?= (int)$p['id'] ?>">
                                                <input type="text" name="reason" class="form-control" maxlength="255" required placeholder="Why: entered twice, cheque bounced...">
                                                <button type="submit" class="btn btn-sm btn-danger" onclick="return confirm('Reverse this payment? Both entries stay on the record.');">Reverse it</button>
                                            </form>
                                        </details>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if ($a['status'] === 'open' && $a['balance'] > 0): ?>
                <h4 style="margin: 16px 0 6px;">Record money received</h4>
                <form method="post" action="fee_student.php?id=<?= $sid ?>" class="field-row" style="align-items: flex-end;">
                    <?= csrf_field() ?><input type="hidden" name="action" value="pay"><input type="hidden" name="fee_id" value="<?= $fid ?>">
                    <div class="form-group"><label class="form-label" for="p-amt<?= $fid ?>">Amount (₹)</label>
                        <input type="text" id="p-amt<?= $fid ?>" name="amount" class="form-control" inputmode="decimal" required placeholder="<?= e(rtrim(rtrim(number_format(($a['next']['owed'] ?? $a['balance']) / 100, 2, '.', ''), '0'), '.')) ?>"></div>
                    <div class="form-group"><label class="form-label" for="p-m<?= $fid ?>">How</label>
                        <select id="p-m<?= $fid ?>" name="method" class="form-control" required><?php foreach (Fees::officeMethods() as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label class="form-label" for="p-ref<?= $fid ?>">Reference <span class="cell-sub">UPI, bank or cheque number</span></label>
                        <input type="text" id="p-ref<?= $fid ?>" name="reference" class="form-control" maxlength="80"></div>
                    <div class="form-group"><label class="form-label" for="p-on<?= $fid ?>">Paid on</label>
                        <input type="date" id="p-on<?= $fid ?>" name="paid_on" class="form-control" required value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>"></div>
                    <div class="form-group grow-2"><label class="form-label" for="p-note<?= $fid ?>">Note <span class="cell-sub">optional</span></label>
                        <input type="text" id="p-note<?= $fid ?>" name="note" class="form-control" maxlength="255"></div>
                    <div class="form-group"><button type="submit" class="btn btn-primary">Record and make a receipt</button></div>
                </form>
            <?php endif; ?>

            <details style="margin-top: 14px;"><summary class="cell-sub" style="cursor: pointer;">Discount, close or delete</summary>
                <form method="post" action="fee_student.php?id=<?= $sid ?>" class="field-row" style="align-items: flex-end; margin-top: 8px;">
                    <?= csrf_field() ?><input type="hidden" name="action" value="discount"><input type="hidden" name="fee_id" value="<?= $fid ?>">
                    <div class="form-group"><label class="form-label" for="d-amt<?= $fid ?>">Discount (₹)</label>
                        <input type="text" id="d-amt<?= $fid ?>" name="discount" class="form-control" inputmode="decimal" value="<?= (int)$a['discount_paise'] ? e(rtrim(rtrim(number_format((int)$a['discount_paise'] / 100, 2, '.', ''), '0'), '.')) : '' ?>"></div>
                    <div class="form-group grow-2"><label class="form-label" for="d-note<?= $fid ?>">Why</label>
                        <input type="text" id="d-note<?= $fid ?>" name="discount_note" class="form-control" maxlength="200" value="<?= e((string)$a['discount_note']) ?>" placeholder="Scholarship, sibling, staff child..."></div>
                    <div class="form-group"><button type="submit" class="btn">Save discount</button></div>
                </form>
                <div style="display: flex; gap: 8px; margin-top: 8px;">
                    <form method="post" action="fee_student.php?id=<?= $sid ?>" class="inline-form">
                        <?= csrf_field() ?><input type="hidden" name="action" value="<?= $a['status'] === 'open' ? 'close' : 'reopen' ?>"><input type="hidden" name="fee_id" value="<?= $fid ?>">
                        <button type="submit" class="btn btn-sm"><?= $a['status'] === 'open' ? 'Close the account' : 'Open it again' ?></button>
                    </form>
                    <?php if (!$a['payments']): ?>
                        <form method="post" action="fee_student.php?id=<?= $sid ?>" class="inline-form" onsubmit="return confirm('Delete this fee account? It has no payments.');">
                            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="fee_id" value="<?= $fid ?>">
                            <button type="submit" class="btn btn-sm btn-danger">Delete (made by mistake)</button>
                        </form>
                    <?php endif; ?>
                </div>
            </details>
        </div>
    </div>
<?php endforeach; ?>

<?php if ($student['deleted_at'] === null): ?>
    <?= pp_open('add', 'Add a fee by hand', 'A fee of this student only: books, a test series, anything outside the batch\'s fee.', $formOpen, 'xwide') ?>
            <form method="post" action="fee_student.php?id=<?= $sid ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="add">
              <div class="pp-body">
                <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
              <div class="pp-cols"><div class="pp-col">
                    <div class="form-group"><label class="form-label" for="a-title">Title</label><input type="text" id="a-title" name="title" class="form-control" maxlength="120" required placeholder="Test series fee, books" value="<?= e($formOpen ? (string)($_POST['title'] ?? '') : '') ?>"></div>
                    <div class="form-group"><label class="form-label" for="a-total">Total (₹)</label><input type="text" id="a-total" name="total" class="form-control" inputmode="decimal" required value="<?= e($formOpen ? (string)($_POST['total'] ?? '') : '') ?>"></div>
              </div><div class="pp-col">
                <?php require __DIR__ . '/../includes/fee_installments_field.php'; ?>
              </div></div>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="fee_student.php?id=<?= $sid ?>">Cancel</a><button type="submit" class="btn btn-primary">Add the fee</button></div>
            </form>
    <?= pp_close() ?>
<?php endif; ?>

<style>
    .inline-details { display: inline-block; }
    .inline-details > summary { list-style: none; display: inline-flex; }
    .inline-details > summary::-webkit-details-marker { display: none; }
    .fee-mini { display: flex; gap: 6px; margin-top: 6px; min-width: 300px; }
</style>

<?php require __DIR__ . '/../includes/footer.php'; ?>
