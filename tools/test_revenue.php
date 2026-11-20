<?php
// The super admin's Revenue page (super/revenue.php, lib/Revenue.php):
// paying users and income count live paid payments only (test mode and
// refunds apart), the best-selling plan is the one paid for most, free
// plans are not sales, new users and those of them who paid, the list of
// payments and its search, and who may open the page. Makes its own plans,
// accounts and payments in March 2020, so real figures never mix in.
//
//     php tools/test_revenue.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

const BASE = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
function http(string $jar, string $p, ?array $post = null): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_FOLLOWLOCATION => 0]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string)curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    return ['body' => $body, 'code' => $code];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function clean(string $h): bool
{
    return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>/', $h);
}

$tag = bin2hex(random_bytes(3));
$planA = Db::insert('plans', ['name' => "ZZ Rev A $tag", 'price_paise' => 25000, 'days' => 28, 'is_active' => 1]);
$planB = Db::insert('plans', ['name' => "ZZ Rev B $tag", 'price_paise' => 35000, 'days' => 28, 'is_active' => 1]);
$students = [];
$mk = static function (string $name, string $made, string $source = 'self') use (&$students, $tag): int {
    $id = Db::insert('students', ['roll_no' => 'ZZR' . $tag . count($students), 'name' => "ZZ $name $tag", 'email' => strtolower($name) . ".$tag@zz.invalid",
        'password_hash' => 'x', 'signup_source' => $source, 'is_active' => 1, 'created_at' => $made]);
    $students[] = $id;
    return $id;
};
// Four users made in March 2020, one made before it, and one institute student.
$u1 = $mk('Asha', '2020-03-02 10:00:00');
$u2 = $mk('Bilal', '2020-03-05 10:00:00');
$u3 = $mk('Chitra', '2020-03-09 10:00:00');
$u4 = $mk('Dev', '2020-03-20 10:00:00');
$old = $mk('Esha', '2019-12-01 10:00:00');
$inst = $mk('Farid', '2020-03-03 10:00:00', 'staff');

$n = 0;
$pay = static function (int $sid, int $plan, int $list, int $amount, string $status, string $mode, string $day) use (&$n, $tag): void {
    Db::insert('payments', ['order_ref' => 'ZZREV' . $tag . ($n++), 'student_id' => $sid, 'plan_id' => $plan, 'list_paise' => $list, 'amount_paise' => $amount,
        'gateway' => 'razorpay', 'mode' => $mode, 'status' => $status, 'paid_at' => $status === 'created' || $status === 'failed' ? null : "$day 12:00:00",
        'created_at' => "$day 11:00:00"]);
};
$pay($u1, $planA, 25000, 25000, 'paid', 'live', '2020-03-02');
$pay($u2, $planA, 25000, 20000, 'paid', 'live', '2020-03-06');   // an offer code took ₹50 off
$pay($old, $planA, 25000, 25000, 'paid', 'live', '2020-03-15');
$pay($u3, $planB, 35000, 35000, 'paid', 'live', '2020-03-10');
$pay($u1, $planB, 35000, 35000, 'paid', 'live', '2020-03-28');   // the same user buys again
$pay($u4, $planB, 35000, 35000, 'refunded', 'live', '2020-03-21');
$pay($u4, $planA, 25000, 25000, 'paid', 'test', '2020-03-22');   // test mode: no money
$pay($u4, $planA, 25000, 25000, 'failed', 'live', '2020-03-23');
$pay($u2, $planB, 35000, 35000, 'paid', 'live', '2020-04-02');   // outside the period
Db::insert('plan_purchases', ['student_id' => $u3, 'plan_id' => $planB, 'starts_at' => '2020-03-12 00:00:00', 'ends_at' => '2020-04-09 00:00:00', 'source' => 'redeem', 'amount_paise' => 0, 'created_at' => '2020-03-12 09:00:00']);
Db::insert('plan_purchases', ['student_id' => $inst, 'plan_id' => $planB, 'starts_at' => '2020-03-13 00:00:00', 'ends_at' => '2020-04-10 00:00:00', 'source' => 'staff', 'amount_paise' => 0, 'created_at' => '2020-03-13 09:00:00']);
Db::insert('plan_purchases', ['student_id' => $inst, 'plan_id' => $planB, 'starts_at' => '2020-03-14 00:00:00', 'ends_at' => '2020-04-11 00:00:00', 'source' => 'staff', 'amount_paise' => 0, 'created_at' => '2020-03-14 09:00:00']);

$from = '2020-03-01';
$to = '2020-03-31';
$suId = 0;
$adId = 0;
try {
    // ---- the figures -------------------------------------------------------------------
    $s = Revenue::summary($from, $to);
    check('paying users: distinct accounts with a live paid payment', $s['payers'] === 4, json_encode($s));
    check('income: live paid only, after the offer code', $s['income'] === 25000 + 20000 + 25000 + 35000 + 35000, (string)$s['income']);
    check('purchases and list price', $s['sales'] === 5 && $s['list'] === 25000 * 3 + 35000 * 2);
    check('the refund is apart', $s['refunds'] === 1 && $s['refunded'] === 35000);
    check('new users: the four users made in March, not the institute student', $s['new_users'] === 4, (string)$s['new_users']);
    check('of them, three paid in March', $s['new_payers'] === 3, (string)$s['new_payers']);
    check('free plans by redeem code and by staff', $s['free_redeem'] === 1 && $s['free_staff'] === 2);
    $t = Revenue::summary($from, $to, true);
    check('with test payments the test one counts', $t['sales'] === 6 && $t['income'] === $s['income'] + 25000 && $t['payers'] === 5);

    $plans = Revenue::byPlan($from, $to);
    check('best seller: A, sold three times', (int)($plans[0]['id'] ?? 0) === $planA && (int)$plans[0]['sales'] === 3 && (int)$plans[0]['income'] === 70000, json_encode($plans));
    check('then B, two sales by two users', (int)($plans[1]['id'] ?? 0) === $planB && (int)$plans[1]['sales'] === 2 && (int)$plans[1]['payers'] === 2);
    check('free plans make no sale', count($plans) === 2);

    $daily = Revenue::daily($from, $to);
    check('by day: income and new users', ($daily['2020-03-06']['income'] ?? 0) === 20000 && ($daily['2020-03-05']['users'] ?? 0) === 1 && !isset($daily['2020-04-02']));

    $list = Revenue::payments($from, $to, false, '', 1, 2);
    check('the list: newest first, in pages', $list['total'] === 5 && $list['pages'] === 3 && count($list['rows']) === 2 && str_starts_with((string)$list['rows'][0]['paid_at'], '2020-03-28'));
    $found = Revenue::payments($from, $to, false, 'Chitra', 1);
    check('the list searches by name', $found['total'] === 1 && (int)$found['rows'][0]['student_id'] === $u3);
    $found = Revenue::payments($from, $to, false, '50%_', 1);
    check('a search with % or _ is taken literally', $found['total'] === 0);

    // ---- the page ----------------------------------------------------------------------
    $pw = 'Rv#' . $tag . 'x1';
    $suId = Db::insert('admin_users', ['username' => 'zz_rev_su_' . $tag, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'superadmin']);
    $adId = Db::insert('admin_users', ['username' => 'zz_rev_ad_' . $tag, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'admin']);
    $su = (string)tempnam(sys_get_temp_dir(), 'c');
    $h = http($su, 'super/login.php')['body'];
    http($su, 'super/login.php', ['_csrf' => csrf($h), 'username' => 'zz_rev_su_' . $tag, 'password' => $pw]);
    $r = http($su, "super/revenue.php?from=$from&to=$to");
    $h = $r['body'];
    check('the super admin opens it', $r['code'] === 200 && clean($h) && str_contains($h, 'Paying users') && str_contains($h, 'Best-selling plan'));
    check('it shows the income and the best seller', str_contains($h, '₹1,400') && str_contains($h, "ZZ Rev A $tag"));
    check('and the payments list', str_contains($h, "ZZ Bilal $tag") && str_contains($h, 'ZZREV' . $tag . '1'));
    check('the test payment is not listed', !str_contains($h, 'ZZREV' . $tag . '6'));
    $h = http($su, "super/revenue.php?from=$from&to=$to&test=1")['body'];
    check('unless test payments are included, with a warning', str_contains($h, 'ZZREV' . $tag . '6') && str_contains($h, 'not real money'));
    check('the menu offers Revenue', str_contains($h, 'superadmin/revenue.php') && str_contains($h, '>Revenue<'));

    $ad = (string)tempnam(sys_get_temp_dir(), 'c');
    $h = http($ad, 'login.php')['body'];
    http($ad, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_rev_ad_' . $tag, 'password' => $pw]);
    $r = http($ad, 'super/revenue.php');
    check('an admin cannot open it', $r['code'] !== 200 || !str_contains($r['body'], 'Paying users'), (string)$r['code']);
    check('nor sees it in the menu', !str_contains(http($ad, 'admin/dashboard.php')['body'], 'super/revenue.php'));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    Db::run("DELETE FROM payments WHERE order_ref LIKE ?", ['ZZREV' . $tag . '%']);
    $in = implode(',', array_fill(0, count($students), '?'));
    Db::run("DELETE FROM plan_purchases WHERE student_id IN ($in)", $students);
    Db::run("DELETE FROM students WHERE id IN ($in)", $students);
    Db::run('DELETE FROM plans WHERE id IN (?, ?)', [$planA, $planB]);
    foreach ([$suId, $adId] as $id) {
        if ($id) {
            Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
        }
    }
    Db::run("DELETE FROM login_attempts WHERE username LIKE ?", ['zz_rev_%']);
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
