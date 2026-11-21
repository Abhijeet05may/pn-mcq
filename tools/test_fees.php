<?php
// Institute fees (migration 055): a batch's fee structure (instalments must
// add up), applied to the batch once per student; payments (never more than
// the balance, a reference for anything but cash) fill instalments in due
// order and get receipt numbers in order; a reversal needs a reason, happens
// once and has its own number; a discount needs a reason, comes off the last
// instalments and cannot go below what is paid; an account with money is
// never deleted, a closed one takes no money; receipts open only to staff of
// the branch, the student and their parent; reminders go once per stage; the
// day book nets reversals; teachers never see fees; the switch closes it.
// Removes everything it made, and puts settings back.
//
//     php tools/test_fees.php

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
function http(string $jar, string $p, $post = null): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post)) {
        $post = http_build_query(captcha_add($jar, $p, $post));
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'loc' => $m[1] ?? ''];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function lastCode(string $to): string
{
    $files = glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $to) . '.eml') ?: [];
    sort($files);
    $f = end($files);
    if (!$f) return '';
    $raw = (string)file_get_contents($f);
    if (preg_match('/text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $m)) {
        $raw = base64_decode(preg_replace('/\s+/', '', $m[1]));
    }
    return preg_match('/\b(\d{6})\b/', $raw, $m) ? $m[1] : '';
}

if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}
check('migration 055 has run here', Fees::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$jars = [];
$pemail = "zz.feeparent.$tag@example.com";
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_fees', 'feature_parents', 'mail_driver', 'mail_host'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_fees', '1');
set_setting('feature_parents', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
settings_cache(true);
$d = static fn(string $rel): string => date('Y-m-d', strtotime($rel));
// The receipt counter is put back afterwards, so a test run leaves no gap on this machine.
$counter = Db::value("SELECT value FROM fee_counters WHERE name = 'receipt'");

try {
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_fe_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ fe $k", 'role' => $role]);
    }
    $b1 = Batch::save(['name' => "ZZ FE1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ FE2 $tag", 'is_active' => 1]);
    $batches = [$b1, $b2];
    Batch::addTeacher($b1, $staff['t'], 0);
    foreach (['A' => $b1, 'B' => $b1, 'C' => $b2] as $x => $b) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZFE{$TAG}$x", 'name' => "ZZ Fe $x", 'email' => "zz.fe.$tag.$x@example.com", 'batch_id' => $b, 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'fe');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_fe_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $student = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'fe');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZFE$TAG$x", 'password' => 'secret123']);
        return $jar;
    };
    $ad = $sign('ad');
    $me = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ fe ad'];

    // ---- a batch's fee -------------------------------------------------------------------------
    $fs = http($ad, 'admin/fee_structures.php');
    check('the fee structures page opens', $fs['code'] === 200 && str_contains($fs['body'], 'New fee for a batch'));
    $post = static fn(array $f) => http($ad, 'admin/fee_structures.php', ['_csrf' => csrf($fs['body']), 'action' => 'save', 'batch_id' => $b1, 'title' => "ZZ annual $tag", 'total' => '30000'] + $f);
    $post(['label' => ['First', 'Second', 'Third'], 'due' => [$d('-1 day'), $d('+3 days'), $d('+40 days')], 'amount' => ['10000', '10000', '9000']]);
    check('instalments that do not add up are refused', !Db::value('SELECT 1 FROM fee_structures WHERE title = ?', ["ZZ annual $tag"]));
    $post(['label' => ['First', 'Second', 'Third'], 'due' => [$d('-1 day'), $d('+3 days'), $d('+40 days')], 'amount' => ['10000', '10,000', '10000']]);
    $sid = (int)Db::value('SELECT id FROM fee_structures WHERE title = ?', ["ZZ annual $tag"]);
    check('a fee structure is made', $sid > 0 && count(Fees::structure($sid)['rows']) === 3 && (int)Fees::structure($sid)['total_paise'] === 3000000);
    $fs = http($ad, 'admin/fee_structures.php');
    http($ad, 'admin/fee_structures.php', ['_csrf' => csrf($fs['body']), 'action' => 'apply', 'id' => $sid]);
    check('applied: each student of the batch gets an account', count(Fees::accountsOf($students['A'])) === 1 && count(Fees::accountsOf($students['B'])) === 1 && !Fees::accountsOf($students['C']));
    check('applying again adds nothing', Fees::applyStructure($me, $sid) === 0);
    $fa = Fees::accountsOf($students['A'])[0];
    check('the first instalment is overdue', $fa['overdue'] === 1000000 && $fa['installments'][0]['state'] === 'overdue');
    $t = $sign('t');
    check('a teacher never sees fees', http($t, 'admin/fees.php')['code'] !== 200);

    // ---- money in -----------------------------------------------------------------------------------
    $fp = http($ad, 'admin/fee_student.php?id=' . $students['A']);
    check('the student\'s fee page opens', $fp['code'] === 200 && str_contains($fp['body'], 'Record money received'));
    $pay = static fn(int $fee, array $f) => http($ad, 'admin/fee_student.php?id=' . $students['A'], ['_csrf' => csrf($fp['body']), 'action' => 'pay', 'fee_id' => $fee, 'paid_on' => date('Y-m-d')] + $f);
    $pay((int)$fa['id'], ['amount' => '30001', 'method' => 'cash']);
    check('more than the balance is refused', !Db::value('SELECT 1 FROM fee_payments WHERE student_fee_id = ?', [(int)$fa['id']]));
    $pay((int)$fa['id'], ['amount' => '12000', 'method' => 'upi', 'reference' => '']);
    check('UPI without a reference is refused', !Db::value('SELECT 1 FROM fee_payments WHERE student_fee_id = ?', [(int)$fa['id']]));
    $pay((int)$fa['id'], ['amount' => '12000', 'method' => 'upi', 'reference' => 'UPI123456']);
    $fa = Fees::accountsOf($students['A'])[0];
    $p1 = $fa['payments'][0] ?? null;
    check('a payment fills instalments in due order', $p1 && $fa['paid'] === 1200000 && $fa['installments'][0]['state'] === 'paid'
        && $fa['installments'][1]['state'] === 'part' && $fa['installments'][1]['paid'] === 200000 && $fa['overdue'] === 0);
    $fb = Fees::accountsOf($students['B'])[0];
    $p2 = Fees::pay($me, (int)$fb['id'], ['amount' => '5000', 'method' => 'cash', 'paid_on' => date('Y-m-d')]);
    $n1 = (int)preg_replace('/\D/', '', (string)$p1['receipt_no']);
    $n2 = (int)preg_replace('/\D/', '', (string)Db::value('SELECT receipt_no FROM fee_payments WHERE id = ?', [$p2]));
    check('receipt numbers run in order', $n2 === $n1 + 1, $n1 . ' then ' . $n2);
    check('each payment is in the staff log', (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'fees.pay' AND staff_id = ?", [$staff['ad']]) === 2);

    // ---- reversing ------------------------------------------------------------------------------------
    $threw = false;
    try {
        Fees::reverse($me, $p2, '');
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    check('a reversal needs a reason', $threw);
    $r2 = Fees::reverse($me, $p2, 'Entered on the wrong student');
    $rev = Db::one('SELECT * FROM fee_payments WHERE id = ?', [$r2]);
    check('a reversal is a new row with its own number', (int)$rev['amount_paise'] === -500000 && (int)$rev['reverses_id'] === $p2
        && (int)preg_replace('/\D/', '', (string)$rev['receipt_no']) === $n2 + 1 && Fees::accountsOf($students['B'])[0]['paid'] === 0);
    $threw = false;
    try {
        Fees::reverse($me, $p2, 'again');
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    check('a payment is reversed once only', $threw);
    check('both stay on the record', (int)Db::value('SELECT COUNT(*) FROM fee_payments WHERE student_fee_id = ?', [(int)$fb['id']]) === 2);

    // ---- discount, close, delete -------------------------------------------------------------------------
    $threw = false;
    try {
        Fees::setDiscount($me, (int)$fa['id'], '5000', '');
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    check('a discount needs a reason', $threw);
    Fees::setDiscount($me, (int)$fa['id'], '5000', 'Sibling');
    $fa = Fees::accountsOf($students['A'])[0];
    check('a discount comes off the last instalment', $fa['payable'] === 2500000 && $fa['installments'][2]['payable'] === 500000 && $fa['balance'] === 1300000);
    $threw = false;
    try {
        Fees::setDiscount($me, (int)$fa['id'], '20000', 'Too much');
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    check('a discount below what is paid is refused', $threw);
    $threw = false;
    try {
        Fees::delete($me, (int)$fa['id']);
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    check('an account with money is never deleted', $threw && Fees::account((int)$fa['id']));
    Fees::setOpen($me, (int)$fa['id'], false);
    $threw = false;
    try {
        Fees::pay($me, (int)$fa['id'], ['amount' => '100', 'method' => 'cash', 'paid_on' => date('Y-m-d')]);
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    check('a closed account takes no money', $threw);
    Fees::setOpen($me, (int)$fa['id'], true);
    $fc = Fees::addManual($me, $students['C'], ['title' => 'ZZ books', 'total' => '1500']);
    check('a fee by hand, one payment due today when no instalments are given', ($a = Fees::account($fc)) && count($a['installments']) === 1 && $a['installments'][0]['due_on'] === date('Y-m-d'));
    Fees::delete($me, $fc);
    check('an account with no money can be deleted', !Fees::account($fc));

    // ---- receipts --------------------------------------------------------------------------------------------
    $rc = http($ad, 'admin/fee_receipt.php?id=' . (int)$p1['id']);
    check('the receipt prints the amount in words', $rc['code'] === 200 && str_contains($rc['body'], 'Twelve thousand rupees only') && str_contains($rc['body'], (string)$p1['receipt_no']));
    check('a reversal prints as a credit note', str_contains(http($ad, 'admin/fee_receipt.php?id=' . $r2)['body'], 'Credit note'));
    $sa = $student('A');
    $sf = http($sa, 'student/fees.php');
    check('the student sees their fees and receipts', $sf['code'] === 200 && str_contains($sf['body'], "ZZ annual $tag") && str_contains($sf['body'], (string)$p1['receipt_no']));
    check('and opens their own receipt', http($sa, 'student/fee_receipt.php?id=' . (int)$p1['id'])['code'] === 200);
    $sb = $student('B');
    check('another student cannot', http($sb, 'student/fee_receipt.php?id=' . (int)$p1['id'])['code'] === 404);
    Guardian::link($me, $students['A'], ['name' => 'ZZ Fee Parent', 'email' => $pemail, 'relation' => 'father']);
    $pj = (string)tempnam(sys_get_temp_dir(), 'fe');
    $jars[] = $pj;
    $lg = http($pj, 'parent/login.php');
    http($pj, 'parent/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $pemail]);
    $cp = http($pj, 'parent/login.php');
    http($pj, 'parent/login.php', ['_csrf' => csrf($cp['body']), 'step' => 'code', 'code' => lastCode($pemail)]);
    check('the parent sees the fees', str_contains(http($pj, 'parent/index.php')['body'], "ZZ annual $tag"));
    check('and opens the child\'s receipt, never another\'s', http($pj, 'parent/fee_receipt.php?id=' . (int)$p1['id'])['code'] === 200
        && http($pj, 'parent/fee_receipt.php?id=' . $p2)['code'] === 404);

    // ---- reminders and lists ------------------------------------------------------------------------------------
    Notify::$allowExampleDomains = true;
    $n = Fees::queueReminders();
    $again = Fees::queueReminders();
    Notify::$allowExampleDomains = false;
    $rows = Db::all("SELECT to_email, subject FROM mail_queue WHERE kind = 'fee_reminder' AND to_email LIKE ?", ["%$tag%"]);
    check('reminders: B overdue yesterday, A and the parent for the next due', $n === count($rows) && $again === 0
        && (bool)array_filter($rows, static fn($r) => str_contains($r['to_email'], ".b@") && str_contains($r['subject'], 'overdue'))
        && (bool)array_filter($rows, static fn($r) => $r['to_email'] === $pemail && str_contains($r['subject'], 'due on')), json_encode($rows));
    $day = Fees::received(date('Y-m-d'), date('Y-m-d'));
    $mine = array_filter($day, static fn($p) => str_contains((string)$p['title'], $tag));
    check('the day book nets reversals', count($mine) === 3 && array_sum(array_column($mine, 'amount_paise')) === 1200000);
    $ov = http($ad, 'admin/fees.php?q=' . urlencode("ZZ Fe"));
    check('the admin\'s list shows the accounts', $ov['code'] === 200 && str_contains($ov['body'], 'ZZ Fe A') && str_contains($ov['body'], 'ZZ Fe B'));
    check('with a CSV', str_starts_with(http($ad, 'admin/fees.php?csv=1&q=' . urlencode("ZZ Fe"))['body'], 'Student,Roll,Fee'));

    set_setting('feature_fees', '0');
    settings_cache(true);
    check('switched off, the fee pages are gone', http($ad, 'admin/fees.php')['code'] === 404 && http($sa, 'student/fees.php')['code'] === 404);
    set_setting('feature_fees', '1');
    settings_cache(true);
} finally {
    $counter === null || $counter === false
        ? Db::run("DELETE FROM fee_counters WHERE name = 'receipt'")
        : Db::run("UPDATE fee_counters SET value = ? WHERE name = 'receipt'", [(int)$counter]);
    foreach ($students as $id) {
        foreach (Db::all('SELECT id FROM student_fees WHERE student_id = ?', [$id]) as $f) {
            Db::run('DELETE FROM fee_payments WHERE student_fee_id = ?', [$f['id']]);
            Db::run('DELETE FROM student_fees WHERE id = ?', [$f['id']]);
        }
        Db::run('DELETE FROM parent_students WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM mail_queue WHERE to_email LIKE ?', ["zz.fe.$tag.%"]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM parents WHERE email = ?', [$pemail]);
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$pemail]);
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$pemail]);
    foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $pemail) . '.eml') ?: [] as $fl) {
        @unlink($fl);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM fee_structures WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_fe_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
