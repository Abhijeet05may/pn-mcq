<?php
// A punch for each class (migration 066, decisions F38-F40): today's
// classes show on the punch page; a class is started and ended by whoever
// runs it, with the location, once each and in order; another teacher, a
// class not yet open, and a second open class are refused; the day's
// punch is untouched; late and early follow the admin's minutes; taught
// classes count their real minutes, others their timetable length and
// "no punch"; a forgotten class punch is asked for and added only on
// approval, with its class; an extra class once punched cannot be
// removed; the timetable switch hides it all. Removes everything it made.
//
//     php tools/test_class_punch.php
//
// Uses the clock: run it between 01:00 and 22:00.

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

$hour = (int)date('G');
if ($hour < 1 || $hour >= 22) {
    echo "skipped: this test uses the clock; run it between 01:00 and 22:00\n\n0 passed, 0 failed\n";
    exit(0);
}
check('migration 066 has run here', Attendance::classReady() && ClassChange::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$branches = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'feature_attendance', 'feature_timetable', 'class_late_minutes', 'class_early_minutes'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('feature_attendance', '1');
set_setting('feature_timetable', '1');
Db::run("DELETE FROM app_settings WHERE setting_key IN ('class_late_minutes', 'class_early_minutes')");
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$today = date('Y-m-d');
$dow = (int)date('N');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$ydow = (int)date('N', strtotime('-1 day'));
$LAT = 28.613900;
$LNG = 77.209000;
$start = date('H:i', strtotime('-10 minutes'));
$end = date('H:i', strtotime('+50 minutes'));

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_cp_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ cp $k", 'role' => $role]);
    }
    $admin = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ cp ad'];
    $branches[] = $br = Branch::save(['name' => "ZZ CP Centre $tag", 'latitude' => $LAT, 'longitude' => $LNG, 'radius_m' => 200, 'is_active' => 1]);
    Branch::setStaff($staff['t'], [$br]);
    $b1 = Batch::save(['name' => "ZZ CP1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ CP2 $tag", 'is_active' => 1]);
    $b3 = Batch::save(['name' => "ZZ CP3 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2, $b3);
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['t2'], 0);
    Batch::addTeacher($b3, $staff['t'], 0);
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'cp');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_cp_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };

    $slot = Timetable::saveSlot($staff['ad'], 0, ['batch_id' => $b1, 'weekday' => $dow, 'starts_at' => $start, 'ends_at' => $end, 'teacher_id' => $staff['t'], 'is_active' => 1]);
    $key = "slot-$slot-$today";
    $t = $sign('t');
    $p = http($t, 'teacher/punch.php');
    check('the punch page lists today\'s class with Start class', $p['code'] === 200 && str_contains($p['body'], "Today's classes") && str_contains($p['body'], "ZZ CP1 $tag") && str_contains($p['body'], 'Start class'));
    $tk = csrf($p['body']);

    // ---- starting and ending -----------------------------------------------------------------
    http($t, 'teacher/punch.php', ['_csrf' => $tk, 'action' => 'class', 'key' => $key, 'kind' => 'out']);
    check('ending a class not started is refused', !Db::value('SELECT 1 FROM staff_punches WHERE staff_id = ?', [$staff['t']]));
    $t2 = $sign('t2');
    $p2 = http($t2, 'teacher/punch.php');
    http($t2, 'teacher/punch.php', ['_csrf' => csrf($p2['body']), 'action' => 'class', 'key' => $key, 'kind' => 'in']);
    check('another teacher cannot start it', !Db::value('SELECT 1 FROM staff_punches WHERE staff_id = ?', [$staff['t2']]));
    http($t, 'teacher/punch.php', ['_csrf' => $tk, 'action' => 'class', 'key' => $key, 'kind' => 'in', 'lat' => (string)$LAT, 'lng' => (string)$LNG, 'acc' => '15']);
    $in = Db::one('SELECT * FROM staff_punches WHERE staff_id = ? ORDER BY id DESC LIMIT 1', [$staff['t']]);
    $sess = (int)Db::value('SELECT id FROM class_sessions WHERE slot_id = ? AND class_date = ?', [$slot, $today]);
    check('started: a punch with the class and its place', $in && $in['kind'] === 'in' && (int)$in['session_id'] === $sess && $sess > 0 && $in['place'] === 'inside');
    http($t, 'teacher/punch.php', ['_csrf' => $tk, 'action' => 'class', 'key' => $key, 'kind' => 'in']);
    check('a second start is refused', (int)Db::value('SELECT COUNT(*) FROM staff_punches WHERE staff_id = ?', [$staff['t']]) === 1);
    check('the class punch is not the day\'s punch', Attendance::lastToday($staff['t']) === null);
    http($t, 'teacher/punch.php', ['_csrf' => $tk, 'action' => 'punch', 'kind' => 'in']);
    check('the day\'s punch in still works beside it', (Attendance::lastToday($staff['t'])['kind'] ?? '') === 'in');

    // Another class at the same time, put in directly (the timetable would refuse it).
    $other = Db::insert('class_sessions', ['slot_id' => null, 'batch_id' => $b3, 'teacher_id' => $staff['t'], 'class_date' => $today,
        'starts_at' => $start . ':00', 'ends_at' => $end . ':00', 'status' => 'scheduled', 'created_by_id' => $staff['ad']]);
    $why = Attendance::whyNotClassPunch($staff['t'], Timetable::byKey("session-$other"), 'in');
    check('a second class cannot start while one is open', $why !== null && str_contains($why, "ZZ CP1 $tag") && str_contains($why, 'first'), (string)$why);
    $later = Timetable::byKey("session-$other");
    $later['starts_at'] = date('H:i', strtotime('+90 minutes'));
    $later['ends_at'] = date('H:i', strtotime('+120 minutes'));
    $why = Attendance::whyNotClassPunch($staff['t'], $later, 'in');
    check('a class not yet open says from when', $why !== null && str_contains($why, 'You can start this class from'), (string)$why);
    Db::run('DELETE FROM class_sessions WHERE id = ?', [$other]);

    http($t, 'teacher/punch.php', ['_csrf' => $tk, 'action' => 'class', 'key' => $key, 'kind' => 'out', 'geo_error' => 'Location permission refused']);
    $out = Db::one("SELECT * FROM staff_punches WHERE staff_id = ? AND session_id = ? AND kind = 'out'", [$staff['t'], $sess]);
    check('ended without a location: kept and flagged', $out && $out['place'] === 'no_location' && str_contains((string)$out['note'], 'refused'));
    http($t, 'teacher/punch.php', ['_csrf' => $tk, 'action' => 'class', 'key' => $key, 'kind' => 'out']);
    check('a second end is refused', (int)Db::value("SELECT COUNT(*) FROM staff_punches WHERE session_id = ? AND kind = 'out'", [$sess]) === 1);

    // ---- late, early and hours ---------------------------------------------------------------
    $base = strtotime($today . ' ' . $start);
    Db::run('UPDATE staff_punches SET punched_at = ? WHERE id = ?', [date('Y-m-d H:i:s', $base + 7 * 60), (int)$in['id']]);
    Db::run('UPDATE staff_punches SET punched_at = ? WHERE id = ?', [date('Y-m-d H:i:s', $base + 52 * 60), (int)$out['id']]);
    $h = Attendance::hours($staff['t'], date('Y-m'));
    check('not yet taught: no teaching hours, but late and early show', $h['classes'] === 0 && $h['late'] === 1 && $h['early'] === 1, json_encode([$h['classes'], $h['late'], $h['early']]));
    Timetable::mark(['id' => $staff['t']], "session-$sess", 'done', ['topic' => 'Vectors']);
    $h = Attendance::hours($staff['t'], date('Y-m'));
    check('taught and punched: its real 45 minutes count', $h['classes'] === 1 && $h['class_minutes'] === 45 && $h['no_punch'] === 0, json_encode([$h['classes'], $h['class_minutes'], $h['no_punch']]));
    $hp = http($t, 'teacher/hours.php');
    check('the hours page shows class by class, late and early', $hp['code'] === 200 && str_contains($hp['body'], 'Class by class') && str_contains($hp['body'], 'Late') && str_contains($hp['body'], 'Early'));
    Attendance::setSlack($admin, 10, 10);
    $h = Attendance::hours($staff['t'], date('Y-m'));
    check('the admin\'s minutes decide late and early', $h['late'] === 0 && $h['early'] === 0 && Attendance::lateMinutes() === 10);
    $refused = false;
    try {
        Attendance::setSlack($admin, 99, 5);
    } catch (InvalidArgumentException $e) {
        $refused = true;
    }
    check('more than an hour is refused', $refused);
    check('the change is in the staff activity log', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'attendance.slack' AND staff_id = ?", [$staff['ad']]));

    // A taught class without a punch counts its timetable length.
    $ys = Timetable::saveSlot($staff['ad'], 0, ['batch_id' => $b1, 'weekday' => $ydow, 'starts_at' => '06:00', 'ends_at' => '06:30', 'teacher_id' => $staff['t'],
        'valid_from' => $yesterday, 'is_active' => 1]);
    $ykey = "slot-$ys-$yesterday";
    Timetable::mark(['id' => $staff['t']], $ykey, 'done', ['topic' => 'Units']);
    $h = Attendance::hours($staff['t'], date('Y-m', strtotime($yesterday)));
    $sameMonth = date('Y-m', strtotime($yesterday)) === date('Y-m');
    check('taught without a punch: timetable minutes and "no punch"', $h['no_punch'] === 1 && $h['class_minutes'] === ($sameMonth ? 75 : 30), json_encode([$h['no_punch'], $h['class_minutes']]));

    // ---- a forgotten class punch --------------------------------------------------------------
    $p = http($t, 'teacher/punch.php');
    check('the page offers yesterday\'s class to ask about', str_contains($p['body'], 'name="key"') && str_contains($p['body'], 'ask_class'));
    http($t, 'teacher/punch.php', ['_csrf' => csrf($p['body']), 'action' => 'ask_class', 'key' => $ykey, 'punch_kind' => 'in', 'punch_time' => '06:02', 'reason' => 'No signal in the room']);
    $req = Db::one("SELECT * FROM attendance_requests WHERE staff_id = ? AND kind = 'punch'", [$staff['t']]);
    check('asked: a request with its class', $req && $req['session_id'] !== null && substr((string)$req['punch_at'], 11, 5) === '06:02');
    $dup = false;
    try {
        Attendance::askClassPunch(['id' => $staff['t']], $ykey, 'in', '06:03', 'again');
    } catch (InvalidArgumentException $e) {
        $dup = true;
    }
    check('the same punch cannot be asked for twice', $dup);
    $ad = $sign('ad');
    $ar = http($ad, 'admin/attendance.php?tab=requests');
    check('the admin sees it as a class start, with the batch', str_contains($ar['body'], 'Class start') && str_contains($ar['body'], "ZZ CP1 $tag"));
    http($ad, 'admin/attendance.php?tab=requests', ['_csrf' => csrf($ar['body']), 'id' => (int)$req['id'], 'decision' => 'approve']);
    $added = Db::one("SELECT * FROM staff_punches WHERE staff_id = ? AND place = 'correction'", [$staff['t']]);
    check('approved: added as a correction, with its class', $added && (int)$added['session_id'] === (int)$req['session_id'] && $added['kind'] === 'in');
    $already = false;
    try {
        Attendance::askClassPunch(['id' => $staff['t']], "session-" . (int)$req['session_id'], 'in', '06:04', 'again');
    } catch (InvalidArgumentException $e) {
        $already = str_contains($e->getMessage(), 'already there');
    }
    check('a punch already there cannot be asked for', $already);
    $future = false;
    try {
        Attendance::askClassPunch(['id' => $staff['t']], $key, 'out', '23:59', 'later');
    } catch (InvalidArgumentException $e) {
        $future = true;
    }
    check('a time in the future is refused', $future || date('H:i') === '23:59');

    // ---- the admin's punches ------------------------------------------------------------------
    $ap = http($ad, 'admin/attendance.php?tab=punches');
    check('the admin sees class punches with the batch and the minutes form', str_contains($ap['body'], 'Class start') && str_contains($ap['body'], "ZZ CP1 $tag") && str_contains($ap['body'], 'name="late"'));
    $ah = http($ad, 'admin/attendance.php?tab=hours');
    check('the hours tab has late and early', $ah['code'] === 200 && str_contains($ah['body'], 'Late / early'));

    // ---- an extra class, once punched, stays -----------------------------------------------------
    $xd = date('Y-m-d', strtotime('+3 days'));
    $x = Timetable::addExtra(['id' => $staff['t']], ['batch_id' => $b3, 'date' => $xd, 'starts_at' => '07:00', 'ends_at' => '07:30']);
    Db::insert('staff_punches', ['staff_id' => $staff['t'], 'kind' => 'in', 'session_id' => $x, 'punched_at' => date('Y-m-d H:i:s'), 'place' => 'no_location']);
    $kept = false;
    try {
        Timetable::deleteExtra($staff['t'], $x);
    } catch (InvalidArgumentException $e) {
        $kept = str_contains($e->getMessage(), 'punched');
    }
    check('a punched extra class cannot be removed', $kept && (bool)Db::value('SELECT 1 FROM class_sessions WHERE id = ?', [$x]));

    // ---- switches ---------------------------------------------------------------------------------
    set_setting('feature_timetable', '0');
    check('timetable off: no class punches on the punch page', !str_contains(http($t, 'teacher/punch.php')['body'], "Today's classes"));
    set_setting('feature_timetable', '1');
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_punches WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM attendance_requests WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM class_requests WHERE staff_id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM class_sessions WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM class_slots WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_cp_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($branches as $id) {
        Db::run('DELETE FROM branches WHERE id = ?', [$id]);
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
