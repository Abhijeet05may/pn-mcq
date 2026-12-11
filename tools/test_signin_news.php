<?php
// The window of what is new at sign-in (lib/SignInNews.php, 2.4.0): once per
// sign-in, only with news, the welcome first, "Got it" marks it seen and
// "Later" keeps it, the student's, the parent's and the staff's, the switch.
// Builds its own batch, student, parent and staff; cleans up.
//     php tools/test_signin_news.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}
function http(string $jar, string $path, ?array $post = null, array $headers = []): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $headers]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
    return ['code' => $code, 'loc' => trim($m[1] ?? ''), 'body' => substr($raw, $hs)];
}
function follow(string $jar, array $r): array
{
    for ($i = 0; $i < 4 && $r['loc'] !== ''; $i++) {
        $r = http($jar, ltrim(substr($r['loc'], strpos($r['loc'], '/pn-mcq/') + 8), '/'));
    }
    return $r;
}
function csrf(string $html): string { preg_match('/name="_csrf" value="([^"]+)"/', $html, $m); return $m[1] ?? ''; }
// PHP's own messages ("<b>Notice</b>:  ..."), never an item titled Notice.
function clean(string $html): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>:\s|Uncaught /i', $html); }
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
$window = static fn(string $html): bool => str_contains($html, 'id="signin-news"');
// The window alone: the dashboard shows notices of its own too.
$inWindow = static fn(string $html): string => preg_match('~<dialog class="sn .*?</dialog>~s', $html, $m) ? $m[0] : '';

if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}

// ---- the rules, without a browser
$_SESSION = [];
$items = static fn(): array => [
    ['key' => 'notices', 'title' => 'Notice', 'text' => 'n1', 'at' => '2026-12-10 10:00:00', 'link' => 'student/home.php'],
    ['key' => 'fees', 'title' => 'Fee overdue', 'text' => 'f', 'at' => '2026-12-01 00:00:00', 'link' => 'student/fees.php'],
    ['key' => 'badges', 'title' => 'New badge', 'text' => 'b', 'at' => '2026-12-09 10:00:00', 'link' => 'student/badges.php'],
    ['key' => 'homework', 'title' => 'Homework set', 'text' => 'h', 'at' => '2026-12-08 10:00:00', 'link' => 'student/homework.php'],
    ['key' => 'calendar', 'title' => 'Holiday', 'text' => 'c', 'at' => '2026-12-07 10:00:00', 'link' => 'student/calendar.php'],
    ['key' => 'notices', 'title' => 'Notice', 'text' => 'n2', 'at' => '2026-12-06 10:00:00', 'link' => 'student/home.php'],
    ['key' => 'notices', 'title' => 'Notice', 'text' => 'old', 'at' => '2026-11-20 10:00:00', 'link' => 'student/home.php'],
];
check('not armed: nothing', SignInNews::take('student', $items, null)['items'] === []);
SignInNews::arm('student');
$t = SignInNews::take('student', $items, '2026-11-30 00:00:00');
check('armed: what came after the last look, the fee first, then newest', array_column($t['items'], 'text') === ['f', 'h', 'n1', 'b', 'c'] && $t['more'] === 1, json_encode(array_column($t['items'], 'text')));
check('taken once per sign-in', SignInNews::take('student', $items, null)['items'] === []);
SignInNews::arm('staff');
check('staff news stays newest first', array_column(SignInNews::take('staff', $items, '2026-12-05 00:00:00')['items'], 'text') === ['n1', 'b', 'h', 'c', 'n2']);
SignInNews::arm('parent');
check('nothing new: nothing, and it is used up', SignInNews::take('parent', $items, '2026-12-11 00:00:00')['items'] === [] && empty($_SESSION['signin_news']['parent']));
check('back: a page of this site only', SignInNews::back('admin/dashboard.php', 'x') === 'admin/dashboard.php' && SignInNews::back('https://evil.example/', 'x') === 'x'
    && SignInNews::back('//evil.example', 'x') === 'x' && SignInNews::back('../config/x.php', 'x') === 'x');
check('the switch is a Control Panel feature, on by default', isset(Features::LIST['signin_news']) && SignInNews::on());
$_SESSION = [];

// ---- over HTTP
$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$email = "zz.sn.$tag@example.com";
$batch = $parentId = 0;
$staff = $students = $jars = $notes = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_parents', 'feature_signin_news', 'mail_driver', 'mail_host'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_parents', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
settings_cache(true);
access_open();
$jar = static function () use (&$jars): string {
    $j = (string)tempnam(sys_get_temp_dir(), 'sn');
    $jars[] = $j;
    return $j;
};

try {
    $batch = Batch::save(['name' => "ZZ SN $tag", 'is_active' => 1]);
    $students['A'] = Student::save(0, ['roll_no' => "ZZSN{$TAG}A", 'name' => 'ZZ Sn A', 'batch_id' => $batch, 'is_active' => 1], 'secret123');
    consent_ok($students['A']);
    // Made an hour ago: news counts from when the account was made (2.10.5).
    Db::run('UPDATE students SET created_at = NOW() - INTERVAL 1 HOUR WHERE id = ?', [$students['A']]);
    check('never looked: news counts from when the account was made', SignInNews::since(null, 'student', $students['A']) === (string)Db::value('SELECT created_at FROM students WHERE id = ?', [$students['A']])
        && SignInNews::since('2026-12-01 00:00:00', 'student', $students['A']) === '2026-12-01 00:00:00');
    $staff['ad'] = Db::insert('admin_users', ['username' => "zz_sn_ad_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ sn ad', 'role' => ROLE_ADMIN]);
    $notice = static function (string $title) use ($batch, &$notes): void {
        $notes[] = Db::insert('announcements', ['title' => $title, 'batch_id' => $batch, 'is_active' => 1, 'created_at' => date('Y-m-d H:i:s', time() - 30)]);
    };
    $notice("ZZ first notice $tag");

    $studentIn = static function () use ($jar, $TAG, $students): array {
        // Each sign-in is a new browser: free the device places (Access::deviceLimit()).
        Db::run('DELETE FROM student_sessions WHERE student_id = ?', [$students['A']]);
        $j = $jar();
        $l = http($j, 'student/login.php')['body'];
        http($j, 'student/login.php', captcha_add($j, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZSN{$TAG}A", 'password' => 'secret123']));
        return [$j, follow($j, http($j, 'student/home.php'))['body']];
    };

    // First visit ever: the welcome, not the news; the news on the next visit.
    [$sj, $home] = $studentIn();
    check('student: the first visit is the welcome, not the news', clean($home) && str_contains($home, 'id="welcome"') && !$window($home));
    $home = http($sj, 'student/home.php')['body'];
    check('student: the next visit shows what is new', $window($home) && str_contains($home, "ZZ first notice $tag") && str_contains($home, 'Since you were last here')
        && str_contains($home, '1 new thing for you'), substr(preg_replace('/\s+/', ' ', strip_tags($home)), 0, 300));
    check('student: a notice is not labelled "Notice" twice', !preg_match('/class="sn-kind">Notice</i', $home));
    check('student: once per sign-in', !$window(http($sj, 'student/home.php')['body']));

    // "Later" changes nothing: the next sign-in shows it again.
    [$sj, $home] = $studentIn();
    check('student: "Later" keeps it for the next sign-in', $window($home) && str_contains($home, "ZZ first notice $tag"));
    $bad = http($sj, 'student/news_seen.php', ['back' => 'student/home.php'], ['Accept: application/json']);
    check('student: "Got it" needs the token', $bad['code'] === 403 && Inbox::seenAt('student', $students['A']) === null);
    $seen = http($sj, 'student/news_seen.php', ['_csrf' => csrf($home), 'back' => 'student/home.php'], ['Accept: application/json']);
    check('student: "Got it" marks the inbox seen', $seen['code'] === 200 && str_contains($seen['body'], '"ok":true') && Inbox::seenAt('student', $students['A']) !== null);
    [$sj, $home] = $studentIn();
    check('student: nothing new, no window', clean($home) && !$window($home));
    // The first notice is older than the last look; only the second is news.
    Db::run('UPDATE announcements SET created_at = NOW() - INTERVAL 2 DAY WHERE id = ?', [$notes[0]]);
    Db::run('UPDATE students SET notices_seen_at = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [$students['A']]);
    $notice("ZZ second notice $tag");
    Db::run('UPDATE announcements SET created_at = NOW() WHERE id = ?', [end($notes)]);
    [$sj, $home] = $studentIn();
    check('student: only what came since', str_contains($inWindow($home), "ZZ second notice $tag") && !str_contains($inWindow($home), "ZZ first notice $tag"));
    // Without script the form goes back to the dashboard.
    $plain = http($sj, 'student/news_seen.php', ['_csrf' => csrf($home), 'back' => 'https://evil.example/']);
    check('student: without script, back to the dashboard and never away', $plain['code'] === 302 && str_contains($plain['loc'], '/home') && !str_contains($plain['loc'], 'evil'), $plain['code'] . ' ' . $plain['loc'] . ' ' . substr(strip_tags($plain['body']), 0, 200));

    // ---- staff: the bell's news
    Db::update('admin_users', ['notices_seen_at' => date('Y-m-d H:i:s', time() - 120)], 'id = ?', [$staff['ad']]);
    $qid = (int)Db::value('SELECT id FROM questions ORDER BY id LIMIT 1');
    $report = Db::insert('question_reports', ['question_id' => $qid, 'reason' => 'answer', 'note' => "ZZ sn $tag", 'created_at' => date('Y-m-d H:i:s', time() - 30)]);
    $staffIn = static function () use ($jar, $tag, $pw): array {
        $j = $jar();
        $h = http($j, 'login.php')['body'];
        $r = http($j, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_sn_ad_$tag", 'password' => $pw]);
        return [$j, follow($j, $r)['body']];
    };
    [$aj, $dash] = $staffIn();
    check('staff: the first page after signing in shows the bell\'s news', clean($dash) && $window($dash) && str_contains($dash, 'sn-staff') && str_contains($dash, 'Question reported'),
        substr(preg_replace('/\s+/', ' ', strip_tags($dash)), 0, 300));
    check('staff: never on the next page', !$window(http($aj, 'admin/students.php')['body']));
    $seen = http($aj, 'qbank/news_seen.php', ['_csrf' => csrf($dash), 'back' => 'admin/dashboard.php'], ['Accept: application/json']);
    check('staff: "Got it" marks the bell read', $seen['code'] === 200 && str_contains($seen['body'], '"ok":true') && Notices::seenAt($staff['ad']) >= date('Y-m-d H:i:s', time() - 60));
    [$aj, $dash] = $staffIn();
    check('staff: nothing new, no window', clean($dash) && !$window($dash));
    Db::run('DELETE FROM question_reports WHERE id = ?', [$report]);

    // ---- parent
    $parentId = Guardian::link(['id' => $staff['ad'], 'role' => ROLE_ADMIN], $students['A'], ['name' => 'ZZ Sn Mother', 'email' => $email, 'relation' => 'mother']);
    Db::run('UPDATE parents SET created_at = NOW() - INTERVAL 1 HOUR WHERE id = ?', [$parentId]);
    $notice("ZZ parent notice $tag");
    $pj = $jar();
    $lg = http($pj, 'parent/login.php');
    http($pj, 'parent/login.php', captcha_add($pj, 'parent/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]));
    $cp = http($pj, 'parent/login.php');
    http($pj, 'parent/login.php', ['_csrf' => csrf($cp['body']), 'step' => 'code', 'code' => lastCode($email)]);
    $pd = follow($pj, http($pj, 'parent/index.php'))['body'];
    check('parent: the dashboard shows the child\'s news', clean($pd) && $window($pd) && str_contains($pd, "ZZ parent notice $tag"), json_encode(array_column(Inbox::parent(Guardian::find($parentId)), 'title')) . ' seen=' . var_export(Inbox::seenAt('parent', $parentId), true) . ' armed? ' . (str_contains($pd, 'sn-') ? 'y' : 'n'));
    check('parent: once per sign-in', !$window(http($pj, 'parent/index.php')['body']));
    $seen = http($pj, 'parent/news_seen.php', ['_csrf' => csrf($pd)], ['Accept: application/json']);
    check('parent: "Got it" marks their inbox seen', str_contains($seen['body'], '"ok":true') && Inbox::seenAt('parent', $parentId) !== null);

    // ---- switched off
    set_setting('feature_signin_news', '0');
    settings_cache(true);
    Db::run('UPDATE students SET notices_seen_at = NULL WHERE id = ?', [$students['A']]);
    [$sj, $home] = $studentIn();
    check('switched off: no window, the inbox as before', clean($home) && !$window($home) && str_contains($home, 'inbox.php'));
} finally {
    foreach ($notes as $id) {
        Db::run('DELETE FROM announcements WHERE id = ?', [$id]);
    }
    if ($parentId) {
        Db::run('DELETE FROM parent_students WHERE parent_id = ?', [$parentId]);
        Db::run('DELETE FROM parents WHERE id = ?', [$parentId]);
    }
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$email]);
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$email]);
    foreach ($students as $id) {
        foreach (['parent_students', 'consents', 'student_logins', 'student_sessions', 'student_batches', 'student_badges'] as $tb) {
            try { Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]); } catch (Throwable $e) {}
        }
        Db::run('DELETE FROM quiz_attempts WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    if ($batch) {
        Db::run('DELETE FROM student_batches WHERE batch_id = ?', [$batch]);
        Db::run('DELETE FROM batches WHERE id = ?', [$batch]);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_sn_ad_$tag"]);
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) @unlink($j);
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
