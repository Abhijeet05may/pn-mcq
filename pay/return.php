<?php
/**
 * Where the student comes back from the gateway (lib/Payments.php):
 * Razorpay by GET, PayU by POST. The gateway's signature is checked here,
 * on the server; the plan starts (or the fees are recorded) only if it holds. Needs no session: a
 * cross-site POST from PayU arrives without our cookie.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/entry_shell.php';

$g = (string)($_GET['g'] ?? '');
$pay = null;
try {
    if ($g === 'razorpay') {
        $pay = Payments::razorpayReturn($_GET);
    } elseif ($g === 'payu' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $pay = Payments::payuResult($_POST);
    }
} catch (Throwable $e) {
    error_log('Payment return: ' . $e->getMessage());
}
// A teacher user's payment (migration 065) starts a product, not a plan, and goes back to their own pages.
$forTutor = $pay && !empty($pay['tutor_id']);
if ($forTutor) {
    $tp = Db::one('SELECT ends_on FROM tutor_purchases WHERE payment_id = ?', [(int)$pay['id']]);
    $purchase = $tp ? ['ends_at' => $tp['ends_on'] . ' 23:59:59'] : null;
} else {
    $purchase = $pay && $pay['purchase_id'] ? Db::one('SELECT ends_at FROM plan_purchases WHERE id = ?', [(int)$pay['purchase_id']]) : null;
}
$home = $forTutor ? url('tutor/index.php') : url('student/home.php');
// A teacher goes on to their first paper, or to download the ones they have (1.78.0): Home shows what the purchase gives.
$tutorHasPapers = $forTutor && (bool)Db::value("SELECT 1 FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ? LIMIT 1", [(int)$pay['tutor_id']]);
$shop = $forTutor ? url('tutor/products.php') : url('student/plans.php');
// Institute fees paid online (migration 074): back to the fees, with the receipt number.
$forFee = $pay && !empty($pay['student_fee_id']);
$feePaid = null;
$acct = null;
if ($forFee) {
    $feePaid = Fees::forPayment((int)$pay['id']);
    $acct = Fees::account((int)$pay['student_fee_id']);
    $home = $shop = $pay['payer_kind'] === 'parent' ? url('parent/index.php?child=' . (int)($acct['student_id'] ?? 0)) : url('student/fees.php');
}
$officer = Privacy::officer();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>Payment - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-entry.css')) ?>">
    <?= entry_head() ?>
</head>
<body class="s-themed">
    <?= entry_top() ?>
    <main class="entry-main">
    <div class="card">
        <?php if ($pay && $pay['status'] === 'paid'): ?>
            <div class="header-logo"><h1>Payment received</h1></div>
            <?php if ($forFee): ?>
                <div class="notice notice-success" role="status">
                    <strong><?= e(Fees::money((int)$pay['amount_paise'])) ?></strong> received towards <?= e((string)($acct['title'] ?? 'the fees')) ?>.
                    <?= $feePaid ? 'Receipt ' . e((string)$feePaid['receipt_no']) . ' is on its way to your email.' : 'It goes on the fee account shortly, and the receipt follows by email.' ?>
                </div>
            <?php else: ?>
            <div class="notice notice-success" role="status">
                <strong><?= e($pay['plan_name']) ?></strong> is on<?= $purchase ? ' until ' . e(date('j M Y, g:i a', strtotime((string)$purchase['ends_at']))) : '' ?>.
                A receipt is on its way to your email.
            </div>
            <?php endif; ?>
            <p class="alt-link">Payment reference: <strong><?= e($pay['order_ref']) ?></strong></p>
            <a class="btn" href="<?= e($home) ?>" style="display: block; text-align: center; text-decoration: none; margin-top: 16px;"><?= $forFee ? 'Back to fees' : ($forTutor ? ($tutorHasPapers ? 'Download your papers' : 'Make your first paper') : 'Go to my dashboard') ?></a>
        <?php elseif ($pay && $pay['status'] === 'created'): ?>
            <div class="header-logo"><h1>Payment being confirmed</h1></div>
            <div class="notice">If money has left your account, <?= $forFee ? 'it goes on the fee account' : ($forTutor ? 'it starts' : 'your plan starts') ?> as soon as the payment company confirms it, usually within a few minutes, and we email you a receipt.</div>
            <p class="alt-link">Payment reference: <strong><?= e($pay['order_ref']) ?></strong></p>
            <a class="btn btn-outline" href="<?= e($shop) ?>" style="text-decoration: none; margin-top: 16px;"><?= $forFee ? 'Back to fees' : ($forTutor ? 'Back to products' : 'Back to plans') ?></a>
        <?php else: ?>
            <div class="header-logo"><h1>Payment not completed</h1></div>
            <div class="notice notice-error" role="alert">The payment did not go through, so nothing has changed on your account. If money was taken all the same, it is returned to you automatically by the payment company; if it is not, write to <?= e($officer['email'] ?: 'the institute') ?><?= $pay ? ' with the reference ' . e($pay['order_ref']) : '' ?>.</div>
            <a class="btn" href="<?= e($shop) ?>" style="display: block; text-align: center; text-decoration: none; margin-top: 16px;">Try again</a>
        <?php endif; ?>
    </div>
    </main>
    <?= entry_foot() ?>
</body>
</html>
