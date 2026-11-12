<?php
// One-time codes (lib/Otp.php) and outgoing mail (lib/Mailer.php): a
// code is sent and only its hash kept; it works once, for the newest
// request only, until it runs out or has five wrong tries; sending is
// limited; and the SMTP conversation works against tools/fake_smtp.php.
// Cleans up after itself.
//
//     php tools/test_otp.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . substr($detail, 0, 300)) . "\n";
}
/** The code in the newest outbox message to $to, or ''. */
function lastCode(string $to): string
{
    $files = glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $to) . '.eml') ?: [];
    sort($files);
    $f = end($files);
    if (!$f) return '';
    $raw = (string)file_get_contents($f);
    // The text part is base64.
    if (preg_match('/text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $m)) {
        $raw = base64_decode(preg_replace('/\s+/', '', $m[1]));
    }
    return preg_match('/\b(\d{6})\b/', $raw, $m) ? $m[1] : '';
}
function age(string $to, int $seconds): void
{
    Db::run('UPDATE otp_codes SET created_at = DATE_SUB(created_at, INTERVAL ? SECOND) WHERE target = ?', [$seconds, $to]);
}

if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}

$tag = bin2hex(random_bytes(3));
$a = "zz.otp.$tag@example.com";
$b = "zz.otp2.$tag@example.com";
$keys = ['mail_driver', 'mail_host', 'mail_port', 'mail_secure', 'mail_user', 'mail_pass', 'mail_from', 'mail_from_name'];
$saved = [];
foreach ($keys as $k) { $saved[$k] = get_setting($k); }
// Mail set up on this machine is put aside for the test (restored at the
// end), so codes go to the outbox file and nothing is really sent.
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
$smtpOut = sys_get_temp_dir() . "/zz_fake_smtp_$tag.eml";

try {
    check('an email is compared in lower case', Otp::normalise('email', ' Zz@Example.COM ') === 'zz@example.com');
    check('a phone by its last ten digits', Otp::normalise('phone', '+91 98765-43210') === '9876543210');
    check('a short phone is not an address', Otp::normalise('phone', '12345') === '');

    Otp::send('email', strtoupper($a), 'login');
    $code = lastCode($a);
    $row = Db::one('SELECT * FROM otp_codes WHERE target = ? ORDER BY id DESC LIMIT 1', [$a]);
    check('a code is emailed', strlen($code) === 6, $code);
    check('only its hash is stored', $row && $row['code_hash'] !== $code && strlen($row['code_hash']) === 64 && !str_contains(json_encode($row), $code));
    check('a wrong code is refused', Otp::check('email', $a, 'login', $code === '111111' ? '222222' : '111111') === 'wrong');
    check('it does not work for another purpose', Otp::check('email', $a, 'reset', $code) === 'none');
    check('the right code works', Otp::check('email', $a, 'login', " $code ") === 'ok');
    check('and only once', Otp::check('email', $a, 'login', $code) === 'none');

    $msg = '';
    try { Otp::send('email', $a, 'login'); } catch (RuntimeException $e) { $msg = $e->getMessage(); }
    check('another code waits a minute', str_contains($msg, 'seconds'), $msg);

    age($a, 61);
    Otp::send('email', $a, 'login');
    $old = lastCode($a);
    age($a, 61);
    sleep(1);
    Otp::send('email', $a, 'login');
    $new = lastCode($a);
    check('only the newest code works', $old === $new || Otp::check('email', $a, 'login', $old) !== 'ok');
    check('the newest one does', Otp::check('email', $a, 'login', $new) === 'ok');

    age($a, 61);
    Otp::send('email', $a, 'reset');
    $code = lastCode($a);
    Db::run("UPDATE otp_codes SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE target = ? AND purpose = 'reset'", [$a]);
    check('a code runs out', Otp::check('email', $a, 'reset', $code) === 'expired');

    Otp::send('email', $b, 'signup');
    $code = lastCode($b);
    $r = '';
    for ($i = 0; $i < Otp::MAX_TRIES; $i++) { $r = Otp::check('email', $b, 'signup', $code === '000000' ? '999999' : '000000'); }
    check('five wrong tries lock it', $r === 'locked', $r);
    check('then even the right code is refused', Otp::check('email', $b, 'signup', $code) === 'locked');

    $msg = '';
    try {
        for ($i = 0; $i < Otp::PER_TARGET_DAY + 1; $i++) { age($b, 61); Otp::send('email', $b, 'verify'); }
    } catch (RuntimeException $e) { $msg = $e->getMessage(); }
    check('an address gets a few codes a day at most', str_contains($msg, 'today'), $msg);

    $msg = '';
    try { Otp::send('phone', '9876543210', 'login'); } catch (RuntimeException $e) { $msg = $e->getMessage(); }
    check('no SMS until a provider is set up', str_contains($msg, 'SMS') && !Otp::available('phone'), $msg);

    $msg = '';
    try { Mailer::send("x@example.com\r\nBcc: y@example.com", 'Hi', 'text'); } catch (RuntimeException $e) { $msg = $e->getMessage(); }
    check('a header cannot be slipped into the address', $msg !== '', $msg);

    // SMTP against the stand-in server.
    $port = random_int(30000, 40000);
    $proc = proc_open([PHP_BINARY, __DIR__ . '/fake_smtp.php', (string)$port, $smtpOut], [], $pipes);
    usleep(500000);
    set_setting('mail_driver', 'smtp');
    set_setting('mail_host', '127.0.0.1');
    set_setting('mail_port', (string)$port);
    set_setting('mail_secure', 'none');
    set_setting('mail_user', 'noreply@example.com');
    set_setting('mail_pass', Secret::encrypt('right'));
    set_setting('mail_from', 'noreply@example.com');
    set_setting('mail_from_name', 'Physics Navigator टेस्ट');
    settings_cache(true);
    $msg = '';
    try { Mailer::send($a, 'Code ✓', "Line one\n.leading dot", '<p>x</p>'); } catch (RuntimeException $e) { $msg = $e->getMessage(); }
    proc_close($proc);
    $got = (string)@file_get_contents($smtpOut);
    check('SMTP: signs in and hands the message over', $msg === '' && str_contains($got, 'AUTH LOGIN') && str_contains($got, "RCPT TO:<$a>"), $msg);
    check('SMTP: the subject and name are encoded', str_contains($got, 'Subject: =?UTF-8?B?') && str_contains($got, 'From: =?UTF-8?B?'));
    check('SMTP: plain text and HTML both go', substr_count($got, 'Content-Transfer-Encoding: base64') === 2);

    $proc = proc_open([PHP_BINARY, __DIR__ . '/fake_smtp.php', (string)($port + 1), $smtpOut], [], $pipes);
    usleep(500000);
    set_setting('mail_port', (string)($port + 1));
    set_setting('mail_pass', Secret::encrypt('wrong'));
    settings_cache(true);
    $msg = '';
    try { Mailer::send($a, 'x', 'y'); } catch (RuntimeException $e) { $msg = $e->getMessage(); }
    proc_close($proc);
    check('SMTP: a wrong password is reported, not swallowed', str_contains($msg, 'sign-in') && !str_contains($msg, 'wrong'), $msg);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    Db::run('DELETE FROM otp_codes WHERE target IN (?, ?, ?)', [$a, $b, '9876543210']);
    foreach (glob(Mailer::outboxDir() . "/*zz.otp*$tag*") ?: [] as $f) { @unlink($f); }
    @unlink($smtpOut);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
