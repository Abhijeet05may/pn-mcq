<?php
/**
 * Every payment for a plan (lib/Payments.php): who, which plan, how much,
 * and how it ended. A refund itself is made in the gateway's dashboard;
 * here it is only recorded.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('plans');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'refunded') {
    csrf_check();
    Payments::markRefunded((int)$_POST['id'], (string)($_POST['note'] ?? 'Refunded'), (string)(Auth::user()['name'] ?? 'Admin'));
    flash('Marked as refunded. To take the plan away as well, end it on the student\'s page.');
    redirect('admin/payments.php');
}

$status = (string)($_GET['status'] ?? '');
$where = '1=1';
$params = [];
if (in_array($status, ['created', 'paid', 'failed', 'refunded'], true)) {
    $where = 'pay.status = ?';
    $params[] = $status;
}
$rows = Db::all(
    "SELECT pay.*, p.name AS plan_name, s.name AS student_name, s.roll_no
       FROM payments pay JOIN plans p ON p.id = pay.plan_id LEFT JOIN students s ON s.id = pay.student_id
      WHERE $where ORDER BY pay.id DESC LIMIT 200",
    $params
);
// Plans only: teacher users' products are the super admin's (super/tutor_products.php).
$sum = Db::one("SELECT COUNT(*) n, COALESCE(SUM(amount_paise), 0) total FROM payments WHERE status = 'paid' AND paid_at >= DATE_FORMAT(NOW(), '%Y-%m-01')"
    . (TutorShop::payReady() ? ' AND tutor_id IS NULL' : '') . ' AND plan_id IS NOT NULL');

$pageTitle = 'Payments';
$area      = AREA_ADMIN;
$navKey    = 'payments';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
    <div class="panel-body" style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: center; justify-content: space-between;">
        <div>
            <?php if (!Payments::ready()): ?>
                <span class="pill pill-warn">Online payment is off</span>
            <?php else: ?>
                <span class="pill pill-ok"><?= e(Payments::GATEWAYS[Payments::gateway()]) ?> · <?= Payments::mode() === 'live' ? 'live' : 'test mode' ?></span>
            <?php endif; ?>
            <span class="hint" style="margin-left: var(--space-2);">This month: <?= (int)$sum['n'] ?> paid, <?= e(Plans::money((int)$sum['total'])) ?></span>
        </div>
        <div style="display: flex; gap: var(--space-2);">
            <a class="btn" href="<?= e(url('admin/plans.php')) ?>">Plans</a>
            <?php if (Features::visible('coupons')): ?><a class="btn" href="<?= e(url('admin/coupons.php')) ?>">Offer and redeem codes</a><?php endif; ?>
            <a class="btn btn-primary" href="<?= e(url('admin/payment_settings.php')) ?>">Payment settings</a>
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-body">
        <form method="get" class="filter-bar">
            <div class="form-group">
                <label class="form-label" for="f-st">Status</label>
                <select id="f-st" name="status" class="form-control" onchange="this.form.submit()">
                    <option value="">All</option>
                    <?php foreach (['paid' => 'Paid', 'created' => 'Started, not finished', 'failed' => 'Failed', 'refunded' => 'Refunded'] as $k => $l): ?>
                        <option value="<?= $k ?>" <?= $status === $k ? 'selected' : '' ?>><?= $l ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>When</th><th>Student</th><th>Plan</th><th class="num">Amount</th><th>Status</th><th>Reference</th><th class="actions"></th></tr></thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="7"><div class="empty-state"><strong>No payments yet</strong>They appear here as students pay.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><?= e(fmt_datetime($r['paid_at'] ?? $r['created_at'])) ?></td>
                    <td><?php if ($r['student_name'] !== null): ?><a href="<?= e(url('admin/student_edit.php?id=' . (int)$r['student_id'])) ?>"><?= e($r['student_name']) ?></a><div class="cell-sub"><?= e($r['roll_no']) ?></div><?php else: ?>—<?php endif; ?></td>
                    <td><?= e($r['plan_name']) ?></td>
                    <td class="num-strong"><?= e(Plans::money((int)$r['amount_paise'])) ?><?= (int)$r['amount_paise'] < (int)$r['list_paise'] ? '<div class="cell-sub">of ' . e(Plans::money((int)$r['list_paise'])) . '</div>' : '' ?></td>
                    <td>
                        <?php $pill = ['paid' => 'pill-ok', 'failed' => 'pill-warn', 'refunded' => '', 'created' => ''][$r['status']] ?? ''; ?>
                        <span class="pill <?= $pill ?>"><?= e(['paid' => 'Paid', 'created' => 'Not finished', 'failed' => 'Failed', 'refunded' => 'Refunded'][$r['status']] ?? $r['status']) ?></span>
                        <?= $r['mode'] === 'test' ? '<span class="pill">test</span>' : '' ?>
                        <?php if ($r['error'] || $r['note']): ?><div class="cell-sub"><?= e((string)($r['note'] ?: $r['error'])) ?></div><?php endif; ?>
                    </td>
                    <td><code><?= e($r['order_ref']) ?></code><div class="cell-sub"><?= e(Payments::GATEWAYS[$r['gateway']] ?? $r['gateway']) ?> <?= e((string)$r['gateway_payment_id']) ?></div></td>
                    <td class="actions">
                        <?php if ($r['status'] === 'paid'): ?>
                            <form method="post" action="payments.php" class="inline-form" onsubmit="var n = prompt('A note for the record (refund id, reason):', 'Refunded'); if (n === null) return false; this.note.value = n; return true;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="refunded">
                                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                <input type="hidden" name="note" value="Refunded">
                                <button type="submit" class="btn btn-sm">Mark refunded</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
