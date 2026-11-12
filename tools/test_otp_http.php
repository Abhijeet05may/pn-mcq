<?php
// Sign-in codes over HTTP: the guest form asks for a code when the super
// admin turns it on, no student page opens until it is typed, and the
// test the guest then starts is marked as email-confirmed. Needs the file
// mail driver (nothing set up on this machine). Cleans up after itself.
//
//     php tools/test_otp_http.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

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
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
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
    preg_match('/name="_csrf" value="([^"]+)"/', $html, $m);
    return $m[1] ?? '';
}
/** The code in the newest outbox message to $to, or ''. */
function lastCode(string $to): string
{
    $files = glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $to) . '.eml') ?: [];
    sort($files);
    $f = end($files);
    if (!$f) return '';
    $raw = (string)file_get_contents($f);
    if (preg_match('/text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $m)) {
        $raw = base64_decode(preg_replace('/\s+/', '', $m[1]));
    }
    return preg_match('/\b(\d{6})\b/', $raw, $m) ? $m[1] : '';
}

if (MAIL_CRED !== null || Mailer::config()['driver'] !== 'file') {
    echo "This test needs the file mail driver (no mail set up on this machine).\n";
    exit(1);
}

$tag = bin2hex(random_bytes(3));
$email = "zz.guest.$tag@example.com";
$saved = ['guest_verify' => get_setting('guest_verify'), 'student_login' => get_setting('student_login')];
$jar = tempnam(sys_get_temp_dir(), 'j');

try {
    set_setting('student_login', 'optional');

    // Off: the form works as before.
    set_setting('guest_verify', 'off');
    $h = http($jar, 'student/info.php')['body'];
    check('off: email is optional on the form', str_contains($h, 'Email (Optional)'));
    $r = http($jar, 'student/info.php', ['_csrf' => csrf($h), 'name' => 'ZZ Plain', 'phone' => '', 'email' => '']);
    check('off: a guest goes straight to the tests', str_contains($r['loc'], 'select.php'), $r['loc']);
    http($jar, 'student/logout.php');

    // On.
    set_setting('guest_verify', 'email');
    @unlink($jar);
    $jar = tempnam(sys_get_temp_dir(), 'j');
    $home = http($jar, '')['body'];
    check('on: the homepage form asks for the email', (bool)preg_match('/id="g-email"[^>]*required/', $home) && str_contains($home, 'We email you a code'));
    $h = http($jar, 'student/info.php')['body'];
    $r = http($jar, 'student/info.php', ['_csrf' => csrf($h), 'name' => 'ZZ Guest', 'phone' => '', 'email' => '']);
    check('on: no email, no test', str_contains($r['body'], 'We send a code to it') && $r['loc'] === '', $r['loc']);
    $r = http($jar, 'student/info.php', ['_csrf' => csrf($h), 'name' => 'ZZ Guest', 'phone' => '9800033333', 'email' => strtoupper($email)]);
    check('on: the form sends a code and asks for it', str_contains($r['loc'], 'verify.php') && lastCode($email) !== '', $r['loc']);
    $v = http($jar, 'student/verify.php');
    check('the code page names the address', str_contains($v['body'], htmlspecialchars(strtoupper($email))) && str_contains($v['body'], 'one-time-code'));
    $sel = http($jar, 'student/select.php');
    check('no test page opens before the code', $sel['code'] === 302 && str_contains($sel['loc'], 'info.php'), $sel['code'] . ' ' . $sel['loc']);
    // The session was not lost by that redirect: the code page still works.
    $v = http($jar, 'student/verify.php');
    $code = lastCode($email);
    $r = http($jar, 'student/verify.php', ['_csrf' => csrf($v['body']), 'code' => $code === '123456' ? '654321' : '123456']);
    check('a wrong code is refused', str_contains($r['body'], 'not right') && $r['loc'] === '');
    $r = http($jar, 'student/verify.php', ['_csrf' => csrf($r['body']), 'action' => 'resend']);
    check('a new code waits a minute', str_contains($r['body'], 'seconds'));
    $r = http($jar, 'student/verify.php', ['_csrf' => csrf($r['body']), 'code' => " $code "]);
    check('the right code lets the guest in', str_contains($r['loc'], 'select.php'), $r['loc'] . ' ' . strip_tags(substr($r['body'], 0, 400)));
    $sel = http($jar, 'student/select.php');
    check('and the tests open', $sel['code'] === 200, (string)$sel['code']);

    $chapter = (int)Db::value('SELECT c.id FROM chapters c JOIN questions q ON q.chapter_id = c.id WHERE c.is_visible = 1 AND q.is_active = 1 LIMIT 1');
    // select.php carries no form token; the details page does, in the same session.
    $tokenPage = http($jar, 'student/info.php')['body'];
    $r = http($jar, 'student/start.php', ['_csrf' => csrf($tokenPage), 'mode' => 'practice', 'chapter_id' => $chapter, 'level' => 'mixed']);
    $row = Db::one('SELECT * FROM quiz_attempts WHERE LOWER(email) = ? ORDER BY id DESC LIMIT 1', [$email]);
    check('the test is marked as email-confirmed', $row && (int)$row['email_verified'] === 1, $r['code'] . ' ' . $r['loc'] . ' ' . strip_tags(substr($r['body'], 0, 600)));
    check('the code page is gone once used', str_contains(http($jar, 'student/verify.php')['loc'], 'info.php'));

    // A guest let in before the code was required is sent back to the form.
    @unlink($jar);
    $jar = tempnam(sys_get_temp_dir(), 'j');
    set_setting('guest_verify', 'off');
    $h = http($jar, 'student/info.php')['body'];
    http($jar, 'student/info.php', ['_csrf' => csrf($h), 'name' => 'ZZ Early', 'phone' => '', 'email' => '']);
    set_setting('guest_verify', 'email');
    $sel = http($jar, 'student/select.php');
    check('a guest from before is asked for the code too', str_contains($sel['loc'], 'info.php'), $sel['loc']);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    Db::run('DELETE FROM quiz_attempts WHERE LOWER(email) = ?', [$email]);
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$email]);
    foreach (glob(Mailer::outboxDir() . "/*zz.guest.$tag*") ?: [] as $f) { @unlink($f); }
    @unlink($jar);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
