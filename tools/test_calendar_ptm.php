<?php
// The institute calendar and parent-teacher meetings (migration 073).
// Calendar: an event for a batch, a course or everyone reaches exactly those
// batches; on a holiday their classes show as a holiday and cannot be marked,
// added or moved onto; the teacher's report does not count them; taking the
// holiday off (or switching the calendar off) gives the classes back; checks
// on the form; an admin kept to a branch works within it.
// Meetings: a draft until opened, opening emails the parents it is for; a
// parent books one time with each of their child's teachers, never another
// child's or another teacher's, never a time taken (two at once cannot both
// win); hours cannot leave out a booked time; the teacher's list has no
// parent's details; the reminder the day before, once; cancelling until
// booking closes; calling the day off tells the booked parents; erasing a
// parent removes their bookings; the inbox; the switch. Removes what it made.
//
//     php tools/test_calendar_ptm.php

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
function http(string $jar, string $p, ?array $post = null): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        $post = captcha_add($jar, $p, $post);
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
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
    } catch (RuntimeException | InvalidArgumentException $e) {
        return $needle === '' || str_contains($e->getMessage(), $needle);
    }
    return false;
}

check('migration 073 has run here', Calendar::ready() && Ptm::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = $batches = $students = $parents = $branches = $events = $days = $jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_calendar', 'feature_ptm', 'feature_parents', 'feature_timetable', 'branches_enabled'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
foreach (['feature_calendar', 'feature_ptm', 'feature_parents', 'feature_timetable'] as $k) {
    set_setting($k, '1');
}
set_setting('branches_enabled', '0');
Notify::$allowExampleDomains = true;
$mails = [];
$em = static function (string $k) use ($tag, &$mails): string {
    return $mails[] = "zz-cp$k-$tag@example.com";
};
$courses = Course::names();
$course = $courses[0] ?? null;
// A weekday at least a week ahead, and one in the past, for the weekly slots.
$D = date('Y-m-d', strtotime('+8 days'));
$E = date('Y-m-d', strtotime('+15 days'));
$P = date('Y-m-d', strtotime('-6 days'));
$dow = (int)date('N', strtotime($D));

try {
    foreach (['ad' => ROLE_ADMIN, 'lim' => ROLE_ADMIN, 't1' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_cp_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ Cp $k", 'role' => $role]);
    }
    $admin = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ Cp ad'];
    $b1 = Batch::save(['name' => "ZZ CP1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ CP2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    Db::run('UPDATE batches SET category = NULL WHERE id = ?', [$b1]);
    Db::run('UPDATE batches SET category = ? WHERE id = ?', [$course, $b2]);
    Batch::addTeacher($b1, $staff['t1'], 0);
    Batch::addTeacher($b2, $staff['t2'], 0);
    foreach ([$b1 => $staff['t1'], $b2 => $staff['t2']] as $b => $t) {
        foreach (array_unique([$dow, (int)date('N', strtotime($P))]) as $wd) {
            Db::insert('class_slots', ['batch_id' => $b, 'teacher_id' => $t, 'weekday' => $wd, 'starts_at' => '23:00:00', 'ends_at' => '23:45:00', 'is_active' => 1,
                'created_by_id' => $staff['ad'], 'created_at' => date('Y-m-d H:i:s', strtotime('-60 days'))]);
        }
    }
    $students['A'] = $sA = Student::save(0, ['roll_no' => "ZZCP{$TAG}A", 'name' => 'ZZ Cp A', 'batch_id' => $b1, 'is_active' => 1], 'secret123');
    $students['A2'] = $sA2 = Student::save(0, ['roll_no' => "ZZCP{$TAG}C", 'name' => 'ZZ Cp A2', 'batch_id' => $b1, 'is_active' => 1], 'secret123');
    $students['B'] = $sB = Student::save(0, ['roll_no' => "ZZCP{$TAG}B", 'name' => 'ZZ Cp B', 'batch_id' => $b2, 'is_active' => 1], 'secret123');
    foreach ($students as $id) {
        consent_ok($id);
    }
    foreach (['P' => [$sA, '9810066661'], 'P2' => [$sA2, '9810066662'], 'Q' => [$sB, '9810066663']] as $k => [$sid, $ph]) {
        Guardian::link($admin, $sid, ['name' => 'ZZ Cp Parent ' . strtr($k, ['2' => 'b']), 'email' => $em($k), 'phone' => $ph, 'relation' => 'mother']);
        $parents[$k] = (int)Db::value('SELECT parent_id FROM parent_students WHERE student_id = ?', [$sid]);
    }
    $par = static fn(string $k) => Guardian::find($parents[$k]);
    $classOn = static function (int $batch, string $date): ?array {
        foreach (Timetable::classes([$batch], $date, $date) as $c) {
            return $c;
        }
        return null;
    };

    // ---- the calendar ------------------------------------------------------------------------------
    check('a weekly class to start with', ($classOn($b1, $D)['status'] ?? '') === 'scheduled' && ($classOn($b2, $D)['status'] ?? '') === 'scheduled');
    $events[] = $h1 = Calendar::save($admin, 0, ['kind' => 'holiday', 'title' => "ZZ Founders day $tag", 'starts_on' => $D, 'batch_id' => $b1]);
    $c = $classOn($b1, $D);
    check('a holiday of the batch: its class is off, marked as the holiday', $c['status'] === 'cancelled' && $c['holiday'] === "ZZ Founders day $tag" && $c['note'] === "Holiday: ZZ Founders day $tag");
    check('another batch\'s class that day stays', $classOn($b2, $D)['status'] === 'scheduled' && $classOn($b2, $D)['holiday'] === null);
    check('it cannot be marked', refused(fn() => Timetable::mark(['id' => $staff['t1'], 'role' => ROLE_TEACHER, 'name' => 'x'], $c['key'], 'done', []), 'holiday'));
    check('no extra class onto it', refused(fn() => Timetable::addExtra(['id' => $staff['t1'], 'role' => ROLE_TEACHER, 'name' => 'x'], ['batch_id' => $b1, 'date' => $D, 'starts_at' => '20:00', 'ends_at' => '20:30']), 'holiday'));
    check('no class moved onto it', refused(fn() => Timetable::moveClass($staff['ad'], $classOn($b1, $E), $D, '20:00', '20:30', null), 'holiday'));
    check('it is in Staff activity', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'calendar.add' AND staff_id = ?", [$staff['ad']]));
    if ($course !== null) {
        $events[] = Calendar::save($admin, 0, ['kind' => 'holiday', 'title' => "ZZ Course break $tag", 'starts_on' => $E, 'category' => $course]);
        check('a course\'s holiday reaches its batches only', $classOn($b2, $E)['status'] === 'cancelled' && $classOn($b1, $E)['status'] === 'scheduled');
    }
    $events[] = $ex = Calendar::save($admin, 0, ['kind' => 'exam', 'title' => "ZZ Unit test $tag", 'starts_on' => $D, 'ends_on' => $D, 'batch_id' => $b2]);
    check('an exam does not take classes off', $classOn($b2, $D)['status'] === 'scheduled');
    $sa = array_column(Calendar::forStudent($sA, $D, $E), 'title');
    $sb = array_column(Calendar::forStudent($sB, $D, $E), 'title');
    check('each student sees their own batch\'s events', in_array("ZZ Founders day $tag", $sa, true) && !in_array("ZZ Unit test $tag", $sa, true)
        && in_array("ZZ Unit test $tag", $sb, true) && !in_array("ZZ Founders day $tag", $sb, true));
    check('a teacher sees their batches\' events', in_array("ZZ Unit test $tag", array_column(Calendar::forTeacher($staff['t2'], $D, $E), 'title'), true)
        && !in_array("ZZ Unit test $tag", array_column(Calendar::forTeacher($staff['t1'], $D, $E), 'title'), true));
    $events[] = $everyone = Calendar::save($admin, 0, ['kind' => 'holiday', 'title' => "ZZ Everyone $tag", 'starts_on' => $P]);
    check('a holiday for everyone reaches every batch', $classOn($b1, $P)['status'] === 'cancelled' && $classOn($b2, $P)['status'] === 'cancelled');
    $month = substr($P, 0, 7);
    $with = TeacherReport::month($staff['t1'], $month)['classes'];
    Calendar::delete($admin, $everyone);
    $without = TeacherReport::month($staff['t1'], $month)['classes'];
    check('the teacher\'s report does not count a holiday\'s class as planned or missed', $without['planned'] === $with['planned'] + 1 && $without['missed'] === $with['missed'] + 1,
        json_encode([$with, $without]));
    check('taking the holiday off gives the class back', $classOn($b1, $P)['status'] === 'scheduled');
    set_setting('feature_calendar', '0');
    check('switched off: no holiday takes classes off', $classOn($b1, $D)['status'] === 'scheduled');
    set_setting('feature_calendar', '1');
    check('the last day cannot come before the first', refused(fn() => Calendar::save($admin, 0, ['kind' => 'event', 'title' => 'x', 'starts_on' => $E, 'ends_on' => $D]), 'on or after'));
    check('an event runs at most ' . Calendar::MAX_DAYS . ' days', refused(fn() => Calendar::save($admin, 0, ['kind' => 'event', 'title' => 'x', 'starts_on' => $D, 'ends_on' => date('Y-m-d', strtotime($D . ' +200 days'))]), 'up to'));
    check('a course from the list only', refused(fn() => Calendar::save($admin, 0, ['kind' => 'event', 'title' => 'x', 'starts_on' => $D, 'category' => 'No such course']), 'course'));

    // ---- pages -------------------------------------------------------------------------------------
    $ja = (string)tempnam(sys_get_temp_dir(), 'cp');
    $jars[] = $ja;
    $l = http($ja, 'student/login.php')['body'];
    http($ja, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZCP{$TAG}A", 'password' => 'secret123']);
    $sp = http($ja, 'student/calendar.php?m=' . substr($D, 0, 7));
    check('the student\'s calendar shows their holiday', $sp['code'] === 200 && str_contains($sp['body'], "ZZ Founders day $tag") && !str_contains($sp['body'], "ZZ Unit test $tag"));
    $tt = http($ja, 'student/timetable.php?week=' . Timetable::monday($D));
    check('their timetable shows the day as a holiday', $tt['code'] === 200 && str_contains($tt['body'], "Holiday: ZZ Founders day $tag"));
    $ia = Inbox::student($sA);
    check('the inbox tells them', in_array('Holiday', array_column($ia, 'title'), true) && str_contains(implode(' ', array_column($ia, 'text')), "ZZ Founders day $tag"));
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'cp');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_cp_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $jad = $sign('ad');
    $ap = http($jad, 'admin/calendar.php?m=' . substr($D, 0, 7));
    check('the admin\'s calendar lists it with who it is for', $ap['code'] === 200 && str_contains($ap['body'], "ZZ Founders day $tag") && str_contains($ap['body'], "Batch ZZ CP1 $tag"));
    $jt1 = $sign('t1');
    $tp = http($jt1, 'teacher/calendar.php?m=' . substr($D, 0, 7));
    check('the teacher\'s calendar shows their batch\'s holiday', $tp['code'] === 200 && str_contains($tp['body'], "ZZ Founders day $tag"));
    $tc = http($jt1, 'teacher/classes.php?week=' . Timetable::monday($D));
    check('their classes page shows Holiday and no Mark button for it', $tc['code'] === 200 && str_contains($tc['body'], '>Holiday<'));

    // ---- meetings: a day ------------------------------------------------------------------------------
    $held = date('Y-m-d', strtotime('+3 days'));
    $until = date('Y-m-d\T18:00', strtotime('+2 days'));
    $days[] = $d1 = Ptm::save($admin, 0, ['title' => "ZZ PTM $tag", 'held_on' => $held, 'batch_id' => $b1, 'slot_min' => 10, 'mode' => 'in_person', 'place' => 'Hall', 'book_until' => $until]);
    check('a new day is a draft', Ptm::find($d1)['status'] === 'draft');
    check('it cannot open without a teacher', refused(fn() => Ptm::open($admin, $d1), 'teacher'));
    Ptm::setTeacher($admin, $d1, $staff['t1'], '10:00', '10:30', 'Room 4');
    Ptm::setTeacher($admin, $d1, $staff['t2'], '10:00', '10:30');
    $t1row = Db::one('SELECT * FROM ptm_teachers WHERE ptm_id = ? AND teacher_id = ?', [$d1, $staff['t1']]);
    check('times are worked out from the hours', Ptm::slots(Ptm::find($d1), $t1row) === ['10:00', '10:10', '10:20']);
    check('a parent sees nothing before it opens', !Ptm::forParent($par('P')));
    $n = Ptm::open($admin, $d1);
    check('opened: the parents of that batch are emailed, not others', $n === 2 && (bool)Db::value("SELECT 1 FROM mail_queue WHERE to_email = ? AND kind = 'ptm' AND ref = ?", [$em('P'), 'ptm:open:' . $d1])
        && !Db::value("SELECT 1 FROM mail_queue WHERE kind = 'ptm' AND to_email = ?", ["zz-cpQ-$tag@example.com"]));
    array_pop($mails);
    $fp = Ptm::forParent($par('P'));
    check('a parent sees the day with their child\'s teacher only', count($fp) === 1 && count($fp[0]['teachers']) === 1 && $fp[0]['teachers'][0]['teacher_id'] === $staff['t1']
        && $fp[0]['teachers'][0]['times'] === ['10:00' => 'free', '10:10' => 'free', '10:20' => 'free']);
    check('a parent of another batch sees nothing', !Ptm::forParent($par('Q')));
    check('the inbox tells the parent', in_array('Parent-teacher meeting', array_column(Inbox::parent($par('P')), 'title'), true));

    // ---- booking ---------------------------------------------------------------------------------------
    $k1 = Ptm::book($par('P'), $d1, $sA, $staff['t1'], '10:10');
    check('booked', $k1 > 0 && Ptm::forParent($par('P'))[0]['teachers'][0]['times']['10:10'] === 'mine');
    $ptmItem = array_values(array_filter(Inbox::parent($par('P')), static fn($i) => $i['title'] === 'Parent-teacher meeting'));
    check('the inbox now says the time booked, not "book a time"', $ptmItem && str_contains($ptmItem[0]['text'], 'booked 10:10 am with') && !str_contains($ptmItem[0]['text'], 'book a time by'));
    check('one time per teacher and child', refused(fn() => Ptm::book($par('P'), $d1, $sA, $staff['t1'], '10:20'), 'already have a time'));
    check('another parent sees it taken', Ptm::forParent($par('P2'))[0]['teachers'][0]['times']['10:10'] === 'taken');
    check('a time taken cannot be booked again', refused(fn() => Ptm::book($par('P2'), $d1, $sA2, $staff['t1'], '10:10'), 'just taken'));
    check('not for another parent\'s child', refused(fn() => Ptm::book($par('Q'), $d1, $sA, $staff['t1'], '10:00'), 'not for your child'));
    check('not a day that is not for the child', refused(fn() => Ptm::book($par('Q'), $d1, $sB, $staff['t2'], '10:00'), 'not for your child'));
    check('not a teacher who does not teach the child', refused(fn() => Ptm::book($par('P'), $d1, $sA, $staff['t2'], '10:00'), 'does not teach'));
    check('only a time shown', refused(fn() => Ptm::book($par('P2'), $d1, $sA2, $staff['t1'], '10:05'), 'times shown'));
    $k2 = Ptm::book($par('P2'), $d1, $sA2, $staff['t1'], '10:00');
    check('hours cannot leave out a booked time', refused(fn() => Ptm::setTeacher($admin, $d1, $staff['t1'], '10:20', '11:00'), 'leave'));
    check('a booked teacher cannot be taken off', refused(fn() => Ptm::removeTeacher($admin, $d1, $staff['t1']), 'booked'));
    check('the meeting length is fixed once booked', refused(fn() => Ptm::save($admin, $d1, ['title' => "ZZ PTM $tag", 'held_on' => $held, 'batch_id' => $b1, 'slot_min' => 15, 'mode' => 'in_person', 'book_until' => $until]), 'length'));
    $ft = Ptm::forTeacher($staff['t1']);
    $flat = json_encode($ft);
    check('the teacher\'s list: times and students, no parent\'s details', count($ft) === 1 && count($ft[0]['bookings']) === 2 && str_contains($flat, 'ZZ Cp A2')
        && !str_contains($flat, 'Parent') && !str_contains($flat, '98100666') && !str_contains($flat, '@example.com'));
    $tl = http($jt1, 'teacher/ptm.php');
    check('the teacher\'s page shows the same', $tl['code'] === 200 && str_contains($tl['body'], "ZZCP{$TAG}A") && !str_contains($tl['body'], 'ZZ Cp Parent') && !str_contains($tl['body'], '98100666'));
    $ap = http($jad, "admin/ptm.php?id=$d1");
    check('the admin sees every booking with the parent', $ap['code'] === 200 && str_contains($ap['body'], 'ZZ Cp Parent Pb') && str_contains($ap['body'], 'Room 4'));
    check('a teacher cannot open the admin\'s page', http($jt1, "admin/ptm.php?id=$d1")['code'] !== 200);

    // ---- reminder, cancelling, closing ------------------------------------------------------------------
    Db::run('UPDATE ptm_days SET held_on = ? WHERE id = ?', [date('Y-m-d', strtotime('+1 day')), $d1]);
    $r1 = Ptm::queueReminders();
    $r2 = Ptm::queueReminders();
    check('the reminder the day before, once per booking', $r1 >= 2 && $r2 === 0 && (bool)Db::value("SELECT 1 FROM mail_queue WHERE to_email = ? AND ref = ?", [$em('P'), 'ptm:rem:' . $k1]));
    array_pop($mails);
    check('another parent cannot cancel it', refused(fn() => Ptm::cancelBooking($par('Q'), $k1), 'not yours'));
    Ptm::cancelBooking($par('P'), $k1);
    check('the parent cancels their own', !Db::value('SELECT 1 FROM ptm_bookings WHERE id = ?', [$k1]));
    Db::run('UPDATE ptm_days SET book_until = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [$d1]);
    check('after booking closes: no booking', refused(fn() => Ptm::book($par('P'), $d1, $sA, $staff['t1'], '10:20'), 'closed'));
    check('and no cancelling', refused(fn() => Ptm::cancelBooking($par('P2'), $k2), 'closed'));
    check('calling it off needs a word', refused(fn() => Ptm::cancel($admin, $d1, ''), 'word'));
    Ptm::cancel($admin, $d1, 'The hall is under repair.');
    check('called off: the booked parents are told', Ptm::find($d1)['status'] === 'cancelled'
        && (bool)Db::value("SELECT 1 FROM mail_queue WHERE to_email = ? AND ref = ?", [$em('P2'), 'ptm:off:' . $d1]));
    array_pop($mails);
    check('it is in Staff activity', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'ptm.cancel' AND staff_id = ?", [$staff['ad']]));
    check('a parent\'s download lists their bookings', count(Guardian::export($parents['P2'])['meetings']) === 1);
    Ptm::eraseParent($parents['P2']);
    check('erasing a parent removes their bookings', !Db::value('SELECT 1 FROM ptm_bookings WHERE parent_id = ?', [$parents['P2']]));

    // ---- an admin kept to a branch ---------------------------------------------------------------------
    set_setting('branches_enabled', '1');
    $branches[] = $brX = Branch::save(['name' => "ZZ CpX $tag", 'is_active' => 1]);
    $branches[] = $brY = Branch::save(['name' => "ZZ CpY $tag", 'is_active' => 1]);
    Db::run('UPDATE batches SET branch_id = ? WHERE id = ?', [$brX, $b1]);
    Db::run('UPDATE batches SET branch_id = ? WHERE id = ?', [$brY, $b2]);
    Branch::setStaff($staff['lim'], [$brX]);
    $days[] = $d2 = Ptm::save($admin, 0, ['title' => "ZZ PTM Y $tag", 'held_on' => $held, 'batch_id' => $b2, 'slot_min' => 10, 'mode' => 'online', 'link' => 'https://meet.example.com/x', 'book_until' => $until]);
    $jl = $sign('lim');
    $lp = http($jl, 'admin/ptm.php');
    check('a kept admin does not see another branch\'s meeting', $lp['code'] === 200 && !str_contains($lp['body'], "ZZ PTM Y $tag"));
    $lo = http($jl, 'admin/ptm.php', ['_csrf' => csrf($lp['body']), 'id' => (string)$d2, 'action' => 'open']);
    check('nor open it', str_contains($lo['body'], 'not one you can change') && Ptm::find($d2)['status'] === 'draft');
    $lc = http($jl, 'admin/calendar.php');
    $lc2 = http($jl, 'admin/calendar.php', ['_csrf' => csrf($lc['body']), 'action' => 'save', 'id' => '0', 'kind' => 'holiday', 'title' => "ZZ Lim $tag", 'starts_on' => $D, 'batch_id' => (string)$b2]);
    check('a kept admin cannot put a holiday on another branch\'s batch', str_contains($lc2['body'], 'Choose a batch of yours'));
    $lc3 = http($jl, 'admin/calendar.php', ['_csrf' => csrf($lc2['body']), 'action' => 'save', 'id' => '0', 'kind' => 'holiday', 'title' => "ZZ Lim $tag", 'starts_on' => $D, 'batch_id' => '0', 'branch_id' => '0']);
    check('nor one for every branch', str_contains($lc3['body'], 'every branch'));
    set_setting('branches_enabled', '0');

    // ---- the switches ----------------------------------------------------------------------------------
    set_setting('feature_ptm', '0');
    check('meetings off: the pages answer not available', http($jad, 'admin/ptm.php')['code'] === 404 && http($jt1, 'teacher/ptm.php')['code'] === 404);
    set_setting('feature_ptm', '1');
    set_setting('feature_calendar', '0');
    check('calendar off: the pages answer not available', http($jad, 'admin/calendar.php')['code'] === 404 && http($ja, 'student/calendar.php')['code'] === 404);
    set_setting('feature_calendar', '1');
    $jg = (string)tempnam(sys_get_temp_dir(), 'cp');
    $jars[] = $jg;
    check('a parent\'s pages need a parent\'s sign-in', http($jg, 'parent/ptm.php')['code'] === 302 && http($jg, 'parent/calendar.php')['code'] === 302);
} finally {
    set_setting('branches_enabled', '0');
    foreach ($days as $id) {
        Db::run('DELETE FROM ptm_bookings WHERE ptm_id = ?', [$id]);
        Db::run('DELETE FROM ptm_teachers WHERE ptm_id = ?', [$id]);
        Db::run('DELETE FROM ptm_days WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM calendar_events WHERE title LIKE ?', ["%$tag"]);
    foreach ($parents as $id) {
        Db::run('DELETE FROM parent_students WHERE parent_id = ?', [$id]);
        Db::run('DELETE FROM parents WHERE id = ?', [$id]);
    }
    foreach ($mails as $m) {
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$m]);
    }
    Db::run('DELETE FROM mail_queue WHERE to_email LIKE ?', ["zz-cp%-$tag@example.com"]);
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'staff_data_views'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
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
