<?php
// Class tests and the teacher's own question pool (migration 052, decision
// F25): a teacher writes questions (bad ones refused, another teacher cannot
// open them), makes a test only for their batches, builds it from the pool
// and the bank, changes its times until it opens, and sends it (a hidden
// pattern with the test's marking, frozen copies kept out of the bank's
// pages and the AI checker). A student of the batch sits it once, a student
// of another batch cannot; marks stay hidden (result page, home, notebook,
// no email, not a test for "tests a day") until the teacher publishes, which
// waits for the close and is the test's teacher's or an admin's; a copy
// cannot be reported to the bank; retry never makes practice of it; a pool
// question deleted later leaves the sat paper whole; the switches close it.
// Removes everything it made, and puts settings back.
//
//     php tools/test_teacher_tests.php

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
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'head' => substr($r, 0, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}

check('migration 052 has run here', TeacherTest::ready() && (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quiz_attempts' AND COLUMN_NAME = 'result_hidden'"));

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$jars = [];
$bank = [];
$chapter = 0;
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_class_tests', 'show_result_to_student'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_class_tests', '1');
set_setting('show_result_to_student', '1');
settings_cache(true);
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$fmt = static fn(string $when): string => date('Y-m-d\TH:i', strtotime($when));

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_tt_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ tt $k", 'role' => $role]);
    }
    $b1 = Batch::save(['name' => "ZZ TT1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ TT2 $tag", 'is_active' => 1]);
    $batches = [$b1, $b2];
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['t2'], 0);
    foreach (['A' => $b1, 'B' => $b1, 'C' => $b2] as $x => $b) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZTT{$TAG}$x", 'name' => "ZZ Tt $x", 'batch_id' => $b, 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapter = Db::insert('chapters', ['name' => "ZZ TT chapter $tag", 'category' => $course, 'is_visible' => 1]);
    for ($i = 1; $i <= 3; $i++) {
        $bank[] = Db::insert('questions', ['chapter_id' => $chapter, 'category' => $course, 'question_type' => 'single', 'question' => "ZZ bank $tag $i",
            'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '2', 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    }
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'tt');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_tt_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $student = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'tt');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZTT$TAG$x", 'password' => 'secret123']);
        return $jar;
    };

    // ---- the pool -----------------------------------------------------------------------------
    $t = $sign('t');
    $p = http($t, 'teacher/questions.php');
    check('the pool page opens', $p['code'] === 200 && str_contains($p['body'], 'You have not written any yet'));
    $e = http($t, 'teacher/question_edit.php');
    $write = static fn(array $f) => http($t, 'teacher/question_edit.php', ['_csrf' => csrf($e['body']), 'chapter_id' => $chapter, 'difficulty' => 'medium'] + $f);
    $write(['question_type' => 'single', 'question' => "ZZ pool single $tag", 'option1' => 'p', 'option2' => 'q', 'option3' => 'r', 'option4' => 's']);
    check('a single-correct question with no tick is refused', !Db::value('SELECT 1 FROM teacher_questions WHERE owner_id = ?', [$staff['t']]));
    $write(['question_type' => 'single', 'question' => "ZZ pool single $tag", 'option1' => 'p', 'option2' => 'q', 'option3' => '', 'option4' => 's', 'correct_options' => [3]]);
    check('an empty option is refused', !Db::value('SELECT 1 FROM teacher_questions WHERE owner_id = ?', [$staff['t']]));
    $write(['question_type' => 'single', 'question' => "ZZ pool single $tag \$v = u + at\$", 'option1' => 'p', 'option2' => 'q', 'option3' => 'r', 'option4' => 's', 'correct_options' => [3], 'solution' => 'Because r.']);
    $write(['question_type' => 'multiple', 'question' => "ZZ pool multi $tag", 'option1' => 'w', 'option2' => 'x', 'option3' => 'y', 'option4' => 'z', 'correct_options' => [1, 2]]);
    $write(['question_type' => 'numerical', 'question' => "ZZ pool num $tag", 'numerical_answer' => '9.8', 'numerical_tolerance' => '0.1']);
    $pool = Db::all('SELECT * FROM teacher_questions WHERE owner_id = ? ORDER BY id', [$staff['t']]);
    check('three questions written', count($pool) === 3 && $pool[0]['correct_options'] === '3' && $pool[1]['correct_options'] === '1,2' && (float)$pool[2]['numerical_answer'] === 9.8, json_encode(array_column($pool, 'correct_options')));
    $t2 = $sign('t2');
    $o = http($t2, 'teacher/question_edit.php?id=' . (int)$pool[0]['id']);
    check('another teacher cannot open them', $o['code'] === 302 && !TeacherTest::poolOne($staff['t2'], (int)$pool[0]['id']));
    check('the pool is never in the bank list', !(int)Db::value('SELECT COUNT(*) FROM questions WHERE question LIKE ?', ["ZZ pool % $tag%"]));

    // ---- making and building a test ---------------------------------------------------------------
    $l = http($t, 'teacher/tests.php');
    $make = static fn(array $f) => http($t, 'teacher/tests.php', $f + ['_csrf' => csrf($l['body']), 'action' => 'details', 'title' => "ZZ unit test $tag", 'duration_min' => 30,
        'opens' => $fmt('+1 day 10:00'), 'closes' => $fmt('+1 day 12:00'), 'marks_single_c' => 4, 'marks_single_w' => -1, 'marks_multi_c' => 4, 'marks_multi_w' => -2,
        'multi_partial' => 1, 'marks_num_c' => 4, 'marks_num_w' => 0, 'shuffle' => 1]);
    $make(['batch_ids' => [$b2]]);
    check('a test for another teacher\'s batch is refused', !Db::value('SELECT 1 FROM teacher_tests WHERE teacher_id = ?', [$staff['t']]));
    $make(['batch_ids' => [$b1]]);
    $tid = (int)Db::value('SELECT id FROM teacher_tests WHERE teacher_id = ?', [$staff['t']]);
    check('a draft is made', $tid > 0 && Db::value('SELECT status FROM teacher_tests WHERE id = ?', [$tid]) === 'draft');
    $sa = $student('A');
    check('a student does not see a draft', !str_contains(http($sa, 'student/tests.php')['body'], "ZZ unit test $tag"));

    $b = http($t, "teacher/test.php?id=$tid");
    check('the builder opens with the pool to add', $b['code'] === 200 && str_contains($b['body'], 'Add from your questions') && str_contains($b['body'], "ZZ pool multi $tag"));
    http($t, "teacher/test.php?id=$tid", ['_csrf' => csrf($b['body']), 'action' => 'add_pool', 'pool' => array_column($pool, 'id')]);
    http($t, "teacher/test.php?id=$tid", ['_csrf' => csrf($b['body']), 'action' => 'add_bank', 'chapter_id' => $chapter, 'type' => 'single', 'level' => '', 'count' => 2]);
    $items = TeacherTest::items($tid);
    check('three from the pool and two from the bank', count($items) === 5 && count(array_filter($items, static fn($i) => $i['from'] === 'bank')) === 2);
    http($t2, "teacher/test.php?id=$tid", ['_csrf' => csrf(http($t2, 'teacher/tests.php')['body']), 'action' => 'add_bank', 'chapter_id' => $chapter, 'type' => '', 'level' => '', 'count' => 1]);
    check('another teacher cannot add to it', count(TeacherTest::items($tid)) === 5);

    // ---- sending -----------------------------------------------------------------------------------
    http($t, "teacher/test.php?id=$tid", ['_csrf' => csrf($b['body']), 'action' => 'send']);
    $test = TeacherTest::find($tid);
    $pattern = Pattern::find((int)$test['pattern_id']);
    $sections = Pattern::sections((int)$test['pattern_id']);
    check('sent, with a hidden pattern of its own', $test['status'] === 'sent' && $pattern && $pattern['mode'] === 'teacher' && (int)$pattern['is_active'] === 0);
    check('a section for each kind, with the test\'s marking', count($sections) === 3
        && (float)$sections[1]['marks_wrong'] === -2.0 && $sections[1]['partial_scheme'] === 'jee_adv_partial' && (float)$sections[2]['marks_wrong'] === 0.0);
    $items = TeacherTest::items($tid);
    $copies = array_map(static fn($i) => (int)$i['question_id'], array_filter($items, static fn($i) => $i['from'] === 'pool'));
    $copyRows = Db::all('SELECT * FROM questions WHERE id IN (' . implode(',', $copies) . ')');
    check('each pool question has a frozen copy, never active', count($copyRows) === 3 && !array_filter($copyRows, static fn($q) => $q['source'] !== 'teacher' || (int)$q['is_active'] !== 0));
    check('bank questions are served as they are', !array_diff(array_map(static fn($i) => (int)$i['question_id'], array_filter($items, static fn($i) => $i['from'] === 'bank')), $bank));
    [$w, $wp] = Question::listWhere(['chapter_id' => $chapter]);
    $listed = array_map('intval', array_column(Db::all("SELECT q.id FROM questions q LEFT JOIN chapters c ON c.id = q.chapter_id WHERE $w", $wp), 'id'));
    check('copies stay out of the bank\'s list', !array_intersect($copies, $listed) && count($listed) === 3);
    check('copies stay out of the AI checker', !array_intersect($copies, AiFixer::candidates([$chapter], 'full')));
    check('copies stay out of chapter counts', (int)(Db::value('SELECT COUNT(*) FROM questions q WHERE q.chapter_id = ? AND ' . Question::bankSql('q'), [$chapter])) === 3);
    check('copies are never dealt in practice', Attempt::countAvailable((int)(Pattern::resolvePracticePattern($course)['id'] ?? 0), [$chapter], $course, null, 45) <= 3);
    $b = http($t, "teacher/test.php?id=$tid");
    http($t, "teacher/test.php?id=$tid", ['_csrf' => csrf($b['body']), 'action' => 'add_bank', 'chapter_id' => $chapter, 'type' => '', 'level' => '', 'count' => 1]);
    check('a sent paper cannot change', count(TeacherTest::items($tid)) === 5);

    // ---- before it opens -----------------------------------------------------------------------------
    $st = http($sa, 'student/tests.php');
    check('the student sees it coming up', $st['code'] === 200 && str_contains($st['body'], "ZZ unit test $tag") && str_contains($st['body'], 'Opens later'));
    check('it cannot start before it opens', str_starts_with((string)TeacherTest::startBlock($test, $students['A']), 'This test opens'));
    $sc = $student('C');
    $ic = http($sc, "student/instructions.php?mode=teacher&t=$tid");
    check('a student of another batch is sent away', $ic['code'] === 302 && TeacherTest::startBlock($test, $students['C']) === 'This test is for another batch.');
    http($t, "teacher/test.php?id=$tid", ['_csrf' => csrf($b['body']), 'action' => 'details', 'title' => "ZZ unit test $tag", 'duration_min' => 30,
        'opens' => $fmt('-2 minutes'), 'closes' => $fmt('+1 hour'), 'instructions' => 'Show your working.']);
    $test = TeacherTest::find($tid);
    check('its times change until it opens, the pattern with them', TeacherTest::state($test) === 'open'
        && Db::value('SELECT closes_at FROM exam_patterns WHERE id = ?', [(int)$test['pattern_id']]) === $test['closes_at']);

    // ---- sitting it ---------------------------------------------------------------------------------------
    $in = http($sa, "student/instructions.php?mode=teacher&t=$tid");
    check('the instructions page opens', $in['code'] === 200 && str_contains($in['body'], 'Class test from your teacher') && str_contains($in['body'], 'Show your working.'));
    http($sa, 'student/start.php', ['_csrf' => csrf($in['body']), 'mode' => 'teacher', 't' => $tid, 'ui_mode' => 'modern']);
    $a = TeacherTest::attemptOf($tid, $students['A']);
    check('the paper starts', $a && $a['mode'] === 'teacher' && (int)$a['result_hidden'] === 1 && (int)$a['total_questions'] === 5 && $a['deadline_at'] <= $test['closes_at']);
    $in2 = http($sa, "student/instructions.php?mode=teacher&t=$tid");
    http($sa, 'student/start.php', ['_csrf' => csrf($in2['body'] ?: $in['body']), 'mode' => 'teacher', 't' => $tid, 'ui_mode' => 'modern']);
    check('it is sat once', (int)Db::value('SELECT COUNT(*) FROM quiz_attempts WHERE teacher_test_id = ? AND student_id = ?', [$tid, $students['A']]) === 1);
    check('a class test is not one of the day\'s tests', Access::testsUsed(['id' => $students['A']]) === 0);
    $byPool = [];
    foreach ($items as $i) {
        if ($i['from'] === 'pool') {
            $byPool[$i['q']['question_type']] = (int)$i['question_id'];
        }
    }
    Attempt::saveAnswer((int)$a['id'], $byPool['single'], '3', false, true, 1);
    Attempt::saveAnswer((int)$a['id'], $byPool['multiple'], '1,3', false, true, 2);
    Attempt::saveAnswer((int)$a['id'], $byPool['numerical'], '9.85', false, true, 3);
    Attempt::submit((int)$a['id']);
    $a = Attempt::find((int)$a['id']);
    check('marked with the test\'s marking (4 - 2 + 4)', (float)$a['score'] === 6.0 && (float)$a['max_score'] === 20.0, $a['score'] . ' / ' . $a['max_score']);
    check('no result email before publishing', !Db::value('SELECT 1 FROM mail_queue WHERE ref = ?', ['result:' . (int)$a['id']]));
    $r = http($sa, 'student/result.php');
    check('the result page waits for the teacher', $r['code'] === 200 && str_contains($r['body'], 'Your teacher will publish the result') && !str_contains($r['body'], 'Your score'));
    check('home does not list it yet', !str_contains(http($sa, 'student/home.php')['body'], "ZZ unit test $tag"));
    check('the notebook does not hold its mistakes yet', !array_intersect(array_keys(Notebook::items($students['A'], 'mistakes', null, 500)), $copies));
    check('the class tests page says the answers are in', str_contains(http($sa, 'student/tests.php')['body'], 'Your answers are in'));

    // ---- results ---------------------------------------------------------------------------------------------
    $res = http($t, "teacher/test.php?id=$tid");
    check('the teacher sees the marks at once', str_contains($res['body'], 'ZZ Tt A') && str_contains($res['body'], '<b>6</b> / 20') && str_contains($res['body'], 'Not started'));
    check('publishing waits for the close', str_starts_with((string)TeacherTest::publishBlock($test), 'Results can be published once'));
    Db::run('UPDATE teacher_tests SET closes_at = NOW() - INTERVAL 5 MINUTE, opens_at = NOW() - INTERVAL 70 MINUTE WHERE id = ?', [$tid]);
    Db::run('UPDATE exam_patterns SET closes_at = NOW() - INTERVAL 5 MINUTE WHERE id = ?', [(int)$test['pattern_id']]);
    $c = curl_init(BASE . 'qbank/notices.php');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEFILE => $t, CURLOPT_HTTPHEADER => ['Accept: application/json', 'Sec-Fetch-Dest: empty']]);
    $bell = json_decode((string)curl_exec($c), true);
    check('the bell asks the teacher to publish', in_array('Results to publish', array_column($bell['items'] ?? [], 'title'), true), json_encode($bell));
    $threw = false;
    try {
        TeacherTest::publish(['id' => $staff['t2'], 'role' => ROLE_TEACHER], $tid);
    } catch (InvalidArgumentException $ex) {
        $threw = true;
    }
    check('another teacher cannot publish it', $threw && !Db::value('SELECT results_at FROM teacher_tests WHERE id = ?', [$tid]));
    $res = http($t, "teacher/test.php?id=$tid");
    http($t, "teacher/test.php?id=$tid", ['_csrf' => csrf($res['body']), 'action' => 'publish']);
    check('published', (bool)Db::value('SELECT results_at FROM teacher_tests WHERE id = ?', [$tid])
        && (int)Db::value('SELECT result_hidden FROM quiz_attempts WHERE id = ?', [(int)$a['id']]) === 0
        && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'tests.publish' AND staff_id = ?", [$staff['t']]));
    $r = http($sa, 'student/result.php');
    check('the student sees the score and answers now', str_contains($r['body'], 'Your score') && str_contains($r['body'], "ZZ pool multi $tag"));
    check('a teacher\'s question offers no bank report', substr_count($r['body'], 'Report a mistake in this question') === 2);
    check('a section named after its type says it once (2.10.6)', !str_contains($r['body'], 'Single correct · Single correct') && str_contains($r['body'], 'Single correct'));
    check('marks lost are in plain words', !str_contains($r['body'], ' Q · −'));
    http($sa, 'student/report_question.php', ['_csrf' => csrf($r['body']), 'question_id' => $byPool['single'], 'reason' => 'answer']);
    check('and a report of one is refused', !Db::value('SELECT 1 FROM question_reports WHERE question_id = ?', [$byPool['single']]));
    $before = (int)Db::value('SELECT COUNT(*) FROM quiz_attempts WHERE student_id = ?', [$students['A']]);
    http($sa, 'student/retry.php', ['_csrf' => csrf($r['body'])]);
    check('retry never makes practice of it', (int)Db::value('SELECT COUNT(*) FROM quiz_attempts WHERE student_id = ?', [$students['A']]) === $before);
    check('home lists it now', str_contains(http($sa, 'student/home.php')['body'], "ZZ unit test $tag"));
    check('the class tests page shows the result', str_contains(http($sa, 'student/tests.php')['body'], 'Result out'));

    $ad = $sign('ad');
    $al = http($ad, 'admin/teacher_tests.php');
    check('the admin sees it', $al['code'] === 200 && str_contains($al['body'], "ZZ unit test $tag") && str_contains($al['body'], 'ZZ tt t'));
    $av = http($ad, "admin/teacher_test.php?id=$tid");
    check('with its paper and answers', $av['code'] === 200 && str_contains($av['body'], 'Teacher&#039;s') && str_contains($av['body'], 'correct'));
    check('the marking list leaves it out', !str_contains(http($ad, 'admin/patterns.php')['body'], 'Class test: ZZ unit test'));

    // ---- later ---------------------------------------------------------------------------------------------------
    $q = http($t, 'teacher/questions.php');
    http($t, 'teacher/questions.php', ['_csrf' => csrf($q['body']), 'action' => 'delete', 'id' => (int)$pool[0]['id']]);
    check('a pool question deleted later leaves the sat paper whole', !TeacherTest::poolOne($staff['t'], (int)$pool[0]['id']) && count(Attempt::questions((int)$a['id'])) === 5);
    $make(['batch_ids' => [$b1], 'title' => "ZZ second $tag"]);
    $t2id = (int)Db::value('SELECT id FROM teacher_tests WHERE teacher_id = ? AND title = ?', [$staff['t'], "ZZ second $tag"]);
    $b = http($t, "teacher/test.php?id=$t2id");
    http($t, "teacher/test.php?id=$t2id", ['_csrf' => csrf($b['body']), 'action' => 'cancel']);
    check('a draft can be deleted', $t2id > 0 && !TeacherTest::find($t2id));

    set_setting('feature_class_tests', '0');
    settings_cache(true);
    check('switched off, the teacher pages are gone', http($t, 'teacher/tests.php')['code'] === 404 && http($t, 'teacher/questions.php')['code'] === 404);
    check('and the student page', http($sa, 'student/tests.php')['code'] === 404);
    set_setting('feature_class_tests', '1');
    settings_cache(true);
    Db::insert('staff_permissions', ['audience' => 'role:teacher', 'perm_key' => 'teach.tests', 'value' => 0]);
    StaffAccess::reset();
    check('a teacher without the part is kept out', http($t, 'teacher/tests.php')['code'] === 403);
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    $tests = array_map('intval', array_column(Db::all('SELECT id, pattern_id FROM teacher_tests WHERE teacher_id IN (' . implode(',', array_map('intval', $staff ?: [0])) . ')'), 'id'));
    foreach ($tests as $id) {
        $row = TeacherTest::find($id);
        $qids = array_map('intval', array_column(Db::all("SELECT question_id FROM teacher_test_items WHERE test_id = ? AND pool_question_id IS NOT NULL AND question_id IS NOT NULL", [$id]), 'question_id'));
        foreach (Db::all('SELECT id FROM quiz_attempts WHERE teacher_test_id = ?', [$id]) as $att) {
            Db::run('DELETE FROM question_reports WHERE attempt_id = ?', [(int)$att['id']]);
            Db::run('DELETE FROM mail_queue WHERE ref = ?', ['result:' . (int)$att['id']]);
            Db::run('DELETE FROM quiz_attempts WHERE id = ?', [(int)$att['id']]);
        }
        Db::run('DELETE FROM teacher_tests WHERE id = ?', [$id]);
        if ($qids) {
            Db::run('DELETE FROM questions WHERE id IN (' . implode(',', $qids) . ')');
        }
        if (!empty($row['pattern_id'])) {
            Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [(int)$row['pattern_id']]);
            Db::run('DELETE FROM exam_patterns WHERE id = ?', [(int)$row['pattern_id']]);
        }
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM teacher_questions WHERE owner_id = ?', [$id]);
    }
    foreach ($students as $id) {
        foreach (Db::all('SELECT id FROM quiz_attempts WHERE student_id = ?', [$id]) as $att) {
            Db::run('DELETE FROM quiz_attempts WHERE id = ?', [(int)$att['id']]);
        }
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'student_questions'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    if ($bank) {
        Db::run('DELETE FROM questions WHERE id IN (' . implode(',', $bank) . ')');
    }
    if ($chapter) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapter]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_tt_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'test'");
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
