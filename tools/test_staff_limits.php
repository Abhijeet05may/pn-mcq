<?php
// Staff limits (lib/StaffLimit.php) over HTTP: the super admin sets them
// on super/admins.php; a full role refuses a new account, a disabled one
// switched back on and a role change into it, on both staff screens;
// an account already counted can still be edited; super admins are never
// limited; lowering a limit switches nobody off; empty means no limit.
// Restores the settings and removes its accounts.
//
//     php tools/test_staff_limits.php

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
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1]);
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
function acct(string $u): ?array
{
    return Db::one('SELECT * FROM admin_users WHERE username = ?', [$u]);
}

$before = [get_setting('staff_max_admins'), get_setting('staff_max_editors')];
$pw = 'Zz#' . bin2hex(random_bytes(4));
Db::insert('admin_users', ['username' => 'zz_sl_super', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'superadmin']);

try {
    $su = tempnam(sys_get_temp_dir(), 's');
    $h = http($su, 'super/login.php')['body'];
    http($su, 'super/login.php', ['_csrf' => csrf($h), 'username' => 'zz_sl_super', 'password' => $pw]);
    $page = http($su, 'super/admins.php');
    check('Admins page shows the limits form', str_contains($page['body'], 'Staff limits') && str_contains($page['body'], 'name="max_editors"'));
    $t = csrf($page['body']);

    $admins = StaffLimit::active(ROLE_ADMIN);
    $editors = StaffLimit::active(ROLE_EDITOR);
    foreach (['abc', '-1', '1000', '2.5'] as $bad) {
        $r = http($su, 'super/admins.php', ['_csrf' => $t, 'action' => 'limits', 'max_admins' => $bad, 'max_editors' => '']);
        check("limit \"$bad\" refused", str_contains($r['body'], 'whole number') && get_setting('staff_max_admins') === $before[0]);
    }
    $r = http($su, 'super/admins.php', ['_csrf' => $t, 'action' => 'limits', 'max_admins' => (string)($admins + 1), 'max_editors' => (string)($editors + 1)]);
    settings_cache(true);
    check('limits saved', $r['code'] === 302 && get_setting('staff_max_admins') === (string)($admins + 1) && get_setting('staff_max_editors') === (string)($editors + 1));
    check('usage shown', str_contains(http($su, 'super/admins.php')['body'], $admins . ' of ' . ($admins + 1) . ' active'));

    $add = static fn(string $u, string $role) => http($su, 'super/admins.php', ['_csrf' => $t, 'username' => $u, 'role' => $role, 'password' => 'secret123', 'password_again' => 'secret123']);
    $r = $add('zz_sl_a1', 'admin');
    check('one more admin fits', $r['code'] === 302 && acct('zz_sl_a1'));
    $r = $add('zz_sl_a2', 'admin');
    check('the next admin is refused', str_contains($r['body'], 'taken') && !acct('zz_sl_a2'));
    $r = $add('zz_sl_s1', 'superadmin');
    check('a super admin is never limited', $r['code'] === 302 && acct('zz_sl_s1'));

    // An admin manages editors on Staff.
    $ad = tempnam(sys_get_temp_dir(), 'a');
    $h = http($ad, 'login.php')['body'];
    http($ad, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_sl_a1', 'password' => 'secret123']);
    $sp = http($ad, 'admin/staff.php');
    check('Staff shows editor usage to an admin', str_contains($sp['body'], 'Editors: ' . $editors . ' of ' . ($editors + 1)));
    $ta = csrf($sp['body']);
    $save = static fn(string $jar, string $tok, array $f) => http($jar, 'admin/staff.php', $f + ['_csrf' => $tok, 'id' => 0, 'display_name' => '', 'role' => 'editor', 'is_active' => 1, 'password' => '']);

    $r = $save($ad, $ta, ['username' => 'zz_sl_e1', 'password' => 'secret123']);
    check('one more editor fits', $r['code'] === 302 && acct('zz_sl_e1'));
    $r = $save($ad, $ta, ['username' => 'zz_sl_e2', 'password' => 'secret123']);
    check('the next editor is refused', str_contains($r['body'], 'taken') && str_contains($r['body'], 'ask the super admin') && !acct('zz_sl_e2'));
    $r = $save($ad, $ta, ['username' => 'zz_sl_e0', 'password' => 'secret123', 'is_active' => 0]);
    check('a disabled editor can still be made', $r['code'] === 302 && acct('zz_sl_e0') && (int)acct('zz_sl_e0')['is_active'] === 0);

    $e1 = (int)acct('zz_sl_e1')['id'];
    $r = $save($ad, $ta, ['id' => $e1, 'username' => 'zz_sl_e1', 'display_name' => 'Renamed']);
    check('an editor already counted can be edited when full', $r['code'] === 302 && acct('zz_sl_e1')['display_name'] === 'Renamed');
    $r = $save($ad, $ta, ['id' => $e1, 'username' => 'zz_sl_e1', 'is_active' => 0]);
    check('disabling frees a place', $r['code'] === 302 && (int)acct('zz_sl_e1')['is_active'] === 0);
    $r = $save($ad, $ta, ['username' => 'zz_sl_e2', 'password' => 'secret123']);
    check('the freed place takes a new editor', $r['code'] === 302 && acct('zz_sl_e2'));
    $r = $save($ad, $ta, ['id' => $e1, 'username' => 'zz_sl_e1', 'is_active' => 1]);
    check('switching a disabled editor back on is refused when full', str_contains($r['body'], 'taken') && (int)acct('zz_sl_e1')['is_active'] === 0);

    $ts = csrf(http($su, 'admin/staff.php')['body']);
    $r = $save($su, $ts, ['id' => $e1, 'username' => 'zz_sl_e1', 'role' => 'admin', 'is_active' => 1]);
    check('a role change into a full role is refused', str_contains($r['body'], 'raise the limit on the Admins page') && acct('zz_sl_e1')['role'] === 'editor');

    http($su, 'super/admins.php', ['_csrf' => $t, 'action' => 'limits', 'max_admins' => '0', 'max_editors' => '0']);
    settings_cache(true);
    check('lowering a limit switches nobody off', StaffLimit::active(ROLE_EDITOR) === $editors + 1 && (int)acct('zz_sl_a1')['is_active'] === 1);
    check('over the limit shows as full', str_contains(http($su, 'admin/staff.php')['body'], ' — full'));

    http($su, 'super/admins.php', ['_csrf' => $t, 'action' => 'limits', 'max_admins' => '', 'max_editors' => '']);
    settings_cache(true);
    $r = $save($ad, $ta, ['username' => 'zz_sl_e3', 'password' => 'secret123']);
    check('empty means no limit', $r['code'] === 302 && acct('zz_sl_e3') && StaffLimit::max(ROLE_EDITOR) === null);
} finally {
    Db::run("DELETE FROM admin_users WHERE username LIKE 'zz_sl_%'");
    Db::run("DELETE FROM login_attempts WHERE username LIKE 'zz_sl_%'");
    set_setting('staff_max_admins', (string)($before[0] ?? ''));
    set_setting('staff_max_editors', (string)($before[1] ?? ''));
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
