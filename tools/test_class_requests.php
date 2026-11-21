<?php
// Moving a class, substitutes on request, clashes and class emails
// (migration 066, decisions F41, F42): the timetable refuses a clash of
// batch, teacher or room (a room only within a branch; slots that never
// hold together do not clash); a teacher asks to move a class still to
// come or for a substitute, once per class, withdraws while it waits, and
// cannot ask for another's class; the admin refuses only with a word and
// approves, which cancels the class with "Moved to", makes the new class
// and emails the batch; a substitute is put on the class; a clash refuses
// the approval; decisions are logged; clashes ahead are listed; a class a
// teacher cancels emails the batch; the morning email lists the day's
// classes once. Removes everything it made.
//
//     php tools/test_class_requests.php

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
function refused(callable $f, string $needle = ''): bool
{
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return $needle === '' || str_contains($e->getMessage(), $needle);
    }
    return false;
}

check('migration 066 has run here', ClassChange::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$branches = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'feature_timetable', 'class_today_sent'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('feature_timetable', '1');
Db::run("DELETE FROM app_settings WHERE setting_key = 'class_today_sent'");
Notify::$allowExampleDomains = true;
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$d1 = date('Y-m-d', strtotime('+1 day'));
$d2 = date('Y-m-d', strtotime('+2 days'));
$dow1 = (int)date('N', strtotime($d1));
$email = "zz-cr-$tag@example.com";

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 'sub' => ROLE_TEACHER, 't3' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_cr_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ cr $k", 'role' => $role]);
    }
    $admin = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ cr ad'];
    $branches[] = $brA = Branch::save(['name' => "ZZ CR A $tag", 'is_active' => 1]);
    $branches[] = $brB = Branch::save(['name' => "ZZ CR B $tag", 'is_active' => 1]);
    $b1 = Batch::save(['name' => "ZZ CR1 $tag", 'is_active' => 1, 'branch_id' => $brA]);
    $b2 = Batch::save(['name' => "ZZ CR2 $tag", 'is_active' => 1, 'branch_id' => $brA]);
    $b4 = Batch::save(['name' => "ZZ CR4 $tag", 'is_active' => 1, 'branch_id' => $brB]);
    array_push($batches, $b1, $b2, $b4);
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['t3'], 0);
    $s1 = Student::save(0, ['roll_no' => "ZZCR$TAG", 'name' => 'ZZ Cr A', 'email' => $email, 'batch_id' => $b1, 'is_active' => 1], 'secret123');
    $students[] = $s1;
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'cr');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_cr_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };

    // ---- clashes in the weekly timetable ---------------------------------------------------------
    $slot1 = Timetable::saveSlot($staff['ad'], 0, ['batch_id' => $b1, 'weekday' => $dow1, 'starts_at' => '10:00', 'ends_at' => '11:00', 'teacher_id' => $staff['t'], 'room' => 'R1', 'is_active' => 1]);
    $slot2 = Timetable::saveSlot($staff['ad'], 0, ['batch_id' => $b2, 'weekday' => $dow1, 'starts_at' => '12:00', 'ends_at' => '13:00', 'teacher_id' => $staff['t3'], 'room' => 'R1', 'is_active' => 1]);
    $slotIn = static fn(array $in): array => $in + ['weekday' => $dow1, 'is_active' => 1];
    check('the same batch twice at once is refused', refused(fn() => Timetable::saveSlot($staff['ad'], 0, $slotIn(['batch_id' => $b1, 'starts_at' => '10:30', 'ends_at' => '11:30'])), 'This batch already'));
    check('one teacher in two batches at once is refused', refused(fn() => Timetable::saveSlot($staff['ad'], 0, $slotIn(['batch_id' => $b2, 'starts_at' => '10:30', 'ends_at' => '11:30', 'teacher_id' => $staff['t']])), 'That teacher already teaches'));
    check('one room at once in a branch is refused', refused(fn() => Timetable::saveSlot($staff['ad'], 0, $slotIn(['batch_id' => $b2, 'starts_at' => '10:30', 'ends_at' => '11:30', 'room' => 'r1'])), 'Room'));
    $other = Timetable::saveSlot($staff['ad'], 0, $slotIn(['batch_id' => $b4, 'starts_at' => '10:30', 'ends_at' => '11:30', 'room' => 'R1']));
    check('the same room name in another branch is fine', $other > 0);
    $touch = Timetable::saveSlot($staff['ad'], 0, $slotIn(['batch_id' => $b1, 'starts_at' => '11:00', 'ends_at' => '11:30', 'teacher_id' => $staff['t']]));
    check('a class starting as another ends is fine', $touch > 0);
    Db::run('DELETE FROM class_slots WHERE id IN (?, ?)', [$other, $touch]);
    Timetable::saveSlot($staff['ad'], $slot1, ['weekday' => $dow1, 'starts_at' => '10:00', 'ends_at' => '11:00', 'teacher_id' => $staff['t'], 'room' => 'R1', 'is_active' => 1,
        'valid_to' => date('Y-m-d', strtotime('+20 days'))]);
    $later = Timetable::saveSlot($staff['ad'], 0, $slotIn(['batch_id' => $b2, 'starts_at' => '10:00', 'ends_at' => '11:00', 'teacher_id' => $staff['t'],
        'valid_from' => date('Y-m-d', strtotime('+30 days'))]));
    check('slots that never hold together do not clash', $later > 0);
    Db::run('DELETE FROM class_slots WHERE id = ?', [$later]);
    check('saving a slot again does not clash with itself', Timetable::saveSlot($staff['ad'], $slot1, ['weekday' => $dow1, 'starts_at' => '10:00', 'ends_at' => '11:00',
        'teacher_id' => $staff['t'], 'room' => 'R1', 'is_active' => 1]) === $slot1);
    check('an extra class over the batch\'s class is refused', refused(fn() => Timetable::addExtra(['id' => $staff['t']], ['batch_id' => $b1, 'date' => $d1, 'starts_at' => '10:15', 'ends_at' => '10:45']), 'This batch already'));

    // ---- asking ------------------------------------------------------------------------------------
    $key = "slot-$slot1-$d1";
    $t = $sign('t');
    $cl = http($t, 'teacher/classes.php?week=' . Timetable::monday($d1));
    check('My classes offers "Ask to change" on a class to come', $cl['code'] === 200 && str_contains($cl['body'], 'Ask to change'));
    $tk = csrf($cl['body']);
    $ask = static fn(array $in) => http($t, 'teacher/classes.php', $in + ['_csrf' => $tk, 'action' => 'ask', 'key' => $key, 'week' => Timetable::monday($d1)]);
    $r = $ask(['kind' => 'reschedule', 'new_date' => $d1, 'new_starts_at' => '12:30', 'new_ends_at' => '13:30', 'new_room' => 'R1', 'reason' => 'x']);
    check('a move into a room taken then is refused at once', !Db::value('SELECT 1 FROM class_requests WHERE staff_id = ?', [$staff['t']]) && str_contains($r['body'], 'Room R1'));
    $ask(['kind' => 'reschedule', 'new_date' => $d2, 'new_starts_at' => '15:00', 'new_ends_at' => '16:00', 'reason' => '']);
    check('a request needs a reason', !Db::value('SELECT 1 FROM class_requests WHERE staff_id = ?', [$staff['t']]));
    $ask(['kind' => 'reschedule', 'new_date' => $d2, 'new_starts_at' => '15:00', 'new_ends_at' => '16:00', 'reason' => 'Exam duty']);
    $req = Db::one('SELECT * FROM class_requests WHERE staff_id = ?', [$staff['t']]);
    check('asked: waiting, with the new time', $req && $req['status'] === 'pending' && $req['new_date'] === $d2 && substr((string)$req['new_starts_at'], 0, 5) === '15:00');
    $ask(['kind' => 'substitute', 'reason' => 'Also']);
    check('one open request per class', (int)Db::value('SELECT COUNT(*) FROM class_requests WHERE staff_id = ?', [$staff['t']]) === 1);
    check('My classes shows it waiting', str_contains(http($t, 'teacher/classes.php?week=' . Timetable::monday($d1))['body'], 'Request waiting'));
    ClassChange::withdraw($staff['t'], (int)$req['id']);
    check('withdrawn while it waits', Db::value('SELECT status FROM class_requests WHERE id = ?', [(int)$req['id']]) === 'cancelled');
    $rid = ClassChange::ask(['id' => $staff['t']], $key, ['kind' => 'reschedule', 'new_date' => $d2, 'new_starts_at' => '15:00', 'new_ends_at' => '16:00', 'reason' => 'Exam duty']);
    check('asked again after withdrawing', $rid > 0);
    check('another teacher\'s class cannot be asked about', refused(fn() => ClassChange::ask(['id' => $staff['t']], "slot-$slot2-$d1", ['kind' => 'substitute', 'reason' => 'x']), 'not one of yours'));
    $past = date('Y-m-d', strtotime('-6 days'));
    check('a past class cannot be asked about', refused(fn() => ClassChange::ask(['id' => $staff['t']], "slot-$slot1-$past", ['kind' => 'substitute', 'reason' => 'x'])));

    // ---- the admin decides ---------------------------------------------------------------------------
    $ad = $sign('ad');
    $tt = http($ad, 'admin/timetable.php?batch=' . $b1);
    check('the admin sees the request', str_contains($tt['body'], "Teachers' requests") && str_contains($tt['body'], 'Exam duty') && str_contains($tt['body'], 'Move to'));
    http($ad, 'admin/timetable.php', ['_csrf' => csrf($tt['body']), 'action' => 'decide', 'batch' => $b1, 'id' => $rid, 'decision' => 'reject', 'note' => '']);
    check('refusing needs a word', Db::value('SELECT status FROM class_requests WHERE id = ?', [$rid]) === 'pending');
    ClassChange::decide($admin, $rid, true);
    $r = Db::one('SELECT * FROM class_requests WHERE id = ?', [$rid]);
    $old = Db::one('SELECT * FROM class_sessions WHERE slot_id = ? AND class_date = ?', [$slot1, $d1]);
    $new = Db::one('SELECT * FROM class_sessions WHERE id = ?', [(int)$r['new_session_id']]);
    check('approved: the class is cancelled with where it went', $r['status'] === 'approved' && $old && $old['status'] === 'cancelled' && str_starts_with((string)$old['note'], 'Moved to'));
    check('and a class is made at the new time for the same teacher', $new && $new['class_date'] === $d2 && substr((string)$new['starts_at'], 0, 5) === '15:00'
        && (int)$new['teacher_id'] === $staff['t'] && (int)$new['batch_id'] === $b1 && $new['room'] === 'R1');
    check('the batch is emailed the move', (bool)Db::value("SELECT 1 FROM mail_queue WHERE to_email = ? AND kind = 'class_changed' AND subject LIKE 'Class moved:%'", [$email]));
    $seen = array_column(Timetable::forStudent($s1, $d1, $d2), 'status', 'key');
    check('the student sees it cancelled and the new class', ($seen['session-' . (int)$old['id']] ?? '') === 'cancelled' && ($seen['session-' . (int)$new['id']] ?? '') === 'scheduled');
    check('it is decided once', refused(fn() => ClassChange::decide($admin, $rid, true), 'already been decided'));
    check('the decision is in the staff activity log', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'classreq.approve' AND staff_id = ?", [$staff['ad']]));
    $mine = http($t, 'teacher/classes.php?week=' . Timetable::monday($d1));
    check('the teacher sees it approved', str_contains($mine['body'], 'My requests') && str_contains($mine['body'], 'Approved'));
    $wk2 = http($t, 'teacher/classes.php?week=' . Timetable::monday($d2))['body'];
    check('the moved class shows, without a Remove button for the teacher', str_contains($wk2, 'Moved from')
        && !str_contains($wk2, 'name="action" value="remove"><input type="hidden" name="id" value="' . (int)$new['id'] . '"'));

    // ---- a substitute -------------------------------------------------------------------------------
    $d8 = date('Y-m-d', strtotime($d1 . ' +7 days'));
    $key8 = "slot-$slot1-$d8";
    $sid = ClassChange::ask(['id' => $staff['t']], $key8, ['kind' => 'substitute', 'cover_id' => 0, 'reason' => 'Wedding']);
    check('approving a substitute needs one chosen', refused(fn() => ClassChange::decide($admin, $sid, true), 'Choose the substitute'));
    check('and the request still waits', Db::value('SELECT status FROM class_requests WHERE id = ?', [$sid]) === 'pending');
    $tt = http($ad, 'admin/timetable.php?batch=' . $b1);
    http($ad, 'admin/timetable.php', ['_csrf' => csrf($tt['body']), 'action' => 'decide', 'batch' => $b1, 'id' => $sid, 'decision' => 'approve', 'cover_id' => $staff['sub']]);
    $c8 = Timetable::byKey($key8) ?? Timetable::byKey('session-' . (int)Db::value('SELECT session_id FROM class_requests WHERE id = ?', [$sid]));
    check('approved with the admin\'s choice: the substitute runs it', $c8 && $c8['cover_id'] === $staff['sub'] && Timetable::mayRun($staff['sub'], $c8) && !Timetable::mayRun($staff['t'], $c8));

    // A substitute who has a class then is refused.
    $x = Timetable::addExtra(['id' => $staff['t']], ['batch_id' => $b1, 'date' => $d1, 'starts_at' => '12:00', 'ends_at' => '12:30']);
    check('a substitute busy then is refused', refused(fn() => Timetable::setCover("session-$x", $staff['t3']), 'already has a class'));
    $sid2 = ClassChange::ask(['id' => $staff['t']], "session-$x", ['kind' => 'substitute', 'cover_id' => $staff['t3'], 'reason' => 'Clash test']);
    check('approving into a clash is refused, the request still waits', refused(fn() => ClassChange::decide($admin, $sid2, true), 'already has a class')
        && Db::value('SELECT status FROM class_requests WHERE id = ?', [$sid2]) === 'pending' && !Db::value('SELECT cover_id FROM class_sessions WHERE id = ?', [$x]));
    ClassChange::decide($admin, $sid2, false, 'Nobody free');
    check('refused with a word', Db::value('SELECT decision_note FROM class_requests WHERE id = ?', [$sid2]) === 'Nobody free');

    // ---- clashes ahead ---------------------------------------------------------------------------------
    Db::insert('class_sessions', ['slot_id' => null, 'batch_id' => $b2, 'teacher_id' => $staff['t'], 'class_date' => $d2, 'starts_at' => '15:30:00', 'ends_at' => '16:30:00',
        'status' => 'scheduled', 'created_by_id' => $staff['ad']]);
    $ahead = Timetable::clashesAhead([$b1, $b2]);
    check('a clash put in directly is listed', (bool)array_filter($ahead, static fn($l) => str_contains($l, 'one teacher (ZZ cr t)')), json_encode($ahead));
    check('the admin page shows clashes ahead', str_contains(http($ad, 'admin/timetable.php?batch=' . $b1)['body'], 'Clashes in the next two weeks'));

    // ---- a teacher cancels: the batch is told ---------------------------------------------------------
    Timetable::mark(['id' => $staff['t']], "session-$x", 'cancelled', ['note' => 'Unwell']);
    check('a cancelled class emails the batch', (bool)Db::value("SELECT 1 FROM mail_queue WHERE to_email = ? AND kind = 'class_changed' AND subject LIKE 'Class cancelled:%'", [$email]));

    // ---- the morning email -----------------------------------------------------------------------------
    $today = date('Y-m-d');
    $ts = Timetable::saveSlot($staff['ad'], 0, ['batch_id' => $b1, 'weekday' => (int)date('N'), 'starts_at' => '05:00', 'ends_at' => '05:30', 'teacher_id' => $staff['t'], 'is_active' => 1]);
    check('before seven nothing is sent', Notify::queueClassToday(strtotime($today . ' 06:30')) === 0);
    $n = Notify::queueClassToday(strtotime($today . ' 07:05'));
    $mail = Db::one("SELECT * FROM mail_queue WHERE to_email = ? AND kind = 'class_today'", [$email]);
    check('at seven: one email with the day\'s class', $n >= 1 && $mail && str_contains((string)$mail['body_text'], "ZZ CR1 $tag") && $mail['ref'] === 'classes:' . $today);
    check('and the day is done once', Notify::queueClassToday(strtotime($today . ' 08:00')) === 0);
    Db::run('DELETE FROM class_slots WHERE id = ?', [$ts]);
    check('both kinds are switches on the student\'s profile', Notify::KINDS['class_today']['student'] && Notify::KINDS['class_changed']['optional']);
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$email]);
    foreach ($staff as $id) {
        Db::run('DELETE FROM class_requests WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_punches WHERE staff_id = ?', [$id]);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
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
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_cr_{$k}_$tag"]);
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
