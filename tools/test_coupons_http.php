<?php
// Offer codes and redeem codes (migration 027, lib/Coupons.php): the rules
// a code must pass, the price at checkout, a use counted once paid, a code
// that leaves nothing to pay, redeem codes made once and kept only as
// hashes, wrong tries locked out, and the admin's page. Payments go to the
// stand-in gateway:
//     php tools/scratch/run_with_mock.php tools/test_coupons_http.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public string $location = '';
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        if ($f !== null) { $f = captcha_add($this->jar, $p, $f); }
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HEADER => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $raw = (string)curl_exec($c);
        $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
        curl_close($c);
        preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
        $this->location = trim($m[1] ?? '');
        return substr($raw, $hs);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }

if (!PAY_CRED) {
    exit("Run me through tools/scratch/run_with_mock.php.\n");
}
$keep = [];
foreach (['pay_gateway', 'pay_mode', 'rzp_key_id', 'rzp_key_secret', 'rzp_webhook_secret', 'site_address'] as $k) { $keep[$k] = get_setting($k); }
set_setting('pay_gateway', 'razorpay');
set_setting('pay_mode', 'test');
set_setting('rzp_key_id', 'rzp_test_MOCKKEY123');
set_setting('rzp_key_secret', Secret::encrypt('mocksecret'));
set_setting('site_address', 'http://localhost/pn-mcq');
$tag = strtoupper(substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ'), 0, 5));
$p1 = (int)Db::value("SELECT id FROM plans WHERE seed_key = 'all_tests'");
$p2 = (int)Db::value("SELECT id FROM plans WHERE seed_key = 'all_tests_ai'");
$user = Student::createSelf('ZZ Coupon User', "zz.cpn.$tag@example.com", null, 'secret12');
consent_ok($user);
$plan1 = Plans::find($p1);
$coupons = []; $uid = 0;

try {
    // ---- the rules -------------------------------------------------------------------------
    try { Coupons::save(0, ['code' => 'AB', 'kind' => 'percent', 'value' => '10', 'per_student' => 1], 't'); check('a two-letter code is refused', false); } catch (RuntimeException) { check('a two-letter code is refused', true); }
    try { Coupons::save(0, ['code' => "ZZBAD$tag", 'kind' => 'percent', 'value' => '150', 'per_student' => 1], 't'); check('150% off is refused', false); } catch (RuntimeException) { check('150% off is refused', true); }
    $coupons[] = $pct = Coupons::save(0, ['code' => "zz-ten-$tag", 'kind' => 'percent', 'value' => '20', 'per_student' => 1, 'is_active' => 1], 't');
    $coupons[] = $flat = Coupons::save(0, ['code' => "ZZFLAT$tag", 'kind' => 'flat', 'value' => '100', 'plan_ids' => [$p2], 'per_student' => 1, 'is_active' => 1], 't');
    $coupons[] = $old = Coupons::save(0, ['code' => "ZZOLD$tag", 'kind' => 'percent', 'value' => '50', 'ends' => date('Y-m-d', time() - 86400), 'per_student' => 1, 'is_active' => 1], 't');
    $coupons[] = $free = Coupons::save(0, ['code' => "ZZFREE$tag", 'kind' => 'percent', 'value' => '100', 'max_uses' => '1', 'per_student' => 1, 'is_active' => 1], 't');
    check('codes are stored in capitals, letters and digits only', Db::value('SELECT code FROM coupons WHERE id = ?', [$pct]) === "ZZTEN$tag");
    $a = Coupons::apply("zzten$tag", $plan1, $user);
    check('20% off ₹250 is ₹200', $a['price'] === 20000 && $a['saved'] === 5000);
    check('₹100 off the AI plan is ₹250', Coupons::apply("ZZFLAT$tag", Plans::find($p2), $user)['price'] === 25000);
    $why = static function (string $code, array $plan) use ($user): string { try { Coupons::apply($code, $plan, $user); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } };
    check('a code for another plan is refused', str_contains($why("ZZFLAT$tag", $plan1), 'not for this plan'));
    check('an ended code is refused', str_contains($why("ZZOLD$tag", $plan1), 'ended'));
    check('an unknown code is refused', str_contains($why('NOSUCHCODE', $plan1), 'not one of ours'));

    // ---- at checkout --------------------------------------------------------------------------
    $b = new Browser();
    $h = $b->get('student/login.php');
    $b->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => Student::find($user)['roll_no'], 'password' => 'secret12']);
    $h = $b->get('student/checkout.php?plan=' . $p1);
    $h = $b->post('student/checkout.php', ['_csrf' => Browser::csrf($h), 'plan' => $p1, 'coupon' => "zzten$tag", 'action' => 'apply']);
    check('"Apply" shows the new price and the saving', str_contains($h, '₹200') && str_contains($h, 'you save ₹50') && clean($h));
    $b->post('student/checkout.php', ['_csrf' => Browser::csrf($h), 'plan' => $p1, 'coupon' => "ZZTEN$tag", 'action' => 'pay', 'agree' => '1']);
    $pay = Db::one('SELECT * FROM payments WHERE student_id = ? ORDER BY id DESC LIMIT 1', [$user]);
    check('the payment asks ₹200, with the coupon noted', $pay && (int)$pay['amount_paise'] === 20000 && (int)$pay['coupon_id'] === $pct && (int)$pay['list_paise'] === 25000);
    check('no use counted before the money arrives', !Db::value('SELECT 1 FROM coupon_uses WHERE coupon_id = ?', [$pct]));
    Payments::markPaid($pay['order_ref'], 'pay_C' . $tag, 20000, 'razorpay');
    check('paid: the use is counted, ₹50 saved', (int)Db::value('SELECT saved_paise FROM coupon_uses WHERE coupon_id = ? AND student_id = ?', [$pct, $user]) === 5000);
    check('the same student cannot use it twice', str_contains($why("ZZTEN$tag", $plan1), 'already used'));
    $h = $b->get('student/checkout.php?plan=' . $p2);
    $b->post('student/checkout.php', ['_csrf' => Browser::csrf($h), 'plan' => $p2, 'coupon' => "ZZFREE$tag", 'action' => 'pay', 'agree' => '1']);
    Plans::forget();
    check('a 100% code starts the plan with no payment', str_contains($b->location, 'home.php') && (int)Plans::active($user)['plan_id'] === $p2
        && (int)Db::value('SELECT COUNT(*) FROM payments WHERE student_id = ?', [$user]) === 1);
    check('and it is used up for everyone (1 use in all)', str_contains($why("ZZFREE$tag", $plan1), 'used up'));

    // ---- an offer code typed on the redeem page ------------------------------------------------------
    $h = $b->get('student/redeem.php');
    $b->post('student/redeem.php', ['_csrf' => Browser::csrf($h), 'code' => "zzflat$tag"]);
    check('an offer code on the redeem page goes to the plans, not counted as wrong',
        str_contains($b->location, "plans.php?offer=ZZFLAT$tag") && Coupons::redeemFails($user) === 0);
    $h = $b->get("student/plans.php?offer=ZZFLAT$tag");
    check('the plans page shows the price with the code, on the plans it is for', str_contains($h, "is an offer code")
        && str_contains($h, "Buy for ₹250 with ZZFLAT$tag") && str_contains($h, 'checkout.php?plan=' . $p2 . '&amp;coupon=ZZFLAT' . $tag)
        && !str_contains($h, 'checkout.php?plan=' . $p1 . '&amp;coupon=') && clean($h));
    $h = $b->get('student/checkout.php?plan=' . $p2 . '&coupon=ZZFLAT' . $tag);
    check('checkout opens with it applied', str_contains($h, "Code ZZFLAT$tag applied: you save ₹100") && clean($h));
    $h = $b->get('student/plans.php?offer=NOSUCHCODE');
    check('a code that fits no plan says why', str_contains($h, 's-note bad') && clean($h));

    // ---- online payment not set up: a code that covers the price still works ----------------------------
    $coupons[] = Coupons::save(0, ['code' => "ZZGIFT$tag", 'kind' => 'percent', 'value' => '100', 'per_student' => 1, 'is_active' => 1], 't');
    set_setting('pay_gateway', '');
    $h = $b->get('student/plans.php');
    check('payment off: each plan still offers a code', str_contains($h, 'Online payment opens soon') && str_contains($h, 'use a code') && clean($h));
    $h = $b->get('student/checkout.php?plan=' . $p1);
    check('and checkout has no Pay button, only the note', !str_contains($h, 'value="pay"') && str_contains($h, 'Online payment opens soon'));
    $h = $b->get("student/plans.php?offer=ZZGIFT$tag");
    check('a 100% code shows "Get it free"', str_contains($h, "Get it free with ZZGIFT$tag"));
    $h = $b->get('student/checkout.php?plan=' . $p1 . '&coupon=ZZGIFT' . $tag);
    $b->post('student/checkout.php', ['_csrf' => Browser::csrf($h), 'plan' => $p1, 'coupon' => "ZZGIFT$tag", 'action' => 'pay', 'agree' => '1']);
    check('and starts the plan with payment off', str_contains($b->location, 'home.php')
        && (bool)Db::value('SELECT 1 FROM coupon_uses WHERE coupon_id = ? AND student_id = ?', [end($coupons), $user]));
    set_setting('pay_gateway', 'razorpay');
    Plans::forget();

    // ---- redeem codes -------------------------------------------------------------------------------
    $codes = Coupons::makeRedeem($p1, 3, 5, "ZZ batch $tag", null, 'test');
    check('three codes, readable, none stored as typed', count($codes) === 3 && preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $codes[0])
        && !Db::value('SELECT 1 FROM redeem_codes WHERE code_hash = ? OR code_hint = ?', [$codes[0], $codes[0]]));
    $h = $b->get('student/redeem.php');
    $b->post('student/redeem.php', ['_csrf' => Browser::csrf($h), 'code' => 'AAAA-BBBB-CCCC']);
    check('a wrong code is refused and counted', Coupons::redeemFails($user) === 1);
    $h = $b->get('student/redeem.php');
    $b->post('student/redeem.php', ['_csrf' => Browser::csrf($h), 'code' => strtolower($codes[0])]);
    Plans::forget();
    $act = Plans::active($user);
    check('the right code (any case, dashes or not) starts its plan, 5 days plus what was left', str_contains($b->location, 'home.php') && (int)$act['plan_id'] === $p1
        && $act['source'] === 'redeem' && strtotime($act['ends_at']) > time() + 30 * 86400);
    $h = $b->get('student/redeem.php');
    $h = $b->post('student/redeem.php', ['_csrf' => Browser::csrf($h), 'code' => $codes[0]]);
    check('a used code is refused', str_contains($h, 'already been used'));
    Db::run('UPDATE redeem_codes SET revoked_at = NOW() WHERE batch_label = ? AND used_at IS NULL', ["ZZ batch $tag"]);
    $h = $b->get('student/redeem.php');
    $h = $b->post('student/redeem.php', ['_csrf' => Browser::csrf($h), 'code' => $codes[1]]);
    check('a cancelled code is refused', str_contains($h, 'cancelled'));
    for ($i = 0; $i < Coupons::MAX_REDEEM_FAILS; $i++) { Db::insert('login_attempts', ['username' => 'redeem:' . $user, 'ip_address' => '127.0.0.1']); }
    $h = $b->get('student/redeem.php');
    $h = $b->post('student/redeem.php', ['_csrf' => Browser::csrf($h), 'code' => $codes[2]]);
    check('after ten wrong codes a day, no more tries', str_contains($h, 'Too many wrong codes'));

    // ---- the admin's page -------------------------------------------------------------------------------
    $pw = 'Cp#' . bin2hex(random_bytes(3));
    $uid = Db::insert('admin_users', ['username' => 'zz_cpn', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'admin']);
    $s = new Browser();
    $h = $s->get('login.php');
    $s->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_cpn', 'password' => $pw]);
    $h = $s->get('admin/coupons.php');
    check('the page lists the codes with their uses', str_contains($h, "ZZTEN$tag") && str_contains($h, '1 / 1') && clean($h));
    $s->post('admin/coupons.php', ['_csrf' => Browser::csrf($h), 'action' => 'coupon', 'id' => 0, 'code' => "zzweb$tag", 'kind' => 'flat', 'value' => '50', 'per_student' => '2', 'is_active' => '1']);
    $web = (int)Db::value('SELECT id FROM coupons WHERE code = ?', ["ZZWEB$tag"]);
    if ($web) $coupons[] = $web;
    check('adding a code from the page', $web > 0 && (int)Db::value('SELECT value FROM coupons WHERE id = ?', [$web]) === 5000);
    $h = $s->get('admin/coupons.php');
    $s->post('admin/coupons.php', ['_csrf' => Browser::csrf($h), 'action' => 'redeem', 'plan_id' => $p2, 'count' => '2', 'label' => "ZZ web $tag"]);
    $h = $s->get('admin/coupons.php');
    preg_match_all('/[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}/', $h, $m);
    check('made codes are shown once, with a warning', count(array_unique($m[0])) === 2 && str_contains($h, 'not shown again'));
    $csv = $s->get('admin/coupons.php?download=1');
    check('the CSV has them', str_contains($csv, $m[0][0]) && str_contains($csv, 'All tests + AI teacher'));
    $h = $s->get('admin/coupons.php');
    check('and neither page nor CSV shows them again', !str_contains($h, $m[0][0]) && !str_contains($s->get('admin/coupons.php?download=1'), $m[0][0]));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run('DELETE FROM coupon_uses WHERE student_id = ?', [$user]);
    foreach ($coupons as $id) Db::run('DELETE FROM coupons WHERE id = ?', [$id]);
    Db::run('DELETE FROM redeem_codes WHERE batch_label IN (?, ?)', ["ZZ batch $tag", "ZZ web $tag"]);
    Db::run('DELETE FROM login_attempts WHERE username = ?', ['redeem:' . $user]);
    Db::run('DELETE FROM mail_queue WHERE ref IN (SELECT CONCAT("pay:", id) FROM payments WHERE student_id = ?)', [$user]);
    Db::run('DELETE FROM payments WHERE student_id = ?', [$user]);
    Db::run('DELETE FROM plan_purchases WHERE student_id = ?', [$user]);
    foreach (['student_sessions', 'student_logins', 'consents'] as $t) Db::run("DELETE FROM $t WHERE student_id = ?", [$user]);
    Db::run('DELETE FROM students WHERE id = ?', [$user]);
    if ($uid) Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
    foreach ($keep as $k => $v) { $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, (string)$v); }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
