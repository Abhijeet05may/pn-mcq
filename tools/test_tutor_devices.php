<?php
// Teacher users, 1.81.0: sign-ins with their IP, at most two devices, and
// Settings. Each sign-in is a device and a line of history with its IP and
// way in; a third device is asked which to sign out (cancel keeps the two);
// a device signed out elsewhere is told so on its next page; Settings lists
// devices and sign-ins, signs a device or every other one out, and stops the
// reminder email; My account sends to Settings; the download carries the
// sign-ins without session hashes; a browser signed in before 094 is taken on
// rather than thrown out; signing out forgets the device; the super admin sees
// and signs out devices (Staff activity); old sign-ins go with Retention.
// Removes everything it made, and puts settings back.
//
//     php tools/test_tutor_devices.php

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
function http(string $jar, string $p, $post = null, string $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36'): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post)) {
        $post = http_build_query(captcha_add($jar, $p, $post));
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_USERAGENT => $ua,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'loc' => $m[1] ?? ''];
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
check('migration 094 has run here', TutorSession::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$email = "zz.dv.$tag@example.com";
$pw = 'Zz#' . bin2hex(random_bytes(4));
$suId = 0;
$jars = [];
$saved = [];
foreach (['tutors_enabled', 'tutor_devices', 'mail_driver', 'mail_host', 'staff_2step', 'staff_alert_email'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('tutors_enabled', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
Db::run("DELETE FROM app_settings WHERE setting_key = 'tutor_devices'");
settings_cache(true);
$jar = static function () use (&$jars): string {
    $j = (string)tempnam(sys_get_temp_dir(), 'dv');
    $jars[] = $j;
    return $j;
};
// A sign-in from a fresh browser: the email, then the code. Returns [jar, the code step's response].
$signIn = static function (string $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36') use ($jar, $email): array {
    // A code a minute per address (Otp): this test signs in again and again, so the earlier codes go first.
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$email]);
    $j = $jar();
    $lg = http($j, 'tutor/login.php', null, $ua);
    http($j, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email], $ua);
    $lg = http($j, 'tutor/login.php', null, $ua);
    return [$j, http($j, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($email)], $ua)];
};
$count = static fn(int $tid): int => (int)Db::value('SELECT COUNT(*) FROM tutor_sessions WHERE tutor_id = ?', [$tid]);
// Make a browser's session look as one signed in before 094: its tutor entry without the device mark.
$asBefore = static function (string $jar): bool {
    $sid = '';
    foreach (@file($jar) ?: [] as $line) {
        $line = preg_replace('/^#HttpOnly_/', '', rtrim($line, "\r\n"));
        $p = explode("\t", $line);
        if (count($p) >= 7 && str_starts_with($p[5], 'pnq_')) {
            $sid = $p[6];
        }
    }
    $file = rtrim((string)(ini_get('session.save_path') ?: sys_get_temp_dir()), '/\\') . '/sess_' . $sid;
    $raw = (string)@file_get_contents($file);
    $new = preg_replace_callback('/tutor\|a:3:\{(.*?)s:3:"dev";i:1;\}/s', static fn($m) => 'tutor|a:2:{' . $m[1] . '}', $raw, 1, $n);
    return $n === 1 && file_put_contents($file, $new) !== false;
};

try {
    $tid = Tutor::create($email, ['name' => 'Asha Verma', 'institute_name' => "ZZ Asha $tag", 'consent' => 1]);
    check('two devices at once to start', TutorSession::limit() === 2);

    // ---- the first sign-in: a device and a line of history with its IP ----------------------------------
    [$a, $ra] = $signIn();
    $log = Db::one('SELECT * FROM tutor_logins WHERE tutor_id = ? ORDER BY id DESC LIMIT 1', [$tid]);
    check('a sign-in is a device and a line of history, with the IP and the way in', str_contains($ra['loc'], 'tutor/index.php') && $count($tid) === 1
        && $log && $log['method'] === 'code' && in_array($log['ip_address'], ['127.0.0.1', '::1'], true) && str_contains((string)$log['device'], 'Chrome'), json_encode($log));
    $st = http($a, 'tutor/settings.php');
    check('Settings lists this device with its IP, and the sign-in', $st['code'] === 200 && str_contains($st['body'], 'This device') && str_contains($st['body'], 'Signed-in devices · 1 of 2')
        && str_contains($st['body'], 'from IP <b>' . $log['ip_address'] . '</b>') && str_contains($st['body'], 'Recent sign-ins') && str_contains($st['body'], 'Email code'));
    check('Settings is in the menu in place of My account, and My account sends there', str_contains($st['body'], 'tutor/settings.php') && !str_contains($st['body'], '>My account<')
        && str_contains(http($a, 'tutor/account.php')['loc'], 'tutor/settings.php'));

    // ---- a second device fits; a third is asked -------------------------------------------------------
    [$b] = $signIn('Mozilla/5.0 (Linux; Android 14; Pixel) Chrome/120.0 Mobile Safari/537.36');
    check('a second device signs in', $count($tid) === 2 && http($b, 'tutor/index.php')['code'] === 200);
    [$c, $rc] = $signIn('Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) Safari/605.1.15');
    check('a third device is sent to choose which to sign out, and nothing is signed out yet', str_contains($rc['loc'], 'tutor/devices_choose.php') && $count($tid) === 2);
    $ch = http($c, 'tutor/devices_choose.php');
    check('the page lists both devices with their IPs', $ch['code'] === 200 && substr_count($ch['body'], 'name="device"') === 2 && str_contains($ch['body'], 'IP '));
    $cancel = http($c, 'tutor/devices_choose.php', ['_csrf' => csrf($ch['body']), 'action' => 'cancel']);
    check('cancel keeps both and does not sign in here', str_contains($cancel['loc'], 'tutor/login.php') && $count($tid) === 2 && str_contains(http($c, 'tutor/index.php')['loc'], 'tutor/login.php'));

    [$c, $rc] = $signIn('Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) Safari/605.1.15');
    $ch = http($c, 'tutor/devices_choose.php');
    $aRow = (int)Db::value("SELECT id FROM tutor_sessions WHERE tutor_id = ? AND device LIKE '%Windows%'", [$tid]);
    $r = http($c, 'tutor/devices_choose.php', ['_csrf' => csrf($ch['body']), 'action' => 'revoke', 'device' => $aRow]);
    check('choosing one signs it out and this one in', str_contains($r['loc'], 'tutor/index.php') && $count($tid) === 2 && http($c, 'tutor/index.php')['code'] === 200
        && !Db::value('SELECT 1 FROM tutor_sessions WHERE id = ?', [$aRow]));
    $ao = http($a, 'tutor/index.php');
    check('the device signed out is told so on its next page', $ao['code'] === 302 && str_contains($ao['loc'], 'tutor/login.php')
        && str_contains(http($a, 'tutor/login.php')['body'], 'signed out on this device from another one'));

    // ---- Settings: one device out, every other out, emails ------------------------------------------------
    $st = http($c, 'tutor/settings.php');
    $bRow = (int)Db::value("SELECT id FROM tutor_sessions WHERE tutor_id = ? AND device LIKE '%Android%'", [$tid]);
    http($c, 'tutor/settings.php', ['_csrf' => csrf($st['body']), 'action' => 'device_out', 'device' => $bRow]);
    check('Settings signs another device out', $count($tid) === 1 && str_contains(http($b, 'tutor/index.php')['loc'], 'tutor/login.php'));
    [$d] = $signIn('Mozilla/5.0 (Linux; Android 14; Pixel) Chrome/120.0 Mobile Safari/537.36');
    $st = http($c, 'tutor/settings.php');
    http($c, 'tutor/settings.php', ['_csrf' => csrf($st['body']), 'action' => 'others_out']);
    check('"Sign out all other devices" keeps only this one', $count($tid) === 1 && http($c, 'tutor/settings.php')['code'] === 200 && str_contains(http($d, 'tutor/index.php')['loc'], 'tutor/login.php'));
    $st = http($c, 'tutor/settings.php');
    http($c, 'tutor/settings.php', ['_csrf' => csrf($st['body']), 'action' => 'emails']);
    check('the reminder email can be stopped', Notify::stopped($email, 'tutor_access'));
    http($c, 'tutor/settings.php', ['_csrf' => csrf($st['body']), 'action' => 'emails', 'tutor_access' => '1']);
    check('and started again', !Notify::stopped($email, 'tutor_access'));
    $dl = http($c, 'tutor/settings.php?download=1');
    $json = json_decode($dl['body'], true);
    check('the download carries devices and sign-ins, never a session hash', isset($json['sign_ins']['sign_ins'][0]['ip_address'], $json['sign_ins']['devices'][0]['ip_address'])
        && !str_contains($dl['body'], 'session_hash'));

    // ---- before 094, signing out, the limit setting -----------------------------------------------------
    Db::run('DELETE FROM tutor_sessions WHERE tutor_id = ?', [$tid]);
    check('a browser signed in since, whose device is gone, is signed out', str_contains(http($d, 'tutor/index.php')['loc'], 'tutor/login.php'));
    check('the session can be made to look older', $asBefore($c));
    check('a browser signed in before devices were kept is taken on, not thrown out', http($c, 'tutor/index.php')['code'] === 200 && $count($tid) === 1
        && Db::value('SELECT method FROM tutor_sessions WHERE tutor_id = ?', [$tid]) === 'before');
    $home = http($c, 'tutor/index.php');
    http($c, 'tutor/logout.php', ['_csrf' => csrf($home['body'])]);
    check('signing out forgets the device', $count($tid) === 0);
    set_setting('tutor_devices', '1');
    settings_cache(true);
    [$e] = $signIn();
    [$f, $rf] = $signIn('Mozilla/5.0 (Linux; Android 14; Pixel) Chrome/120.0 Mobile Safari/537.36');
    check('with the limit at 1, a second device is asked', str_contains($rf['loc'], 'tutor/devices_choose.php') && $count($tid) === 1);

    // ---- the super admin ----------------------------------------------------------------------------------
    $suId = Db::insert('admin_users', ['username' => "zz_dv_su_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ dv su', 'role' => ROLE_SUPER]);
    $s = $jar();
    $h = http($s, 'super/login.php')['body'];
    http($s, 'super/login.php', ['_csrf' => csrf($h), 'username' => "zz_dv_su_$tag", 'password' => $pw]);
    $list = http($s, 'superadmin/admin/tutors.php');
    check('the super admin\'s list shows the last sign-in IP and the way to the devices', str_contains($list['body'], 'tutor_devices.php?id=' . $tid) && str_contains($list['body'], '>IP ')
        && str_contains($list['body'], 'name="tutor_devices"'));
    $dv = http($s, 'superadmin/admin/tutor_devices.php?id=' . $tid);
    check('it lists the device and the sign-ins with IPs', $dv['code'] === 200 && str_contains($dv['body'], 'signed in on 1 of 1 devices') && str_contains($dv['body'], 'Sign-ins')
        && str_contains($dv['body'], 'Email code'));
    http($s, 'superadmin/admin/tutor_devices.php', ['_csrf' => csrf($dv['body']), 'action' => 'all_out', 'id' => $tid]);
    $eHome = http($e, 'tutor/index.php');
    check('and signs every device out, in Staff activity', $count($tid) === 0 && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'tutor.signout' AND staff_id = ?", [$suId])
        && str_contains($eHome['loc'], 'tutor/login.php'), 'count ' . $count($tid) . ' audit ' . (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'tutor.signout'") . ' loc ' . $eHome['loc'] . ' code ' . $eHome['code']);

    // ---- retention -----------------------------------------------------------------------------------------
    Db::insert('tutor_logins', ['tutor_id' => $tid, 'ip_address' => '10.0.0.1', 'device' => 'old', 'method' => 'code', 'created_at' => date('Y-m-d H:i:s', strtotime('-' . (Privacy::LOGIN_RECORD_DAYS + 2) . ' days'))]);
    $before = (int)Db::value('SELECT COUNT(*) FROM tutor_logins WHERE tutor_id = ?', [$tid]);
    TutorSession::purgeOld();
    check('sign-ins past the Privacy Policy\'s days are deleted, newer ones kept', (int)Db::value('SELECT COUNT(*) FROM tutor_logins WHERE tutor_id = ?', [$tid]) === $before - 1
        && !Db::value("SELECT 1 FROM tutor_logins WHERE tutor_id = ? AND ip_address = '10.0.0.1'", [$tid]));
} finally {
    foreach (Db::all('SELECT id FROM tutors WHERE email = ?', [$email]) as $row) {
        Db::run('DELETE FROM tutor_sessions WHERE tutor_id = ?', [$row['id']]);
        Db::run('DELETE FROM tutor_logins WHERE tutor_id = ?', [$row['id']]);
        Db::run('DELETE FROM tutors WHERE id = ?', [$row['id']]);
    }
    Db::run('DELETE FROM mail_optouts WHERE email = ?', [$email]);
    Db::run('DELETE FROM consents WHERE email = ?', [$email]);
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$email]);
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$email]);
    foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $email) . '.eml') ?: [] as $fl) {
        @unlink($fl);
    }
    if ($suId) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$suId]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$suId]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$suId]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_dv_su_$tag"]);
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
