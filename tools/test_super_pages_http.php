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
foreach (['staff_digest_to', 'site_address', 'institute_name', 'brand_short', 'brand_tagline', 'contact_phone', 'contact_email', 'contact_whatsapp', 'grievance_name', 'grievance_email', 'grievance_phone', 'legal_address'] as $k) {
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

    // ---- Sign-in & email -----------------------------------------------------------------
    $r = http($j, 'super/signin.php');
    $h = $r['body'];
    check('signin: opens clean', $r['code'] === 200 && clean($h) && str_contains($h, 'Outgoing email') && str_contains($h, 'Sign in with Google'));
    check('signin: its windows are on the page, closed', win($h, 'test') === false && win($h, 'notify') === false && win($h, 'accounts') === false && win($h, 'google') === false && win($h, 'guest') === false);
    http($j, 'super/signin.php', ['_csrf' => csrf($h), 'action' => 'notify', 'staff_digest_to' => 'zz.office@devices.local', 'site_address' => (string)$keep['site_address']]);
    settings_cache(true);
    check('signin: the news settings save', get_setting('staff_digest_to') === 'zz.office@devices.local');
    $r = http($j, 'super/signin.php', ['_csrf' => csrf($h), 'action' => 'notify', 'staff_digest_to' => 'not-an-email', 'site_address' => '']);
    check('signin: a refused save opens its window again', win($r['body'], 'notify') === true && str_contains($r['body'], 'does not look like an email address') && str_contains($r['body'], 'value="not-an-email"'));

    // ---- Admins ----------------------------------------------------------------------------
    $r = http($j, 'super/admins.php');
    $h = $r['body'];
    check('admins: opens clean', $r['code'] === 200 && clean($h) && str_contains($h, 'Admins and super admins'));
    check('admins: the add and limits windows are on the page, closed', win($h, 'add') === false && win($h, 'limits') === false);
    $r = http($j, 'super/admins.php', ['_csrf' => csrf($h), 'username' => 'zz_sp_new_' . $tag, 'role' => 'admin', 'password' => 'short', 'password_again' => 'short']);
    check('admins: a refused new admin reopens the add window with the username', win($r['body'], 'add') === true && str_contains($r['body'], 'value="zz_sp_new_' . $tag . '"'));

    // ---- Courses ---------------------------------------------------------------------------
    $r = http($j, 'super/courses.php');
    check('courses: opens clean with the form window closed', $r['code'] === 200 && clean($r['body']) && win($r['body'], 'course') === false);
    $cid = (int)Db::value('SELECT id FROM courses ORDER BY id LIMIT 1');
    check('courses: Edit opens the window filled in', win(http($j, 'super/courses.php?edit=' . $cid)['body'], 'course') === true);

    // ---- AI helpers ------------------------------------------------------------------------
    $r = http($j, 'super/ai.php');
    $h = $r['body'];
    check('ai: opens clean', $r['code'] === 200 && clean($h) && str_contains($h, 'Question generator') && str_contains($h, 'Backup models'));
    check('ai: its four windows are on the page, closed', win($h, 'provider') === false && win($h, 'generator') === false && win($h, 'backups') === false && win($h, 'fixer') === false);
    check('ai: no key in the page', !preg_match('/name="api_key"[^>]*value="[^"]+"/', $h));

    // ---- AI fixer --------------------------------------------------------------------------
    $r = http($j, 'super/ai_fix_run.php');
    $h = $r['body'];
    check('fixer: opens clean with the run window closed', $r['code'] === 200 && clean($h) && win($h, 'run') === false && str_contains($h, 'id="fx-run-panel"'));
    $est = json_decode(http($j, 'super/ai_fix_run.php', ['_csrf' => csrf($h), 'action' => 'estimate', 'mode' => 'errors_only'])['body'], true);
    check('fixer: the estimate gives the cost in rupees', is_array($est) && ($est['ok'] ?? false) && str_starts_with((string)($est['inr'] ?? ''), '₹'));

    // ---- Error log -------------------------------------------------------------------------
    error_log('ZZ log probe ' . $tag);
    $r = http($j, 'super/logs.php?q=' . urlencode('ZZ log probe ' . $tag));
    $h = $r['body'];
    check('logs: opens clean and finds an entry', $r['code'] === 200 && clean($h) && str_contains($h, 'class="lg-item"') && str_contains($h, $tag));
    check('logs: emptying it asks in a window first', win($h, 'clear') === false);

    // ---- Backup ----------------------------------------------------------------------------
    $r = http($j, 'super/backup.php');
    $h = $r['body'];
    check('backup: opens clean, the download asks in a window', $r['code'] === 200 && clean($h) && win($h, 'database') === false);
    check('backup: the blog pictures folder is offered', str_contains($h, 'uploads/blog/'));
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
