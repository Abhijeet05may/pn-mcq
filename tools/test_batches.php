<?php
// Batches as classes (lib/Batch.php, migration 042): a batch's course,
// session and dates are checked; the migration copies each student's
// batch in, safely twice; a student may be in several batches and the
// main one (students.batch_id) always points at one of them; a test set
// for any of their batches lets them in and is listed once; the result
// sheet, the group test picker and the students list count every batch;
// renaming a course renames the batch's; deleting a batch or erasing an
// account leaves nothing hanging. Over HTTP: the Batches page, its
// Students page (tick, roll numbers, take out), the student's Edit page,
// and a lock under Control access. Removes every row it made.
//
//     php tools/test_batches.php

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
$throws = static function (callable $f, string $needle): bool {
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return str_contains($e->getMessage(), $needle);
    }
    return false;
};

check('migration 042 has run here', Batch::ready());

$tag = strtoupper(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$batches = [];
$students = [];
$patterns = [];
$staff = [];
$course = Course::first();
$savedSettings = ['staff_2step' => get_setting('staff_2step')];
set_setting('staff_2step', '0');
$savedRole = Db::one("SELECT * FROM staff_permissions WHERE audience = 'role:admin' AND perm_key = 'people.batches'");

try {
    // ---- a batch and its fields ------------------------------------------------
    $b1 = Batch::save(['name' => "ZZ B1 $tag", 'category' => $course, 'session_label' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'description' => 'Morning', 'is_active' => 1]);
    $batches[] = $b1;
    $row = Batch::find($b1);
    check('a batch keeps its course, session, dates and note', $row['category'] === $course && $row['session_label'] === '2026-27' && $row['starts_on'] === '2026-04-01' && $row['description'] === 'Morning');
    check('a batch cannot end before it starts', $throws(fn() => Batch::save(['name' => "ZZ Bad $tag", 'starts_on' => '2027-01-02', 'ends_on' => '2027-01-01']), 'end before'));
    check('a date must be a real date', $throws(fn() => Batch::save(['name' => "ZZ Bad $tag", 'starts_on' => '2027-02-30']), 'does not look right'));
    check('a course must be one of ours', $throws(fn() => Batch::save(['name' => "ZZ Bad $tag", 'category' => 'No such course']), 'Choose a course'));
    check('two batches cannot share a name', $throws(fn() => Batch::save(['name' => "ZZ B1 $tag"]), 'already a batch'));
    $b2 = Batch::save(['name' => "ZZ B2 $tag", 'is_active' => 1]);
    $b3 = Batch::save(['name' => "ZZ B3 $tag", 'is_active' => 1]);
    array_push($batches, $b2, $b3);

    // ---- the migration's copy --------------------------------------------------
    $old = Db::insert('students', ['roll_no' => "ZZB$tag" . 'O', 'name' => 'ZZ Old', 'password_hash' => 'x', 'batch_id' => $b1, 'signup_source' => 'staff']);
    $students[] = $old;
    $copy = '';
    foreach (Migrator::split((string)file_get_contents(APP_ROOT . '/migrations/042_batches.sql')) as $stmt) {
        if (str_contains($stmt, 'INSERT IGNORE INTO student_batches')) {
            $copy = $stmt;
        }
    }
    Db::pdo()->exec($copy);
    check('the migration copies a student\'s batch in', Batch::idsOf($old) === [$b1]);
    Db::run('UPDATE student_batches SET left_at = NOW() WHERE student_id = ?', [$old]);
    Db::pdo()->exec($copy);
    check('run again, it adds nothing and keeps a "left"', (int)Db::value('SELECT COUNT(*) FROM student_batches WHERE student_id = ? AND left_at IS NULL', [$old]) === 0
        && (int)Db::value('SELECT COUNT(*) FROM student_batches WHERE student_id = ?', [$old]) === 1);

    // ---- several batches --------------------------------------------------------
    $s = Student::save(0, ['roll_no' => "ZZB$tag" . 'A', 'name' => 'ZZ Asha', 'batch_id' => $b1, 'is_active' => 1], 'secret123');
    $students[] = $s;
    check('a batch written by Student::save becomes a membership', Batch::idsOf($s) === [$b1]);
    check('one more batch', Batch::add($b2, [$s]) === 1 && Batch::idsOf($s) === [$b1, $b2]);
    check('adding again changes nothing', Batch::add($b2, [$s]) === 0);
    check('the main batch stays the first', (int)Db::value('SELECT batch_id FROM students WHERE id = ?', [$s]) === $b1);
    check('names for a line of text, main first', Batch::namesOf($s) === "ZZ B1 $tag, ZZ B2 $tag");
    Batch::remove($b1, [$s]);
    check('leaving the main batch moves main to another', (int)Db::value('SELECT batch_id FROM students WHERE id = ?', [$s]) === $b2 && Batch::idsOf($s) === [$b2]);
    check('the record that they were in it stays', Db::value('SELECT left_at FROM student_batches WHERE student_id = ? AND batch_id = ?', [$s, $b1]) !== null);
    Batch::add($b1, [$s]);
    check('coming back clears the "left"', in_array($b1, Batch::idsOf($s), true) && Db::value('SELECT left_at FROM student_batches WHERE student_id = ? AND batch_id = ?', [$s, $b1]) === null);
    Batch::setFor($s, [$b3]);
    check('setFor leaves exactly those', Batch::idsOf($s) === [$b3] && (int)Db::value('SELECT batch_id FROM students WHERE id = ?', [$s]) === $b3);
    Batch::setFor($s, []);
    check('no batch at all', Batch::idsOf($s) === [] && Db::value('SELECT batch_id FROM students WHERE id = ?', [$s]) === null);
    Batch::setFor($s, [$b1, $b2]);

    // ---- what reads it ----------------------------------------------------------
    $pid = Db::insert('exam_patterns', ['name' => "ZZ Batch test $tag", 'code' => 'zzb' . strtolower($tag), 'mode' => 'mock', 'is_active' => 1]);
    $patterns[] = $pid;
    Db::insert('pattern_batches', ['pattern_id' => $pid, 'batch_id' => $b2, 'due_at' => '2027-01-10 10:00:00']);
    Db::insert('pattern_batches', ['pattern_id' => $pid, 'batch_id' => $b1, 'due_at' => '2027-01-05 10:00:00']);
    $pattern = Pattern::find($pid) ?? Db::one('SELECT * FROM exam_patterns WHERE id = ?', [$pid]);
    check('a test for any of their batches lets them in', Pattern::closedReason($pattern, null, $s) === null);
    $other = Student::save(0, ['roll_no' => "ZZB$tag" . 'C', 'name' => 'ZZ Chetan', 'batch_id' => $b3, 'is_active' => 1], 'secret123');
    $students[] = $other;
    check('a student of another batch is kept out', Pattern::closedReason($pattern, null, $other) === 'This test is set for other batches.');
    $assigned = array_values(array_filter(Pattern::assignedTo($s), static fn($p) => (int)$p['id'] === $pid));
    check('set for two of their batches, it is listed once with the sooner date', count($assigned) === 1 && $assigned[0]['due_at'] === '2027-01-05 10:00:00');

    $sheet = BatchSheet::build($pid, $b2);
    $absentRolls = array_column($sheet['absent'], 'roll_no');
    check('the result sheet counts a student whose main batch is another', in_array("ZZB$tag" . 'A', $absentRolls, true) && !in_array("ZZB$tag" . 'C', $absentRolls, true));
    $inv = array_column(GroupTest::invitable($b2), 'id');
    check('the group test picker filters by any batch', in_array($s, array_map('intval', $inv), true) && !in_array($other, array_map('intval', $inv), true));
    $cands = array_map('intval', array_column(Batch::candidates($b2, 'ZZ'), 'id'));
    check('the picker leaves out students already in the batch', !in_array($s, $cands, true) && in_array($other, $cands, true));
    $rolls = Batch::idsForRolls("ZZB{$tag}C, zzb{$tag}c\nNOPE-$tag");
    check('roll numbers find accounts and name the unknown', $rolls['ids'] === [$other] && $rolls['unknown'] === ["NOPE-$tag"]);

    // ---- a course renamed, a batch deleted, an account erased ----------------
    $cid = (int)Course::find($course)['id'];
    if ($cid > 0) {
        $c = Course::byId($cid);
        $form = ['name' => $course . ' ZZ', 'short_name' => $c['short_name'], 'badge' => $c['badge'], 'colour' => $c['colour'], 'group_label' => $c['group_label'],
            'description' => $c['description'], 'sort_order' => $c['sort_order'], 'is_active' => $c['is_active'],
            'subject_ids' => array_map('intval', array_column(Course::subjects($cid), 'id'))];
        Course::save($form, $cid);
        check('renaming a course renames its batches', Db::value('SELECT category FROM batches WHERE id = ?', [$b1]) === $course . ' ZZ');
        check('a batch counts as the course in use', (Course::usage($course . ' ZZ')['batches'] ?? 0) >= 1);
        $form['name'] = $course;
        Course::save($form, $cid);
    }
    Batch::delete($b1);
    $batches = array_values(array_diff($batches, [$b1]));
    check('deleting the main batch moves main to their other batch', (int)Db::value('SELECT batch_id FROM students WHERE id = ?', [$s]) === $b2 && Batch::idsOf($s) === [$b2]);
    $gone = Student::save(0, ['roll_no' => "ZZB$tag" . 'D', 'name' => 'ZZ Del', 'batch_id' => $b2, 'is_active' => 1], 'secret123');
    $students[] = $gone;
    MyData::erase($gone);
    check('erasing an account takes it out of every batch', !Db::value('SELECT 1 FROM student_batches WHERE student_id = ?', [$gone]) && Db::value('SELECT batch_id FROM students WHERE id = ?', [$gone]) === null);

    // ---- over HTTP ---------------------------------------------------------------
    $staff['ad'] = Db::insert('admin_users', ['username' => "zz_bt_ad_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ bt admin', 'role' => ROLE_ADMIN]);
    $jar = (string)tempnam(sys_get_temp_dir(), 'bt');
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_bt_ad_$tag", 'password' => $pw]);

    $r = http($jar, 'admin/batches.php');
    check('the Batches page opens', $r['code'] === 200 && str_contains($r['body'], 'Add a batch') && str_contains($r['body'], "ZZ B2 $tag"));
    $r = http($jar, 'admin/batches.php', ['_csrf' => csrf($r['body']), 'action' => 'save', 'id' => 0, 'name' => "ZZ Web $tag", 'category' => $course,
        'session_label' => 'Summer 2027', 'starts_on' => '2027-05-01', 'ends_on' => '2027-06-30', 'description' => 'Crash course', 'is_active' => '1']);
    $web = (int)Db::value('SELECT id FROM batches WHERE name = ?', ["ZZ Web $tag"]);
    if ($web) {
        $batches[] = $web;
    }
    check('a batch is added from the page', $r['code'] === 302 && $web > 0 && Db::value('SELECT session_label FROM batches WHERE id = ?', [$web]) === 'Summer 2027');
    $r = http($jar, 'admin/batches.php', ['_csrf' => csrf(http($jar, 'admin/batches.php')['body']), 'action' => 'save', 'id' => 0, 'name' => "ZZ Bad $tag", 'starts_on' => '2027-02-02', 'ends_on' => '2027-01-01']);
    check('a wrong date is said on the page', $r['code'] === 200 && str_contains($r['body'], 'cannot end before'));

    $r = http($jar, 'admin/batch_students.php?id=' . $web);
    check('the batch\'s Students page opens', $r['code'] === 200 && str_contains($r['body'], 'Add institute students'));
    $t = csrf($r['body']);
    http($jar, 'admin/batch_students.php', ['_csrf' => $t, 'action' => 'add', 'id' => $web, 'ids' => [$s]]);
    check('students are added by ticking', in_array($web, Batch::idsOf($s), true));
    http($jar, 'admin/batch_students.php', ['_csrf' => $t, 'action' => 'add_rolls', 'id' => $web, 'rolls' => "ZZB{$tag}C\nNOPE"]);
    check('and by roll number', in_array($web, Batch::idsOf($other), true));
    $r = http($jar, 'admin/batch_students.php?id=' . $web);
    check('both are listed, the extra batch marked', str_contains($r['body'], 'ZZ Asha') && str_contains($r['body'], 'ZZ Chetan') && str_contains($r['body'], 'main batch elsewhere'));
    http($jar, 'admin/batch_students.php', ['_csrf' => $t, 'action' => 'remove', 'id' => $web, 'ids' => [$other]]);
    check('a student is taken out', !in_array($web, Batch::idsOf($other), true));

    $r = http($jar, 'admin/students.php?batch=' . $web);
    check('the students list filters by any batch', str_contains($r['body'], 'ZZ Asha') && !str_contains($r['body'], 'ZZ Chetan'));
    $r = http($jar, 'admin/students.php?q=' . urlencode("ZZB$tag"));
    check('a second batch shows as "+1 more"', str_contains($r['body'], '+1 more'));

    $r = http($jar, 'admin/student_edit.php?id=' . $other);
    check('the Edit page ticks their batches', $r['code'] === 200 && str_contains($r['body'], 'name="batch_ids[]"'));
    http($jar, 'admin/student_edit.php?id=' . $other, ['_csrf' => csrf($r['body']), 'roll_no' => "ZZB{$tag}C", 'name' => 'ZZ Chetan', 'phone' => '', 'email' => '',
        'batch_ids' => [$b3, $web], 'account_type' => 'student', 'is_active' => '1', 'password_choice' => 'keep']);
    check('saving the Edit page sets their batches', Batch::idsOf($other) === [$b3, $web]);

    StaffAccess::saveRole(ROLE_ADMIN, ['people.batches' => false], ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    check('locked under Control access, the Students page of a batch answers 403', http($jar, 'admin/batch_students.php?id=' . $web)['code'] === 403);
    check('and the menu drops Batches', !str_contains(http($jar, 'admin/students.php')['body'], 'admin/batches.php"'));
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:admin' AND perm_key = 'people.batches'");
    if ($savedRole) {
        Db::insert('staff_permissions', $savedRole);
    }
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'test' AND action = 'access.role'");
    foreach ($patterns as $p) {
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$p]);
    }
    foreach ($students as $sid) {
        Db::run('DELETE FROM consents WHERE student_id = ?', [$sid]);
        Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    }
    foreach ($batches as $bid) {
        Db::run('DELETE FROM batches WHERE id = ?', [$bid]);
    }
    Db::run('DELETE FROM batches WHERE name LIKE ?', ["ZZ % $tag"]);
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_bt_ad_$tag"]);
    foreach ($savedSettings as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
