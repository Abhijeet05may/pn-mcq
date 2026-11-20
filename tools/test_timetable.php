<?php
// Timetable, classes, live link and syllabus progress (migration 049, Phase
// 2.3): the admin sets a batch's weekly class (times and the link checked);
// only that batch's teacher sees it and marks it taught (with a chapter,
// which starts the chapter) or cancelled (a word needed); a future class is
// not taught yet; another teacher cannot mark it; an extra class goes to the
// teacher's own batch only and is seen by its students only; syllabus
// progress reaches the students; the live link opens only around the class;
// a slot past its last day is gone; the switches close it all. Removes every
// row it made, and puts settings back.
//
//     php tools/test_timetable.php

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

check('migration 049 has run here', Timetable::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$jars = [];
$chapter = 0;
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_timetable'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_timetable', '1');
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$today = date('Y-m-d');
$dow = (int)date('N');

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_tt_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ tt $k", 'role' => $role]);
    }
    $course = Course::first();
    $subject = (int)Db::value('SELECT id FROM subjects ORDER BY id LIMIT 1');
    $chapter = Db::insert('chapters', ['name' => "ZZ Optics $tag", 'category' => $course, 'subject_id' => $subject, 'is_visible' => 1]);
    $b1 = Batch::save(['name' => "ZZ TT1 $tag", 'category' => $course, 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ TT2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['t2'], 0);
    $mkS = static function (string $x, int $b) use ($TAG, &$students): int {
        $id = Student::save(0, ['roll_no' => "ZZTT$TAG$x", 'name' => "ZZ Tt $x", 'batch_id' => $b, 'is_active' => 1], 'secret123');
        consent_ok($id);
        $students[] = $id;
        return $id;
    };
    $s1 = $mkS('A', $b1);
    $s2 = $mkS('B', $b2);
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

    // ---- the admin sets the timetable ------------------------------------------------------
    $ad = $sign('ad');
    $p = http($ad, "admin/timetable.php?batch=$b1");
    check('the admin\'s timetable page opens on the batch', $p['code'] === 200 && str_contains($p['body'], "ZZ TT1 $tag"));
    $slot = static fn(array $f) => http($ad, 'admin/timetable.php', ['_csrf' => csrf($p['body']), 'action' => 'save', 'batch' => $b1, 'id' => 0, 'is_active' => 1] + $f);
    $slot(['weekday' => $dow, 'starts_at' => '10:00', 'ends_at' => '09:00', 'subject_id' => $subject]);
    check('a class ending before it starts is refused', !Db::value('SELECT 1 FROM class_slots WHERE batch_id = ?', [$b1]));
    $slot(['weekday' => $dow, 'starts_at' => '09:00', 'ends_at' => '10:00', 'live_link' => 'javascript:alert(1)']);
    check('a live link that is not http(s) is refused', !Db::value('SELECT 1 FROM class_slots WHERE batch_id = ?', [$b1]));
    $slot(['weekday' => $dow, 'starts_at' => '09:00', 'ends_at' => '10:00', 'subject_id' => $subject, 'teacher_id' => $staff['t'], 'room' => 'Room 4', 'live_link' => 'https://meet.example.com/abc']);
    $slotId = (int)Db::value('SELECT id FROM class_slots WHERE batch_id = ?', [$b1]);
    check('the class is in the timetable', $slotId > 0);
    $slot(['weekday' => $dow, 'starts_at' => '11:00', 'ends_at' => '12:00', 'valid_to' => date('Y-m-d', strtotime('-1 day'))]);
    $key = "slot-$slotId-$today";

    // ---- teachers ---------------------------------------------------------------------------
    $t = $sign('t');
    $t2 = $sign('t2');
    $c = http($t, 'teacher/classes.php');
    check('the teacher sees today\'s class, not one past its last day', $c['code'] === 200 && str_contains($c['body'], "ZZ TT1 $tag") && str_contains($c['body'], 'Room 4')
        && !str_contains($c['body'], '11:00 am'));
    check('another batch\'s teacher does not', !str_contains(http($t2, 'teacher/classes.php')['body'], "ZZ TT1 $tag"));
    $c2 = http($t2, 'teacher/classes.php');
    http($t2, 'teacher/classes.php', ['_csrf' => csrf($c2['body']), 'action' => 'mark', 'key' => $key, 'status' => 'done', 'topic' => 'x']);
    check('another teacher cannot mark it', !Db::value('SELECT 1 FROM class_sessions WHERE slot_id = ?', [$slotId]));
    http($t, 'teacher/classes.php', ['_csrf' => csrf($c['body']), 'action' => 'mark', 'key' => $key, 'status' => 'cancelled', 'note' => '']);
    check('cancelling needs a word for the students', !Db::value('SELECT 1 FROM class_sessions WHERE slot_id = ?', [$slotId]));
    $future = "slot-$slotId-" . date('Y-m-d', strtotime('+7 days'));
    http($t, 'teacher/classes.php', ['_csrf' => csrf($c['body']), 'action' => 'mark', 'key' => $future, 'status' => 'done']);
    check('a class next week cannot be taught yet', !Db::value('SELECT 1 FROM class_sessions WHERE slot_id = ?', [$slotId]));
    http($t, 'teacher/classes.php', ['_csrf' => csrf($c['body']), 'action' => 'mark', 'key' => $key, 'status' => 'done', 'chapter_id' => $chapter,
        'topic' => 'Mirror formula', 'live_link' => 'https://meet.example.com/abc']);
    $row = Db::one('SELECT * FROM class_sessions WHERE slot_id = ? AND class_date = ?', [$slotId, $today]);
    check('marked taught with its chapter and topic', $row && $row['status'] === 'done' && (int)$row['chapter_id'] === $chapter && $row['topic'] === 'Mirror formula'
        && (int)$row['marked_by_id'] === $staff['t']);
    check('teaching from a chapter starts it', Db::value('SELECT status FROM syllabus_progress WHERE batch_id = ? AND chapter_id = ?', [$b1, $chapter]) === 'in_progress');

    // ---- students ---------------------------------------------------------------------------
    $sa = $student('A');
    $sb = $student('B');
    $st = http($sa, 'student/timetable.php');
    check('the batch\'s student sees the class and what was taught', $st['code'] === 200 && str_contains($st['body'], 'Mirror formula') && str_contains($st['body'], 'ZZ tt t'));
    check('and Timetable in the menu', str_contains($st['body'], 'student/timetable.php'));
    check('another batch\'s student does not', !str_contains(http($sb, 'student/timetable.php')['body'], 'Mirror formula'));
    http($t, 'teacher/classes.php', ['_csrf' => csrf($c['body']), 'action' => 'mark', 'key' => "session-{$row['id']}", 'status' => 'cancelled', 'note' => 'Teacher unwell, class on Saturday']);
    check('cancelled with the word', Db::value('SELECT status FROM class_sessions WHERE id = ?', [(int)$row['id']]) === 'cancelled');
    $st = http($sa, 'student/timetable.php');
    check('the student sees it cancelled and why', str_contains($st['body'], 'Cancelled') && str_contains($st['body'], 'Teacher unwell, class on Saturday'));

    // ---- extra classes ---------------------------------------------------------------------
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    http($t, 'teacher/classes.php', ['_csrf' => csrf($c['body']), 'action' => 'extra', 'batch_id' => $b2, 'date' => $tomorrow, 'starts_at' => '17:00', 'ends_at' => '18:00']);
    check('an extra class for another batch is refused', !Db::value('SELECT 1 FROM class_sessions WHERE batch_id = ?', [$b2]));
    http($t, 'teacher/classes.php', ['_csrf' => csrf($c['body']), 'action' => 'extra', 'batch_id' => $b1, 'date' => $tomorrow, 'starts_at' => '17:00', 'ends_at' => '18:00', 'note' => "Doubt class $tag"]);
    $x = (int)Db::value('SELECT id FROM class_sessions WHERE batch_id = ? AND slot_id IS NULL', [$b1]);
    check('the teacher adds an extra class to their batch', $x > 0);
    $wk = Timetable::monday($tomorrow);
    check('its students see it', str_contains(http($sa, "student/timetable.php?week=$wk")['body'], "Doubt class $tag"));
    check('others do not', !str_contains(http($sb, "student/timetable.php?week=$wk")['body'], "Doubt class $tag"));
    try {
        Timetable::deleteExtra($staff['t2'], $x);
        check('another teacher cannot remove it', false);
    } catch (InvalidArgumentException $e) {
        check('another teacher cannot remove it', true);
    }
    http($t, 'teacher/classes.php', ['_csrf' => csrf($c['body']), 'action' => 'remove', 'id' => $x, 'week' => $wk]);
    check('the teacher removes it', !Db::value('SELECT 1 FROM class_sessions WHERE id = ?', [$x]));

    // ---- syllabus ------------------------------------------------------------------------------
    $sp = http($t, "teacher/syllabus.php?batch=$b1");
    check('the teacher\'s syllabus page lists the course\'s chapter', $sp['code'] === 200 && str_contains($sp['body'], "ZZ Optics $tag"));
    http($t, 'teacher/syllabus.php', ['_csrf' => csrf($sp['body']), 'batch' => $b1, 'status' => [$chapter => 'done']]);
    check('marked done', Db::value('SELECT status FROM syllabus_progress WHERE batch_id = ? AND chapter_id = ?', [$b1, $chapter]) === 'done');
    http($t2, 'teacher/syllabus.php', ['_csrf' => csrf(http($t2, 'teacher/syllabus.php')['body']), 'batch' => $b1, 'status' => [$chapter => '']]);
    check('another batch\'s teacher cannot change it', Db::value('SELECT status FROM syllabus_progress WHERE batch_id = ? AND chapter_id = ?', [$b1, $chapter]) === 'done');
    check('the student sees the syllabus covered', str_contains(http($sa, 'student/timetable.php')['body'], 'Syllabus covered'));
    $ap = http($ad, "admin/timetable.php?batch=$b1");
    check('the admin sees the week as it went and the progress', str_contains($ap['body'], 'Cancelled') && str_contains($ap['body'], 'Syllabus progress'));

    // ---- the live link window ------------------------------------------------------------------
    $lc = ['live_link' => 'https://meet.example.com/x', 'status' => 'scheduled', 'date' => '2026-11-20', 'starts_at' => '09:00', 'ends_at' => '10:00'];
    $at = static fn(string $hm) => strtotime("2026-11-20 $hm");
    check('the live link opens 15 minutes before and closes at the end', !Timetable::liveOpen($lc, $at('08:40')) && Timetable::liveOpen($lc, $at('08:46'))
        && Timetable::liveOpen($lc, $at('09:59')) && !Timetable::liveOpen($lc, $at('10:01')));
    check('and never for a cancelled class', !Timetable::liveOpen(['status' => 'cancelled'] + $lc, $at('09:30')));

    // ---- switches ------------------------------------------------------------------------------
    set_setting('feature_timetable', '0');
    check('Control Panel off: the pages are not there', http($t, 'teacher/classes.php')['code'] === 404 && http($sa, 'student/timetable.php')['code'] === 404
        && http($ad, 'admin/timetable.php')['code'] === 404);
    check('and the student menu drops it', !str_contains(http($sa, 'student/home.php')['body'], 'student/timetable.php'));
    set_setting('feature_timetable', '1');
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.classes' => false], ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    check('Control access locks classes for teachers: 403', http($t, 'teacher/classes.php')['code'] === 403);
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]); // slots, classes and progress go with it
    }
    if ($chapter) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapter]);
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
