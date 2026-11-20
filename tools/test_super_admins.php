<?php
// super/admins.php over HTTP. Cleans up after itself.   php tools/test_super_admins.php
require __DIR__ . '/../config/config.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
function http(string $jar, string $p, ?array $post = null): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1]);
    if ($post !== null) { curl_setopt($c, CURLOPT_POST, 1); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $r = (string)curl_exec($c); $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(.+)$/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'loc' => trim($m[1] ?? ''), 'body' => substr($r, $hs)];
}
function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }

$pw = 'Zz#' . bin2hex(random_bytes(4));
$superId = Db::insert('admin_users', ['username' => 'zz_sa_super', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'superadmin']);
try {
    $su = tempnam(sys_get_temp_dir(), 's');
    $h = http($su, 'super/login.php')['body'];
    http($su, 'super/login.php', ['_csrf' => csrf($h), 'username' => 'zz_sa_super', 'password' => $pw]);
    $p = http($su, 'super/admins.php');
    check('super admin opens Admins', $p['code'] === 200 && str_contains($p['body'], 'Add an admin') && !preg_match('/<b>(Warning|Fatal error)/', $p['body']));
    check('sidebar has Admins', str_contains($p['body'], 'superadmin/admins.php'));
    check('list shows admins, not editors', str_contains($p['body'], 'zz_sa_super') && !str_contains($p['body'], '>Editor<'));
    $t = csrf($p['body']);
    $r = http($su, 'super/admins.php', ['_csrf' => $t, 'username' => 'zz_sa_new', 'display_name' => 'New Admin', 'role' => 'admin', 'password' => 'secret123', 'password_again' => 'secret123']);
    $row = Db::one("SELECT * FROM admin_users WHERE username = 'zz_sa_new'");
    check('admin added', $r['code'] === 302 && $row && $row['role'] === 'admin' && (int)$row['is_active'] === 1 && password_verify('secret123', $row['password_hash']));
    check('new admin listed', str_contains(http($su, 'super/admins.php')['body'], 'zz_sa_new'));
    $r = http($su, 'super/admins.php', ['_csrf' => $t, 'username' => 'zz_sa_new', 'role' => 'admin', 'password' => 'secret123', 'password_again' => 'secret123']);
    check('duplicate username refused', str_contains($r['body'], 'already taken'));
    $r = http($su, 'super/admins.php', ['_csrf' => $t, 'username' => 'zz_sa_short', 'role' => 'admin', 'password' => 'abc', 'password_again' => 'abc']);
    check('short password refused', str_contains($r['body'], 'at least 8') && !Db::value("SELECT 1 FROM admin_users WHERE username = 'zz_sa_short'"));
    $r = http($su, 'super/admins.php', ['_csrf' => $t, 'username' => 'zz_sa_mis', 'role' => 'admin', 'password' => 'secret123', 'password_again' => 'secret124']);
    check('mismatched passwords refused', str_contains($r['body'], 'not the same'));
    $r = http($su, 'super/admins.php', ['_csrf' => $t, 'username' => 'zz_sa_ed', 'role' => 'editor', 'password' => 'secret123', 'password_again' => 'secret123']);
    check('a forged role becomes admin, never anything else', Db::value("SELECT role FROM admin_users WHERE username = 'zz_sa_ed'") === 'admin');

    $ad = tempnam(sys_get_temp_dir(), 'a');
    $h = http($ad, 'login.php')['body'];
    $r = http($ad, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_sa_new', 'password' => 'secret123']);
    check('new admin signs in at login.php', $r['code'] === 302 && !str_contains($r['loc'], 'login'), $r['loc']);
    $r = http($ad, 'super/admins.php');
    check('an admin cannot open Admins', $r['code'] === 302 && !str_contains($r['loc'], 'admins.php'), $r['loc']);
    $r = http($ad, 'super/admins.php', ['_csrf' => 'x', 'username' => 'zz_sa_hack', 'role' => 'superadmin', 'password' => 'secret123', 'password_again' => 'secret123']);
    check('an admin cannot add one by posting', !Db::value("SELECT 1 FROM admin_users WHERE username = 'zz_sa_hack'"));
} finally {
    Db::run("DELETE FROM admin_users WHERE username LIKE 'zz_sa_%'");
    Db::run("DELETE FROM login_attempts WHERE username LIKE 'zz_sa_%'");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
