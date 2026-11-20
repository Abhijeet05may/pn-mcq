<?php
// The institute teacher's panel (lib/Teacher.php, lib/Doubts.php, teacher/,
// migration 044, Phase 1.2): a teacher sees only their own batches'
// students and their closed papers, never a phone or an email; a doubt is
// theirs by batch and subject; a reply keeps who answered for the admin,
// and the student's email names nobody; the report and its CSV; putting
// students in a batch only when opened (F5), institute students only; the
// bell; each part locks under Control access. Removes every row it made.
//
//     php tools/test_teacher_panel.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

const BASE = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
function http(string $jar, string $p, ?array $post = null, array $headers = []): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_HTTPHEADER => $headers]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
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
const PAGE = ['Accept: text/html', 'Sec-Fetch-Dest: document'];

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$students = [];
$batches = [];
$attempts = [];
$doubts = [];
$patternId = 0;
$jars = [];
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience IN ('role:admin', 'role:teacher')");
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'feature_doubts'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('feature_doubts', '1');
Notify::$allowExampleDomains = true;
$SU = ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test'];

try {
    Db::run("DELETE FROM staff_permissions WHERE audience IN ('role:admin', 'role:teacher')");
    StaffAccess::reset();

    // Two questions of two subjects.
    $q1 = Db::one('SELECT q.id, c.subject_id FROM questions q JOIN chapters c ON c.id = q.chapter_id WHERE q.is_active = 1 ORDER BY q.id LIMIT 1');
    $q2 = Db::one('SELECT q.id, c.subject_id FROM questions q JOIN chapters c ON c.id = q.chapter_id WHERE q.is_active = 1 AND c.subject_id <> ? ORDER BY q.id LIMIT 1', [(int)$q1['subject_id']]);
    $otherSubject = $q2 ? (int)$q2['subject_id'] : (int)Db::insert('subjects', ['name' => "ZZ Subject $tag"]);

    foreach (['ad' => ROLE_ADMIN, 't1' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_tp_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ tp $k", 'role' => $role]);
    }
    $b1 = Batch::save(['name' => "ZZ TP1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ TP2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    Batch::addTeacher($b1, $staff['t1'], (int)$q1['subject_id']);   // t1: batch 1, the first subject only
    Batch::addTeacher($b2, $staff['t2'], 0);                          // t2: batch 2, every subject

    $mk = static function (string $suffix, ?int $batch, string $source = 'staff') use ($TAG, &$students): int {
        $id = Db::insert('students', ['roll_no' => "ZZTP$TAG$suffix", 'name' => "ZZ Tp $suffix", 'password_hash' => 'x', 'signup_source' => $source,
            'phone' => '98' . str_pad((string)random_int(0, 99999999), 8, '0'), 'email' => strtolower("zz.tp.$suffix.") . "x@example.com", 'batch_id' => $batch]);
        Batch::syncMain($id);
        $students[] = $id;
        return $id;
    };
    $s1 = $mk('A', $b1);
    $s2 = $mk('B', $b2);
    $s3 = $mk('C', null);
    $s4 = $mk('D', null, 'self');      // a user: not a teacher's to file

    $patternId = Db::insert('exam_patterns', ['name' => "ZZ TP paper $tag", 'code' => 'zztp' . $tag, 'mode' => 'mock', 'is_active' => 0]);
    $sec = Db::insert('exam_sections', ['pattern_id' => $patternId, 'section_no' => 1, 'name' => 'ZZ Part A']);
    $sit = static function (int $sid, string $status, string $when) use ($patternId, $sec, $q1, &$attempts): int {
        $id = Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => 'ZZ', 'mode' => 'mock', 'pattern_id' => $patternId, 'status' => $status,
            'started_at' => $when, 'submitted_at' => $status === 'in_progress' ? null : $when, 'score' => 4, 'max_score' => 8,
            'correct_count' => 1, 'wrong_count' => 1, 'attempted_count' => 2, 'total_questions' => 2]);
        Db::insert('attempt_questions', ['attempt_id' => $id, 'question_id' => (int)$q1['id'], 'section_id' => $sec, 'q_order' => 1]);
        Db::insert('attempt_answers', ['attempt_id' => $id, 'question_id' => (int)$q1['id'], 'answer_value' => '1', 'marks_awarded' => -1, 'result' => 'wrong', 'confidence' => 'guess', 'mistake_type' => 'careless']);
        $attempts[] = $id;
        return $id;
    };
    $a1 = $sit($s1, 'submitted', date('Y-m-d H:i:s', time() - 3600));
    $a1run = $sit($s1, 'in_progress', date('Y-m-d H:i:s'));
    $a2 = $sit($s2, 'submitted', date('Y-m-d H:i:s', time() - 7200));

    // ---- scope ------------------------------------------------------------------
    check('a teacher sees their own batch\'s student', Teacher::seesStudent($staff['t1'], $s1));
    check('not another batch\'s', !Teacher::seesStudent($staff['t1'], $s2) && !Teacher::seesStudent($staff['t1'], $s3));
    check('a closed paper of their student opens', Teacher::attempt($staff['t1'], $a1) !== null);
    check('a paper still running never does', Teacher::attempt($staff['t1'], $a1run) === null);
    check('nor another batch\'s paper', Teacher::attempt($staff['t1'], $a2) === null);
    $row = Teacher::students($staff['t1'], $b1)[0] ?? [];
    check('the students list carries no phone or email', $row && !array_key_exists('phone', $row) && !array_key_exists('email', $row) && (int)$row['tests'] === 1);
    check('another batch\'s list is empty to them', Teacher::students($staff['t1'], $b2) === []);

    // Doubts by batch and subject.
    $doubts[] = $d1 = Db::insert('doubts', ['student_id' => $s1, 'question_id' => (int)$q1['id'], 'attempt_id' => $a1, 'body' => "Doubt one $tag"]);
    if ($q2) {
        $doubts[] = $d2 = Db::insert('doubts', ['student_id' => $s1, 'question_id' => (int)$q2['id'], 'body' => "Doubt two $tag"]);
    }
    $doubts[] = $d3 = Db::insert('doubts', ['student_id' => $s2, 'question_id' => (int)$q1['id'], 'body' => "Doubt three $tag"]);
    check('a doubt of their batch and subject is theirs', Teacher::seesDoubt($staff['t1'], $d1));
    if ($q2) {
        check('one of another subject is not', !Teacher::seesDoubt($staff['t1'], $d2));
    }
    check('nor one of another batch', !Teacher::seesDoubt($staff['t1'], $d3) && Teacher::seesDoubt($staff['t2'], $d3));

    // ---- over HTTP ---------------------------------------------------------------
    $sign = static function (string $user) use ($pw, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'tp');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => $user, 'password' => $pw]);
        return $jar;
    };
    $t1 = $sign("zz_tp_t1_$tag");

    $r = http($t1, 'teacher/index.php', null, PAGE);
    check('the start page links the batch and the latest paper', $r['code'] === 200 && str_contains($r['body'], 'teacher/batch.php?id=' . $b1) && str_contains($r['body'], 'teacher/attempt.php?id=' . $a1));
    check('and shows the doubt waiting', preg_match('#<div class="stat-val">1</div><div class="stat-label">Doubts waiting#', $r['body']) === 1);
    $r = http($t1, 'teacher/batch.php?id=' . $b1, null, PAGE);
    check('the batch lists its students', $r['code'] === 200 && str_contains($r['body'], 'ZZ Tp A'));
    check('without a phone or an email', !str_contains($r['body'], '@example.com') && !preg_match('/\b98\d{8}\b/', $r['body']));
    check('another batch does not open', http($t1, 'teacher/batch.php?id=' . $b2, null, PAGE)['code'] === 302);
    $r = http($t1, 'teacher/student.php?id=' . $s1, null, PAGE);
    check('a student\'s progress opens', $r['code'] === 200 && str_contains($r['body'], 'Finished papers') && !str_contains($r['body'], '@example.com'));
    check('another batch\'s student does not', http($t1, 'teacher/student.php?id=' . $s2, null, PAGE)['code'] === 302);
    $r = http($t1, 'teacher/attempt.php?id=' . $a1, null, PAGE);
    check('a paper opens question by question, with how sure and what went wrong', $r['code'] === 200 && str_contains($r['body'], 'Correct answer') && str_contains($r['body'], 'Guess') && str_contains($r['body'], 'They say: Careless'));
    check('a running paper does not open', http($t1, 'teacher/attempt.php?id=' . $a1run, null, PAGE)['code'] === 302);
    $r = http($t1, 'teacher/report.php?id=' . $b1, null, PAGE);
    check('the batch report opens', $r['code'] === 200 && str_contains($r['body'], 'Questions most often got wrong') && str_contains($r['body'], '#' . (int)$q1['id']));
    $r = http($t1, 'teacher/report.php?id=' . $b1 . '&csv=1');
    check('its CSV has the student and no contact details', str_contains($r['body'], "ZZTP{$TAG}A") && !str_contains($r['body'], '@example.com'));

    $r = http($t1, 'teacher/doubts.php', null, PAGE);
    check('the doubts page lists theirs only', $r['code'] === 200 && str_contains($r['body'], "Doubt one $tag") && !str_contains($r['body'], "Doubt three $tag") && !str_contains($r['body'], "Doubt two $tag"));
    $tok = csrf($r['body']);
    $r = http($t1, 'teacher/doubts.php', ['_csrf' => $tok, 'id' => $d3, 'action' => 'reply', 'reply' => 'Not mine']);
    check('a doubt of another batch cannot be answered', Db::value('SELECT reply FROM doubts WHERE id = ?', [$d3]) === null);
    http($t1, 'teacher/doubts.php', ['_csrf' => $tok, 'id' => $d1, 'action' => 'reply', 'reply' => "Use the right-hand rule $tag"]);
    $d = Db::one('SELECT * FROM doubts WHERE id = ?', [$d1]);
    check('the teacher answers; who answered is kept by account', $d['status'] === 'answered' && (int)$d['replied_by_id'] === $staff['t1']);
    // The web side never queues mail to example.com (this machine's mail server is real);
    // the email is written here, as the reply would have written it.
    Notify::doubtAnswered($d1);
    $mail = Db::one("SELECT body_text FROM mail_queue WHERE kind = 'doubt_answered' AND ref = ?", ['doubt:' . $d1]);
    check('the student\'s email names nobody', $mail !== null && str_contains((string)$mail['body_text'], 'Your teacher wrote') && !str_contains((string)$mail['body_text'], 'ZZ tp t1'), (string)($mail['body_text'] ?? 'no mail'));

    $ad = $sign("zz_tp_ad_$tag");
    $r = http($ad, 'admin/doubts.php?status=answered', null, PAGE);
    check('the admin sees who answered, and the count', str_contains($r['body'], '<strong>ZZ tp t1:</strong>') && str_contains($r['body'], 'Who answered, last 30 days'));

    $nb = json_decode(http($t1, 'qbank/notices.php', null, ['Accept: application/json', 'Sec-Fetch-Dest: empty'])['body'], true);
    $titles = implode(' | ', array_map(static fn($i) => $i['title'], $nb['items'] ?? []));
    check('the teacher\'s bell has their student\'s paper', str_contains($titles, 'Paper handed in'), $titles);

    // Putting students in the batch (F5).
    $r = http($t1, 'teacher/batch.php?id=' . $b1, null, PAGE);
    check('without the right, no form to add students', !str_contains($r['body'], 'name="rolls"'));
    $r = http($t1, 'teacher/batch.php', ['_csrf' => csrf($r['body']), 'id' => $b1, 'action' => 'add_rolls', 'rolls' => "ZZTP{$TAG}C"]);
    check('and a post is refused', $r['code'] === 403 && !in_array($b1, Batch::idsOf($s3), true));
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.assign' => true], $SU);
    $r = http($t1, 'teacher/batch.php?id=' . $b1, null, PAGE);
    http($t1, 'teacher/batch.php', ['_csrf' => csrf($r['body']), 'id' => $b1, 'action' => 'add_rolls', 'rolls' => "ZZTP{$TAG}C\nZZTP{$TAG}D"]);
    check('opened, an institute student is added by roll number', in_array($b1, Batch::idsOf($s3), true));
    check('a user who made their own account is not', !in_array($b1, Batch::idsOf($s4), true));
    http($t1, 'teacher/batch.php', ['_csrf' => csrf($r['body']), 'id' => $b2, 'action' => 'add_rolls', 'rolls' => "ZZTP{$TAG}C"]);
    check('nor into another teacher\'s batch', !in_array($b2, Batch::idsOf($s3), true));
    http($t1, 'teacher/batch.php', ['_csrf' => csrf($r['body']), 'id' => $b1, 'action' => 'remove', 'ids' => [$s3]]);
    check('and a student is taken out again', !in_array($b1, Batch::idsOf($s3), true));

    // Locks.
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.attempts' => false, 'teach.reports' => false], $SU);
    check('attempts locked: the paper answers 403', http($t1, 'teacher/attempt.php?id=' . $a1, null, PAGE)['code'] === 403);
    check('reports locked: the report answers 403', http($t1, 'teacher/report.php?id=' . $b1, null, PAGE)['code'] === 403);
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.doubts' => false], $SU);
    $r = http($t1, 'teacher/index.php', null, PAGE);
    check('doubts locked: gone from the menu and the page', !str_contains($r['body'], 'teacher/doubts.php') && http($t1, 'teacher/doubts.php', null, PAGE)['code'] === 403);
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.doubts' => true], $SU);
    set_setting('feature_doubts', '0');
    check('doubts off in the Control Panel: not available', http($t1, 'teacher/doubts.php', null, PAGE)['code'] === 404);
    set_setting('feature_doubts', '1');
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience IN ('role:admin', 'role:teacher')");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($doubts as $id) {
        Db::run('DELETE FROM mail_queue WHERE ref = ?', ['doubt:' . $id]);
        Db::run('DELETE FROM doubts WHERE id = ?', [$id]);
    }
    foreach ($attempts as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    }
    if ($patternId) {
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$patternId]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM subjects WHERE name = ?', ["ZZ Subject $tag"]);
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_tp_{$k}_$tag"]);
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
