<?php
// Teacher users (migration 063): off until switched on; a teacher signs up
// with a code sent to their email (no password), agrees to the Privacy
// Policy and the Terms, and the same email may also be a student's (F7)
// without the two meeting; their profile and logo (type from the file); the
// super admin closes an account with a note and they are out at once, then
// opens it again (both in the staff log); a changed Privacy Policy is agreed
// to first; they download their data and delete their account, which leaves
// the student account alone. Removes everything it made, and puts settings back.
//
//     php tools/test_tutors.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';

const BASE = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
function http(string $jar, string $p, $post = null, bool $multipart = false): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post) && !$multipart) {
        $post = http_build_query(captcha_add($jar, $p, $post));
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'head' => substr($r, 0, $hs), 'loc' => $m[1] ?? ''];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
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
check('migration 063 has run here', Tutor::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$email = "zz.tutor.$tag@example.com";
$staff = [];
$students = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'tutors_enabled', 'mail_driver', 'mail_host'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
Db::run("DELETE FROM app_settings WHERE setting_key = 'tutors_enabled'");
settings_cache(true);
$logFile = APP_ROOT . '/logs/app-error.log';
clearstatcache();
$logAt = is_file($logFile) ? filesize($logFile) : 0;
$jar = static function () use (&$jars): string {
    $j = (string)tempnam(sys_get_temp_dir(), 'tu');
    $jars[] = $j;
    return $j;
};

try {
    // ---- off until switched on -------------------------------------------------------------------
    $t = $jar();
    check('off by default: the sign-in page is not there', !Tutor::on() && http($t, 'tutor/login.php')['code'] === 404);
    set_setting('tutors_enabled', '1');
    settings_cache(true);

    // ---- the same email is already a student's (F7) ---------------------------------------------------
    $students['S'] = Student::save(0, ['roll_no' => "ZZTU{$TAG}S", 'name' => 'ZZ Tu Student', 'email' => $email, 'is_active' => 1], 'secret123');
    consent_ok($students['S']);

    // ---- signing up --------------------------------------------------------------------------------------
    $lg = http($t, 'tutor/login.php');
    check('switched on: the sign-in page asks for an email', $lg['code'] === 200 && str_contains($lg['body'], 'For teachers') && str_contains($lg['body'], 'name="email"'));
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => strtoupper($email)]);
    $code = lastCode($email);
    check('a code goes to the email', strlen($code) === 6 && (bool)Db::value("SELECT 1 FROM otp_codes WHERE target = ? AND purpose = 'tutor'", [$email]));
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => '000000']);
    check('a wrong code does not let them in', !isset(Db::one('SELECT 1 FROM tutors WHERE email = ?', [$email])['1']) && http($t, 'tutor/signup.php')['code'] === 302);
    $lg = http($t, 'tutor/login.php');
    $r = http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => $code]);
    check('the right code, with no account yet, goes on to make one', str_contains($r['loc'], 'tutor/signup.php'));
    $su = http($t, 'tutor/signup.php');
    check('the sign-up page shows the proven email', $su['code'] === 200 && str_contains($su['body'], $email));
    $na = http($t, 'tutor/signup.php', ['_csrf' => csrf($su['body']), 'name' => 'Ravi Kumar', 'institute_name' => "ZZ Bright Classes $tag"]);
    check('without agreeing, no account, and the page says why', !Tutor::byEmail($email) && $na['code'] === 200 && str_contains($na['body'], 'agree to the Privacy Policy'));
    http($t, 'tutor/signup.php', ['_csrf' => csrf($su['body']), 'name' => 'Ravi Kumar', 'institute_name' => "ZZ Bright Classes $tag", 'phone' => '12345', 'consent' => '1']);
    check('a bad mobile is refused', !Tutor::byEmail($email));
    $r = http($t, 'tutor/signup.php', ['_csrf' => csrf($su['body']), 'name' => 'Ravi Kumar', 'institute_name' => "ZZ Bright Classes $tag", 'phone' => '9876501234', 'about' => 'Physics, Class 11 and 12', 'consent' => '1']);
    $tu = Tutor::byEmail($email);
    check('the account is made, signed in, with the agreement on record', $tu && $tu['status'] === 'active' && $tu['consent_version'] === Privacy::VERSION
        && str_contains($r['loc'], 'tutor/index.php') && (bool)Db::value("SELECT 1 FROM consents WHERE context = 'tutor' AND email = ?", [$email]));
    $home = http($t, 'tutor/index.php');
    check('their home greets them and shows their institute', $home['code'] === 200 && str_contains($home['body'], '>Welcome</p>') && str_contains($home['body'], '<h1>Ravi</h1>') && str_contains($home['body'], "ZZ Bright Classes $tag"));
    check('the student account with the same email is untouched, and separate', (bool)Db::value('SELECT 1 FROM students WHERE id = ? AND email = ?', [$students['S'], $email])
        && http($t, 'student/home.php')['code'] === 302);

    // ---- the profile and logo ------------------------------------------------------------------------------
    // The institute and logo are on Paper design since 1.80.0; the name and the rest on My profile.
    $pr = http($t, 'tutor/design.php');
    $png = sys_get_temp_dir() . "/zz_tu_$tag.png";
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    $fake = sys_get_temp_dir() . "/zz_tu_$tag.png.php";
    file_put_contents($fake, '<?php echo 1;');
    $bl = http($t, 'tutor/design.php', ['_csrf' => csrf($pr['body']), 'institute_name' => "ZZ Bright Classes $tag", 'columns' => '2', 'font' => 'normal', 'logo' => new CURLFile($fake, 'image/png', 'logo.png')], true);
    check('a logo that is not a picture is refused, and the page says why', Tutor::byEmail($email)['logo_path'] === null && $bl['code'] === 200 && str_contains($bl['body'], 'Only JPG, PNG and WEBP'));
    $pr = http($t, 'tutor/profile.php');
    http($t, 'tutor/profile.php', ['_csrf' => csrf($pr['body']), 'name' => 'Ravi K', 'phone' => '', 'about' => 'Physics']);
    $pr = http($t, 'tutor/design.php');
    http($t, 'tutor/design.php', ['_csrf' => csrf($pr['body']), 'institute_name' => "ZZ Bright Classes $tag", 'columns' => '2', 'font' => 'normal', 'logo' => new CURLFile($png, 'image/png', 'logo.php')], true);
    $tu = Tutor::byEmail($email);
    check('a picture is kept under our own name, the type from its content', $tu['name'] === 'Ravi K' && $tu['phone'] === null && preg_match('~^uploads/tutors/\d{8}_[0-9a-f]{16}\.png$~', (string)$tu['logo_path']) === 1
        && is_file(APP_ROOT . '/' . $tu['logo_path']), (string)$tu['logo_path']);
    $logo = APP_ROOT . '/' . $tu['logo_path'];
    @unlink($png);
    @unlink($fake);

    // ---- the super admin closes and opens the account --------------------------------------------------------
    $staff['su'] = Db::insert('admin_users', ['username' => "zz_tu_su_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ tu su', 'role' => ROLE_SUPER]);
    $su = $jar();
    $h = http($su, 'super/login.php')['body'];
    http($su, 'super/login.php', ['_csrf' => csrf($h), 'username' => "zz_tu_su_$tag", 'password' => $pw]);
    $sp = http($su, 'superadmin/admin/tutors.php');
    check('the super admin lists teacher users', $sp['code'] === 200 && str_contains($sp['body'], $email) && str_contains($sp['body'], "ZZ Bright Classes $tag"));
    http($su, 'superadmin/admin/tutors.php', ['_csrf' => csrf($sp['body']), 'action' => 'block', 'id' => $tu['id'], 'note' => '']);
    check('closing needs a note', Tutor::byEmail($email)['status'] === 'active');
    http($su, 'superadmin/admin/tutors.php', ['_csrf' => csrf($sp['body']), 'action' => 'block', 'id' => $tu['id'], 'note' => 'Shared the papers on a public group']);
    check('closed, with the note, in the staff log', Tutor::byEmail($email)['status'] === 'blocked' && Tutor::byEmail($email)['blocked_note'] === 'Shared the papers on a public group'
        && (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'tutor.block' AND staff_id = ?", [$staff['su']]) === 1);
    $out = http($t, 'tutor/index.php');
    check('they are out at once', $out['code'] === 302 && str_contains($out['loc'], 'tutor/login.php'));
    $t2 = $jar();
    Db::run('UPDATE otp_codes SET created_at = created_at - INTERVAL 2 MINUTE WHERE target = ?', [$email]);
    $lg = http($t2, 'tutor/login.php');
    http($t2, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $lg = http($t2, 'tutor/login.php');
    $r = http($t2, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($email)]);
    check('and cannot sign in again while closed', str_contains($r['body'], 'This teacher account is closed') && empty(Tutor::byEmail($email)['last_login_at']) === false);
    $sp = http($su, 'superadmin/admin/tutors.php');
    http($su, 'superadmin/admin/tutors.php', ['_csrf' => csrf($sp['body']), 'action' => 'unblock', 'id' => $tu['id']]);
    check('opened again, logged', Tutor::byEmail($email)['status'] === 'active' && (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'tutor.unblock' AND staff_id = ?", [$staff['su']]) === 1);

    // ---- signing in again, and a changed Privacy Policy ----------------------------------------------------------
    Db::run('UPDATE otp_codes SET created_at = created_at - INTERVAL 2 MINUTE WHERE target = ?', [$email]);
    $lg = http($t2, 'tutor/login.php');
    http($t2, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $lg = http($t2, 'tutor/login.php');
    $r = http($t2, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($email)]);
    check('with an account, the code signs them straight in', str_contains($r['loc'], 'tutor/index.php'));
    Db::run("UPDATE tutors SET consent_version = '2000-01-01' WHERE id = ?", [$tu['id']]);
    $r = http($t2, 'tutor/index.php');
    check('a changed Privacy Policy is agreed to first', $r['code'] === 302 && str_contains($r['loc'], 'tutor/consent.php'));
    $cp = http($t2, 'tutor/consent.php');
    http($t2, 'tutor/consent.php', ['_csrf' => csrf($cp['body']), 'consent' => '1']);
    check('and once agreed they go on', Tutor::byEmail($email)['consent_version'] === Privacy::VERSION && http($t2, 'tutor/index.php')['code'] === 200);

    // ---- their own data -------------------------------------------------------------------------------------------
    $dl = http($t2, 'tutor/settings.php?download=1');
    $json = json_decode($dl['body'], true);
    check('they download what is kept about them', str_contains($dl['head'], 'application/json') && ($json['account']['email'] ?? '') === $email && !isset($json['account']['id']) && count($json['consents'] ?? []) >= 2);
    $ac = http($t2, 'tutor/settings.php');
    http($t2, 'tutor/settings.php', ['_csrf' => csrf($ac['body']), 'action' => 'delete', 'confirm' => 'delete']);
    check('deleting needs DELETE typed', (bool)Tutor::byEmail($email));
    http($t2, 'tutor/settings.php', ['_csrf' => csrf($ac['body']), 'action' => 'delete', 'confirm' => 'DELETE']);
    check('the account and its logo are gone, the agreement kept without the name', !Tutor::byEmail($email) && !is_file($logo)
        && (int)Db::value("SELECT COUNT(*) FROM consents WHERE context = 'tutor' AND email = ?", [$email]) === 0);
    check('the student account with the same email is still there', (bool)Db::value('SELECT 1 FROM students WHERE id = ? AND email = ?', [$students['S'], $email]));

    // ---- switched off again --------------------------------------------------------------------------------------
    set_setting('tutors_enabled', '0');
    settings_cache(true);
    check('switched off: the pages are not there', http($jar(), 'tutor/login.php')['code'] === 404 && str_contains(http($su, 'superadmin/admin/tutors.php')['body'], 'switched off'));

    clearstatcache();
    $logged = is_file($logFile) ? (string)file_get_contents($logFile, false, null, $logAt) : '';
    check('no PHP warning was logged', !preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $logged), substr($logged, 0, 300));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach (Db::all('SELECT id, logo_path FROM tutors WHERE email = ?', [$email]) as $row) {
        if ($row['logo_path']) {
            @unlink(APP_ROOT . '/' . $row['logo_path']);
        }
        Db::run('DELETE FROM tutors WHERE id = ?', [$row['id']]);
    }
    Db::run('DELETE FROM consents WHERE email = ?', [$email]);
    Db::run("DELETE FROM consents WHERE context = 'tutor' AND email IS NULL AND withdrawn_at >= NOW() - INTERVAL 1 HOUR AND name IS NULL");
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$email]);
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$email]);
    foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $email) . '.eml') ?: [] as $fl) {
        @unlink($fl);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_tu_su_$tag"]);
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
