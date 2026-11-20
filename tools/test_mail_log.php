<?php
// The Email log (migration 040, Notify::sendNow / log / retry / cancel /
// cronStatus, super/mail_log.php): every email sent at once is kept as a
// 'direct' record beside the queued ones; a sign-in code is never kept;
// a failure is kept with its error, or left queued for the cron job;
// failed emails can be sent again (never a sign-in code), waiting ones
// cancelled; the mail job's start, finish and last error are read back;
// only the super admin opens the page.
// Mail goes to the outbox file. Restores its settings and removes its rows.
//
//     php tools/test_mail_log.php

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
function latest(string $to): ?array
{
    return Db::one('SELECT * FROM mail_queue WHERE to_email = ? ORDER BY id DESC LIMIT 1', [$to]);
}

$tag = bin2hex(random_bytes(3));
$to = "zz.ml.$tag@example.com";
$keys = ['mail_driver', 'mail_host', Notify::CRON_STARTED, Notify::CRON_DONE, Notify::CRON_ERROR, 'staff_2step'];
$saved = [];
foreach ($keys as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
set_setting('staff_2step', '0');
// This test writes to example.com, which the log otherwise leaves out.
Notify::$allowExampleDomains = true;
$ids = [];
$pw = 'Zz#' . bin2hex(random_bytes(4));

try {
    // ---- sent at once, kept as a record --------------------------------------------
    Notify::sendNow($to, 'mail_test', "Test $tag", "Body $tag", '<p>Body</p>');
    $r = latest($to);
    check('an email sent at once is kept, marked direct and sent', $r && $r['via'] === 'direct' && $r['status'] === 'sent' && $r['kind'] === 'mail_test'
        && $r['sent_at'] !== null && str_contains((string)$r['body_text'], "Body $tag"));
    $threw = '';
    try {
        Notify::sendNow("not-an-email-$tag", 'mail_test', 'X', 'Y');
    } catch (RuntimeException $e) {
        $threw = $e->getMessage();
    }
    $bad = latest("not-an-email-$tag");
    check('a failure is thrown as before, and kept with its error', $threw !== '' && $bad && $bad['status'] === 'failed' && $bad['last_error'] === $threw);
    Notify::sendNow("still-bad-$tag", 'staff_alert', 'Alert', 'Body', null, [], true);
    $q = latest("still-bad-$tag");
    check('or, when asked, left in the queue for the cron job, without throwing', $q && $q['status'] === 'queued' && strtotime((string)$q['send_after']) > time() + 200);

    // ---- a sign-in code is never kept ---------------------------------------------------
    Otp::send('email', $to, 'login');
    $c = latest($to);
    $file = glob(Mailer::outboxDir() . '/*' . preg_replace('/[^a-z0-9.@_-]/i', '_', $to) . '.eml') ?: [];
    $code = '';
    foreach ($file as $f) {
        $raw = (string)file_get_contents($f);
        preg_match_all('/base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $parts);
        foreach ($parts[1] as $b) {
            if (preg_match('/\b(\d{6})\b/', (string)base64_decode(preg_replace('/\s+/', '', $b)), $m)) {
                $code = $m[1];
            }
        }
    }
    check('a sign-in code email is logged', $c && $c['kind'] === 'signin_code' && $c['via'] === 'direct' && $c['status'] === 'sent');
    check('without the code, in subject or body', $code !== '' && !str_contains(json_encode($c), $code) && $c['body_html'] === null, $code);
    Db::update('mail_queue', ['status' => 'failed'], 'id = ?', [(int)$c['id']]);
    check('and cannot be sent again', !Notify::retry((int)$c['id']));

    // ---- retry and cancel ---------------------------------------------------------------
    check('a failed email is sent again: queued, tries afresh', Notify::retry((int)$bad['id']) && Db::value('SELECT CONCAT(status, tries) FROM mail_queue WHERE id = ?', [(int)$bad['id']]) === 'queued0');
    // Back to failed: the mail job run below must not try a bad address (it would fill the error log).
    Db::update('mail_queue', ['status' => 'failed'], 'id = ?', [(int)$bad['id']]);
    check('a waiting email can be cancelled, kept with who did it', Notify::cancel((int)$q['id'], 'ZZ su')
        && str_contains((string)Db::value('SELECT last_error FROM mail_queue WHERE id = ?', [(int)$q['id']]), 'Cancelled by ZZ su'));
    check('a sent one cannot be cancelled', !Notify::cancel((int)$r['id'], 'x'));

    Notify::$allowExampleDomains = false;
    Notify::sendNow("zz.ml.skip.$tag@example.com", 'mail_test', 'Skip', 'Skip');
    Notify::$allowExampleDomains = true;
    check('a test address is sent to but never logged', latest("zz.ml.skip.$tag@example.com") === null);

    $log = Notify::log(['q' => $tag], 1);
    check('the log finds by address or subject', $log['total'] >= 4);
    check('and by status', Notify::log(['q' => $tag, 'status' => 'waiting'], 1)['total'] === 0 && Notify::log(['q' => $tag, 'status' => 'failed'], 1)['total'] >= 2
        && Notify::log(['q' => $tag, 'status' => 'sent'], 1)['total'] >= 1);

    // ---- the mail job's own record ------------------------------------------------------
    Db::run('DELETE FROM app_settings WHERE setting_key IN (?, ?, ?)', [Notify::CRON_STARTED, Notify::CRON_DONE, Notify::CRON_ERROR]);
    settings_cache(true);
    check('a job that never ran says so', Notify::cronStatus()['state'] === 'never');
    $php = PHP_BINARY;
    exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/../cron/mail.php'), $out, $code2);
    settings_cache(true);
    $st = Notify::cronStatus();
    check('a run records its start and finish', $code2 === 0 && $st['state'] === 'ok' && $st['started'] !== null && $st['done'] !== null, implode(' ', $out));
    set_setting(Notify::CRON_ERROR, date('Y-m-d H:i:s', time() + 1) . '|Class "X" not found');
    $st = Notify::cronStatus();
    check('an error newer than the last finish: failing, with the message', $st['state'] === 'failing' && $st['error'] === 'Class "X" not found');
    set_setting(Notify::CRON_DONE, date('Y-m-d H:i:s', time() - 3600));
    set_setting(Notify::CRON_ERROR, '');
    check('not finished for over 15 minutes: late', Notify::cronStatus()['state'] === 'late');

    // ---- the page (super admin only) ----------------------------------------------------
    foreach (['su' => ROLE_SUPER, 'ad' => ROLE_ADMIN] as $k => $role) {
        $ids[$k] = Db::insert('admin_users', ['username' => "zz_ml_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ $k", 'role' => $role]);
    }
    $sign = static function (string $page, string $u) use ($pw): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'ml');
        $h = http($jar, $page)['body'];
        http($jar, $page, ['_csrf' => csrf($h), 'username' => $u, 'password' => $pw]);
        return $jar;
    };
    $su = $sign('super/login.php', "zz_ml_su_$tag");
    $pg = http($su, 'super/mail_log.php?q=' . $tag);
    check('the super admin opens the Email log', $pg['code'] === 200 && str_contains($pg['body'], 'Email log'));
    check('it lists the emails with kind, status and error', str_contains($pg['body'], e($to)) && str_contains($pg['body'], 'Sent at once')
        && str_contains($pg['body'], 'Cancelled by ZZ su'));
    check('and the mail job\'s state', str_contains($pg['body'], 'Mail job'));
    check('it is in the super admin\'s menu', str_contains($pg['body'], 'superadmin/mail_log.php'));
    $v = http($su, 'super/mail_log.php?q=' . $tag . '&view=' . (int)$r['id']);
    check('one email opens with its text', str_contains($v['body'], "Body $tag"));
    $v = http($su, 'super/mail_log.php?view=' . (int)$c['id']);
    check('a sign-in code shows only that it was sent', str_contains($v['body'], 'never kept') && ($code === '' || !str_contains($v['body'], $code)));
    Db::update('mail_queue', ['status' => 'failed', 'last_error' => 'boom'], 'id = ?', [(int)$bad['id']]);
    $t = csrf($pg['body']);
    $x = http($su, 'super/mail_log.php', ['_csrf' => $t, 'action' => 'retry', 'id' => (int)$bad['id']]);
    check('Send again from the page', $x['code'] === 302 && Db::value('SELECT status FROM mail_queue WHERE id = ?', [(int)$bad['id']]) === 'queued');
    $x = http($su, 'super/mail_log.php', ['_csrf' => $t, 'action' => 'cancel', 'id' => (int)$bad['id']]);
    check('Cancel from the page', $x['code'] === 302 && Db::value('SELECT status FROM mail_queue WHERE id = ?', [(int)$bad['id']]) === 'failed');
    $ad = $sign('login.php', "zz_ml_ad_$tag");
    $o = http($ad, 'super/mail_log.php');
    check('an admin cannot open it', $o['code'] === 302 && !str_contains($o['body'], 'Email log'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run('DELETE FROM mail_queue WHERE to_email LIKE ?', ["%$tag%"]);
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$to]);
    foreach ($ids as $id) {
        $u = (string)Db::value('SELECT username FROM admin_users WHERE id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE username_tried = ?', [$u]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', [$u]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM mail_queue WHERE kind = 'staff_alert' AND body_text LIKE ?", ["%zz_ml_%$tag%"]);
    foreach (glob(Mailer::outboxDir() . "/*$tag*") ?: [] as $f) {
        @unlink($f);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
