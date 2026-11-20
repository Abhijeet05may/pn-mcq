<?php
// Each role's own address (lib/RoleUrl.php, .htaccess; Phase 0.3).
//
// url() gives each role its prefix (editor/, admin/qbank/, superadmin/...,
// guest/, user/, student/) and public_url() none; the aliases serve the
// real pages, POSTs included; a full page opened at another role's
// address goes to this person's own with its query, while fetches,
// posts and plain requests are never redirected; the super admin's
// sign-in stays open in maintenance mode at its new address; the address
// is never a lock. Removes every row it made and puts settings back.
//
//     php tools/test_role_urls.php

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
const PAGE = ['Accept: text/html,application/xhtml+xml', 'Sec-Fetch-Dest: document'];
const FETCH = ['Accept: application/json', 'Sec-Fetch-Dest: empty'];
function http(string $jar, string $p, ?array $post = null, array $headers = []): array
{
    $c = curl_init(BASE . $p);
    if ($post !== null) {
        $post = captcha_add($jar, $p, $post);
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_HTTPHEADER => $headers]);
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

// ---- url() and public_url() for each kind of person -------------------------------
$_SESSION = [];
check('signed out, a path is as written', url('qbank/questions.php') === BASE_URL . '/qbank/questions.php' && url('student/home.php') === BASE_URL . '/student/home.php');
$_SESSION['staff'] = ['id' => 1, 'role' => ROLE_EDITOR];
check('an editor\'s question bank is editor/', url('qbank/questions.php?x=1') === BASE_URL . '/editor/questions.php?x=1');
$_SESSION['staff']['role'] = ROLE_ADMIN;
check('an admin\'s is admin/qbank/, and admin/ stays', url('qbank/questions.php') === BASE_URL . '/admin/qbank/questions.php' && url('admin/students.php') === BASE_URL . '/admin/students.php');
$_SESSION['staff']['role'] = ROLE_SUPER;
check('the super admin\'s is superadmin/ everywhere', url('super/index.php') === BASE_URL . '/superadmin/index.php'
    && url('qbank/questions.php') === BASE_URL . '/superadmin/qbank/questions.php' && url('admin/students.php') === BASE_URL . '/superadmin/admin/students.php');
check('the root and other folders never change', url('') === BASE_URL . '/' && url('login.php') === BASE_URL . '/login.php' && url('pay/return.php') === BASE_URL . '/pay/return.php');
unset($_SESSION['staff']);
$_SESSION['student'] = ['name' => 'x'];
check('a guest\'s student pages are guest/', url('student/home.php') === BASE_URL . '/guest/home.php');
$_SESSION['student'] = ['id' => 5, 'type' => Student::TYPE_USER];
check('a user\'s are user/', url('student/home.php') === BASE_URL . '/user/home.php');
$_SESSION['student'] = ['id' => 5, 'type' => Student::TYPE_STUDENT];
check('an institute student\'s are student/', url('student/home.php') === BASE_URL . '/student/home.php');
$_SESSION['student'] = ['name' => 'x'];
check('Google\'s callback is never moved', url('student/google_callback.php') === BASE_URL . '/student/google_callback.php');
$_SESSION['staff'] = ['id' => 1, 'role' => ROLE_EDITOR];
check('public_url() carries no role', str_ends_with(public_url('qbank/questions.php'), BASE_URL . '/qbank/questions.php') && str_ends_with(public_url('student/home.php'), BASE_URL . '/student/home.php'));
$_SESSION = [];

// ---- over HTTP --------------------------------------------------------------------------
$tag = strtoupper(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$students = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'guest_verify', 'maintenance_mode'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('guest_verify', 'off');
access_open();
$jars = [];

try {
    foreach (['ed' => ROLE_EDITOR, 'ad' => ROLE_ADMIN, 'su' => ROLE_SUPER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_ru_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ ru $k", 'role' => $role]);
        $page = $k === 'su' ? 'super/login.php' : 'login.php';
        $jars[$k] = (string)tempnam(sys_get_temp_dir(), 'ru');
        $h = http($jars[$k], $page)['body'];
        http($jars[$k], $page, ['_csrf' => csrf($h), 'username' => "zz_ru_{$k}_$tag", 'password' => $pw]);
    }

    // Editor.
    $r = http($jars['ed'], 'editor/questions.php', null, PAGE);
    check('an editor\'s Questions open at editor/', $r['code'] === 200 && str_contains($r['body'], 'id="bulk-form"'));
    check('its menu links are editor/', str_contains($r['body'], '/pn-mcq/editor/questions.php') && !str_contains($r['body'], 'href="/pn-mcq/qbank/'));
    $r = http($jars['ed'], 'qbank/questions.php?q=zz&page=2', null, PAGE);
    check('the old address goes to editor/, with its query', $r['code'] === 302 && $r['loc'] === '/pn-mcq/editor/questions.php?q=zz&page=2', $r['loc']);
    $r = http($jars['ed'], 'qbank/questions', null, PAGE);
    check('without .php it stays without', $r['code'] === 302 && $r['loc'] === '/pn-mcq/editor/questions', $r['loc']);
    check('an address without .php opens in place', http($jars['ed'], 'editor/questions', null, PAGE)['code'] === 200);
    $r = http($jars['ed'], 'admin/qbank/questions.php', null, PAGE);
    check('the admin\'s address goes to the editor\'s', $r['code'] === 302 && $r['loc'] === '/pn-mcq/editor/questions.php');
    $r = http($jars['ed'], 'qbank/notices.php', null, FETCH);
    check('a fetch at an old address is never redirected', $r['code'] === 200 && is_array(json_decode($r['body'], true)));
    $r = http($jars['ed'], 'qbank/questions.php');
    check('nor a plain request', $r['code'] === 200);
    $nb = json_decode(http($jars['ed'], 'editor/notices.php', null, FETCH)['body'], true);
    check('the bell answers at editor/', is_array($nb) && array_key_exists('items', $nb));
    $t = csrf(http($jars['ed'], 'editor/questions.php', null, PAGE)['body']);
    $r = http($jars['ed'], 'editor/notices.php', ['_csrf' => $t], FETCH);
    check('a POST through an alias keeps its body', $r['code'] === 200 && (json_decode($r['body'], true)['ok'] ?? false) === true, $r['body']);
    check('the address is not a lock: an editor at admin/ is still refused', http($jars['ed'], 'admin/students.php', null, PAGE)['code'] === 302
        && !str_contains(http($jars['ed'], 'superadmin/index.php', null, PAGE)['body'], 'Super admin'));

    // Admin.
    $r = http($jars['ad'], 'admin/dashboard.php', null, PAGE);
    check('an admin\'s menu has admin/qbank/', $r['code'] === 200 && str_contains($r['body'], '/pn-mcq/admin/qbank/questions.php'));
    $r = http($jars['ad'], 'qbank/chapters.php', null, PAGE);
    check('an admin\'s old bank address goes to admin/qbank/', $r['code'] === 302 && $r['loc'] === '/pn-mcq/admin/qbank/chapters.php');
    check('admin/qbank/ opens', http($jars['ad'], 'admin/qbank/chapters.php', null, PAGE)['code'] === 200);
    $r = http($jars['ad'], 'editor/chapters.php', null, PAGE);
    check('the editor\'s address goes to the admin\'s', $r['code'] === 302 && $r['loc'] === '/pn-mcq/admin/qbank/chapters.php');

    // Super admin.
    $r = http($jars['su'], 'super/index.php', null, PAGE);
    check('the super admin\'s old address goes to superadmin/', $r['code'] === 302 && $r['loc'] === '/pn-mcq/superadmin/index.php', $r['loc']);
    $r = http($jars['su'], 'superadmin/', null, PAGE);
    check('superadmin/ opens the overview', $r['code'] === 200 && str_contains($r['body'], '/pn-mcq/superadmin/admin/students.php'));
    $r = http($jars['su'], 'admin/students.php', null, PAGE);
    check('admin pages go to superadmin/admin/', $r['code'] === 302 && $r['loc'] === '/pn-mcq/superadmin/admin/students.php');
    $r = http($jars['su'], 'qbank/questions.php', null, PAGE);
    check('bank pages go to superadmin/qbank/', $r['code'] === 302 && $r['loc'] === '/pn-mcq/superadmin/qbank/questions.php');
    check('superadmin/admin/ and superadmin/qbank/ open', http($jars['su'], 'superadmin/admin/students.php', null, PAGE)['code'] === 200
        && http($jars['su'], 'superadmin/qbank/questions.php', null, PAGE)['code'] === 200);
    $r = http((string)tempnam(sys_get_temp_dir(), 'ru'), 'superadmin', null, PAGE);
    check('superadmin without the slash gets it', $r['code'] === 302 && str_ends_with($r['loc'], '/superadmin/'));
    set_setting('maintenance_mode', '1');
    $anon = (string)tempnam(sys_get_temp_dir(), 'ru');
    $r = http($anon, 'superadmin/login.php', null, PAGE);
    check('in maintenance the super admin\'s sign-in stays open at its new address', $r['code'] === 200 && str_contains($r['body'], 'name="password"'));
    check('while other pages are closed', http($anon, 'student/info.php', null, PAGE)['code'] === 503);
    set_setting('maintenance_mode', (string)($saved['maintenance_mode'] ?? '0'));
    @unlink($anon);

    // A guest.
    $g = (string)tempnam(sys_get_temp_dir(), 'ru');
    $jars['g'] = $g;
    $h = http($g, 'student/info.php')['body'];
    http($g, 'student/info.php', ['_csrf' => csrf($h), 'name' => 'ZZ Ru Guest', 'phone' => '9' . substr((string)random_int(100000000, 999999999), 0, 9), 'email' => '']);
    $r = http($g, 'student/select.php?mode=practice', null, PAGE);
    check('a guest\'s pages go to guest/', $r['code'] === 302 && $r['loc'] === '/pn-mcq/guest/select.php?mode=practice', $r['code'] . ' ' . $r['loc']);
    $r = http($g, 'guest/select.php?mode=practice', null, PAGE);
    check('and open there, with guest/ links', $r['code'] === 200 && str_contains($r['body'], '/pn-mcq/guest/'));

    // An institute student and a user.
    foreach (['student' => 'staff', 'user' => 'self'] as $kind => $source) {
        $roll = "ZZRU$tag" . strtoupper($kind[0]);
        $sid = Db::insert('students', ['roll_no' => $roll, 'name' => "ZZ Ru $kind", 'password_hash' => password_hash('secret12', PASSWORD_DEFAULT), 'signup_source' => $source, 'email' => strtolower($roll) . '@example.com']);
        $students[] = $sid;
        consent_ok($sid);
        $j = (string)tempnam(sys_get_temp_dir(), 'ru');
        $jars[$kind] = $j;
        $l = http($j, 'student/login.php')['body'];
        http($j, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => $kind === 'user' ? strtolower($roll) . '@example.com' : $roll, 'password' => 'secret12']);
        $other = $kind === 'student' ? 'user' : 'student';
        $r = http($j, $other . '/home.php', null, PAGE);
        check("an account of kind $kind is sent to $kind/", $r['code'] === 302 && $r['loc'] === "/pn-mcq/$kind/home.php", $r['code'] . ' ' . $r['loc']);
        check("and $kind/home.php opens", http($j, "$kind/home.php", null, PAGE)['code'] === 200);
    }
} finally {
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_ru_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($students as $sid) {
        foreach (['student_logins', 'student_sessions', 'consents'] as $t) {
            Db::run("DELETE FROM $t WHERE student_id = ?", [$sid]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    }
    Db::run("DELETE FROM consents WHERE name = 'ZZ Ru Guest'");
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
