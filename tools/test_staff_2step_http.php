<?php
// The staff sign-in code by email (Auth, StaffLogin, Otp purpose 'staff';
// migration 039), over HTTP: with codes on, a right password signs nobody
// in, it sends a code to the account's own email; the code signs in, once;
// a wrong code counts towards the thirty-minute lock like a wrong
// password; a new code waits a minute, unless the last one was used; a
// super admin may use a recovery code instead of the email code, and with
// the password past this IP's lock, each once; an account with no email
// cannot sign in while codes are on, and the Staff page asks for one;
// codes cannot be switched on before mail, emails and recovery codes are
// ready, and switching off brings back the password alone.
// Mail goes to the outbox file. Restores its settings and removes its
// accounts, rows and files.
//
//     php tools/test_staff_2step_http.php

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
/** The password step; returns the page and the jar, which holds the waiting sign-in. */
function password(string $page, string $u, string $pw, string $recovery = ''): array
{
    $jar = (string)tempnam(sys_get_temp_dir(), 's2');
    $h = http($jar, $page)['body'];
    $post = ['_csrf' => csrf($h), 'username' => $u, 'password' => $pw];
    if ($recovery !== '') {
        $post['recovery'] = $recovery;
    }
    $r = http($jar, $page, $post);
    $r['jar'] = $jar;
    return $r;
}
function code(string $jar, string $page, string $code, string $action = 'verify'): array
{
    $h = http($jar, $page)['body'];
    return http($jar, $page, ['_csrf' => csrf($h), 'step' => 'code', 'action' => $action, 'code' => $code]);
}
/** The code in the newest outbox message to $to, or ''. */
function mailedCode(string $to): string
{
    $files = glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $to) . '.eml') ?: [];
    usort($files, static fn($a, $b) => filemtime($a) <=> filemtime($b) ?: strcmp($a, $b));
    $raw = $files ? (string)file_get_contents((string)end($files)) : '';
    preg_match_all('/base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $parts);
    foreach ($parts[1] as $b) {
        if (preg_match('/\b(\d{6})\b/', (string)base64_decode(preg_replace('/\s+/', '', $b)), $m)) {
            return $m[1];
        }
    }
    return '';
}
function last(string $u): array
{
    return Db::one('SELECT * FROM staff_logins WHERE username_tried = ? ORDER BY id DESC LIMIT 1', [$u]) ?? [];
}
function signedIn(string $jar, string $page): bool
{
    $r = http($jar, $page);
    return $r['code'] === 200 && !str_contains($r['body'], 'name="password"') && !str_contains($r['body'], 'name="code"');
}

$tag = bin2hex(random_bytes(3));
$keys = ['staff_2step', 'staff_alert_email', 'staff_alert_tested_at', 'mail_driver', 'mail_host'];
$saved = [];
foreach ($keys as $k) {
    $saved[$k] = get_setting($k);
}
$pw = 'Zz#' . bin2hex(random_bytes(4));
$mail = ['ed' => "zz.2s.ed.$tag@example.com", 'su' => "zz.2s.su.$tag@example.com"];
$names = ['ed' => "zz_2s_ed_$tag", 'su' => "zz_2s_su_$tag", 'none' => "zz_2s_none_$tag"];
$ids = [];
$alertTo = "zz.2s.alert.$tag@example.com";

set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
set_setting('staff_alert_email', $alertTo);
set_setting('staff_2step', '0');
$clearTries = static function () use ($names): void {
    Db::run('DELETE FROM login_attempts WHERE username IN (?, ?, ?)', array_values($names));
};

try {
    $ids['ed'] = Db::insert('admin_users', ['username' => $names['ed'], 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ ed', 'email' => $mail['ed'], 'role' => ROLE_EDITOR]);
    $ids['su'] = Db::insert('admin_users', ['username' => $names['su'], 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ su', 'email' => $mail['su'], 'role' => ROLE_SUPER]);
    $ids['none'] = Db::insert('admin_users', ['username' => $names['none'], 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ none', 'role' => ROLE_EDITOR]);

    // ---- not before everything is ready ----------------------------------------------
    set_setting('staff_alert_tested_at', '0');
    $b = StaffLogin::twoStepBlockers($ids['su']);
    check('cannot be switched on before the alert email is tested', (bool)array_filter($b, static fn($x) => str_contains($x, 'test')));
    check('nor while an active account has no email (it is named)', (bool)array_filter($b, static fn($x) => str_contains($x, $names['none'])));
    check('nor before the super admin has recovery codes', (bool)array_filter($b, static fn($x) => str_contains($x, 'recovery codes')));
    check('setTwoStep refuses it then', StaffLogin::setTwoStep(true, $ids['su']) !== null && !StaffLogin::twoStepOn());

    // The super admin's page: Settings shows the switch; on is refused while not ready.
    $su = password('super/login.php', $names['su'], $pw)['jar'];
    $set = http($su, 'super/staff_logins.php?tab=settings');
    check('Settings shows the code switch and what is missing', str_contains($set['body'], 'Sign-in code by email') && str_contains($set['body'], 'Before it can be switched on'));
    $r = http($su, 'super/staff_logins.php', ['_csrf' => csrf($set['body']), 'action' => 'two_step', 'on' => '1']);
    check('switching on from the page is refused while not ready', str_contains($r['body'], 'Not yet') && get_setting('staff_2step') === '0');
    // Mail kept on the server (this machine with no mail server set): a test proves nothing.
    check('mail written to a file only blocks codes, and says so', StaffLogin::mailIsFileOnly()
        && (bool)array_filter(StaffLogin::twoStepBlockers($ids['su']), static fn($x) => str_contains($x, 'written to a file')));
    check('Settings warns that emails are not being sent', str_contains($set['body'], 'Emails are not being sent'));
    http($su, 'super/staff_logins.php', ['_csrf' => csrf($set['body']), 'action' => 'test_mail']);
    $after = http($su, 'super/staff_logins.php?tab=settings')['body'];
    settings_cache(true);
    check('a test kept as a file says "Not sent" and is not counted as tested', str_contains($after, 'Not sent') && !(int)get_setting('staff_alert_tested_at'));
    $r = http($su, 'super/staff_logins.php', ['_csrf' => csrf($set['body']), 'action' => 'recovery']);
    $shown = http($su, 'super/staff_logins.php?tab=settings')['body'];
    preg_match_all('/<li>([A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{2})<\/li>/', $shown, $m);
    $codes = $m[1];
    check('recovery codes are made and shown once', count($codes) === StaffLogin::RECOVERY_COUNT && StaffLogin::recoveryLeft($ids['su']) === StaffLogin::RECOVERY_COUNT);
    check('and not again', !str_contains(http($su, 'super/staff_logins.php?tab=settings')['body'], $codes[0] ?? 'none'));
    check('only a hash is kept', !Db::value('SELECT 1 FROM staff_recovery_codes WHERE code_hash LIKE ?', ['%' . str_replace('-', '', $codes[0] ?? 'x') . '%']));

    // From here on the setting is set directly: other accounts on this machine may have no email.
    set_setting('staff_2step', '1');

    // ---- an editor: the password, then the code -------------------------------------
    $clearTries();
    $r = password('login.php', $names['ed'], $pw);
    $jar = $r['jar'];
    check('the right password asks for the code', $r['code'] === 200 && str_contains($r['body'], 'We have sent a 6-digit code') && str_contains($r['body'], 'zz•••@example.com'));
    check('and signs nobody in yet', http($jar, 'qbank/questions.php')['code'] === 302);
    check('kept as "code sent", the address masked', (last($names['ed'])['result'] ?? '') === 'code_sent' && str_contains((string)last($names['ed'])['note'], 'zz•••@example.com'));
    $c1 = mailedCode($mail['ed']);
    check('the code is emailed to the account\'s own address', strlen($c1) === 6);
    $r = code($jar, 'login.php', $c1 === '000000' ? '111111' : '000000');
    check('a wrong code is refused and kept', str_contains($r['body'], 'That code is not right') && (last($names['ed'])['result'] ?? '') === 'wrong_code');
    $r = code($jar, 'login.php', $c1);
    check('the right code signs in', $r['code'] === 302 && str_contains($r['loc'], 'editor/') && (last($names['ed'])['result'] ?? '') === 'ok');
    check('and the editor is in', http($jar, 'qbank/questions.php')['code'] === 200);
    $j2 = (string)tempnam(sys_get_temp_dir(), 's2');
    http($j2, 'login.php');
    $r = code($j2, 'login.php', $c1);
    check('a code means nothing without its own password step', $r['code'] === 200 && str_contains($r['body'], 'name="password"'));

    // A new sign-in at once still gets a code (the last was used).
    $r = password('login.php', $names['ed'], $pw);
    $c2 = mailedCode($mail['ed']);
    check('signing in again within the minute sends a new code', $c2 !== '' && $c2 !== $c1 || Db::value("SELECT COUNT(*) FROM otp_codes WHERE target = ? AND purpose = 'staff'", [$mail['ed']]) >= 2);
    $jar = $r['jar'];
    $r = code($jar, 'login.php', '', 'resend');
    check('"Send a new code" waits a minute', str_contains($r['body'], 'A code was just sent'));
    Db::run("UPDATE otp_codes SET created_at = NOW() - INTERVAL 2 MINUTE WHERE target = ? AND purpose = 'staff'", [$mail['ed']]);
    $r = code($jar, 'login.php', '', 'resend');
    $c3 = mailedCode($mail['ed']);
    check('then sends one', str_contains($r['body'], 'A new code is on its way') && $c3 !== '');
    if ($c3 !== $c2) {
        $r = code($jar, 'login.php', $c2);
        check('only the newest code works', str_contains($r['body'], 'not right') || str_contains($r['body'], 'run out'));
    }
    $r = code($jar, 'login.php', $c3);
    check('the newest does', $r['code'] === 302);
    Db::run("UPDATE otp_codes SET created_at = NOW() - INTERVAL 2 MINUTE WHERE target = ? AND purpose = 'staff'", [$mail['ed']]);
    $r = password('login.php', $names['ed'], $pw);
    $cj = $r['jar'];
    $r = code($cj, 'login.php', '', 'cancel');
    check('"Use another account" goes back to the password', $r['code'] === 302 && str_contains(http($cj, 'login.php')['body'], 'name="password"'));

    // ---- wrong codes lock like wrong passwords --------------------------------------
    $clearTries();
    Db::run("DELETE FROM otp_codes WHERE target = ?", [$mail['ed']]);
    password('login.php', $names['ed'], 'wrong-1');
    password('login.php', $names['ed'], 'wrong-2');
    $r = password('login.php', $names['ed'], $pw);
    $jar = $r['jar'];
    $good = mailedCode($mail['ed']);
    $bad = $good === '123456' ? '654321' : '123456';
    code($jar, 'login.php', $bad);
    code($jar, 'login.php', $bad);
    $r = code($jar, 'login.php', $bad);
    check('two wrong passwords and three wrong codes lock the account', str_contains($r['body'], 'locked for') && StaffLogin::lockedUntil(Db::one('SELECT * FROM admin_users WHERE id = ?', [$ids['ed']])) > 0);
    $r = code($jar, 'login.php', $good);
    check('the right code no longer helps', $r['code'] !== 302 || !str_contains($r['loc'], 'qbank/'));
    StaffLogin::unlock($ids['ed'], ['name' => 'ZZ test']);

    // ---- no email: no way in while codes are on ---------------------------------------
    $clearTries();
    $r = password('login.php', $names['none'], $pw);
    check('an account with no email cannot sign in, and is told why', str_contains($r['body'], 'no email for its sign-in code') && (last($names['none'])['result'] ?? '') === 'no_email');
    $page = http($su, 'admin/staff.php?edit=' . $ids['none'])['body'];
    $r = http($su, 'admin/staff.php', ['_csrf' => csrf($page), 'id' => $ids['none'], 'username' => $names['none'], 'display_name' => 'ZZ none', 'email' => '', 'role' => ROLE_EDITOR, 'is_active' => 1]);
    check('the Staff page asks for an email while codes are on', str_contains($r['body'], 'An email is needed'));
    $r = http($su, 'admin/staff.php', ['_csrf' => csrf($page), 'id' => $ids['none'], 'username' => $names['none'], 'display_name' => 'ZZ none', 'email' => 'not-an-email', 'role' => ROLE_EDITOR, 'is_active' => 1]);
    check('and a real one', str_contains($r['body'], 'does not look right'));
    $r = http($su, 'admin/staff.php', ['_csrf' => csrf($page), 'id' => $ids['none'], 'username' => $names['none'], 'display_name' => 'ZZ none', 'email' => "ZZ.2s.None.$tag@Example.com", 'role' => ROLE_EDITOR, 'is_active' => 1]);
    check('saved in lower case', $r['code'] === 302 && Db::value('SELECT email FROM admin_users WHERE id = ?', [$ids['none']]) === "zz.2s.none.$tag@example.com");

    // ---- the super admin: the email code or a recovery code --------------------------
    $clearTries();
    $r = password('super/login.php', $names['su'], $pw);
    check('the super admin is asked for the code too, and offered recovery codes', str_contains($r['body'], 'We have sent a 6-digit code') && str_contains($r['body'], 'recovery codes instead'));
    $r = code($r['jar'], 'super/login.php', strtolower($codes[0]));
    check('a recovery code works instead of the email code', $r['code'] === 302 && str_contains($r['loc'], 'superadmin/'));
    check('kept as such, with how many are left', str_contains((string)(last($names['su'])['note'] ?? ''), 'recovery code; ' . (StaffLogin::RECOVERY_COUNT - 1) . ' left'));
    $r = password('super/login.php', $names['su'], $pw);
    $r = code($r['jar'], 'super/login.php', $codes[0]);
    check('but only once', $r['code'] === 200 && str_contains($r['body'], 'not right'));
    $clearTries();
    for ($i = 1; $i <= 5; $i++) {
        $r = password('super/login.php', $names['su'], "wrong-$i");
    }
    check('five wrong passwords lock the super admin out of this IP', str_contains($r['body'], 'Too many failed attempts'));
    $r = password('super/login.php', $names['su'], $pw);
    check('the right password alone does not get past it', $r['code'] === 200 && str_contains($r['body'], 'Too many failed attempts'));
    $r = password('super/login.php', $names['su'], $pw, 'ABCD-EFGH-JK');
    check('nor with a made-up recovery code', $r['code'] === 200 && str_contains($r['body'], 'recovery code did not match'));
    $r = password('super/login.php', $names['su'], 'still-wrong', $codes[1]);
    check('nor a real recovery code with the wrong password', $r['code'] === 200 && StaffLogin::recoveryLeft($ids['su']) === StaffLogin::RECOVERY_COUNT - 1);
    $r = password('super/login.php', $names['su'], $pw, $codes[1]);
    check('the password with a recovery code gets past the lock, no email code needed', $r['code'] === 302 && str_contains($r['loc'], 'superadmin/'));
    check('and the alert still goes to the super admin', (bool)glob(Mailer::outboxDir() . '/*' . preg_replace('/[^a-z0-9.@_-]/i', '_', $alertTo) . '.eml'));

    // ---- switching off ----------------------------------------------------------------
    $clearTries();
    $su = $r['jar'];
    $set = http($su, 'super/staff_logins.php?tab=settings')['body'];
    $r = http($su, 'super/staff_logins.php', ['_csrf' => csrf($set), 'action' => 'two_step', 'on' => '0']);
    check('switched off from the page', $r['code'] === 302 && !StaffLogin::twoStepOn());
    $r = password('login.php', $names['ed'], $pw);
    check('then the password alone signs in again', $r['code'] === 302 && str_contains($r['loc'], 'editor/'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $in = implode(',', array_fill(0, count($names), '?'));
    Db::run("DELETE FROM staff_logins WHERE username_tried IN ($in)", array_values($names));
    Db::run("DELETE FROM login_attempts WHERE username IN ($in)", array_values($names));
    Db::run('DELETE FROM otp_codes WHERE target LIKE ?', ["zz.2s.%.$tag@example.com"]);
    Db::run('DELETE FROM mail_queue WHERE to_email LIKE ?', ["zz.2s.%.$tag@example.com"]);
    foreach ($ids as $id) {
        Db::run('DELETE FROM staff_recovery_codes WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach (glob(Mailer::outboxDir() . "/*zz.2s.*$tag*") ?: [] as $f) {
        @unlink($f);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
