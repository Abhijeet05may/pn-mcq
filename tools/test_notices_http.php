<?php
// The staff bell (lib/Notices.php, qbank/notices.php, qbank/notifications.php,
// migration 040), over HTTP: each role is shown its own news (an editor
// the question bank only and never a student's name; an admin also new
// users, doubts, messages and payments; the super admin also staff
// sign-ins, locks and failed email); opening it marks all read (POST
// with the token only) and anything newer counts again; a feature
// switched off shows nothing; a signed-out request gets 401 JSON; every
// staff page carries the bell. Removes its rows and restores settings.
//
//     php tools/test_notices_http.php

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
function bell(string $jar): array
{
    $r = http($jar, 'qbank/notices.php');
    $d = json_decode($r['body'], true);
    return is_array($d) ? $d + ['code' => $r['code']] : ['code' => $r['code'], 'items' => [], 'unread' => -1];
}
function has(array $bell, string $needle): bool
{
    foreach ($bell['items'] ?? [] as $i) {
        if (str_contains($i['title'] . ' ' . $i['text'], $needle)) {
            return true;
        }
    }
    return false;
}

$tag = bin2hex(random_bytes(3));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$saved = [];
foreach (['feature_doubts', 'staff_2step', 'staff_alert_email'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
$staff = [];
$rows = ['students' => [], 'payments' => [], 'doubts' => [], 'contact_messages' => [], 'question_reports' => [], 'mail_queue' => [], 'staff_logins' => []];
$student = "ZZ Notice $tag";

try {
    foreach (['ed' => ROLE_EDITOR, 'ad' => ROLE_ADMIN, 'su' => ROLE_SUPER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_nt_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ nt $k", 'role' => $role]);
    }
    $sign = static function (string $k) use ($pw, $tag): string {
        $page = $k === 'su' ? 'super/login.php' : 'login.php';
        $jar = (string)tempnam(sys_get_temp_dir(), 'nt');
        $h = http($jar, $page)['body'];
        http($jar, $page, ['_csrf' => csrf($h), 'username' => "zz_nt_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $jars = ['ed' => $sign('ed'), 'ad' => $sign('ad'), 'su' => $sign('su')];

    // The events, as the site would write them.
    $qid = (int)Db::value('SELECT id FROM questions ORDER BY id LIMIT 1');
    $sid = Db::insert('students', ['roll_no' => 'ZZ' . strtoupper($tag), 'name' => $student, 'password_hash' => 'x', 'email' => "zz.nt.$tag@example.com", 'signup_source' => 'self']);
    $rows['students'][] = $sid;
    $rows['question_reports'][] = Db::insert('question_reports', ['question_id' => $qid, 'reason' => 'answer']);
    $rows['doubts'][] = Db::insert('doubts', ['student_id' => $sid, 'question_id' => $qid, 'body' => "Doubt $tag"]);
    $rows['contact_messages'][] = Db::insert('contact_messages', ['name' => $student, 'message' => "Hello $tag"]);
    $plan = (int)Db::value('SELECT id FROM plans ORDER BY id LIMIT 1');
    if ($plan) {
        $rows['payments'][] = Db::insert('payments', ['order_ref' => 'ZZNT' . $tag, 'student_id' => $sid, 'plan_id' => $plan, 'list_paise' => 25000, 'amount_paise' => 25000,
            'gateway' => 'razorpay', 'mode' => 'test', 'status' => 'paid', 'paid_at' => date('Y-m-d H:i:s')]);
    }
    $rows['mail_queue'][] = Db::insert('mail_queue', ['to_email' => "zz.nt.$tag@example.com", 'kind' => 'mail_test', 'via' => 'direct', 'subject' => 'x', 'body_text' => 'x', 'status' => 'failed', 'last_error' => 'boom']);
    StaffLogin::record($staff['ad'], "zz_nt_ad_$tag", 'lock_set', 'staff', 'test');

    // ---- by role -------------------------------------------------------------------------
    $ed = bell($jars['ed']);
    check('an editor\'s bell answers with JSON', $ed['code'] === 200 && isset($ed['unread']));
    check('an editor sees question reports', has($ed, 'Question #' . $qid));
    check('but no student\'s name, doubt, payment or message', !str_contains(json_encode($ed), $student) && !has($ed, 'New doubt') && !has($ed, 'Payment') && !has($ed, 'New message'));
    check('nor staff sign-ins or email', !has($ed, 'signed in') && !has($ed, 'Emails failed') && !has($ed, 'locked'));

    $ad = bell($jars['ad']);
    check('an admin sees new users, doubts and messages', has($ad, "$student made an account") && has($ad, "$student asked about") && has($ad, "$student wrote"));
    check('and payments', !$plan || has($ad, "$student paid"));
    check('and question reports', has($ad, 'Question #' . $qid));
    check('but not staff sign-ins, locks or email', !has($ad, 'signed in from') && !has($ad, 'was locked') && !has($ad, 'Emails failed'));

    $su = bell($jars['su']);
    check('the super admin sees other staff signing in, with the IP', has($su, 'ZZ nt ed (Editor) signed in from') && has($su, 'ZZ nt ad (Admin) signed in from'));
    check('locks and failed email', has($su, 'ZZ nt ad was locked') && has($su, 'could not be sent'));
    check('and everything an admin sees', has($su, "$student made an account"));
    check('each item links to its page', (bool)array_filter($su['items'], static fn($i) => str_contains($i['link'], 'superadmin/staff_logins.php?u=')));
    check('icons are our own SVG', (bool)array_filter($su['items'], static fn($i) => str_starts_with($i['icon'], '<svg')));

    // ---- read and unread ----------------------------------------------------------------------
    check('new items count as unread', $ad['unread'] >= 4, (string)$ad['unread']);
    $r = http($jars['ad'], 'qbank/notices.php', ['_csrf' => 'wrong']);
    // csrf_check() answers 419; Apache, which has no name for 419, sends it as 500.
    $u0 = bell($jars['ad'])['unread'];
    check('marking read needs the token', in_array($r['code'], [419, 500], true) && str_contains($r['body'], 'expired') && $u0 > 0, $r['code'] . ' unread=' . $u0);
    $page = http($jars['ad'], 'admin/dashboard.php')['body'];
    preg_match('/data-csrf="([^"]+)"/', $page, $m);
    check('every staff page carries the bell', str_contains($page, 'id="nt-btn"') && str_contains($page, 'assets/js/notices.js') && !empty($m[1]));
    $r = http($jars['ad'], 'qbank/notices.php', ['_csrf' => $m[1] ?? '']);
    check('opening it marks everything read', $r['code'] === 200 && bell($jars['ad'])['unread'] === 0);
    sleep(1);
    $rows['contact_messages'][] = Db::insert('contact_messages', ['name' => $student, 'message' => "Again $tag"]);
    check('anything newer counts again', bell($jars['ad'])['unread'] === 1);
    $all = http($jars['ad'], 'qbank/notifications.php');
    check('See all lists them and marks them read', $all['code'] === 200 && str_contains($all['body'], e("$student wrote")) && bell($jars['ad'])['unread'] === 0);

    // ---- a feature off, signed out ------------------------------------------------------------
    Features::set('doubts', false);
    check('a feature switched off shows nothing', !has(bell($jars['ad']), 'New doubt'));
    Features::set('doubts', true);
    $out = http((string)tempnam(sys_get_temp_dir(), 'nt'), 'qbank/notices.php');
    check('signed out: 401 JSON, not the sign-in page', $out['code'] === 401 && str_contains($out['body'], 'signed_out'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach (['payments', 'doubts', 'contact_messages', 'question_reports', 'mail_queue', 'students'] as $t) {
        foreach ($rows[$t] as $id) {
            Db::run("DELETE FROM $t WHERE id = ?", [$id]);
        }
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ? OR username_tried = ?', [$id, "zz_nt_{$k}_$tag"]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_nt_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
