<?php
// The teacher's own report, the sheet permission, and the audit of a
// teacher's work (1.40.0, Phase 10.3): a month counts classes planned,
// taught, cancelled, missed, extra and covered, homework set and checked,
// doubts and their time, and notes on students; the teacher opens My
// report with every part locked; the admin opens the same for a teacher;
// "Download sheets" switched off hides and refuses the CSV; homework set
// and re-marked, a class marked, an extra class, attendance changed after
// marking, notes on students, a class test sent and cancelled are each a
// line in Staff activity, and a first marking is not. Removes what it made.
//
//     php tools/test_teacher_report.php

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
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'type' => (string)curl_getinfo($c, CURLINFO_CONTENT_TYPE), 'body' => substr($r, $hs)];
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
$jars = [];
$chapter = 0;
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'feature_timetable', 'feature_attendance', 'feature_homework', 'feature_class_tests', 'feature_doubts'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
foreach (['feature_timetable', 'feature_attendance', 'feature_homework', 'feature_class_tests', 'feature_doubts'] as $k) {
    set_setting($k, '1');
}
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$M = '2026-10';
$audit = static fn(string $action, string $like): bool => (bool)Db::value('SELECT 1 FROM staff_audit WHERE action = ? AND target LIKE ?', [$action, "%$like%"]);

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 'o' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_tr_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ tr $k $tag", 'role' => $role]);
    }
    $me = ['id' => $staff['t'], 'role' => ROLE_TEACHER, 'name' => "ZZ tr t $tag"];
    $b1 = Batch::save(['name' => "ZZ TR1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ TR2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['o'], 0);
    $students['A'] = $sA = Student::save(0, ['roll_no' => "ZZTR{$TAG}A", 'name' => "ZZ Tr A $tag", 'batch_id' => $b1, 'is_active' => 1], 'secret123');

    // ---- a month of work, put in directly ------------------------------------------------------
    $session = static fn(array $r): int => Db::insert('class_sessions', $r + ['slot_id' => null, 'starts_at' => '10:00:00', 'ends_at' => '11:00:00']);
    $session(['batch_id' => $b1, 'teacher_id' => $staff['t'], 'class_date' => "$M-05", 'status' => 'done', 'marked_by_id' => $staff['t'], 'marked_at' => "$M-05 11:00:00"]);
    $session(['batch_id' => $b1, 'teacher_id' => $staff['t'], 'class_date' => "$M-06", 'status' => 'scheduled']);
    $session(['batch_id' => $b1, 'teacher_id' => $staff['t'], 'class_date' => "$M-07", 'status' => 'cancelled', 'note' => 'Unwell']);
    $session(['batch_id' => $b1, 'teacher_id' => $staff['t'], 'class_date' => "$M-08", 'status' => 'done', 'marked_by_id' => $staff['t'], 'created_by_id' => $staff['t'], 'starts_at' => '15:00:00', 'ends_at' => '15:30:00']);
    $session(['batch_id' => $b2, 'teacher_id' => $staff['o'], 'cover_id' => $staff['t'], 'class_date' => "$M-09", 'status' => 'scheduled']);
    $hwOld = Db::insert('homework', ['batch_id' => $b1, 'title' => "ZZ old hw $tag", 'due_at' => "$M-12 21:00:00", 'is_active' => 1, 'created_by_id' => $staff['t'], 'created_at' => "$M-10 09:00:00"]);
    Db::insert('homework_submissions', ['homework_id' => $hwOld, 'student_id' => $sA, 'body' => 'x', 'submitted_at' => "$M-11 09:00:00", 'status' => 'checked',
        'checked_by_id' => $staff['t'], 'checked_at' => "$M-11 18:00:00"]);
    $q = (int)Db::value('SELECT id FROM questions ORDER BY id LIMIT 1');
    Db::insert('doubts', ['student_id' => $sA, 'question_id' => $q ?: null, 'body' => "ZZ doubt $tag", 'reply' => 'ok', 'status' => 'answered',
        'replied_by_id' => $staff['t'], 'created_at' => "$M-12 08:00:00", 'replied_at' => "$M-12 10:00:00"]);
    Db::insert('teacher_feedback', ['student_id' => $sA, 'admin_user_id' => $staff['t'], 'body' => 'Steady work', 'show_student' => 0, 'created_at' => "$M-13 10:00:00"]);

    $r = TeacherReport::month($staff['t'], $M);
    $c = $r['classes'];
    check('classes: planned, taught, cancelled, missed, extra, covered', [$c['planned'], $c['taught'], $c['cancelled'], $c['missed'], $c['extra'], $c['covered']] === [5, 2, 1, 2, 1, 1],
        json_encode($c));
    check('teaching hours count the taught classes', $r['hours']['minutes'] === 90 && $r['hours']['no_punch'] === 2, json_encode($r['hours']));
    $w = $r['work'];
    check('homework set and checked, doubts and their time, notes', $w['homework_set'] === 1 && $w['homework_checked'] === 1 && $w['doubts'] === 1
        && abs((float)$w['doubt_hours'] - 2.0) < 0.01 && $w['feedback'] === 1, json_encode($w));
    check('another month is empty', TeacherReport::month($staff['t'], '2026-08')['classes']['planned'] === 0);
    // A weekly slot put in today reaches back over earlier weeks; those were never planned, so never "missed".
    Timetable::saveSlot($staff['ad'], 0, ['batch_id' => $b1, 'weekday' => (int)date('N'), 'starts_at' => '22:30', 'ends_at' => '23:00', 'teacher_id' => $staff['t'], 'is_active' => 1]);
    $now = TeacherReport::month($staff['t'], date('Y-m'))['classes'];
    check('a slot added today counts no earlier week as missed', $now['missed'] === 0 && $now['planned'] >= 1, json_encode($now));

    // ---- the pages --------------------------------------------------------------------------------
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'tr');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_tr_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $t = $sign('t');
    $p = http($t, "teacher/my_report.php?month=$M");
    check('My report shows the month', $p['code'] === 200 && str_contains($p['body'], 'October 2026') && str_contains($p['body'], 'Day passed, not marked') && str_contains($p['body'], '2 hours'));
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.students' => false, 'teach.punch' => false, 'teach.classes' => false, 'teach.homework' => false], ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    check('My report stays open with the parts locked (their own data)', http($t, "teacher/my_report.php?month=$M")['code'] === 200);
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    $ad = $sign('ad');
    $ap = http($ad, "admin/attendance.php?tab=teacher&staff={$staff['t']}&month=$M");
    check('the admin sees the same for the teacher', $ap['code'] === 200 && str_contains($ap['body'], 'Teacher report') && str_contains($ap['body'], 'Covered as substitute'));

    // ---- Download sheets --------------------------------------------------------------------------
    $rp = http($t, "teacher/report.php?id=$b1");
    $csv = http($t, "teacher/report.php?id=$b1&csv=1");
    check('with the part on: the button and the sheet', str_contains($rp['body'], 'csv=1') && str_starts_with($csv['type'], 'text/csv'));
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.export' => false], ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    $rp = http($t, "teacher/report.php?id=$b1");
    $csv = http($t, "teacher/report.php?id=$b1&csv=1");
    check('switched off: no button, no sheet', $rp['code'] === 200 && !str_contains($rp['body'], 'csv=1') && !str_starts_with($csv['type'], 'text/csv'));
    check('it is a teacher\'s part, under the batch report', StaffAccess::mayHold(ROLE_TEACHER, 'teach.export') && !StaffAccess::mayHold(ROLE_EDITOR, 'teach.export'));
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();

    // ---- the audit ----------------------------------------------------------------------------------
    $hw = Homework::create($me, ['batch_id' => $b1, 'title' => "ZZ audit hw $tag", 'due' => date('Y-m-d\TH:i', strtotime('+2 days'))], null);
    check('homework set is logged with who', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'homework.set' AND staff_id = ? AND target LIKE ?", [$staff['t'], "%ZZ audit hw $tag%"]));
    Homework::submit($sA, $hw, 'my answer', []);
    $sub = (int)Db::value('SELECT id FROM homework_submissions WHERE homework_id = ? AND student_id = ?', [$hw, $sA]);
    $full = Homework::find($hw);
    Homework::check($staff['t'], $full, $sub, 'checked', '5', '');
    check('a first check is not logged', !$audit('homework.remark', "submission #$sub"));
    Homework::check($staff['t'], $full, $sub, 'checked', '7', '');
    check('changing the marks is', $audit('homework.remark', "submission #$sub"));
    Homework::update($staff['t'], $hw, ['title' => "ZZ audit hw $tag", 'due' => date('Y-m-d\TH:i', strtotime('+3 days'))]);
    check('homework changed is logged', $audit('homework.change', "ZZ audit hw $tag"));

    $x = Timetable::addExtra($me, ['batch_id' => $b1, 'date' => date('Y-m-d'), 'starts_at' => '05:00', 'ends_at' => '05:30']);
    check('an extra class is logged', $audit('class.extra', "ZZ TR1 $tag"));
    Attendance::mark($me, "session-$x", [$sA => 'present']);
    check('a first attendance marking is not logged', !$audit('attendance.change', "ZZ TR1 $tag"));
    Attendance::mark($me, "session-$x", [$sA => 'absent']);
    check('changing a mark is', $audit('attendance.change', "ZZ TR1 $tag"));
    Timetable::mark($me, "session-$x", 'done', ['topic' => 'Units']);
    check('a class marked is logged', $audit('class.mark', "ZZ TR1 $tag"));

    Teacher::addFeedback($staff['t'], $sA, 'Asks good questions', false);
    $fid = (int)Db::value('SELECT MAX(id) FROM teacher_feedback WHERE admin_user_id = ?', [$staff['t']]);
    Teacher::deleteFeedback($staff['t'], $fid);
    check('a note on a student, written and deleted, is logged', $audit('feedback.add', "ZZ Tr A $tag") && $audit('feedback.delete', "note #$fid"));

    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapter = Db::insert('chapters', ['name' => "ZZ TR chapter $tag", 'category' => $course, 'is_visible' => 1]);
    $pool = TeacherTest::poolSave($staff['t'], ['question_type' => 'single', 'chapter_id' => $chapter, 'difficulty' => 'medium', 'question' => "ZZ tr q $tag",
        'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => [2]]);
    $tt = TeacherTest::save($staff['t'], ['title' => "ZZ tr test $tag", 'opens' => date('Y-m-d\TH:i', strtotime('+1 day')), 'closes' => date('Y-m-d\TH:i', strtotime('+2 days')), 'batch_ids' => [$b1]] + TeacherTest::blank());
    TeacherTest::addPool($staff['t'], $tt, [$pool]);
    TeacherTest::send($staff['t'], $tt);
    TeacherTest::cancel($staff['t'], $tt);
    check('a class test sent and cancelled is logged', $audit('tests.send', "ZZ tr test $tag") && $audit('tests.cancel', "ZZ tr test $tag"));
    check('every new action has a label for Staff activity', count(array_intersect_key(StaffAudit::ACTIONS, array_flip(['material.upload', 'material.delete', 'homework.set',
        'homework.change', 'homework.delete', 'homework.remark', 'class.mark', 'class.extra', 'class.extra_delete', 'attendance.change', 'feedback.add', 'feedback.delete',
        'tests.send', 'tests.cancel', 'tests.remark']))) === 15);
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach (Db::all('SELECT id, pattern_id FROM teacher_tests WHERE teacher_id = ?', [(int)($staff['t'] ?? 0)]) as $row) {
        $qids = array_map('intval', array_column(Db::all('SELECT question_id FROM teacher_test_items WHERE test_id = ? AND pool_question_id IS NOT NULL AND question_id IS NOT NULL', [(int)$row['id']]), 'question_id'));
        Db::run('DELETE FROM teacher_tests WHERE id = ?', [(int)$row['id']]);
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
    if ($chapter) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapter]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM doubts WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_batches', 'homework_submissions', 'student_attendance', 'teacher_feedback'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM homework WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM class_sessions WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM class_slots WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM staff_audit WHERE target LIKE ?', ["%$tag%"]);
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'test'");
    if (!empty($fid)) {
        Db::run('DELETE FROM staff_audit WHERE target = ?', ["note #$fid"]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_tr_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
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
