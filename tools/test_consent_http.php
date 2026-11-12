<?php
// Agreement to the Privacy Policy and Terms (DPDP Act; lib/Consent.php):
// no tick, no entry; the basis of age is asked; a guardian's contact is
// needed for a student under 18 and gets a notice; each agreement is
// recorded with the notice's version and IP and joined to the guest's
// test; an account that has not agreed to the current notice opens
// nothing but the agreement page; signing in is recorded. Cleans up.
//
//     php tools/test_consent_http.php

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

if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}
$tag = bin2hex(random_bytes(3));
$saved = [];
foreach (['guest_verify', 'student_login', 'mail_driver', 'mail_host'] as $k) { $saved[$k] = get_setting($k); }
set_setting('guest_verify', 'off');
set_setting('student_login', 'optional');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
$guardian = "zz.parent.$tag@example.com";
$guestEmail = "zz.cguest.$tag@example.com";
$jar = (string)tempnam(sys_get_temp_dir(), 'k');
$roll = 'ZZCON' . strtoupper($tag);
$sid = Db::insert('students', ['roll_no' => $roll, 'name' => 'ZZ Consent', 'email' => "zz.cacct.$tag@example.com",
    'password_hash' => password_hash('acct-pass-1', PASSWORD_DEFAULT)]);

try {
    $h = http($jar, 'student/info.php')['body'];
    check('the form shows the agreement, with nothing ticked', str_contains($h, 'name="agree"') && str_contains($h, 'name="age"')
        && !preg_match('/name="(agree|age)"[^>]*checked/', $h) && str_contains($h, 'privacy.php') && str_contains($h, 'terms.php'));
    $r = http($jar, 'student/info.php', ['_csrf' => csrf($h), 'name' => 'ZZ Guest', 'phone' => '', 'email' => $guestEmail, 'agree' => '', 'age' => 'adult']);
    check('no tick, no entry', str_contains($r['body'], 'tick the box') && $r['loc'] === '');
    $r = http($jar, 'student/info.php', ['_csrf' => csrf($r['body']), 'name' => 'ZZ Guest', 'phone' => '', 'email' => $guestEmail, 'agree' => '1', 'age' => '']);
    check('the basis of age is asked', str_contains($r['body'], '18 or older') && $r['loc'] === '' && str_contains($r['body'], 'class="error"'));
    $r = http($jar, 'student/info.php', ['_csrf' => csrf($r['body']), 'name' => 'ZZ Guest', 'phone' => '', 'email' => $guestEmail, 'agree' => '1', 'age' => 'guardian', 'guardian' => '']);
    check('under 18: a guardian\'s contact is needed', str_contains($r['body'], e('guardian\'s email or 10-digit mobile')) && $r['loc'] === '');
    $r = http($jar, 'student/info.php', ['_csrf' => csrf($r['body']), 'name' => 'ZZ Guest', 'phone' => '', 'email' => $guestEmail, 'agree' => '1', 'age' => 'guardian', 'guardian' => strtoupper($guardian)]);
    check('with it, the guest goes on', str_contains($r['loc'], 'select.php'), $r['loc']);
    $c = Db::one('SELECT * FROM consents WHERE email = ? ORDER BY id DESC LIMIT 1', [$guestEmail]);
    check('the agreement is recorded: version, basis, guardian, IP', $c && $c['version'] === Privacy::VERSION && $c['context'] === 'guest'
        && $c['age_basis'] === 'guardian' && $c['guardian_contact'] === $guardian && $c['ip_address'] !== '' && $c['student_id'] === null);
    $notice = glob(Mailer::outboxDir() . '/*' . $guardian . '.eml') ?: [];
    check('the guardian is told by email', count($notice) === 1);
    foreach ($notice as $f) { @unlink($f); }

    // The guest's test carries the agreement.
    $chapter = (int)Db::value('SELECT c.id FROM chapters c JOIN questions q ON q.chapter_id = c.id WHERE c.is_visible = 1 AND q.is_active = 1 LIMIT 1');
    $tok = csrf(http($jar, 'student/info.php')['body']);
    http($jar, 'student/start.php', ['_csrf' => $tok, 'mode' => 'practice', 'chapter_id' => $chapter, 'level' => 'mixed']);
    check('the guest\'s test is joined to the agreement', (int)Db::value('SELECT consent_id FROM quiz_attempts WHERE email = ? ORDER BY id DESC LIMIT 1', [$guestEmail]) === (int)$c['id']);

    // An account that has not agreed: nothing opens but the agreement.
    @unlink($jar);
    $jar = (string)tempnam(sys_get_temp_dir(), 'k');
    $l = http($jar, 'student/login.php')['body'];
    $r = http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => $roll, 'password' => 'acct-pass-1']);
    $h = http($jar, 'student/home.php');
    check('an account that has not agreed is sent to agree', str_contains($h['loc'], 'consent.php'), $h['loc']);
    check('every student page waits for it', str_contains(http($jar, 'student/select.php')['loc'], 'consent.php') && str_contains(http($jar, 'student/profile.php')['loc'], 'consent.php'));
    $lg = Db::one('SELECT * FROM student_logins WHERE student_id = ? ORDER BY id DESC LIMIT 1', [$sid]);
    check('the sign-in is recorded with its IP and way in', $lg && $lg['method'] === 'password' && $lg['ip_address'] !== '');
    $p = http($jar, 'student/consent.php');
    check('the agreement page offers to sign out instead', str_contains($p['body'], 'sign me out'));
    $r = http($jar, 'student/consent.php', ['_csrf' => csrf($p['body']), 'agree' => '', 'age' => 'adult']);
    check('no tick: still nothing opens', $r['loc'] === '' && str_contains(http($jar, 'student/home.php')['loc'], 'consent.php'));
    $p = http($jar, 'student/consent.php');
    $r = http($jar, 'student/consent.php', ['_csrf' => csrf($p['body']), 'agree' => '1', 'age' => 'adult']);
    $acc = Db::one('SELECT * FROM students WHERE id = ?', [$sid]);
    check('agreeing opens the account', str_contains($r['loc'], 'home.php') && http($jar, 'student/home.php')['code'] === 200
        && $acc['consent_version'] === Privacy::VERSION, $r['loc']);
    check('and is recorded for the account', (bool)Db::value("SELECT 1 FROM consents WHERE student_id = ? AND context = 'account' AND version = ?", [$sid, Privacy::VERSION]));

    // A changed notice asks again.
    Db::update('students', ['consent_version' => '2000-01-01'], 'id = ?', [$sid]);
    check('a newer notice asks again', str_contains(http($jar, 'student/home.php')['loc'], 'consent.php'));
    $p = http($jar, 'student/consent.php');
    check('and says it changed', str_contains($p['body'], 'updated it since you last agreed'));
    $r = http($jar, 'student/logout.php', ['_csrf' => csrf($p['body'])]);
    check('"I do not agree" signs out', str_contains($r['loc'], 'login.php') && !str_contains(http($jar, 'student/home.php')['loc'], 'consent.php'));

    // The pages that say it.
    foreach (['privacy.php' => 'Data Protection Board', 'terms.php' => 'IP address'] as $page => $needle) {
        $b = http($jar, $page);
        check("$page is public and says what it must", $b['code'] === 200 && str_contains($b['body'], $needle) && str_contains($b['body'], Privacy::VERSION));
    }
    check('the privacy page does not claim GPS is collected', str_contains(http($jar, 'privacy.php')['body'], 'do not collect your GPS location'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($saved as $k => $v) { $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v); }
    Db::run('DELETE FROM quiz_attempts WHERE email = ?', [$guestEmail]);
    Db::run('DELETE FROM consents WHERE email = ? OR student_id = ?', [$guestEmail, $sid]);
    Db::run('DELETE FROM student_logins WHERE student_id = ?', [$sid]);
    Db::run('DELETE FROM login_attempts WHERE username = ?', ['student:' . $roll]);
    Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    foreach (glob(Mailer::outboxDir() . "/*zz.*$tag*") ?: [] as $f) { @unlink($f); }
    @unlink($jar);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
