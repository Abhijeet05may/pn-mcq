<?php
/**
 * Where the student comes back from the gateway (lib/Payments.php):
 * Razorpay by GET, PayU by POST. The gateway's signature is checked here,
 * on the server; the plan starts only if it holds. Needs no session: a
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
$purchase = $pay && $pay['purchase_id'] ? Db::one('SELECT ends_at FROM plan_purchases WHERE id = ?', [(int)$pay['purchase_id']]) : null;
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
            <div class="notice notice-success" role="status">
                <strong><?= e($pay['plan_name']) ?></strong> is on<?= $purchase ? ' until ' . e(date('j M Y, g:i a', strtotime((string)$purchase['ends_at']))) : '' ?>.
                A receipt is on its way to your email.
            </div>
            <p class="alt-link">Payment reference: <strong><?= e($pay['order_ref']) ?></strong></p>
            <a class="btn" href="<?= e(url('student/home.php')) ?>" style="display: block; text-align: center; text-decoration: none; margin-top: 16px;">Go to my dashboard</a>
        <?php elseif ($pay && $pay['status'] === 'created'): ?>
            <div class="header-logo"><h1>Payment being confirmed</h1></div>
            <div class="notice">If money has left your account, your plan starts as soon as the payment company confirms it, usually within a few minutes, and we email you a receipt.</div>
            <p class="alt-link">Payment reference: <strong><?= e($pay['order_ref']) ?></strong></p>
            <a class="btn btn-outline" href="<?= e(url('student/plans.php')) ?>" style="text-decoration: none; margin-top: 16px;">Back to plans</a>
        <?php else: ?>
            <div class="header-logo"><h1>Payment not completed</h1></div>
            <div class="notice notice-error" role="alert">The payment did not go through, so your plan has not changed. If money was taken all the same, it is returned to you automatically by the payment company; if it is not, write to <?= e($officer['email'] ?: 'the institute') ?><?= $pay ? ' with the reference ' . e($pay['order_ref']) : '' ?>.</div>
            <a class="btn" href="<?= e(url('student/plans.php')) ?>" style="display: block; text-align: center; text-decoration: none; margin-top: 16px;">Try again</a>
        <?php endif; ?>
    </div>
    </main>
    <?= entry_foot() ?>
</body>
</html>
