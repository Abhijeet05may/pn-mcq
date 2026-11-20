<?php
// Staff sign-in history, the lock and the alert emails (lib/StaffLogin.php,
// lib/Auth.php, migration 039), over HTTP: every try is kept with its IP
// and never its password; a sign-in emails the super admin's address, with
// "New IP" the first time; five wrong passwords lock an editor's account
// for thirty minutes, from anywhere, even against the right password, until
// the super admin unlocks it; a super admin is locked from the failing IP
// only, never by their username from elsewhere; unknown usernames are summed
// up once an hour; deleting history is itself recorded.
// Mail goes to the outbox file (logs/mail-outbox/). Restores its settings
// and removes its accounts, rows and files.
//
//     php tools/test_staff_logins.php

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
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Mobile Safari/537.36']);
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
/** Sign in through the page; a fresh jar each time. */
function signIn(string $page, string $u, string $pw): array
{
    $jar = (string)tempnam(sys_get_temp_dir(), 'sg');
    $h = http($jar, $page)['body'];
    $r = http($jar, $page, ['_csrf' => csrf($h), 'username' => $u, 'password' => $pw]);
    $r['jar'] = $jar;
    return $r;
}
function rows(string $u): array
{
    return Db::all('SELECT * FROM staff_logins WHERE username_tried = ? ORDER BY id', [$u]);
}
function lastResult(string $u): string
{
    return (string)Db::value('SELECT result FROM staff_logins WHERE username_tried = ? ORDER BY id DESC LIMIT 1', [$u]);
}
/** Alert emails written to the outbox since the test began, newest last. */
function alerts(string $to, int $since): array
{
    $out = [];
    foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $to) . '.eml') ?: [] as $f) {
        if (filemtime($f) >= $since) {
            // Headers as written, then each base64 part decoded after them.
            $raw = (string)file_get_contents($f);
            preg_match_all('/base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $parts);
            foreach ($parts[1] as $b) {
                $raw .= "\n" . base64_decode(preg_replace('/\s+/', '', $b));
            }
            $out[$f] = $raw;
        }
    }
    ksort($out);
    return array_values($out);
}
/** Mail is sent after the page; give the server a moment. */
function settle(): void
{
    usleep(400000);
}

$tag = bin2hex(random_bytes(3));
$alertTo = "zz.alert.$tag@example.com";
$keys = ['staff_alert_email', 'mail_driver', 'mail_host', 'staff_digest_sent_at', 'staff_digest_last_id', 'staff_2step'];
$saved = [];
foreach ($keys as $k) {
    $saved[$k] = get_setting($k);
}
$pw = 'Zz#' . bin2hex(random_bytes(4));
$names = ['ed' => "zz_sg_ed_$tag", 'ad' => "zz_sg_ad_$tag", 'su' => "zz_sg_su_$tag", 'off' => "zz_sg_off_$tag"];
$ids = [];
$unknown = "zz_sg_nobody_$tag";
$t0 = time() - 1;

// Mail set up on this machine is put aside (restored at the end): messages go to the outbox file.
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
set_setting('staff_alert_email', $alertTo);
// The email code has its own test (test_staff_2step_http.php); this one signs in with the password alone.
set_setting('staff_2step', '0');
Notify::$allowExampleDomains = true;
$clearTries = static function () use ($names, $unknown): void {
    Db::run('DELETE FROM login_attempts WHERE username IN (?, ?, ?, ?, ?)', [...array_values($names), $unknown]);
};

try {
    foreach (['ed' => ROLE_EDITOR, 'ad' => ROLE_ADMIN, 'su' => ROLE_SUPER, 'off' => ROLE_EDITOR] as $k => $role) {
        $ids[$k] = Db::insert('admin_users', ['username' => $names[$k], 'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
            'display_name' => 'ZZ ' . $k, 'role' => $role, 'is_active' => $k === 'off' ? 0 : 1]);
    }

    // ---- a sign-in is kept and emailed --------------------------------------------
    $r = signIn('login.php', $names['ed'], $pw);
    check('an editor signs in', $r['code'] === 302 && str_contains($r['loc'], 'editor/'), $r['loc']);
    $row = rows($names['ed'])[0] ?? [];
    check('the sign-in is kept: account, result, page, IP, device', ($row['result'] ?? '') === 'ok' && (int)$row['admin_user_id'] === $ids['ed']
        && $row['door'] === 'staff' && $row['ip_address'] !== '' && str_contains((string)$row['user_agent'], 'Android'));
    check('the first sign-in from an IP is marked new', (int)($row['new_ip'] ?? 0) === 1);
    settle();
    $mail = alerts($alertTo, $t0);
    check('the super admin\'s address is emailed at the sign-in', count($mail) === 1 && str_contains($mail[0], $names['ed']) && str_contains($mail[0], 'signed in'), (string)count($mail));
    check('the email gives the time, IP, device and page', isset($mail[0]) && str_contains($mail[0], 'When: ') && str_contains($mail[0], 'IP address: ' . $row['ip_address'])
        && str_contains($mail[0], 'Chrome on Android') && str_contains($mail[0], 'staff (login.php)'));
    check('and says New IP the first time', isset($mail[0]) && str_contains($mail[0], 'Subject: New IP:'));
    $r = signIn('login.php', $names['ed'], $pw);
    settle();
    $mail = alerts($alertTo, $t0);
    check('a second sign-in from the same IP is not new', (int)Db::value("SELECT new_ip FROM staff_logins WHERE username_tried = ? AND result = 'ok' ORDER BY id DESC LIMIT 1", [$names['ed']]) === 0
        && count($mail) === 2 && !str_contains($mail[1], 'Subject: New IP:'));

    // ---- five wrong passwords lock an editor's account ------------------------------
    $wrong = 'Wr0ng-' . $tag;
    for ($i = 1; $i <= 4; $i++) {
        $r = signIn('login.php', $names['ed'], $wrong . $i);
    }
    check('four wrong passwords: kept, not yet locked', lastResult($names['ed']) === 'wrong_password' && Db::value('SELECT locked_until FROM admin_users WHERE id = ?', [$ids['ed']]) === null);
    $r = signIn('login.php', $names['ed'], $wrong . '5');
    $until = (string)Db::value('SELECT locked_until FROM admin_users WHERE id = ?', [$ids['ed']]);
    check('the fifth locks the account for thirty minutes', $until !== '' && abs(strtotime($until) - time() - 1800) < 60, $until);
    check('and says to contact the super admin', str_contains($r['body'], 'contact the super admin'));
    check('the lock is kept in the history', lastResult($names['ed']) === 'lock_set');
    settle();
    $mail = alerts($alertTo, $t0);
    check('the lock is emailed', str_contains((string)end($mail), 'Subject: Locked: ZZ ed'));
    // From somewhere else: the account lock is not the IP's.
    $clearTries();
    $r = signIn('login.php', $names['ed'], $pw);
    check('locked: the right password is refused too', $r['code'] === 200 && str_contains($r['body'], 'locked for') && lastResult($names['ed']) === 'locked');
    $all = json_encode(Db::all('SELECT * FROM staff_logins WHERE username_tried = ?', [$names['ed']]));
    check('no password is stored, wrong or right', !str_contains((string)$all, $wrong) && !str_contains((string)$all, $pw));
    check('the throttle table keeps no password either', !str_contains((string)json_encode(Db::all('SELECT * FROM login_attempts')), $wrong));

    StaffLogin::unlock($ids['ed'], ['id' => $ids['su'], 'name' => 'ZZ su']);
    check('the super admin unlocks it at once', Db::value('SELECT locked_until FROM admin_users WHERE id = ?', [$ids['ed']]) === null
        && lastResult($names['ed']) === 'unlocked' && str_contains((string)Db::value("SELECT note FROM staff_logins WHERE username_tried = ? ORDER BY id DESC LIMIT 1", [$names['ed']]), 'ZZ su'));
    $r = signIn('login.php', $names['ed'], $pw);
    check('and the editor signs in again', $r['code'] === 302 && lastResult($names['ed']) === 'ok');
    check('an unlock starts the count again', StaffLogin::failuresSince($ids['ed']) === 0);

    // ---- other results --------------------------------------------------------------
    $clearTries();
    $r = signIn('login.php', $unknown, 'whatever');
    $u = rows($unknown)[0] ?? [];
    check('an unknown username is kept as typed, with no account', ($u['result'] ?? '') === 'no_account' && $u['admin_user_id'] === null && $u['username_tried'] === $unknown);
    signIn('login.php', $names['off'], $pw);
    check('a switched-off account is kept as such', lastResult($names['off']) === 'disabled');
    signIn('super/login.php', $names['ad'], $pw);
    check('an admin at the super admin page: wrong page', lastResult($names['ad']) === 'wrong_door');

    // ---- a super admin: this IP only ------------------------------------------------
    $clearTries();
    for ($i = 1; $i <= 5; $i++) {
        $r = signIn('super/login.php', $names['su'], $wrong . $i);
    }
    check('five wrong: the super admin is locked from this IP', str_contains($r['body'], 'Too many failed attempts') && lastResult($names['su']) === 'lock_set'
        && str_contains((string)Db::value("SELECT note FROM staff_logins WHERE username_tried = ? ORDER BY id DESC LIMIT 1", [$names['su']]), 'this IP'));
    check('but the account itself is not locked', Db::value('SELECT locked_until FROM admin_users WHERE id = ?', [$ids['su']]) === null);
    settle();
    $mail = alerts($alertTo, $t0);
    check('that lock is emailed too', str_contains((string)end($mail), 'Subject: Locked: ZZ su'));
    $clearTries();
    // Twenty-five wrong tries from elsewhere: an editor's name is locked everywhere, a super admin's never.
    foreach ([$names['ed'], $names['su']] as $n) {
        for ($i = 0; $i < 25; $i++) {
            Db::insert('login_attempts', ['username' => $n, 'ip_address' => '198.51.100.' . ($i + 1)]);
        }
    }
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    check('a username tried from many IPs locks an editor everywhere', Auth::lockSecondsLeft($names['ed']) > 0);
    check('but never the super admin, who still gets in from their own IP', Auth::lockSecondsLeft($names['su']) === 0);
    unset($_SERVER['REMOTE_ADDR']);
    $clearTries();
    $r = signIn('super/login.php', $names['su'], $pw);
    check('the super admin signs in, and that is kept too', $r['code'] === 302 && lastResult($names['su']) === 'ok' && rows($names['su'])[count(rows($names['su'])) - 1]['door'] === 'super');

    // ---- unknown usernames: one email an hour ----------------------------------------
    set_setting('staff_digest_sent_at', '0');
    set_setting('staff_digest_last_id', (string)((int)Db::value("SELECT MIN(id) FROM staff_logins WHERE username_tried = ?", [$unknown]) - 1));
    $n = StaffLogin::queueUnknownDigest();
    $q = Db::one("SELECT * FROM mail_queue WHERE to_email = ? AND kind = 'staff_alert' ORDER BY id DESC LIMIT 1", [$alertTo]);
    check('unknown usernames are summed up in one queued email', $n >= 1 && $q !== null && str_contains((string)$q['body_text'], $unknown), (string)$n);
    signIn('login.php', $unknown, 'again');
    check('not again within the hour', StaffLogin::queueUnknownDigest() === 0);

    // ---- reading ---------------------------------------------------------------------
    $acc = array_values(array_filter(StaffLogin::accounts(), static fn($a) => (int)$a['id'] === $ids['ed']))[0] ?? [];
    check('an account\'s figures: sign-ins, failures, IPs', (int)($acc['signins'] ?? 0) === 3 && (int)$acc['fails30'] === 5 && (int)$acc['ips'] === 1 && $acc['last_ip'] !== '');
    $h = StaffLogin::history($ids['ed'], ['result' => 'failed'], 1);
    check('history filters to the failures', $h['total'] >= 6 && !array_filter($h['rows'], static fn($x) => $x['result'] === 'ok'));
    $ip = (string)$row['ip_address'];
    $byIp = StaffLogin::history('any', ['ip' => $ip], 1);
    check('one IP across every account', count(array_unique(array_column($byIp['rows'], 'username_tried'))) >= 3);
    check('a device is named from its browser', StaffLogin::device('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36 Edg/130.0') === 'Edge on Windows');

    // ---- the page (super admin only) ----------------------------------------------------
    $clearTries();
    $su = signIn('super/login.php', $names['su'], $pw)['jar'];
    $pg = http($su, 'super/staff_logins.php');
    check('the super admin opens Staff security', $pg['code'] === 200 && str_contains($pg['body'], 'Staff security'));
    check('every account has its own tab', str_contains($pg['body'], 'staff_logins.php?u=' . $ids['ed']) && str_contains($pg['body'], 'staff_logins.php?u=' . $ids['ad'])
        && str_contains($pg['body'], 'staff_logins.php?u=' . $ids['off']));
    check('and it is in the super admin\'s menu', str_contains($pg['body'], 'superadmin/staff_logins.php'));
    $tab = http($su, 'super/staff_logins.php?u=' . $ids['ed'] . '&result=failed')['body'];
    check('an account\'s tab lists its tries with IP and device', str_contains($tab, 'Wrong password') && str_contains($tab, 'Chrome on Android') && str_contains($tab, (string)$row['ip_address']));
    check('and no password', !str_contains($tab, $wrong));
    $un = http($su, 'super/staff_logins.php?tab=unknown')['body'];
    check('Unknown names shows the username typed', str_contains($un, $unknown));
    $byIpPage = http($su, 'super/staff_logins.php?ip=' . rawurlencode((string)$row['ip_address']))['body'];
    check('one IP\'s page names every account tried from it', str_contains($byIpPage, $names['ed']) && str_contains($byIpPage, $names['su']));
    foreach (['ed' => 'login.php', 'ad' => 'login.php'] as $k => $door) {
        $j = signIn($door, $names[$k], $pw)['jar'];
        $o = http($j, 'super/staff_logins.php');
        check('a ' . ($k === 'ed' ? 'editor' : 'admin') . ' cannot open it', $o['code'] === 302 && !str_contains($o['body'], 'Staff security'), (string)$o['code']);
    }
    $t = csrf($pg['body']);
    Db::update('admin_users', ['locked_until' => date('Y-m-d H:i:s', time() + 900)], 'id = ?', [$ids['ad']]);
    $o = http($su, 'super/staff_logins.php?u=' . $ids['ad']);
    check('a locked account shows Unlock', str_contains($o['body'], 'Unlock now'));
    http($su, 'super/staff_logins.php', ['_csrf' => $t, 'action' => 'unlock', 'id' => $ids['ad'], 'back' => 'u=' . $ids['ad']]);
    check('Unlock opens it and records who', Db::value('SELECT locked_until FROM admin_users WHERE id = ?', [$ids['ad']]) === null
        && lastResult($names['ad']) === 'unlocked' && str_contains((string)Db::value("SELECT note FROM staff_logins WHERE username_tried = ? ORDER BY id DESC LIMIT 1", [$names['ad']]), 'ZZ su'));
    $o = http($su, 'super/staff_logins.php', ['_csrf' => $t, 'action' => 'alert_email', 'email' => 'not an email']);
    check('a bad alert email is refused', str_contains($o['body'], 'not an email') && get_setting('staff_alert_email') === $alertTo);
    $o = http($su, 'super/staff_logins.php', ['_csrf' => $t, 'action' => 'purge', 'who' => (string)$ids['ad'], 'range' => 'all', 'confirm' => 'delete']);
    check('deleting needs DELETE typed in capitals', str_contains($o['body'], 'Type DELETE') && rows($names['ad']) !== []);
    $o = http($su, 'super/staff_logins.php', ['_csrf' => $t, 'action' => 'purge', 'who' => (string)$ids['ad'], 'range' => 'all', 'confirm' => 'DELETE', 'back' => 'u=' . $ids['ad']]);
    $p = Db::one("SELECT * FROM staff_log_purges WHERE scope LIKE ? ORDER BY id DESC LIMIT 1", ['%' . $names['ad'] . '%']);
    check('with it, one account\'s history goes, and the deletion is recorded with the name', $o['code'] === 302 && rows($names['ad']) === [] && $p !== null && $p['by_name'] === 'ZZ su');
    Db::run('DELETE FROM staff_log_purges WHERE id = ?', [(int)($p['id'] ?? 0)]);
    $set = http($su, 'super/staff_logins.php?tab=settings')['body'];
    check('Settings shows the alert email and the deletions', str_contains($set, e($alertTo)) && str_contains($set, 'Deletions'));
    $adm = http($su, 'super/admins.php')['body'];
    check('the Admins page shows the last sign-in\'s IP', str_contains($adm, 'staff_logins.php?ip=' . rawurlencode((string)$row['ip_address'])));
    Db::update('admin_users', ['locked_until' => date('Y-m-d H:i:s', time() + 900)], 'id = ?', [$ids['ed']]);
    $dash = http($su, 'super/index.php');
    check('the dashboard counts staff sign-ins and names who is locked', str_contains($dash['body'], 'Staff sign-ins, last 24 hours') && str_contains($dash['body'], 'ZZ ed'));
    http($su, 'super/index.php', ['_csrf' => csrf($dash['body']), 'action' => 'unlock', 'id' => $ids['ed']]);
    check('and unlocks from there', Db::value('SELECT locked_until FROM admin_users WHERE id = ?', [$ids['ed']]) === null);

    // ---- deleting history is recorded ------------------------------------------------
    $before = count(rows($names['ed']));
    $gone = StaffLogin::purge($ids['ed'], null, ['id' => $ids['su'], 'name' => "ZZ purge $tag"]);
    $p = Db::one('SELECT * FROM staff_log_purges WHERE by_name = ?', ["ZZ purge $tag"]);
    check('one account\'s history is deleted, and the deletion recorded', $gone === $before && rows($names['ed']) === []
        && $p !== null && (int)$p['rows_deleted'] === $before && str_contains((string)$p['scope'], $names['ed']));
    $threw = false;
    try { StaffLogin::purge('all', 'yesterday', ['name' => 'x']); } catch (RuntimeException $e) { $threw = true; }
    check('a date that is not a date is refused', $threw);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $all = [...array_values($names), $unknown];
    $in = implode(',', array_fill(0, count($all), '?'));
    Db::run("DELETE FROM staff_logins WHERE username_tried IN ($in)", $all);
    Db::run("DELETE FROM login_attempts WHERE username IN ($in)", $all);
    Db::run('DELETE FROM staff_log_purges WHERE by_name = ?', ["ZZ purge $tag"]);
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$alertTo]);
    foreach ($ids as $id) {
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach (glob(Mailer::outboxDir() . "/*zz.alert.$tag*") ?: [] as $f) {
        @unlink($f);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
