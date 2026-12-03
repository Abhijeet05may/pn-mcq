<?php
// Teacher extras (migration 046, Phase 1.3): a substitute's dated duty;
// reports in the teacher's own subjects; the needs-a-look list; notes on a
// student (staff always, the student only when shown; in their download,
// gone on erase); notices to the teacher's own batches; every paper a page
// at a time; the profile's photo and qualification; the admin's staff ID,
// joining date and employment. Removes every row and file it made.
//
//     php tools/test_teacher_extras.php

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
function http(string $jar, string $p, ?array $post = null, bool $multipart = false): array
{
    $c = curl_init(BASE . $p);
    if ($post !== null && !$multipart) {
        $post = captcha_add($jar, $p, $post);
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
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

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$attempts = [];
$jars = [];
$photo = null;
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'guest_verify'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('guest_verify', 'off');
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 'sub' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_tx_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ tx $k", 'role' => $role]);
    }
    $b1 = Batch::save(['name' => "ZZ TX1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ TX2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    $subj = (int)Db::value('SELECT c.subject_id FROM questions q JOIN chapters c ON c.id = q.chapter_id ORDER BY q.id LIMIT 1');
    Batch::addTeacher($b1, $staff['t'], $subj);

    // ---- a substitute's dated duty -------------------------------------------------
    Batch::addTeacher($b2, $staff['sub'], 0, null, date('Y-m-d', time() - 5 * 86400), date('Y-m-d', time() - 86400));
    check('a duty that has ended does not give the batch', !Teacher::hasBatch($staff['sub'], $b2) && Batch::ofTeacher($staff['sub']) === []);
    Batch::addTeacher($b2, $staff['sub'], 0, null, date('Y-m-d'), date('Y-m-d', time() + 86400));
    check('a duty running today does', Teacher::hasBatch($staff['sub'], $b2) && count(Batch::ofTeacher($staff['sub'])) === 1);
    Batch::addTeacher($b2, $staff['sub'], 0, null, date('Y-m-d', time() + 2 * 86400), null);
    check('one that starts later does not yet', !Teacher::hasBatch($staff['sub'], $b2));
    $threw = false;
    try {
        Batch::addTeacher($b2, $staff['sub'], 0, null, '2027-02-10', '2027-02-01');
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    check('a duty cannot end before it starts', $threw);
    check('the teacher\'s subjects in a batch', Teacher::subjects($staff['t'], $b1) === [$subj] && Teacher::subjects($staff['sub']) === null);

    // ---- students, attention ---------------------------------------------------------
    $mk = static function (string $x) use ($TAG, $b1, &$students): int {
        $id = Student::save(0, ['roll_no' => "ZZTX$TAG$x", 'name' => "ZZ Tx $x", 'email' => strtolower("zz.tx.$x.") . 'x@example.com', 'batch_id' => $b1, 'is_active' => 1], 'secret123');
        $students[] = $id;
        return $id;
    };
    $s1 = $mk('A');
    $s2 = $mk('B');
    foreach ([30, 35, 20] as $i => $pct) {
        $attempts[] = Db::insert('quiz_attempts', ['student_id' => $s2, 'student_name' => 'ZZ Tx B', 'mode' => 'practice', 'status' => 'submitted',
            'started_at' => date('Y-m-d H:i:s', time() - $i * 3600), 'submitted_at' => date('Y-m-d H:i:s', time() - $i * 3600), 'score' => $pct, 'max_score' => 100]);
    }
    // Students at risk (lib/AtRisk.php, 1.65.0): "no test" waits until a student has been in the batch that long.
    $att = array_column(AtRisk::forTeacher($staff['t']), 'reasons', 'id');
    check('a student new to the batch is not held to "no test"', !isset($att[$s1]['quiet']));
    Db::run('UPDATE student_batches SET joined_at = NOW() - INTERVAL 30 DAY WHERE student_id IN (?, ?)', [$s1, $s2]);
    $att = array_column(AtRisk::forTeacher($staff['t']), 'reasons', 'id');
    check('a student with no test needs a look', str_contains((string)($att[$s1]['quiet'] ?? ''), 'No test yet'));
    check('so does one with a low average', str_contains((string)($att[$s2]['marks'] ?? ''), 'Average'), json_encode($att[$s2] ?? 'none'));

    // ---- over HTTP ------------------------------------------------------------------------
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'tx');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_tx_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $t = $sign('t');
    $r = http($t, 'teacher/index.php');
    check('the start page has Needs a look and See all', str_contains($r['body'], 'Needs a look') && str_contains($r['body'], 'ZZ Tx A') && str_contains($r['body'], 'teacher/papers.php'));
    check('every paper, a page at a time', http($t, 'teacher/papers.php')['code'] === 200 && str_contains(http($t, 'teacher/papers.php')['body'], 'ZZ Tx B'));

    $p = http($t, 'teacher/student.php?id=' . $s1);
    check('the student page has notes', str_contains($p['body'], 'Your notes on ZZ Tx A'));
    http($t, 'teacher/student.php?id=' . $s1, ['_csrf' => csrf($p['body']), 'action' => 'feedback', 'body' => "Staff note $tag"]);
    http($t, 'teacher/student.php?id=' . $s1, ['_csrf' => csrf($p['body']), 'action' => 'feedback', 'body' => "Shown note $tag", 'show_student' => '1']);
    check('two notes are saved, one shown', (int)Db::value('SELECT COUNT(*) FROM teacher_feedback WHERE student_id = ?', [$s1]) === 2
        && (int)Db::value('SELECT SUM(show_student) FROM teacher_feedback WHERE student_id = ?', [$s1]) === 1);
    $s3 = Student::save(0, ['roll_no' => "ZZTX{$TAG}C", 'name' => 'ZZ Tx C', 'batch_id' => $b2, 'is_active' => 1], 'secret123');
    $students[] = $s3;
    http($t, 'teacher/student.php?id=' . $s3, ['_csrf' => csrf($p['body']), 'action' => 'feedback', 'body' => 'Not my student']);
    check('a note on a student of another batch is refused', !Db::value('SELECT 1 FROM teacher_feedback WHERE student_id = ?', [$s3]));
    $ad = $sign('ad');
    $r = http($ad, 'admin/student_edit.php?id=' . $s1);
    check('the admin sees every note, with who wrote it', str_contains($r['body'], "Staff note $tag") && str_contains($r['body'], 'ZZ tx t'));

    // The student.
    consent_ok($s1);
    Db::update('students', ['consent_version' => Privacy::VERSION], 'id = ?', [$s1]);
    $st = (string)tempnam(sys_get_temp_dir(), 'tx');
    $jars[] = $st;
    $l = http($st, 'student/login.php')['body'];
    http($st, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZTX{$TAG}A", 'password' => 'secret123']);

    // A notice to the batch.
    $n = http($t, 'teacher/notices.php');
    check('the notices page offers their batch only', str_contains($n['body'], "ZZ TX1 $tag") && !str_contains($n['body'], "ZZ TX2 $tag"));
    http($t, 'teacher/notices.php', ['_csrf' => csrf($n['body']), 'action' => 'add', 'batch_id' => $b2, 'title' => "Not mine $tag"]);
    check('a notice to another batch is refused', !Db::value('SELECT 1 FROM announcements WHERE title = ?', ["Not mine $tag"]));
    http($t, 'teacher/notices.php', ['_csrf' => csrf($n['body']), 'action' => 'add', 'batch_id' => $b1, 'title' => "Test on Friday $tag", 'body' => 'Units chapter']);
    check('a notice to their batch is posted', (bool)Db::value('SELECT 1 FROM announcements WHERE title = ? AND batch_id = ? AND created_by_id = ?', ["Test on Friday $tag", $b1, $staff['t']]));

    $h = http($st, 'student/home.php');
    check('the student sees the shown note as from their teacher, not the staff one', str_contains($h['body'], 'From your teacher') && str_contains($h['body'], "Shown note $tag") && !str_contains($h['body'], "Staff note $tag") && !str_contains($h['body'], 'ZZ tx t'));
    check('and the batch notice', str_contains($h['body'], "Test on Friday $tag"));
    $nid = (int)Db::value('SELECT id FROM announcements WHERE title = ?', ["Test on Friday $tag"]);
    $sub = $sign('sub');
    http($sub, 'teacher/notices.php', ['_csrf' => csrf(http($sub, 'teacher/notices.php')['body']), 'action' => 'remove', 'id' => $nid]);
    check('another teacher cannot remove it', (bool)Db::value('SELECT 1 FROM announcements WHERE id = ?', [$nid]));
    http($t, 'teacher/notices.php', ['_csrf' => csrf($n['body']), 'action' => 'remove', 'id' => $nid]);
    check('its teacher can', !Db::value('SELECT 1 FROM announcements WHERE id = ?', [$nid]));

    $export = MyData::export($s1);
    check('the student\'s download has the notes, without who wrote them', count($export['teacher_notes'] ?? []) === 2 && !str_contains(json_encode($export['teacher_notes']), 'ZZ tx'));

    // Locks.
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.feedback' => false, 'teach.notices' => false], ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    $r = http($t, 'teacher/student.php?id=' . $s1, ['_csrf' => csrf($p['body']), 'action' => 'feedback', 'body' => 'locked']);
    check('notes locked: a post is refused', $r['code'] === 403 && !str_contains(http($t, 'teacher/student.php?id=' . $s1)['body'], 'Your notes on'));
    check('notices locked: the page answers 403', http($t, 'teacher/notices.php')['code'] === 403);

    // Profile and the admin's details.
    $png = sys_get_temp_dir() . '/zz_tx_' . $tag . '.png';
    $im = imagecreatetruecolor(60, 60);
    imagepng($im, $png);
    imagedestroy($im);
    $pp = http($t, 'teacher/profile.php');
    http($t, 'teacher/profile.php', ['_csrf' => csrf($pp['body']), 'action' => 'details', 'display_name' => 'ZZ tx t', 'phone' => '', 'about' => '',
        'qualification' => 'M.Sc. Physics', 'photo' => new CURLFile($png, 'image/png', 'me.png')], true);
    $row = Db::one('SELECT photo, qualification FROM admin_users WHERE id = ?', [$staff['t']]);
    $photo = (string)($row['photo'] ?? '');
    check('the teacher sets a photo and a qualification', $row['qualification'] === 'M.Sc. Physics' && str_starts_with($photo, 'uploads/staff/') && is_file(APP_ROOT . '/' . $photo));
    $h = http($ad, 'admin/staff.php?edit=' . $staff['t'])['body'];
    $r = http($ad, 'admin/staff.php', ['_csrf' => csrf($h), 'id' => $staff['t'], 'username' => "zz_tx_t_$tag", 'display_name' => 'ZZ tx t', 'email' => '', 'phone' => '',
        'about' => '', 'staff_code' => 'T-014', 'qualification' => 'M.Sc. Physics', 'joined_on' => '2026-02-30', 'employment' => 'full_time', 'role' => 'teacher', 'is_active' => 1]);
    check('a wrong joining date is refused', $r['code'] === 200 && str_contains($r['body'], 'joining date'));
    http($ad, 'admin/staff.php', ['_csrf' => csrf($h), 'id' => $staff['t'], 'username' => "zz_tx_t_$tag", 'display_name' => 'ZZ tx t', 'email' => '', 'phone' => '',
        'about' => '', 'staff_code' => 'T-014', 'qualification' => 'M.Sc. Physics', 'joined_on' => '2026-02-01', 'employment' => 'full_time', 'role' => 'teacher', 'is_active' => 1]);
    $row = Db::one('SELECT staff_code, joined_on, employment FROM admin_users WHERE id = ?', [$staff['t']]);
    check('the admin sets the staff ID, joining date and employment', $row['staff_code'] === 'T-014' && $row['joined_on'] === '2026-02-01' && $row['employment'] === 'full_time');
    check('the teacher\'s profile shows them', str_contains(http($t, 'teacher/profile.php')['body'], 'T-014'));

    MyData::erase($s1);
    check('erasing the student deletes the notes on them', !Db::value('SELECT 1 FROM teacher_feedback WHERE student_id = ?', [$s1]));
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    Db::run('DELETE FROM announcements WHERE title LIKE ?', ["% $tag"]);
    foreach ($attempts as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    if ($photo && str_starts_with($photo, 'uploads/staff/') && is_file(APP_ROOT . '/' . $photo)) {
        @unlink(APP_ROOT . '/' . $photo);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_tx_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'test'");
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
    @unlink(sys_get_temp_dir() . '/zz_tx_' . $tag . '.png');
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
