<?php
// The admin's dashboard (admin/dashboard.php, 1.96.0): it opens cleanly for
// the super admin; a part shut under Control access takes its card, tile or
// button away; an admin kept to one branch sees only that branch's students
// in the activity and the week's best; waiting work shows as a chip. Puts
// every row and setting back.
//
//     php tools/test_dashboard.php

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
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_FOLLOWLOCATION => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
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
function clean(string $h): bool
{
    return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h);
}
/** The part of the page from one card's title to the next card. */
function card(string $h, string $title): string
{
    $i = strpos($h, '>' . $title . '<');
    if ($i === false) {
        return '';
    }
    $j = strpos($h, '</section>', $i);
    return substr($h, $i, $j === false ? null : $j - $i);
}

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$branches = [];
$batches = [];
$students = [];
$attempts = [];
$doubts = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'branches_enabled'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');

$sign = static function (string $who) use (&$jars, $tag, $pw): string {
    $jar = (string)tempnam(sys_get_temp_dir(), 'db');
    $jars[] = $jar;
    $page = $who === 'su' ? 'super/login.php' : 'login.php';
    $h = http($jar, $page)['body'];
    http($jar, $page, ['_csrf' => csrf($h), 'username' => "zz_db_{$who}_$tag", 'password' => $pw]);
    return $jar;
};

try {
    foreach (['su' => ROLE_SUPER, 'ad' => ROLE_ADMIN, 'lim' => ROLE_ADMIN] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_db_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ db $k", 'role' => $role]);
    }
    $suRow = Db::one('SELECT * FROM admin_users WHERE id = ?', [$staff['su']]);

    // Two branches, a student and a finished paper in each.
    $b1 = Branch::save(['name' => "ZZ Dash North $tag", 'is_active' => 1]);
    $b2 = Branch::save(['name' => "ZZ Dash South $tag", 'is_active' => 1]);
    array_push($branches, $b1, $b2);
    set_setting('branches_enabled', '1');
    settings_cache(true);
    $bat1 = Batch::save(['name' => "ZZ Db1 $tag", 'is_active' => 1, 'branch_id' => $b1]);
    $bat2 = Batch::save(['name' => "ZZ Db2 $tag", 'is_active' => 1, 'branch_id' => $b2]);
    array_push($batches, $bat1, $bat2);
    $s1 = Student::save(0, ['roll_no' => "ZZDB{$TAG}1", 'name' => "ZZ North Kid $tag", 'batch_id' => $bat1, 'branch_id' => $b1, 'is_active' => 1], 'secret123');
    $s2 = Student::save(0, ['roll_no' => "ZZDB{$TAG}2", 'name' => "ZZ South Kid $tag", 'batch_id' => $bat2, 'branch_id' => $b2, 'is_active' => 1], 'secret123');
    array_push($students, $s1, $s2);
    $q = (int)Db::value('SELECT id FROM questions ORDER BY id LIMIT 1');
    foreach ([$s1 => "ZZ North Kid $tag", $s2 => "ZZ South Kid $tag"] as $sid => $name) {
        $attempts[$sid] = Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => $name, 'mode' => 'practice', 'pattern_id' => 1,
            'status' => 'submitted', 'started_at' => date('Y-m-d H:i:s'), 'submitted_at' => date('Y-m-d H:i:s'), 'score' => 4, 'max_score' => 4]);
    }
    if (Features::on('doubts')) {
        $doubts[] = Db::insert('doubts', ['student_id' => $s1, 'question_id' => $q, 'body' => "ZZ dash doubt $tag"]);
    }

    // ---- the super admin --------------------------------------------------------------------
    $su = $sign('su');
    $r = http($su, 'admin/dashboard.php');
    $h = $r['body'];
    check('the dashboard opens cleanly', $r['code'] === 200 && clean($h), (string)$r['code']);
    check('it has Today, Waiting for you and the figures', str_contains($h, '>Today<') && str_contains($h, '>Waiting for you<') && str_contains($h, 'Tests this week') && str_contains($h, '>Questions<'));
    check('the quick actions are there', str_contains($h, 'New question') && str_contains($h, 'Add a student') && str_contains($h, 'Reports'));
    $feed = card($h, 'Recent activity');
    check('recent activity names both branches\' students', str_contains($feed, "ZZ North Kid $tag finished") && str_contains($feed, "ZZ South Kid $tag finished"));
    $top = card($h, 'Top students this week');
    check('the week\'s best lists both', str_contains($top, "ZZ North Kid $tag") && str_contains($top, "ZZ South Kid $tag"));
    if (Features::on('doubts')) {
        check('an open doubt is a chip that opens Doubts', preg_match('#<a class="ad-chip[^"]*" href="[^"]*doubts\.php">.*?to answer#s', $h) === 1);
    }
    if (Features::on('fees') && Fees::ready()) {
        check('the fees tile shows for someone who may open Fees', str_contains($h, 'Fees received'));
    }
    check('the long file name of an upload is kept inside its card', !str_contains($h, 'class="ad-imports"') || str_contains($h, '<span title="'));

    // ---- an admin kept to one branch ----------------------------------------------------------
    Branch::setStaff($staff['lim'], [$b1]);
    $h = http($sign('lim'), 'admin/dashboard.php')['body'];
    $feed = card($h, 'Recent activity');
    check('kept to a branch: activity shows only that branch\'s student', str_contains($feed, "ZZ North Kid $tag") && !str_contains($feed, "ZZ South Kid $tag"));
    $top = card($h, 'Top students this week');
    check('kept to a branch: so does the week\'s best', str_contains($top, "ZZ North Kid $tag") && !str_contains($top, "ZZ South Kid $tag"));

    // ---- parts shut under Control access --------------------------------------------------------
    $ad = $sign('ad');
    $h = http($ad, 'admin/dashboard.php')['body'];
    check('an admin with every part sees the score card and the students tile', str_contains($h, 'How students scored') && str_contains($h, 'Enrolled students'));
    StaffAccess::savePerson($staff['ad'], ['money.fees' => 0, 'people.students' => 0, 'tests.reports' => 0, 'people.doubts' => 0], null, $suRow);
    $h = http($ad, 'admin/dashboard.php')['body'];
    check('fees shut: no fees tile', !str_contains($h, 'Fees received'));
    check('students shut: no students tile, no Add a student', !str_contains($h, 'Enrolled students') && !str_contains($h, 'Add a student'));
    check('reports shut: no score card, no week\'s best, no average', !str_contains($h, 'How students scored') && !str_contains($h, 'Top students this week') && !str_contains($h, 'Average score'));
    check('doubts shut: no doubt chip', !preg_match('#doubts\.php">.*?to answer#s', $h));
    check('it still opens cleanly with parts shut', clean($h));
} finally {
    foreach ($doubts as $id) {
        Db::run('DELETE FROM doubts WHERE id = ?', [$id]);
    }
    foreach ($attempts as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM student_batches WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run("DELETE FROM staff_audit WHERE target LIKE ?", ['ZZ db %']);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username LIKE ?', ["zz_db_%_$tag"]);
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
