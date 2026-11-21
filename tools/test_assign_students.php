<?php
// Work and tests for chosen students, topic-wise bank picks, and their
// emails (migration 067, Phase 10.2): homework for chosen students is
// seen, handed in, counted and emailed only for them; a student of another
// batch cannot be chosen; unticking all gives it back to the whole batch;
// the due reminder skips those who handed in; a class test for chosen
// students is listed, started and rostered only for them, is emailed when
// sent and before it closes, and is left off the others' report cards;
// a topic picks only its own questions and must be of the chapter; the
// pages offer "Only some students". Removes everything it made.
//
//     php tools/test_assign_students.php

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
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function refused(callable $f, string $needle = ''): bool
{
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return $needle === '' || str_contains($e->getMessage(), $needle);
    }
    return false;
}

check('migration 067 has run here', Homework::assignReady() && TeacherTest::assignReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$jars = [];
$bank = [];
$topics = [];
$chapter = 0;
$chapter2 = 0;
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'feature_homework', 'feature_class_tests'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('feature_homework', '1');
set_setting('feature_class_tests', '1');
Notify::$allowExampleDomains = true;
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$mail = static fn(string $x) => "zz-as-$tag-$x@example.com";

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    $staff['t'] = Db::insert('admin_users', ['username' => "zz_as_t_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ as t', 'role' => ROLE_TEACHER]);
    $me = ['id' => $staff['t'], 'role' => ROLE_TEACHER, 'name' => 'ZZ as t'];
    $b1 = Batch::save(['name' => "ZZ AS1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ AS2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    Batch::addTeacher($b1, $staff['t'], 0);
    foreach (['A' => $b1, 'B' => $b1, 'C' => $b2] as $x => $b) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZAS{$TAG}$x", 'name' => "ZZ As $x", 'email' => $mail($x), 'batch_id' => $b, 'is_active' => 1], 'secret123');
    }
    [$sA, $sB, $sC] = [$students['A'], $students['B'], $students['C']];
    $queued = static fn(string $kind, string $x): bool => (bool)Db::value('SELECT 1 FROM mail_queue WHERE kind = ? AND to_email = ?', [$kind, $mail($x)]);

    // ---- homework for chosen students -----------------------------------------------------------
    $due = date('Y-m-d\TH:i', strtotime('+3 days'));
    check('a student of another batch cannot be chosen', refused(fn() => Homework::create($me, ['batch_id' => $b1, 'title' => 'x', 'due' => $due, 'student_ids' => [$sC]], null), 'that batch'));
    $hw = Homework::create($me, ['batch_id' => $b1, 'title' => "ZZ hw $tag", 'due' => $due, 'student_ids' => [$sA]], null);
    check('set for one student', Homework::studentIds($hw) === [$sA]);
    check('that student sees it; the other does not', Homework::forStudentOne($sA, $hw) !== null && Homework::forStudentOne($sB, $hw) === null);
    check('the other cannot hand it in', refused(fn() => Homework::submit($sB, $hw, 'my answer', []), 'not for your batch'));
    $roster = Homework::roster(Homework::find($hw));
    check('the roster lists only the chosen student', count($roster) === 1 && (int)$roster[0]['student_id'] === $sA);
    $row = array_values(array_filter(Homework::listForTeacher($staff['t']), static fn($r) => (int)$r['id'] === $hw))[0] ?? [];
    check('the list counts one student and says chosen', (int)($row['students'] ?? 0) === 1 && (int)($row['chosen'] ?? 0) === 1);
    check('only the chosen student is emailed', $queued('homework_new', 'A') && !$queued('homework_new', 'B'));
    Homework::update($staff['t'], $hw, ['title' => "ZZ hw $tag", 'due' => $due, 'student_ids' => []]);
    check('unticking all gives it back to the whole batch', Homework::studentIds($hw) === [] && Homework::forStudentOne($sB, $hw) !== null);

    $soon = Homework::create($me, ['batch_id' => $b1, 'title' => "ZZ soon $tag", 'due' => date('Y-m-d\TH:i', strtotime('+5 hours')), 'student_ids' => [$sA, $sB]], null);
    Homework::submit($sA, $soon, 'done it', []);
    Homework::queueDueReminders();
    check('the due reminder goes to who has not handed in', $queued('homework_due', 'B') && !$queued('homework_due', 'A'));

    $t = (string)tempnam(sys_get_temp_dir(), 'as');
    $jars[] = $t;
    $h = http($t, 'login.php')['body'];
    http($t, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_as_t_$tag", 'password' => $pw]);
    $page = http($t, 'teacher/homework.php');
    check('the homework page offers "Only some students"', $page['code'] === 200 && str_contains($page['body'], 'Only some students') && str_contains($page['body'], 'ZZ As B'));
    http($t, 'teacher/homework.php', ['_csrf' => csrf($page['body']), 'action' => 'save', 'id' => 0, 'batch_id' => $b1, 'title' => "ZZ form $tag", 'due' => $due, 'student_ids' => [$sB]]);
    $formHw = (int)Db::value('SELECT id FROM homework WHERE title = ?', ["ZZ form $tag"]);
    check('set from the page for the ticked student', $formHw > 0 && Homework::studentIds($formHw) === [$sB]);

    // ---- topic-wise bank picks --------------------------------------------------------------------
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapter = Db::insert('chapters', ['name' => "ZZ AS chapter $tag", 'category' => $course, 'is_visible' => 1]);
    $chapter2 = Db::insert('chapters', ['name' => "ZZ AS chapter2 $tag", 'category' => $course, 'is_visible' => 1]);
    $topics[] = $tp1 = Db::insert('topics', ['chapter_id' => $chapter, 'name' => "ZZ Topic one $tag"]);
    $topics[] = $tp2 = Db::insert('topics', ['chapter_id' => $chapter2, 'name' => "ZZ Topic other $tag"]);
    for ($i = 1; $i <= 4; $i++) {
        $bank[] = Db::insert('questions', ['chapter_id' => $chapter, 'category' => $course, 'question_type' => 'single', 'question' => "ZZ as bank $tag $i",
            'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '2', 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual',
            'topic_id' => $i <= 2 ? $tp1 : null]);
    }
    $open = date('Y-m-d\TH:i', strtotime('-5 minutes'));
    $close = date('Y-m-d\TH:i', strtotime('+10 hours'));
    $base = TeacherTest::blank();
    $tt = TeacherTest::save($staff['t'], ['title' => "ZZ test $tag", 'opens' => $open, 'closes' => $close, 'batch_ids' => [$b1], 'student_ids' => [$sA]] + $base);
    check('a topic of another chapter is refused', refused(fn() => TeacherTest::addBank($staff['t'], $tt, $chapter, '', '', 5, $tp2), 'topic of that chapter'));
    $n = TeacherTest::addBank($staff['t'], $tt, $chapter, '', '', 5, $tp1);
    $picked = array_map('intval', array_column(Db::all('SELECT bank_question_id FROM teacher_test_items WHERE test_id = ?', [$tt]), 'bank_question_id'));
    check('a topic picks only its own questions', $n === 2 && !array_diff($picked, array_slice($bank, 0, 2)), json_encode($picked));
    $tb = http($t, "teacher/test.php?id=$tt");
    check('the builder offers the topic and "Only some students"', str_contains($tb['body'], "ZZ Topic one $tag") && str_contains($tb['body'], 'Only some students'));

    // ---- a class test for chosen students -----------------------------------------------------------
    check('a student outside the ticked batches cannot be chosen', refused(fn() => TeacherTest::save($staff['t'], ['title' => 'x', 'opens' => $open, 'closes' => $close, 'batch_ids' => [$b1], 'student_ids' => [$sC]] + $base), 'chosen batches'));
    check('the test is for the chosen student only', TeacherTest::studentIds($tt) === [$sA]);
    TeacherTest::send($staff['t'], $tt);
    $test = TeacherTest::find($tt);
    check('sending emails only the chosen student', $queued('class_test_new', 'A') && !$queued('class_test_new', 'B'));
    check('listed for the chosen student, not the other', (bool)array_filter(TeacherTest::forStudent($sA), static fn($r) => (int)$r['id'] === $tt)
        && !array_filter(TeacherTest::forStudent($sB), static fn($r) => (int)$r['id'] === $tt));
    check('the other cannot start it', TeacherTest::startBlock($test, $sB) !== null && TeacherTest::startBlock($test, $sA) === null);
    $ros = TeacherTest::roster($test);
    check('the roster lists only the chosen student', count($ros) === 1 && (int)$ros[0]['id'] === $sA);
    // Closing within the day: the reminder goes to the chosen student who has not started.
    Db::run('UPDATE teacher_tests SET closes_at = NOW() + INTERVAL 3 HOUR WHERE id = ?', [$tt]);
    TeacherTest::queueDueReminders();
    check('the closing reminder goes to the chosen student only', $queued('class_test_due', 'A') && !$queued('class_test_due', 'B'));

    // ---- report cards leave it off the others -----------------------------------------------------
    $term = ['id' => 0, 'batch_id' => $b1, 'starts_on' => date('Y-m-d', strtotime('-10 days')), 'ends_on' => date('Y-m-d', strtotime('+10 days'))];
    Db::run('UPDATE teacher_tests SET results_at = NOW() WHERE id = ?', [$tt]);
    $cards = ReportCard::cards($term);
    $titles = static fn(int $sid): array => array_column($cards[$sid]['tests'] ?? [], 'title');
    check('the chosen student\'s card has the test; the other\'s does not', in_array("ZZ test $tag", $titles($sA), true) && !in_array("ZZ test $tag", $titles($sB), true));
    check('homework for one student counts only on their card', ($cards[$sA]['homework']['set'] ?? 0) === 2 && ($cards[$sB]['homework']['set'] ?? 0) === 3,
        json_encode([$cards[$sA]['homework'] ?? null, $cards[$sB]['homework'] ?? null]));
    check('all three kinds are Profile switches', Notify::KINDS['homework_new']['student'] && Notify::KINDS['class_test_due']['optional'] && Notify::KINDS['homework_due']['student']);
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach (['A', 'B', 'C'] as $x) {
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$mail($x)]);
    }
    foreach (Db::all('SELECT id, pattern_id FROM teacher_tests WHERE teacher_id = ?', [(int)($staff['t'] ?? 0)]) as $row) {
        Db::run('DELETE FROM quiz_attempts WHERE teacher_test_id = ?', [(int)$row['id']]);
        Db::run('DELETE FROM teacher_tests WHERE id = ?', [(int)$row['id']]);
        if ($row['pattern_id']) {
            Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [(int)$row['pattern_id']]);
            Db::run('DELETE FROM exam_patterns WHERE id = ?', [(int)$row['pattern_id']]);
        }
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM homework WHERE batch_id = ?', [$id]);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'homework_submissions'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    if ($bank) {
        Db::run('DELETE FROM questions WHERE id IN (' . implode(',', $bank) . ')');
    }
    foreach ($topics as $id) {
        Db::run('DELETE FROM topics WHERE id = ?', [$id]);
    }
    foreach (array_filter([$chapter, $chapter2]) as $id) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_as_t_$tag"]);
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
