<?php
// admin/courses.php over HTTP (super/courses.php until 1.13.0, which now
// forwards): the admin and the super admin open it, and the super admin
// can lock it for admins (Control access); a course is
// added with its subjects, shows in the question bank's tabs and pickers,
// is renamed with its chapter following, refuses a clashing name, cannot
// be deleted while in use, and is deleted once unused. Removes its rows.
//
//     php tools/test_courses_http.php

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
function http(string $jar, string $p, ?array $post = null): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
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
function clean(string $h): bool
{
    return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>/', $h);
}
function course(string $name): ?array
{
    return Db::one('SELECT * FROM courses WHERE name = ?', [$name]);
}

$pw = 'Zz#' . bin2hex(random_bytes(4));
Db::insert('admin_users', ['username' => 'zz_co_super', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'superadmin']);
Db::insert('admin_users', ['username' => 'zz_co_admin', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'admin']);
$chapterId = 0;

try {
    $su = tempnam(sys_get_temp_dir(), 's');
    $h = http($su, 'super/login.php')['body'];
    http($su, 'super/login.php', ['_csrf' => csrf($h), 'username' => 'zz_co_super', 'password' => $pw]);
    $p = http($su, 'admin/courses.php');
    check('super admin opens Courses', $p['code'] === 200 && str_contains($p['body'], 'Add a course') && clean($p['body']));
    check('the four exams are listed', substr_count($p['body'], 'class="course-chip"') >= 4 && str_contains($p['body'], 'IIT-JEE Advanced'));
    check('the menu has Courses', str_contains($p['body'], 'admin/courses.php'));
    $t = csrf($p['body']);

    $physics = Subject::DEFAULT_ID;
    $r = http($su, 'admin/courses.php', ['_csrf' => $t, 'action' => 'save', 'id' => 0, 'name' => 'ZZ SSC CGL', 'short_name' => 'SSC CGL', 'badge' => '',
        'colour' => 'rose', 'group_label' => 'Govt exams', 'description' => 'Combined Graduate Level', 'sort_order' => 60, 'is_active' => 1, 'subject_ids' => [$physics]]);
    $c = course('ZZ SSC CGL');
    check('a course is added', $r['code'] === 302 && $c && $c['colour'] === 'rose' && $c['group_label'] === 'Govt exams' && $c['badge'] === 'ZC');
    check('with its subject', $c && count(Course::subjects((int)$c['id'])) === 1);
    $list = http($su, 'admin/courses.php')['body'];
    check('it is listed with its badge colour', str_contains($list, 'var(--s-x-rose-soft)') && str_contains($list, 'ZZ SSC CGL'));

    $r = http($su, 'admin/courses.php', ['_csrf' => $t, 'action' => 'save', 'id' => 0, 'name' => 'zz ssc cgl', 'is_active' => 1]);
    check('a clashing name is refused on the page', str_contains($r['body'], 'already a course') && clean($r['body']));

    $q = http($su, 'qbank/chapters.php?category=' . urlencode('ZZ SSC CGL'));
    check('the question bank shows it as a tab and in the picker', $q['code'] === 200 && substr_count($q['body'], 'ZZ SSC CGL') >= 2 && clean($q['body']));

    $chapterId = Db::insert('chapters', ['name' => 'ZZ Reasoning', 'category' => 'ZZ SSC CGL', 'subject_id' => $physics]);
    $p = http($su, 'admin/courses.php?edit=' . (int)$c['id']);
    check('editing says where it is used', str_contains($p['body'], 'Used in 1 places') || str_contains($p['body'], 'Used in 1 place'));
    $r = http($su, 'admin/courses.php', ['_csrf' => $t, 'action' => 'delete', 'id' => (int)$c['id']]);
    check('in use, it cannot be deleted', str_contains($r['body'], 'cannot be deleted') && course('ZZ SSC CGL'));

    $r = http($su, 'admin/courses.php?edit=' . (int)$c['id'], ['_csrf' => $t, 'action' => 'save', 'id' => (int)$c['id'], 'name' => 'ZZ SSC CGL 2027',
        'short_name' => 'SSC CGL', 'badge' => 'CGL', 'colour' => 'gold', 'group_label' => 'Govt exams', 'sort_order' => 60, 'is_active' => 0, 'subject_ids' => []]);
    check('renamed and switched off', $r['code'] === 302 && course('ZZ SSC CGL 2027') && !course('ZZ SSC CGL') && (int)course('ZZ SSC CGL 2027')['is_active'] === 0);
    check('the chapter follows the new name', Db::value('SELECT category FROM chapters WHERE id = ?', [$chapterId]) === 'ZZ SSC CGL 2027');
    check('staff pickers mark it off', str_contains(http($su, 'admin/courses.php')['body'], 'Switched off'));

    Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    $chapterId = 0;
    $r = http($su, 'admin/courses.php', ['_csrf' => $t, 'action' => 'delete', 'id' => (int)$c['id']]);
    check('unused, it is deleted', $r['code'] === 302 && !course('ZZ SSC CGL 2027'));

    $ad = tempnam(sys_get_temp_dir(), 'a');
    $h = http($ad, 'login.php')['body'];
    http($ad, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_co_admin', 'password' => $pw]);
    // Since 1.13.0 the admin runs courses (decision F20); the super admin may lock it.
    $r = http($su, 'super/courses.php');
    check('the old address goes to the new page', $r['code'] === 301 && str_contains($r['loc'], 'admin/courses.php'));
    $r = http($ad, 'admin/courses.php');
    check('an admin opens Courses', $r['code'] === 200 && str_contains($r['body'], 'Add a course'));
    $savedRole = Db::one("SELECT * FROM staff_permissions WHERE audience = 'role:admin' AND perm_key = 'academic.courses'");
    StaffAccess::saveRole(ROLE_ADMIN, ['academic.courses' => false], ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    $r = http($ad, 'admin/courses.php');
    check('locked by the super admin, an admin cannot open Courses', $r['code'] === 403);
    $r = http($ad, 'admin/courses.php', ['_csrf' => 'x', 'action' => 'save', 'id' => 0, 'name' => 'ZZ Hack', 'is_active' => 1]);
    check('nor add one by posting', !course('ZZ Hack'));
    check('nor open Subjects', http($ad, 'admin/subjects.php')['code'] === 403);
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:admin' AND perm_key = 'academic.courses'");
    if ($savedRole) {
        Db::insert('staff_permissions', $savedRole);
    }
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'test' AND action = 'access.role'");
} finally {
    if ($chapterId) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    }
    Db::run("DELETE FROM courses WHERE name LIKE 'ZZ %'");
    Db::run("DELETE FROM admin_users WHERE username LIKE 'zz_co_%'");
    Db::run("DELETE FROM login_attempts WHERE username LIKE 'zz_co_%'");
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
