<?php
// An admin who teaches (2.7.0): with no batch the teacher panel sends them
// back; "I will teach this batch" puts only themselves on it (another admin
// cannot be put there by them, the super admin can); then the header offers
// "Teacher panel", and the teacher pages open in the teacher's look (the
// teacher's menu, no admin groups, "Admin panel" back, no Leave) with their
// batch's students, a class test made, a weekly class in their name, the
// teacher's bell; a teacher seat is not used; Control access locks it all;
// "Hand over" gives the batch and its classes to a teacher and the panel
// closes. A real teacher's panel is unchanged. Removes everything it made.
//
//     php tools/test_admin_teaching.php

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
function http(string $jar, string $p, ?array $post = null, array $headers = ['Accept: text/html', 'Sec-Fetch-Dest: document']): array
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

check('migration 043 has run here', Batch::teachersReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'feature_timetable', 'feature_class_tests', 'feature_homework', 'feature_chat'] as $k) {
    $saved[$k] = get_setting($k);
}
$permWhere = "(audience = 'role:admin' AND perm_key = 'admin.teach') OR (audience = 'role:teacher' AND perm_key = 'teach.homework')";
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE $permWhere");
$set = static function (string $k, string $v): void {
    set_setting($k, $v);
    settings_cache(true);
};

try {
    $set('staff_2step', '0');
    $set('staff_alert_email', '');
    $set('feature_timetable', '1');
    $set('feature_class_tests', '1');
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:admin' AND perm_key = 'admin.teach'");
    StaffAccess::reset();

    foreach (['ad' => ROLE_ADMIN, 'ad2' => ROLE_ADMIN, 'su' => ROLE_SUPER, 't' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_at_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ At $k $tag", 'role' => $role]);
    }
    $b = Batch::save(['name' => "ZZ AT Batch $tag", 'is_active' => 1]);
    $batches[] = $b;
    $students['s'] = Student::save(0, ['roll_no' => "ZZAT{$TAG}S", 'name' => "ZZ At Student $tag", 'batch_id' => $b, 'is_active' => 1], 'secret123');
    $teacherSeats = StaffLimit::active(ROLE_TEACHER);

    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'at');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_at_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $ad = $sign('ad');

    // ---- before teaching -------------------------------------------------------------------------
    $dash = http($ad, 'admin/dashboard.php');
    check('no Teacher panel button before teaching a batch', $dash['code'] === 200 && !str_contains($dash['body'], 'panel-switch'));
    $tp = http($ad, 'teacher/index.php');
    check('the teacher panel sends them back, saying how to start', $tp['code'] === 302 && str_contains($tp['loc'], 'admin/dashboard'));
    $bp = http($ad, 'admin/batch_students.php?id=' . $b);
    check('the batch page offers "I will teach this batch"', str_contains($bp['body'], 'I will teach this batch') && str_contains($bp['body'], 'value="teach_self"'));

    // ---- joining a batch ---------------------------------------------------------------------------
    $threw = static function (callable $f, string $needle): bool {
        try {
            $f();
        } catch (InvalidArgumentException $e) {
            return str_contains($e->getMessage(), $needle);
        }
        return false;
    };
    check('an admin cannot put another admin on a batch', $threw(static fn() => Batch::addTeacher($b, $staff['ad2'], 0, ['id' => $staff['ad'], 'role' => ROLE_ADMIN]), 'only themselves'));
    check('the super admin is never put on a batch', $threw(static fn() => Batch::addTeacher($b, $staff['su'], 0, ['id' => $staff['su'], 'role' => ROLE_SUPER]), 'Choose a teacher'));
    Batch::addTeacher($b, $staff['ad2'], 0, ['id' => $staff['su'], 'role' => ROLE_SUPER]);
    check('the super admin may put an admin on a batch', Teacher::hasBatch($staff['ad2'], $b));
    Batch::removeTeacher($b, $staff['ad2'], 0);
    http($ad, 'admin/batch_students.php', ['_csrf' => csrf($bp['body']), 'action' => 'teach_self', 'id' => $b, 'subject_id' => 0]);
    check('"I will teach this batch" puts the admin on it', Teacher::hasBatch($staff['ad'], $b));
    check('a teacher seat is not used', StaffLimit::active(ROLE_TEACHER) === $teacherSeats);
    Teaching::forget();

    // ---- the teacher panel -------------------------------------------------------------------------
    $dash = http($ad, 'admin/dashboard.php');
    check('the admin panel now offers Teacher panel', str_contains($dash['body'], 'panel-switch') && str_contains($dash['body'], '>Teacher panel<'));
    // 2.10.5: the ways in a first-time admin looks for.
    check('the dashboard\'s quick actions lead to the Teacher panel', (bool)preg_match('~href="[^"]*teacher/index\.php"[^>]*>(?:(?!</a>).)*Teacher panel~s', $dash['body']));
    $bp2 = http($ad, 'admin/batch_students.php?id=' . $b)['body'];
    check('teaching every subject: no "I will teach this batch" again, and a way to the Teacher panel',
        !str_contains($bp2, 'data-pp="pp-teachme"') && str_contains($bp2, 'Open the Teacher panel'));
    check('the admin\'s Class tests page points to the Teacher panel', str_contains(http($ad, 'admin/teacher_tests.php')['body'], 'teacher/tests.php'));
    $tp = http($ad, 'teacher/index.php');
    check('the teacher panel opens', $tp['code'] === 200, (string)$tp['code'] . ' ' . $tp['loc']);
    check('in the teacher\'s look: the teacher\'s menu, Admin panel back', str_contains($tp['body'], 'teacher/classes.php') && str_contains($tp['body'], 'teacher/dpp.php')
        && str_contains($tp['body'], '>Admin panel<') && str_contains($tp['body'], 'Admin · Teacher panel'));
    check('no admin groups in its menu', !str_contains($tp['body'], 'admin/students.php') && !str_contains($tp['body'], 'admin/fees.php'));
    check('no Leave in the admin\'s teacher panel', !str_contains($tp['body'], 'teacher/leave.php'));
    check('the bell asks for the teacher\'s news', str_contains($tp['body'], 'notices.php?as=teacher'));
    $bt = http($ad, 'teacher/batch.php?id=' . $b);
    check('their batch\'s students are there', $bt['code'] === 200 && str_contains($bt['body'], "ZZ At Student $tag"));
    $tl = http($ad, 'teacher/tests.php');
    $fmt = static fn(string $when): string => date('Y-m-d\TH:i', strtotime($when));
    http($ad, 'teacher/tests.php', ['_csrf' => csrf($tl['body']), 'action' => 'details', 'title' => "ZZ AT test $tag", 'duration_min' => 30,
        'opens' => $fmt('+1 day 10:00'), 'closes' => $fmt('+1 day 12:00'), 'marks_single_c' => 4, 'marks_single_w' => -1, 'marks_multi_c' => 4, 'marks_multi_w' => -2,
        'marks_num_c' => 4, 'marks_num_w' => 0, 'batch_ids' => [$b]]);
    check('a class test is made for their batch', (bool)Db::value('SELECT 1 FROM teacher_tests WHERE teacher_id = ? AND title = ?', [$staff['ad'], "ZZ AT test $tag"]));
    $bell = http($ad, 'qbank/notices.php?as=teacher', null, ['Accept: application/json']);
    check('the teacher\'s bell answers', $bell['code'] === 200 && is_array(json_decode($bell['body'], true)));

    // A weekly class in their name, from the admin's timetable.
    $tt = http($ad, 'admin/timetable.php?batch=' . $b);
    check('the timetable offers them as a teacher of the batch', str_contains($tt['body'], "ZZ At ad $tag (admin)"));
    http($ad, 'admin/timetable.php', ['_csrf' => csrf($tt['body']), 'action' => 'save', 'batch' => $b, 'id' => 0, 'weekday' => 3, 'starts_at' => '08:00', 'ends_at' => '09:00',
        'subject_id' => 0, 'teacher_id' => $staff['ad'], 'room' => '', 'live_link' => '', 'valid_from' => '', 'valid_to' => '', 'is_active' => 1]);
    $slot = Db::one('SELECT * FROM class_slots WHERE batch_id = ?', [$b]);
    check('a weekly class is set in their name', $slot && (int)$slot['teacher_id'] === $staff['ad']);
    check('they run it', $slot && Timetable::mayRun($staff['ad'], ['cover_id' => null, 'teacher_id' => (int)$slot['teacher_id'], 'batch_id' => $b]));
    check('they are on the hours sheet', in_array($staff['ad'], array_map('intval', array_column(Attendance::teachers(), 'id')), true));
    check('a new weekly class with no first day starts today (2.10.4)', $slot && (string)$slot['valid_from'] === date('Y-m-d'));

    // ---- 2.10.4: their students can write to them as their teacher -----------------------------------
    if (Chat::ready()) {
        $set('feature_chat', '1');
        $sv = Chat::studentViewer($students['s']);
        check('the student may start a conversation with the admin who teaches them',
            in_array('staff:' . $staff['ad'], array_column(Chat::contacts($sv), 'key'), true));
        check('an admin who does not teach them is not offered', !in_array('staff:' . $staff['ad2'], array_column(Chat::contacts($sv), 'key'), true));
        $th = Chat::start($sv, 'staff:' . $staff['ad'], 'ZZ question', 'Sir, a doubt');
        check('the conversation is made with the admin', (bool)Db::value("SELECT 1 FROM chat_members WHERE thread_id = ? AND member_kind = 'staff' AND member_id = ?", [$th, $staff['ad']]));
        check('the student sees them as their teacher, not the office', Chat::label('staff', $staff['ad'], $students['s'], $sv) === "ZZ At ad $tag (teacher)");
        check('an admin who does not teach the student is still the office', Chat::label('staff', $staff['ad2'], $students['s'], $sv) === "ZZ At ad2 $tag (office)");
    }

    // ---- a real teacher is unchanged ----------------------------------------------------------------
    $t = $sign('t');
    $tt2 = http($t, 'teacher/index.php');
    check('a teacher\'s panel has no Admin panel button and keeps Leave', $tt2['code'] === 200 && !str_contains($tt2['body'], 'panel-switch') && str_contains($tt2['body'], 'teacher/leave.php'));

    // ---- 2.9.0: a part switched off for teachers stays on for the admin in the teacher panel ---------
    $set('feature_homework', '1');
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher' AND perm_key = 'teach.homework'");
    Db::insert('staff_permissions', ['audience' => 'role:teacher', 'perm_key' => 'teach.homework', 'value' => 0]);
    StaffAccess::reset();
    check('homework switched off for teachers: shut for a teacher', http($t, 'teacher/homework.php')['code'] === 403);
    check('but open to the admin in the teacher panel', http($ad, 'teacher/homework.php')['code'] === 200);
    check('and in the admin\'s teacher menu', str_contains(http($ad, 'teacher/index.php')['body'], 'teacher/homework.php'));
    check('Leave stays shut for the admin', http($ad, 'teacher/leave.php')['code'] === 403);
    $set('feature_homework', '0');
    check('a feature off for the whole site stays off for the admin too', http($ad, 'teacher/homework.php')['code'] === 404);
    $set('feature_homework', '1');

    // ---- 2.9.5: the bank and study material stay in the admin panel ---------------------------------
    $adDash = http($ad, 'admin/dashboard.php')['body'];
    $adTeach = http($ad, 'teacher/index.php')['body'];
    check('the admin panel lists the question bank', str_contains($adDash, 'qbank/questions.php'));
    check('the teacher panel does not, for the admin', !str_contains($adTeach, 'qbank/questions.php') && !str_contains($adTeach, 'qbank/notes.php'));
    check('the admin keeps the bank in the admin panel', StaffAccess::allows('bank.view', ['id' => $staff['ad'], 'role' => ROLE_ADMIN]));
    check('but not with the teacher hat on', !StaffAccess::allows('bank.view', ['id' => $staff['ad'], 'role' => ROLE_TEACHER, 'as_teacher' => true]));

    // ---- the lock ----------------------------------------------------------------------------------
    Db::insert('staff_permissions', ['audience' => 'role:admin', 'perm_key' => 'admin.teach', 'value' => 0]);
    StaffAccess::reset();
    $tp = http($ad, 'teacher/index.php');
    check('locked, the teacher panel sends them back', $tp['code'] === 302 && str_contains($tp['loc'], 'admin/dashboard'));
    check('and the header offers no Teacher panel', !str_contains(http($ad, 'admin/dashboard.php')['body'], 'panel-switch'));
    check('and the batch page no "I will teach"', !str_contains(http($ad, 'admin/batch_students.php?id=' . $b)['body'], 'value="teach_self"'));
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:admin' AND perm_key = 'admin.teach'");
    StaffAccess::reset();

    // ---- handing over ------------------------------------------------------------------------------
    $bp = http($ad, 'admin/batch_students.php?id=' . $b);
    check('their row offers Hand over', str_contains($bp['body'], 'value="hand_over"') && str_contains($bp['body'], 'Give my place to'));
    http($ad, 'admin/batch_students.php', ['_csrf' => csrf($bp['body']), 'action' => 'hand_over', 'id' => $b, 'teacher_id' => $staff['ad'], 'subject_id' => 0, 'to_id' => $staff['t']]);
    check('the teacher has the batch, the admin does not', Teacher::hasBatch($staff['t'], $b) && !Teacher::hasBatch($staff['ad'], $b));
    check('the weekly class moved to the teacher', (int)Db::value('SELECT teacher_id FROM class_slots WHERE batch_id = ?', [$b]) === $staff['t']);
    $tp = http($ad, 'teacher/index.php');
    check('with no batch left the teacher panel closes', $tp['code'] === 302);
    http($ad, 'admin/batch_students.php', ['_csrf' => csrf($bp['body']), 'action' => 'hand_over', 'id' => $b, 'teacher_id' => $staff['t'], 'subject_id' => 0, 'to_id' => $staff['ad']]);
    check('an admin cannot give away a teacher\'s place', Teacher::hasBatch($staff['t'], $b));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run("DELETE FROM staff_permissions WHERE $permWhere");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    StaffAccess::reset();
    $ids = implode(',', array_map('intval', $staff ?: [0]));
    foreach (Db::all("SELECT id, pattern_id FROM teacher_tests WHERE teacher_id IN ($ids)") as $row) {
        Db::run('DELETE FROM teacher_tests WHERE id = ?', [(int)$row['id']]);
    }
    foreach ($batches as $bid) {
        Db::run('DELETE FROM class_sessions WHERE batch_id = ?', [$bid]);
        Db::run('DELETE FROM class_slots WHERE batch_id = ?', [$bid]);
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$bid]);
    }
    foreach ($students as $sid) {
        if (Chat::ready()) {
            foreach (Db::all('SELECT id FROM chat_threads WHERE student_id = ?', [$sid]) as $row) {
                Db::run('DELETE FROM chat_messages WHERE thread_id = ?', [(int)$row['id']]);
                Db::run('DELETE FROM chat_members WHERE thread_id = ?', [(int)$row['id']]);
                Db::run('DELETE FROM chat_threads WHERE id = ?', [(int)$row['id']]);
            }
        }
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$sid]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    }
    foreach ($batches as $bid) {
        Db::run('DELETE FROM batches WHERE id = ?', [$bid]);
    }
    foreach ($staff as $k => $sid) {
        Db::run('DELETE FROM batch_teachers WHERE admin_user_id = ?', [$sid]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$sid]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$sid]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_at_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$sid]);
    }
    Db::run('DELETE FROM staff_audit WHERE target LIKE ? OR detail LIKE ?', ["%$tag%", "%$tag%"]);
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
