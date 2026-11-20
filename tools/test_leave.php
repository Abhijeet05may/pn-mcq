<?php
// Leave and substitutes (migration 051, decision F28): a teacher asks for
// leave (overlaps, wrong order and a long half day refused); the admin
// refuses only with a word, approves, and sees the teacher's classes in
// those days; a substitute put on a class runs it (sees it as "covering",
// may mark it) and its own teacher does not; students see the substitute;
// a class cancelled by the admin shows with its word; a class outside the
// leave cannot be given away; leave days count in the month; a teacher
// withdraws only what has not begun; the switches close it. Removes
// everything it made, and puts settings back.
//
//     php tools/test_leave.php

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

check('migration 051 has run here', Leave::ready() && Timetable::covers());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_leave', 'feature_timetable'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_leave', '1');
set_setting('feature_timetable', '1');
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$d1 = date('Y-m-d', strtotime('+1 day'));
$d2 = date('Y-m-d', strtotime('+2 days'));
$d3 = date('Y-m-d', strtotime('+3 days'));
$d5 = date('Y-m-d', strtotime('+5 days'));

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 'sub' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_lv_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ lv $k", 'role' => $role]);
    }
    $b1 = Batch::save(['name' => "ZZ LV1 $tag", 'is_active' => 1]);
    $batches[] = $b1;
    Batch::addTeacher($b1, $staff['t'], 0);
    $sid = Student::save(0, ['roll_no' => "ZZLV{$TAG}A", 'name' => 'ZZ Lv A', 'batch_id' => $b1, 'is_active' => 1], 'secret123');
    consent_ok($sid);
    $students[] = $sid;
    $slot = static fn(string $day, string $at) => Timetable::saveSlot($staff['ad'], 0, ['batch_id' => $b1, 'weekday' => (int)date('N', strtotime($day)),
        'starts_at' => $at, 'ends_at' => date('H:i', strtotime("2000-01-01 $at +1 hour")), 'teacher_id' => $staff['t'], 'is_active' => 1]);
    $s1 = $slot($d1, '09:00');
    $s2 = $slot($d2, '10:00');
    $s5 = $slot($d5, '11:00');
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'lv');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_lv_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };

    // ---- asking -------------------------------------------------------------------------------
    $t = $sign('t');
    $p = http($t, 'teacher/leave.php');
    check('the leave page opens', $p['code'] === 200 && str_contains($p['body'], 'Ask for leave'));
    $ask = static fn(array $f) => http($t, 'teacher/leave.php', ['_csrf' => csrf($p['body'])] + $f + ['kind' => 'casual', 'reason' => 'Family wedding']);
    $ask(['starts_on' => $d3, 'ends_on' => $d1]);
    check('a last day before the first is refused', !Db::value('SELECT 1 FROM staff_leaves WHERE staff_id = ?', [$staff['t']]));
    $ask(['starts_on' => $d1, 'ends_on' => $d2, 'half_day' => 1]);
    check('half a day over two days is refused', !Db::value('SELECT 1 FROM staff_leaves WHERE staff_id = ?', [$staff['t']]));
    $ask(['starts_on' => $d1, 'ends_on' => $d2]);
    $lid = (int)Db::value('SELECT id FROM staff_leaves WHERE staff_id = ?', [$staff['t']]);
    check('leave asked for two days', $lid > 0 && Db::value('SELECT status FROM staff_leaves WHERE id = ?', [$lid]) === 'pending');
    $ask(['starts_on' => $d2, 'ends_on' => $d3]);
    check('an overlapping request is refused', (int)Db::value('SELECT COUNT(*) FROM staff_leaves WHERE staff_id = ?', [$staff['t']]) === 1);

    // ---- deciding --------------------------------------------------------------------------------
    $ad = $sign('ad');
    $al = http($ad, 'admin/leave.php');
    check('the admin sees it waiting', $al['code'] === 200 && str_contains($al['body'], 'ZZ lv t') && str_contains($al['body'], 'Decide'));
    $one = http($ad, "admin/leave.php?id=$lid");
    http($ad, 'admin/leave.php', ['_csrf' => csrf($one['body']), 'action' => 'decide', 'id' => $lid, 'decision' => 'reject', 'note' => '']);
    check('refusing needs a word', Db::value('SELECT status FROM staff_leaves WHERE id = ?', [$lid]) === 'pending');
    http($ad, 'admin/leave.php', ['_csrf' => csrf($one['body']), 'action' => 'decide', 'id' => $lid, 'decision' => 'approve']);
    check('approved, and logged', Db::value('SELECT status FROM staff_leaves WHERE id = ?', [$lid]) === 'approved'
        && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'leave.approve' AND staff_id = ?", [$staff['ad']]));
    $one = http($ad, "admin/leave.php?id=$lid");
    check('the admin sees the teacher\'s classes in those days, not after', str_contains($one['body'], 'cover[slot-' . $s1 . '-' . $d1 . ']')
        && str_contains($one['body'], 'cover[slot-' . $s2 . '-' . $d2 . ']') && !str_contains($one['body'], 'slot-' . $s5 . '-'));

    // ---- substitutes ----------------------------------------------------------------------------
    $k1 = "slot-$s1-$d1";
    $k2 = "slot-$s2-$d2";
    $k5 = "slot-$s5-$d5";
    http($ad, 'admin/leave.php', ['_csrf' => csrf($one['body']), 'action' => 'cover', 'id' => $lid, 'cover' => [$k1 => $staff['sub'], $k5 => $staff['sub']]]);
    $sess = Db::one('SELECT * FROM class_sessions WHERE slot_id = ? AND class_date = ?', [$s1, $d1]);
    check('the substitute is put on the class', $sess && (int)$sess['cover_id'] === $staff['sub']
        && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'leave.cover' AND staff_id = ?", [$staff['ad']]));
    check('a class outside the leave cannot be given away', !Db::value('SELECT cover_id FROM class_sessions WHERE slot_id = ?', [$s5]));
    $c1 = Timetable::byKey($k1);
    check('the substitute runs it, its own teacher does not', Timetable::mayRun($staff['sub'], $c1) && !Timetable::mayRun($staff['t'], $c1));
    $sub = $sign('sub');
    $wk = Timetable::monday($d1);
    $sc = http($sub, "teacher/classes.php?week=$wk");
    check('the substitute sees it under My classes, covering', str_contains($sc['body'], "ZZ LV1 $tag") && str_contains($sc['body'], 'Covering for ZZ lv t'));
    check('the teacher on leave no longer has it', !str_contains(http($t, "teacher/classes.php?week=$wk")['body'], '9:00 am'));
    $jar = (string)tempnam(sys_get_temp_dir(), 'lv');
    $jars[] = $jar;
    $l = http($jar, 'student/login.php')['body'];
    http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZLV{$TAG}A", 'password' => 'secret123']);
    check('the student sees the substitute', str_contains(http($jar, "student/timetable.php?week=$wk")['body'], 'ZZ lv sub (substitute)'));

    // ---- cancelling ---------------------------------------------------------------------------------
    $one = http($ad, "admin/leave.php?id=$lid");
    http($ad, 'admin/leave.php', ['_csrf' => csrf($one['body']), 'action' => 'cancel', 'id' => $lid, 'key' => $k2, 'note' => '']);
    check('cancelling needs a word', !Db::value("SELECT 1 FROM class_sessions WHERE slot_id = ? AND status = 'cancelled'", [$s2]));
    http($ad, 'admin/leave.php', ['_csrf' => csrf($one['body']), 'action' => 'cancel', 'id' => $lid, 'key' => $k2, 'note' => "Teacher away $tag"]);
    check('the class is cancelled with the word', Db::value('SELECT status FROM class_sessions WHERE slot_id = ? AND class_date = ?', [$s2, $d2]) === 'cancelled');
    $wk2 = Timetable::monday($d2);
    check('the student sees it', str_contains(http($jar, "student/timetable.php?week=$wk2")['body'], "Teacher away $tag"));

    // ---- days, withdrawing ----------------------------------------------------------------------------
    $days = Leave::daysIn($staff['t'], substr($d1, 0, 7)) + (substr($d2, 0, 7) !== substr($d1, 0, 7) ? Leave::daysIn($staff['t'], substr($d2, 0, 7)) : 0);
    check('two days of leave count', $days === 2.0, (string)$days);
    check('and show in the hours', Attendance::hours($staff['t'], substr($d1, 0, 7))['leave_days'] >= 1.0);
    check('approved leave not begun can be withdrawn', (function () use ($staff): bool {
        $id = Leave::ask(['id' => $staff['sub']], ['kind' => 'sick', 'starts_on' => date('Y-m-d', strtotime('+10 days')), 'reason' => 'x']);
        Db::update('staff_leaves', ['status' => 'approved'], 'id = ?', [$id]);
        Leave::withdraw($staff['sub'], $id);
        return Db::value('SELECT status FROM staff_leaves WHERE id = ?', [$id]) === 'cancelled';
    })());
    Db::update('staff_leaves', ['starts_on' => date('Y-m-d', strtotime('-1 day'))], 'id = ?', [$lid]);
    try {
        Leave::withdraw($staff['t'], $lid);
        check('leave already begun cannot be withdrawn', false);
    } catch (InvalidArgumentException $e) {
        check('leave already begun cannot be withdrawn', Db::value('SELECT status FROM staff_leaves WHERE id = ?', [$lid]) === 'approved');
    }
    check('on leave today', Leave::onLeave($staff['t']));

    // ---- switches ----------------------------------------------------------------------------------
    set_setting('feature_leave', '0');
    check('Control Panel off: the pages are not there', http($t, 'teacher/leave.php')['code'] === 404 && http($ad, 'admin/leave.php')['code'] === 404);
    set_setting('feature_leave', '1');
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.leave' => false], ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    check('Control access locks leave for teachers: 403', http($t, 'teacher/leave.php')['code'] === 403);
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_leaves WHERE staff_id = ?', [$id]);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_lv_{$k}_$tag"]);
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
