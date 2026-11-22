<?php
// Late fees (migration 075, decision F48): a structure's rule is copied to
// each account made from it; a fixed late fee is added once per instalment
// still owed more than its days after the due date, up to the account's
// most, and never twice; an instalment paid in time, a closed account or an
// account with no rule gets none; late fees are part of what is payable and
// are filled in date order with the instalments; a waiver needs a reason,
// once, and keeps both entries; the reminder warns of a late fee to come;
// the student and the admin see them. Removes what it made.
//
//     php tools/test_late_fee.php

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
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        $post = captcha_add($jar, $p, $post);
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs)];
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
$day = static fn(int $n): string => date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days'));

check('migration 075 has run here', Fees::lateReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = $students = $parents = $batches = $jars = [];
$saved = [];
foreach (['feature_fees', 'fees_online_enabled', 'feature_parents', 'student_login', 'staff_2step', 'staff_alert_email'] as $k) {
    $saved[$k] = get_setting($k);
}
$counter = Db::value("SELECT value FROM fee_counters WHERE name = 'receipt'");
set_setting('feature_fees', '1');
set_setting('fees_online_enabled', '0');
set_setting('feature_parents', '1');
set_setting('student_login', 'optional');
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
settings_cache(true);
Notify::$allowExampleDomains = true;
$emA = "zz-lf-$tag@example.com";
$emP = "zz-lfp-$tag@example.com";
$jar = static function () use (&$jars): string {
    return $jars[] = (string)tempnam(sys_get_temp_dir(), 'lf');
};

try {
    $staff['ad'] = Db::insert('admin_users', ['username' => "zz_lf_ad_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ Lf ad', 'role' => ROLE_ADMIN]);
    $admin = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ Lf ad'];
    $batches[] = $b1 = Batch::save(['name' => "ZZ LF $tag", 'is_active' => 1]);
    $students['A'] = $sA = Student::save(0, ['roll_no' => "ZZLF{$TAG}A", 'name' => 'ZZ Lf A', 'email' => $emA, 'batch_id' => $b1, 'is_active' => 1], 'secret123');
    $students['B'] = $sB = Student::save(0, ['roll_no' => "ZZLF{$TAG}B", 'name' => 'ZZ Lf B', 'batch_id' => $b1, 'is_active' => 1], 'secret123');
    foreach ($students as $id) {
        consent_ok($id);
    }
    Guardian::link($admin, $sA, ['name' => 'ZZ Lf Parent', 'email' => $emP, 'phone' => '9810011221', 'relation' => 'mother']);
    $parents[] = (int)Db::value('SELECT parent_id FROM parent_students WHERE student_id = ?', [$sA]);

    // ---- the rule ---------------------------------------------------------------------------------------
    check('a most below one late fee is refused', refused(fn() => Fees::parseLateRule(['late_fee' => '100', 'late_days' => '3', 'late_cap' => '50']), 'at least one'));
    check('days beyond a year are refused', refused(fn() => Fees::parseLateRule(['late_fee' => '100', 'late_days' => '400']), 'whole number'));
    check('no fee typed: no late fee', Fees::parseLateRule(['late_fee' => '', 'late_days' => '3']) === ['late_grace_days' => null, 'late_fee_paise' => null, 'late_cap_paise' => null]);
    $st = Fees::saveStructure($admin, ['batch_id' => $b1, 'title' => "ZZ Lf course $tag", 'total' => '3000', 'label' => ['Term 1', 'Term 2', 'Term 3'],
        'due' => [$day(-10), $day(-2), $day(30)], 'amount' => ['1000', '1000', '1000'], 'late_fee' => '100', 'late_days' => '3', 'late_cap' => '150']);
    check('the structure keeps the rule', (int)Fees::structure($st)['late_fee_paise'] === 10000 && (int)Fees::structure($st)['late_cap_paise'] === 15000);
    check('applied to the batch\'s students', Fees::applyStructure($admin, $st) === 2);
    $fA = (int)Db::value('SELECT id FROM student_fees WHERE student_id = ? AND structure_id = ?', [$sA, $st]);
    $fB = (int)Db::value('SELECT id FROM student_fees WHERE student_id = ? AND structure_id = ?', [$sB, $st]);
    $a = Fees::account($fA);
    check('each account copies the rule', (int)$a['late_fee_paise'] === 10000 && (int)$a['late_grace_days'] === 3 && (int)$a['late_cap_paise'] === 15000
        && Fees::lateRuleText($a) === '₹100 on each instalment still unpaid 3 days after its due date, at most ₹150 in all');

    // ---- charging --------------------------------------------------------------------------------------------
    Fees::applyLateFees();
    $a = Fees::account($fA);
    check('an instalment 10 days late is charged; one 2 days late (3 allowed) is not', count($a['charges']) === 1 && $a['charges'][0]['label'] === 'Late fee: Term 1'
        && (int)$a['charges'][0]['amount_paise'] === 10000);
    Fees::applyLateFees();
    check('running again charges nothing twice', (int)Db::value('SELECT COUNT(*) FROM fee_charges WHERE student_fee_id = ?', [$fA]) === 1);
    check('the late fee is part of what is payable and overdue', $a['late_total'] === 10000 && $a['payable'] === 310000 && $a['overdue'] === 210000 && $a['balance'] === 310000);
    Db::run("UPDATE fee_installments SET due_on = ? WHERE student_fee_id = ? AND label = 'Term 2'", [$day(-5), $fA]);
    Fees::applyLateFees();
    $a = Fees::account($fA);
    check('the next is cut to the most per account (₹50)', count($a['charges']) === 2 && (int)$a['charges'][1]['amount_paise'] === 5000 && $a['late_total'] === 15000);
    Db::run("UPDATE fee_installments SET due_on = ? WHERE student_fee_id = ? AND label = 'Term 3'", [$day(-8), $fA]);
    Fees::applyLateFees();
    check('at the most, nothing more is added', count(Fees::account($fA)['charges']) === 2);
    Db::run("UPDATE fee_installments SET due_on = ? WHERE student_fee_id = ? AND label = 'Term 3'", [$day(30), $fA]);

    // ---- paying fills them in date order ----------------------------------------------------------------------
    Fees::pay($admin, $fA, ['amount' => '1000', 'method' => 'cash', 'paid_on' => date('Y-m-d')]);
    $a = Fees::account($fA);
    check('₹1000 pays Term 1; Term 2 comes next', $a['installments'][0]['state'] === 'paid' && ($a['next']['label'] ?? '') === 'Term 2');
    Fees::pay($admin, $fA, ['amount' => '1050', 'method' => 'cash', 'paid_on' => date('Y-m-d')]);
    $a = Fees::account($fA);
    check('then Term 2, then the first late fee in part', $a['installments'][1]['state'] === 'paid' && $a['charges'][0]['paid'] === 5000 && $a['charges'][0]['owed'] === 5000
        && ($a['next']['label'] ?? '') === 'Late fee: Term 1');
    check('the online choices count late fees', Fees::payChoices($a)['all'] === $a['balance'] && $a['balance'] === 110000);
    $rid = (int)Db::value('SELECT MAX(id) FROM fee_payments WHERE student_fee_id = ?', [$fA]);
    check('a receipt counts them in what is left', (int)Fees::receipt($rid)['balance_after'] === 110000);

    // ---- waiving -------------------------------------------------------------------------------------------------
    $c2 = (int)$a['charges'][1]['id'];
    check('a waiver needs a reason', refused(fn() => Fees::waive($admin, $c2, ''), 'why'));
    Fees::waive($admin, $c2, 'First time late, let off');
    $a = Fees::account($fA);
    check('waived: both entries stay, nothing owed on it', (int)Db::value('SELECT COUNT(*) FROM fee_charges WHERE student_fee_id = ?', [$fA]) === 3
        && $a['charges'][1]['waived'] && $a['charges'][1]['payable'] === 0 && $a['late_total'] === 10000 && $a['balance'] === 105000);
    check('once only, and in Staff activity', refused(fn() => Fees::waive($admin, $c2, 'again'), 'already waived')
        && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'fees.waive' AND staff_id = ?", [$staff['ad']]));
    check('a waiver row cannot itself be waived', refused(fn() => Fees::waive($admin, (int)Db::value("SELECT id FROM fee_charges WHERE kind = 'waiver' AND student_fee_id = ?", [$fA]), 'x'), 'not there'));
    Db::run("UPDATE fee_installments SET due_on = ? WHERE student_fee_id = ? AND label = 'Term 2'", [$day(-9), $fA]);
    Fees::applyLateFees();
    check('a waived instalment is never charged again', (int)Db::value("SELECT COUNT(*) FROM fee_charges WHERE student_fee_id = ? AND kind = 'late'", [$fA]) === 2);

    // ---- who gets none ---------------------------------------------------------------------------------------------
    Fees::setLateRule($admin, $fB, ['late_fee' => '']);
    Db::run("UPDATE fee_installments SET due_on = ? WHERE student_fee_id = ? AND label = 'Term 2'", [$day(-9), $fB]);
    Fees::applyLateFees();
    check('an account whose rule is taken off gets no more (its old one stays)', (int)Db::value('SELECT COUNT(*) FROM fee_charges WHERE student_fee_id = ?', [$fB]) === 1
        && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'fees.late_rule' AND staff_id = ?", [$staff['ad']]));
    $fC = Fees::addManual($admin, $sA, ['title' => "ZZ Lf books $tag", 'total' => '500', 'label' => ['Books'], 'due' => [$day(-10)], 'amount' => ['500']]);
    Fees::setLateRule($admin, $fC, ['late_fee' => '50', 'late_days' => '0']);
    Fees::pay($admin, $fC, ['amount' => '500', 'method' => 'cash', 'paid_on' => date('Y-m-d')]);
    $fD = Fees::addManual($admin, $sA, ['title' => "ZZ Lf trip $tag", 'total' => '700', 'label' => ['Trip'], 'due' => [$day(-10)], 'amount' => ['700']]);
    Fees::setLateRule($admin, $fD, ['late_fee' => '50', 'late_days' => '0']);
    Fees::setOpen($admin, $fD, false);
    Fees::applyLateFees();
    check('a paid instalment and a closed account get none', !Db::value('SELECT 1 FROM fee_charges WHERE student_fee_id IN (?, ?)', [$fC, $fD]));

    // ---- the reminder warns -------------------------------------------------------------------------------------------
    $fE = Fees::addManual($admin, $sA, ['title' => "ZZ Lf exam $tag", 'total' => '400', 'label' => ['Exam fee'], 'due' => [$day(Fees::REMIND_BEFORE_DAYS)], 'amount' => ['400']]);
    Fees::setLateRule($admin, $fE, ['late_fee' => '40', 'late_days' => '2']);
    Fees::queueReminders();
    $body = (string)Db::value("SELECT body_text FROM mail_queue WHERE to_email = ? AND kind = 'fee_reminder' AND subject LIKE ?", [$emA, '%₹400%']);
    check('the reminder warns of the late fee to come', str_contains($body, 'a late fee of ₹40 is added') && str_contains($body, date('j M Y', strtotime($day(Fees::REMIND_BEFORE_DAYS + 2)))), $body);
    check('the data download lists late fees', count(array_values(array_filter(Fees::export($sA), static fn($x) => $x['title'] === "ZZ Lf course $tag"))[0]['late_fees']) === 2);

    // ---- pages ----------------------------------------------------------------------------------------------------------
    $ja = $jar();
    $h = http($ja, 'login.php');
    http($ja, 'login.php', ['_csrf' => csrf($h['body']), 'username' => "zz_lf_ad_$tag", 'password' => $pw]);
    $pg = http($ja, "admin/fee_student.php?id=$sA");
    check('the admin sees the late fees, the waiver and the rule', $pg['code'] === 200 && str_contains($pg['body'], 'Late fee: Term 1') && str_contains($pg['body'], 'First time late')
        && str_contains($pg['body'], 'Waive it') && str_contains($pg['body'], 'at most ₹150 in all'));
    $sf = http($ja, 'admin/fee_structures.php?edit=' . $st);
    check('the structure form shows the rule', str_contains($sf['body'], 'name="late_fee"') && str_contains($sf['body'], 'value="100"'));
    $js = $jar();
    $l = http($js, 'student/login.php');
    http($js, 'student/login.php', ['_csrf' => csrf($l['body']), 'roll_no' => "ZZLF{$TAG}A", 'password' => 'secret123']);
    $sp = http($js, 'student/fees.php');
    check('the student sees the late fee, the waiver and the rule', $sp['code'] === 200 && str_contains($sp['body'], 'Late fee: Term 1') && str_contains($sp['body'], 'Waived')
        && str_contains($sp['body'], 'Late fee: ₹100 on each instalment'));
} finally {
    foreach ($students as $id) {
        Db::run('DELETE FROM fee_payments WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM student_fees WHERE student_id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM fee_structures WHERE batch_id = ?', [$id]);
    }
    $counter === null || $counter === false
        ? Db::run("DELETE FROM fee_counters WHERE name = 'receipt'")
        : Db::run("UPDATE fee_counters SET value = ? WHERE name = 'receipt'", [(int)$counter]);
    foreach ($parents as $id) {
        Db::run('DELETE FROM parent_students WHERE parent_id = ?', [$id]);
        Db::run('DELETE FROM parents WHERE id = ?', [$id]);
    }
    foreach ([$emA, $emP] as $m) {
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$m]);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_lf_ad_$tag"]);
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
