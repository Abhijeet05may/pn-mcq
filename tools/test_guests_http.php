<?php
// Guest students page (admin/guests.php, lib/Guest.php) over HTTP:
// grouping, block and unblock, the block at the welcome form and at the
// start of a test, removing a guest's details, and that an editor cannot
// open the page. Makes its own rows and removes them.
//
//     php tools/test_guests_http.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';

// BASE_URL is empty on the command line, so the folder is named here as
// the other HTTP tests do.
$base = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . substr($detail, 0, 300)) . "\n";
}
function http(string $jar, string $path, ?array $post = null): array
{
    global $base;
    if ($post !== null) { $post = captcha_add($jar, $path, $post); }
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($ch);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $hs), $m);
    return ['code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'loc' => $m[1] ?? '', 'body' => substr($raw, $hs)];
}
function csrf(string $html): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $html, $m);
    return $m[1] ?? '';
}
function login(string $jar, string $user, string $pw): void
{
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => $user, 'password' => $pw]);
}

$pw = 'Zz#' . bin2hex(random_bytes(4));
$adminId  = Db::insert('admin_users', ['username' => 'zz_guests_admin', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ Admin', 'role' => 'admin']);
$editorId = Db::insert('admin_users', ['username' => 'zz_guests_editor', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ Editor', 'role' => 'editor']);

$attempt = static fn(string $name, ?string $phone, ?string $email, float $score): int => Db::insert('quiz_attempts', [
    'student_name' => $name, 'phone' => $phone, 'email' => $email,
    'status' => 'submitted', 'submitted_at' => date('Y-m-d H:i:s'), 'score' => $score,
]);
$ids = [
    $attempt('ZZ Guest A', '+91 98000 11111', null, 12),
    $attempt('ZZ Guest A', '9800011111', null, 20),
    $attempt('ZZ Guest B', null, null, 8),
    $attempt('ZZ Guest C', '', 'ZZC@example.com', 16),
];
$jarA = tempnam(sys_get_temp_dir(), 'j');
$jarE = tempnam(sys_get_temp_dir(), 'j');
$jarG = tempnam(sys_get_temp_dir(), 'j');
// The guest form is tested as a plain form: no email code, sign-in optional.
$savedSettings = ['guest_verify' => get_setting('guest_verify'), 'student_login' => get_setting('student_login')];
set_setting('guest_verify', 'off');
set_setting('student_login', 'optional');

try {
    login($jarE, 'zz_guests_editor', $pw);
    $r = http($jarE, 'admin/guests.php');
    check('an editor cannot open the guests page', $r['code'] !== 200 || !str_contains($r['body'], 'ZZ Guest'), (string)$r['code']);

    login($jarA, 'zz_guests_admin', $pw);
    $r = http($jarA, 'admin/guests.php?q=' . rawurlencode('ZZ Guest'));
    $html = $r['body'];
    check('guests page opens for an admin', $r['code'] === 200 && !preg_match('/<b>(Warning|Notice|Fatal error)<\/b>/', $html), (string)$r['code']);
    check('three guests listed: two attempts with one phone are one guest', substr_count($html, '<div class="cell-main">ZZ Guest') === 3, '');
    check('the phone guest shows 2 tests', (bool)preg_match('/ZZ Guest A.*?>2<\/a>/s', $html));
    check('a name-only guest cannot be blocked', (bool)preg_match('/ZZ Guest B.*?No phone or email/s', $html));

    $token = csrf($html);
    $r = http($jarA, 'admin/guests.php', ['_csrf' => $token, 'action' => 'block', 'key' => 'p:9800011111']);
    check('block by phone stores the last ten digits', (bool)Db::value("SELECT 1 FROM guest_blocks WHERE phone_key = '9800011111'"));
    $html = http($jarA, 'admin/guests.php?q=' . rawurlencode('ZZ Guest A'))['body'];
    check('the guest now shows as blocked', str_contains($html, 'pill-warn">Blocked'));
    $r = http($jarA, 'admin/guests.php', ['_csrf' => 'wrong', 'action' => 'unblock', 'key' => 'p:9800011111']);
    check('an action without the right token is refused', (bool)Db::value("SELECT 1 FROM guest_blocks WHERE phone_key = '9800011111'"));

    // The welcome form refuses the blocked number, written differently.
    $h = http($jarG, 'student/info.php')['body'];
    $r = http($jarG, 'student/info.php', ['_csrf' => csrf($h), 'name' => 'Someone', 'phone' => '9800011111', 'email' => '']);
    check('the welcome form refuses a blocked phone', $r['code'] === 200 && str_contains($r['body'], htmlspecialchars(Guest::BLOCKED_MESSAGE, ENT_QUOTES)), $r['code'] . ' ' . $r['loc']);
    $r = http($jarG, 'student/info.php', ['_csrf' => csrf($h), 'name' => 'Someone', 'phone' => '9800022222', 'email' => '']);
    check('another phone goes through', $r['code'] === 302 && str_contains($r['loc'], 'select.php'), $r['code'] . ' ' . $r['loc']);

    // Blocked while already on the site: the next test does not start.
    Db::run("INSERT INTO guest_blocks (phone_key, name, blocked_by) VALUES ('9800022222', 'Someone', 'test')");
    $chapter = (int)Db::value('SELECT c.id FROM chapters c JOIN questions q ON q.chapter_id = c.id WHERE c.is_visible = 1 LIMIT 1');
    $r = http($jarG, 'student/start.php', ['_csrf' => csrf($h), 'mode' => 'practice', 'chapter_id' => $chapter, 'level' => 'mixed']);
    check('a test does not start for a guest blocked mid-visit', str_contains($r['body'], htmlspecialchars(Guest::BLOCKED_MESSAGE, ENT_QUOTES)) && !str_contains($r['loc'], 'quiz.php'), $r['code'] . ' ' . $r['loc'] . ' ' . strip_tags($r['body']));

    // Removing details keeps the marks.
    $r = http($jarA, 'admin/guests.php', ['_csrf' => $token, 'action' => 'forget', 'key' => 'e:zzc@example.com']);
    $row = Db::one('SELECT student_name, phone, email, ip_address, score FROM quiz_attempts WHERE id = ?', [$ids[3]]);
    check('details removed, marks kept', $row['student_name'] === Guest::FORGOTTEN_NAME && $row['email'] === null && (float)$row['score'] === 16.0, json_encode($row));
    $html = http($jarA, 'admin/guests.php?q=' . rawurlencode('ZZ Guest'))['body'];
    check('a guest whose details are removed leaves the list', substr_count($html, '<div class="cell-main">ZZ Guest') === 2);
    check('other guests are untouched', Db::value('SELECT student_name FROM quiz_attempts WHERE id = ?', [$ids[0]]) === 'ZZ Guest A');

    $r = http($jarA, 'admin/guests.php', ['_csrf' => $token, 'action' => 'unblock', 'key' => 'p:9800011111']);
    check('unblock lifts the block', !Db::value("SELECT 1 FROM guest_blocks WHERE phone_key = '9800011111'"));
    $bid = (int)Db::value("SELECT id FROM guest_blocks WHERE phone_key = '9800022222'");
    $html = http($jarA, 'admin/guests.php?tab=blocked')['body'];
    check('the Blocked tab lists a block', str_contains($html, 'Phone ending 9800022222'));
    http($jarA, 'admin/guests.php', ['_csrf' => csrf($html), 'action' => 'unblock_id', 'id' => $bid]);
    check('unblock from the Blocked tab', !Db::value('SELECT 1 FROM guest_blocks WHERE id = ?', [$bid]));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($savedSettings as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    Db::run("DELETE FROM quiz_attempts WHERE id IN ($in)", $ids);
    Db::run("DELETE FROM guest_blocks WHERE phone_key IN ('9800011111', '9800022222') OR email = 'zzc@example.com'");
    Db::run('DELETE FROM admin_users WHERE id IN (?, ?)', [$adminId, $editorId]);
    Db::run("DELETE FROM login_attempts WHERE username IN ('zz_guests_admin', 'zz_guests_editor')");
    foreach ([$jarA, $jarE, $jarG] as $j) { @unlink($j); }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
