<?php
// Written answers in class tests (migration 053, decision F27): a teacher
// writes one (marks required) and sends it in a test (its own section, the
// Modern screen only). Students type a long answer or add photos (type from
// the content, at most three, removable), or leave it blank; marking leaves
// written ones pending and adds up the rest. Photos open to their student,
// the test's teacher and its admin, never another student or teacher or the
// bare address. Results wait while any answer waits; the teacher's marks
// stay within the question's worth, the paper is added up again, and after
// publishing the student sees the marks, the word and the model answer.
// Erasing an account removes its photos and text and keeps the marks.
// Removes everything it made, and puts settings back.
//
//     php tools/test_subjective.php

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
function http(string $jar, string $p, $post = null, bool $multipart = false): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post) && !$multipart) {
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
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'type' => (string)curl_getinfo($c, CURLINFO_CONTENT_TYPE)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function quiz_token(string $h): string
{
    preg_match('/csrfToken: "([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}

check('migration 053 has run here', (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'answer_checks'"));

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$jars = [];
$chapter = 0;
$tmp = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_class_tests', 'show_result_to_student', 'show_solutions_after'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_class_tests', '1');
set_setting('show_result_to_student', '1');
set_setting('show_solutions_after', '1');
settings_cache(true);
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$png = static function (string $name) use (&$tmp): string {
    $f = sys_get_temp_dir() . "/$name.png";
    $im = imagecreatetruecolor(40, 30);
    imagefill($im, 0, 0, imagecolorallocate($im, 200, 220, 240));
    imagepng($im, $f);
    $tmp[] = $f;
    return $f;
};

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_sj_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ sj $k", 'role' => $role]);
    }
    $b1 = Batch::save(['name' => "ZZ SJ1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ SJ2 $tag", 'is_active' => 1]);
    $batches = [$b1, $b2];
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['t2'], 0);
    foreach (['A', 'B', 'C'] as $x) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZSJ{$TAG}$x", 'name' => "ZZ Sj $x", 'batch_id' => $b1, 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    $chapter = Db::insert('chapters', ['name' => "ZZ SJ chapter $tag", 'category' => Course::names()[0] ?? 'IIT-JEE Mains', 'is_visible' => 1]);
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'sj');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_sj_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $student = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'sj');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZSJ$TAG$x", 'password' => 'secret123']);
        return $jar;
    };

    // ---- writing and sending ----------------------------------------------------------------
    $t = $sign('t');
    $e = http($t, 'teacher/question_edit.php');
    check('the editor offers a written answer', str_contains($e['body'], 'value="subjective"') && str_contains($e['body'], 'Marks it is worth'));
    $write = static fn(array $f) => http($t, 'teacher/question_edit.php', ['_csrf' => csrf($e['body']), 'chapter_id' => $chapter, 'difficulty' => 'medium'] + $f);
    $write(['question_type' => 'subjective', 'question' => "ZZ explain inertia $tag"]);
    check('a written question needs its marks', !Db::value('SELECT 1 FROM teacher_questions WHERE owner_id = ?', [$staff['t']]));
    $write(['question_type' => 'subjective', 'question' => "ZZ explain inertia $tag", 'marks' => '5', 'solution' => 'Model: a body keeps its state of motion.']);
    $write(['question_type' => 'single', 'question' => "ZZ pick one $tag", 'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => [2]]);
    $pool = Db::all('SELECT * FROM teacher_questions WHERE owner_id = ? ORDER BY id', [$staff['t']]);
    check('written and single questions saved', count($pool) === 2 && $pool[0]['question_type'] === 'subjective' && (float)$pool[0]['marks'] === 5.0 && $pool[0]['correct_options'] === null);

    $tid = TeacherTest::save($staff['t'], ['batch_ids' => [$b1], 'title' => "ZZ written test $tag", 'opens' => date('Y-m-d\TH:i', strtotime('-5 minutes')),
        'closes' => date('Y-m-d\TH:i', strtotime('+1 hour'))] + TeacherTest::blank());
    TeacherTest::addPool($staff['t'], $tid, array_column($pool, 'id'));
    TeacherTest::send($staff['t'], $tid);
    $test = TeacherTest::find($tid);
    $sections = Pattern::sections((int)$test['pattern_id']);
    $written = array_values(array_filter($sections, static fn($s) => $s['question_type'] === 'subjective'));
    check('a written section of its own, worth its marks', count($sections) === 2 && count($written) === 1 && (float)$written[0]['marks_correct'] === 5.0
        && str_contains($written[0]['name'], '5 marks'));
    check('the paper is for the Modern screen only', Db::value('SELECT ui_allowed FROM exam_patterns WHERE id = ?', [(int)$test['pattern_id']]) === 'modern');
    $items = TeacherTest::items($tid);
    $wq = 0;
    $sq = 0;
    foreach ($items as $i) {
        $i['q']['question_type'] === 'subjective' ? $wq = (int)$i['question_id'] : $sq = (int)$i['question_id'];
    }
    check('every sent question knows its section', !array_filter($items, static fn($i) => $i['section_id'] === null));

    // ---- sitting it ----------------------------------------------------------------------------
    $papers = [];
    $start = static function (string $x) use ($student, $tid, &$papers, $students): string {
        $jar = $student($x);
        $in = http($jar, "student/instructions.php?mode=teacher&t=$tid");
        http($jar, 'student/start.php', ['_csrf' => csrf($in['body']), 'mode' => 'teacher', 't' => $tid, 'ui_mode' => 'exam_center', 'ec_ready' => 1]);
        $papers[$x] = TeacherTest::attemptOf($tid, $students[$x]);
        return $jar;
    };
    $sa = $start('A');
    check('a written paper starts on Modern even when Exam Center is asked for', $papers['A'] && $papers['A']['ui_mode'] === 'modern');
    $quiz = http($sa, 'student/quiz.php');
    check('the screen gets the written question, without its model answer', str_contains($quiz['body'], '"question_type":"subjective"') && !str_contains($quiz['body'], 'Model: a body keeps'));
    $tok = quiz_token($quiz['body']);
    $long = str_repeat('Inertia is the tendency to stay as it is. ', 25);
    $r = http($sa, 'student/save_answer.php', ['csrf_token' => $tok, 'attempt_id' => (int)$papers['A']['id'], 'items' => json_encode([
        ['q' => $wq, 'a' => $long, 's' => 1, 'v' => 1], ['q' => $sq, 'a' => '2', 's' => 2, 'v' => 1]])]);
    check('a long typed answer is kept whole', (string)Db::value('SELECT answer_value FROM attempt_answers WHERE attempt_id = ? AND question_id = ?', [(int)$papers['A']['id'], $wq]) === trim($long), $r['body']);
    $up = static fn(string $jar, int $aid, int $q, string $file, string $tok) => json_decode(http($jar, 'student/answer_photo.php',
        ['csrf_token' => $tok, 'attempt_id' => $aid, 'question_id' => $q, 'photo' => new CURLFile($file, 'image/png', 'p.png')], true)['body'], true);
    $res = $up($sa, (int)$papers['A']['id'], $wq, $png("zzsj1_$tag"), $tok);
    check('a photo is kept', ($res['ok'] ?? false) && count($res['files']) === 1, json_encode($res));
    $fake = sys_get_temp_dir() . "/zzsj_fake_$tag.png";
    file_put_contents($fake, '<?php echo 1;');
    $tmp[] = $fake;
    $res2 = $up($sa, (int)$papers['A']['id'], $wq, $fake, $tok);
    check('a file that is not a photo is refused, whatever its name', !($res2['ok'] ?? true) && str_contains((string)$res2['error'], 'not a photo'));
    $res3 = $up($sa, (int)$papers['A']['id'], $sq, $png("zzsj2_$tag"), $tok);
    check('photos go with a written question only', !($res3['ok'] ?? true));
    $up($sa, (int)$papers['A']['id'], $wq, $png("zzsj3_$tag"), $tok);
    $up($sa, (int)$papers['A']['id'], $wq, $png("zzsj4_$tag"), $tok);
    $res4 = $up($sa, (int)$papers['A']['id'], $wq, $png("zzsj5_$tag"), $tok);
    check('at most three photos', !($res4['ok'] ?? true) && count(TeacherTest::files((int)$papers['A']['id'])[$wq] ?? []) === 3);
    $files = TeacherTest::files((int)$papers['A']['id'])[$wq];
    $rm = json_decode(http($sa, 'student/answer_photo.php', ['csrf_token' => $tok, 'attempt_id' => (int)$papers['A']['id'], 'question_id' => $wq, 'action' => 'remove', 'file_id' => (int)$files[2]['id']])['body'], true);
    clearstatcache();
    check('a photo can be taken off', ($rm['ok'] ?? false) && count($rm['files']) === 2 && !is_file(APP_ROOT . '/' . $files[2]['path']));
    check('photo files are named by us', (bool)preg_match('~^uploads/answers/\d+_\d+_[0-9a-f]{16}\.png$~', (string)$files[0]['path']));

    $sb = $start('B');
    $qb = http($sb, 'student/quiz.php');
    $up($sb, (int)$papers['B']['id'], $wq, $png("zzsjb_$tag"), quiz_token($qb['body']));
    $sc = $start('C');
    foreach (['A', 'B', 'C'] as $x) {
        Attempt::submit((int)$papers[$x]['id']);
        $papers[$x] = Attempt::find((int)$papers[$x]['id']);
    }
    $res = static fn(string $x, int $q) => Db::value('SELECT result FROM attempt_answers WHERE attempt_id = ? AND question_id = ?', [(int)$papers[$x]['id'], $q]);
    check('a typed answer waits for marks', $res('A', $wq) === 'pending');
    check('photos alone are an answer too', $res('B', $wq) === 'pending');
    check('a blank one is left blank', $res('C', $wq) === 'unattempted');
    check('the rest is marked as ever', (float)$papers['A']['score'] === 4.0 && (float)$papers['A']['max_score'] === 9.0, $papers['A']['score'] . ' / ' . $papers['A']['max_score']);
    $late = $up($sa, (int)$papers['A']['id'], $wq, $png("zzsj6_$tag"), $tok);
    check('no photo after the paper is closed', !($late['ok'] ?? true));

    // ---- who may see a photo -----------------------------------------------------------------------
    $fa = (int)$files[0]['id'];
    $own = http($sa, "student/answer_file.php?id=$fa");
    check('the student opens their own photo', $own['code'] === 200 && str_starts_with($own['type'], 'image/png'));
    check('another student cannot', http($sb, "student/answer_file.php?id=$fa")['code'] === 404);
    check('the bare address is refused', http($sa, $files[0]['path'])['code'] === 403);
    check('the test\'s teacher opens it', http($t, "teacher/answer_file.php?id=$fa")['code'] === 200);
    $t2 = $sign('t2');
    check('another teacher cannot', http($t2, "teacher/answer_file.php?id=$fa")['code'] === 404);
    $ad = $sign('ad');
    check('the admin opens it', http($ad, "admin/answer_file.php?id=$fa")['code'] === 200);

    // ---- checking and publishing ------------------------------------------------------------------
    Db::run('UPDATE teacher_tests SET closes_at = NOW() - INTERVAL 5 MINUTE, opens_at = NOW() - INTERVAL 70 MINUTE WHERE id = ?', [$tid]);
    $test = TeacherTest::find($tid);
    check('results wait for the written answers', str_starts_with((string)TeacherTest::publishBlock($test), '2 written answers still to check'));
    $c = curl_init(BASE . 'qbank/notices.php');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEFILE => $t, CURLOPT_HTTPHEADER => ['Accept: application/json', 'Sec-Fetch-Dest: empty']]);
    $bell = json_decode((string)curl_exec($c), true);
    check('the bell asks for marks', in_array('Written answers to check', array_column($bell['items'] ?? [], 'title'), true));
    $cp = http($t, "teacher/test_check.php?id=$tid");
    check('the check page shows the answers and photos', $cp['code'] === 200 && str_contains($cp['body'], 'Inertia is the tendency') && str_contains($cp['body'], 'teacher/answer_file.php?id=' . $fa)
        && str_contains($cp['body'], 'Left blank') && !str_contains($cp['body'], '@example'));
    check('another teacher cannot open it', http($t2, "teacher/test_check.php?id=$tid")['code'] === 302);
    http($t, "teacher/test_check.php?id=$tid&q=$wq", ['_csrf' => csrf($cp['body']), 'marks' => [(int)$papers['A']['id'] => '6']]);
    check('marks above the question\'s worth are refused', $res('A', $wq) === 'pending');
    http($t, "teacher/test_check.php?id=$tid&q=$wq", ['_csrf' => csrf($cp['body']), 'marks' => [(int)$papers['A']['id'] => '3.5', (int)$papers['B']['id'] => ''],
        'feedback' => [(int)$papers['A']['id'] => 'Good, but give an example.']]);
    $a = Attempt::find((int)$papers['A']['id']);
    check('marked part right, and the paper added up again', $res('A', $wq) === 'partial' && (float)$a['score'] === 7.5 && (int)$a['partial_count'] === 1, (string)$a['score']);
    check('a blank box leaves an answer waiting', $res('B', $wq) === 'pending' && str_starts_with((string)TeacherTest::publishBlock($test), '1 written answer'));
    TeacherTest::check(['id' => $staff['ad'], 'role' => ROLE_ADMIN], $test, (int)$papers['B']['id'], $wq, '5', '');
    check('an admin may check too, full marks are correct', $res('B', $wq) === 'correct' && (int)Db::value('SELECT checked_by FROM answer_checks WHERE attempt_id = ?', [(int)$papers['B']['id']]) === $staff['ad']);
    $threw = false;
    try {
        TeacherTest::check(['id' => $staff['t2'], 'role' => ROLE_TEACHER], $test, (int)$papers['A']['id'], $wq, '5', '');
    } catch (InvalidArgumentException $ex) {
        $threw = true;
    }
    check('another teacher cannot check', $threw);
    TeacherTest::publish(['id' => $staff['t'], 'role' => ROLE_TEACHER], $tid);
    check('published once every answer has marks', (bool)Db::value('SELECT results_at FROM teacher_tests WHERE id = ?', [$tid]));
    $rp = http($sa, 'student/result.php');
    check('the student sees the marks, the word and the model answer', str_contains($rp['body'], '3.5 of 5 marks') && str_contains($rp['body'], 'Good, but give an example.')
        && str_contains($rp['body'], 'Model answer') && str_contains($rp['body'], 'student/answer_file.php?id=' . $fa));
    check('a part-right written answer is not called wrong where the marks went', str_contains($rp['body'], 'not fully right') && !str_contains($rp['body'], 'still wrong'));
    $tv = http($t, 'teacher/attempt.php?id=' . (int)$papers['A']['id']);
    check('the teacher\'s paper view shows it', $tv['code'] === 200 && str_contains($tv['body'], '3.5 of 5 marks') && str_contains($tv['body'], 'Written answer'));

    // ---- erasing --------------------------------------------------------------------------------------
    MyData::erase($students['A']);
    clearstatcache();
    check('erasing removes the photos and the text, the marks stay', !is_file(APP_ROOT . '/' . $files[0]['path'])
        && !TeacherTest::files((int)$papers['A']['id'])
        && Db::value('SELECT answer_value FROM attempt_answers WHERE attempt_id = ? AND question_id = ?', [(int)$papers['A']['id'], $wq]) === null
        && (float)Attempt::find((int)$papers['A']['id'])['score'] === 7.5);
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach (Db::all('SELECT id, pattern_id FROM teacher_tests WHERE teacher_id IN (' . implode(',', array_map('intval', $staff ?: [0])) . ')') as $row) {
        $qids = array_map('intval', array_column(Db::all('SELECT question_id FROM teacher_test_items WHERE test_id = ? AND pool_question_id IS NOT NULL AND question_id IS NOT NULL', [$row['id']]), 'question_id'));
        foreach (Db::all('SELECT id FROM quiz_attempts WHERE teacher_test_id = ?', [$row['id']]) as $att) {
            TeacherTest::eraseAttempt((int)$att['id']);
            Db::run('DELETE FROM mail_queue WHERE ref = ?', ['result:' . (int)$att['id']]);
            Db::run('DELETE FROM quiz_attempts WHERE id = ?', [(int)$att['id']]);
        }
        Db::run('DELETE FROM teacher_tests WHERE id = ?', [$row['id']]);
        if ($qids) {
            Db::run('DELETE FROM questions WHERE id IN (' . implode(',', $qids) . ')');
        }
        if ($row['pattern_id']) {
            Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [(int)$row['pattern_id']]);
            Db::run('DELETE FROM exam_patterns WHERE id = ?', [(int)$row['pattern_id']]);
        }
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM teacher_questions WHERE owner_id = ?', [$id]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'student_questions'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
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
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_sj_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'test'");
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach (array_merge($jars, $tmp) as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
