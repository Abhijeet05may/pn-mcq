<?php
// A stand-in for Razorpay, for tools/test_payments_http.php. Never used by
// the app itself; answers this machine only.
//
//   ?rzp=/payment_links (POST)  Razorpay's API: checks the key pair, makes a
//                               "payment link" and returns its id and page.
//   ?pay=<ref>&...       (GET)  The link's page: pays at once (fail=1: the
//                               student cancels) and sends the browser back
//                               to the callback with Razorpay's signed fields.
//   ?payu=1             (POST)  PayU's form target: shows what arrived.
//
// Point the app at it with, in the credentials:
//   'pay' => ['razorpay_api' => '.../tools/pay_mock.php?rzp=', 'payu_url' => '.../tools/pay_mock.php?payu=1']

declare(strict_types=1);

if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}

const MOCK_KEY_ID = 'rzp_test_MOCKKEY123';
const MOCK_SECRET = 'mocksecret';

if (isset($_GET['rzp'])) {
    header('Content-Type: application/json');
    if (($_SERVER['PHP_AUTH_USER'] ?? '') !== MOCK_KEY_ID || ($_SERVER['PHP_AUTH_PW'] ?? '') !== MOCK_SECRET) {
        http_response_code(401);
        exit(json_encode(['error' => ['code' => 'BAD_REQUEST_ERROR', 'description' => 'Authentication failed']]));
    }
    $b = json_decode((string)file_get_contents('php://input'), true) ?: [];
    if ($_GET['rzp'] !== '/payment_links' || !is_int($b['amount'] ?? null) || ($b['currency'] ?? '') !== 'INR' || empty($b['reference_id']) || empty($b['callback_url'])) {
        http_response_code(400);
        exit(json_encode(['error' => ['description' => 'bad request']]));
    }
    $id = 'plink_' . substr(md5((string)$b['reference_id']), 0, 14);
    $page = 'http://localhost/pn-mcq/tools/pay_mock.php?' . http_build_query(['pay' => $b['reference_id'], 'link' => $id, 'cb' => $b['callback_url'], 'amount' => $b['amount']]);
    exit(json_encode(['id' => $id, 'short_url' => $page, 'amount' => $b['amount'], 'reference_id' => $b['reference_id'], 'status' => 'created']));
}

if (isset($_GET['pay'])) {
    $ref = (string)$_GET['pay'];
    $link = (string)$_GET['link'];
    $status = !empty($_GET['fail']) ? 'cancelled' : 'paid';
    $pid = 'pay_' . substr(md5($ref . $status), 0, 14);
    $sig = hash_hmac('sha256', "$link|$ref|$status|$pid", MOCK_SECRET);
    $cb = (string)$_GET['cb'];
    header('Location: ' . $cb . (str_contains($cb, '?') ? '&' : '?') . http_build_query([
        'razorpay_payment_id' => $pid, 'razorpay_payment_link_id' => $link, 'razorpay_payment_link_reference_id' => $ref,
        'razorpay_payment_link_status' => $status, 'razorpay_signature' => $sig]), true, 302);
    exit;
}

if (isset($_GET['payu'])) {
    header('Content-Type: application/json');
    exit(json_encode($_POST));
}

http_response_code(400);
echo 'unknown';
