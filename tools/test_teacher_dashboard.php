<?php
// The teacher's dashboard (teacher/index.php, 2.1.0): today's classes in
// time order with their stage (Not marked, On now, Cancelled, Later),
// Start class only when the class may be punched, Mark taught to the
// class's own form and back, the punch and a refusal coming back to the
// dashboard, Waiting for you counting a doubt and a class not marked, the
// top bar's class chip on every teacher page, "No class today" with the
// next one, everything following Control access and the Control Panel, and
// never a student's mobile number or email. Removes everything it made.
//
//     php tools/test_teacher_dashboard.php
//
// Uses the clock: run it between 05:00 and 20:00.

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
    preg_match('/^Location:\s*(\S+)/mi', substr($r, 0, $hs), $loc);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'location' => $loc[1] ?? ''];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
/** The list of today's classes only. */
function today_list(string $h): string
{
    return preg_match('#<ul class="td-classes">(.*?)</ul>#s', $h, $m) ? $m[1] : '';
}

$hour = (int)date('G');
if ($hour < 5 || $hour >= 20) {
    echo "skipped: this test uses the clock; run it between 05:00 and 20:00\n\n0 passed, 0 failed\n";
    exit(0);
}

// ---- where a class stands (no database) ---------------------------------------------------------
$c = ['date' => '2026-12-09', 'starts_at' => '10:00', 'ends_at' => '11:00', 'status' => 'scheduled', 'holiday' => null];
$at = static fn(string $t): int => (int)strtotime('2026-12-09 ' . $t);
check('stage: later, more than 15 minutes before', Timetable::stage($c, $at('09:40')) === 'later');
check('stage: soon, within 15 minutes', Timetable::stage($c, $at('09:50')) === 'soon');
check('stage: now, from the start to the end', Timetable::stage($c, $at('10:00')) === 'now' && Timetable::stage($c, $at('10:59')) === 'now');
check('stage: over once ended and not marked', Timetable::stage($c, $at('11:00')) === 'over');
check('stage: done, cancelled and holiday whatever the time', Timetable::stage(['status' => 'done'] + $c, $at('10:30')) === 'done'
    && Timetable::stage(['status' => 'cancelled'] + $c, $at('10:30')) === 'cancelled'
    && Timetable::stage(['status' => 'cancelled', 'holiday' => 'Diwali'] + $c, $at('10:30')) === 'holiday');
$two = [['status' => 'done'] + $c, ['starts_at' => '12:00', 'ends_at' => '13:00'] + $c];
check('now or next skips a class marked taught', (Timetable::nowOrNext($two, $at('10:30'))['starts_at'] ?? '') === '12:00');
check('now or next is null once the day is done', Timetable::nowOrNext($two, $at('13:30')) === null);

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$doubts = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'feature_attendance', 'feature_timetable', 'feature_doubts'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('feature_attendance', '1');
set_setting('feature_timetable', '1');
set_setting('feature_doubts', '1');
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$SU = ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test'];
$today = date('Y-m-d');
$dow = (int)date('N');
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$hm = static fn(string $rel): string => date('H:i', strtotime($rel));

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_td_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ td $k $tag", 'role' => $role]);
    }
    $teacher = ['id' => $staff['t'], 'role' => ROLE_TEACHER, 'name' => 'ZZ td t'];
    $batches[] = $b1 = Batch::save(['name' => "ZZ TD1 $tag", 'is_active' => 1]);
    $batches[] = $b2 = Batch::save(['name' => "ZZ TD2 $tag", 'is_active' => 1]);
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['t2'], 0);

    $phone = '98' . str_pad((string)random_int(0, 99999999), 8, '0');
    $email = "zz.td.$tag@example.com";
    $students[] = $s1 = Db::insert('students', ['roll_no' => 'ZZTD' . strtoupper($tag), 'name' => "ZZ Td student $tag", 'password_hash' => 'x',
        'signup_source' => 'staff', 'phone' => $phone, 'email' => $email, 'batch_id' => $b1]);
    Batch::syncMain($s1);
    $q = Db::one('SELECT id FROM questions WHERE is_active = 1 ORDER BY id LIMIT 1');
    if ($q) {
        $doubts[] = Db::insert('doubts', ['student_id' => $s1, 'question_id' => (int)$q['id'], 'body' => "ZZ doubt $tag"]);
    }

    // Four classes today: one over and not marked, one on now, one cancelled, one later.
    $slot = static fn(int $batch, int $day, string $from, string $to, int $t): int => Timetable::saveSlot($staff['ad'], 0,
        ['batch_id' => $batch, 'weekday' => $day, 'starts_at' => $from, 'ends_at' => $to, 'teacher_id' => $t, 'room' => '7', 'valid_from' => $today, 'is_active' => 1]);
    $over = $slot($b1, $dow, $hm('-4 hours'), $hm('-3 hours'), $staff['t']);
    $now = $slot($b1, $dow, $hm('-10 minutes'), $hm('+50 minutes'), $staff['t']);
    $off = $slot($b1, $dow, $hm('+65 minutes'), $hm('+95 minutes'), $staff['t']);
    $later = $slot($b1, $dow, $hm('+2 hours'), $hm('+3 hours'), $staff['t']);
    Timetable::mark($teacher, "slot-$off-$today", 'cancelled', ['note' => "Called off $tag"]);
    // The second teacher has nothing today and a class tomorrow.
    $slot($b2, (int)date('N', strtotime('+1 day')), '10:00', '11:00', $staff['t2']);

    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'td');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_td_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $t = $sign('t');
    $d = http($t, 'teacher/index.php');
    $h = $d['body'];
    $list = today_list($h);
    check('the dashboard opens with today\'s classes', $d['code'] === 200 && str_contains($h, '<h1 class="page-title">Dashboard</h1>') && str_contains($h, "Today's classes"));
    // A class with a row of its own (the cancelled one) goes by session-<id>: found by its word.
    $pos = [strpos($list, 'id="c-slot-' . $over . '-' . $today . '"'), strpos($list, 'id="c-slot-' . $now . '-' . $today . '"'),
        strpos($list, "Called off $tag"), strpos($list, 'id="c-slot-' . $later . '-' . $today . '"')];
    check('all four classes, in time order', !in_array(false, $pos, true) && $pos === array_values(array_unique($pos)) && $pos[0] < $pos[1] && $pos[1] < $pos[2] && $pos[2] < $pos[3], json_encode($pos));
    check('each with where it stands', str_contains($list, 'Not marked') && str_contains($list, 'On now') && str_contains($list, 'Cancelled') && str_contains($list, 'Later'));
    check('the cancelled class gives its word', str_contains($list, "Called off $tag"));
    check('the class on now is above the list', str_contains($h, 'data-tt-next') && preg_match('/data-tt-next-lead>On now</', $h) === 1);
    check('Start class for the class on now only', substr_count($list, 'value="in" class="btn btn-sm btn-primary">Start class') === 1
        && str_contains($list, 'name="key" value="slot-' . $now . '-' . $today . '"'));
    check('the later class says when it can be started', str_contains($list, 'Start from'));
    check('Mark taught opens the class\'s own form', str_contains($list, 'mark=slot-' . $over . '-' . $today));
    check('the top bar shows the class on now', preg_match('/class="tt-chip tt-in-bar is-now"[^>]*data-tt-chip/', $h) === 1 && str_contains($h, 'ZZ TD1 ' . $tag . '</span>'));
    check('Waiting for you counts the class not marked', preg_match('#<strong>1</strong>\s*<span>class not marked</span>#', $h) === 1);
    if ($q) {
        check('and the doubt', preg_match('#<strong>1</strong>\s*<span>doubt to answer</span>#', $h) === 1);
    }
    check('the punch beside the greeting', str_contains($h, 'Not punched in yet') && str_contains($h, '>Punch in</button>'));
    check('the student\'s name, never their mobile or email', !str_contains($h, $phone) && !str_contains($h, $email));
    check('the script that keeps the stages current is loaded', str_contains($h, 'assets/js/teacher-today.js'));

    // ---- punches from the dashboard come back to it ------------------------------------------
    $tk = csrf($h);
    $r = http($t, 'teacher/punch.php', ['_csrf' => $tk, 'action' => 'punch', 'kind' => 'in', 'back' => 'home', 'lat' => '', 'lng' => '', 'acc' => '', 'geo_error' => 'Location permission refused']);
    check('Punch in from the dashboard goes back there', $r['code'] === 302 && str_ends_with($r['location'], '/index.php'), $r['location']);
    $r = http($t, 'teacher/punch.php', ['_csrf' => $tk, 'action' => 'class', 'key' => "slot-$now-$today", 'kind' => 'in', 'back' => 'home', 'lat' => '', 'lng' => '', 'acc' => '', 'geo_error' => '']);
    check('Start class too, to today\'s list', $r['code'] === 302 && str_ends_with($r['location'], '/index.php#today'), $r['location']);
    $r = http($t, 'teacher/punch.php', ['_csrf' => $tk, 'action' => 'class', 'key' => "slot-$later-$today", 'kind' => 'out', 'back' => 'home', 'lat' => '', 'lng' => '', 'acc' => '', 'geo_error' => '']);
    check('a refused punch comes back too', $r['code'] === 302 && str_ends_with($r['location'], '/index.php'), $r['location']);
    $h = http($t, 'teacher/index.php')['body'];
    check('with its reason on the dashboard', str_contains($h, 'notice-error') && str_contains($h, 'You can start this class from'));
    check('the punch and the class start show', str_contains($h, 'Punched in at') && str_contains(today_list($h), 'Started ') && str_contains(today_list($h), '>End class</button>'));
    check('the punches were kept', (int)Db::value("SELECT COUNT(*) FROM staff_punches WHERE staff_id = ? AND kind = 'in'", [$staff['t']]) === 2);
    $p = http($t, 'teacher/punch.php');
    check('a punch from its own page still stays there', str_contains(http($t, 'teacher/punch.php', ['_csrf' => csrf($p['body']), 'action' => 'punch', 'kind' => 'out', 'lat' => '', 'lng' => '', 'acc' => '', 'geo_error' => 'x'])['location'], '/punch.php'));

    // ---- Mark taught and back ---------------------------------------------------------------------
    $monday = Timetable::monday($today);
    $cl = http($t, 'teacher/classes.php?week=' . $monday . '&mark=slot-' . $over . '-' . $today);
    check('the class\'s Mark form is open, with the way back', preg_match('#<tr id="c-slot-' . $over . '-' . $today . '".*?<details class="tt-mark" open>.*?name="back" value="home"#s', $cl['body']) === 1);
    check('only that class\'s', substr_count($cl['body'], 'name="back" value="home"') === 1);
    $r = http($t, 'teacher/classes.php', ['_csrf' => csrf($cl['body']), 'action' => 'mark', 'key' => "slot-$over-$today", 'status' => 'done', 'week' => $monday, 'back' => 'home', 'topic' => "Topic $tag"]);
    check('saving goes back to the dashboard', $r['code'] === 302 && str_ends_with($r['location'], '/index.php#today'), $r['location']);
    $h = http($t, 'teacher/index.php')['body'];
    check('the class reads Taught, with its topic', str_contains(today_list($h), 'Taught') && str_contains(today_list($h), "Topic $tag") && !str_contains(today_list($h), 'Not marked'));
    check('and is no longer waiting', !str_contains($h, 'class not marked'));
    $r = http($t, 'teacher/classes.php', ['_csrf' => csrf($cl['body']), 'action' => 'mark', 'key' => "slot-$over-$today", 'status' => 'done', 'week' => $monday, 'topic' => "Topic $tag"]);
    check('marked on its own page, it stays there', str_contains($r['location'], '/classes.php?week='), $r['location']);

    // ---- the top bar on another page -----------------------------------------------------------------
    $cal = http($t, 'teacher/calendar.php')['body'];
    check('every teacher page shows the class chip', str_contains($cal, 'data-tt-chip') && str_contains($cal, 'ZZ TD1 ' . $tag));

    // ---- a teacher with no class today ----------------------------------------------------------------
    $t2 = $sign('t2');
    $h2 = http($t2, 'teacher/index.php')['body'];
    check('no class today names the next one', str_contains($h2, 'No class today.') && str_contains($h2, date('l j M', strtotime($tomorrow))) && str_contains($h2, 'ZZ TD2 ' . $tag));
    check('no chip in their top bar', !str_contains($h2, 'data-tt-chip'));
    check('another teacher\'s classes are not theirs', !str_contains($h2, 'ZZ TD1 ' . $tag));
    check('nothing waiting: all caught up', str_contains($h2, 'All caught up'));

    // ---- Control access and the Control Panel ---------------------------------------------------------
    StaffAccess::savePerson($staff['t'], ['teach.classes' => 0], null, $SU);
    StaffAccess::reset();
    $h = http($t, 'teacher/index.php')['body'];
    check('My classes locked: no list, no chip', !str_contains($h, "Today's classes") && !str_contains($h, 'data-tt-chip') && !str_contains($h, 'Classes this week'));
    check('the punch stays', str_contains($h, 'Punched out at') || str_contains($h, 'Punched in at'));
    StaffAccess::savePerson($staff['t'], ['teach.classes' => null], null, $SU);
    StaffAccess::savePerson($staff['t'], ['teach.punch' => 0], null, $SU);
    StaffAccess::reset();
    $h = http($t, 'teacher/index.php')['body'];
    check('Punch locked: no punch and no Start class, the list stays', !str_contains($h, 'class="td-punch"') && !str_contains($h, '>End class<') && str_contains($h, "Today's classes"));
    StaffAccess::savePerson($staff['t'], ['teach.punch' => null], null, $SU);
    StaffAccess::savePerson($staff['t'], ['teach.doubts' => 0], null, $SU);
    StaffAccess::reset();
    check('Doubts locked: not counted', !str_contains(http($t, 'teacher/index.php')['body'], 'doubt to answer'));
    StaffAccess::savePerson($staff['t'], ['teach.doubts' => null], null, $SU);
    set_setting('feature_timetable', '0');
    $h = http($t, 'teacher/index.php')['body'];
    check('timetable off: no list and no chip anywhere', !str_contains($h, "Today's classes") && !str_contains(http($t, 'teacher/calendar.php')['body'], 'data-tt-chip'));
    set_setting('feature_timetable', '1');
    set_setting('feature_attendance', '0');
    $h = http($t, 'teacher/index.php')['body'];
    check('attendance off: no punch', !str_contains($h, 'class="td-punch"') && !str_contains($h, 'Teaching this month') && str_contains($h, "Today's classes"));
    set_setting('feature_attendance', '1');
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher' OR audience IN ('person:" . (int)($staff['t'] ?? 0) . "', 'person:" . (int)($staff['t2'] ?? 0) . "')");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($doubts as $id) {
        Db::run('DELETE FROM doubts WHERE id = ?', [$id]);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_punches WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM attendance_requests WHERE staff_id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM class_sessions WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM class_slots WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM student_batches WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM staff_audit WHERE target LIKE ?', ['%' . $tag . '%']);
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_td_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    StaffAccess::reset();
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
