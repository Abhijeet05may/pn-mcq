<?php
// Institute at a glance (1.60.0, decision F81): the figures move with what
// was added (students, papers and their average, attendance, fees still to
// pay and overdue, enquiries); an admin kept to a branch sees that branch
// only, and nothing that is the whole institute's (plans, users); a part
// whose page is locked for the person is left out; a month to come is never
// shown; the page opens for an admin and not for a teacher, and its part
// locks it. Removes every row it made and puts settings back.
//
//     php tools/test_glance.php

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
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HTTPHEADER => ['Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return ['code' => $code, 'body' => $r];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
/** Act as this staff member in this process (Auth::user() reads the session). */
function as_staff(array $row): void
{
    $_SESSION['staff'] = ['id' => (int)$row['id'], 'role' => (string)$row['role'], 'name' => (string)$row['display_name'], 'username' => (string)$row['username']];
    StaffAccess::reset();
}

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$saved = [];
foreach (['branches_enabled', 'feature_fees', 'feature_attendance', 'feature_crm', 'staff_2step', 'staff_alert_email'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('feature_fees', '1');
set_setting('feature_attendance', '1');
set_setting('feature_crm', '1');
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
settings_cache(true);
$staff = $students = $batches = $branches = $sessions = $fees = $enquiries = $attempts = [];
$jars = [];

try {
    foreach (['ad' => ROLE_ADMIN, 'lim' => ROLE_ADMIN, 't' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_gl_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ gl $k", 'role' => $role]);
    }
    $row = static fn(string $k) => Db::one('SELECT * FROM admin_users WHERE id = ?', [$staff[$k]]);

    // Before: an admin of every branch, with branches off.
    set_setting('branches_enabled', '0');
    settings_cache(true);
    as_staff($row('ad'));
    $month = date('Y-m');
    $before = Glance::build($month);
    check('a month to come is never shown', Glance::month(date('Y-m', strtotime('+2 month'))) === $month && Glance::month('nonsense') === $month);

    // ---- data in two branches ---------------------------------------------------------------
    $br1 = Branch::save(['name' => "ZZ GL One $tag", 'is_active' => 1]);
    $br2 = Branch::save(['name' => "ZZ GL Two $tag", 'is_active' => 1]);
    $branches = [$br1, $br2];
    $b1 = Batch::save(['name' => "ZZ GL B1 $tag", 'is_active' => 1, 'branch_id' => $br1]);
    $b2 = Batch::save(['name' => "ZZ GL B2 $tag", 'is_active' => 1, 'branch_id' => $br2]);
    $batches = [$b1, $b2];
    foreach (['A' => [$b1, $br1], 'B' => [$b1, $br1], 'C' => [$b2, $br2]] as $x => [$b, $br]) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZGL$TAG$x", 'name' => "ZZ Gl $x", 'batch_id' => $b, 'branch_id' => $br, 'is_active' => 1], 'secret123');
    }
    foreach (['A' => 30, 'B' => 20, 'C' => 40] as $x => $score) {
        $attempts[] = Db::insert('quiz_attempts', ['student_id' => $students[$x], 'student_name' => "ZZ Gl $x", 'mode' => 'practice', 'status' => 'submitted',
            'started_at' => date('Y-m-d H:i:s'), 'submitted_at' => date('Y-m-d H:i:s'), 'score' => $score, 'max_score' => 40, 'total_questions' => 10]);
    }
    foreach ([[$b1, ['A' => 'present', 'B' => 'absent']], [$b2, ['C' => 'present']]] as [$b, $marks]) {
        $sessions[] = $sess = Db::insert('class_sessions', ['batch_id' => $b, 'class_date' => date('Y-m-d'), 'starts_at' => '07:00:00', 'ends_at' => '08:00:00', 'status' => 'done']);
        foreach ($marks as $x => $st) {
            Db::insert('student_attendance', ['session_id' => $sess, 'student_id' => $students[$x], 'status' => $st, 'marked_at' => date('Y-m-d H:i:s')]);
        }
    }
    $adRow = $row('ad');
    $fees[] = $fid = Fees::addManual($adRow, $students['A'], ['title' => "ZZ fee $tag", 'total' => '1000', 'label' => ['First'], 'due' => [date('Y-m-d', strtotime('-1 day'))], 'amount' => ['1000']]);
    Fees::pay($adRow, $fid, ['amount' => '400', 'method' => 'cash', 'paid_on' => date('Y-m-d')]);
    $enquiries[] = Enquiry::create($adRow, ['name' => 'ZZ Gl Enquiry ' . strtr($tag, '0123456789', 'ghijklmnop'), 'phone' => '9876543210', 'source' => 'walk_in', 'branch_id' => $br1]);

    $after = Glance::build($month);
    $d = static fn(string $part, string $k) => ($after[$part][$k] ?? 0) - ($before[$part][$k] ?? 0);
    check('admissions: three more institute students, made this month', $d('admission', 'students') === 3 && $d('admission', 'new_students') === 3, json_encode($after['admission']));
    check('an enquiry made this month counts', ($after['admission']['enquiries']['made'] ?? 0) - ($before['admission']['enquiries']['made'] ?? 0) === 1);
    check('results: three more papers', $d('results', 'tests') === 3);
    if (($after['attendance']['classes'] ?? null) !== null) {
        check('classes today: the two marked taught are counted as taught',
            ($after['attendance']['classes']['taught'] - ($before['attendance']['classes']['taught'] ?? 0)) === 2
            && ($after['attendance']['classes']['all'] - ($before['attendance']['classes']['all'] ?? 0)) === 2, json_encode($after['attendance']['classes']));
    }
    check('fees: received and still to pay move with the account', ($after['money']['fees']['received'] - $before['money']['fees']['received']) === 40000
        && ($after['money']['fees']['owed'] - $before['money']['fees']['owed']) === 60000 && ($after['money']['fees']['overdue'] - $before['money']['fees']['overdue']) === 60000);
    check('the results trend has six months, this one last', count($after['results']['trend']) === Glance::TREND_MONTHS && end($after['results']['trend'])['month'] === $month);

    // ---- an admin kept to one branch ---------------------------------------------------
    set_setting('branches_enabled', '1');
    settings_cache(true);
    Branch::setStaff($staff['lim'], [$br1]);
    as_staff($row('lim'));
    $g = Glance::build($month);
    check('kept to a branch: its students only', $g['admission']['students'] === 2 && $g['admission']['new_students'] === 2);
    check('its papers only, and their average', $g['results']['tests'] === 2 && $g['results']['pct'] === 63, json_encode([$g['results']['tests'], $g['results']['pct']]));
    check('its batches only in results', array_column($g['results']['batches'], 'name') === ["ZZ GL B1 $tag"]);
    check('attendance of its batches only', $g['attendance']['pct'] === 50 && array_column($g['attendance']['batches'], 'name') === ["ZZ GL B1 $tag"] && $g['attendance']['low'] === 1);
    check('its fees only', $g['money']['fees']['owed'] === 60000 && $g['money']['fees']['late_accounts'] === 1);
    check('its enquiries only', $g['admission']['enquiries']['made'] === 1);
    check('nothing that is the whole institute\'s', $g['admission']['users'] === null && $g['money']['plans'] === null);
    StaffAccess::savePerson($staff['lim'], ['money.fees' => false], null, ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    StaffAccess::reset();
    $g = Glance::build($month);
    check('a part whose page is locked for them is left out', $g['money'] === null || $g['money']['fees'] === null);

    // ---- the page --------------------------------------------------------------------------
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'gl');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_gl_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $lim = $sign('lim');
    $p = http($lim, 'admin/institute.php');
    check('the page opens for an admin, with their branch\'s figures', $p['code'] === 200 && str_contains($p['body'], 'Your branches') && str_contains($p['body'], 'Admissions')
        && !str_contains($p['body'], 'gl-label">Fees still to pay') && !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>/', $p['body']));
    check('an earlier month opens too', http($lim, 'admin/institute.php?month=' . date('Y-m', strtotime('first day of last month')))['code'] === 200);
    $t = $sign('t');
    check('a teacher cannot open it', http($t, 'admin/institute.php')['code'] !== 200);
    StaffAccess::savePerson($staff['lim'], ['admin.overview' => false], null, ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    check('its part locks it', http($lim, 'admin/institute.php')['code'] === 403);
} finally {
    unset($_SESSION['staff']);
    foreach ($fees as $id) {
        Db::run('DELETE FROM fee_payments WHERE student_fee_id = ?', [$id]);
        Db::run('DELETE FROM fee_installments WHERE student_fee_id = ?', [$id]);
        Db::run('DELETE FROM student_fees WHERE id = ?', [$id]);
    }
    foreach ($enquiries as $id) {
        Db::run('DELETE FROM enquiry_notes WHERE enquiry_id = ?', [$id]);
        Db::run('DELETE FROM enquiries WHERE id = ?', [$id]);
    }
    foreach ($sessions as $id) {
        Db::run('DELETE FROM student_attendance WHERE session_id = ?', [$id]);
        Db::run('DELETE FROM class_sessions WHERE id = ?', [$id]);
    }
    foreach ($attempts as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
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
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'test'");
    Db::run('DELETE FROM login_attempts WHERE username LIKE ?', ["zz_gl_%_$tag"]);
    foreach ($branches as $id) {
        Db::run('DELETE FROM branches WHERE id = ?', [$id]);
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
