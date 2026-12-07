<?php
// Teacher users, 1.87.0: Help & support. In the menu; the call, WhatsApp
// (with the teacher's name and email written in), email and address come
// from the settings and each hides when empty; a message goes in with the
// account's name, email and mobile whatever the form says, only on a teacher
// topic, with the Contact page's checks and limits; a receipt is emailed; the
// admin's inbox marks it "Teacher account" and an editor never opens it; the
// teacher sees its state; the public form never takes a teacher topic; the
// Contact feature off hides the form; the download carries the messages and
// deleting the account deletes them. Removes everything it made and puts the
// settings back.
//
//     php tools/test_tutor_support.php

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
function http(string $jar, string $p, $post = null): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post)) {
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

$tag = strtolower(bin2hex(random_bytes(3)));
$email = "zz.su.$tag@example.com";
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$jars = [];
$tid = 0;
$saved = [];
foreach (['tutors_enabled', 'mail_driver', 'mail_host', 'staff_2step', 'staff_alert_email', 'feature_contact',
          'contact_phone', 'contact_whatsapp', 'contact_email', 'legal_address', 'staff_digest_to'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('tutors_enabled', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('feature_contact', '1');
set_setting('contact_phone', '98765 43210');
set_setting('contact_whatsapp', '919876543210');
set_setting('contact_email', "office.$tag@example.com");
set_setting('legal_address', "12 Test Road\nNew Delhi");
set_setting('staff_digest_to', '');
settings_cache(true);
Notify::$allowExampleDomains = true;

try {
    foreach (['admin' => ROLE_ADMIN, 'editor' => ROLE_EDITOR] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_su_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ su $k", 'role' => $role]);
    }
    $tid = Tutor::create($email, ['name' => 'Ritu Verma', 'phone' => '9811122233', 'institute_name' => "ZZ Ritu $tag", 'consent' => 1]);
    Db::update('tutors', ['phone' => '9811122233'], 'id = ?', [$tid]);

    $t = (string)tempnam(sys_get_temp_dir(), 'su');
    $jars[] = $t;
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($email)]);

    // ---- the page --------------------------------------------------------------------------------------
    $home = http($t, 'tutor/index.php');
    check('Help & support is in the teacher\'s menu', str_contains($home['body'], 'tutor/support.php') && str_contains($home['body'], 'Help &amp; support'));
    $p = http($t, 'tutor/support.php');
    $b = $p['body'];
    check('the page opens with the form and the teacher topics', $p['code'] === 200 && str_contains($b, 'name="topic" value="tutor_plan"') && str_contains($b, 'name="message"')
        && !str_contains($b, 'value="general"'));
    check('call, email and address come from the settings', str_contains($b, 'href="tel:9876543210"') && str_contains($b, "mailto:office.$tag@example.com")
        && str_contains($b, '12 Test Road') && str_contains($b, 'google.com/maps/search'));
    preg_match('#https://wa\.me/919876543210\?text=([^"]+)"#', $b, $wa);
    $waText = rawurldecode(html_entity_decode($wa[1] ?? '', ENT_QUOTES));
    check('WhatsApp opens with the teacher\'s name and email written in', $waText !== '' && str_contains($waText, 'Ritu Verma') && str_contains($waText, $email), $waText);
    check('the form says who it is from, with the account\'s mobile', str_contains($b, $email) && str_contains($b, '+91 9811122233'));

    // ---- sending ---------------------------------------------------------------------------------------
    $count = static fn(): int => (int)Db::value('SELECT COUNT(*) FROM contact_messages WHERE email = ?', [$email]);
    $r = http($t, 'tutor/support.php', ['_csrf' => csrf($b), 'topic' => 'general', 'message' => 'A long enough message about something.']);
    check('a topic of the public form is refused', $count() === 0 && str_contains($r['body'], 'Choose what your message is about'));
    $r = http($t, 'tutor/support.php', ['_csrf' => csrf($b), 'topic' => 'tutor_plan', 'message' => 'short']);
    check('a message too short is refused and kept in the box', $count() === 0 && str_contains($r['body'], 'Write a little more') && str_contains($r['body'], '>short</textarea>'));
    $r = http($t, 'tutor/support.php', ['_csrf' => csrf($b), 'topic' => 'tutor_plan', 'message' => "My plan shows ended but I paid today.\nPlease check.",
        'name' => 'Someone Else', 'email' => 'other@example.com', 'phone' => '9000000000']);
    $row = (array)Db::one('SELECT * FROM contact_messages WHERE email = ? ORDER BY id DESC LIMIT 1', [$email]);
    check('a message is stored on the teacher topic, back to their messages', $r['code'] === 302 && str_contains($r['loc'], 'tutor/support.php') && ($row['topic'] ?? '') === 'tutor_plan');
    check('with the account\'s name, email and mobile, never the form\'s', ($row['name'] ?? '') === 'Ritu Verma' && ($row['phone'] ?? '') === '9811122233'
        && !Db::value("SELECT 1 FROM contact_messages WHERE email = 'other@example.com' AND name = 'Someone Else'"));
    // The web server never queues mail to example.com, so the emails are checked from here.
    $cliId = ContactMessage::submitTutor((array)Tutor::find($tid), 'tutor_technical', 'Checking the emails from the command line.');
    check('a receipt is emailed to the teacher', (bool)Db::value("SELECT 1 FROM mail_queue WHERE kind = 'contact_receipt' AND to_email = ? AND ref = ?", [$email, 'contact:' . $cliId]));
    check('and the office is told, saying it is a teacher account', (bool)Db::value("SELECT 1 FROM mail_queue WHERE kind = 'contact_staff' AND to_email = ? AND ref = ? AND body_text LIKE '%teacher account%'",
        ["office.$tag@example.com", 'contact:' . $cliId]));
    $p = http($t, 'tutor/support.php');
    check('their messages list it as sent', str_contains($p['body'], 'My plan shows ended') && str_contains($p['body'], 'tsu-pill is-new') && str_contains($p['body'], 'Your message is sent'));

    // ---- the public form never takes a teacher topic ---------------------------------------------------
    $refused = false;
    try {
        ContactMessage::submit(['name' => 'Ritu Verma', 'email' => $email, 'phone' => '', 'topic' => 'tutor_plan', 'message' => 'From the public form, ten letters.']);
    } catch (RuntimeException $e) {
        $refused = str_contains($e->getMessage(), 'Choose what your message is about');
    }
    check('the public Contact form refuses a teacher topic', $refused && $count() === 2);

    // ---- staff -----------------------------------------------------------------------------------------
    $signIn = static function (string $user) use (&$jars, $pw): string {
        $j = (string)tempnam(sys_get_temp_dir(), 'su');
        $jars[] = $j;
        $h = http($j, 'login.php')['body'];
        http($j, 'login.php', ['_csrf' => csrf($h), 'username' => $user, 'password' => $pw]);
        return $j;
    };
    $a = $signIn("zz_su_admin_$tag");
    $in = http($a, 'admin/messages.php?id=' . (int)$row['id']);
    check('the admin\'s inbox shows it, marked Teacher account', $in['code'] === 200 && str_contains($in['body'], 'My plan shows ended')
        && str_contains($in['body'], '>Teacher account</span>') && str_contains($in['body'], 'Teacher account: My plan and payment'));
    check('opening it marks it read, and the teacher sees that', Db::value('SELECT status FROM contact_messages WHERE id = ?', [$row['id']]) === 'read'
        && str_contains(http($t, 'tutor/support.php')['body'], 'tsu-pill is-read'));
    http($a, 'admin/messages.php?to=replied', ['_csrf' => csrf($in['body']), 'id' => $row['id'], 'action' => 'status', 'status_filter' => 'all']);
    check('marked replied, the teacher is told to look in their email', str_contains(http($t, 'tutor/support.php')['body'], 'tsu-pill is-replied'));
    $e = $signIn("zz_su_editor_$tag");
    $er = http($e, 'admin/messages.php');
    check('an editor never opens the inbox', $er['code'] !== 200 && !str_contains($er['body'], 'My plan shows ended'));

    // ---- the limit per connection ----------------------------------------------------------------------
    $ip = (string)$row['ip_address'];
    $before = (int)Db::value('SELECT COUNT(*) FROM contact_messages WHERE ip_address = ? AND created_at >= NOW() - INTERVAL 1 HOUR', [$ip]);
    for ($i = $before; $i < ContactMessage::PER_HOUR; $i++) {
        Db::insert('contact_messages', ['topic' => 'tutor_other', 'name' => 'ZZ filler', 'email' => $email, 'message' => 'filler message', 'ip_address' => $ip]);
    }
    $n = $count();
    $r = http($t, 'tutor/support.php', ['_csrf' => csrf($b), 'topic' => 'tutor_other', 'message' => 'One more message past the limit.']);
    check('past the hour\'s limit a message is refused', $count() === $n && str_contains($r['body'], 'Many messages have come from this connection'));

    // ---- details empty, and the Contact feature off ----------------------------------------------------
    foreach (['contact_phone', 'contact_whatsapp', 'contact_email', 'legal_address'] as $k) {
        set_setting($k, '');
    }
    $p = http($t, 'tutor/support.php');
    check('with no details set, no call, WhatsApp or email shows, and the page says so', !str_contains($p['body'], 'href="tel:') && !str_contains($p['body'], 'wa.me/')
        && !str_contains($p['body'], 'mailto:office') && str_contains($p['body'], 'has not added a phone number'));
    set_setting('feature_contact', '0');
    $p = http($t, 'tutor/support.php');
    $n = $count();
    http($t, 'tutor/support.php', ['_csrf' => csrf($p['body']), 'topic' => 'tutor_other', 'message' => 'Sent while the feature is off.']);
    check('with the Contact feature off the form is gone and nothing is stored', $p['code'] === 200 && !str_contains($p['body'], 'name="message"') && $count() === $n);
    set_setting('feature_contact', '1');

    // ---- their data ------------------------------------------------------------------------------------
    $ex = Tutor::export($tid);
    check('the download carries their messages', count($ex['support_messages'] ?? []) === $count() && !isset($ex['support_messages'][0]['staff_note']));
    Tutor::deleteSelf($tid);
    check('deleting the account deletes their messages', $count() === 0 && !Tutor::find($tid));
} finally {
    foreach (Db::all('SELECT id FROM tutors WHERE email = ?', [$email]) as $r0) {
        Db::run('DELETE FROM tutors WHERE id = ?', [$r0['id']]);
    }
    Db::run('DELETE FROM contact_messages WHERE email = ?', [$email]);
    Db::run('DELETE FROM consents WHERE email = ?', [$email]);
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$email]);
    Db::run('DELETE FROM mail_queue WHERE to_email IN (?, ?)', [$email, "office.$tag@example.com"]);
    foreach ([$email, "office.$tag@example.com"] as $addr) {
        foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $addr) . '.eml') ?: [] as $fl) {
            @unlink($fl);
        }
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach (['admin', 'editor'] as $k) {
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_su_{$k}_$tag"]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    settings_cache(true);
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
