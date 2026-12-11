<?php
// Attendance (migration 050, Phase 3, decision F24): a punch at the branch
// is "inside", far away "outside", without a location still kept as "no
// location"; no double punch in, no punch out first; a forgotten punch is
// asked for and added only on approval (once, refused only with a word);
// a teacher marks their class's students (their batch only, on the day and
// EDIT_DAYS after; later through an approved request); the student sees
// their mark and share; teaching hours and time at work add up; the admin
// pages and sheet; punch locations cleared after a year; the data download
// and erasing carry attendance; the switches close it. Removes everything
// it made, and puts settings back.
//
//     php tools/test_attendance.php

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
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}

check('migration 050 has run here', Attendance::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$branches = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_attendance', 'feature_timetable'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_attendance', '1');
set_setting('feature_timetable', '1');
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$today = date('Y-m-d');
$dow = (int)date('N');
$LAT = 28.613900;
$LNG = 77.209000;

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_at_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ at $k", 'role' => $role]);
    }
    $branches[] = $br = Branch::save(['name' => "ZZ Centre $tag", 'latitude' => $LAT, 'longitude' => $LNG, 'radius_m' => 200, 'is_active' => 1]);
    $branches[] = $br2 = Branch::save(['name' => "ZZ No map $tag", 'is_active' => 1]);
    Branch::setStaff($staff['t'], [$br]);
    Branch::setStaff($staff['t2'], [$br2]);
    $b1 = Batch::save(['name' => "ZZ AT1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ AT2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['t2'], 0);
    $mkS = static function (string $x, int $b) use ($TAG, &$students): int {
        $id = Student::save(0, ['roll_no' => "ZZAT$TAG$x", 'name' => "ZZ At $x", 'batch_id' => $b, 'is_active' => 1], 'secret123');
        consent_ok($id);
        $students[] = $id;
        return $id;
    };
    $s1 = $mkS('A', $b1);
    $s2 = $mkS('B', $b2);
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'at');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_at_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $student = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'at');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZAT$TAG$x", 'password' => 'secret123']);
        return $jar;
    };

    // ---- where a punch is -----------------------------------------------------------------
    check('at the branch: inside', Attendance::place($staff['t'], $LAT, $LNG, 10)['place'] === 'inside');
    $far = Attendance::place($staff['t'], $LAT + 0.01, $LNG, 10);
    check('a kilometre away: outside, with the distance', $far['place'] === 'outside' && $far['distance_m'] > 1000 && $far['branch_id'] === $br);
    check('250 m away with 80 m accuracy: given the benefit', Attendance::place($staff['t'], $LAT + 0.00225, $LNG, 80)['place'] === 'inside');
    check('no location given: no_location', Attendance::place($staff['t'], null, null, null)['place'] === 'no_location');
    check('a branch without a location: no_branch', Attendance::place($staff['t2'], $LAT, $LNG, 10)['place'] === 'no_branch');

    // ---- punching ----------------------------------------------------------------------------
    $t = $sign('t');
    $p = http($t, 'teacher/punch.php');
    check('the punch page opens with the notice', $p['code'] === 200 && str_contains($p['body'], 'Punch in') && str_contains($p['body'], 'location is cleared after'));
    http($t, 'teacher/punch.php', ['_csrf' => csrf($p['body']), 'action' => 'punch', 'kind' => 'in', 'lat' => (string)$LAT, 'lng' => (string)$LNG, 'acc' => '12']);
    $in = Db::one('SELECT * FROM staff_punches WHERE staff_id = ? ORDER BY id DESC LIMIT 1', [$staff['t']]);
    check('punched in at the branch', $in && $in['kind'] === 'in' && $in['place'] === 'inside' && (int)$in['branch_id'] === $br && (int)$in['accuracy_m'] === 12);
    http($t, 'teacher/punch.php', ['_csrf' => csrf($p['body']), 'action' => 'punch', 'kind' => 'in']);
    check('a second punch in is refused', (int)Db::value('SELECT COUNT(*) FROM staff_punches WHERE staff_id = ?', [$staff['t']]) === 1);
    http($t, 'teacher/punch.php', ['_csrf' => csrf($p['body']), 'action' => 'punch', 'kind' => 'out', 'geo_error' => 'Location permission refused']);
    $out = Db::one('SELECT * FROM staff_punches WHERE staff_id = ? ORDER BY id DESC LIMIT 1', [$staff['t']]);
    check('punched out without a location: kept and flagged with why', $out['kind'] === 'out' && $out['place'] === 'no_location' && $out['latitude'] === null
        && str_contains((string)$out['note'], 'permission refused'));
    $t2 = $sign('t2');
    $p2 = http($t2, 'teacher/punch.php');
    http($t2, 'teacher/punch.php', ['_csrf' => csrf($p2['body']), 'action' => 'punch', 'kind' => 'out']);
    check('punch out before punch in is refused', !Db::value('SELECT 1 FROM staff_punches WHERE staff_id = ?', [$staff['t2']]));

    // ---- a forgotten punch -------------------------------------------------------------------
    http($t2, 'teacher/punch.php', ['_csrf' => csrf($p2['body']), 'action' => 'ask', 'punch_kind' => 'in', 'punch_at' => date('Y-m-d\TH:i', strtotime('+1 day')), 'reason' => 'x']);
    check('a punch in the future cannot be asked for', !Db::value('SELECT 1 FROM attendance_requests WHERE staff_id = ?', [$staff['t2']]));
    $when = date('Y-m-d', strtotime('-1 day')) . 'T09:05';
    http($t2, 'teacher/punch.php', ['_csrf' => csrf($p2['body']), 'action' => 'ask', 'punch_kind' => 'in', 'punch_at' => $when, 'reason' => 'Phone was flat']);
    $req = (int)Db::value("SELECT id FROM attendance_requests WHERE staff_id = ? AND kind = 'punch'", [$staff['t2']]);
    check('a forgotten punch is asked for', $req > 0 && !Db::value('SELECT 1 FROM staff_punches WHERE staff_id = ?', [$staff['t2']]));
    $ad = $sign('ad');
    $ar = http($ad, 'admin/attendance.php?tab=requests');
    check('the admin sees it waiting', $ar['code'] === 200 && str_contains($ar['body'], 'Phone was flat') && str_contains($ar['body'], 'Approve'));
    http($ad, 'admin/attendance.php?tab=requests', ['_csrf' => csrf($ar['body']), 'id' => $req, 'decision' => 'reject', 'note' => '']);
    check('refusing needs a word', Db::value('SELECT status FROM attendance_requests WHERE id = ?', [$req]) === 'pending');
    http($ad, 'admin/attendance.php?tab=requests', ['_csrf' => csrf($ar['body']), 'id' => $req, 'decision' => 'approve']);
    $added = Db::one('SELECT * FROM staff_punches WHERE staff_id = ?', [$staff['t2']]);
    check('approved: the punch is added as a correction', $added && $added['place'] === 'correction' && substr((string)$added['punched_at'], 0, 16) === str_replace('T', ' ', $when));
    http($ad, 'admin/attendance.php?tab=requests', ['_csrf' => csrf($ar['body']), 'id' => $req, 'decision' => 'approve']);
    check('and only once', (int)Db::value('SELECT COUNT(*) FROM staff_punches WHERE staff_id = ?', [$staff['t2']]) === 1);
    check('the decision is in the staff activity log', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'attendance.approve' AND staff_id = ?", [$staff['ad']]));

    // ---- students' attendance ---------------------------------------------------------------
    // A weekly class already in the timetable weeks ago (a new one with no first day starts today).
    $slot = Timetable::saveSlot($staff['ad'], 0, ['batch_id' => $b1, 'weekday' => $dow, 'starts_at' => '09:00', 'ends_at' => '10:30', 'teacher_id' => $staff['t'],
        'valid_from' => date('Y-m-d', strtotime('-60 days')), 'is_active' => 1]);
    $key = "slot-$slot-$today";
    $cl = http($t, 'teacher/classes.php');
    check('My classes offers Attendance for today\'s class', str_contains($cl['body'], 'teacher/attendance.php?key=' . rawurlencode($key)));
    $at = http($t, 'teacher/attendance.php?key=' . rawurlencode($key));
    check('the attendance page lists the batch\'s students only', $at['code'] === 200 && str_contains($at['body'], 'ZZ At A') && !str_contains($at['body'], 'ZZ At B'));
    $at2 = http($t2, 'teacher/attendance.php?key=' . rawurlencode($key));
    check('another batch\'s teacher cannot open it', $at2['code'] === 302);
    http($t, 'teacher/attendance.php', ['_csrf' => csrf($at['body']), 'key' => $key, 'mark' => [$s1 => 'present', $s2 => 'present']]);
    $sess = (int)Db::value('SELECT id FROM class_sessions WHERE slot_id = ? AND class_date = ?', [$slot, $today]);
    check('marked: a row for the class and the student', $sess > 0 && Db::value('SELECT status FROM student_attendance WHERE session_id = ? AND student_id = ?', [$sess, $s1]) === 'present');
    check('another batch\'s student is not written', !Db::value('SELECT 1 FROM student_attendance WHERE student_id = ?', [$s2]));
    check('the class still belongs to the timetable, scheduled', Db::value('SELECT status FROM class_sessions WHERE id = ?', [$sess]) === 'scheduled');
    $sa = $student('A');
    $tt = http($sa, 'student/timetable.php');
    check('the student sees their mark and their share', str_contains($tt['body'], 'You: Present') && str_contains($tt['body'], 'My attendance') && str_contains($tt['body'], '1 of 1'));

    // An old class: changed only through the admin.
    $old = date('Y-m-d', strtotime('-7 days'));
    $oldKey = "slot-$slot-$old";
    $oa = http($t, 'teacher/attendance.php?key=' . rawurlencode($oldKey));
    check('a class a week old cannot be changed directly', str_contains($oa['body'], 'ask the admin'));
    http($t, 'teacher/attendance.php', ['_csrf' => csrf($oa['body']), 'key' => $oldKey, 'mark' => [$s1 => 'absent']]);
    check('a direct post is refused too', !Db::value('SELECT 1 FROM student_attendance sa JOIN class_sessions cs ON cs.id = sa.session_id WHERE cs.class_date = ? AND sa.student_id = ?', [$old, $s1]));
    http($t, 'teacher/attendance.php', ['_csrf' => csrf($oa['body']), 'action' => 'ask', 'key' => $oldKey, 'student_id' => $s1, 'status' => 'late', 'reason' => 'Marked on paper that day']);
    $req2 = (int)Db::value("SELECT id FROM attendance_requests WHERE staff_id = ? AND kind = 'student'", [$staff['t']]);
    check('a change to an old class is asked for', $req2 > 0);
    Attendance::decide(['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ at ad'], $req2, true);
    check('approved: the mark is written', Db::value('SELECT sa.status FROM student_attendance sa JOIN class_sessions cs ON cs.id = sa.session_id WHERE cs.class_date = ? AND sa.student_id = ?', [$old, $s1]) === 'late');
    $sum = Attendance::studentSummary($s1);
    check('late counts as attended', ($sum[0]['attended'] ?? 0) === 2 && ($sum[0]['pct'] ?? 0) === 100);

    // ---- hours -------------------------------------------------------------------------------
    Timetable::mark(['id' => $staff['t']], $key, 'done', ['topic' => 'x']);
    Db::run("UPDATE staff_punches SET punched_at = CONCAT(CURDATE(), ' 09:00:00') WHERE id = ?", [(int)$in['id']]);
    Db::run("UPDATE staff_punches SET punched_at = CONCAT(CURDATE(), ' 13:30:00') WHERE id = ?", [(int)$out['id']]);
    $h = Attendance::hours($staff['t'], date('Y-m'));
    check('teaching hours: one class of 90 minutes', $h['classes'] === 1 && $h['class_minutes'] === 90);
    check('time at work: 9:00 to 13:30', $h['work_minutes'] === 270 && Attendance::duration(270) === '4 h 30 min');
    $hp = http($t, 'teacher/hours.php');
    check('the teacher\'s hours page', $hp['code'] === 200 && str_contains($hp['body'], '1 h 30 min') && str_contains($hp['body'], '4 h 30 min'));
    $csv = http($ad, 'admin/attendance.php?tab=hours&csv=1');
    check('the admin\'s sheet', str_contains($csv['body'], '"ZZ at t",1,90,1,0,0,1,270,1'), substr($csv['body'], 0, 300));
    foreach (['punches', 'hours', 'students'] as $tb) {
        $pg = http($ad, "admin/attendance.php?tab=$tb&batch=$b1&flagged=1");
        if (!($pg['code'] === 200 && ($tb !== 'punches' || (str_contains($pg['body'], 'No location') && !str_contains($pg['body'], 'At the branch'))))) {
            check("admin tab $tb", false);
        }
    }
    check('the admin\'s tabs open; "only flagged" shows only flagged', true);

    // ---- retention, data, privacy ------------------------------------------------------------
    Db::run('UPDATE staff_punches SET punched_at = NOW() - INTERVAL 13 MONTH WHERE id = ?', [(int)$in['id']]);
    Retention::run();
    $cleared = Db::one('SELECT latitude, longitude, place FROM staff_punches WHERE id = ?', [(int)$in['id']]);
    check('after a year the location is cleared, the punch stays', $cleared && $cleared['latitude'] === null && $cleared['longitude'] === null && $cleared['place'] === 'inside');
    check('the data download lists attendance', count(MyData::export($s1)['attendance'] ?? []) === 2);
    check('the Privacy Policy names attendance and homework', str_contains(http($sa, 'privacy.php')['body'], 'your attendance in each class'));
    Attendance::erase($s1);
    check('erasing removes the student\'s attendance', !Db::value('SELECT 1 FROM student_attendance WHERE student_id = ?', [$s1]));

    // ---- switches ------------------------------------------------------------------------------
    set_setting('feature_attendance', '0');
    check('Control Panel off: the pages are not there', http($t, 'teacher/punch.php')['code'] === 404 && http($ad, 'admin/attendance.php')['code'] === 404);
    check('and My classes drops the button', !str_contains(http($t, 'teacher/classes.php')['body'], 'teacher/attendance.php'));
    set_setting('feature_attendance', '1');
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.punch' => false], ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    check('Control access locks the punch: 403', http($t, 'teacher/punch.php')['code'] === 403);
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_punches WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM attendance_requests WHERE staff_id = ?', [$id]);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'student_attendance'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_at_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($branches as $id) {
        Db::run('DELETE FROM branches WHERE id = ?', [$id]);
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
