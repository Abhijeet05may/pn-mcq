<?php
// A student chooses the AI teacher's language (migration 016, Ai::language()):
// with the site on Hinglish, a student on English gets English, another
// gets Hinglish for the same question, and switching back is served from
// the cache without a new call. Against tools/ai_mock.php; cleans up.
//
// Needs 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php.

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
if (AI_API_URL === null || !str_contains(AI_API_URL, 'ai_mock.php')) {
    exit("Point 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php first.\n");
}
const BASE = 'http://localhost/pn-mcq/';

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
    if ($post !== null) { $post = captcha_add($jar, $path, $post); }
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60]);
    if ($post !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => (int)curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($raw, $hs)];
}
function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
$calls = static fn(int $sid): int => (int)Db::value('SELECT COALESCE(SUM(calls), 0) FROM ai_usage WHERE who = ? AND day = CURDATE()', ['student:' . $sid]);

$settingsBackup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usageBackup = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$qid = (int)Db::value('SELECT id FROM questions WHERE is_active = 1 ORDER BY id LIMIT 1');
$pw = 'Zz#' . bin2hex(random_bytes(4));
$a = Db::insert('students', ['roll_no' => 'ZZLANG1', 'name' => 'ZZ Lang A', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT)]);
$b = Db::insert('students', ['roll_no' => 'ZZLANG2', 'name' => 'ZZ Lang B', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT)]);
consent_ok($a);
consent_ok($b);
$jar = tempnam(sys_get_temp_dir(), 'j');

try {
    foreach (['ai_key_gemini' => Ai::encrypt('test-key-gemini'), 'ai_provider' => 'gemini', 'ai_enabled' => '1',
              'ai_language' => 'hinglish', 'ai_daily_limit' => '50', 'student_login' => 'optional'] as $k => $v) {
        set_setting($k, $v);
    }
    settings_cache(true);
    Db::run('DELETE FROM ai_cache WHERE question_id = ?', [$qid]);

    Ai::setStudentLanguage($a, 'english');
    $ansA = Ai::explain($a, $qid, '9');
    $ansB = Ai::explain($b, $qid, '9');
    check('the student on English gets English', str_contains($ansA, '[lang: english]'), $ansA);
    check('another student, same question, still gets Hinglish', str_contains($ansB, '[lang: hinglish]'), $ansB);

    $before = $calls($a);
    Ai::setStudentLanguage($a, null);
    $again = Ai::explain($a, $qid, '9');
    check('switching back serves the Hinglish answer from the cache', $again === $ansB && $calls($a) === $before, "calls $before -> " . $calls($a));

    Ai::setStudentLanguage($a, 'english');
    $doubt = (string)Ai::doubtReply($a, $qid, 'Why not option a?');
    check('a doubt reply follows the choice too', str_contains($doubt, '[lang: english]'), $doubt);

    Ai::setStudentLanguage($b, 'hindi');
    check('Hindi cannot be chosen while the institute answers in Hinglish', Ai::studentLanguage($b) === null);
    set_setting('ai_language', 'hindi');
    settings_cache(true);
    Ai::setStudentLanguage($b, 'hindi');
    check('Hindi can be chosen when the institute answers in Hindi', Ai::studentLanguage($b) === 'hindi');
    set_setting('ai_language', 'english');
    settings_cache(true);
    check('a Hindi choice falls back when the institute stops offering it', Ai::studentLanguage($b) === null && !isset(Ai::studentLanguages()['hindi']));
    set_setting('ai_language', 'hinglish');
    settings_cache(true);

    // The profile page, as the student.
    $h = http($jar, 'student/login.php')['body'];
    http($jar, 'student/login.php', ['_csrf' => csrf($h), 'roll_no' => 'ZZLANG2', 'password' => $pw]);
    $p = http($jar, 'student/profile.php');
    check('the profile offers the choice', $p['code'] === 200 && str_contains($p['body'], 'AI teacher\'s language') && str_contains($p['body'], 'name="ai_language" value="" checked><span>Institute\'s choice<small>Hinglish</small>'), (string)$p['code']);
    http($jar, 'student/profile.php', ['_csrf' => csrf($p['body']), 'action' => 'ai_language', 'ai_language' => 'english']);
    check('saving it from the profile works', Ai::studentLanguage($b) === 'english');
    http($jar, 'student/profile.php', ['_csrf' => csrf($p['body']), 'action' => 'ai_language', 'ai_language' => 'klingon']);
    check('a language the site does not offer is stored as the institute\'s choice', Ai::studentLanguage($b) === null);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run("DELETE FROM ai_cache WHERE question_id = ? AND content LIKE 'MOCK%'", [$qid]);
    Db::run('DELETE FROM students WHERE id IN (?, ?)', [$a, $b]);
    Db::run("DELETE FROM login_attempts WHERE username IN ('ZZLANG1', 'ZZLANG2')");
    Db::run('DELETE FROM app_settings');
    foreach ($settingsBackup as $s) {
        Db::insert('app_settings', $s);
    }
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usageBackup as $u) {
        Db::insert('ai_usage', $u);
    }
    @unlink($jar);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
