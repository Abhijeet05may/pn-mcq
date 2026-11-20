<?php
// super/setup.php over HTTP: only the super admin opens it; the kinds are
// offered; a kind's form ticks its subjects and courses; a bad form is
// refused on the page; "Review changes" lists the plan and changes
// nothing; "Apply" with nothing reviewed is refused; and, when this
// copy's own lists are reviewed unchanged, applying saves only the
// settings (put back afterwards). Applying presets for real is
// tools/test_site_profile.php, on a database of its own.
//
//     php tools/test_setup_http.php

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
function clean(string $h): bool
{
    return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>/', $h);
}
function snapshot(): string
{
    return json_encode([
        Db::all('SELECT id, name, is_active FROM subjects ORDER BY id'),
        Db::all('SELECT id, name, is_active FROM courses ORDER BY id'),
        Db::all('SELECT id, code, is_active, category FROM exam_patterns ORDER BY id'),
    ]);
}

$keys = ['institute_name', 'brand_short', 'site_city', 'site_about', 'site_type', 'site_setup_at'];
$before = [];
foreach ($keys as $k) {
    $before[$k] = Db::value('SELECT setting_value FROM app_settings WHERE setting_key = ?', [$k]);
}
$pw = 'Zz#' . bin2hex(random_bytes(4));
Db::insert('admin_users', ['username' => 'zz_sp_super', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'superadmin']);
Db::insert('admin_users', ['username' => 'zz_sp_admin', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'admin']);

try {
    $ad = tempnam(sys_get_temp_dir(), 'a');
    $h = http($ad, 'login.php')['body'];
    http($ad, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_sp_admin', 'password' => $pw]);
    $r = http($ad, 'super/setup.php');
    check('an admin cannot open it', $r['code'] !== 200 || !str_contains($r['body'], 'What kind of institute'));

    $su = tempnam(sys_get_temp_dir(), 's');
    $h = http($su, 'super/login.php')['body'];
    http($su, 'super/login.php', ['_csrf' => csrf($h), 'username' => 'zz_sp_super', 'password' => $pw]);
    $p = http($su, 'super/setup.php');
    check('the super admin opens it', $p['code'] === 200 && str_contains($p['body'], 'What kind of institute') && clean($p['body']));
    check('every kind is offered', substr_count($p['body'], 'class="profile-type ') === count(SiteProfile::TYPES));
    check('the menu has Site profile', str_contains($p['body'], 'superadmin/setup.php'));

    $g = http($su, 'super/setup.php?type=govt');
    check('a kind\'s form ticks its courses', $g['code'] === 200 && preg_match('/value="SSC CGL" checked/', $g['body']) === 1 && clean($g['body']));
    check('and its subjects', preg_match('/value="Reasoning" checked/', $g['body']) === 1);
    check('the other kinds\' courses are offered, unticked', preg_match('/value="Class 10" >/', $g['body']) === 1);
    check('the plain-practice note names the kind\'s marking', str_contains($g['body'], '+2 and −0.5'));
    $t = csrf($g['body']);

    $snap = snapshot();
    $r = http($su, 'super/setup.php?type=govt', ['_csrf' => $t, 'action' => 'review', 'type' => 'govt', 'subjects' => [], 'courses' => ['SSC CGL'], 'institute_name' => 'X']);
    check('a form with no subject is refused on the page', str_contains($r['body'], 'at least one subject') && clean($r['body']));
    $r = http($su, 'super/setup.php?type=govt', ['_csrf' => $t, 'action' => 'review', 'type' => 'govt', 'subjects' => ['Reasoning'],
        'courses' => ['SSC CGL', 'IBPS PO'], 'courses_extra' => 'ZZ Typed course', 'institute_name' => 'ZZ Academy', 'brand_short' => 'zz', 'city' => '', 'about' => '']);
    check('review lists what will change', str_contains($r['body'], 'What will change') && str_contains($r['body'], 'Add the course &quot;SSC CGL&quot;') && str_contains($r['body'], 'ZZ Typed course'));
    check('and offers to apply it', str_contains($r['body'], 'Apply these changes'));
    check('the form keeps what was typed', str_contains($r['body'], 'ZZ Typed course</textarea>') && str_contains($r['body'], 'value="ZZ Academy"'));
    check('reviewing changes nothing', snapshot() === $snap);

    $fresh = tempnam(sys_get_temp_dir(), 'f');
    $h = http($fresh, 'super/login.php')['body'];
    http($fresh, 'super/login.php', ['_csrf' => csrf($h), 'username' => 'zz_sp_super', 'password' => $pw]);
    $t2 = csrf(http($fresh, 'super/setup.php')['body']);
    $r = http($fresh, 'super/setup.php', ['_csrf' => $t2, 'action' => 'apply']);
    check('apply with nothing reviewed is refused', str_contains($r['body'], 'Nothing is waiting') && snapshot() === $snap);

    // This copy's own lists, unchanged: applying may only save settings.
    $same = ['type' => 'jee_neet', 'subjects' => array_values(Subject::options()), 'courses' => Course::names(true),
        'institute_name' => 'ZZ Same Academy', 'brand_short' => 'ZS', 'city' => 'Delhi', 'about' => ''];
    if (count(SiteProfile::plan($same)['steps']) === 0) {
        $r = http($su, 'super/setup.php?type=jee_neet', ['_csrf' => $t, 'action' => 'review'] + $same);
        check('this copy\'s own lists plan only the settings', substr_count($r['body'], '<li>') >= 1 && !str_contains($r['body'], 'Add the course'));
        $r = http($su, 'super/setup.php', ['_csrf' => $t, 'action' => 'apply']);
        settings_cache(true);
        check('applying redirects with a message', $r['code'] === 302 && str_contains($r['loc'], 'superadmin/setup.php'));
        check('the settings are saved', get_setting('institute_name') === 'ZZ Same Academy' && get_setting('site_type') === 'jee_neet' && get_setting('site_city') === 'Delhi');
        check('nothing else changed', snapshot() === $snap);
        $p = http($su, 'super/setup.php');
        check('the page says when it was applied', str_contains($p['body'], 'Applied on') && str_contains($p['body'], '(now)'));
    } else {
        echo "skip applying: this copy has switched-off courses or subjects a review would change\n";
    }
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($before as $k => $v) {
        if ($v === null) {
            Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]);
        } else {
            set_setting($k, (string)$v);
        }
    }
    Db::run("DELETE FROM admin_users WHERE username IN ('zz_sp_super', 'zz_sp_admin')");
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
