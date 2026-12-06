<?php
// The AI fixer on the mock test preview (1.72.0, MockPaper::aiCheck/aiUse/
// aiDraw, qbank/mock_ai.php): a check keeps what the AI said on the waiting
// question; its fix, rewrite, answer and drawn figure are used only on a
// press, once, from the session; a figure drawn for a missing one clears the
// problem and goes with Save; the page refuses a locked part and a wrong
// token, and never takes text from the browser. Against tools/ai_mock.php.
//
// Run: php tools/scratch/run_with_mock.php tools/test_mock_ai.php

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
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . substr($detail, 0, 400)) . "\n";
}
function http(string $jar, string $path, ?array $post = null, bool $multipart = false): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 200]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        curl_setopt($c, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
    }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => (int)curl_getinfo($c, CURLINFO_HTTP_CODE), 'head' => substr($raw, 0, $hs), 'body' => substr($raw, $hs)];
}
function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
function location(array $r): string { return preg_match('/^Location:\s*(\S+)/mi', $r['head'], $m) ? $m[1] : ''; }
function throws(callable $f, string $needle = ''): bool
{
    try {
        $f();
    } catch (InvalidArgumentException | RuntimeException $e) {
        return $needle === '' || str_contains($e->getMessage(), $needle);
    }
    return false;
}
function csv_file(array $rows): string
{
    $path = (string)tempnam(sys_get_temp_dir(), 'mka') . '.csv';
    $h = fopen($path, 'w');
    fputcsv($h, ['S.No', 'Type', 'Question', 'Question Image (SVG)', 'Option (a)', 'Option (b)', 'Option (c)', 'Option (d)', 'Correct Option', 'Solution', 'Topic'], ',', '"', '');
    foreach ($rows as $r) {
        fputcsv($h, $r, ',', '"', '');
    }
    fclose($h);
    return $path;
}

$course = 'IIT-JEE Mains';
$subject = (int)Db::value('SELECT id FROM subjects ORDER BY id LIMIT 1');
$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$topic = "Zzz AI Topic $tag";
$rows = [
    [1, 'single', "ZZ ai $tag: teh speed of a ball at the top is", '', '$0$', '$g$', '$2g$', '$u$', '(a)', 'At the top $v = 0$.', $topic],
    [2, 'single', "ZZ ai $tag: MOCKFIX:wrongkey the unit of force is", '', 'newton', 'joule', 'watt', 'pascal', '(a)', 'Force is in newtons.', $topic],
    [3, 'single', "ZZ ai $tag: MOCKFIX:figmissing a block is shown in the figure. Its weight is", '', '10 N', '20 N', '30 N', '40 N', '(b)', 'Weight is mg.', $topic],
    [4, 'single', "ZZ ai $tag: MOCKFIX:missing find the time taken", '', '1 s', '2 s', '3 s', '4 s', '(b)', 'Using v = 20 m/s.', $topic],
];
$settingsBackup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usageBackup = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$files = $jars = $staff = $mockIds = [];
$tokens = [];

try {
    foreach (['ai_key_gemini' => Ai::encrypt('test-key-gemini'), 'ai_provider' => 'gemini', 'ai_enabled' => '1', 'aifix_enabled' => '1',
              'aifix_provider' => 'gemini', 'aifix_daily_limit' => '1000', 'aigen_provider' => 'gemini', 'aigen_model' => 'gemini-3.8-flash',
              'staff_2step' => '0'] as $k => $v) {
        set_setting($k, $v);
    }
    settings_cache(true);

    // ---- the lib, on a waiting file ---------------------------------------------------------
    $files[] = $f = csv_file($rows);
    $import = MockPaper::readPath($f, 'ai.csv', $course, $subject);
    $tokens[] = $import['token'];
    check('the figure the text names and the file lacks is a problem', count($import['questions'][2]['problems']) > 0, json_encode($import['questions'][2]['problems']));
    check('nothing is used before a check', throws(function () use (&$import) { MockPaper::aiUse($import, 0, 'fix'); }, 'Check that question'));

    $before = AiFixer::usedToday();
    $r0 = MockPaper::aiCheck($import, 0);
    check('a check keeps the AI\'s fix on the question, and counts once', !empty($r0['fixed']['question']) && str_contains($r0['fixed']['question'], 'the speed')
        && AiFixer::usedToday() === $before + 1, json_encode($r0));
    check('a check alone changes nothing', str_contains($import['questions'][0]['question'], 'teh speed'));
    MockPaper::aiUse($import, 0, 'fix');
    check('"Use the fix" writes the AI\'s text into the waiting question', str_contains($import['questions'][0]['question'], 'the speed') && !str_contains($import['questions'][0]['question'], 'teh '));
    check('and only once', throws(function () use (&$import) { MockPaper::aiUse($import, 0, 'fix'); }, 'used already'));

    $r1 = MockPaper::aiCheck($import, 1);
    check('an answer that differs from the key is shown, not used', $r1['ai_answer'] === '2' && $import['questions'][1]['correct_options'] === '1', json_encode($r1));
    MockPaper::aiUse($import, 1, 'key');
    check('"Use the AI\'s answer" changes the key, on the press', $import['questions'][1]['correct_options'] === '2');

    $r2 = MockPaper::aiCheck($import, 2);
    check('a missing figure is reported', ($r2['figure']['problem'] ?? '') === 'missing');
    check('using a figure before one is drawn is refused', throws(function () use (&$import) { MockPaper::aiUse($import, 2, 'figure'); }, 'Draw the new figure'));
    $path = MockPaper::aiDraw($import, 2);
    check('a drawn figure waits in the file\'s own staging folder', str_starts_with($path, 'uploads/temp/' . $import['token'] . '/') && is_file(APP_ROOT . '/' . $path)
        && str_contains((string)file_get_contents(APP_ROOT . '/' . $path), '<svg'));
    $path2 = MockPaper::aiDraw($import, 2);
    check('drawing again replaces the earlier drawing', $path2 !== $path && !is_file(APP_ROOT . '/' . $path) && is_file(APP_ROOT . '/' . $path2));
    MockPaper::aiUse($import, 2, 'figure');
    check('"Use this figure" puts it in and clears the problem', $import['questions'][2]['image'] === $path2 && $import['questions'][2]['problems'] === [],
        json_encode($import['questions'][2]['problems']));

    $r3 = MockPaper::aiCheck($import, 3);
    check('a rewrite is offered for a person to read', !empty($r3['proposal']['question']));
    MockPaper::aiUse($import, 3, 'proposal');
    check('"Use the rewrite" writes it in', str_contains($import['questions'][3]['question'], '20 m/s'));

    $mid = MockPaper::save(['id' => 0, 'name' => 'test'], $import, MockPaper::details(['name' => "ZZ AI Mock $TAG", 'course' => $course, 'duration_min' => 30], true));
    $mockIds[] = $mid;
    $qs = MockPaper::questions($mid);
    check('Save keeps every change the AI made on a press', str_contains((string)$qs[0]['question'], 'the speed') && $qs[1]['correct_options'] === '2'
        && str_contains((string)$qs[3]['question'], '20 m/s'));
    check('and moves the drawn figure out of staging with the question', !empty($qs[2]['image']) && !str_contains((string)$qs[2]['image'], 'temp/') && is_file(APP_ROOT . '/' . $qs[2]['image']));
    check('the staging folder is gone', !is_dir(UPLOAD_DIR . '/temp/' . $import['token']));

    set_setting('aifix_daily_limit', (string)AiFixer::usedToday());
    settings_cache(true);
    $files[] = $f2 = csv_file([$rows[0]]);
    $lim = MockPaper::readPath($f2, 'lim.csv', $course, $subject);
    $tokens[] = $lim['token'];
    check('at the day\'s limit a check is refused', throws(function () use (&$lim) { MockPaper::aiCheck($lim, 0); }, 'limit'));
    MockPaper::discard($lim);
    set_setting('aifix_daily_limit', '1000');
    settings_cache(true);

    // ---- the page --------------------------------------------------------------------------
    $staff['ed'] = Db::insert('admin_users', ['username' => "zz_mka_ed_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ Mka editor', 'role' => ROLE_EDITOR]);
    $jars[] = $jar = (string)tempnam(sys_get_temp_dir(), 'mka');
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_mka_ed_$tag", 'password' => $pw]);
    $page = http($jar, 'qbank/mock_papers.php');
    $files[] = $f3 = csv_file($rows);
    $r = http($jar, 'qbank/mock_papers.php', ['_csrf' => csrf($page['body']), 'course' => $course, 'name' => "ZZ AI Web $TAG", 'subject_id' => (string)$subject,
        'duration_min' => '30', 'max_attempts' => '1', 'sheet' => new CURLFile($f3, 'text/csv', 'web.csv')], true);
    $pv = http($jar, 'qbank/mock_preview.php');
    $tok = csrf($pv['body']);
    check('the preview offers the AI on every card and "Check all"', substr_count($pv['body'], 'data-mq-ai="check"') === 4 && str_contains($pv['body'], 'data-mq-all'));
    $j = json_decode(http($jar, 'qbank/mock_ai.php', ['_csrf' => $tok, 'action' => 'check', 'i' => '0'])['body'], true);
    check('a check answers with the card and its fix', ($j['ok'] ?? false) && str_contains((string)$j['html'], 'Use the fix') && str_contains((string)$j['html'], 'data-mq-i="0"'), json_encode($j));
    check('and the count of questions with a problem', ($j['problems'] ?? -1) === 1);
    $j = json_decode(http($jar, 'qbank/mock_ai.php', ['_csrf' => $tok, 'action' => 'fix', 'i' => '0', 'question' => 'INJECTED by the browser'])['body'], true);
    check('"Use the fix" from the page writes the AI\'s text, never the browser\'s', ($j['ok'] ?? false) && str_contains((string)$j['html'], 'the speed')
        && !str_contains((string)$j['html'], 'INJECTED'), json_encode($j));
    $j = json_decode(http($jar, 'qbank/mock_ai.php', ['_csrf' => $tok, 'action' => 'check', 'i' => '2'])['body'], true);
    $j = json_decode(http($jar, 'qbank/mock_ai.php', ['_csrf' => $tok, 'action' => 'draw', 'i' => '2'])['body'], true);
    check('drawing from the page shows the figure with "Use this figure"', ($j['ok'] ?? false) && str_contains((string)$j['html'], 'Use this figure'));
    $j = json_decode(http($jar, 'qbank/mock_ai.php', ['_csrf' => $tok, 'action' => 'figure', 'i' => '2'])['body'], true);
    check('using it leaves no question with a problem, so Save opens', ($j['ok'] ?? false) && ($j['problems'] ?? -1) === 0);
    $j = json_decode(http($jar, 'qbank/mock_ai.php', ['_csrf' => 'wrong', 'action' => 'check', 'i' => '1'])['body'], true);
    check('a wrong token is refused', isset($j['ok']) && $j['ok'] === false);
    $r = http($jar, 'qbank/mock_preview.php', ['_csrf' => $tok, 'action' => 'save']);
    preg_match('/mock_paper\.php\?id=(\d+)/', location($r), $mm);
    $webId = (int)($mm[1] ?? 0);
    $mockIds[] = $webId;
    $wq = $webId ? MockPaper::questions($webId) : [];
    check('Save from the page keeps the fixes and the figure', $webId > 0 && str_contains((string)($wq[0]['question'] ?? ''), 'the speed') && !empty($wq[2]['image']), location($r));

    StaffAccess::savePerson($staff['ed'], ['ai.checker' => false], null, ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    StaffAccess::reset();
    $page = http($jar, 'qbank/mock_papers.php');
    $files[] = $f4 = csv_file([$rows[0]]);
    http($jar, 'qbank/mock_papers.php', ['_csrf' => csrf($page['body']), 'course' => $course, 'name' => "ZZ AI Locked $TAG", 'subject_id' => (string)$subject,
        'duration_min' => '30', 'sheet' => new CURLFile($f4, 'text/csv', 'l.csv')], true);
    $pv = http($jar, 'qbank/mock_preview.php');
    check('without the AI checker part the preview offers no AI', $pv['code'] === 200 && !str_contains($pv['body'], 'data-mq-ai'));
    check('and the page refuses it', http($jar, 'qbank/mock_ai.php', ['_csrf' => csrf($pv['body']), 'action' => 'check', 'i' => '0'])['code'] === 403);
    http($jar, 'qbank/mock_preview.php', ['_csrf' => csrf($pv['body']), 'action' => 'cancel']);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($mockIds as $id) {
        if ($id && MockPaper::find($id)) {
            try { MockPaper::delete(['id' => 0, 'name' => 'test'], $id); } catch (Throwable $e) { echo 'cleanup: ', $e->getMessage(), "\n"; }
        }
    }
    foreach (Db::all('SELECT id FROM chapters WHERE name = ?', [$topic]) as $c) {
        if (!Db::value('SELECT 1 FROM questions WHERE chapter_id = ?', [$c['id']]) && !Db::value('SELECT 1 FROM questions_trash WHERE chapter_id = ?', [$c['id']])) {
            Db::run('DELETE FROM chapters WHERE id = ?', [$c['id']]);
        }
    }
    foreach ($tokens as $t) {
        ImageExtractor::discard($t);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'test'");
    Db::run('DELETE FROM login_attempts WHERE username LIKE ?', ["zz_mka_%_$tag"]);
    Db::run('DELETE FROM app_settings');
    foreach ($settingsBackup as $s) {
        Db::insert('app_settings', $s);
    }
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usageBackup as $u) {
        Db::insert('ai_usage', $u);
    }
    foreach (array_merge($files, $jars) as $x) {
        @unlink($x);
        @unlink(preg_replace('/\.csv$/', '', $x));
    }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
exit($fail ? 1 : 0);
