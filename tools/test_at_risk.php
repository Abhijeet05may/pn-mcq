<?php
// Students at risk (lib/AtRisk.php, release 1.65.0; decision F70): each
// reason (attendance, marks falling and low, no test, homework, fees), a
// student new to the batch not held to "no test", the teacher's list (their
// batches, never fees), fees only for an admin with Institute fees, an admin
// kept to a branch, the limits (who may change them, 0 switches a reason off,
// Staff activity), the weekly email (Monday, once a week, no names), the
// pages over HTTP and the Control Panel switch. Removes every row it made
// and puts every setting back.
//
//     php tools/test_at_risk.php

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
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(.+)$/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'loc' => trim($m[1] ?? ''), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$branches = [];
$students = [];
$attempts = [];
$sessions = [];
$homework = [];
$jars = [];
$keys = ['staff_2step', 'staff_alert_email', 'branches_enabled', 'feature_at_risk', 'feature_fees', 'feature_attendance', 'feature_homework'];
foreach (AtRisk::LIMITS as [$setting]) {
    $keys[] = $setting;
}
$keys[] = 'risk_weekly';
$keys[] = 'risk_weekly_sent';
$saved = [];
foreach ($keys as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('branches_enabled', '0');
foreach (['feature_at_risk', 'feature_fees', 'feature_attendance', 'feature_homework'] as $k) {
    Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]);
}
foreach (AtRisk::LIMITS as [$setting]) {
    Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$setting]);
}
Db::run("DELETE FROM app_settings WHERE setting_key IN ('risk_weekly', 'risk_weekly_sent')");
Branch::forget();
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience IN ('role:teacher', 'role:admin')");
$week = date('o-W', strtotime('next monday 09:00'));

try {
    Db::run("DELETE FROM staff_permissions WHERE audience IN ('role:teacher', 'role:admin')");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 'lim' => ROLE_ADMIN, 'nofee' => ROLE_ADMIN, 't' => ROLE_TEACHER, 'ed' => ROLE_EDITOR] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_ar_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ ar $k",
            'role' => $role, 'email' => "zz.ar.$k.$tag@example.com"]);
    }
    $st = static fn(string $k): array => Db::one('SELECT * FROM admin_users WHERE id = ?', [$staff[$k]]);
    Db::insert('staff_permissions', ['audience' => 'person:' . $staff['nofee'], 'perm_key' => 'money.fees', 'value' => 0]);
    StaffAccess::reset();

    $br1 = Branch::save(['name' => "ZZ AR North $tag", 'is_active' => 1]);
    $br2 = Branch::save(['name' => "ZZ AR South $tag", 'is_active' => 1]);
    array_push($branches, $br1, $br2);
    $b1 = Batch::save(['name' => "ZZ AR1 $tag", 'is_active' => 1, 'branch_id' => $br1]);
    $b2 = Batch::save(['name' => "ZZ AR2 $tag", 'is_active' => 1, 'branch_id' => $br2]);
    array_push($batches, $b1, $b2);
    Batch::addTeacher($b1, $staff['t'], 0);

    $mk = static function (string $x, int $batch, int $branch) use ($TAG, &$students): int {
        $id = Student::save(0, ['roll_no' => "ZZAR$TAG$x", 'name' => "ZZ Ar $x", 'email' => strtolower("zz.ar.$x.") . 'x@example.com',
            'batch_id' => $batch, 'branch_id' => $branch, 'is_active' => 1], 'secret123');
        $students[] = $id;
        return $id;
    };
    $sA = $mk('A', $b1, $br1);
    $sB = $mk('B', $b1, $br1);
    $sC = $mk('C', $b2, $br2);
    Db::run('UPDATE students SET branch_id = ? WHERE id IN (?, ?)', [$br1, $sA, $sB]);
    Db::run('UPDATE students SET branch_id = ? WHERE id = ?', [$br2, $sC]);

    // C is new to the batch: no test yet, but not held to it.
    $ids = static fn(array $l): array => array_column($l, 'reasons', 'id');
    check('a student new to the batch is not listed for "no test"', !isset($ids(AtRisk::forAdmin($st('ad')))[$sC]));
    Db::run('UPDATE student_batches SET joined_at = NOW() - INTERVAL 60 DAY WHERE student_id IN (?, ?, ?)', [$sA, $sB, $sC]);

    // Attendance: A 1 of 5, B 5 of 5.
    for ($i = 1; $i <= 5; $i++) {
        $sid = Db::insert('class_sessions', ['batch_id' => $b1, 'class_date' => date('Y-m-d', strtotime("-$i days")), 'starts_at' => '10:00:00', 'ends_at' => '11:00:00', 'status' => 'done']);
        $sessions[] = $sid;
        Db::insert('student_attendance', ['session_id' => $sid, 'student_id' => $sA, 'status' => $i === 1 ? 'present' : 'absent']);
        Db::insert('student_attendance', ['session_id' => $sid, 'student_id' => $sB, 'status' => 'present']);
    }
    // Papers: A fell from 60% to 20%; B keeps 80%, the last one today.
    foreach ([20, 20, 20, 60, 60, 60] as $i => $pct) {
        $t = date('Y-m-d H:i:s', time() - (20 + $i) * 86400);
        $attempts[] = Db::insert('quiz_attempts', ['student_id' => $sA, 'student_name' => 'ZZ Ar A', 'mode' => 'practice', 'status' => 'submitted',
            'started_at' => $t, 'submitted_at' => $t, 'score' => $pct, 'max_score' => 100]);
    }
    foreach ([80, 80, 80] as $i => $pct) {
        $t = date('Y-m-d H:i:s', time() - $i * 86400);
        $attempts[] = Db::insert('quiz_attempts', ['student_id' => $sB, 'student_name' => 'ZZ Ar B', 'mode' => 'practice', 'status' => 'submitted',
            'started_at' => $t, 'submitted_at' => $t, 'score' => $pct, 'max_score' => 100]);
    }
    // The daily set is not a test: a low daily set today does not bring B down or count as a paper for A.
    $t = date('Y-m-d H:i:s');
    $attempts[] = Db::insert('quiz_attempts', ['student_id' => $sA, 'student_name' => 'ZZ Ar A', 'mode' => 'daily', 'status' => 'submitted',
        'started_at' => $t, 'submitted_at' => $t, 'score' => 0, 'max_score' => 10]);
    // Homework: two pieces past due; B handed both in, A neither.
    foreach ([3, 5] as $d) {
        $h = Db::insert('homework', ['batch_id' => $b1, 'title' => "ZZ AR hw $d $tag", 'due_at' => date('Y-m-d H:i:s', strtotime("-$d days"))]);
        $homework[] = $h;
        Db::insert('homework_submissions', ['homework_id' => $h, 'student_id' => $sB, 'body' => 'done']);
    }
    // A piece due before A joined does not count against them.
    $homework[] = Db::insert('homework', ['batch_id' => $b1, 'title' => "ZZ AR hw old $tag", 'due_at' => date('Y-m-d H:i:s', strtotime('-70 days'))]);
    // Fees: A owes ₹500 due 10 days ago; B owes ₹500 due 3 days ago (not long enough).
    foreach ([[$sA, 10], [$sB, 3]] as [$who, $ago]) {
        $f = Db::insert('student_fees', ['student_id' => $who, 'batch_id' => $b1, 'title' => "ZZ AR fee $tag", 'total_paise' => 50000, 'status' => 'open']);
        Db::insert('fee_installments', ['student_fee_id' => $f, 'label' => 'First', 'due_on' => date('Y-m-d', strtotime("-$ago days")), 'amount_paise' => 50000]);
    }

    // ---- the admin's list ------------------------------------------------------------
    $all = $ids(AtRisk::forAdmin($st('ad')));
    $a = $all[$sA] ?? [];
    check('A is listed for attendance', str_contains((string)($a['attendance'] ?? ''), 'Attendance 20%'), json_encode($a));
    check('A is listed for falling marks', str_contains((string)($a['marks'] ?? ''), 'Marks falling'), (string)($a['marks'] ?? ''));
    check('and for a low average', str_contains((string)($a['marks'] ?? ''), 'Average 36%'));
    check('A is listed for homework not handed in, not the piece due before they joined', str_contains((string)($a['homework'] ?? ''), '2 pieces'), (string)($a['homework'] ?? ''));
    check('A is listed for a fee overdue 10 days', str_contains((string)($a['fees'] ?? ''), '500') && str_contains((string)($a['fees'] ?? ''), '10 days'), (string)($a['fees'] ?? ''));
    check('A\'s last paper was 20 days ago: no test for 20 days', str_contains((string)($a['quiet'] ?? ''), 'No test for 20 days'), (string)($a['quiet'] ?? ''));
    check('B, who comes, passes and hands in, is not listed (a fee 3 days late is not long)', !isset($all[$sB]));
    check('C has no test yet', ($all[$sC]['quiet'] ?? '') === 'No test yet');
    $list = AtRisk::forAdmin($st('ad'));
    check('most reasons first', ($list[0]['id'] ?? 0) === $sA);
    $c = AtRisk::counts($list);
    check('counts by reason', $c['fees'] >= 1 && $c['quiet'] >= 2 && $c['attendance'] >= 1);
    check('a batch filter', array_column(AtRisk::forAdmin($st('ad'), $b2), 'id') === [$sC]);
    check('a reason filter', !in_array($sC, array_column(AtRisk::only($list, 'fees'), 'id'), true) && in_array($sA, array_column(AtRisk::only($list, 'fees'), 'id'), true));
    check('an admin without Institute fees sees no fee reason', !isset($ids(AtRisk::forAdmin($st('nofee')))[$sA]['fees']) && isset($ids(AtRisk::forAdmin($st('nofee')))[$sA]['attendance']));

    // ---- the teacher's list ---------------------------------------------------------------
    $tl = $ids(AtRisk::forTeacher($staff['t']));
    check('the teacher sees their own student, never a fee', isset($tl[$sA]) && !isset($tl[$sA]['fees']) && isset($tl[$sA]['homework']));
    check('and not a student of another batch', !isset($tl[$sC]));
    check('a batch that is not theirs gives nothing', AtRisk::forTeacher($staff['t'], $b2) === []);

    // ---- branches ----------------------------------------------------------------------------
    set_setting('branches_enabled', '1');
    Branch::forget();
    Branch::setStaff($staff['lim'], [$br1]);
    $ll = $ids(AtRisk::forAdmin($st('lim')));
    check('an admin kept to a branch sees its students only', isset($ll[$sA]) && !isset($ll[$sC]));
    check('they may not change the limits', !AtRisk::mayChange($st('lim')));
    $threw = '';
    try {
        AtRisk::saveLimits($st('lim'), ['attendance' => 50]);
    } catch (InvalidArgumentException $e) {
        $threw = $e->getMessage();
    }
    check('and are refused', str_contains($threw, 'every branch'));

    // ---- limits ------------------------------------------------------------------------------
    check('the limits start at F70', AtRisk::limits() === ['attendance' => 75, 'attendance_days' => 30, 'average' => 40, 'drop' => 10, 'quiet_days' => 14, 'homework' => 2, 'fee_days' => 7]);
    $good = AtRisk::limits();
    $threw = '';
    try {
        AtRisk::saveLimits($st('ad'), ['attendance' => '120'] + $good);
    } catch (InvalidArgumentException $e) {
        $threw = $e->getMessage();
    }
    check('a limit out of range is refused', str_contains($threw, '0 to 100'));
    AtRisk::saveLimits($st('ad'), ['attendance' => '0', 'fee_days' => '15'] + $good);
    $a = $ids(AtRisk::forAdmin($st('ad')))[$sA] ?? [];
    check('0 switches attendance off, and a longer fee wait drops the fee', !isset($a['attendance']) && !isset($a['fees']) && isset($a['marks']));
    check('the change is in Staff activity', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'risk.limits' AND staff_id = ?", [$staff['ad']]));
    AtRisk::saveLimits($st('ad'), $good + ['weekly' => '1']);
    check('the limits go back and the weekly email is on', AtRisk::limits() === $good && AtRisk::weeklyOn());

    // ---- the weekly email ----------------------------------------------------------------------
    Notify::$allowExampleDomains = true;
    $monday = strtotime('next monday 09:00');
    check('not on a Tuesday', AtRisk::queueWeekly($monday + 86400) === 0);
    check('not before eight on Monday', AtRisk::queueWeekly(strtotime('next monday 07:00')) === 0);
    $n = AtRisk::queueWeekly($monday);
    $mails = Db::all('SELECT to_email, body_text FROM mail_queue WHERE kind = ? AND ref LIKE ?', ['risk_weekly', 'risk:' . $week . ':%']);
    $to = array_column($mails, 'body_text', 'to_email');
    check('Monday: the admins and the teacher get the counts', $n >= 3 && isset($to["zz.ar.ad.$tag@example.com"], $to["zz.ar.lim.$tag@example.com"], $to["zz.ar.t.$tag@example.com"]), (string)$n);
    check('an editor gets none', !isset($to["zz.ar.ed.$tag@example.com"]));
    check('no student\'s name is in any of them', !array_filter($mails, static fn($m) => str_contains((string)$m['body_text'], 'ZZ Ar')));
    check('the teacher\'s says Fees nowhere', !str_contains((string)($to["zz.ar.t.$tag@example.com"] ?? 'Fees'), 'Fees'));
    check('once a week', AtRisk::queueWeekly($monday + 3600) === 0);
    Notify::$allowExampleDomains = false;

    // ---- the pages ------------------------------------------------------------------------------
    set_setting('branches_enabled', '0');
    Branch::forget();
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'ar');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_ar_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $ad = $sign('ad');
    $r = http($ad, 'admin/at_risk.php');
    check('the admin\'s page opens with the students and their reasons', $r['code'] === 200 && str_contains($r['body'], 'ZZ Ar A') && str_contains($r['body'], 'Marks falling') && str_contains($r['body'], 'Save limits'), (string)$r['code']);
    $r2 = http($ad, 'admin/at_risk.php?reason=fees');
    check('a reason filter on the page', str_contains($r2['body'], 'ZZ Ar A') && !str_contains($r2['body'], 'ZZ Ar C'));
    $p = http($ad, 'admin/at_risk.php', ['_csrf' => csrf($r['body'])] + array_map('strval', ['quiet_days' => 0] + $good));
    check('limits saved from the page', $p['code'] === 302 && AtRisk::limits()['quiet_days'] === 0 && !AtRisk::weeklyOn());
    AtRisk::saveLimits($st('ad'), $good);
    $t = $sign('t');
    $r = http($t, 'teacher/at_risk.php');
    check('the teacher\'s page lists their student without fees', $r['code'] === 200 && str_contains($r['body'], 'ZZ Ar A') && !str_contains($r['body'], 'overdue, the oldest') && !str_contains($r['body'], 'ZZ Ar C'));
    check('the teacher\'s start page shows Needs a look with See all', str_contains(http($t, 'teacher/index.php')['body'], 'teacher/at_risk.php'));
    $ed = $sign('ed');
    check('an editor cannot open the admin\'s page', http($ed, 'admin/at_risk.php')['code'] !== 200);
    Features::set('at_risk', false);
    check('switched off in the Control Panel the page is not there', http($ad, 'admin/at_risk.php')['code'] === 404 && http($t, 'teacher/at_risk.php')['code'] === 404);
    check('and nothing is worked out', AtRisk::forAdmin($st('ad')) === [] && AtRisk::forTeacher($staff['t']) === []);
} finally {
    Notify::$allowExampleDomains = false;
    Db::run('DELETE FROM mail_queue WHERE kind = ? AND ref LIKE ?', ['risk_weekly', 'risk:' . $week . ':%']);
    Db::run("DELETE FROM staff_permissions WHERE audience IN ('role:teacher', 'role:admin')");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($homework as $id) {
        Db::run('DELETE FROM homework WHERE id = ?', [$id]);
    }
    foreach ($sessions as $id) {
        Db::run('DELETE FROM class_sessions WHERE id = ?', [$id]);
    }
    foreach ($attempts as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM student_fees WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $id]);
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_ar_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($branches as $id) {
        Db::run('DELETE FROM branches WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'test'");
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
