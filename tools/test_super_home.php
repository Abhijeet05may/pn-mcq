<?php
// The super admin's overview (super/index.php): opens clean with its
// health check, waiting work and figures; a failed sign-in shows and is
// cleared with the button; an admin cannot open it.
//
//     php tools/test_super_home.php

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
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_FOLLOWLOCATION => 1]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string)curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    return ['body' => $body, 'code' => $code];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function clean(string $h): bool
{
    return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Something went wrong/', $h);
}

$tag = bin2hex(random_bytes(3));
$pw = 'Sh#' . $tag . 'x1';
$su = Db::insert('admin_users', ['username' => 'zz_sh_su_' . $tag, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ Super', 'role' => 'superadmin']);
$ad = Db::insert('admin_users', ['username' => 'zz_sh_ad_' . $tag, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ Admin', 'role' => 'admin']);
try {
    $j = (string)tempnam(sys_get_temp_dir(), 'c');
    $h = http($j, 'super/login.php')['body'];
    http($j, 'super/login.php', ['_csrf' => csrf($h), 'username' => 'zz_sh_su_' . $tag, 'password' => $pw]);
    $r = http($j, 'super/index.php');
    $h = $r['body'];
    check('the overview opens clean', $r['code'] === 200 && clean($h));
    check('it greets by name and has its parts', str_contains($h, 'ZZ Super') && str_contains($h, 'Health check') && str_contains($h, 'Waiting for someone')
        && str_contains($h, 'Tests finished, last 14 days') && str_contains($h, 'Super admin tools'));
    check('it lists the staff', str_contains($h, 'ZZ Admin'));
    check('every health line carries a state', preg_match_all('/class="sa-check is-(ok|warn|bad)"/', $h) >= 3);

    Db::insert('login_attempts', ['username' => 'zz_sh_locked_' . $tag, 'ip_address' => '203.0.113.9', 'attempted_at' => date('Y-m-d H:i:s')]);
    $h = http($j, 'super/index.php')['body'];
    check('a failed sign-in is shown', str_contains($h, 'zz_sh_locked_' . $tag) && str_contains($h, 'clear_locks'));
    http($j, 'super/index.php', ['_csrf' => csrf($h), 'action' => 'clear_locks']);
    check('and cleared with the button', (int)Db::value('SELECT COUNT(*) FROM login_attempts WHERE username = ?', ['zz_sh_locked_' . $tag]) === 0);

    $a = (string)tempnam(sys_get_temp_dir(), 'c');
    $h = http($a, 'login.php')['body'];
    http($a, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_sh_ad_' . $tag, 'password' => $pw]);
    $r = http($a, 'super/index.php');
    check('an admin cannot open it', !str_contains($r['body'], 'Health check'));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    Db::run('DELETE FROM admin_users WHERE id IN (?, ?)', [$su, $ad]);
    Db::run('DELETE FROM login_attempts WHERE username LIKE ?', ['zz_sh_%']);
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
