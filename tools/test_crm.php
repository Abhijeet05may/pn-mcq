<?php
// Enquiries, follow-up and admission (migration 056): an admin writes an
// enquiry (a way to reach the person needed), a note moves it to contacted,
// follow-ups due are listed and counted in the bell, a demo class is booked,
// "lost" needs a reason; a Contact page message becomes one enquiry once;
// admitting makes the student account in the batch, with its password shown
// once, and the parent account, once; an admitted enquiry is never deleted;
// teachers never see enquiries; Retention deletes old ones not admitted;
// erasing the student deletes theirs; the switch closes it.
// Removes everything it made, and puts settings back.
//
//     php tools/test_crm.php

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

check('migration 056 has run here', Enquiry::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$jars = [];
$msg = 0;
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'feature_crm', 'feature_parents'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('feature_crm', '1');
set_setting('feature_parents', '1');
settings_cache(true);
$enqName = static fn(string $x): string => "ZZ Enq $x";

try {
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_cr_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ cr $k", 'role' => $role]);
    }
    $b1 = Batch::save(['name' => "ZZ CR1 $tag", 'is_active' => 1]);
    $batches = [$b1];
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'cr');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_cr_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $ad = $sign('ad');
    $me = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ cr ad'];

    // ---- writing an enquiry -----------------------------------------------------------------------
    $l = http($ad, 'admin/enquiries.php');
    check('the enquiries page opens', $l['code'] === 200 && str_contains($l['body'], 'New enquiry'));
    $add = static fn(array $f) => http($ad, 'admin/enquiries.php', ['_csrf' => csrf($l['body']), 'action' => 'add', 'source' => 'walk_in'] + $f);
    $add(['name' => $enqName('One'), 'phone' => '', 'email' => '']);
    check('an enquiry needs a mobile or an email', !Db::value('SELECT 1 FROM enquiries WHERE name = ?', [$enqName('One')]));
    $r = $add(['name' => $enqName('One'), 'phone' => '9876512345', 'next_follow_up' => date('Y-m-d'), 'note' => 'Asked about the JEE batch fees']);
    $e1 = (int)Db::value('SELECT id FROM enquiries WHERE name = ?', [$enqName('One')]);
    check('an enquiry is saved, its note on the story', $e1 > 0 && str_contains($r['loc'], 'enquiry.php?id=' . $e1) && count(Enquiry::notes($e1)) === 1);
    check('a note moves it to contacted', Enquiry::find($e1)['status'] === 'contacted');
    $e2 = Enquiry::create($me, ['name' => $enqName('Two'), 'email' => "zz.enq.$tag@example.com", 'source' => 'phone']);
    check('without a note it stays new', Enquiry::find($e2)['status'] === 'new');
    $t = $sign('t');
    check('a teacher never sees enquiries', http($t, 'admin/enquiries.php')['code'] !== 200);

    // ---- following up ----------------------------------------------------------------------------------
    check('a follow-up due today is listed', in_array($e1, array_map('intval', array_column(Enquiry::list('due'), 'id')), true) && Enquiry::dueCount() >= 1);
    $c = curl_init(BASE . 'qbank/notices.php');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEFILE => $ad, CURLOPT_HTTPHEADER => ['Accept: application/json', 'Sec-Fetch-Dest: empty']]);
    $bell = json_decode((string)curl_exec($c), true);
    check('the bell counts follow-ups due', in_array('Follow-ups due', array_column($bell['items'] ?? [], 'title'), true));
    $ep = http($ad, "admin/enquiry.php?id=$e1");
    check('the enquiry page opens', $ep['code'] === 200 && str_contains($ep['body'], 'Asked about the JEE batch fees') && str_contains($ep['body'], 'Admit'));
    http($ad, "admin/enquiry.php?id=$e1", ['_csrf' => csrf($ep['body']), 'action' => 'status', 'status' => 'lost', 'lost_reason' => '']);
    check('lost needs a reason', Enquiry::find($e1)['status'] === 'contacted');
    $demo = date('Y-m-d\TH:i', strtotime('+2 days 16:00'));
    http($ad, "admin/enquiry.php?id=$e1", ['_csrf' => csrf($ep['body']), 'action' => 'status', 'status' => 'demo', 'demo_at' => $demo]);
    $x = Enquiry::find($e1);
    check('a demo class is booked, the follow-up moves to it', $x['status'] === 'demo' && $x['next_follow_up'] === substr($demo, 0, 10)
        && str_contains((string)Enquiry::notes($e1)[0]['body'], 'Demo class'));
    http($ad, "admin/enquiry.php?id=$e1", ['_csrf' => csrf($ep['body']), 'action' => 'note', 'kind' => 'call', 'body' => 'Coming with father on Saturday']);
    check('a call is noted', Enquiry::notes($e1)[0]['kind'] === 'call');

    // ---- from the Contact page ----------------------------------------------------------------------------
    $msg = Db::insert('contact_messages', ['topic' => array_key_first(ContactMessage::TOPICS), 'name' => $enqName('Three'), 'email' => "zz.cmsg.$tag@example.com",
        'phone' => '9876500000', 'message' => 'Do you have a NEET batch on weekends?', 'status' => 'new', 'ip_address' => '127.0.0.1']);
    $ms = http($ad, 'admin/messages.php');
    check('a message offers to become an enquiry', str_contains($ms['body'], 'Make it an enquiry'));
    http($ad, 'admin/enquiries.php', ['_csrf' => csrf($ms['body']), 'action' => 'from_message', 'message_id' => $msg]);
    $e3 = (int)Db::value('SELECT id FROM enquiries WHERE contact_message_id = ?', [$msg]);
    check('the message becomes an enquiry, with its words', $e3 > 0 && Enquiry::find($e3)['source'] === 'contact_form' && str_contains((string)Enquiry::notes($e3)[0]['body'], 'weekends'));
    check('only once', Enquiry::fromMessage($me, $msg) === $e3 && (int)Db::value('SELECT COUNT(*) FROM enquiries WHERE contact_message_id = ?', [$msg]) === 1);

    // ---- admission ------------------------------------------------------------------------------------------
    $ep = http($ad, "admin/enquiry.php?id=$e1");
    http($ad, "admin/enquiry.php?id=$e1", ['_csrf' => csrf($ep['body']), 'action' => 'admit', 'batch_id' => 0, 'roll_no' => "ZZCR{$TAG}1"]);
    check('admission needs a batch', Enquiry::find($e1)['status'] === 'demo');
    http($ad, "admin/enquiry.php?id=$e1", ['_csrf' => csrf($ep['body']), 'action' => 'admit', 'batch_id' => $b1, 'roll_no' => "ZZCR{$TAG}1",
        'relation' => 'father', 'parent_name' => 'ZZ Enq Father', 'parent_email' => "zz.enqp.$tag@example.com"]);
    $x = Enquiry::find($e1);
    $sid = (int)($x['student_id'] ?? 0);
    check('admitted: the student account is made in the batch', $x['status'] === 'admitted' && $sid > 0 && in_array($b1, Batch::idsOf($sid), true)
        && Db::value('SELECT roll_no FROM students WHERE id = ?', [$sid]) === "ZZCR{$TAG}1");
    $shown = http($ad, "admin/enquiry.php?id=$e1");
    $again = http($ad, "admin/enquiry.php?id=$e1");
    check('its password is shown once', str_contains($shown['body'], 'password <b>') && !str_contains($again['body'], 'password <b>'));
    check('and the parent account', ($g = Guardian::forStudent($sid)) && $g[0]['email'] === "zz.enqp.$tag@example.com" && $g[0]['relation'] === 'father');
    check('the admission is in the staff log', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'enquiry.admit' AND staff_id = ?", [$staff['ad']]));
    $threw = false;
    try {
        Enquiry::admit($me, $e1, ['batch_id' => $b1, 'roll_no' => "ZZCR{$TAG}2"]);
    } catch (InvalidArgumentException $ex) {
        $threw = true;
    }
    check('an enquiry is admitted once', $threw);
    $threw = false;
    try {
        Enquiry::delete($me, $e1);
    } catch (InvalidArgumentException $ex) {
        $threw = true;
    }
    check('an admitted enquiry is never deleted', $threw && Enquiry::find($e1));
    Enquiry::setStatus($me, $e2, 'lost', ['lost_reason' => 'Joined another institute']);
    check('a lost one shows its reason', Enquiry::find($e2)['lost_reason'] === 'Joined another institute');

    // ---- clean-up -------------------------------------------------------------------------------------------
    // Only this test's rows are made old: the real cut-off then touches nothing else here.
    Db::run('UPDATE enquiries SET updated_at = NOW() - INTERVAL 3 YEAR WHERE id IN (?, ?, ?)', [$e1, $e2, $e3]);
    $gone = Enquiry::purgeOld(date('Y-m-d H:i:s', strtotime('-' . Privacy::ENQUIRY_MONTHS . ' months')));
    check('Retention deletes old enquiries not admitted, never an admitted one', $gone >= 2 && !Enquiry::find($e2) && !Enquiry::find($e3) && Enquiry::find($e1));
    MyData::erase($sid);
    check('erasing the student deletes the enquiry they came from', !Enquiry::find($e1));

    set_setting('feature_crm', '0');
    settings_cache(true);
    check('switched off, the pages are gone', http($ad, 'admin/enquiries.php')['code'] === 404 && !str_contains(http($ad, 'admin/messages.php')['body'], 'Make it an enquiry'));
    set_setting('feature_crm', '1');
    settings_cache(true);
} finally {
    Db::run('DELETE FROM enquiries WHERE name LIKE ?', ['ZZ Enq %']);
    if ($msg) {
        Db::run('DELETE FROM contact_messages WHERE id = ?', [$msg]);
    }
    foreach (Db::all('SELECT id FROM students WHERE roll_no LIKE ?', ["ZZCR$TAG%"]) as $s) {
        Db::run('DELETE FROM parent_students WHERE student_id = ?', [$s['id']]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$s['id']]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$s['id']]);
    }
    Db::run('DELETE FROM parents WHERE email = ?', ["zz.enqp.$tag@example.com"]);
    foreach ($batches as $id) {
        Db::run('DELETE FROM student_batches WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_cr_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
