<?php
// Each question's level and how the other students did, on a student's
// result (ItemStats::forResult(), student/result.php, 2.3.0): a test's own
// papers (one per account, its first), the bank's figures where too few sat
// it, the tough-one and easy-miss notes, the switch. Builds its own chapter,
// paper and students; cleans up.
//     php tools/test_result_stats.php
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
function http(string $jar, string $path, ?array $post = null): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120]);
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
function clean(string $html): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught /i', $html); }
function text(string $html): string { return trim(preg_replace('/\s+/', ' ', strip_tags($html))); }

check('the figures table is there (migration 078)', ItemStats::ready());
check('the switch is a Control Panel feature, on by default', isset(Features::LIST['result_stats']) && Features::on('result_stats'));

$tag = bin2hex(random_bytes(3));
$TAG = strtoupper($tag);
$chapterId = $patternId = 0;
$students = $jars = [];
$saved = [];
foreach (['student_login', 'show_result_to_student', 'show_solutions_after', 'feature_result_stats'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('student_login', 'optional');
set_setting('show_result_to_student', '1');
set_setting('show_solutions_after', '1');
settings_cache(true);
access_open();

try {
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapterId = Db::insert('chapters', ['name' => "ZZ result stats $tag", 'category' => $course, 'is_visible' => 0]);
    $mk = static function (array $o) use ($chapterId, $course): int {
        return Db::insert('questions', $o + ['chapter_id' => $chapterId, 'category' => $course, 'option1' => 'one', 'option2' => 'two', 'option3' => 'three', 'option4' => 'four',
            'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    };
    $q1 = $mk(['question' => "ZZ easy single $tag", 'question_type' => 'single', 'correct_options' => '2', 'difficulty' => 'easy']);
    $q2 = $mk(['question' => "ZZ hard multiple $tag", 'question_type' => 'multiple', 'correct_options' => '1,3', 'difficulty' => 'hard']);
    $q3 = $mk(['question' => "ZZ numerical $tag", 'question_type' => 'numerical', 'numerical_answer' => 4.5, 'numerical_tolerance' => 0.01, 'option1' => '', 'option2' => '', 'option3' => '', 'option4' => '']);
    $q4 = $mk(['question' => "ZZ few in this test $tag", 'question_type' => 'single', 'correct_options' => '2']);
    $q5 = $mk(['question' => "ZZ nobody else $tag", 'question_type' => 'single', 'correct_options' => '4']);

    $patternId = Db::insert('exam_patterns', ['name' => "ZZ result stats mock $tag", 'code' => "zz_rst_$tag", 'mode' => 'mock', 'is_active' => 0, 'category' => $course,
        'opens_at' => date('Y-m-d H:i:s', time() - 7200), 'closes_at' => date('Y-m-d H:i:s', time() - 3600)]);
    $sec = Db::insert('exam_sections', ['pattern_id' => $patternId, 'section_no' => 1, 'name' => 'All', 'question_type' => 'single', 'question_count' => 5,
        'marks_correct' => 4, 'marks_wrong' => -1, 'marks_unattempted' => 0]);
    // A closed paper: question id => [answer, result].
    $paper = static function (?int $sid, array $answers, int $ago) use ($patternId, $sec, $course): int {
        $at = date('Y-m-d H:i:s', time() - $ago);
        $id = Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => 'ZZ', 'mode' => 'mock', 'pattern_id' => $patternId, 'category' => $course,
            'total_questions' => count($answers), 'max_score' => 4 * count($answers), 'score' => 0, 'status' => 'submitted',
            'started_at' => $at, 'deadline_at' => $at, 'submitted_at' => $at]);
        $o = 0;
        foreach ($answers as $qid => [$value, $result]) {
            Db::insert('attempt_questions', ['attempt_id' => $id, 'question_id' => $qid, 'section_id' => $sec, 'q_order' => $o++]);
            Db::insert('attempt_answers', ['attempt_id' => $id, 'question_id' => $qid, 'answer_value' => $value, 'result' => $result,
                'marks_awarded' => $result === 'correct' ? 4 : ($result === 'wrong' ? -1 : 0)]);
        }
        return $id;
    };

    // Twelve guests.
    for ($i = 0; $i < 12; $i++) {
        $ans = [
            $q1 => $i < 10 ? ['2', 'correct'] : ['3', 'wrong'],
            $q2 => $i < 2 ? ['1,3', 'correct'] : ($i < 6 ? ['1', 'partial'] : ($i < 10 ? ['2', 'wrong'] : [null, 'unattempted'])),
            $q3 => $i < 6 ? ['4.5', 'correct'] : ['9', 'wrong'],
        ];
        if ($i < 3) {
            $ans[$q4] = ['1', 'wrong'];
        }
        $paper(null, $ans, 5000 - $i);
    }
    foreach (['A', 'B'] as $x) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZRST$TAG$x", 'name' => "ZZ Rst $x", 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    // B sat it twice: only the first paper counts.
    $paper($students['B'], [$q1 => ['3', 'wrong'], $q2 => ['2', 'wrong'], $q3 => ['9', 'wrong']], 4000);
    $paper($students['B'], [$q1 => ['2', 'correct'], $q2 => ['1,3', 'correct'], $q3 => ['4.5', 'correct']], 3900);
    $pA = $paper($students['A'], [$q1 => ['1', 'wrong'], $q2 => ['1,3', 'correct'], $q3 => ['4.5', 'correct'], $q4 => ['1', 'wrong'], $q5 => [null, 'unattempted']], 3800);
    // The bank's nightly figures for the question too few sat in this test.
    Db::run('REPLACE INTO question_stats (question_id, sitters, answered, correct, partial, wrong, picks, level_hint, updated_at) VALUES (?,?,?,?,?,?,?,?,?)',
        [$q4, 30, 24, 6, 0, 18, '{}', 'hard', date('Y-m-d H:i:s')]);

    $a = Attempt::find($pA);
    $f = ItemStats::forResult($a, [$q1, $q2, $q3, $q4, $q5]);
    check('a test is compared with its own papers, one per account (its first)', ($f[$q1]['sitters'] ?? 0) === 14 && ($f[$q1]['from'] ?? '') === 'test', json_encode($f[$q1] ?? null));
    check('attempted and right as whole shares', ($f[$q1]['attempted'] ?? 0) === 100 && ($f[$q1]['right'] ?? 0) === 71);
    check('a part-right share, and an answer left blank is not attempted', ($f[$q2]['attempted'] ?? 0) === 86 && ($f[$q2]['right'] ?? 0) === 21 && ($f[$q2]['partly'] ?? 0) === 29, json_encode($f[$q2] ?? null));
    check('no level suggested below ' . ItemStats::MIN_SITTERS . ' sitters', array_key_exists('hint', $f[$q1] ?? []) && $f[$q1]['hint'] === null);
    check('too few in the test: the bank\'s figures, with their level', ($f[$q4]['from'] ?? '') === 'bank' && $f[$q4]['sitters'] === 30 && $f[$q4]['attempted'] === 80 && $f[$q4]['right'] === 20 && $f[$q4]['hint'] === 'hard', json_encode($f[$q4] ?? null));
    check('nobody else: no figures at all', !isset($f[$q5]));
    check('a practice paper reads the bank only', array_keys(ItemStats::forResult(['mode' => 'practice'] + $a, [$q1, $q4])) === [$q4]);

    // ---- the result page
    $sj = (string)tempnam(sys_get_temp_dir(), 'rst');
    $jars[] = $sj;
    $l = http($sj, 'student/login.php')['body'];
    http($sj, 'student/login.php', captcha_add($sj, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZRST{$TAG}A", 'password' => 'secret123']));
    $home = follow($sj, http($sj, 'student/home.php'))['body'];
    $res = follow($sj, http($sj, 'student/open_attempt.php', ['_csrf' => csrf($home), 'id' => $pA]))['body'];
    $t = text($res);
    check('result: opens cleanly', clean($res) && str_contains($res, 'Review answers'), substr($t, 0, 300));
    check('result: each question\'s level, told by bars and a word', str_contains($res, 'class="lvl lvl-easy"') && str_contains($res, 'class="lvl lvl-hard"') && str_contains($res, 'class="lvl lvl-medium"'));
    check('result: the share of this test', str_contains($t, 'Of 14 who sat this test: 100% attempted, 71% got it right'), substr($t, 0, 200));
    check('result: part right said', str_contains($t, 'Of 14 who sat this test: 86% attempted, 21% got it right, 29% partly'));
    check('result: the bank\'s share and the level students found', str_contains($t, 'Of 30 students who met it: 80% attempted, 20% got it right') && str_contains($t, 'Students found it hard'));
    check('result: a tough one got right', str_contains($t, 'Only 21% got this right. You did.'));
    check('result: an easy one missed, and its filter', str_contains($t, 'Most students got this right') && preg_match('/data-filter="easy"[^>]*>Easy ones missed 1</', $res) === 1
        && substr_count($res, 'data-easy="1"') === 1);
    check('result: a question with no share is explained once', str_contains($t, 'The shares show once enough students have sat a question.'));
    preg_match_all('/<div class="q-meta">(.*?)<\/div>/s', $res, $meta);
    check('result: no student is named in the figures', count($meta[1]) === 5 && !str_contains(implode(' ', $meta[1]), 'ZZ Rst'), (string)count($meta[1]));

    set_setting('feature_result_stats', '0');
    settings_cache(true);
    $off = follow($sj, http($sj, 'student/result.php'))['body'];
    check('switched off: no level, share or filter', clean($off) && str_contains($off, 'Review answers') && !str_contains($off, 'class="lvl-bars"') && !str_contains($off, 'Easy ones missed') && !str_contains($off, 'who sat this test'));
    set_setting('feature_result_stats', '1');
    set_setting('show_result_to_student', '0');
    settings_cache(true);
    $hid = follow($sj, http($sj, 'student/result.php'))['body'];
    check('results hidden: nothing of it', clean($hid) && !str_contains($hid, 'who sat this test') && !str_contains($hid, 'class="lvl-bars"'));
    set_setting('show_result_to_student', '1');
    settings_cache(true);

    // Twenty sitters and more: the test's own results suggest a level.
    for ($i = 0; $i < 8; $i++) {
        $paper(null, [$q1 => ['2', 'correct']], 3000 - $i);
    }
    $g = ItemStats::forResult($a, [$q1]);
    check('from ' . ItemStats::MIN_SITTERS . ' sitters a test suggests a level', ($g[$q1]['sitters'] ?? 0) === 22 && ($g[$q1]['hint'] ?? '') === 'easy', json_encode($g[$q1] ?? null));
} finally {
    if ($patternId) {
        Db::run('DELETE FROM quiz_attempts WHERE pattern_id = ?', [$patternId]);
        Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$patternId]);
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$patternId]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'student_questions', 'student_badges'] as $tb) {
            try { Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]); } catch (Throwable $e) {}
        }
        Db::run('DELETE FROM mail_queue WHERE to_email IN (SELECT email FROM students WHERE id = ?)', [$id]);
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    if ($chapterId) {
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) @unlink($j);
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
