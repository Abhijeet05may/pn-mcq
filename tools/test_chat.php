<?php
// Conversations inside the app (migration 071, decision F32): who may write
// to whom (a student to their teachers and the office, a parent to their
// child's teachers and the office, a teacher to their students and those
// students' parents, an admin to anyone); the same pair about the same
// student carries on one conversation; others cannot read it, the admin of
// the branch can (and is logged), and the office's conversations wait for a
// reply until an admin answers and joins; a closed conversation takes no
// messages; a teacher whose batch no longer holds the student reads but
// does not write; the daily limit; files only for those who may read; the
// 30-second poll; one email per conversation for unread messages; no mobile
// number or email ever on the page; erasing an account deletes its
// conversations and files; the switch closes it all. Removes what it made.
//
//     php tools/test_chat.php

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
function http(string $jar, string $p, ?array $post = null, array $headers = ['Accept: text/html', 'Sec-Fetch-Dest: document']): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_HTTPHEADER => $headers]);
    if ($post !== null) {
        $multipart = (bool)array_filter($post, static fn($v) => $v instanceof CURLFile);
        $post = captcha_add($jar, $p, $post);
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'type' => (string)curl_getinfo($c, CURLINFO_CONTENT_TYPE), 'body' => substr($r, $hs)];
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

check('migration 071 has run here', Chat::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$parents = [];
$jars = [];
$tmp = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_chat', 'feature_parents'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_chat', '1');
set_setting('feature_parents', '1');
Notify::$allowExampleDomains = true;
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$file = static function (string $name, string $bytes) use (&$tmp): CURLFile {
    $path = (string)tempnam(sys_get_temp_dir(), 'ch');
    file_put_contents($path, $bytes);
    $tmp[] = $path;
    return new CURLFile($path, '', $name);
};
$emailA = "zz-ch-$tag@example.com";
$emailP = "zz-chp-$tag@example.com";

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_ch_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ Ch $k", 'role' => $role]);
    }
    $vAd = Chat::staffViewer(['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ Ch ad']);
    $vT = Chat::staffViewer(['id' => $staff['t'], 'role' => ROLE_TEACHER, 'name' => 'ZZ Ch t']);
    $vT2 = Chat::staffViewer(['id' => $staff['t2'], 'role' => ROLE_TEACHER, 'name' => 'ZZ Ch t2']);
    $b1 = Batch::save(['name' => "ZZ CH1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ CH2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['t2'], 0);
    $students['A'] = $sA = Student::save(0, ['roll_no' => "ZZCH{$TAG}A", 'name' => "ZZ Ch A", 'email' => $emailA, 'phone' => '9810011111', 'batch_id' => $b1, 'is_active' => 1], 'secret123');
    $students['B'] = $sB = Student::save(0, ['roll_no' => "ZZCH{$TAG}B", 'name' => "ZZ Ch B", 'batch_id' => $b2, 'is_active' => 1], 'secret123');
    foreach ($students as $id) {
        consent_ok($id);
    }
    Guardian::link(['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ Ch ad'], $sA, ['name' => 'ZZ Ch Parent', 'email' => $emailP, 'phone' => '9810022222', 'relation' => 'mother']);
    $parents[] = $pid = (int)Db::value('SELECT parent_id FROM parent_students WHERE student_id = ?', [$sA]);
    $vA = Chat::studentViewer($sA);
    $vB = Chat::studentViewer($sB);
    $vP = Chat::parentViewer(Guardian::find($pid));
    $keys = static fn(array $v, string $q = ''): array => array_column(Chat::contacts($v, $q), 'key');

    // ---- who may write to whom -----------------------------------------------------------------
    check('a student may write to their teacher and the office only', $keys($vA) === ['staff:' . $staff['t'], 'office:' . $sA], json_encode($keys($vA)));
    check('a parent to their child\'s teacher and the office', $keys($vP) === ['staff:' . $staff['t'] . ':' . $sA, 'office:' . $sA], json_encode($keys($vP)));
    check('a teacher to their students and those students\' parents', $keys($vT) === ['student:' . $sA, 'parent:' . $pid . ':' . $sA], json_encode($keys($vT)));
    check('an admin to teachers, and students and parents found by name', in_array('staff:' . $staff['t2'], $keys($vAd), true) && in_array('parent:' . $pid . ':' . $sA, $keys($vAd, "ZZCH{$TAG}A"), true));
    check('a student cannot write to another batch\'s teacher', refused(fn() => Chat::start($vA, 'staff:' . $staff['t2'], '', 'hello'), 'from the list'));
    check('a teacher cannot write to another batch\'s student', refused(fn() => Chat::start($vT, 'student:' . $sB, '', 'hello'), 'from the list'));

    // ---- a conversation ---------------------------------------------------------------------------
    $t1 = Chat::start($vA, 'staff:' . $staff['t'], 'Doubt in kinematics', 'Sir, can you explain question 4?');
    check('started: two members and a message', (int)Db::value('SELECT COUNT(*) FROM chat_members WHERE thread_id = ?', [$t1]) === 2
        && (int)Db::value('SELECT COUNT(*) FROM chat_messages WHERE thread_id = ?', [$t1]) === 1);
    check('writing again to the same person carries on the same conversation', Chat::start($vA, 'staff:' . $staff['t'], '', 'Also question 5 please') === $t1);
    check('the teacher has two unread', Chat::unreadCount($vT) === 2);
    check('another teacher cannot read it', Chat::thread($vT2, $t1) === null && refused(fn() => Chat::send($vT2, $t1, 'hi'), 'not yours'));
    check('another student cannot read it', Chat::thread($vB, $t1) === null);
    Chat::send($vT, $t1, 'Draw the velocity-time graph first.');
    check('the teacher replies; their unread is cleared, the student has one', Chat::unreadCount($vT) === 0 && Chat::unreadCount($vA) === 1);
    $tp = Chat::start($vP, 'staff:' . $staff['t'] . ':' . $sA, 'Attendance', 'Was my daughter in class on Monday?');
    check('a parent\'s conversation is its own, about the child', $tp !== $t1 && (int)Db::value('SELECT student_id FROM chat_threads WHERE id = ?', [$tp]) === $sA);

    // ---- the office ---------------------------------------------------------------------------------
    $to = Chat::start($vA, 'office:' . $sA, 'Fee receipt', 'Please send my fee receipt again.');
    $waiting = array_map('intval', array_column(Chat::officeWaiting($vAd), 'id'));
    check('written to the office: it waits for the admin', in_array($to, $waiting, true) && Chat::otherLabel($vA, Chat::thread($vA, $to)) === 'The office');
    Chat::send($vAd, $to, 'Sent to your email.');
    check('an admin answers, joins it, and it no longer waits', !in_array($to, array_map('intval', array_column(Chat::officeWaiting($vAd), 'id')), true)
        && (bool)Db::value("SELECT 1 FROM chat_members WHERE thread_id = ? AND member_kind = 'staff' AND member_id = ?", [$to, $staff['ad']]));
    $all = array_map('intval', array_column(Chat::threads($vAd, 'all'), 'id'));
    check('the admin sees every conversation about the student (F32)', in_array($t1, $all, true) && in_array($tp, $all, true));

    // ---- pages, files, poll, no contact details --------------------------------------------------------
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'ch');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_ch_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $ja = (string)tempnam(sys_get_temp_dir(), 'ch');
    $jars[] = $ja;
    $l = http($ja, 'student/login.php')['body'];
    http($ja, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZCH{$TAG}A", 'password' => 'secret123']);
    $page = http($ja, "student/chat.php?t=$t1");
    check('the student\'s page shows the conversation and the menu item', $page['code'] === 200 && str_contains($page['body'], 'Draw the velocity-time graph') && str_contains($page['body'], 'student/chat.php'));
    http($ja, 'student/chat.php', ['_csrf' => csrf($page['body']), 'action' => 'send', 't' => (string)$t1, 'body' => 'Here is my working', 'files[0]' => $file('working.png', $png)]);
    $mid = (int)Db::value('SELECT MAX(id) FROM chat_messages WHERE thread_id = ?', [$t1]);
    $mf = Homework::files((string)Db::value('SELECT files FROM chat_messages WHERE id = ?', [$mid]));
    check('a message with a picture, kept by our name', count($mf) === 1 && $mf[0]['ext'] === 'png' && !str_contains($mf[0]['path'], 'working') && is_file(APP_ROOT . '/' . $mf[0]['path']));
    check('the student opens their own file', http($ja, "student/chat_file.php?m=$mid&i=0")['code'] === 200);
    $j2 = $sign('t2');
    check('another teacher cannot open it', http($j2, "teacher/chat_file.php?m=$mid&i=0")['code'] === 404);
    check('the uploads folder never serves it', in_array(http($j2, $mf[0]['path'])['code'], [403, 404], true));
    $poll = http($ja, "student/chat.php?poll=1&t=$t1&after=0", null, ['Accept: application/json']);
    $pj = json_decode($poll['body'], true);
    check('the poll answers with the new messages as HTML', is_array($pj) && str_contains((string)$pj['html'], 'Here is my working') && (int)$pj['last'] === $mid);
    $jt = $sign('t');
    $tpage = http($jt, "teacher/chat.php?t=$tp");
    check('the teacher sees "parent of" and never a mobile number or email', $tpage['code'] === 200 && str_contains($tpage['body'], 'parent of ZZ Ch A')
        && !str_contains($tpage['body'], '9810022222') && !str_contains($tpage['body'], $emailP) && !str_contains($tpage['body'], '9810011111'));
    $jad = $sign('ad');
    Db::run('DELETE FROM staff_data_views WHERE student_id = ?', [$sA]);
    $apage = http($jad, "admin/chat.php?tab=all&t=$t1");
    check('the admin reads it, and the reading is noted for the super admin', $apage['code'] === 200 && str_contains($apage['body'], 'Draw the velocity-time graph')
        && (bool)Db::value("SELECT 1 FROM staff_data_views WHERE staff_id = ? AND student_id = ? AND page = 'admin/chat.php'", [$staff['ad'], $sA]));
    // 2.10.6: opened plainly with nothing of their own unread, the page opens where the office's messages wait.
    Chat::start($vP, 'office:' . $sA, 'Fees', 'When is the next instalment due?');
    $want = Chat::unreadCount($vAd) === 0 ? 'office' : 'mine';
    $plain = http($jad, 'admin/chat.php')['body'];
    check('the admin\'s page opens on the tab with something waiting (' . $want . ')',
        (bool)preg_match('#href="[^"]*admin/chat\.php\?tab=' . $want . '"\s*aria-current="page"#', $plain)
        && str_contains($plain, 'chat.php?tab=mine"'), $want);
    check('asking for Mine keeps Mine', (bool)preg_match('#chat\.php\?tab=mine"\s*aria-current="page"#', http($jad, 'admin/chat.php?tab=mine')['body']));

    // ---- closed, duty ended, daily limit ------------------------------------------------------------
    Chat::setOpen($vAd, $t1, false);
    check('a closed conversation takes no messages', refused(fn() => Chat::send($vA, $t1, 'hello?'), 'closed'));
    check('closing is in Staff activity', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'chat.close' AND staff_id = ?", [$staff['ad']]));
    check('only the office closes', refused(fn() => Chat::setOpen($vT, $t1, true), 'office'));
    Chat::setOpen($vAd, $t1, true);
    Batch::removeTeacher($b1, $staff['t'], 0);
    check('a teacher no longer on the batch reads but does not write', Chat::thread($vT, $t1) !== null && refused(fn() => Chat::send($vT, $t1, 'hi'), 'no longer in your batches'));
    Batch::addTeacher($b1, $staff['t'], 0);
    $made = (int)Db::value("SELECT COUNT(*) FROM chat_messages WHERE sender_kind = 'student' AND sender_id = ? AND created_at >= CURDATE()", [$sA]);
    for ($i = $made; $i < Chat::DAILY_MAX; $i++) {
        Db::insert('chat_messages', ['thread_id' => $t1, 'sender_kind' => 'student', 'sender_id' => $sA, 'body' => 'filler']);
    }
    check('the daily limit stops a student', refused(fn() => Chat::send($vA, $t1, 'one more'), 'most for a day'));
    check('staff have no daily limit', Chat::send($vT, $t1, 'Got it.') > 0);

    // ---- unread email -------------------------------------------------------------------------------
    Db::run('UPDATE chat_messages SET created_at = NOW() - INTERVAL 30 MINUTE WHERE thread_id = ?', [$tp]);
    Db::run("UPDATE chat_members SET last_read_id = 0, emailed_id = 0, emailed_at = NULL WHERE thread_id = ? AND member_kind = 'staff'", [$tp]);
    Db::run("UPDATE admin_users SET email = ? WHERE id = ?", ["zz-cht-$tag@example.com", $staff['t']]);
    Chat::queueUnreadEmails();
    check('an unread message sends one email', (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'chat_unread' AND to_email = ?", ["zz-cht-$tag@example.com"]) === 1);
    Chat::queueUnreadEmails();
    check('and not another within the hour', (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'chat_unread' AND to_email = ?", ["zz-cht-$tag@example.com"]) === 1);
    check('the email is a Profile switch', Notify::KINDS['chat_unread']['student'] && Notify::KINDS['chat_unread']['optional']);

    // ---- data and switches ----------------------------------------------------------------------------
    $exp = MyData::export($sA)['messages'] ?? [];
    check('the student\'s download has their conversations', count($exp) >= 3 && ($exp[0]['messages'][0]['text'] ?? '') === 'Sir, can you explain question 4?');
    check('the parent\'s download has theirs', count(Guardian::export($pid)['messages'] ?? []) === 2); // the teacher's and the office's (2.10.6)
    check('the Privacy Policy says the office can read conversations', str_contains(http($ja, 'privacy.php')['body'], 'office can read every conversation'));
    set_setting('feature_chat', '0');
    check('switched off: the page is gone', http($ja, 'student/chat.php')['code'] === 404 && http($jt, 'teacher/chat.php')['code'] === 404);
    set_setting('feature_chat', '1');
    $filePath = APP_ROOT . '/' . $mf[0]['path'];
    MyData::erase($sA);
    check('erasing the student deletes every conversation about them, and its files', !Db::value('SELECT 1 FROM chat_threads WHERE student_id = ?', [$sA]) && !is_file($filePath));
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($students as $id) {
        Chat::eraseStudent($id);
    }
    foreach ($parents as $id) {
        Chat::eraseParent($id);
        Db::run('DELETE FROM parent_students WHERE parent_id = ?', [$id]);
        Db::run('DELETE FROM parents WHERE id = ?', [$id]);
    }
    foreach ([$emailA, $emailP, "zz-cht-$tag@example.com"] as $m) {
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$m]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM staff_data_views WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        foreach (Db::all("SELECT thread_id FROM chat_members WHERE member_kind = 'staff' AND member_id = ?", [$id]) as $r) {
            Db::run('DELETE FROM chat_threads WHERE id = ? AND student_id IS NULL', [(int)$r['thread_id']]);
        }
        Db::run('DELETE FROM staff_data_views WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_ch_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach (array_merge($jars, $tmp) as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
