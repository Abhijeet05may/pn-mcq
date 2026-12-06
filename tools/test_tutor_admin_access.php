<?php
// Teacher users run by the admin (1.82.0): the pages moved from super/ to
// admin/ under two Control access parts, people.tutors and
// money.tutor_products. An admin opens both and acts (Staff activity names
// them); an editor never does; the super admin can lock either for admins;
// both are whole-institute parts; the old super/ addresses forward. Removes
// everything it made, and puts settings back.
//
//     php tools/test_tutor_admin_access.php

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
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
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

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$jars = [];
$tid = 0;
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'tutors_enabled'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('tutors_enabled', '1');
settings_cache(true);
$roleBefore = [];
foreach (['people.tutors', 'money.tutor_products'] as $k) {
    $roleBefore[$k] = Db::value("SELECT value FROM staff_permissions WHERE audience = 'role:admin' AND perm_key = ?", [$k]);
}
$signIn = static function (string $user, string $page) use (&$jars, $pw): string {
    $j = (string)tempnam(sys_get_temp_dir(), 'ta');
    $jars[] = $j;
    $h = http($j, $page)['body'];
    http($j, $page, ['_csrf' => csrf($h), 'username' => $user, 'password' => $pw]);
    return $j;
};

try {
    foreach (['admin' => ROLE_ADMIN, 'editor' => ROLE_EDITOR, 'su' => ROLE_SUPER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_ta_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ ta $k", 'role' => $role]);
    }
    $tid = Tutor::create("zz.ta.$tag@example.com", ['name' => 'Kiran Rao', 'institute_name' => "ZZ Kiran $tag", 'consent' => 1]);

    check('the two parts exist, editors may never hold them, and they belong to the whole institute', isset(StaffAccess::PERMS['people.tutors'], StaffAccess::PERMS['money.tutor_products'])
        && StaffAccess::PERMS['people.tutors'][3] === false && StaffAccess::PERMS['money.tutor_products'][3] === false
        && in_array('people.tutors', StaffAccess::WHOLE_INSTITUTE, true) && in_array('money.tutor_products', StaffAccess::WHOLE_INSTITUTE, true));
    check('each page is behind its part', (StaffAccess::PAGES['admin/tutors.php'] ?? '') === 'people.tutors' && (StaffAccess::PAGES['admin/tutor_devices.php'] ?? '') === 'people.tutors'
        && (StaffAccess::PAGES['admin/tutor_products.php'] ?? '') === 'money.tutor_products');

    // ---- an admin ------------------------------------------------------------------------------------
    $a = $signIn("zz_ta_admin_$tag", 'login.php');
    $tp = http($a, 'admin/tutors.php');
    check('an admin opens Teacher users, with the menu items', $tp['code'] === 200 && str_contains($tp['body'], 'Kiran Rao')
        && str_contains($tp['body'], 'admin/tutors.php') && str_contains($tp['body'], 'admin/tutor_products.php'));
    check('and Teacher products and a teacher\'s devices', http($a, 'admin/tutor_products.php')['code'] === 200 && http($a, 'admin/tutor_devices.php?id=' . $tid)['code'] === 200);
    http($a, 'admin/tutors.php', ['_csrf' => csrf($tp['body']), 'action' => 'access', 'id' => $tid, 'until' => date('Y-m-d', strtotime('+10 days')), 'papers' => '', 'questions' => '']);
    check('the admin gives access, and Staff activity names the admin', Tutor::find($tid)['access_until'] === date('Y-m-d', strtotime('+10 days'))
        && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'tutor.access' AND staff_id = ?", [$staff['admin']]));

    // ---- an editor -----------------------------------------------------------------------------------
    $e = $signIn("zz_ta_editor_$tag", 'login.php');
    $er = http($e, 'admin/tutors.php');
    check('an editor never opens Teacher users or Teacher products', $er['code'] !== 200 && !str_contains($er['body'], 'Kiran Rao')
        && http($e, 'admin/tutor_products.php')['code'] !== 200 && !str_contains(http($e, 'qbank/index.php')['body'], 'admin/tutors.php'));

    // ---- the super admin locks them for admins -------------------------------------------------------
    $suRow = (array)Db::one('SELECT * FROM admin_users WHERE id = ?', [$staff['su']]);
    StaffAccess::saveRole('admin', ['people.tutors' => 0], $suRow);
    StaffAccess::reset();
    $locked = http($a, 'admin/tutors.php');
    check('locked for admins, Teacher users answers 403, Teacher products still opens', $locked['code'] === 403 && http($a, 'admin/tutor_products.php')['code'] === 200);
    StaffAccess::saveRole('admin', ['people.tutors' => 1], $suRow);
    StaffAccess::reset();
    check('and opens again', http($a, 'admin/tutors.php')['code'] === 200);

    // ---- the super admin and the old addresses -------------------------------------------------------
    $s = $signIn("zz_ta_su_$tag", 'super/login.php');
    $old = http($s, 'superadmin/tutors.php?status=active');
    check('the old super admin address forwards to the admin page, query kept', $old['code'] === 301 && str_contains($old['loc'], 'admin/tutors.php?status=active'));
    $sp = http($s, 'superadmin/admin/tutors.php');
    check('the super admin opens it at their own address', $sp['code'] === 200 && str_contains($sp['body'], 'Kiran Rao'));
} finally {
    if ($tid) {
        Db::run('DELETE FROM tutors WHERE id = ?', [$tid]);
    }
    Db::run('DELETE FROM consents WHERE email = ?', ["zz.ta.$tag@example.com"]);
    foreach ($roleBefore as $k => $v) {
        $v === null || $v === false
            ? Db::run("DELETE FROM staff_permissions WHERE audience = 'role:admin' AND perm_key = ?", [$k])
            : Db::run("UPDATE staff_permissions SET value = ? WHERE audience = 'role:admin' AND perm_key = ?", [(int)$v, $k]);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach (['admin', 'editor', 'su'] as $k) {
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_ta_{$k}_$tag"]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    StaffAccess::reset();
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
