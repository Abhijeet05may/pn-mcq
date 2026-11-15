<?php
// Paying for a plan (migration 026, lib/Payments.php): Razorpay through a
// payment link and PayU through its form, both against stand-ins
// (tools/pay_mock.php), never the real gateways. The plan starts only on a
// signature the server checks, once, at the right amount; the admin's
// pages. Run through the credentials wrapper that points at the mock:
//     php tools/scratch/run_with_mock.php tools/test_payments_http.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public string $location = '';
    public int $status = 0;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    public function raw(string $url, ?array $f = null): string { return $this->go($url, $f, true); }
    private function go(string $p, ?array $f, bool $abs = false): string
    {
        if ($f !== null && !$abs) { $f = captcha_add($this->jar, $p, $f); }
        $c = curl_init($abs ? $p : BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HEADER => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $raw = (string)curl_exec($c);
        $this->status = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
        curl_close($c);
        preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
        $this->location = trim($m[1] ?? '');
        return substr($raw, $hs);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }
function webhook(string $body, string $sig): int
{
    $c = curl_init(BASE . 'pay/webhook.php?g=razorpay');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Razorpay-Signature: ' . $sig]]);
    curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    return $code;
}

if (!PAY_CRED) {
    exit("Run me through tools/scratch/run_with_mock.php, so the gateways are the stand-ins.\n");
}
$keep = [];
foreach (['pay_gateway', 'pay_mode', 'rzp_key_id', 'rzp_key_secret', 'rzp_webhook_secret', 'payu_key', 'payu_salt', 'mail_driver', 'site_address'] as $k) { $keep[$k] = get_setting($k); }
set_setting('mail_driver', 'file');
// Payments started here, from the command line, need the site's address for the way back.
set_setting('site_address', 'http://localhost/pn-mcq');
set_setting('pay_gateway', 'razorpay');
set_setting('pay_mode', 'test');
set_setting('rzp_key_id', 'rzp_test_MOCKKEY123');
set_setting('rzp_key_secret', Secret::encrypt('mocksecret'));
set_setting('rzp_webhook_secret', Secret::encrypt('mockhook'));
$tag = strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5));
$p1 = (int)Db::value("SELECT id FROM plans WHERE seed_key = 'all_tests'");
$p2 = (int)Db::value("SELECT id FROM plans WHERE seed_key = 'all_tests_ai'");
$user = Student::createSelf('ZZ Pay User', "zz.pay.$tag@example.com", null, 'secret12');
$inst = Student::save(0, ['roll_no' => 'ZZQ' . $tag, 'name' => 'ZZ Pay Inst', 'email' => "zz.payi.$tag@example.com", 'is_active' => 1], 'secret1');
consent_ok($user); consent_ok($inst);
$uid = 0;

try {
    check('ready with Razorpay and its keys', Payments::ready() && Payments::gateway() === 'razorpay');
    $b = new Browser();
    $h = $b->get('student/login.php');
    $b->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => Student::find($user)['roll_no'], 'password' => 'secret12']);
    $h = $b->get('student/plans.php');
    check('the Plans page offers Buy now', str_contains($h, 'student/checkout.php?plan=' . $p1) && str_contains($h, 'Buy for ₹250'));
    $h = $b->get('student/checkout.php?plan=' . $p1);
    check('checkout shows the plan, price and the refund rule', str_contains($h, 'Pay ₹250 with Razorpay') && str_contains($h, 'not refunded once it has started') && clean($h));
    $b->post('student/checkout.php', ['_csrf' => Browser::csrf($h), 'plan' => $p1]);
    check('without the tick, nothing starts', !Db::value('SELECT 1 FROM payments WHERE student_id = ?', [$user]));

    // ---- Razorpay: pay and come back ---------------------------------------------------------
    $h = $b->get('student/checkout.php?plan=' . $p1);
    $b->post('student/checkout.php', ['_csrf' => Browser::csrf($h), 'plan' => $p1, 'action' => 'pay', 'agree' => '1']);
    $pay = Db::one('SELECT * FROM payments WHERE student_id = ? ORDER BY id DESC LIMIT 1', [$user]);
    check('a payment row and off to the payment link', $pay && $pay['status'] === 'created' && (int)$pay['amount_paise'] === 25000
        && str_starts_with((string)$pay['gateway_ref'], 'plink_') && str_contains($b->location, 'pay_mock.php?pay=' . $pay['order_ref']), $b->location);
    $b->raw($b->location);                 // the gateway's page sends us back, signed
    $back = $b->location;
    $h = $b->raw($back);
    $pay = Payments::byRef($pay['order_ref']);
    Access::forget();
    check('back on our page: paid, plan on, receipt promised', $pay['status'] === 'paid' && str_contains($h, 'Payment received') && str_contains($h, 'All tests') && clean($h));
    check('the plan runs 28 days, paid ₹250', ($a = Plans::active($user)) && (int)$a['plan_id'] === $p1 && (int)$a['amount_paise'] === 25000 && $a['source'] === 'payment');
    $b->raw($back);
    check('coming back again starts nothing more', (int)Db::value('SELECT COUNT(*) FROM plan_purchases WHERE student_id = ?', [$user]) === 1);
    $h = $b->raw(preg_replace('/razorpay_signature=[0-9a-f]+/', 'razorpay_signature=' . str_repeat('0', 64), $back));
    check('a changed signature is refused', str_contains($h, 'Payment not completed'));

    // ---- the webhook --------------------------------------------------------------------------
    $go = Payments::start($user, $p2);
    $ref = (string)Db::value('SELECT order_ref FROM payments WHERE id = ?', [$go['payment']]);
    check('an order reference is generic (OR…), never one institute\'s initials', preg_match('/^OR\d{6}[0-9A-F]{8}$/', $ref) === 1, $ref);
    $oldRef = 'PN' . substr($ref, 2);
    Db::run('UPDATE payments SET order_ref = ? WHERE id = ?', [$oldRef, $go['payment']]);
    check('a payment made before (PN…) is still found', (Payments::byRef($oldRef)['id'] ?? 0) == $go['payment'] && Payments::byRef('XX' . substr($ref, 2)) === null);
    Db::run('UPDATE payments SET order_ref = ? WHERE id = ?', [$ref, $go['payment']]);
    $body = json_encode(['event' => 'payment_link.paid', 'payload' => [
        'payment_link' => ['entity' => ['id' => 'plink_x', 'reference_id' => $ref]],
        'payment' => ['entity' => ['id' => 'pay_WEBHOOK' . $tag, 'amount' => 30000]]]]);
    check('a webhook with a bad signature: 400', webhook($body, str_repeat('a', 64)) === 400);
    check('a webhook at the wrong amount: taken, no plan', webhook($body, hash_hmac('sha256', $body, 'mockhook')) === 200 && Payments::byRef($ref)['status'] === 'created');
    $body = str_replace('30000', '35000', $body);
    check('the right webhook: plan on, days left added', webhook($body, hash_hmac('sha256', $body, 'mockhook')) === 200 && Payments::byRef($ref)['status'] === 'paid');
    Plans::forget();
    $a = Plans::active($user);
    check('the AI plan now, with the first plan\'s days on top', (int)$a['plan_id'] === $p2 && strtotime($a['ends_at']) > time() + 55 * 86400);
    $go = Payments::start($user, $p1);
    $failRef = (string)Db::value('SELECT order_ref FROM payments WHERE id = ?', [$go['payment']]);
    $b->raw($go['url'] . '&fail=1');
    $h = $b->raw($b->location);
    check('a cancelled payment: failed, plan unchanged', Payments::byRef($failRef)['status'] === 'failed' && str_contains($h, 'Payment not completed'));

    // ---- PayU -----------------------------------------------------------------------------------
    set_setting('pay_gateway', 'payu');
    set_setting('payu_key', 'PAYUKEY');
    set_setting('payu_salt', Secret::encrypt('payusalt'));
    $h = $b->get('student/checkout.php?plan=' . $p1);
    check('PayU asks for a mobile when the account has none', str_contains($h, 'name="phone"') && str_contains($h, 'with PayU'));
    $h = $b->post('student/checkout.php', ['_csrf' => Browser::csrf($h), 'plan' => $p1, 'action' => 'pay', 'agree' => '1', 'phone' => '9876501234']);
    preg_match_all('/name="([a-z0-9]+)" value="([^"]*)"/i', $h, $m);
    $f = array_combine($m[1], array_map('html_entity_decode', $m[2]));
    check('the PayU form goes to PayU, signed', str_contains($h, 'action="http://localhost/pn-mcq/tools/pay_mock.php?payu=1"') && ($f['amount'] ?? '') === '250.00'
        && hash_equals(Payments::payuRequestHash($f, 'payusalt'), $f['hash'] ?? ''));
    $res = ['key' => 'PAYUKEY', 'txnid' => $f['txnid'], 'amount' => '250.00', 'productinfo' => $f['productinfo'], 'firstname' => $f['firstname'],
        'email' => $f['email'], 'udf1' => $f['udf1'], 'udf2' => '', 'udf3' => '', 'udf4' => '', 'udf5' => '', 'status' => 'success', 'mihpayid' => 'PAYU' . $tag];
    $bad = $res + ['hash' => str_repeat('b', 128)];
    $h = (new Browser())->post('pay/return.php?g=payu', $bad);
    check('PayU with a wrong hash: refused', str_contains($h, 'Payment not completed') && Payments::byRef($f['txnid'])['status'] === 'created');
    $res['hash'] = Payments::payuResponseHash($res, 'payusalt');
    $h = (new Browser())->post('pay/return.php?g=payu', $res);     // no session: a cross-site POST
    check('PayU success with its hash: paid, without our cookie', str_contains($h, 'Payment received') && Payments::byRef($f['txnid'])['status'] === 'paid');

    // ---- not for everyone, and the admin's pages ----------------------------------------------------
    $i = new Browser();
    $h = $i->get('student/login.php');
    $i->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => 'ZZQ' . $tag, 'password' => 'secret1']);
    $i->get('student/checkout.php?plan=' . $p1);
    check('an institute student is sent back to Plans', str_contains($i->location, 'plans.php'));
    $pw = 'Py#' . bin2hex(random_bytes(3));
    $uid = Db::insert('admin_users', ['username' => 'zz_pay', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'admin']);
    $s = new Browser();
    $h = $s->get('login.php');
    $s->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_pay', 'password' => $pw]);
    $h = $s->get('admin/payments.php');
    check('Payments lists them, paid and failed', str_contains($h, $ref) && str_contains($h, $failRef) && str_contains($h, 'PayU') && clean($h));
    $pid = (int)Db::value('SELECT id FROM payments WHERE order_ref = ?', [$ref]);
    $s->post('admin/payments.php', ['_csrf' => Browser::csrf($h), 'action' => 'refunded', 'id' => $pid, 'note' => 'Charged twice']);
    check('"Mark refunded" records it', Db::value('SELECT status FROM payments WHERE id = ?', [$pid]) === 'refunded');
    $h = $s->get('admin/payment_settings.php');
    check('the settings page shows the webhook address and hides secrets', str_contains($h, 'pay/webhook.php?g=razorpay') && !str_contains($h, 'mocksecret') && str_contains($h, '…cret') && clean($h));
    $s->post('admin/payment_settings.php', ['_csrf' => Browser::csrf($h), 'pay_gateway' => 'razorpay', 'pay_mode' => 'live', 'rzp_key_id' => 'rzp_test_MOCKKEY123']);
    check('a test key with Live mode is refused', get_setting('pay_mode') === 'test');
    Notify::$allowExampleDomains = true;
    set_setting('pay_gateway', 'razorpay');
    $go = Payments::start($user, $p1);
    $r3 = (string)Db::value('SELECT order_ref FROM payments WHERE id = ?', [$go['payment']]);
    Payments::markPaid($r3, 'pay_R' . $tag, 25000, 'razorpay');
    check('a receipt email, with the reference', str_contains((string)Db::value("SELECT body_text FROM mail_queue WHERE kind = 'receipt' AND ref = ?", ['pay:' . $go['payment']]), $r3));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ([$user, $inst] as $id) {
        Db::run('DELETE FROM mail_queue WHERE ref IN (SELECT CONCAT("pay:", id) FROM payments WHERE student_id = ?)', [$id]);
        Db::run('DELETE FROM payments WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM plan_purchases WHERE student_id = ?', [$id]);
        foreach (['student_sessions', 'student_logins', 'consents'] as $t) Db::run("DELETE FROM $t WHERE student_id = ?", [$id]);
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    if ($uid) Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
    foreach ($keep as $k => $v) { $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, (string)$v); }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
