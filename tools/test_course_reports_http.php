<?php
// Reports by course: the attempts list and the reports overview filter by
// the course a paper was sat for, the overview's "By course" table counts
// each course's papers and plan holders, the CSV names the course, and
// the users list finds users whose plan is for a course. Makes its own
// courses, papers, users and plans and removes them.
//
//     php tools/test_course_reports_http.php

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
function http(string $jar, string $p, ?array $post = null): string
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    return (string)curl_exec($c);
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function clean(string $h): bool
{
    return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>/', $h);
}

$tag = bin2hex(random_bytes(3));
$pw = 'Zz#' . bin2hex(random_bytes(4));
Db::insert('admin_users', ['username' => 'zz_cr_admin', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'admin']);
$courses = $plans = $users = [];
try {
    $courses[] = $a = Course::save(['name' => 'ZZ Report Course A', 'short_name' => 'ZZ RA', 'is_active' => 1]);
    $courses[] = $b = Course::save(['name' => 'ZZ Report Course B', 'short_name' => 'ZZ RB', 'is_active' => 1]);
    $now = date('Y-m-d H:i:s');
    foreach ([['ZZ Reporter One', 'ZZ Report Course A', 8], ['ZZ Reporter Two', 'ZZ Report Course A', 4], ['ZZ Reporter Three', 'ZZ Report Course B', 6]] as [$n, $cat, $score]) {
        Db::insert('quiz_attempts', ['student_name' => $n, 'status' => 'submitted', 'category' => $cat, 'mode' => 'practice',
            'started_at' => $now, 'submitted_at' => $now, 'score' => $score, 'max_score' => 10, 'total_questions' => 5]);
    }
    $users[] = $ua = Student::createSelf('ZZ Plan Holder A', "zz.cra.$tag@example.com", null, 'secret12');
    $users[] = $ub = Student::createSelf('ZZ Plan Holder B', "zz.crb.$tag@example.com", null, 'secret12');
    $plans[] = $pa = Plans::save(0, ['name' => 'ZZ Report plan A', 'price' => '99', 'days' => 7, 'is_active' => 0, 'courses_sent' => '1', 'course_ids' => [$a]], 'test');
    $plans[] = $pb = Plans::save(0, ['name' => 'ZZ Report plan B', 'price' => '99', 'days' => 7, 'is_active' => 0, 'courses_sent' => '1', 'course_ids' => [$b]], 'test');
    Plans::grant($ua, $pa, 'staff', 0, null, 'test', 'test');
    Plans::grant($ub, $pb, 'staff', 0, null, 'test', 'test');
    check('plan holders are counted by course', Plans::holders('ZZ Report Course A') >= 1 && Plans::holders('ZZ Report Course B') >= 1
        && Plans::holders('ZZ Report Course A') === Plans::holders('ZZ Report Course B'));

    $jar = (string)tempnam(sys_get_temp_dir(), 'c');
    $h = http($jar, 'login.php');
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_cr_admin', 'password' => $pw]);

    $att = http($jar, 'admin/attempts.php?course=' . rawurlencode('ZZ Report Course A'));
    check('the attempts list filters by course', str_contains($att, 'ZZ Reporter One') && str_contains($att, 'ZZ Reporter Two') && !str_contains($att, 'ZZ Reporter Three') && clean($att));
    check('and offers the course filter', str_contains($att, 'name="course"'));
    $all = http($jar, 'admin/attempts.php?course=' . rawurlencode('No such course'));
    check('an unknown course is ignored', str_contains($all, 'ZZ Reporter Three'));

    $day = date('Y-m-d');
    $rep = http($jar, 'admin/reports.php?from=' . $day . '&to=' . $day);
    check('the overview has a By course table', str_contains($rep, 'By course') && str_contains($rep, 'ZZ Report Course A') && clean($rep));
    preg_match('#<td>ZZ Report Course A</td>\s*<td class="num">(\d+)</td>\s*<td class="num">(\d+)</td>\s*<td class="num">([\d.]+)%</td>#', $rep, $m);
    check('it counts that course\'s papers, students and average', ($m[1] ?? '') === '2' && ($m[2] ?? '') === '2' && ($m[3] ?? '') === '60.0', json_encode($m));
    $only = http($jar, 'admin/reports.php?from=' . $day . '&to=' . $day . '&course=' . rawurlencode('ZZ Report Course B'));
    check('filtered to one course, only it is shown', str_contains($only, 'ZZ Report Course B') && !str_contains($only, '<td>ZZ Report Course A</td>'));
    $csv = http($jar, 'admin/reports.php?from=' . $day . '&to=' . $day . '&course=' . rawurlencode('ZZ Report Course A') . '&export=attempts');
    check('the CSV names the course, for that course only', str_contains($csv, 'Course') && str_contains($csv, 'ZZ Reporter One') && str_contains($csv, 'ZZ Report Course A') && !str_contains($csv, 'ZZ Reporter Three'));

    $ul = http($jar, 'admin/users.php?course=' . rawurlencode('ZZ Report Course A'));
    check('users whose plan is for a course', str_contains($ul, 'ZZ Plan Holder A') && !str_contains($ul, 'ZZ Plan Holder B') && clean($ul));
    check('the users list says which courses a plan is for', str_contains($ul, 'For ZZ RA'));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    Db::run("DELETE FROM quiz_attempts WHERE student_name IN ('ZZ Reporter One', 'ZZ Reporter Two', 'ZZ Reporter Three')");
    foreach ($users as $id) {
        Db::run('DELETE FROM plan_purchases WHERE student_id = ?', [$id]);
        foreach (['student_sessions', 'student_logins', 'consents'] as $t) {
            Db::run("DELETE FROM $t WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($plans as $id) {
        Db::run('DELETE FROM feature_access WHERE audience = ?', ["plan:$id"]);
        Db::run('DELETE FROM plans WHERE id = ?', [$id]);
    }
    foreach ($courses as $id) {
        Db::run('DELETE FROM courses WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM admin_users WHERE username = 'zz_cr_admin'");
    Db::run("DELETE FROM login_attempts WHERE username = 'zz_cr_admin'");
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
