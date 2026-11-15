<?php
// "Write a draft with AI" for a course page (admin/course_page_ai.php,
// Ai::coursePageDraft) against tools/ai_mock.php: an admin gets a draft
// with the model's broken fact rows dropped; nothing is saved; an editor
// and a request without the token are refused; the editor shows the button.
// Run through the mock:
//
//     php tools/scratch/run_with_mock.php tools/test_course_page_ai_http.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

if (AI_API_URL === null || !str_contains(AI_API_URL, 'ai_mock.php')) {
    exit("Point 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php first (tools/scratch/run_with_mock.php).\n");
}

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
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 120]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string)curl_exec($c);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => $body];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function signin(string $user, string $pw): string
{
    $jar = (string)tempnam(sys_get_temp_dir(), 'c');
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => $user, 'password' => $pw]);
    return $jar;
}

$aiBefore = get_setting('ai_enabled');
$pw = 'Zz#' . bin2hex(random_bytes(4));
Db::insert('admin_users', ['username' => 'zz_cpai_admin', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'admin']);
Db::insert('admin_users', ['username' => 'zz_cpai_editor', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'editor']);
$cid = Course::save(['name' => 'ZZ Ai Course', 'short_name' => 'ZZ Ai', 'is_active' => 1, 'subject_ids' => [Subject::DEFAULT_ID]]);

try {
    set_setting('ai_enabled', '1');
    $ad = signin('zz_cpai_admin', $pw);
    $page = http($ad, 'admin/course_page_edit.php?course=' . $cid)['body'];
    check('the editor offers the AI draft', str_contains($page, 'id="cp-ai"') && str_contains($page, 'admin/course_page_ai.php'));
    $t = csrf($page);

    $r = http($ad, 'admin/course_page_ai.php', ['_csrf' => $t, 'course' => $cid, 'notes' => 'Keep it short.']);
    $j = json_decode($r['body'], true);
    check('an admin gets a draft', is_array($j) && !empty($j['ok']) && str_contains((string)$j['headline'], 'MOCK ZZ Ai'), substr($r['body'], 0, 200));
    check('the body is there, fences stripped', is_array($j) && str_starts_with((string)($j['body'] ?? ''), 'MOCK first paragraph'));
    check('broken fact rows are dropped', is_array($j) && ($j['facts'] ?? null) === [['Questions', '100'], ['Time', '60 minutes']], json_encode($j['facts'] ?? null));
    check('the FAQ comes through', is_array($j) && ($j['faq'] ?? null) === [['MOCK question?', 'MOCK answer.']]);
    check('nothing is saved', CoursePage::find($cid) === null);

    $r = http($ad, 'admin/course_page_ai.php', ['course' => $cid]);
    check('without the token it is refused', !str_contains($r['body'], '"ok":true'));

    $ed = signin('zz_cpai_editor', $pw);
    $r = http($ed, 'admin/course_page_ai.php', ['_csrf' => csrf(http($ed, 'qbank/questions.php')['body']), 'course' => $cid]);
    check('an editor is refused', !str_contains($r['body'], '"ok":true'));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($aiBefore === null) {
        Db::run("DELETE FROM app_settings WHERE setting_key = 'ai_enabled'");
    } else {
        set_setting('ai_enabled', (string)$aiBefore);
    }
    CoursePage::delete($cid);
    Db::run('DELETE FROM course_subjects WHERE course_id = ?', [$cid]);
    Db::run('DELETE FROM courses WHERE id = ?', [$cid]);
    Db::run("DELETE FROM admin_users WHERE username IN ('zz_cpai_admin', 'zz_cpai_editor')");
    Db::run("DELETE FROM login_attempts WHERE username IN ('zz_cpai_admin', 'zz_cpai_editor')");
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
