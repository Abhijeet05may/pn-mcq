<?php
/**
 * The gateway's own message that a payment is done (lib/Payments.php), so
 * a plan starts even when the student closes the page before coming back.
 * Razorpay: the body signed with the webhook secret (X-Razorpay-Signature).
 * PayU: the same fields as its return, with its hash. No session, no CSRF:
 * the signature is the proof. Answers 200 once handled, so it is not sent
 * again; 400 for anything that does not check out.
 */
require_once __DIR__ . '/../config/config.php';

header('Content-Type: text/plain');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('POST only');
}
$g = (string)($_GET['g'] ?? '');
try {
    if ($g === 'razorpay') {
        $ok = Payments::razorpayWebhook((string)file_get_contents('php://input'), (string)($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? ''));
    } elseif ($g === 'payu') {
        $ok = Payments::payuResult($_POST) !== null;
    } else {
        $ok = false;
    }
} catch (Throwable $e) {
    error_log('Payment webhook: ' . $e->getMessage());
    http_response_code(500);
    exit('error');
}
http_response_code($ok ? 200 : 400);
echo $ok ? 'ok' : 'rejected';
