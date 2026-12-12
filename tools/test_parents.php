<?php
// Parents and guardians (migration 054): an admin adds a parent to a student
// (a bad email refused, one account for two children, no double link, the
// staff log), a teacher never sees parents; a parent signs in with an email
// code (an unknown email gets the same page and no code), sees only their
// own children and only what each child sees (a hidden class test result
// stays hidden), is emailed when the child is marked absent (once per
// class), is out at once when taken off, may delete their own account, and
// is deleted with the last child's account; the switch closes it all.
// Removes everything it made, and puts settings back.
//
//     php tools/test_parents.php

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
    preg_match('/^Location:\s*(\S+)/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'loc' => $m[1] ?? ''];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function lastCode(string $to): string
{
    $files = glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $to) . '.eml') ?: [];
    sort($files);
    $f = end($files);
    if (!$f) return '';
    $raw = (string)file_get_contents($f);
    if (preg_match('/text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $m)) {
        $raw = base64_decode(preg_replace('/\s+/', '', $m[1]));
    }
    return preg_match('/\b(\d{6})\b/', $raw, $m) ? $m[1] : '';
}

if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}
check('migration 054 has run here', Guardian::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$jars = [];
$tests = [];
$email = "zz.parent.$tag@example.com";
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_parents', 'feature_attendance', 'feature_timetable', 'show_result_to_student', 'mail_driver', 'mail_host'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_parents', '1');
set_setting('feature_attendance', '1');
set_setting('feature_timetable', '1');
set_setting('show_result_to_student', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
settings_cache(true);
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_pa_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ pa $k", 'role' => $role]);
    }
    $b1 = Batch::save(['name' => "ZZ PA1 $tag", 'is_active' => 1]);
    $batches = [$b1];
    Batch::addTeacher($b1, $staff['t'], 0);
    foreach (['A', 'B', 'C'] as $x) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZPA{$TAG}$x", 'name' => "ZZ Pa $x", 'batch_id' => $b1, 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'pa');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_pa_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };

    // ---- the admin adds a parent ------------------------------------------------------------
    $ad = $sign('ad');
    $se = http($ad, 'admin/student_edit.php?id=' . $students['A']);
    check('the student page has the parents panel', str_contains($se['body'], 'Parents and guardians') && str_contains($se['body'], 'Add parent'));
    $add = static fn(string $x, array $f) => http($ad, 'admin/student_edit.php?id=' . $students[$x], ['_csrf' => csrf($se['body']), 'action' => 'parent_add'] + $f);
    $add('A', ['name' => 'ZZ Mother', 'email' => 'not-an-email', 'relation' => 'mother']);
    check('a bad email is refused', !Guardian::byEmail('not-an-email') && !Guardian::forStudent($students['A']));
    $add('A', ['name' => 'ZZ Mother', 'email' => $email, 'relation' => 'mother', 'phone' => '9876543210']);
    $p = Guardian::byEmail($email);
    check('a parent is added', $p && count(Guardian::forStudent($students['A'])) === 1 && $p['phone'] === '9876543210');
    $add('B', ['name' => 'ZZ Mother', 'email' => strtoupper($email), 'relation' => 'mother']);
    check('the same email is one account for two children', (int)Db::value('SELECT COUNT(*) FROM parents WHERE email = ?', [$email]) === 1 && count(Guardian::children((int)$p['id'])) === 2);
    $add('A', ['name' => 'ZZ Mother', 'email' => $email, 'relation' => 'mother']);
    check('no double link', count(Guardian::forStudent($students['A'])) === 1);
    check('each link is in the staff log', (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'parent.link' AND staff_id = ?", [$staff['ad']]) === 2);
    check('the admin\'s list shows the parent and children', str_contains(($l = http($ad, 'admin/parents.php'))['body'], 'ZZ Mother') && str_contains($l['body'], 'ZZ Pa A, ZZ Pa B'));
    // 2.11.1: the Parents page adds one by the student's roll number; the student page has Go to links.
    check('the student page links to its Parents part', str_contains($se['body'], 'href="#parents"'));
    check('the Parents page has the Add a parent window', str_contains($l['body'], 'data-pp="pp-parent"') && str_contains($l['body'], 'id="pp-parent"'));
    $bad = http($ad, 'admin/parents.php', ['_csrf' => csrf($l['body']), 'action' => 'add', 'roll_no' => "ZZNOPE$TAG", 'name' => 'ZZ Uncle', 'email' => "zz.uncle.$tag@example.com", 'relation' => 'guardian']);
    check('an unknown roll number is refused, the window open with the reason', str_contains($bad['body'], 'No student has the roll number') && preg_match('#<dialog class="pp[^"]*" id="pp-parent"[^>]* open#', $bad['body']) === 1 && !Guardian::byEmail("zz.uncle.$tag@example.com"));
    http($ad, 'admin/parents.php', ['_csrf' => csrf($l['body']), 'action' => 'add', 'roll_no' => strtolower("zzpa{$TAG}c"), 'name' => 'ZZ Uncle', 'email' => "zz.uncle.$tag@example.com", 'relation' => 'guardian']);
    $uncle = Guardian::byEmail("zz.uncle.$tag@example.com");
    check('added from the Parents page by roll number', $uncle && count(Guardian::forStudent($students['C'])) === 1);
    if ($uncle) {
        Guardian::unlink(Db::one('SELECT * FROM admin_users WHERE id = ?', [$staff['ad']]), (int)$uncle['id'], $students['C']);
    }
    check('and taken off again for the rest of the test', !Guardian::byEmail("zz.uncle.$tag@example.com"));
    $t = $sign('t');
    check('a teacher never sees parents',http($t, 'admin/parents.php')['code'] !== 200);
    Notify::$allowExampleDomains = true;
    check('the invite email is queued once', Notify::parentInvite($email, 'ZZ Mother', 'ZZ Pa A') && (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'parent_invite' AND to_email = ?", [$email]) === 1);
    Notify::$allowExampleDomains = false;

    // ---- signing in -------------------------------------------------------------------------------
    $pj = (string)tempnam(sys_get_temp_dir(), 'pa');
    $jars[] = $pj;
    $lg = http($pj, 'parent/login.php');
    check('the parent sign-in page opens', $lg['code'] === 200 && str_contains($lg['body'], 'Parent sign-in'));
    check('the dashboard needs a sign-in', str_contains(http($pj, 'parent/index.php')['loc'], 'parent/login.php'));
    $stranger = "zz.nobody.$tag@example.com";
    http($pj, 'parent/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $stranger]);
    $st = http($pj, 'parent/login.php');
    check('an unknown email gets the same page and no code', str_contains($st['body'], 'a six-digit code is on its way') && !Db::value('SELECT 1 FROM otp_codes WHERE target = ?', [$stranger]));
    http($pj, 'parent/login.php', ['_csrf' => csrf($st['body']), 'step' => 'again']);
    $lg = http($pj, 'parent/login.php');
    http($pj, 'parent/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $cp = http($pj, 'parent/login.php');
    $code = lastCode($email);
    check('a parent gets a code', strlen($code) === 6 && (bool)Db::value("SELECT 1 FROM otp_codes WHERE target = ? AND purpose = 'parent'", [$email]));
    http($pj, 'parent/login.php', ['_csrf' => csrf($cp['body']), 'step' => 'code', 'code' => '000000']);
    check('a wrong code is refused', empty(Db::value('SELECT last_login_at FROM parents WHERE id = ?', [(int)$p['id']])));
    $cp = http($pj, 'parent/login.php');
    $in = http($pj, 'parent/login.php', ['_csrf' => csrf($cp['body']), 'step' => 'code', 'code' => $code]);
    check('the right code signs in', str_contains($in['loc'], 'parent/index.php') && (bool)Db::value('SELECT last_login_at FROM parents WHERE id = ?', [(int)$p['id']]));

    // ---- what they see -----------------------------------------------------------------------------
    $dash = http($pj, 'parent/index.php');
    check('the dashboard shows the child, with a switch to the other', $dash['code'] === 200 && str_contains($dash['body'], 'ZZ Pa A') && str_contains($dash['body'], 'child=' . $students['B']));
    check('never a child that is not theirs', str_contains(http($pj, 'parent/index.php?child=' . $students['C'])['body'], '<h1 style="margin: 0;">ZZ Pa A</h1>'));
    Db::insert('teacher_feedback', ['student_id' => $students['A'], 'admin_user_id' => $staff['t'], 'body' => "ZZ shown note $tag", 'show_student' => 1]);
    Db::insert('teacher_feedback', ['student_id' => $students['A'], 'admin_user_id' => $staff['t'], 'body' => "ZZ staff note $tag", 'show_student' => 0]);
    // A closed paper whose result waits (a class test) and one that is shown.
    $pat = (int)Db::value("SELECT id FROM exam_patterns WHERE mode = 'practice' LIMIT 1");
    foreach ([['ZZ hidden', 1], ['ZZ shown', 0]] as [$n, $hidden]) {
        $tests[] = Db::insert('quiz_attempts', ['student_id' => $students['A'], 'student_name' => 'ZZ Pa A', 'mode' => 'practice', 'pattern_id' => $pat, 'total_questions' => 5,
            'max_score' => $hidden ? 77 : 20, 'score' => $hidden ? 55 : 12, 'status' => 'submitted', 'submitted_at' => date('Y-m-d H:i:s'), 'result_hidden' => $hidden]);
    }
    $dash = http($pj, 'parent/index.php?child=' . $students['A']);
    check('the note the child sees, never a staff-only one or a teacher\'s name', str_contains($dash['body'], "ZZ shown note $tag") && !str_contains($dash['body'], "ZZ staff note $tag") && !str_contains($dash['body'], 'ZZ pa t'));
    check('a shown result, never a hidden one', str_contains($dash['body'], '12 / 20') && !str_contains($dash['body'], '55 / 77'));

    // ---- absent alert -----------------------------------------------------------------------------------
    $dow = (int)date('N');
    $slot = Timetable::saveSlot($staff['ad'], 0, ['batch_id' => $b1, 'weekday' => $dow, 'starts_at' => '09:00', 'ends_at' => '10:00', 'teacher_id' => $staff['t'], 'is_active' => 1]);
    $key = 'slot-' . $slot . '-' . date('Y-m-d');
    Notify::$allowExampleDomains = true;
    Attendance::mark(['id' => $staff['t']], $key, [$students['A'] => 'absent', $students['B'] => 'present']);
    Attendance::mark(['id' => $staff['t']], $key, [$students['A'] => 'absent']);
    Notify::$allowExampleDomains = false;
    check('an absence is emailed to the parent once', (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'absent_alert' AND to_email = ?", [$email]) === 1);
    check('a present child is not', !Db::value("SELECT 1 FROM mail_queue WHERE kind = 'absent_alert' AND subject LIKE ?", ['ZZ Pa B%']));
    check('the dashboard shows the absence', str_contains(http($pj, 'parent/index.php?child=' . $students['A'])['body'], 'Absent'));

    // ---- taken off, deleting, erasing -----------------------------------------------------------------
    $se = http($ad, 'admin/student_edit.php?id=' . $students['B']);
    http($ad, 'admin/student_edit.php?id=' . $students['B'], ['_csrf' => csrf($se['body']), 'action' => 'parent_remove', 'parent_id' => (int)$p['id']]);
    check('taken off one child, the other stays', count(Guardian::children((int)$p['id'])) === 1 && !str_contains(http($pj, 'parent/index.php')['body'], 'child=' . $students['B']));
    // The way in is offered while parents are on (1.61.4): About and the student
    // entry pages link the parent sign-in (the Parent tab since 1.63.0), the
    // homepage points to signin?as=parent.
    $visitor = (string)tempnam(sys_get_temp_dir(), 'pv');
    $linked = static function () use ($visitor): array {
        $out = [];
        foreach (['about', 'student/login.php', 'student/signup.php'] as $page) {
            $out[$page] = str_contains(http($visitor, $page)['body'], 'parent/login.php');
        }
        $out['home'] = str_contains(http($visitor, '')['body'], 'signin?as=parent');
        return $out;
    };
    $on = $linked();
    check('the homepage, About and the student entry pages offer the parent sign-in', !in_array(false, Student::signupOpen() ? $on : array_diff_key($on, ['student/signup.php' => 1]), true), json_encode($on));
    set_setting('feature_parents', '0');
    settings_cache(true);
    $off = $linked();
    check('switched off, no page offers it', !in_array(true, $off, true), json_encode($off));
    @unlink($visitor);
    check('switched off, the parent pages are gone', http($pj, 'parent/login.php')['code'] === 404 && str_contains(http($pj, 'parent/index.php')['loc'], 'parent/login.php'));
    check('and the admin\'s list', http($ad, 'admin/parents.php')['code'] === 404);
    set_setting('feature_parents', '1');
    settings_cache(true);
    MyData::erase($students['A']);
    check('erasing the last child deletes the parent', !Guardian::find((int)$p['id']));

    $add('C', ['name' => 'ZZ Father', 'email' => "zz.father.$tag@example.com", 'relation' => 'father']);
    $f = Guardian::byEmail("zz.father.$tag@example.com");
    $fj = (string)tempnam(sys_get_temp_dir(), 'pa');
    $jars[] = $fj;
    $lg = http($fj, 'parent/login.php');
    http($fj, 'parent/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => "zz.father.$tag@example.com"]);
    $cp = http($fj, 'parent/login.php');
    http($fj, 'parent/login.php', ['_csrf' => csrf($cp['body']), 'step' => 'code', 'code' => lastCode("zz.father.$tag@example.com")]);
    $acc = http($fj, 'parent/account.php');
    check('the account page with a copy of the data', $acc['code'] === 200 && str_contains(http($fj, 'parent/account.php?download=1')['body'], '"relation": "father"'));
    http($fj, 'parent/account.php', ['_csrf' => csrf($acc['body']), 'confirm' => 'delete']);
    check('deleting needs DELETE typed', (bool)Guardian::find((int)$f['id']));
    http($fj, 'parent/account.php', ['_csrf' => csrf($acc['body']), 'confirm' => 'DELETE']);
    check('a parent deletes their own account, the child stays', !Guardian::find((int)$f['id']) && (bool)Db::value('SELECT 1 FROM students WHERE id = ? AND deleted_at IS NULL', [$students['C']]));

    // A parent taken off their last child is deleted with what was kept only for them,
    // as when they delete themselves: conversations and meeting bookings too.
    if (Chat::ready() && Ptm::ready()) {
        $gone = Db::insert('parents', ['name' => 'ZZ Gone', 'email' => "zz.gone.$tag@example.com"]);
        Db::insert('parent_students', ['parent_id' => $gone, 'student_id' => $students['B'], 'relation' => 'guardian']);
        $th = Db::insert('chat_threads', ['kind' => 'direct', 'student_id' => $students['B'], 'created_kind' => 'parent', 'created_id' => $gone]);
        Db::insert('chat_members', ['thread_id' => $th, 'member_kind' => 'parent', 'member_id' => $gone]);
        Db::insert('chat_messages', ['thread_id' => $th, 'sender_kind' => 'parent', 'sender_id' => $gone, 'body' => "ZZ $tag"]);
        Db::insert('ptm_bookings', ['ptm_id' => 0, 'teacher_id' => $staff['t'], 'slot_at' => '10:00:00', 'student_id' => $students['B'], 'parent_id' => $gone]);
        Guardian::unlink(['id' => $staff['ad'], 'name' => 'ZZ'], $gone, $students['B']);
        check('a parent left with no child is deleted', !Guardian::find($gone));
        check('their conversations go with them', !Db::value('SELECT 1 FROM chat_threads WHERE id = ?', [$th]) && !Db::value("SELECT 1 FROM chat_members WHERE member_kind = 'parent' AND member_id = ?", [$gone]));
        check('their meeting bookings go with them', !Db::value('SELECT 1 FROM ptm_bookings WHERE parent_id = ?', [$gone]));
    }
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($students as $id) {
        if (Ptm::ready()) {
            Db::run('DELETE FROM ptm_bookings WHERE student_id = ?', [$id]);
        }
        if (Chat::ready()) {
            Db::run('DELETE FROM chat_threads WHERE student_id = ?', [$id]);
        }
    }
    foreach ([$email, "zz.father.$tag@example.com", "zz.nobody.$tag@example.com", "zz.gone.$tag@example.com"] as $m) {
        Db::run('DELETE FROM parents WHERE email = ?', [$m]);
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$m]);
        Db::run('DELETE FROM otp_codes WHERE target = ?', [$m]);
        foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $m) . '.eml') ?: [] as $fl) {
            @unlink($fl);
        }
    }
    foreach ($tests as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM parent_students WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM teacher_feedback WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM student_attendance WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM quiz_attempts WHERE student_id = ?', [$id]);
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
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_pa_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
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
