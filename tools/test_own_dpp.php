<?php
// A student's own DPP written by the AI (2.8.0, lib/OwnDpp.php, migration
// 098), through tools/ai_mock.php: a guest cannot, the switch closes it; a
// free user may make one a day and an institute student five; the form
// refuses a chapter of no course; the draft is stepped to a paper of mode
// 'dpp' whose questions are the student's own inactive copies (never in the
// bank); a question the second AI doubts is dropped and written again; the
// result shows at once with the AI note, no retry, "Make another DPP"; it is
// not a test for "tests a day", nor reportable to the bank, and uses no AI
// teacher answers; Stop throws a draft away but it still counts. Removes
// everything it made and puts settings back.
//
//     php tools/scratch/run_with_mock.php tools/test_own_dpp.php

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
function http(string $jar, string $p, $post = null, array $headers = ['Accept: text/html', 'Sec-Fetch-Dest: document']): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post)) {
        $post = http_build_query(captcha_add($jar, $p, $post));
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $headers,
        // A user's pages live at user/ (lib/RoleUrl.php): a page opened at student/ is sent there.
        CURLOPT_FOLLOWLOCATION => $post === null]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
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

check('migration 098 has run here', OwnDpp::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$students = [];
$jars = [];
$chapter = 0;
$topic = 0;
$settingsBackup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usageBackup = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$set = static function (string $k, string $v): void {
    set_setting($k, $v);
    settings_cache(true);
};

try {
    $set('student_login', 'optional');
    $set('show_result_to_student', '1');
    $set('feature_own_dpp', '1');
    $set('ai_key_claude', Ai::encrypt('test-key-claude'));
    $set('ai_key_gemini', Ai::encrypt('test-key-gemini'));
    $set('aigen_provider', 'claude');
    $set('aigen_model', 'claude-haiku-4-5');
    $set('aireview_provider', 'gemini');
    $set('aireview_model', 'gemini-3.8-flash');

    $course = Exams::offered()[0] ?? '';
    check('there is a course to make a DPP for', $course !== '' && OwnDpp::pattern($course) !== null, $course);
    $chapter = Db::insert('chapters', ['name' => "ZZ OD chapter $tag", 'category' => $course, 'is_visible' => 1]);
    $topic = Db::insert('topics', ['chapter_id' => $chapter, 'name' => "ZZ OD MOCK:disagree $tag"]);
    $kinds = OwnDpp::kinds($course);
    check('the course\'s practice pattern marks some kinds', in_array('single', $kinds, true), json_encode($kinds));

    foreach (['u' => 'self', 's' => 'staff'] as $x => $src) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZOD{$TAG}$x", 'name' => "ZZ Od $x", 'is_active' => 1], 'secret123');
        Db::update('students', ['signup_source' => $src], 'id = ?', [$students[$x]]);
        consent_ok($students[$x]);
    }
    check('a guest cannot', OwnDpp::whyNot(null) === 'Sign in to make your own DPP.');
    check('a free user may make one a day, an institute student five', OwnDpp::limit($students['u']) === 1 && OwnDpp::limit($students['s']) === 5);
    $set('feature_own_dpp', '0');
    check('switched off, nobody may', !OwnDpp::offered($students['s']));
    $set('feature_own_dpp', '1');

    $sign = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'od');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZOD$TAG$x", 'password' => 'secret123']);
        return $jar;
    };
    $step = static function (string $jar, string $token): array {
        $c = curl_init(BASE . 'student/dpp_make.php');
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_TIMEOUT => 120, CURLOPT_POST => 1,
            CURLOPT_POSTFIELDS => http_build_query(['_csrf' => $token, 'action' => 'step'])]);
        return json_decode((string)curl_exec($c), true) ?: [];
    };
    $make = static function (string $jar, array $form) use ($step): array {
        $p = http($jar, 'student/dpp.php?tab=new');
        $r = http($jar, 'student/dpp_make.php', ['_csrf' => csrf($p['body']), 'action' => 'start'] + $form);
        $page = http($jar, 'student/dpp_make.php');
        $token = csrf($page['body']);
        $last = [];
        for ($i = 0; $i < 60; $i++) {
            $last = $step($jar, $token);
            if (!($last['ok'] ?? false) || !empty($last['done'])) {
                break;
            }
        }
        return ['start' => $r, 'page' => $page, 'last' => $last, 'steps' => $i + 1];
    };

    // ---- a free user ---------------------------------------------------------------------------
    $u = $sign('u');
    $home = http($u, 'student/home.php');
    check('the menu has DPP for a user with no batch', str_contains($home['body'], 'student/dpp.php') || str_contains($home['body'], 'user/dpp.php'));
    $dp = http($u, 'student/dpp.php');
    check('the DPP page opens on My DPPs, with Make new', $dp['code'] === 200 && str_contains($dp['body'], 'My DPPs') && str_contains($dp['body'], 'Make new') && str_contains($dp['body'], 'not made a DPP yet'));
    $new = http($u, 'student/dpp.php?tab=new');
    check('the form lists the chapter and the kinds', str_contains($new['body'], "ZZ OD chapter $tag") && str_contains($new['body'], 'name="types[]"') && str_contains($new['body'], 'make 1 more today'));
    $r = http($u, 'student/dpp_make.php', ['_csrf' => csrf($new['body']), 'action' => 'start', 'course' => $course, 'chapter_id' => 999999999, 'level' => 'mix', 'count' => 5, 'types' => ['single']]);
    check('a chapter of no course is refused, and counts nothing', str_contains($r['loc'], 'dpp.php') && OwnDpp::usedToday($students['u']) === 0);
    $aiBefore = Ai::remaining($students['u']);
    $m = $make($u, ['course' => $course, 'chapter_id' => $chapter, 'topic_id' => 0, 'level' => 'mix', 'count' => 5, 'types' => array_values(array_intersect(['single', 'numerical'], $kinds))]);
    check('the draft page shows the progress', str_contains($m['page']['body'], 'Making your DPP') && str_contains($m['page']['body'], 'own-dpp.js'));
    check('it ends by opening the paper', ($m['last']['done'] ?? false) && !empty($m['last']['attempt_id']) && str_contains((string)($m['last']['go'] ?? ''), 'quiz.php'), json_encode($m['last']));
    $a = Attempt::find((int)($m['last']['attempt_id'] ?? 0));
    $qs = $a ? Db::all('SELECT q.* FROM attempt_questions aq JOIN questions q ON q.id = aq.question_id WHERE aq.attempt_id = ?', [(int)$a['id']]) : [];
    check('a paper of mode dpp with five questions', $a && $a['mode'] === 'dpp' && count($qs) === 5 && (int)$a['student_id'] === $students['u']);
    check('its questions are the student\'s own inactive copies', $qs && !array_filter($qs, static fn($q) => $q['source'] !== 'dpp' || (int)$q['is_active'] !== 0));
    check('never in the bank', !(int)Db::value('SELECT COUNT(*) FROM questions q WHERE q.chapter_id = ? AND ' . Question::bankSql('q'), [$chapter]));
    check('it counts against the day, not the AI teacher', OwnDpp::usedToday($students['u']) === 1 && Ai::remaining($students['u']) === $aiBefore);
    check('it is not one of the day\'s tests', Access::testsUsed(['id' => $students['u']]) === 0);
    $q = http($u, 'student/quiz.php');
    check('the test screen opens on it', $q['code'] === 200 && str_contains($q['body'], 'const QUIZ_DATA') && str_contains($q['body'], 'attemptId: ' . (int)$a['id']));
    Attempt::submit((int)$a['id']);
    $res = http($u, 'student/result.php');
    check('the result shows at once, with the AI note and Make another', $res['code'] === 200 && str_contains($res['body'], 'Written by the AI for your DPP')
        && str_contains($res['body'], 'Make another DPP') && !str_contains($res['body'], 'action="retry.php"'));
    $rep = http($u, 'student/report_question.php', ['_csrf' => csrf($res['body']), 'attempt_id' => (int)$a['id'], 'question_id' => (int)$qs[0]['id'], 'reason' => 'wrong', 'note' => 'x']);
    check('its questions are not reported to the bank', !Db::value('SELECT 1 FROM question_reports WHERE question_id = ?', [(int)$qs[0]['id']]));
    check('it cannot be retried', str_contains(http($u, 'student/retry.php', ['_csrf' => csrf($res['body']), 'id' => (int)$a['id']])['loc'], 'result'));
    $mine = http($u, 'student/dpp.php?tab=mine');
    check('My DPPs lists it with its marks', str_contains($mine['body'], "My DPP: ZZ OD chapter $tag") && str_contains($mine['body'], 'See answers and solutions'));
    check('the Results page has a My DPPs tab', str_contains(http($u, 'student/results.php')['body'], 'My DPPs'));
    $new = http($u, 'student/dpp.php?tab=new');
    check('the day\'s one is used', str_contains($new['body'], 'made all your DPPs for today'));
    $r = http($u, 'student/dpp_make.php', ['_csrf' => csrf($new['body']), 'action' => 'start', 'course' => $course, 'chapter_id' => $chapter, 'level' => 'mix', 'count' => 5, 'types' => ['single']]);
    check('a second today is refused', OwnDpp::usedToday($students['u']) === 1 && str_contains($r['loc'], 'dpp.php'));

    // ---- an institute student: a doubted question is written again ----------------------------------
    $s = $sign('s');
    $m = $make($s, ['course' => $course, 'chapter_id' => $chapter, 'topic_id' => $topic, 'level' => 'easy', 'count' => 5, 'types' => ['single']]);
    $a2 = Attempt::find((int)($m['last']['attempt_id'] ?? 0));
    check('a doubted question is dropped and another written, still five', $a2 && (int)$a2['total_questions'] === 5, json_encode($m['last']));
    check('it took more than one write and five checks', $m['steps'] >= 9, (string)$m['steps']);
    if ($a2) {
        Attempt::submit((int)$a2['id']);
    }
    // Stop: the draft goes, the count stays.
    $p = http($s, 'student/dpp.php?tab=new');
    http($s, 'student/dpp_make.php', ['_csrf' => csrf($p['body']), 'action' => 'start', 'course' => $course, 'chapter_id' => $chapter, 'level' => 'mix', 'count' => 5, 'types' => ['single']]);
    $page = http($s, 'student/dpp_make.php');
    http($s, 'student/dpp_make.php', ['_csrf' => csrf($page['body']), 'action' => 'cancel']);
    check('Stop throws the draft away, and it still counts', str_contains(http($s, 'student/dpp_make.php')['loc'], 'dpp.php') && OwnDpp::usedToday($students['s']) === 2);

    // ---- the switch ---------------------------------------------------------------------------------
    $set('feature_own_dpp', '0');
    check('switched off, the user\'s menu has no DPP', !str_contains(http($u, 'student/home.php')['body'], '/dpp.php'));
    $set('feature_own_dpp', '1');
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($students as $sid) {
        foreach (Db::all('SELECT id FROM quiz_attempts WHERE student_id = ?', [$sid]) as $att) {
            $qids = array_map('intval', array_column(Db::all("SELECT aq.question_id FROM attempt_questions aq JOIN questions q ON q.id = aq.question_id AND q.source = 'dpp' WHERE aq.attempt_id = ?", [(int)$att['id']]), 'question_id'));
            Db::run('DELETE FROM mail_queue WHERE ref = ?', ['result:' . (int)$att['id']]);
            Db::run('DELETE FROM quiz_attempts WHERE id = ?', [(int)$att['id']]);
            if ($qids) {
                Db::run('DELETE FROM question_reports WHERE question_id IN (' . implode(',', $qids) . ')');
                Db::run('DELETE FROM questions WHERE id IN (' . implode(',', $qids) . ')');
            }
        }
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'student_questions', 'student_badges'] as $tb) {
            try {
                Db::run("DELETE FROM $tb WHERE student_id = ?", [$sid]);
            } catch (Throwable) {
            }
        }
        Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    }
    if ($chapter) {
        Db::run("DELETE FROM questions WHERE chapter_id = ? AND source = 'dpp'", [$chapter]);
        Db::run('DELETE FROM topics WHERE chapter_id = ?', [$chapter]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapter]);
    }
    Db::run('DELETE FROM app_settings');
    foreach ($settingsBackup as $row) {
        Db::run('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', [$row['setting_key'], $row['setting_value']]);
    }
    settings_cache(true);
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usageBackup as $row) {
        Db::insert('ai_usage', $row);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
    echo "\ncleaned up\n";
}

echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
