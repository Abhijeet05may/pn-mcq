<?php
// Institute fees paid online (migration 074, decisions F46, F47), against the
// gateway stand-in (tools/pay_mock.php), never a real one. A student or a
// parent pays one of three sums (next instalment, everything overdue, the
// whole balance), never another child's or a closed account; the money is
// recorded once, with the next receipt number, only on the gateway's
// signature at the right amount (return or webhook, both or twice); a
// cancelled or forged return records nothing; money past the balance is
// kept and listed to return; receipts by email to payer and student; plan
// revenue and the plan payments page leave fee payments out; the admin's
// Paid online tab, a refund (the receipt reversed), a payment the account
// missed put on it; an account with an online payment is not deleted; the
// switch. Run through the credentials wrapper that points at the mock:
//     php tools/scratch/run_with_mock.php tools/test_fees_online.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';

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
    $c = curl_init(str_starts_with($p, 'http') ? $p : BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        $post = captcha_add($jar, $p, $post);
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(.+)$/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'loc' => trim($m[1] ?? '')];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function refused(callable $f, string $needle = ''): bool
{
    try {
        $f();
    } catch (RuntimeException | InvalidArgumentException $e) {
        return $needle === '' || str_contains($e->getMessage(), $needle);
    }
    return false;
}
function webhook(string $ref, string $pid, int $amount): int
{
    $body = json_encode(['event' => 'payment_link.paid', 'payload' => ['payment_link' => ['entity' => ['reference_id' => $ref]], 'payment' => ['entity' => ['id' => $pid, 'amount' => $amount]]]]);
    $c = curl_init(BASE . 'pay/webhook.php?g=razorpay');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Razorpay-Signature: ' . hash_hmac('sha256', $body, 'mockhook')]]);
    curl_exec($c);
    return (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
}
/** The gateway stand-in's page, paid (or cancelled): the signed address back. */
function gatewayBack(string $jar, string $url, bool $cancel = false): string
{
    return http($jar, $url . ($cancel ? '&fail=1' : ''))['loc'];
}

if (!PAY_CRED) {
    exit("Run me through tools/scratch/run_with_mock.php, so the gateway is the stand-in.\n");
}
check('migration 074 has run here', Fees::onlineReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = $students = $parents = $fees = $jars = [];
$saved = [];
foreach (['pay_gateway', 'pay_mode', 'rzp_key_id', 'rzp_key_secret', 'rzp_webhook_secret', 'mail_driver', 'site_address', 'feature_fees', 'fees_online_enabled',
          'feature_parents', 'student_login', 'staff_2step', 'staff_alert_email'] as $k) {
    $saved[$k] = get_setting($k);
}
$counter = Db::value("SELECT value FROM fee_counters WHERE name = 'receipt'");
set_setting('mail_driver', 'file');
set_setting('site_address', 'http://localhost/pn-mcq');
set_setting('pay_gateway', 'razorpay');
set_setting('pay_mode', 'test');
set_setting('rzp_key_id', 'rzp_test_MOCKKEY123');
set_setting('rzp_key_secret', Secret::encrypt('mocksecret'));
set_setting('rzp_webhook_secret', Secret::encrypt('mockhook'));
foreach (['feature_fees', 'fees_online_enabled', 'feature_parents'] as $k) {
    set_setting($k, '1');
}
set_setting('student_login', 'optional');
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
settings_cache(true);
Notify::$allowExampleDomains = true;
$emA = "zz-fo-$tag@example.com";
$emB = "zz-fob-$tag@example.com";
$emP = "zz-fop-$tag@example.com";
$jar = static function () use (&$jars): string {
    return $jars[] = (string)tempnam(sys_get_temp_dir(), 'fo');
};

try {
    $staff['ad'] = Db::insert('admin_users', ['username' => "zz_fo_ad_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ Fo ad', 'role' => ROLE_ADMIN]);
    $admin = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ Fo ad'];
    $students['A'] = $sA = Student::save(0, ['roll_no' => "ZZFO{$TAG}A", 'name' => 'ZZ Fo A', 'email' => $emA, 'phone' => '9810099991', 'is_active' => 1], 'secret123');
    $students['B'] = $sB = Student::save(0, ['roll_no' => "ZZFO{$TAG}B", 'name' => 'ZZ Fo B', 'email' => $emB, 'is_active' => 1], 'secret123');
    foreach ($students as $id) {
        consent_ok($id);
    }
    Guardian::link($admin, $sA, ['name' => 'ZZ Fo Parent', 'email' => $emP, 'phone' => '9810099992', 'relation' => 'father']);
    $parents[] = $pid = (int)Db::value('SELECT parent_id FROM parent_students WHERE student_id = ?', [$sA]);
    $parent = Guardian::find($pid);
    $fees['A'] = $fA = Fees::addManual($admin, $sA, ['title' => "ZZ Fo course $tag", 'total' => '3000', 'label' => ['Term 1', 'Term 2', 'Term 3'],
        'due' => [date('Y-m-d', strtotime('-10 days')), date('Y-m-d', strtotime('+20 days')), date('Y-m-d', strtotime('+50 days'))], 'amount' => ['1000', '1000', '1000']]);
    $fees['B'] = $fB = Fees::addManual($admin, $sB, ['title' => "ZZ Fo B fee $tag", 'total' => '500']);
    $revBefore = Revenue::summary(date('Y-m-d'), date('Y-m-d'), true);

    // ---- what may be paid, and by whom -------------------------------------------------------------
    check('online fees are open', Fees::onlineOn());
    $ch = Fees::payChoices(Fees::account($fA));
    check('three choices, a sum offered once: next (= overdue) and the whole balance', $ch === ['next' => 100000, 'all' => 300000], json_encode($ch));
    check('a parent cannot pay another child\'s fees', refused(fn() => Payments::startFee('parent', $pid, $fB, 'all'), 'not your child'));
    check('a student cannot pay another student\'s fees', refused(fn() => Payments::startFee('student', $sB, $fA, 'all'), 'not yours'));
    check('only a choice offered', refused(fn() => Payments::startFee('student', $sA, $fA, 'overdue'), 'Choose what to pay'));
    check('the office cannot record "online" by hand', refused(fn() => Fees::pay($admin, $fA, ['amount' => '100', 'method' => 'online', 'paid_on' => date('Y-m-d')]), 'how it was paid'));

    // ---- a student pays the next instalment ---------------------------------------------------------------
    $cBefore = (int)Db::value("SELECT value FROM fee_counters WHERE name = 'receipt'");
    $go = Payments::startFee('student', $sA, $fA, 'next');
    $row = Db::one('SELECT * FROM payments WHERE id = ?', [(int)$go['payment']]);
    check('off to the gateway; the row is a fee payment, not a plan\'s', $go['kind'] === 'redirect' && str_contains($go['url'], 'pay_mock.php')
        && (int)$row['student_fee_id'] === $fA && $row['payer_kind'] === 'student' && (int)$row['amount_paise'] === 100000
        && $row['student_id'] === null && $row['plan_id'] === null);
    $js = $jar();
    $back = gatewayBack($js, $go['url']);
    $ret = http($js, $back);
    $fp = Fees::forPayment((int)$row['id']);
    $rec = $fp ? Db::one('SELECT * FROM fee_payments WHERE id = ?', [(int)$fp['id']]) : null;
    check('back from the gateway: recorded with the next receipt number', $rec && $rec['method'] === 'online' && (int)$rec['amount_paise'] === 100000
        && str_starts_with((string)$rec['reference'], 'Razorpay pay_') && (int)Db::value("SELECT value FROM fee_counters WHERE name = 'receipt'") === $cBefore + 1);
    check('the page says so, with the receipt number', $ret['code'] === 200 && str_contains($ret['body'], 'received towards') && str_contains($ret['body'], (string)$rec['receipt_no']));
    http($js, $back);
    check('coming back twice records it once', (int)Db::value('SELECT COUNT(*) FROM fee_payments WHERE payment_id = ?', [(int)$row['id']]) === 1);
    check('the webhook as well: still once', webhook($row['order_ref'], 'pay_x' . $tag, 100000) === 200
        && (int)Db::value('SELECT COUNT(*) FROM fee_payments WHERE student_fee_id = ?', [$fA]) === 1);
    $a = Fees::account($fA);
    check('the account: Term 1 paid, Term 2 next', $a['paid'] === 100000 && ($a['next']['label'] ?? '') === 'Term 2' && $a['overdue'] === 0);

    // ---- a parent pays the rest, the gateway's webhook alone ----------------------------------------------
    check('the choices follow the account', Fees::payChoices($a) === ['next' => 100000, 'all' => 200000]);
    $go2 = Payments::startFee('parent', $pid, $fA, 'all');
    $ref2 = (string)Db::value('SELECT order_ref FROM payments WHERE id = ?', [(int)$go2['payment']]);
    check('the webhook alone records it', webhook($ref2, 'pay_y' . $tag, 200000) === 200 && Fees::account($fA)['balance'] === 0);
    check('nothing left: no choice to pay', Fees::payChoices(Fees::account($fA)) === [] && refused(fn() => Payments::startFee('student', $sA, $fA, 'all'), 'Choose what to pay'));

    // ---- what is refused ------------------------------------------------------------------------------------
    $fees['A2'] = $fA2 = Fees::addManual($admin, $sA, ['title' => "ZZ Fo books $tag", 'total' => '800']);
    $go3 = Payments::startFee('student', $sA, $fA2, 'next');
    $ref3 = (string)Db::value('SELECT order_ref FROM payments WHERE id = ?', [(int)$go3['payment']]);
    webhook($ref3, 'pay_z' . $tag, 100);
    check('a wrong amount records nothing', !Fees::forPayment((int)$go3['payment']) && str_contains((string)Db::value('SELECT error FROM payments WHERE id = ?', [(int)$go3['payment']]), 'does not match'));
    $forged = preg_replace('/razorpay_signature=[0-9a-f]+/', 'razorpay_signature=' . str_repeat('0', 64), gatewayBack($js, $go3['url']));
    http($js, $forged);
    check('a forged return records nothing', !Fees::forPayment((int)$go3['payment']));
    $go4 = Payments::startFee('student', $sA, $fA2, 'next');
    $cn = http($js, gatewayBack($js, $go4['url'], true));
    check('a cancelled payment: failed, nothing recorded', Db::value('SELECT status FROM payments WHERE id = ?', [(int)$go4['payment']]) === 'failed'
        && !Fees::forPayment((int)$go4['payment']) && str_contains($cn['body'], 'not completed'));
    check('an account with an online payment is not deleted', refused(fn() => Fees::delete($admin, $fA2), 'online payment'));
    Fees::setOpen($admin, $fA2, false);
    check('a closed account cannot be paid', refused(fn() => Payments::startFee('student', $sA, $fA2, 'next'), 'closed'));
    Fees::setOpen($admin, $fA2, true);

    // ---- money past the balance is kept ---------------------------------------------------------------------
    $go5 = Payments::startFee('student', $sB, $fB, 'next');
    Fees::pay($admin, $fB, ['amount' => '200', 'method' => 'cash', 'paid_on' => date('Y-m-d')]);
    // Confirmed in this process (as a verified webhook would), so the test addresses' emails are queued.
    Payments::markPaid((string)Db::value('SELECT order_ref FROM payments WHERE id = ?', [(int)$go5['payment']]), 'pay_o' . $tag, 50000, 'razorpay');
    $jb = $jar();
    $b = Fees::account($fB);
    $over = array_column(Fees::overpaid(), 'extra_paise', 'id');
    check('paid online after cash at the office: kept, and listed to return', $b['paid'] === 70000 && $b['overpaid'] === 20000 && (int)($over[$fB] ?? 0) === 20000);
    $l = http($jb, 'student/login.php');
    http($jb, 'student/login.php', ['_csrf' => csrf($l['body']), 'roll_no' => "ZZFO{$TAG}B", 'password' => 'secret123']);
    check('the student sees the extra will be returned', str_contains(http($jb, 'student/fees.php')['body'], 'more than was due has been received'));
    $mail = (string)Db::value("SELECT body_text FROM mail_queue WHERE to_email = ? AND kind = 'receipt' AND ref = ?", [$emB, 'pay:' . $go5['payment']]);
    check('the receipt by email, with its number and the extra', str_contains($mail, (string)Fees::forPayment((int)$go5['payment'])['receipt_no']) && str_contains($mail, 'more than was due'));

    // ---- plan money is separate -----------------------------------------------------------------------------
    $revAfter = Revenue::summary(date('Y-m-d'), date('Y-m-d'), true);
    check('plan revenue leaves fee payments out', json_encode($revAfter) === json_encode($revBefore));
    $ja = $jar();
    $h = http($ja, 'login.php');
    http($ja, 'login.php', ['_csrf' => csrf($h['body']), 'username' => "zz_fo_ad_$tag", 'password' => $pw]);
    check('the plan payments page does not list them', !str_contains(http($ja, 'admin/payments.php')['body'], (string)$row['order_ref']));

    // ---- the admin's Paid online tab ---------------------------------------------------------------------------
    $tab = http($ja, 'admin/fees.php?tab=online');
    check('Paid online lists them, the extra to return, and who paid', $tab['code'] === 200 && str_contains($tab['body'], (string)$row['order_ref'])
        && str_contains($tab['body'], 'More received than due') && str_contains($tab['body'], 'ZZ Fo Parent'));
    $rf = http($ja, 'admin/fees.php?tab=online', ['_csrf' => csrf($tab['body']), 'action' => 'refund', 'payment' => (string)$row['id'], 'reason' => 'rfnd_1 returned']);
    check('a refund reverses the receipt and marks the payment', (bool)Db::value('SELECT 1 FROM fee_payments WHERE reverses_id = ?', [(int)$rec['id']])
        && Db::value('SELECT status FROM payments WHERE id = ?', [(int)$row['id']]) === 'refunded');
    $missing = Db::insert('payments', ['order_ref' => Payments::REF_PREFIX . date('ymd') . strtoupper(bin2hex(random_bytes(4))), 'student_fee_id' => $fA2, 'payer_kind' => 'student', 'payer_id' => $sA,
        'list_paise' => 30000, 'amount_paise' => 30000, 'gateway' => 'razorpay', 'mode' => 'test', 'gateway_payment_id' => 'pay_m' . $tag, 'status' => 'paid',
        'paid_at' => date('Y-m-d H:i:s'), 'error' => 'Paid, but not yet on the fee account: test']);
    $tab = http($ja, 'admin/fees.php?tab=online');
    check('a payment the account missed shows Put on the account', str_contains($tab['body'], 'Put on the account'));
    http($ja, 'admin/fees.php?tab=online', ['_csrf' => csrf($tab['body']), 'action' => 'record', 'payment' => (string)$missing]);
    check('and the office puts it there, once, in Staff activity', (bool)Fees::forPayment($missing) && Db::value('SELECT error FROM payments WHERE id = ?', [$missing]) === null
        && refused(fn() => Fees::recordMissing($admin, $missing), 'already') && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'fees.online_record' AND staff_id = ?", [$staff['ad']]));
    check('a payment not paid cannot be put on an account', refused(fn() => Fees::recordMissing($admin, (int)$go4['payment']), 'not a paid'));

    // ---- the student's page, the switch ----------------------------------------------------------------------
    $jA = $jar();
    $l = http($jA, 'student/login.php');
    http($jA, 'student/login.php', ['_csrf' => csrf($l['body']), 'roll_no' => "ZZFO{$TAG}A", 'password' => 'secret123']);
    $sp = http($jA, 'student/fees.php');
    check('the student\'s fees page offers the choices', str_contains($sp['body'], 'Pay online') && str_contains($sp['body'], 'name="choice" value="next"') && str_contains($sp['body'], 'Pay with Razorpay'));
    $pp = http($jA, 'student/fee_pay.php', ['_csrf' => csrf($sp['body']), 'fee' => (string)$fA2, 'choice' => 'next']);
    check('pressing Pay goes to the gateway', $pp['code'] === 303 && str_contains($pp['loc'], 'pay_mock.php'));
    $go6 = Payments::startFee('parent', $pid, $fA2, 'next');
    Payments::markPaid((string)Db::value('SELECT order_ref FROM payments WHERE id = ?', [(int)$go6['payment']]), 'pay_p' . $tag, 50000, 'razorpay');
    check('a parent pays: the parent and the student both get the receipt', (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'receipt' AND ref = ? AND to_email IN (?, ?)",
        ['pay:' . $go6['payment'], $emP, $emA]) === 2 && Fees::account($fA2)['balance'] === 0);
    $jg = $jar();
    check('a parent\'s pay page needs a parent\'s sign-in', http($jg, 'parent/fee_pay.php', ['fee' => (string)$fA2, 'choice' => 'next'])['code'] === 302);
    set_setting('fees_online_enabled', '0');
    settings_cache(true);
    check('switched off: no Pay button, and no payment starts', !str_contains(http($jA, 'student/fees.php')['body'], 'Pay online')
        && refused(fn() => Payments::startFee('student', $sA, $fA2, 'next'), 'not open'));
    set_setting('fees_online_enabled', '1');
    settings_cache(true);
} finally {
    foreach ($fees as $id) {
        foreach (Db::all('SELECT id FROM payments WHERE student_fee_id = ?', [$id]) as $p) {
            Db::run('DELETE FROM mail_queue WHERE ref = ?', ['pay:' . $p['id']]);
        }
        Db::run('DELETE FROM payments WHERE student_fee_id = ?', [$id]);
        Db::run('DELETE FROM fee_payments WHERE student_fee_id = ?', [$id]);
        Db::run('DELETE FROM student_fees WHERE id = ?', [$id]);
    }
    $counter === null || $counter === false
        ? Db::run("DELETE FROM fee_counters WHERE name = 'receipt'")
        : Db::run("UPDATE fee_counters SET value = ? WHERE name = 'receipt'", [(int)$counter]);
    foreach ($parents as $id) {
        Db::run('DELETE FROM parent_students WHERE parent_id = ?', [$id]);
        Db::run('DELETE FROM parents WHERE id = ?', [$id]);
    }
    foreach ([$emA, $emB, $emP] as $m) {
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$m]);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_fo_ad_$tag"]);
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    settings_cache(true);
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
