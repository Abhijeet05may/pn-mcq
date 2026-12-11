<?php
// Teachers and batches joined in one place (2.6.0): who teaches each batch
// (substitutes only on their days, switched-off accounts left out), the
// subjects of a batch's course nobody teaches, the batches nobody teaches;
// over HTTP the Batches list (column, "No teacher", the filter), the
// Staff page's "Their batches" window (add, take off, never an admin, a
// new teacher sent there), the timetable (the batch's teachers first, "also
// put on the batch", classes whose teacher is not on it listed and put
// right), the dashboard chip, and the lock under Control access. Removes
// everything it made and puts settings back.
//
//     php tools/test_teacher_batch_link.php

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

check('migration 043 has run here', Batch::teachersReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$subjects = [];
$courseId = 0;
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'feature_timetable'] as $k) {
    $saved[$k] = get_setting($k);
}
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:admin' AND perm_key = 'people.batches'");
$set = static function (string $k, string $v): void {
    set_setting($k, $v);
    settings_cache(true);
};

try {
    $set('staff_2step', '0');
    $set('staff_alert_email', '');
    $set('feature_timetable', '1');
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:admin' AND perm_key = 'people.batches'");
    StaffAccess::reset();

    foreach (['ad' => ROLE_ADMIN, 't1' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_tb_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ Tb $k $tag", 'role' => $role]);
    }
    foreach (['phys' => 'Physics', 'chem' => 'Chemistry'] as $k => $n) {
        $subjects[$k] = Db::insert('subjects', ['name' => "ZZ $n $tag", 'is_active' => 1]);
    }
    $courseName = "ZZ Course $tag";
    $courseId = Db::insert('courses', ['name' => $courseName, 'short_name' => 'ZZ', 'badge' => 'ZZ', 'colour' => 'blue', 'is_active' => 1]);
    Db::insert('course_subjects', ['course_id' => $courseId, 'subject_id' => $subjects['phys'], 'sort_order' => 1]);
    Db::insert('course_subjects', ['course_id' => $courseId, 'subject_id' => $subjects['chem'], 'sort_order' => 2]);
    Course::forget();
    $b1 = Batch::save(['name' => "ZZ TB One $tag", 'category' => $courseName, 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ TB Two $tag", 'is_active' => 1]);
    $batches = [$b1, $b2];

    // ---- who teaches each batch ----------------------------------------------------------------
    $before = Batch::withoutTeacherCount();
    check('a new batch has nobody', empty(Batch::teacherMap([$b1, $b2])) && $before >= 2);
    Batch::addTeacher($b1, $staff['t1'], $subjects['phys']);
    $map = Batch::teacherMap([$b1, $b2]);
    check('the map names the teacher and subject', count($map[$b1] ?? []) === 1 && $map[$b1][0]['id'] === $staff['t1'] && $map[$b1][0]['subject_id'] === $subjects['phys'] && empty($map[$b2]));
    $row = Batch::find($b1);
    check('a subject of the course nobody teaches is named', Batch::subjectsWithoutTeacher($row, $map[$b1]) === ["ZZ Chemistry $tag"]);
    check('the batch no longer counts as untaught', Batch::withoutTeacherCount() === $before - 1);
    Batch::addTeacher($b1, $staff['t2'], 0, null, date('Y-m-d', strtotime('+3 days')), date('Y-m-d', strtotime('+6 days')));
    check('a substitute counts only on their days', count(Batch::teacherMap([$b1])[$b1]) === 1);
    Batch::addTeacher($b1, $staff['t2'], 0);
    check('someone on every subject leaves no subject out', Batch::subjectsWithoutTeacher($row, Batch::teacherMap([$b1])[$b1]) === []);
    Db::update('admin_users', ['is_active' => 0], 'id = ?', [$staff['t2']]);
    check('a switched-off account does not teach', count(Batch::teacherMap([$b1])[$b1]) === 1);
    Db::update('admin_users', ['is_active' => 1], 'id = ?', [$staff['t2']]);
    Batch::removeTeacher($b1, $staff['t2'], 0);
    $duties = Batch::dutiesOf($staff['t1']);
    check('a teacher\'s duties list the batch and subject', count($duties) === 1 && (int)$duties[0]['batch_id'] === $b1 && $duties[0]['batch_name'] === "ZZ TB One $tag"
        && (int)$duties[0]['on_duty'] === 1 && $duties[0]['starts_on'] === null, json_encode($duties));

    // ---- the Batches list -------------------------------------------------------------------------
    $ad = (string)tempnam(sys_get_temp_dir(), 'tb');
    $jars[] = $ad;
    $h = http($ad, 'login.php')['body'];
    http($ad, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_tb_ad_$tag", 'password' => $pw]);
    $list = http($ad, 'admin/batches.php');
    check('the list shows each batch\'s teachers', $list['code'] === 200 && str_contains($list['body'], "ZZ Tb t1 $tag") && str_contains($list['body'], "ZZ Physics $tag"));
    check('a subject nobody teaches is named', str_contains($list['body'], "No teacher for ZZ Chemistry $tag"));
    check('a batch nobody teaches says so, with the way to add one', str_contains($list['body'], 'admin/batch_students.php?id=' . $b2 . '&amp;open=teacher') && str_contains($list['body'], '>No teacher</a>'));
    $only = http($ad, 'admin/batches.php?show=noteacher');
    check('the No teacher tab lists only untaught batches', str_contains($only['body'], "ZZ TB Two $tag") && !str_contains($only['body'], "ZZ TB One $tag"));
    $bp = http($ad, 'admin/batch_students.php?id=' . $b1);
    check('the batch page names the subject nobody teaches', str_contains($bp['body'], "No teacher for ZZ Chemistry $tag"));

    // ---- the Staff page ---------------------------------------------------------------------------
    $sp = http($ad, 'admin/staff.php?role=teacher&q=' . rawurlencode("zz_tb_t"));
    check('each teacher shows what they teach', str_contains($sp['body'], "Teaches ZZ TB One $tag (ZZ Physics $tag)") && str_contains($sp['body'], 'No batch yet'));
    check('a Batches button beside a teacher', str_contains($sp['body'], 'open=tb-' . $staff['t2']));
    $win = http($ad, 'admin/staff.php?open=tb-' . $staff['t1']);
    check('the window lists their batches', str_contains($win['body'], "Batches of ZZ Tb t1 $tag") && str_contains($win['body'], 'id="pp-tb-' . $staff['t1'] . '"') && str_contains($win['body'], 'tb_remove'));
    $r = http($ad, 'admin/staff.php', ['_csrf' => csrf($win['body']), 'action' => 'tb_add', 'staff_id' => $staff['t2'], 'batch_id' => $b2, 'subject_id' => $subjects['chem']]);
    check('a teacher is put on a batch from the Staff page', Teacher::hasBatch($staff['t2'], $b2) && str_contains($r['loc'], 'open=tb-' . $staff['t2']));
    check('the same list as the batch page', (int)(Batch::teachers($b2)[0]['admin_user_id'] ?? 0) === $staff['t2']);
    http($ad, 'admin/staff.php', ['_csrf' => csrf($win['body']), 'action' => 'tb_remove', 'staff_id' => $staff['t2'], 'batch_id' => $b2, 'subject_id' => $subjects['chem']]);
    check('and taken off', !Teacher::hasBatch($staff['t2'], $b2));
    http($ad, 'admin/staff.php', ['_csrf' => csrf($win['body']), 'action' => 'tb_add', 'staff_id' => $staff['ad'], 'batch_id' => $b2, 'subject_id' => 0]);
    check('an admin account is not put on a batch here', !Db::value('SELECT 1 FROM batch_teachers WHERE admin_user_id = ?', [$staff['ad']]));
    $new = http($ad, 'admin/staff.php', ['_csrf' => csrf($win['body']), 'id' => 0, 'username' => "zz_tb_new_$tag", 'display_name' => "ZZ Tb new $tag", 'role' => ROLE_TEACHER, 'is_active' => 1, 'password' => $pw]);
    $staff['new'] = (int)Db::value('SELECT id FROM admin_users WHERE username = ?', ["zz_tb_new_$tag"]);
    check('a new teacher is sent to choose their batches', $staff['new'] > 0 && str_contains($new['loc'], 'open=tb-' . $staff['new']), $new['loc']);

    // ---- the timetable -----------------------------------------------------------------------------
    $tt = http($ad, 'admin/timetable.php?batch=' . $b2);
    $slot = static fn(int $teacher, string $from, string $to, array $more = []) => http($ad, 'admin/timetable.php', $more + ['_csrf' => csrf($tt['body']), 'action' => 'save', 'batch' => $b2, 'id' => 0,
        'weekday' => 2, 'starts_at' => $from, 'ends_at' => $to, 'subject_id' => $subjects['chem'], 'teacher_id' => $teacher, 'room' => '', 'live_link' => '', 'valid_from' => '', 'valid_to' => '', 'is_active' => 1]);
    check('the teacher list offers to put an outsider on the batch', str_contains($tt['body'], 'Other teachers (not on this batch)') && str_contains($tt['body'], 'name="add_to_batch"'));
    $slot($staff['t2'], '09:00', '10:00', ['add_to_batch' => 1]);
    check('ticked, the class\'s teacher joins the batch for its subject', Teacher::hasBatch($staff['t2'], $b2)
        && (int)Db::value('SELECT subject_id FROM batch_teachers WHERE batch_id = ? AND admin_user_id = ?', [$b2, $staff['t2']]) === $subjects['chem']);
    $slot($staff['t1'], '11:00', '12:00');
    $off = Timetable::offBatchSlots([$b2]);
    check('unticked, the class is listed as taught from outside the batch', count($off) === 1 && (int)$off[0]['teacher_id'] === $staff['t1']);
    $tt = http($ad, 'admin/timetable.php?batch=' . $b2);
    check('the timetable page lists it with Put on the batch', str_contains($tt['body'], 'Teachers who take a class but are not on its batch') && str_contains($tt['body'], 'value="join"'));
    http($ad, 'admin/timetable.php', ['_csrf' => csrf($tt['body']), 'action' => 'join', 'batch' => $b2, 'id' => (int)$off[0]['id']]);
    check('Put on the batch puts them on it, and the list empties', Teacher::hasBatch($staff['t1'], $b2) && Timetable::offBatchSlots([$b2]) === []);
    $tt = http($ad, 'admin/timetable.php?batch=' . $b2);
    check('the batch\'s teachers now come first', str_contains($tt['body'], 'Teachers of this batch'));

    // ---- the dashboard, and the lock ---------------------------------------------------------------
    $b3 = Batch::save(['name' => "ZZ TB Three $tag", 'is_active' => 1]);
    $batches[] = $b3;
    $dash = http($ad, 'admin/dashboard.php');
    check('the dashboard counts batches without a teacher', str_contains($dash['body'], 'admin/batches.php?show=noteacher') && preg_match('/batch(es)? without a teacher/', $dash['body']) === 1);
    Db::insert('staff_permissions', ['audience' => 'role:admin', 'perm_key' => 'people.batches', 'value' => 0]);
    StaffAccess::reset();
    $sp = http($ad, 'admin/staff.php');
    check('with batches locked, no Batches button', !str_contains($sp['body'], 'open=tb-'));
    http($ad, 'admin/staff.php', ['_csrf' => csrf($sp['body']), 'action' => 'tb_add', 'staff_id' => $staff['new'], 'batch_id' => $b3, 'subject_id' => 0]);
    check('and the Staff page cannot put a teacher on a batch', !Teacher::hasBatch($staff['new'], $b3));
    $tt = http($ad, 'admin/timetable.php?batch=' . $b3);
    check('the timetable stops offering it too', $tt['code'] === 200 && !str_contains($tt['body'], 'name="add_to_batch"'));
    check('nor the dashboard chip', !str_contains(http($ad, 'admin/dashboard.php')['body'], 'admin/batches.php?show=noteacher'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:admin' AND perm_key = 'people.batches'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    StaffAccess::reset();
    foreach ($batches as $bid) {
        Db::run('DELETE FROM class_slots WHERE batch_id = ?', [$bid]);
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$bid]);
        Db::run('DELETE FROM batches WHERE id = ?', [$bid]);
    }
    if ($courseId) {
        Db::run('DELETE FROM course_subjects WHERE course_id = ?', [$courseId]);
        Db::run('DELETE FROM courses WHERE id = ?', [$courseId]);
    }
    foreach ($subjects as $sid) {
        Db::run('DELETE FROM subjects WHERE id = ?', [$sid]);
    }
    Course::forget();
    foreach ($staff as $k => $sid) {
        Db::run('DELETE FROM batch_teachers WHERE admin_user_id = ?', [$sid]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$sid]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$sid]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_tb_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$sid]);
    }
    Db::run('DELETE FROM staff_audit WHERE detail LIKE ?', ["%$tag%"]);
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
