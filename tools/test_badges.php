<?php
// Badges (migration 082, Phase 16, decisions F77, F78): a closed paper gives
// the first test and full marks; first place waits until the mock paper has
// closed and five students with an account sat it, and equal best scores
// share it; nothing that tells a mark while results are hidden; 100
// questions, seven days in a row and ten lectures; a daily set is not a
// test; a guest earns nothing; the inbox, the dashboard, the badges page,
// the parent's view; switched off, nothing is added and the page is gone
// but what was earned stays; the data download and erasing.
// Removes every row it made and puts settings back.
//
//     php tools/test_badges.php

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
        CURLOPT_FOLLOWLOCATION => 1, CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
$has = static fn(int $sid, string $b): bool => (bool)Db::value('SELECT 1 FROM student_badges WHERE student_id = ? AND badge = ?', [$sid, $b]);

check('migration 082 has run here', Badges::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$students = [];
$jars = [];
$lectures = [];
$saved = [];
$chapterId = $patternId = 0;
foreach (['show_result_to_student', 'feature_badges', 'feature_leaderboard', 'videos_enabled', 'student_login'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('show_result_to_student', '1');
set_setting('feature_badges', '1');
set_setting('feature_leaderboard', '1');
set_setting('videos_enabled', '1');
set_setting('student_login', 'optional');
settings_cache(true);

try {
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapterId = Db::insert('chapters', ['name' => "ZZ badges $tag", 'category' => $course, 'is_visible' => 0]);
    $qs = [];
    for ($i = 0; $i < 10; $i++) {
        $qs[] = Db::insert('questions', ['chapter_id' => $chapterId, 'category' => $course, 'question' => "ZZ badge q$i $tag", 'question_type' => 'single', 'correct_options' => '2',
            'option1' => 'one', 'option2' => 'two', 'option3' => 'three', 'option4' => 'four', 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    }
    $patternId = Db::insert('exam_patterns', ['name' => "ZZ badges mock $tag", 'code' => "zz_bd_$tag", 'mode' => 'mock', 'is_active' => 0, 'category' => $course,
        'opens_at' => date('Y-m-d H:i:s', time() - 7200), 'closes_at' => date('Y-m-d H:i:s', time() + 3600)]);
    $sec = Db::insert('exam_sections', ['pattern_id' => $patternId, 'section_no' => 1, 'name' => 'All', 'question_type' => 'single', 'question_count' => 10,
        'marks_correct' => 4, 'marks_wrong' => -1, 'marks_unattempted' => 0]);
    // A closed paper of ten questions: $right of them answered right, the rest wrong.
    $paper = static function (?int $sid, int $right, string $mode = 'mock') use ($patternId, $sec, $course, $qs): int {
        $id = Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => 'ZZ', 'mode' => $mode, 'pattern_id' => $patternId, 'category' => $course,
            'total_questions' => 10, 'max_score' => 40, 'status' => 'in_progress', 'started_at' => date('Y-m-d H:i:s', time() - 5000), 'deadline_at' => date('Y-m-d H:i:s', time() - 4000)]);
        foreach ($qs as $o => $qid) {
            Db::insert('attempt_questions', ['attempt_id' => $id, 'question_id' => $qid, 'section_id' => $sec, 'q_order' => $o]);
            Db::insert('attempt_answers', ['attempt_id' => $id, 'question_id' => $qid, 'answer_value' => $o < $right ? '2' : '3', 'answered_at' => date('Y-m-d H:i:s')]);
        }
        Attempt::submit($id, true);
        return $id;
    };
    foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G'] as $x) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZBD$TAG$x", 'name' => "ZZ Bd $x", 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    [$A, $B, $C, $D, $E, $F, $G] = array_values($students);

    // ---- a closed paper -----------------------------------------------------------------------
    $pA = $paper($A, 10);
    check('full marks scored as such', (float)Db::value('SELECT score FROM quiz_attempts WHERE id = ?', [$pA]) === 40.0);
    check('closing the paper gives the first test and full marks', $has($A, 'first_test') && $has($A, 'full_marks'));
    check('full marks remembers its paper', Db::value("SELECT ref FROM student_badges WHERE student_id = ? AND badge = 'full_marks'", [$A]) === 'attempt:' . $pA);
    check('no first place while the paper is open', !$has($A, 'rank_1'));
    check('the inbox says "New badge"', in_array('New badge', array_column(Inbox::forStudent($A), 'title'), true));

    foreach ([$B => 6, $C => 3, $D => 5, $E => 10, $F => 2] as $sid => $right) {
        $paper($sid, $right);
    }
    Badges::sweep();
    check('still none while the paper is open, with six who sat it', !$has($A, 'rank_1') && !$has($E, 'rank_1'));
    Db::update('exam_patterns', ['closes_at' => date('Y-m-d H:i:s', time() - 60)], 'id = ?', [$patternId]);
    check('the night\'s sweep checks those whose paper closed', Badges::sweep() >= 6);
    check('first place once the paper has closed; equal best scores share it', $has($A, 'rank_1') && $has($E, 'rank_1') && !$has($B, 'rank_1'));
    check('first place remembers its test', Db::value("SELECT ref FROM student_badges WHERE student_id = ? AND badge = 'rank_1'", [$A]) === 'mock:' . $patternId);

    // ---- results hidden -------------------------------------------------------------------------
    set_setting('show_result_to_student', '0');
    settings_cache(true);
    $paper($G, 10);
    check('while results are hidden, full marks is not given', $has($G, 'first_test') && !$has($G, 'full_marks'));
    check('nor offered on the page', !isset(Badges::offered()['full_marks']) && !isset(Badges::offered()['rank_1']));
    set_setting('show_result_to_student', '1');
    settings_cache(true);

    // ---- counts ---------------------------------------------------------------------------------
    for ($i = 0; $i < 9; $i++) {
        $paper($C, 3);
    }
    check('100 questions answered', $has($C, 'questions_100') && !$has($C, 'questions_500'));
    $answers = array_column(Db::all('SELECT aa.id FROM attempt_answers aa JOIN quiz_attempts a ON a.id = aa.attempt_id WHERE a.student_id = ? ORDER BY aa.id', [$D]), 'id');
    foreach (array_slice($answers, 0, 7) as $day => $aid) {
        Db::update('attempt_answers', ['answered_at' => date('Y-m-d 10:00:00', strtotime("-$day day"))], 'id = ?', [(int)$aid]);
    }
    Badges::check($D);
    check('seven days in a row', $has($D, 'streak_7') && !$has($D, 'streak_30'));
    $bid = Db::insert('batches', ['name' => "ZZ BD $tag", 'is_active' => 1]);
    for ($i = 0; $i < 10; $i++) {
        $lectures[] = $lid = Db::insert('lectures', ['title' => "ZZ bd lec $i $tag", 'provider' => 'youtube', 'video_ref' => 'aqz-KE-bpKQ', 'batch_id' => $bid, 'status' => 'published']);
        if ($i < 9) {
            Db::insert('lecture_views', ['lecture_id' => $lid, 'student_id' => $F, 'percent' => 95, 'completed_at' => date('Y-m-d H:i:s')]);
        }
    }
    Badges::check($F, ['lectures']);
    check('nine lectures are not ten', !$has($F, 'lectures_10'));
    Db::insert('lecture_views', ['lecture_id' => $lid, 'student_id' => $F, 'percent' => 92, 'completed_at' => date('Y-m-d H:i:s')]);
    check('ten lectures watched through', Badges::check($F, ['lectures']) === ['lectures_10'] && $has($F, 'lectures_10'));
    Db::run('DELETE FROM batches WHERE id = ?', [$bid]);

    // ---- what does not count ------------------------------------------------------------------
    $daily = Student::save(0, ['roll_no' => "ZZBD{$TAG}H", 'name' => 'ZZ Bd H', 'is_active' => 1], 'secret123');
    $students['H'] = $daily;
    $paper($daily, 10, 'daily');
    check('a daily set is not a test', !$has($daily, 'first_test') && !$has($daily, 'full_marks'));
    $guest = $paper(null, 10);
    check('a guest earns nothing', !Db::value('SELECT 1 FROM student_badges WHERE student_id = 0'));
    Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$guest]);

    // ---- pages ----------------------------------------------------------------------------------------
    $jar = (string)tempnam(sys_get_temp_dir(), 'bd');
    $jars[] = $jar;
    $l = http($jar, 'student/login.php')['body'];
    http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZBD{$TAG}A", 'password' => 'secret123']);
    $page = http($jar, 'student/badges.php');
    check('the badges page: earned with the day, the rest with how far', $page['code'] === 200 && str_contains($page['body'], 'Full marks') && str_contains($page['body'], 'Earned ' . date('j M Y'))
        && str_contains($page['body'], '10 of 100') && str_contains($page['body'], 'Top of the test'));
    $home = http($jar, 'student/home.php')['body'];
    check('the dashboard shows the badges, and the menu links them', str_contains($home, 'aria-label="Badges"') && str_contains($home, 'bdg-ico') && str_contains($home, 'student/badges.php'));
    check('a teacher and a parent read the titles', in_array('Full marks', Badges::titles($A), true) && isset(Guardian::overview($A)['badges']['full_marks']));

    // ---- switched off --------------------------------------------------------------------------
    set_setting('feature_badges', '0');
    settings_cache(true);
    check('off: nothing is added', Badges::check($B) === [] && !$has($B, 'questions_100'));
    check('off: the page is gone and the dashboard card too', http($jar, 'student/badges.php')['code'] === 404 && !str_contains(http($jar, 'student/home.php')['body'], 'aria-label="Badges"'));
    check('off: what was earned stays', $has($A, 'full_marks'));
    set_setting('feature_badges', '1');
    settings_cache(true);

    // ---- the student's data -------------------------------------------------------------------
    $ex = MyData::export($A);
    check('the data download lists them', in_array('Full marks', array_column($ex['badges'] ?? [], 'badge'), true));
    Badges::eraseStudent($A);
    check('erasing removes them', !Db::value('SELECT 1 FROM student_badges WHERE student_id = ?', [$A]));
    check('MyData::erase() calls it', str_contains((string)file_get_contents(__DIR__ . '/../lib/MyData.php'), 'Badges::eraseStudent($id)'));
} finally {
    foreach ($lectures as $lid) {
        Db::run('DELETE FROM lecture_views WHERE lecture_id = ?', [$lid]);
        Db::run('DELETE FROM lectures WHERE id = ?', [$lid]);
    }
    if ($patternId) {
        Db::run('DELETE FROM attempt_answers WHERE attempt_id IN (SELECT id FROM quiz_attempts WHERE pattern_id = ?)', [$patternId]);
        Db::run('DELETE FROM attempt_questions WHERE attempt_id IN (SELECT id FROM quiz_attempts WHERE pattern_id = ?)', [$patternId]);
        Db::run('DELETE FROM quiz_attempts WHERE pattern_id = ?', [$patternId]);
        Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$patternId]);
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$patternId]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'student_badges', 'lecture_views'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    if ($chapterId) {
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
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
