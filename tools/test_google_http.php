<?php
// Sign in with Google over HTTP, against tools/google_mock.php: a new
// student gets an account, the same Google login comes back to it, an
// account with the email is joined, a guest's email is confirmed, and a
// wrong state, a cancel, a bad audience or nonce, an unconfirmed email,
// and a Google login joined elsewhere are all refused. Cleans up.
//
// Needs the mock in the credentials (tools/scratch/run_with_mock.php adds it):
//     php tools/scratch/run_with_mock.php tools/test_google_http.php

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
function req(string $jar, string $url, ?array $post = null): array
{
    global $base;
    if ($post !== null) { $post = captcha_add($jar, $url, $post); }
    $ch = curl_init(str_starts_with($url, 'http') ? $url : $base . $url);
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
/**
 * Press "Continue with Google" and come back as $who. Returns the
 * callback's response; $tamper changes the state on the way back.
 */
function google(string $jar, array $who, string $start = 'student/google.php', bool $tamper = false): array
{
    $s = req($jar, $start);
    if (!str_contains($s['loc'], 'google_mock.php')) {
        return ['code' => 0, 'loc' => 'start went to ' . $s['loc'], 'body' => ''];
    }
    $a = req($jar, $s['loc'] . '&' . http_build_query($who));
    $back = $a['loc'];
    if ($tamper) {
        $back = preg_replace('/state=[0-9a-f]+/', 'state=' . str_repeat('0', 32), $back);
    }
    $r = req($jar, $back);
    // A newcomer agrees to the Privacy Policy and Terms before the account or visit is made.
    if (str_contains($r['loc'], 'consent.php')) {
        $c = req($jar, 'student/consent.php')['body'];
        preg_match('/name="name"[^>]*value="([^"]*)"/', $c, $nm);
        $r = req($jar, 'student/consent.php', ['_csrf' => csrf($c), 'name' => html_entity_decode($nm[1] ?? '')]);
    }
    return $r;
}
function signOut(string $jar): void
{
    $h = req($jar, 'student/home.php')['body'];
    req($jar, 'student/logout.php', ['_csrf' => csrf($h)]);
}
function freshJar(): string
{
    return (string)tempnam(sys_get_temp_dir(), 'g');
}

if (($GLOBALS['__g'] = GOOGLE_CRED) === null || !str_contains((string)(GOOGLE_CRED['auth_url'] ?? ''), 'google_mock.php')) {
    echo "Run this through tools/scratch/run_with_mock.php, which points Google at the mock.\n";
    exit(1);
}

$tag = bin2hex(random_bytes(3));
$keys = ['google_signin', 'student_login', 'student_signup', 'guest_verify'];
$saved = [];
foreach ($keys as $k) { $saved[$k] = get_setting($k); }
$emails = ["zz.g1.$tag@example.com", "zz.g2.$tag@example.com", "zz.g3.$tag@example.com", "zz.g4.$tag@example.com", "zz.g5.$tag@example.com"];
[$e1, $e2, $e3, $e4, $e5] = $emails;
$jars = [];

try {
    set_setting('student_login', 'optional');
    set_setting('student_signup', '1');
    set_setting('guest_verify', 'off');

    set_setting('google_signin', '0');
    $jar = $jars[] = freshJar();
    check('off: no button, and the start page sends to sign-in', !str_contains(req($jar, 'student/login.php')['body'], 'Continue with Google')
        && str_contains(req($jar, 'student/google.php')['loc'], 'login.php'));

    set_setting('google_signin', '1');
    $login = req($jar, 'student/login.php')['body'];
    check('on: the sign-in page shows the button', str_contains($login, 'Continue with Google') && str_contains($login, 'student/google.php'));
    $s = req($jar, 'student/google.php');
    parse_str((string)parse_url($s['loc'], PHP_URL_QUERY), $q);
    check('the request asks Google only for openid, email and profile, with PKCE', ($q['scope'] ?? '') === 'openid email profile'
        && ($q['code_challenge_method'] ?? '') === 'S256' && str_ends_with((string)($q['redirect_uri'] ?? ''), '/student/google_callback.php'));

    // 3. A new person, sign-up open: an account.
    $sub1 = '1000' . random_int(100000000, 999999999);
    $r = google($jar, ['as_email' => strtoupper($e1), 'as_sub' => $sub1, 'as_name' => 'ZZ Google One']);
    $acc = Db::one('SELECT * FROM students WHERE google_sub = ?', [$sub1]);
    check('a new student gets an account', $acc && str_contains($r['loc'], 'home.php') && $acc['signup_source'] === 'google'
        && $acc['email'] === $e1 && $acc['email_verified_at'] !== null && $acc['name'] === 'ZZ Google One', $r['loc']);
    check('and is signed in', req($jar, 'student/home.php')['code'] === 200);
    signOut($jar);

    // 4. The same Google login again, even with a changed email: the same account.
    $r = google($jar, ['as_email' => $e5, 'as_sub' => $sub1, 'as_name' => 'Changed']);
    check('the same Google login comes back to the same account', str_contains($r['loc'], 'home.php')
        && (int)Db::value('SELECT COUNT(*) FROM students WHERE google_sub = ?', [$sub1]) === 1
        && !Db::value('SELECT 1 FROM students WHERE email = ?', [$e5]), $r['loc']);
    signOut($jar);

    // 5. A staff-made account with the email: joined to Google and signed in.
    $staff = Db::insert('students', ['roll_no' => 'ZZG' . $tag, 'name' => 'ZZ Staff', 'email' => $e2, 'password_hash' => password_hash('pw-staff', PASSWORD_DEFAULT)]);
    consent_ok($staff);
    $sub2 = '2000' . random_int(100000000, 999999999);
    $r = google($jar, ['as_email' => $e2, 'as_sub' => $sub2]);
    $row = Db::one('SELECT * FROM students WHERE id = ?', [$staff]);
    check('an account with that email is joined and signed in', str_contains($r['loc'], 'home.php') && $row['google_sub'] === $sub2 && $row['email_verified_at'] !== null, $r['loc']);
    check('its name and password are untouched', $row['name'] === 'ZZ Staff' && password_verify('pw-staff', (string)$row['password_hash']));
    signOut($jar);

    // 6. Same email, a different Google login: refused.
    $r = google($jar, ['as_email' => $e2, 'as_sub' => '9' . $sub2]);
    $page = req($jar, 'student/login.php')['body'];
    check('an account joined to another Google login is not taken over', str_contains($r['loc'], 'login.php') && str_contains($page, 'different Google account'), $r['loc']);

    // 14. Two accounts with one email: refused.
    $twin = Db::insert('students', ['roll_no' => 'ZZGT' . $tag, 'name' => 'ZZ Twin', 'email' => $e3, 'password_hash' => 'x']);
    $twin2 = Db::insert('students', ['roll_no' => 'ZZGU' . $tag, 'name' => 'ZZ Twin2', 'email' => $e3, 'password_hash' => 'x']);
    google($jar, ['as_email' => $e3, 'as_sub' => '3000' . $tag]);
    check('two accounts on one email: refused, not guessed', str_contains(req($jar, 'student/login.php')['body'], 'More than one account'));
    Db::run('DELETE FROM students WHERE id IN (?, ?)', [$twin, $twin2]);

    // Refusals at the gate.
    $r = google($jar, ['as_email' => $e4, 'as_sub' => '4000' . $tag], 'student/google.php', true);
    check('a wrong state is refused', str_contains(req($jar, 'student/login.php')['body'], 'expired') && !Db::value('SELECT 1 FROM students WHERE email = ?', [$e4]));
    google($jar, ['as_deny' => 1]);
    check('a cancel is reported', str_contains(req($jar, 'student/login.php')['body'], 'cancelled'));
    google($jar, ['as_email' => $e4, 'as_sub' => '4001' . $tag, 'as_badaud' => 1]);
    $p1 = req($jar, 'student/login.php')['body'];
    google($jar, ['as_email' => $e4, 'as_sub' => '4002' . $tag, 'as_badnonce' => 1]);
    $p2 = req($jar, 'student/login.php')['body'];
    check('a token for another app, or with the wrong nonce, is refused', str_contains($p1, 'could not sign you in') && str_contains($p2, 'could not sign you in')
        && !Db::value('SELECT 1 FROM students WHERE email = ?', [$e4]));
    google($jar, ['as_email' => $e4, 'as_sub' => '4003' . $tag, 'as_verified' => '0']);
    check('a Google account with an unconfirmed email is refused', str_contains(req($jar, 'student/login.php')['body'], 'no confirmed email'));
    check('the way back cannot be replayed', str_contains(req($jar, 'student/google_callback.php?code=x&state=y')['loc'], 'login.php'));

    // 7. Sign-up closed, guests allowed: a guest with a confirmed email (no code, even when guests need one).
    set_setting('student_signup', '0');
    set_setting('guest_verify', 'email');
    $jar = $jars[] = freshJar();
    $r = google($jar, ['as_email' => $e4, 'as_sub' => '4004' . $tag, 'as_name' => 'ZZ Guest G'], 'student/google.php');
    check('sign-up closed: a guest, email confirmed by Google, no code', str_contains($r['loc'], 'select.php') && req($jar, 'student/select.php')['code'] === 200
        && !Db::value('SELECT 1 FROM students WHERE email = ?', [$e4]), $r['loc']);

    // 8. Sign-in required, sign-up closed, unknown: a message.
    set_setting('student_login', 'required');
    $jar = $jars[] = freshJar();
    google($jar, ['as_email' => $e4, 'as_sub' => '4005' . $tag]);
    check('sign-in required and no account: told to ask the institute', str_contains(req($jar, 'student/login.php')['body'], 'ask the institute for your roll number'));
    set_setting('student_login', 'optional');

    // 13. Joining Google from the profile.
    $jar = $jars[] = freshJar();
    $l = req($jar, 'student/login.php')['body'];
    req($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => 'zzg' . $tag, 'password' => 'pw-staff']);
    Db::run('UPDATE students SET google_sub = NULL WHERE id = ?', [$staff]);
    $p = req($jar, 'student/profile.php')['body'];
    check('profile: offers to join Google', str_contains($p, 'Join my Google account'));
    $r = google($jar, ['as_email' => 'other.' . $e2, 'as_sub' => $sub1], 'student/google.php?link=1');
    check('profile: a Google login joined to someone else is refused', str_contains($r['loc'], 'profile.php') && Db::value('SELECT google_sub FROM students WHERE id = ?', [$staff]) === null, $r['loc']);
    $sub6 = '6000' . random_int(100000000, 999999999);
    $r = google($jar, ['as_email' => 'other.' . $e2, 'as_sub' => $sub6], 'student/google.php?link=1');
    check('profile: Google is joined, the email on the account is not changed', Db::value('SELECT google_sub FROM students WHERE id = ?', [$staff]) === $sub6
        && Db::value('SELECT email FROM students WHERE id = ?', [$staff]) === $e2, $r['loc']);
    $p = req($jar, 'student/profile.php')['body'];
    req($jar, 'student/profile.php', ['_csrf' => csrf($p), 'action' => 'unlink_google']);
    check('profile: Google can be removed again', Db::value('SELECT google_sub FROM students WHERE id = ?', [$staff]) === null);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach (Db::all("SELECT id, roll_no, email FROM students WHERE roll_no LIKE ? OR email IN (?, ?, ?, ?, ?)", array_merge(['ZZG%' . $tag], $emails)) as $st) {
        Db::run('DELETE FROM quiz_attempts WHERE student_id = ?', [(int)$st['id']]);
        Db::run('DELETE FROM login_attempts WHERE username IN (?, ?)', ['student:' . $st['roll_no'], 'student:' . $st['email']]);
        Db::run('DELETE FROM students WHERE id = ?', [(int)$st['id']]);
    }
    foreach ($jars as $j) { @unlink($j); }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
