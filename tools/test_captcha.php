<?php
// The picture CAPTCHA (lib/Captcha.php) and its use on the entry forms:
// the picture carries no readable text, an answer works once, a wrong
// answer or a filled honeypot is refused, a wrong picture is never
// counted as a wrong password, and "New picture" changes the answer.
//
//     php tools/test_captcha.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';

$base = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . substr($detail, 0, 300)) . "\n";
}
function http(string $jar, string $path, ?array $post = null): array
{
    global $base;
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($ch);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $hs), $m);
    return ['code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'loc' => $m[1] ?? '', 'body' => substr($raw, $hs)];
}
function csrf(string $html): string
{
    return preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) ? $m[1] : '';
}

// ---- the class --------------------------------------------------------
$code = Captcha::fresh('guest');
$svg = Captcha::svg('guest');
check('an answer is five letters or digits', (bool)preg_match('/^[A-Z2-9]{5}$/', $code), $code);
check('the picture is drawn, not written: no text, no answer in it', !str_contains($svg, '<text') && !str_contains($svg, $code)
    && substr_count($svg, '<path') >= 8, substr($svg, 0, 200));
check('the picture follows the page colour (day and night)', str_contains($svg, 'stroke="currentColor"'));
check('the right answer works, in any case', Captcha::check('guest', strtolower($code)));
check('but only once', !Captcha::check('guest', $code));
$code = Captcha::fresh('guest');
check('a wrong answer is refused', !Captcha::check('guest', 'ZZZZZ'));
check('and spends the picture', !Captcha::check('guest', $code));
$code = Captcha::fresh('guest');
check('a filled honeypot is refused, even with the right answer', !Captcha::check('guest', $code, 'http://spam'));
$code = Captcha::fresh('guest');
$_SESSION['captcha']['guest']['at'] = time() - 3600;
check('an old picture is refused', !Captcha::check('guest', $code));
$a = Captcha::fresh('signup');
check('each form has its own answer', !Captcha::check('login', $a) && Captcha::check('signup', $a));

// ---- on the pages -----------------------------------------------------
$saved = [];
foreach (['guest_verify', 'student_login'] as $k) { $saved[$k] = get_setting($k); }
set_setting('guest_verify', 'off');
set_setting('student_login', 'optional');
$jar = (string)tempnam(sys_get_temp_dir(), 'c');
$roll = 'ZZCAP' . bin2hex(random_bytes(2));
$sid = Db::insert('students', ['roll_no' => strtoupper($roll), 'name' => 'ZZ Captcha', 'password_hash' => password_hash('right-pass', PASSWORD_DEFAULT)]);
consent_ok($sid);
try {
    foreach (['student/info.php', 'student/login.php', 'student/login.php?code=1', 'student/forgot.php'] as $page) {
        $b = http($jar, $page)['body'];
        check('the picture and its reload button are on ' . $page, str_contains($b, 'captcha-svg') && str_contains($b, 'name="captcha"')
            && (bool)preg_match('/class="captcha-new"[^>]*aria-label="Show a new picture"[^>]*><svg/', $b));
    }
    $h = http($jar, 'student/info.php')['body'];
    $r = http($jar, 'student/info.php', ['_csrf' => csrf($h), 'name' => 'ZZ Guest', 'phone' => '', 'email' => '', 'agree' => '1', 'age' => 'adult', 'captcha' => 'ZZZZZ']);
    check('guest form: a wrong picture is refused', str_contains($r['body'], 'did not match the picture') && $r['loc'] === '');
    $right = captcha_code($jar, 'guest');
    $r = http($jar, 'student/info.php', ['_csrf' => csrf($r['body']), 'name' => 'ZZ Guest', 'phone' => '', 'email' => '', 'agree' => '1', 'age' => 'adult', 'captcha' => $right, 'website' => 'x']);
    check('guest form: a filled honeypot is refused', $r['loc'] === '');
    $right = captcha_code($jar, 'guest');
    $r = http($jar, 'student/info.php', ['_csrf' => csrf($r['body']), 'name' => 'ZZ Guest', 'phone' => '', 'email' => '', 'agree' => '1', 'age' => 'adult', 'captcha' => $right, 'website' => '']);
    check('guest form: the right picture lets the guest in', str_contains($r['loc'], 'select.php'), $r['loc']);

    @unlink($jar);
    $jar = (string)tempnam(sys_get_temp_dir(), 'c');
    $before = (int)Db::value('SELECT COUNT(*) FROM login_attempts WHERE username = ?', ['student:' . strtoupper($roll)]);
    $h = http($jar, 'student/login.php')['body'];
    $r = http($jar, 'student/login.php', ['_csrf' => csrf($h), 'roll_no' => $roll, 'password' => 'right-pass', 'captcha' => 'ZZZZZ']);
    $after = (int)Db::value('SELECT COUNT(*) FROM login_attempts WHERE username = ?', ['student:' . strtoupper($roll)]);
    check('sign-in: a wrong picture is refused, even with the right password', str_contains($r['body'], 'did not match the picture') && $r['loc'] === '');
    check('sign-in: and is not counted as a wrong password', $after === $before, "$before -> $after");
    $first = captcha_code($jar, 'login');
    $new = http($jar, 'student/captcha.php?f=login');
    $second = captcha_code($jar, 'login');
    check('"New picture" gives a new picture and answer', $new['code'] === 200 && str_contains($new['body'], '<svg') && $first !== '' && $second !== '' && $first !== $second);
    check('an unknown form is refused', http($jar, 'student/captcha.php?f=nope')['code'] === 404);
    $r = http($jar, 'student/login.php', ['_csrf' => csrf($r['body']), 'roll_no' => $roll, 'password' => 'right-pass', 'captcha' => $second]);
    check('sign-in: the new picture\'s answer works', str_contains($r['loc'], 'home.php'), $r['loc']);
} finally {
    foreach ($saved as $k => $v) { $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v); }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ['student:' . strtoupper($roll)]);
    Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    @unlink($jar);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
