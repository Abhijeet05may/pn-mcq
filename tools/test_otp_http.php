<?php
// Sign-in codes over HTTP: the guest form asks for a code when the super
// admin turns it on, no student page opens until it is typed, and the
// test the guest then starts is marked as email-confirmed. Needs the file
// mail driver (nothing set up on this machine). Cleans up after itself.
//
//     php tools/test_otp_http.php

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
    if ($post !== null) { $post = captcha_add($jar, $path, $post); }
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
/** Sign out the way the page does: POST with the form token. */
function signOut(string $jar): void
{
    $h = http($jar, 'student/home.php')['body'];
    http($jar, 'student/logout.php', ['_csrf' => csrf($h)]);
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

if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}

$tag = bin2hex(random_bytes(3));
$email = "zz.guest.$tag@example.com";
$saved = [];
foreach (['guest_verify', 'student_login', 'student_signup', 'google_signin', 'mail_driver', 'mail_host'] as $k) { $saved[$k] = get_setting($k); }
// Mail set up on this machine is put aside for the test (restored at the
// end), so codes go to the outbox file and nothing is really sent.
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
set_setting('google_signin', '0');
$jar = tempnam(sys_get_temp_dir(), 'j');

try {
    set_setting('student_login', 'optional');

    // Off: the form works as before.
    set_setting('guest_verify', 'off');
    $h = http($jar, 'student/info.php')['body'];
    check('off: email is optional on the form', (bool)preg_match('/name="email"[^>]*>/', $h, $em) && !str_contains($em[0], 'required') && str_contains($h, 'Email <span class="opt">(optional)</span>'));
    $r = http($jar, 'student/info.php', ['_csrf' => csrf($h), 'name' => 'ZZ Plain', 'phone' => '', 'email' => '']);
    check('off: a guest goes straight to the tests', str_contains($r['loc'], 'select.php'), $r['loc']);
    signOut($jar);

    // On.
    set_setting('guest_verify', 'email');
    @unlink($jar);
    $jar = tempnam(sys_get_temp_dir(), 'j');
    $home = http($jar, '')['body'];
    // The homepage offers the ways in; the guest's form (and its code) is on info.php.
    check('the homepage offers the ways to start, the guest\'s among them', str_contains($home, 'How do you want to start?')
        && str_contains($home, 'student/info.php') && !str_contains($home, 'name="name"'));
    $h = http($jar, 'student/info.php')['body'];
    $r = http($jar, 'student/info.php', ['_csrf' => csrf($h), 'name' => 'ZZ Guest', 'phone' => '', 'email' => '']);
    check('on: no email, no test', str_contains($r['body'], 'Please enter your email address') && $r['loc'] === '', $r['loc']);
    $r = http($jar, 'student/info.php', ['_csrf' => csrf($h), 'name' => 'ZZ Guest', 'phone' => '9800033333', 'email' => strtoupper($email)]);
    check('on: the form sends a code and asks for it', str_contains($r['loc'], 'verify.php') && lastCode($email) !== '', $r['loc']);
    $v = http($jar, 'student/verify.php');
    // The address is kept as checked: in lower case, whatever was typed.
    check('the code page names the address', str_contains($v['body'], htmlspecialchars($email)) && str_contains($v['body'], 'one-time-code'));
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

    // ---- accounts -----------------------------------------------------
    set_setting('guest_verify', 'off');
    $acct = "zz.acct.$tag@example.com";
    $other = "zz.none.$tag@example.com";
    @unlink($jar);
    $jar = tempnam(sys_get_temp_dir(), 'j');

    set_setting('student_signup', '0');
    check('sign-up closed: the page sends to sign-in', str_contains(http($jar, 'student/signup.php')['loc'], 'login.php'));
    set_setting('student_signup', '1');

    // A paper sat as a guest with this email, before the account.
    $guestPaper = Db::insert('quiz_attempts', ['student_name' => 'ZZ Acct', 'email' => $acct, 'status' => 'submitted', 'submitted_at' => date('Y-m-d H:i:s')]);

    $login = http($jar, 'student/login.php')['body'];
    check('the sign-in page offers a code and sign-up', str_contains($login, 'Sign in with an email code') && str_contains($login, 'signup.php') && str_contains($login, 'forgot.php'));
    $h = http($jar, 'student/signup.php')['body'];
    $r = http($jar, 'student/signup.php', ['_csrf' => csrf($h), 'name' => 'ZZ Acct', 'email' => $acct, 'phone' => '', 'password' => 'abc', 'password_confirm' => 'abc']);
    check('sign-up: a short password is refused', str_contains($r['body'], 'at least 8') && $r['loc'] === '');
    $r = http($jar, 'student/signup.php', ['_csrf' => csrf($h), 'name' => 'ZZ Acct', 'email' => $acct, 'phone' => '9800044444', 'password' => 'first-pass', 'password_confirm' => 'first-pass']);
    check('sign-up: a code is sent first', str_contains($r['loc'], 'verify.php') && !Db::value('SELECT 1 FROM students WHERE email = ?', [$acct]), $r['loc']);
    $v = http($jar, 'student/verify.php');
    $r = http($jar, 'student/verify.php', ['_csrf' => csrf($v['body']), 'code' => lastCode($acct)]);
    $acc = Db::one('SELECT * FROM students WHERE email = ?', [$acct]);
    check('sign-up: the account is made after the code', $acc && str_contains($r['loc'], 'home.php') && $acc['signup_source'] === 'self' && $acc['email_verified_at'] !== null, $r['loc']);
    check('sign-up: it gets its own roll number', $acc && preg_match('/^S\d{7}$/', (string)$acc['roll_no']), (string)($acc['roll_no'] ?? ''));
    check('sign-up: the password chosen works, never stored as typed', $acc && password_verify('first-pass', (string)$acc['password_hash']) && !str_contains(json_encode(Db::all('SELECT * FROM otp_codes WHERE target = ?', [$acct])), 'first-pass'));
    check('sign-up: the student is signed in', http($jar, 'student/home.php')['code'] === 200);
    check('sign-up: papers sat as a guest join the account', (int)Db::value('SELECT student_id FROM quiz_attempts WHERE id = ?', [$guestPaper]) === (int)($acc['id'] ?? -1));
    signOut($jar);

    // Signing up again with the same email signs in to that account and changes nothing.
    sleep(1);
    Db::run('UPDATE otp_codes SET created_at = DATE_SUB(created_at, INTERVAL 2 MINUTE) WHERE target = ?', [$acct]);
    $h = http($jar, 'student/signup.php')['body'];
    $r = http($jar, 'student/signup.php', ['_csrf' => csrf($h), 'name' => 'Someone Else', 'email' => $acct, 'phone' => '', 'password' => 'second-pass', 'password_confirm' => 'second-pass']);
    check('sign-up again: the page does not say the email is taken', str_contains($r['loc'], 'verify.php'), $r['loc']);
    $v = http($jar, 'student/verify.php');
    $r = http($jar, 'student/verify.php', ['_csrf' => csrf($v['body']), 'code' => lastCode($acct)]);
    $acc2 = Db::all('SELECT * FROM students WHERE email = ?', [$acct]);
    check('sign-up again: no second account, password and name unchanged', count($acc2) === 1 && password_verify('first-pass', (string)$acc2[0]['password_hash']) && $acc2[0]['name'] === 'ZZ Acct' && str_contains($r['loc'], 'home.php'));
    signOut($jar);

    // Password sign-in by email and by roll number.
    $l = http($jar, 'student/login.php')['body'];
    $r = http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => strtoupper($acct), 'password' => 'wrong-pass']);
    check('a wrong password gets the one message', str_contains($r['body'], 'do not match'));
    $r = http($jar, 'student/login.php', ['_csrf' => csrf($r['body']), 'roll_no' => strtoupper($acct), 'password' => 'first-pass']);
    check('sign in with email and password', str_contains($r['loc'], 'home.php'), $r['loc']);
    signOut($jar);
    $l = http($jar, 'student/login.php')['body'];
    $r = http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => strtolower((string)$acc['roll_no']), 'password' => 'first-pass']);
    check('sign in with roll number and password', str_contains($r['loc'], 'home.php'), $r['loc']);
    signOut($jar);

    // A code instead of a password.
    Db::run('UPDATE otp_codes SET created_at = DATE_SUB(created_at, INTERVAL 2 MINUTE) WHERE target = ?', [$acct]);
    $l = http($jar, 'student/login.php?code=1')['body'];
    $r = http($jar, 'student/login.php?code=1', ['_csrf' => csrf($l), 'action' => 'code', 'email' => $acct]);
    $v = http($jar, 'student/verify.php');
    $r = http($jar, 'student/verify.php', ['_csrf' => csrf($v['body']), 'code' => lastCode($acct)]);
    check('sign in with an email code', str_contains($r['loc'], 'home.php'), $r['loc']);
    signOut($jar);

    $l = http($jar, 'student/login.php?code=1')['body'];
    $r = http($jar, 'student/login.php?code=1', ['_csrf' => csrf($l), 'action' => 'code', 'email' => $other]);
    check('a code goes to an unknown email too (nothing is given away)', str_contains($r['loc'], 'verify.php') && lastCode($other) !== '', $r['loc']);
    $v = http($jar, 'student/verify.php');
    $r = http($jar, 'student/verify.php', ['_csrf' => csrf($v['body']), 'code' => lastCode($other)]);
    check('after the code, it says there is no account', str_contains($r['body'], 'No account uses this email') && $r['loc'] === '');

    // Forgot password.
    Db::run('UPDATE otp_codes SET created_at = DATE_SUB(created_at, INTERVAL 2 MINUTE) WHERE target = ?', [$acct]);
    check('the new-password page needs a code first', str_contains(http($jar, 'student/reset.php')['loc'], 'forgot.php'));
    $f = http($jar, 'student/forgot.php')['body'];
    $fr = http($jar, 'student/forgot.php', ['_csrf' => csrf($f), 'email' => $acct]);
    $v = http($jar, 'student/verify.php');
    $r = http($jar, 'student/verify.php', ['_csrf' => csrf($v['body']), 'code' => lastCode($acct)]);
    check('forgot: the code opens the new-password page', str_contains($r['loc'], 'reset.php'),
        $r['loc'] . ' | forgot said: ' . $fr['loc'] . ' ' . trim(strip_tags(preg_replace('/.*<div class="notice[^>]*>(.*?)<\/div>.*/s', '$1', $fr['body']))) . ' | verify said: ' . trim(strip_tags(preg_replace('/.*<div class="notice[^>]*>(.*?)<\/div>.*/s', '$1', $r['body']))));
    $p = http($jar, 'student/reset.php');
    $r = http($jar, 'student/reset.php', ['_csrf' => csrf($p['body']), 'password' => 'new-pass-1', 'password_confirm' => 'new-pass-2']);
    check('forgot: the two must match', str_contains($r['body'], 'not the same'));
    $r = http($jar, 'student/reset.php', ['_csrf' => csrf($r['body']), 'password' => 'new-pass-1', 'password_confirm' => 'new-pass-1']);
    $hash = (string)Db::value('SELECT password_hash FROM students WHERE email = ?', [$acct]);
    check('forgot: the new password is saved and the student signed in', str_contains($r['loc'], 'home.php') && password_verify('new-pass-1', $hash) && !password_verify('first-pass', $hash), $r['loc']);
    check('forgot: the page cannot be used twice', str_contains(http($jar, 'student/reset.php')['loc'], 'forgot.php'));
    signOut($jar);

    // Two accounts on one email: a code cannot choose between them.
    $twin = Db::insert('students', ['roll_no' => 'ZZTWIN' . $tag, 'name' => 'ZZ Twin', 'email' => $acct, 'password_hash' => password_hash('x', PASSWORD_DEFAULT)]);
    Db::run('UPDATE otp_codes SET created_at = DATE_SUB(created_at, INTERVAL 2 MINUTE) WHERE target = ?', [$acct]);
    $l = http($jar, 'student/login.php?code=1')['body'];
    http($jar, 'student/login.php?code=1', ['_csrf' => csrf($l), 'action' => 'code', 'email' => $acct]);
    $v = http($jar, 'student/verify.php');
    $r = http($jar, 'student/verify.php', ['_csrf' => csrf($v['body']), 'code' => lastCode($acct)]);
    check('two accounts on one email: refused, not guessed', str_contains($r['body'], 'More than one account') && $r['loc'] === '');
    Db::run('DELETE FROM students WHERE id = ?', [$twin]);

    // A staff-made account confirms its email from the profile.
    $staffAcc = Db::insert('students', ['roll_no' => 'ZZSTAFF' . $tag, 'name' => 'ZZ Staff Made', 'email' => $other, 'password_hash' => password_hash('staff-pass', PASSWORD_DEFAULT)]);
    consent_ok($staffAcc);
    $l = http($jar, 'student/login.php')['body'];
    http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => 'zzstaff' . $tag, 'password' => 'staff-pass']);
    $p = http($jar, 'student/profile.php')['body'];
    check('profile: an unconfirmed email can be confirmed', str_contains($p, 'not confirmed') && str_contains($p, 'Confirm my email'));
    Db::run('UPDATE otp_codes SET created_at = DATE_SUB(created_at, INTERVAL 2 MINUTE) WHERE target = ?', [$other]);
    $r = http($jar, 'student/profile.php', ['_csrf' => csrf($p), 'action' => 'verify_email']);
    $v = http($jar, 'student/verify.php');
    $r = http($jar, 'student/verify.php', ['_csrf' => csrf($v['body']), 'code' => lastCode($other)]);
    check('profile: the code confirms it', str_contains($r['loc'], 'profile.php') && Db::value('SELECT email_verified_at FROM students WHERE id = ?', [$staffAcc]) !== null, $r['loc']);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    $accts = ["zz.acct.$tag@example.com", "zz.none.$tag@example.com"];
    foreach ($accts as $a) {
        foreach (Db::all('SELECT id, roll_no, email FROM students WHERE email = ?', [$a]) as $st) {
            Db::run('DELETE FROM quiz_attempts WHERE student_id = ?', [(int)$st['id']]);
            Db::run('DELETE FROM login_attempts WHERE username IN (?, ?)', ['student:' . $st['roll_no'], 'student:' . $st['email']]);
            Db::run('DELETE FROM students WHERE id = ?', [(int)$st['id']]);
        }
        Db::run('DELETE FROM quiz_attempts WHERE email = ?', [$a]);
        Db::run('DELETE FROM otp_codes WHERE target = ?', [$a]);
    }
    Db::run('DELETE FROM quiz_attempts WHERE LOWER(email) = ?', [$email]);
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$email]);
    foreach (glob(Mailer::outboxDir() . "/*zz.*.$tag*") ?: [] as $f) { @unlink($f); }
    @unlink($jar);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
