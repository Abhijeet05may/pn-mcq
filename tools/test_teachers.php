<?php
// Institute teachers (migration 043, Phase 1.1): a staff role the admin
// makes; teaching parts open and the bank shut until someone opens it;
// a teacher's own parts belong to no admin, the rest stay under the
// admins' ceiling; a teacher is put on batches for a subject; the
// teacher's own pages, profile and password; the staff limit; the
// address teacher/qbank/. Puts every row and setting back.
//
//     php tools/test_teachers.php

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
function http(string $jar, string $p, ?array $post = null, array $headers = []): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_HTTPHEADER => $headers]);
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
const PAGE = ['Accept: text/html', 'Sec-Fetch-Dest: document'];

check('migration 043 has run here', Batch::teachersReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$jars = [];
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience IN ('role:admin', 'role:editor', 'role:teacher')");
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'staff_max_teachers'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('staff_max_teachers', '');
$SU = ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test'];

try {
    Db::run("DELETE FROM staff_permissions WHERE audience IN ('role:admin', 'role:editor', 'role:teacher')");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't1' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_te_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ te $k", 'role' => $role]);
    }
    $A = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ te ad'];
    $T = ['id' => $staff['t1'], 'role' => ROLE_TEACHER, 'name' => 'ZZ te t1'];

    // ---- what a teacher may do -------------------------------------------------
    check('a teacher starts with their students, doubts, attempts and reports', StaffAccess::allows('teach.students', $T) && StaffAccess::allows('teach.doubts', $T)
        && StaffAccess::allows('teach.attempts', $T) && StaffAccess::allows('teach.reports', $T));
    check('but not putting students in batches (F5)', !StaffAccess::allows('teach.assign', $T));
    check('and not the question bank or notes', !StaffAccess::allows('bank.view', $T) && !StaffAccess::allows('notes.upload', $T));
    check('and never the admin side', !StaffAccess::allows('people.students', $T) && !StaffAccess::mayHold(ROLE_TEACHER, 'people.students'));
    check('an admin never holds a teacher\'s own parts', !StaffAccess::allows('teach.students', $A) && !StaffAccess::mayHold(ROLE_ADMIN, 'teach.doubts'));
    $r = StaffAccess::saveRole(ROLE_TEACHER, ['teach.assign' => true], $A);
    check('an admin opens "put students in batches" for teachers', $r['changed'] === 1 && StaffAccess::allows('teach.assign', $T));
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.students' => false], $A);
    check('locking their students locks the parts under it', !StaffAccess::allows('teach.assign', $T) && !StaffAccess::allows('teach.attempts', $T));
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.students' => true], $A);
    $r = StaffAccess::saveRole(ROLE_TEACHER, ['bank.view' => true], $A);
    check('an admin opens the question bank for teachers', $r['changed'] === 1 && StaffAccess::allows('bank.view', $T) && !StaffAccess::allows('bank.edit', $T));
    StaffAccess::saveRole(ROLE_ADMIN, ['bank.edit' => false], $SU);
    $r = StaffAccess::saveRole(ROLE_TEACHER, ['bank.edit' => true], $A);
    check('but cannot give teachers what admins lack', $r['changed'] === 0 && $r['refused'] !== []);
    StaffAccess::saveRole(ROLE_ADMIN, ['bank.view' => false], $SU);
    check('and what admins lose, teachers lose', !StaffAccess::allows('bank.view', $T));
    StaffAccess::saveRole(ROLE_ADMIN, ['bank.view' => true, 'bank.edit' => true], $SU);
    $r = StaffAccess::savePerson($staff['t1'], ['teach.assign' => false], date('Y-m-d', time() + 86400 * 3), $A);
    check('one teacher\'s own value, until a date', $r['changed'] === 1 && !StaffAccess::allows('teach.assign', $T));
    $r = StaffAccess::saveRole(ROLE_TEACHER, ['people.students' => true], $SU);
    check('even the super admin cannot give a teacher the admin side', $r['changed'] === 0 && $r['refused'] !== []);
    $line = Db::one("SELECT * FROM staff_audit WHERE action = 'access.role' AND target = 'All teachers' ORDER BY id DESC LIMIT 1");
    check('changes for teachers are in the staff audit', $line !== null);

    // ---- batches ---------------------------------------------------------------
    $b1 = Batch::save(['name' => "ZZ TB1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ TB2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    $subj = (int)Db::value('SELECT id FROM subjects ORDER BY id LIMIT 1');
    Batch::addTeacher($b1, $staff['t1'], $subj, $A);
    Batch::addTeacher($b1, $staff['t1'], 0, $A);
    Batch::addTeacher($b2, $staff['t1'], 0, $A);
    $mine = Batch::ofTeacher($staff['t1']);
    check('a teacher is put on batches, for a subject or every subject', count($mine) === 2 && str_contains((string)$mine[0]['subjects'] . (string)$mine[1]['subjects'], 'Every subject'));
    // An admin teaches only by their own press, or the super admin's (2.7.0, tools/test_admin_teaching.php).
    $threw = false;
    try {
        Batch::addTeacher($b1, $staff['ad'], 0, $T);
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    check('nobody else puts an admin on a batch', $threw);
    Batch::removeTeacher($b2, $staff['t1'], 0, $A);
    check('a teacher is taken off a batch', count(Batch::ofTeacher($staff['t1'])) === 1);
    check('putting on and taking off is in the staff audit', (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'batch.teacher' AND staff_id = ?", [$staff['ad']]) === 4);

    $_SESSION['staff'] = $T;
    check('a teacher\'s bank address is teacher/qbank/', url('qbank/questions.php') === BASE_URL . '/teacher/qbank/questions.php' && url('teacher/index.php') === BASE_URL . '/teacher/index.php');
    unset($_SESSION['staff']);

    // ---- over HTTP ---------------------------------------------------------------
    $sign = static function (string $user, string $pass) use (&$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'te');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => $user, 'password' => $pass]);
        return $jar;
    };
    $ad = $sign("zz_te_ad_$tag", $pw);

    $h = http($ad, 'admin/staff.php?new=1')['body'];
    check('the admin is offered the Teacher role', str_contains($h, 'name="role" value="teacher"') && !str_contains($h, 'name="role" value="admin"'));
    $r = http($ad, 'admin/staff.php', ['_csrf' => csrf($h), 'id' => 0, 'username' => "zz_te_t2_$tag", 'display_name' => 'ZZ te t2', 'email' => '',
        'phone' => '98765', 'about' => '', 'role' => 'teacher', 'is_active' => 1, 'password' => $pw]);
    check('a wrong mobile is refused', $r['code'] === 200 && str_contains($r['body'], '10 digits'));
    $r = http($ad, 'admin/staff.php', ['_csrf' => csrf($h), 'id' => 0, 'username' => "zz_te_t2_$tag", 'display_name' => 'ZZ te t2', 'email' => '',
        'phone' => '9876543210', 'about' => 'Physics, 8 years', 'role' => 'teacher', 'is_active' => 1, 'password' => $pw]);
    $t2 = Db::one('SELECT * FROM admin_users WHERE username = ?', ["zz_te_t2_$tag"]);
    if ($t2) {
        $staff['t2'] = (int)$t2['id'];
    }
    check('the admin makes a teacher, with mobile and a line about them', $r['code'] === 302 && $t2 && $t2['role'] === 'teacher' && $t2['phone'] === '9876543210' && $t2['about'] === 'Physics, 8 years');
    check('making a staff account is in the staff audit', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'staff.add' AND target = ?", ["zz_te_t2_$tag"]));
    $r = http($ad, 'admin/staff.php', ['_csrf' => csrf($h), 'id' => 0, 'username' => "zz_te_x_$tag", 'role' => 'admin', 'is_active' => 1, 'password' => $pw]);
    $x = Db::one('SELECT id, role FROM admin_users WHERE username = ?', ["zz_te_x_$tag"]);
    if ($x) {
        $staff['x'] = (int)$x['id'];
    }
    check('an admin still cannot make an admin', $x === null || $x['role'] !== 'admin');
    check('the list filters teachers', str_contains(http($ad, 'admin/staff.php?role=teacher')['body'], 'zz_te_t2_' . $tag));

    set_setting('staff_max_teachers', '2');
    $r = http($ad, 'admin/staff.php', ['_csrf' => csrf($h), 'id' => 0, 'username' => "zz_te_t3_$tag", 'role' => 'teacher', 'is_active' => 1, 'password' => $pw]);
    check('a full teacher limit refuses another', $r['code'] === 200 && str_contains($r['body'], 'active teacher') && !Db::value('SELECT 1 FROM admin_users WHERE username = ?', ["zz_te_t3_$tag"]));
    set_setting('staff_max_teachers', '');

    $p = http($ad, 'admin/batch_students.php?id=' . $b2);
    check('the batch page lists teachers to add', str_contains($p['body'], 'name="teacher_id"') && str_contains($p['body'], 'ZZ te t2'));
    http($ad, 'admin/batch_students.php', ['_csrf' => csrf($p['body']), 'action' => 'teacher_add', 'id' => $b2, 'teacher_id' => $staff['t2'], 'subject_id' => 0]);
    check('the admin puts a teacher on a batch from the page', count(Batch::ofTeacher($staff['t2'])) === 1);

    $p = http($ad, 'admin/control_access.php');
    check('Control access has a Teachers column', str_contains($p['body'], '>Teachers</th>') && str_contains($p['body'], 'name="v[teacher][teach.assign]"'));
    http($ad, 'admin/control_access.php', ['_csrf' => csrf($p['body']), 'action' => 'roles', 'v' => ['teacher' => ['teach.reports' => '0']]]);
    StaffAccess::reset();
    check('the admin saves the teachers\' column', StaffAccess::roleValue(ROLE_TEACHER, 'teach.reports') === 0);

    // The teacher, with the bank shut again as a teacher starts.
    StaffAccess::saveRole(ROLE_TEACHER, ['bank.view' => false], $SU);
    $te = $sign("zz_te_t2_$tag", $pw);
    $r = http($te, 'teacher/index.php', null, PAGE);
    check('the teacher lands on My batches with their batch', $r['code'] === 200 && str_contains($r['body'], "ZZ TB2 $tag") && str_contains($r['body'], 'Every subject'));
    check('their menu has their pages and no bank', str_contains($r['body'], '/teacher/profile.php') && !str_contains($r['body'], 'qbank/questions.php'));
    $r = http($te, 'admin/students.php', null, PAGE);
    check('the admin side is closed to a teacher', $r['code'] === 302 && str_contains($r['loc'], 'teacher/index.php'));
    StaffAccess::saveRole(ROLE_TEACHER, ['bank.view' => false], $SU);
    check('the locked bank answers 403', http($te, 'teacher/qbank/questions.php', null, PAGE)['code'] === 403);
    StaffAccess::saveRole(ROLE_TEACHER, ['bank.view' => true], $SU);
    $r = http($te, 'qbank/questions.php', null, PAGE);
    check('opened, the bank is at teacher/qbank/', $r['code'] === 302 && str_contains($r['loc'], 'teacher/qbank/questions.php'));
    check('and opens there', http($te, 'teacher/qbank/questions.php', null, PAGE)['code'] === 200);

    $p = http($te, 'teacher/profile.php');
    check('the profile opens with their details', $p['code'] === 200 && str_contains($p['body'], 'value="Physics, 8 years"'));
    $r = http($te, 'teacher/profile.php', ['_csrf' => csrf($p['body']), 'action' => 'details', 'display_name' => 'ZZ Teacher Two', 'phone' => '12345', 'about' => 'Chemistry']);
    check('a wrong mobile is refused on the profile', $r['code'] === 200 && str_contains($r['body'], 'digits'));
    http($te, 'teacher/profile.php', ['_csrf' => csrf($p['body']), 'action' => 'details', 'display_name' => 'ZZ Teacher Two', 'phone' => '9123456780', 'about' => 'Chemistry']);
    $t2 = Db::one('SELECT * FROM admin_users WHERE id = ?', [$staff['t2']]);
    check('the teacher saves their own details', $t2['display_name'] === 'ZZ Teacher Two' && $t2['phone'] === '9123456780' && $t2['about'] === 'Chemistry');
    $r = http($te, 'teacher/profile.php', ['_csrf' => csrf($p['body']), 'action' => 'password', 'current_password' => 'wrong', 'new_password' => 'newpass99', 'confirm_password' => 'newpass99']);
    check('a wrong current password is refused', str_contains($r['body'], 'current password is not right'));
    http($te, 'teacher/profile.php', ['_csrf' => csrf($p['body']), 'action' => 'password', 'current_password' => $pw, 'new_password' => 'newpass99', 'confirm_password' => 'newpass99']);
    check('the teacher changes their password', password_verify('newpass99', (string)Db::value('SELECT password_hash FROM admin_users WHERE id = ?', [$staff['t2']])));
    $again = $sign("zz_te_t2_$tag", 'newpass99');
    check('and signs in with it', http($again, 'teacher/index.php', null, PAGE)['code'] === 200);
    check('the teacher is in the staff sign-in history', (bool)Db::value("SELECT 1 FROM staff_logins WHERE admin_user_id = ? AND result = 'ok'", [$staff['t2']]));
    check('an admin on no batch cannot open the teacher pages', http($ad, 'teacher/index.php', null, PAGE)['code'] === 302);
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience IN ('role:admin', 'role:editor', 'role:teacher')");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'test'");
    Db::run('DELETE FROM login_attempts WHERE username LIKE ?', ["zz_te_%_$tag"]);
    Db::run('DELETE FROM admin_users WHERE username LIKE ?', ["zz_te_%_$tag"]);
    foreach ($batches as $b) {
        Db::run('DELETE FROM batches WHERE id = ?', [$b]);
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
