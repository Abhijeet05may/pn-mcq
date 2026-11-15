<?php
// The super admin's settings pages after their redesign, with forms in
// windows (includes/popup.php): each opens clean, each window is on the
// page closed, ?open=<id> prints it open, a save still works, and a
// refused save opens its window again with the reason. Restores every
// setting it touches.
//
//     php tools/test_super_pages_http.php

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
/** Is window $id on the page, and printed open? */
function win(string $h, string $id): ?bool
{
    if (!preg_match('/<dialog class="pp[^"]*" id="pp-' . preg_quote($id, '/') . '"[^>]*>/', $h, $m)) {
        return null;
    }
    return str_contains($m[0], ' open');
}

$tag = bin2hex(random_bytes(3));
$pw = 'Sp#' . $tag . 'x1';
$su = Db::insert('admin_users', ['username' => 'zz_sp_' . $tag, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'superadmin']);
$keep = [];
foreach (['institute_name', 'brand_short', 'brand_tagline', 'contact_phone', 'contact_email', 'contact_whatsapp', 'grievance_name', 'grievance_email', 'grievance_phone', 'legal_address'] as $k) {
    $keep[$k] = get_setting($k);
}
try {
    $j = (string)tempnam(sys_get_temp_dir(), 'c');
    $h = http($j, 'super/login.php')['body'];
    http($j, 'super/login.php', ['_csrf' => csrf($h), 'username' => 'zz_sp_' . $tag, 'password' => $pw]);

    // ---- App details ---------------------------------------------------------------------
    $r = http($j, 'super/app.php');
    $h = $r['body'];
    check('app: opens clean', $r['code'] === 200 && clean($h) && str_contains($h, 'Maintenance mode'));
    check('app: its windows are on the page, closed', win($h, 'details') === false && win($h, 'logo') === false && win($h, 'icon') === false && win($h, 'maintenance') === false);
    check('app: ?open= prints that window open', win(http($j, 'super/app.php?open=details')['body'], 'details') === true);
    http($j, 'super/app.php', ['_csrf' => csrf($h), 'action' => 'details', 'brand_tagline' => 'ZZ tagline ' . $tag] + array_map('strval', $keep) + ['brand_tagline' => '']);
    settings_cache(true);
    check('app: the details save', get_setting('brand_tagline') === 'ZZ tagline ' . $tag);
    $r = http($j, 'super/app.php', ['_csrf' => csrf($h), 'action' => 'details', 'institute_name' => '', 'brand_tagline' => 'x']);
    check('app: a refused save opens its window again with the reason', win($r['body'], 'details') === true && str_contains($r['body'], 'The institute needs a name.'));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($keep as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, (string)$v);
    }
    Db::run('DELETE FROM admin_users WHERE id = ?', [$su]);
    Db::run("DELETE FROM login_attempts WHERE username LIKE 'zz_sp_%'");
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
