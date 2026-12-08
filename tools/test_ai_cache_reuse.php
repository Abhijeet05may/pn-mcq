<?php
// Saved "Explain with AI" answers (1.103.0, migration 096). The same answer
// written another way ("4.0", "3,1") finds the same explanation; a saved one
// given again is counted (hits, ai_usage 'saved:explain') and not against the
// student; a change to the question or its passage deletes what was saved,
// and a save that changes nothing keeps it; a student reports one from their
// own paper, once, and at two students it is deleted; staff list, delete and
// clear reports in qbank/ai_explanations.php with no student named.
// Against tools/ai_mock.php; cleans up.
//     php tools/scratch/run_with_mock.php tools/test_ai_cache_reuse.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
if (AI_API_URL === null || !str_contains(AI_API_URL, 'ai_mock.php')) {
    exit("Run through tools/scratch/run_with_mock.php.\n");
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
    if ($post !== null && str_starts_with($path, 'student/login')) { $post = captcha_add($jar, $path, $post); }
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60]);
    if ($post !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
    return ['code' => $code, 'loc' => trim($m[1] ?? ''), 'body' => substr($raw, $hs)];
}
function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
function meta_csrf(string $h): string { preg_match('/<meta name="csrf-token" content="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }
$used = static fn(int $sid): int => (int)Db::value('SELECT COALESCE(SUM(calls), 0) FROM ai_usage WHERE who = ? AND day = CURDATE()', ['student:' . $sid]);
$savedToday = static fn(): int => (int)Db::value("SELECT COALESCE(SUM(calls), 0) FROM ai_usage WHERE who = 'saved:explain' AND day = CURDATE()");
$row = static fn(int $qid, string $given): ?array => Db::one("SELECT * FROM ai_cache WHERE kind = 'explain' AND question_id = ? AND given = ?", [$qid, $given]) ?: null;

// ---- answers written one way -------------------------------------------
$num = ['question_type' => 'numerical'];
$mcq = ['question_type' => 'multiple'];
check('a number is written one way', Ai::answerKey($num, '4.0') === '4' && Ai::answerKey($num, ' 04 ') === '4' && Ai::answerKey($num, '4.50') === '4.5' && Ai::answerKey($num, '-0') === '0');
check('a number that is not one is kept as typed', Ai::answerKey($num, 'abc') === 'abc');
check('options are their numbers in order', Ai::answerKey($mcq, '3,1') === '1,3' && Ai::answerKey($mcq, '1, 3, 3') === '1,3' && Ai::answerKey(['question_type' => 'single'], '2') === '2');
check('blank is blank', Ai::answerKey($mcq, null) === '' && Ai::answerKey($num, '  ') === '');
check('the staff words for an answer', Ai::givenWords($mcq, '1,3') === '(a), (c)' && Ai::givenWords($mcq, '') === 'Left blank' && Ai::givenWords($num, '4.5') === '4.5');
check('migration 096 has run here', Ai::cacheReady());

$settingsBackup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usageBackup = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$tag = strtoupper(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$chapterId = Db::insert('chapters', ['name' => "ZZ cache reuse $tag", 'category' => $cat, 'is_visible' => 0]);
$students = [];
$attempts = [];
$qids = [];
$passageId = 0;
$staffId = 0;
$jar = tempnam(sys_get_temp_dir(), 'j');
$jarB = tempnam(sys_get_temp_dir(), 'j');
$jarS = tempnam(sys_get_temp_dir(), 'j');

try {
    foreach (['ai_key_gemini' => Ai::encrypt('test-key-gemini'), 'ai_provider' => 'gemini', 'ai_enabled' => '1', 'ai_language' => 'hinglish',
              'ai_daily_limit' => '50', 'student_login' => 'optional', 'show_result_to_student' => '1', 'feature_ai_teacher' => '1'] as $k => $v) {
        set_setting($k, $v);
    }
    settings_cache(true);

    $base = ['category' => $cat, 'chapter_id' => $chapterId, 'difficulty' => 'medium', 'is_active' => 0, 'solution' => 'Worked out.'];
    $qMcq = Question::save($base + ['question_type' => 'multiple', 'question' => "ZZ $tag which two are vectors?",
        'option1' => 'Force', 'option2' => 'Mass', 'option3' => 'Velocity', 'option4' => 'Time', 'correct_options' => '1,3']);
    $qNum = Question::save($base + ['question_type' => 'numerical', 'question' => "ZZ $tag speed in m/s?", 'numerical_answer' => '4.5', 'numerical_tolerance' => '0']);
    $passageId = Db::insert('passages', ['chapter_id' => $chapterId, 'category' => $cat, 'title' => 'ZZ', 'content' => "ZZ $tag a block slides."]);
    $qPas = Question::save($base + ['question_type' => 'passage', 'passage_id' => $passageId, 'question' => "ZZ $tag the block's speed is?",
        'option1' => '1', 'option2' => '2', 'option3' => '3', 'option4' => '4', 'correct_options' => '2']);
    $qids = [$qMcq, $qNum, $qPas];

    foreach (['A', 'B', 'C'] as $k) {
        $students[$k] = (int)Student::save(0, ['roll_no' => "ZZC$k$tag", 'name' => "ZZ Cache $k", 'is_active' => 1], $pw);
        consent_ok($students[$k]);
    }
    [$a, $b, $c] = [$students['A'], $students['B'], $students['C']];

    // ---- the same answer written another way finds the same explanation ----
    $first = Ai::explain($a, $qNum, '4.0');
    $r = $row($qNum, '4');
    check('the explanation is saved under the answer written one way', $r !== null && $r['lang'] === 'hinglish' && (int)$r['tokens_in'] === 100 && (int)$r['tokens_out'] === 50 && (int)$r['hits'] === 0,
        json_encode($r));
    check('its first call is the student\'s', $used($a) === 1);
    $before = $savedToday();
    $again = Ai::explain($b, $qNum, '04');
    $r = $row($qNum, '4');
    check('another student typing 04 reads the same one, with no call of theirs', $again === $first && $used($b) === 0, "used " . $used($b));
    check('the reuse is counted on the row and as saved:explain, with its tokens', (int)$r['hits'] === 1 && $r['last_used_at'] !== null && $savedToday() === $before + 1
        && (int)Db::value("SELECT input_tokens FROM ai_usage WHERE who = 'saved:explain' AND day = CURDATE()") >= 100);
    Ai::explain($b, $qNum, '5');
    check('another number is another explanation', $used($b) === 1 && $row($qNum, '5') !== null && (int)$row($qNum, '4')['hits'] === 1);

    Ai::explain($a, $qMcq, '3,1');
    Ai::explain($b, $qMcq, '1,3');
    check('options in another order are the same answer', (int)($row($qMcq, '1,3')['hits'] ?? -1) === 1 && $used($b) === 1);
    check('explainCached finds it by the answer as typed', Ai::explainCached($b, $qMcq, '3,1') === (string)$row($qMcq, '1,3')['content']);

    // ---- a change to the question deletes what was saved -----------------
    $q = Question::find($qMcq);
    Question::save(array_merge($q, ['is_active' => 0]), [], $qMcq);
    check('a save that changes nothing a student reads keeps it', $row($qMcq, '1,3') !== null);
    Question::save(array_merge($q, ['difficulty' => 'hard']), [], $qMcq);
    check('a change of level keeps it', $row($qMcq, '1,3') !== null);
    Question::save(array_merge($q, ['solution' => 'Worked out again, better.']), [], $qMcq);
    check('a changed solution deletes it', $row($qMcq, '1,3') === null);

    Ai::explain($a, $qPas, '2');
    Ai::forgetPassage($passageId);
    check('a passage edited deletes its questions\' explanations', $row($qPas, '2') === null);
    $pe = (string)file_get_contents(APP_ROOT . '/qbank/passage_edit.php');
    check('the passage editor calls it', str_contains($pe, 'Ai::forgetPassage($id)'));

    // ---- students report one from their own paper -------------------------
    $prac = (int)Db::value("SELECT id FROM exam_patterns WHERE mode = 'practice' ORDER BY id LIMIT 1");
    $sec = (int)Db::value('SELECT id FROM exam_sections WHERE pattern_id = ? ORDER BY id LIMIT 1', [$prac]);
    $paper = static function (int $sid, string $answer) use ($prac, $sec, $cat, $qMcq, &$attempts): int {
        $id = (int)Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => 'ZZ', 'mode' => 'practice', 'pattern_id' => $prac, 'category' => $cat,
            'status' => 'submitted', 'total_questions' => 1, 'submitted_at' => date('Y-m-d H:i:s')]);
        Db::insert('attempt_questions', ['attempt_id' => $id, 'question_id' => $qMcq, 'section_id' => $sec, 'q_order' => 0]);
        Db::insert('attempt_answers', ['attempt_id' => $id, 'question_id' => $qMcq, 'answer_value' => $answer, 'result' => 'wrong']);
        $attempts[] = $id;
        return $id;
    };
    $pa = $paper($a, '1');
    $pb = $paper($b, '1');
    $pc = $paper($c, '2');

    $h = http($jar, 'student/login.php')['body'];
    http($jar, 'student/login.php', ['_csrf' => csrf($h), 'roll_no' => "ZZCA$tag", 'password' => $pw]);
    $res = http($jar, "student/home.php")['body'];
    $tok = meta_csrf($res);
    check('a student page carries the AI token', $tok !== '');
    $ai = static function (string $j, array $post) use (&$tok): array {
        return json_decode(http($j, 'student/ai.php', $post + ['csrf_token' => $tok])['body'], true) ?: [];
    };
    $j = $ai($jar, ['action' => 'explain_flag', 'question_id' => $qMcq, 'attempt_id' => $pa]);
    check('nothing to report before an explanation', ($j['ok'] ?? true) === false && str_contains((string)($j['error'] ?? ''), 'Explain with AI'), json_encode($j));
    $j = $ai($jar, ['action' => 'explain', 'question_id' => $qMcq, 'attempt_id' => $pa]);
    check('the student asks for the explanation', ($j['ok'] ?? false) === true && str_contains((string)$j['text'], 'MOCK'), json_encode($j));
    $id1 = (int)($row($qMcq, '1')['id'] ?? 0);
    $j = $ai($jar, ['action' => 'explain_flag', 'question_id' => $qMcq, 'attempt_id' => $pa]);
    check('the first report is thanked and counted', ($j['ok'] ?? false) === true && str_contains((string)$j['text'], 'one more student') && (int)($row($qMcq, '1')['flags'] ?? 0) === 1, json_encode($j));
    $j = $ai($jar, ['action' => 'explain_flag', 'question_id' => $qMcq, 'attempt_id' => $pa]);
    check('reporting twice counts once', str_contains((string)($j['text'] ?? ''), 'already told us') && (int)($row($qMcq, '1')['flags'] ?? 0) === 1, json_encode($j));
    $j = $ai($jar, ['action' => 'explain_flag', 'question_id' => $qMcq, 'attempt_id' => $pb]);
    check('another student\'s paper is refused', ($j['ok'] ?? true) === false && (int)($row($qMcq, '1')['flags'] ?? 0) === 1, json_encode($j));
    // A class test's result waits for its teacher: no helper talks about its answers.
    $ph = $paper($a, '1');
    Db::update('quiz_attempts', ['result_hidden' => 1], 'id = ?', [$ph]);
    $usedA = $used($a);
    $j = $ai($jar, ['action' => 'explain', 'question_id' => $qMcq, 'attempt_id' => $ph]);
    $js = $ai($jar, ['action' => 'summary', 'attempt_id' => $ph]);
    check('a paper whose result is not out yet is not explained or summed up', ($j['ok'] ?? true) === false && ($js['ok'] ?? true) === false && $used($a) === $usedA,
        json_encode([$j, $js]));
    check('the script offers the report button',str_contains((string)file_get_contents(APP_ROOT . '/assets/js/student-ai.js'), "'explain_flag'"));

    // ---- staff read it, with no student named -------------------------------
    $staffId = Db::insert('admin_users', ['username' => "zz_aic_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'editor']);
    $h = http($jarS, 'login.php')['body'];
    http($jarS, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_aic_$tag", 'password' => $pw]);
    $p = http($jarS, "qbank/ai_explanations.php?show=flagged&q=$qMcq");
    $html = $p['body'];
    check('the staff page opens clean', $p['code'] === 200 && clean($html), (string)$p['code']);
    check('the reported one is listed with its count and answer', str_contains($html, 'Reported by 1 student') && str_contains($html, '<dd>(a)</dd>')
        && str_contains($html, 'Question #' . $qMcq) && str_contains($html, 'It is fine, keep it'));
    check('no student is named on it', !str_contains($html, 'ZZ Cache') && !str_contains($html, "ZZCA$tag") && !preg_match('/phone|mobile|@/i', strip_tags($html)));
    check('the menu has the tab', str_contains($html, 'AI explanations'));
    check('the bell tells staff', (bool)array_filter(Notices::forStaff(Db::one('SELECT * FROM admin_users WHERE id = ?', [$staffId])), static fn($i) => $i['key'] === 'ai-explanations'));

    http($jarS, 'qbank/ai_explanations.php', ['_csrf' => csrf($html), 'action' => 'fine', 'id' => $id1, 'back' => '?show=all']);
    check('"It is fine" clears the reports and keeps it', ($r = $row($qMcq, '1')) !== null && (int)$r['flags'] === 0 && $r['flagged_at'] === null);
    $x = http($jarS, 'qbank/ai_explanations.php', ['_csrf' => csrf($html), 'action' => 'drop', 'id' => $id1, 'back' => '?show=all"><script>']);
    check('Delete deletes it, and a forged return address is dropped', $row($qMcq, '1') === null && str_ends_with($x['loc'], '/ai_explanations.php'), $x['loc']);
    $x = http($jarS, 'qbank/ai_explanations.php', ['action' => 'drop', 'id' => 1]);
    check('a post without the token is refused', $x['code'] !== 302 || !str_contains($x['loc'], 'ai_explanations'), (string)$x['code']);

    // ---- two students and it is written again ------------------------------
    $j = $ai($jar, ['action' => 'explain', 'question_id' => $qMcq, 'attempt_id' => $pa]);
    $h = http($jarB, 'student/login.php')['body'];
    http($jarB, 'student/login.php', ['_csrf' => csrf($h), 'roll_no' => "ZZCB$tag", 'password' => $pw]);
    $tokA = $tok;
    $tok = meta_csrf(http($jarB, "student/home.php")['body']);
    $usedB = $used($b);
    $jb = $ai($jarB, ['action' => 'explain', 'question_id' => $qMcq, 'attempt_id' => $pb]);
    check('the second student with the same answer reads the saved one', ($jb['ok'] ?? false) && $jb['text'] === ($j['text'] ?? '') && $used($b) === $usedB);
    $tok = $tokA;
    $ai($jar, ['action' => 'explain_flag', 'question_id' => $qMcq, 'attempt_id' => $pa]);
    $tok = meta_csrf(http($jarB, "student/home.php")['body']);
    $jb = $ai($jarB, ['action' => 'explain_flag', 'question_id' => $qMcq, 'attempt_id' => $pb]);
    check('at the second student it is deleted', str_contains((string)($jb['text'] ?? ''), 'has been removed') && $row($qMcq, '1') === null, json_encode($jb));

    // ---- the daily cap ----------------------------------------------------
    for ($i = 0; $i < Ai::FLAGS_PER_DAY; $i++) {
        Db::run('INSERT INTO ai_usage (who, day, calls) VALUES (?, CURDATE(), 1)', ['aiflag:' . $c . ':' . (900000000 + $i)]);
    }
    Ai::explain($c, $qMcq, '2');
    try {
        Ai::flagExplain($c, $qMcq, '2');
        check('the daily cap stops an eleventh report', false);
    } catch (RuntimeException $e) {
        check('the daily cap stops an eleventh report', str_contains($e->getMessage(), 'enough') && (int)($row($qMcq, '2')['flags'] ?? -1) === 0);
    }

    // ---- the super admin's figures leave saved answers out of the bill -----
    $sa = (string)file_get_contents(APP_ROOT . '/super/ai.php');
    check('super/ai.php counts saved answers apart and not in tokens', str_contains($sa, "who LIKE 'saved:%' THEN calls") && str_contains($sa, "who LIKE 'saved:%' OR who LIKE 'aiflag:%' THEN 0"));
    $use = Ai::savedUse(0);
    check('savedUse reads today\'s reuse', $use['answers'] >= 3 && $use['tin'] >= 300, json_encode($use));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($qids as $q) {
        Db::run('DELETE FROM ai_cache WHERE question_id = ?', [$q]);
    }
    foreach ($attempts as $id) {
        Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [$id]);
        Db::run('DELETE FROM attempt_questions WHERE attempt_id = ?', [$id]);
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    }
    foreach ($qids as $q) {
        Db::run('DELETE FROM question_revisions WHERE question_id = ?', [$q]);
        Db::run('DELETE FROM questions WHERE id = ?', [$q]);
    }
    if ($passageId) Db::run('DELETE FROM passages WHERE id = ?', [$passageId]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    foreach ($students as $k => $sid) {
        Db::run('DELETE FROM student_sessions WHERE student_id = ?', [$sid]);
        Db::run('DELETE FROM student_logins WHERE student_id = ?', [$sid]);
        Db::run('DELETE FROM students WHERE id = ?', [$sid]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["ZZC$k$tag"]);
    }
    if ($staffId) {
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ? OR username_tried = ?', [$staffId, "zz_aic_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$staffId]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_aic_$tag"]);
    Db::run('DELETE FROM app_settings');
    foreach ($settingsBackup as $s) {
        Db::insert('app_settings', $s);
    }
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usageBackup as $u) {
        Db::insert('ai_usage', $u);
    }
    @unlink($jar);
    @unlink($jarB);
    @unlink($jarS);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
exit($fail ? 1 : 0);
