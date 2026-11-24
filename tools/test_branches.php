<?php
// Branches (lib/Branch.php, migration 045, decision F23): off by default
// and invisible; the super admin keeps the list and switches it on; an
// admin kept to some branches sees only those branches' students, batches,
// papers and doubts, and the admin pages that cannot tell branches apart
// are locked for them unless opened for that admin; the staff page sets
// branches within the admin's own; switching off lifts every limit. Puts
// every row and setting back.
//
//     php tools/test_branches.php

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
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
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
$throws = static function (callable $f, string $needle): bool {
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return str_contains($e->getMessage(), $needle);
    }
    return false;
};

check('migration 045 has run here', Branch::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$branches = [];
$batches = [];
$students = [];
$attempts = [];
$doubts = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'branches_enabled', 'feature_doubts'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('branches_enabled', '0');
set_setting('feature_doubts', '1');

try {
    // ---- off by default, the list itself -------------------------------------------
    check('branches are off until switched on', !Branch::on() && Branch::scope(['id' => 1, 'role' => ROLE_ADMIN]) === null);
    check('a latitude needs its longitude', $throws(fn() => Branch::save(['name' => "ZZ Bad $tag", 'latitude' => '28.6']), 'both'));
    check('the radius has bounds', $throws(fn() => Branch::save(['name' => "ZZ Bad $tag", 'radius_m' => 5]), 'radius'));
    check('a wrong phone is refused', $throws(fn() => Branch::save(['name' => "ZZ Bad $tag", 'phone' => '123']), 'digits'));
    $d = Branch::distanceM(28.6304, 77.2777, 28.6404, 77.2777);
    check('distance between two points is right', $d > 1100 && $d < 1125, (string)round($d));

    foreach (['ad' => ROLE_ADMIN, 'lim' => ROLE_ADMIN, 'su' => ROLE_SUPER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_br_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ br $k", 'role' => $role]);
    }
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $page = $k === 'su' ? 'super/login.php' : 'login.php';
        $jar = (string)tempnam(sys_get_temp_dir(), 'br');
        $jars[] = $jar;
        $h = http($jar, $page)['body'];
        http($jar, $page, ['_csrf' => csrf($h), 'username' => "zz_br_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $su = $sign('su');
    $r = http($su, 'superadmin/branches.php');
    check('the super admin opens Branches', $r['code'] === 200 && str_contains($r['body'], 'Branches are off'));
    http($su, 'super/branches.php', ['_csrf' => csrf($r['body']), 'action' => 'save', 'id' => 0, 'name' => "ZZ North $tag", 'code' => 'zn', 'city' => 'Delhi',
        'latitude' => '28.6304', 'longitude' => '77.2777', 'radius_m' => '150', 'is_active' => '1']);
    $b1 = (int)Db::value('SELECT id FROM branches WHERE name = ?', ["ZZ North $tag"]);
    $branches[] = $b1;
    check('a branch is added with its location', $b1 > 0 && Db::value('SELECT code FROM branches WHERE id = ?', [$b1]) === 'ZN' && (int)Db::value('SELECT radius_m FROM branches WHERE id = ?', [$b1]) === 150);
    $b2 = Branch::save(['name' => "ZZ South $tag", 'is_active' => 1]);
    $branches[] = $b2;
    $r = http($su, 'superadmin/branches.php');
    http($su, 'super/branches.php', ['_csrf' => csrf($r['body']), 'action' => 'switch', 'on' => '1']);
    settings_cache(true);
    check('the super admin switches branches on', get_setting('branches_enabled') === '1' && Branch::on());
    check('an admin cannot open Branches', http($sign('ad'), 'super/branches.php')['code'] === 302);

    // Data in two branches.
    $bat1 = Batch::save(['name' => "ZZ Bn1 $tag", 'is_active' => 1, 'branch_id' => $b1]);
    $bat2 = Batch::save(['name' => "ZZ Bn2 $tag", 'is_active' => 1, 'branch_id' => $b2]);
    array_push($batches, $bat1, $bat2);
    check('a batch keeps its branch', (int)Db::value('SELECT branch_id FROM batches WHERE id = ?', [$bat1]) === $b1);
    $s1 = Student::save(0, ['roll_no' => "ZZBR{$TAG}1", 'name' => 'ZZ North Kid', 'batch_id' => $bat1, 'branch_id' => $b1, 'is_active' => 1], 'secret123');
    $s2 = Student::save(0, ['roll_no' => "ZZBR{$TAG}2", 'name' => 'ZZ South Kid', 'batch_id' => $bat2, 'branch_id' => $b2, 'is_active' => 1], 'secret123');
    array_push($students, $s1, $s2);
    check('a student keeps their branch', (int)Db::value('SELECT branch_id FROM students WHERE id = ?', [$s2]) === $b2);
    $q = (int)Db::value('SELECT id FROM questions ORDER BY id LIMIT 1');
    foreach ([$s1, $s2] as $sid) {
        $attempts[$sid] = Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => $sid === $s1 ? 'ZZ North Kid' : 'ZZ South Kid', 'mode' => 'practice',
            'status' => 'submitted', 'started_at' => date('Y-m-d H:i:s'), 'submitted_at' => date('Y-m-d H:i:s'), 'score' => 4, 'max_score' => 4]);
        $doubts[$sid] = Db::insert('doubts', ['student_id' => $sid, 'question_id' => $q, 'body' => "ZZ doubt from $sid $tag"]);
    }

    // ---- an admin kept to one branch ---------------------------------------------------
    Branch::setStaff($staff['lim'], [$b1]);
    $lim = $sign('lim');
    $r = http($lim, 'admin/students.php?q=' . urlencode("ZZBR$TAG"));
    check('they list only their branch\'s students', str_contains($r['body'], 'ZZ North Kid') && !str_contains($r['body'], 'ZZ South Kid'));
    check('another branch\'s student does not open', http($lim, 'admin/student_edit.php?id=' . $s2)['code'] === 302);
    check('nor in the eye window', http($lim, 'admin/student_view.php?part=1&id=' . $s2)['code'] === 404);
    $r = http($lim, 'admin/batches.php');
    check('they see only their branch\'s batches', str_contains($r['body'], "ZZ Bn1 $tag") && !str_contains($r['body'], "ZZ Bn2 $tag"));
    check('another branch\'s batch does not open', http($lim, 'admin/batch_students.php?id=' . $bat2)['code'] === 302);
    $r = http($lim, 'admin/attempts.php?q=ZZ');
    check('papers: their branch only', str_contains($r['body'], 'ZZ North Kid') && !str_contains($r['body'], 'ZZ South Kid'));
    check('another branch\'s paper does not open', http($lim, 'admin/attempt_view.php?id=' . $attempts[$s2])['code'] === 302);
    $r = http($lim, 'admin/doubts.php?status=open');
    check('doubts: their branch only', str_contains($r['body'], "ZZ doubt from $s1 $tag") && !str_contains($r['body'], "ZZ doubt from $s2 $tag"));
    check('whole-institute parts are locked', http($lim, 'admin/users.php')['code'] === 403 && http($lim, 'admin/guests.php')['code'] === 403
        && http($lim, 'admin/settings.php')['code'] === 403);

    // Reports, notices and staff group tests now tell branches apart (1.59.0).
    $csv = http($lim, 'admin/reports.php?export=attempts&from=' . date('Y-m-d', strtotime('-2 day')) . '&to=' . date('Y-m-d'))['body'];
    check('reports: their branch\'s papers only', str_contains($csv, 'ZZ North Kid') && !str_contains($csv, 'ZZ South Kid'));
    check('another branch\'s paper report does not open', http($lim, 'admin/reports.php?id=' . $attempts[$s2])['code'] === 302);
    $mockId = Db::insert('exam_patterns', ['name' => "ZZ br mock $tag", 'code' => "zz_br_$tag", 'mode' => 'mock', 'is_active' => 0, 'category' => 'IIT-JEE Mains']);
    foreach ([$s1, $s2] as $sid) {
        $attempts[] = Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => 'ZZ', 'mode' => 'mock', 'pattern_id' => $mockId, 'status' => 'submitted',
            'started_at' => date('Y-m-d H:i:s'), 'submitted_at' => date('Y-m-d H:i:s'), 'score' => 4, 'max_score' => 4]);
    }
    $bs = http($lim, 'admin/batch_sheet.php?test=' . $mockId);
    check('the result sheet: their batches and students only', $bs['code'] === 200 && str_contains($bs['body'], "ZZ Bn1 $tag") && !str_contains($bs['body'], "ZZ Bn2 $tag")
        && str_contains($bs['body'], 'ZZ North Kid') && !str_contains($bs['body'], 'ZZ South Kid'));
    Db::run('DELETE FROM exam_patterns WHERE id = ?', [$mockId]);
    $np = http($lim, 'admin/announcements.php');
    check('notices: no "every student" for them', $np['code'] === 200 && !str_contains($np['body'], 'Every signed-in student'));
    http($lim, 'admin/announcements.php', ['_csrf' => csrf($np['body']), 'action' => 'save', 'title' => "ZZ to all $tag", 'batch_id' => '']);
    http($lim, 'admin/announcements.php', ['_csrf' => csrf($np['body']), 'action' => 'save', 'title' => "ZZ to south $tag", 'batch_id' => $bat2]);
    http($lim, 'admin/announcements.php', ['_csrf' => csrf($np['body']), 'action' => 'save', 'title' => "ZZ to north $tag", 'batch_id' => $bat1]);
    check('a notice goes only to their own batch', !Db::value('SELECT 1 FROM announcements WHERE title IN (?, ?)', ["ZZ to all $tag", "ZZ to south $tag"])
        && (int)Db::value('SELECT batch_id FROM announcements WHERE title = ?', ["ZZ to north $tag"]) === $bat1);
    $southNote = Db::insert('announcements', ['title' => "ZZ south note $tag", 'batch_id' => $bat2]);
    $np = http($lim, 'admin/announcements.php')['body'];
    check('another branch\'s notice is not listed', str_contains($np, "ZZ to north $tag") && !str_contains($np, "ZZ south note $tag"));
    http($lim, 'admin/announcements.php', ['_csrf' => csrf($np), 'action' => 'delete', 'id' => $southNote]);
    check('nor deleted by them', (bool)Db::value('SELECT 1 FROM announcements WHERE id = ?', [$southNote]));
    $gt = static fn(int $by): int => Db::insert('group_tests', ['code' => strtoupper(substr(bin2hex(random_bytes(6)), 0, 10)), 'title' => "ZZ gt $by $tag", 'made_by' => 'staff', 'staff_id' => $by,
        'category' => 'IIT-JEE Mains', 'pattern_id' => 0, 'question_count' => 10, 'starts_at' => date('Y-m-d H:i:s', time() + 86400), 'duration_min' => 30,
        'ends_at' => date('Y-m-d H:i:s', time() + 86400 + 1800), 'status' => 'draft']);
    $gtOther = $gt($staff['ad']);
    $gtMine = $gt($staff['lim']);
    $gl = http($lim, 'admin/group_tests.php')['body'];
    check('group tests: only the ones they made', str_contains($gl, "ZZ gt {$staff['lim']} $tag") && !str_contains($gl, "ZZ gt {$staff['ad']} $tag"));
    check('another admin\'s group test does not open', http($lim, 'admin/group_test.php?id=' . $gtOther)['code'] === 302);
    $gp = http($lim, 'admin/group_test.php?id=' . $gtMine . '&q=' . urlencode('ZZ'));
    check('they invite only their own students', $gp['code'] === 200 && str_contains($gp['body'], 'ZZ North Kid') && !str_contains($gp['body'], 'ZZ South Kid'));
    http($lim, 'admin/group_test.php', ['_csrf' => csrf($gp['body']), 'id' => $gtMine, 'action' => 'invite', 'shown' => [$s1, $s2], 'students' => [$s1, $s2]]);
    check('a student of another branch cannot be invited by sending the id', array_map('intval', array_column(Db::all('SELECT student_id FROM group_test_members WHERE group_test_id = ?', [$gtMine]), 'student_id')) === [$s1]);
    Db::run('DELETE FROM group_test_members WHERE group_test_id IN (?, ?)', [$gtOther, $gtMine]);
    Db::run('DELETE FROM group_tests WHERE id IN (?, ?)', [$gtOther, $gtMine]);
    Db::run('DELETE FROM announcements WHERE title LIKE ?', ["ZZ % $tag"]);
    StaffAccess::savePerson($staff['lim'], ['people.users' => true], null, ['id' => $staff['su'], 'role' => ROLE_SUPER, 'name' => 'ZZ br su']);
    check('the super admin can open one for that admin', http($lim, 'admin/users.php')['code'] === 200);
    $p = http($lim, 'admin/student_edit.php');
    check('a new student is offered only their branch', str_contains($p['body'], "ZZ North $tag") && !str_contains($p['body'], "ZZ South $tag"));
    $r = http($lim, 'admin/student_edit.php', ['_csrf' => csrf($p['body']), 'roll_no' => "ZZBR{$TAG}3", 'name' => 'ZZ Sneaky', 'phone' => '', 'email' => '',
        'branch_id' => $b2, 'account_type' => 'student', 'is_active' => '1', 'password_choice' => 'generate']);
    check('and cannot put one in another branch', !Db::value('SELECT 1 FROM students WHERE roll_no = ?', ["ZZBR{$TAG}3"]));
    $h = http($lim, 'admin/staff.php?new=1')['body'];
    $r = http($lim, 'admin/staff.php', ['_csrf' => csrf($h), 'id' => 0, 'username' => "zz_br_t_$tag", 'role' => 'teacher', 'is_active' => 1, 'password' => $pw]);
    check('a teacher they make needs one of their branches', $r['code'] === 200 && str_contains($r['body'], 'at least one of your branches'));
    http($lim, 'admin/staff.php', ['_csrf' => csrf($h), 'id' => 0, 'username' => "zz_br_t_$tag", 'role' => 'teacher', 'is_active' => 1, 'password' => $pw, 'branch_ids' => [$b1, $b2]]);
    $t = (int)Db::value('SELECT id FROM admin_users WHERE username = ?', ["zz_br_t_$tag"]);
    if ($t) {
        $staff['t'] = $t;
    }
    check('and gets only the ones they may give', $t > 0 && Branch::ofStaff($t) === [$b1]);

    // ---- an admin with every branch, and switching off ------------------------------
    $ad = $sign('ad');
    $r = http($ad, 'admin/students.php?q=' . urlencode("ZZBR$TAG"));
    check('an admin with no branch ticked sees every branch', str_contains($r['body'], 'ZZ North Kid') && str_contains($r['body'], 'ZZ South Kid') && str_contains($r['body'], 'name="branch"'));
    $r = http($ad, 'admin/students.php?q=' . urlencode("ZZBR$TAG") . '&branch=' . $b2);
    check('and can filter by branch', !str_contains($r['body'], 'ZZ North Kid') && str_contains($r['body'], 'ZZ South Kid'));
    $r = http($su, 'superadmin/branches.php');
    check('a branch in use cannot be deleted', str_contains(http($su, 'super/branches.php', ['_csrf' => csrf($r['body']), 'action' => 'delete', 'id' => $b1])['body'], 'cannot be deleted'));
    set_setting('branches_enabled', '0');
    $r = http($lim, 'admin/students.php?q=' . urlencode("ZZBR$TAG"));
    check('switched off, every limit lifts', str_contains($r['body'], 'ZZ South Kid') && http($lim, 'admin/settings.php')['code'] === 200);
    check('and nothing says "branch"', !str_contains(http($ad, 'admin/batches.php')['body'], 'name="branch_id"') && !str_contains($r['body'], 'name="branch"'));
} finally {
    foreach ($doubts as $id) {
        Db::run('DELETE FROM doubts WHERE id = ?', [$id]);
    }
    foreach ($attempts as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM students WHERE roll_no LIKE ?', ["ZZBR{$TAG}%"]);
    foreach ($batches as $id) {
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username LIKE ?', ["zz_br_%_$tag"]);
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
