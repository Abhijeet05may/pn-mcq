<?php
// The student's Classes page (2.9.0): today's classes with the one on now
// first (teacher, room, live link, what was taught, their attendance),
// coming, past and cancelled classes by date, the subject filter, the week
// as a tab, the menu item, the dashboard's Today's classes at the top (and
// the next class when there is none today), another batch's classes never
// shown, and the switch. Uses the clock: run between 04:00 and 22:00.
// Removes every row it made and puts settings back.
//
//     php tools/test_student_classes.php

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
if ($hour < 4 || $hour >= 22) {
    exit("Run this between 04:00 and 22:00: it needs today's classes on either side of now.\n");
}
check('migration 049 has run here', Timetable::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$staff = 0;
$batches = [];
$students = [];
$subjectsMade = [];
$jars = [];
$saved = [];
foreach (['student_login', 'feature_timetable', 'feature_attendance', 'feature_homework'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('student_login', 'optional');
set_setting('feature_timetable', '1');
set_setting('feature_attendance', '1');
settings_cache(true);
$today = date('Y-m-d');
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$yesterday = date('Y-m-d', strtotime('-1 day'));

try {
    $staff = Db::insert('admin_users', ['username' => "zz_sc_t_$tag", 'password_hash' => password_hash('x' . $tag, PASSWORD_DEFAULT), 'display_name' => "ZZ Sc Teacher $tag", 'role' => ROLE_TEACHER]);
    $subj = array_map('intval', array_column(Db::all('SELECT id FROM subjects ORDER BY id LIMIT 2'), 'id'));
    while (count($subj) < 2) {
        $subj[] = $subjectsMade[] = Db::insert('subjects', ['name' => 'ZZ Subject ' . $tag . count($subj)]);
    }
    $names = array_column(Db::all('SELECT id, name FROM subjects WHERE id IN (' . implode(',', $subj) . ')'), 'name', 'id');
    [$s1, $s2] = $subj;

    $b1 = $batches[] = Batch::save(['name' => "ZZ SC Batch $tag", 'is_active' => 1]);
    $b2 = $batches[] = Batch::save(['name' => "ZZ SC Other $tag", 'is_active' => 1]);
    foreach (['a' => $b1, 'b' => $b2] as $x => $b) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZSC$TAG$x", 'name' => "ZZ Sc $x", 'batch_id' => $b, 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    $sess = static function (int $batch, string $date, string $start, string $end, int $subject, array $more = []) use ($staff): int {
        return Db::insert('class_sessions', $more + ['batch_id' => $batch, 'class_date' => $date, 'starts_at' => $start, 'ends_at' => $end,
            'subject_id' => $subject, 'teacher_id' => $staff, 'status' => 'scheduled']);
    };
    $hm = static fn(int $min): string => date('H:i:00', strtotime("$min minutes"));
    $sess($b1, $today, $hm(-10), $hm(50), $s1, ['room' => "R7$tag", 'live_link' => 'https://example.org/live']);
    $done = $sess($b1, $today, $hm(-200), $hm(-140), $s2, ['status' => 'done', 'topic' => "Refraction $tag", 'marked_by_id' => $staff, 'marked_at' => date('Y-m-d H:i:s')]);
    Db::insert('student_attendance', ['session_id' => $done, 'student_id' => $students['a'], 'status' => 'present', 'marked_by_id' => $staff, 'marked_at' => date('Y-m-d H:i:s')]);
    $sess($b1, $tomorrow, '10:00:00', '11:00:00', $s2, ['room' => "Tomorrow$tag"]);
    $sess($b1, date('Y-m-d', strtotime('+3 days')), '12:00:00', '13:00:00', $s1, ['status' => 'cancelled', 'note' => "Teacher unwell $tag"]);
    $sess($b1, $yesterday, '09:00:00', '10:00:00', $s1, ['status' => 'done', 'topic' => "Lenses $tag"]);
    // The other batch: nothing today, a class tomorrow.
    $sess($b2, $tomorrow, '16:00:00', '17:00:00', $s2, ['room' => "Other$tag"]);

    $sign = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'sc');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZSC$TAG$x", 'password' => 'secret123']);
        return $jar;
    };
    $a = $sign('a');

    // ---- today ---------------------------------------------------------------------------------------
    $p = http($a, 'student/classes.php');
    check('the Classes page opens', $p['code'] === 200, (string)$p['code']);
    check('the menu has Classes', str_contains($p['body'], 'classes.php') && str_contains($p['body'], '>Classes<'));
    check('the tabs: Today, Coming, Past, Cancelled, Week', str_contains($p['body'], '>Today') && str_contains($p['body'], '>Coming<') && str_contains($p['body'], '>Past<')
        && str_contains($p['body'], '>Cancelled<') && str_contains($p['body'], 'Week &amp; syllabus'));
    check('the class on now leads the page', str_contains($p['body'], 'cl-focus is-now') && str_contains($p['body'], 'On now'));
    check('with its teacher and room', str_contains($p['body'], "ZZ Sc Teacher $tag") && str_contains($p['body'], "Room R7$tag"));
    check('and the live link while it runs', str_contains($p['body'], 'Join live class') && str_contains($p['body'], 'https://example.org/live'));
    check('a class taught shows what was taught', str_contains($p['body'], 'Taught') && str_contains($p['body'], "Refraction $tag"));
    check('and their attendance in it', str_contains($p['body'], 'You: Present'));
    check('the tab counts the class still to come today', (bool)preg_match('/>Today <span class="s-tab-n"[^>]*>1</', $p['body']));
    check('no class of another day on Today', !str_contains($p['body'], "Tomorrow$tag") && !str_contains($p['body'], "Lenses $tag"));
    check('no class of another batch', !str_contains($p['body'], "Other$tag"));
    $f = http($a, 'student/classes.php?subject=' . $s2);
    check('the subject filter is offered', str_contains($p['body'], 'All subjects') && str_contains($p['body'], e((string)$names[$s2])));
    check('filtered to one subject', str_contains($f['body'], "Refraction $tag") && !str_contains($f['body'], "Room R7$tag"));

    // ---- coming, past, cancelled ------------------------------------------------------------------
    $c = http($a, 'student/classes.php?tab=coming');
    check('Coming lists tomorrow\'s class', $c['code'] === 200 && str_contains($c['body'], "Room Tomorrow$tag") && str_contains($c['body'], 'Tomorrow'));
    check('and not today\'s', !str_contains($c['body'], "Room R7$tag"));
    $pa = http($a, 'student/classes.php?tab=past&month=' . date('Y-m', strtotime($yesterday)));
    check('Past lists yesterday\'s class and what was taught', $pa['code'] === 200 && str_contains($pa['body'], "Lenses $tag"));
    check('and today\'s class once it has ended', str_contains($pa['body'], "Refraction $tag") || date('Y-m', strtotime($yesterday)) !== date('Y-m'));
    check('but not one still running', !str_contains($pa['body'], "Room R7$tag"));
    $ca = http($a, 'student/classes.php?tab=cancelled');
    check('Cancelled lists the class called off, with the word', str_contains($ca['body'], "Teacher unwell $tag") && str_contains($ca['body'], '>Cancelled<'));
    check('and only those', !str_contains($ca['body'], "Room Tomorrow$tag"));
    $wk = http($a, 'student/timetable.php');
    check('the week is a tab of the same bar', $wk['code'] === 200 && str_contains($wk['body'], 'cl-tabs') && str_contains($wk['body'], 'aria-current="page">Week'));

    // ---- the dashboard ---------------------------------------------------------------------------
    $h = http($a, 'student/home.php')['body'];
    check('the dashboard has Today\'s classes with All classes', str_contains($h, 'home-classes') && str_contains($h, 'All classes'));
    $pos = strpos($h, 'home-classes');
    check('above the other cards', $pos !== false && $pos < (int)strpos($h, 'class="col"'));
    check('drawn the same way as the page', str_contains($h, "Room R7$tag") && str_contains($h, 'On now'));

    // ---- 2.10.0: the menu by job, the tab bar, Quick access ----------------------------------------
    check('the menu groups pages by job', str_contains($h, '>Classes &amp; study<') && str_contains($h, '>Practice &amp; tests<') && str_contains($h, '>Account<'));
    check('the old group names are gone', !str_contains($h, '>Study tools<') && !str_contains($h, '>Learn<'));
    $bar = preg_match('#<nav class="s-tabbar".*?</nav>#s', $h, $tb) ? $tb[0] : '';
    check('a student with classes has Classes in the phone tab bar', str_contains($bar, 'classes.php') && substr_count($bar, '<a ') === 5);
    $qa = preg_match('#<nav class="quick o-quick".*?</nav>#s', $h, $qm) ? $qm[0] : '';
    check('Quick access opens Classes, with today\'s count', str_contains($qa, 'classes.php') && str_contains($qa, 'classes today'));
    check('and Practice beside it (2.10.1)', str_contains($qa, 'mode=practice') && str_contains($qa, 'Chapter-wise tests'));
    check('and Group tests while they are on', !Features::on('group_tests') || str_contains($qa, 'groups.php'));
    check('at most ten tiles', substr_count($qa, 'class="quick-tile"') <= 10);
    check('nothing waits, so no Still to do', !str_contains($h, 'aria-label="Still to do"'));
    $qpos = strpos($h, 'o-quick');
    check('Quick access sits above tests and results', $qpos !== false && $qpos < (int)strpos($h, 'class="col"'));
    set_setting('feature_homework', '1');
    settings_cache(true);
    $hw = Db::insert('homework', ['batch_id' => $b1, 'title' => "ZZ sheet $tag", 'due_at' => date('Y-m-d 21:00:00', strtotime('+1 day')), 'allow_late' => 0, 'is_active' => 1, 'created_by_id' => $staff]);
    $h2 = http($a, 'student/home.php')['body'];
    check('homework due: Still to do says so, with its link', str_contains($h2, 'aria-label="Still to do"') && str_contains($h2, '1 homework to hand in') && str_contains($h2, 'homework.php'));
    Db::run('DELETE FROM homework WHERE id = ?', [$hw]);

    // ---- a student with no class today ----------------------------------------------------------------
    $b = $sign('b');
    $hb = http($b, 'student/home.php')['body'];
    check('no class today: the dashboard names the next one', str_contains($hb, 'No class today. Next: Tomorrow'));
    check('Quick access says so on the Classes tile', str_contains($hb, 'Every class by date'));
    $pb = http($b, 'student/classes.php')['body'];
    check('and so does the page', str_contains($pb, 'No class today.') && str_contains($pb, 'Next class: Tomorrow'));
    check('another batch\'s classes are never shown', !str_contains($pb, "R7$tag") && !str_contains(http($b, 'student/classes.php?tab=coming')['body'], "Tomorrow$tag"));

    // ---- the switch -------------------------------------------------------------------------------------
    set_setting('feature_timetable', '0');
    settings_cache(true);
    check('timetable off: the page is gone', http($a, 'student/classes.php')['code'] === 404);
    check('and the dashboard card and menu item', !str_contains(http($a, 'student/home.php')['body'], 'home-classes'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'student_attendance'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM homework WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]); // classes go with it
    }
    foreach ($subjectsMade as $id) {
        Db::run('DELETE FROM subjects WHERE id = ?', [$id]);
    }
    if ($staff) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$staff]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$staff]);
    }
    Db::run("DELETE FROM staff_audit WHERE target LIKE ? OR detail LIKE ?", ["%$tag%", "%$tag%"]);
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    settings_cache(true);
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
