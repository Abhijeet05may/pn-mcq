<?php
// Homework (migration 048, Phase 2.2, decision F19): a teacher sets work for
// their own batch only; only that batch's students see it and its sheet; a
// student hands in a PDF (a file that only claims to be a picture is
// refused); another batch's teacher sees nothing; the teacher checks with
// marks (never above the most) and a word, or sends it back to do again;
// checked work is not handed in again; late work is refused or marked late
// as set; the admin reads it; the data download and erasing carry it; the
// Control Panel and Control access switches close it. Removes every row and
// file it made, and puts settings back.
//
//     php tools/test_homework.php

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
    if (is_array($post) && !array_filter($post, static fn($v) => $v instanceof CURLFile)) {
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
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}

check('migration 048 has run here', Homework::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_homework'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_homework', '1');
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$pdf = sys_get_temp_dir() . "/zz_hw_$tag.pdf";
file_put_contents($pdf, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
$fake = sys_get_temp_dir() . "/zz_hw_$tag.txt";
file_put_contents($fake, "not a picture at all\n");

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_hw_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ hw $k", 'role' => $role]);
    }
    $b1 = Batch::save(['name' => "ZZ HW1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ HW2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['t2'], 0);
    $mkS = static function (string $x, int $b) use ($TAG, &$students): int {
        $id = Student::save(0, ['roll_no' => "ZZHW$TAG$x", 'name' => "ZZ Hw $x", 'batch_id' => $b, 'is_active' => 1], 'secret123');
        consent_ok($id);
        $students[] = $id;
        return $id;
    };
    $s1 = $mkS('A', $b1);
    $s2 = $mkS('B', $b2);

    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'hw');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_hw_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $student = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'hw');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZHW$TAG$x", 'password' => 'secret123']);
        return $jar;
    };
    $due = date('Y-m-d\TH:i', strtotime('+2 days'));

    // ---- the teacher sets work ----------------------------------------------------------
    $t = $sign('t');
    $p = http($t, 'teacher/homework.php');
    check('the teacher\'s page offers their own batch only', $p['code'] === 200 && str_contains($p['body'], "ZZ HW1 $tag") && !str_contains($p['body'], "ZZ HW2 $tag"));
    http($t, 'teacher/homework.php', ['_csrf' => csrf($p['body']), 'action' => 'save', 'batch_id' => $b2, 'title' => "Wrong batch $tag", 'due' => $due]);
    check('work for another batch is refused', !Db::value('SELECT 1 FROM homework WHERE title = ?', ["Wrong batch $tag"]));
    http($t, 'teacher/homework.php', ['_csrf' => csrf($p['body']), 'action' => 'save', 'batch_id' => $b1, 'title' => "Ex 3.1 $tag",
        'instructions' => 'Questions 1 to 10', 'due' => $due, 'max_marks' => '10', 'sheet' => new CURLFile($pdf, 'application/pdf', 'sheet.pdf')]);
    $hw = Db::one('SELECT * FROM homework WHERE title = ?', ["Ex 3.1 $tag"]);
    check('it is saved for that batch with its sheet and marks', $hw && (int)$hw['batch_id'] === $b1 && (int)$hw['created_by_id'] === $staff['t']
        && $hw['file_ext'] === 'pdf' && (float)$hw['max_marks'] === 10.0 && (int)$hw['allow_late'] === 0 && is_file(APP_ROOT . '/' . $hw['file_path']));
    $hid = (int)$hw['id'];

    // ---- students ---------------------------------------------------------------------------
    $sa = $student('A');
    $sb = $student('B');
    $pa = http($sa, 'student/homework.php');
    check('the batch\'s student sees it, and Homework in the menu', $pa['code'] === 200 && str_contains($pa['body'], "Ex 3.1 $tag") && str_contains($pa['body'], 'student/homework.php'));
    check('the card says how to hand it in, and one piece to do opens by itself (2.10.4)', str_contains($pa['body'], 'Hand in ›') && (bool)preg_match('/<details class="s-card hw" id="hw' . $hid . '"\s+open>/', $pa['body']));
    $pb = http($sb, 'student/homework.php');
    check('another batch\'s student does not',$pb['code'] === 200 && !str_contains($pb['body'], "Ex 3.1 $tag"));
    $sheet = http($sa, "student/homework_file.php?h=$hid");
    check('the student opens the sheet', $sheet['code'] === 200 && str_starts_with($sheet['body'], '%PDF'));
    check('another batch\'s student cannot', http($sb, "student/homework_file.php?h=$hid")['code'] === 404);

    http($sa, 'student/homework.php', ['_csrf' => csrf($pa['body']), 'homework_id' => $hid, 'files[0]' => new CURLFile($fake, 'image/jpeg', 'photo.jpg')]);
    check('a file that only claims to be a picture is refused', !Db::value('SELECT 1 FROM homework_submissions WHERE homework_id = ?', [$hid]));
    http($sb, 'student/homework.php', ['_csrf' => csrf($pb['body']), 'homework_id' => $hid, 'body' => 'from B']);
    check('another batch\'s student cannot hand it in', !Db::value('SELECT 1 FROM homework_submissions WHERE homework_id = ? AND student_id = ?', [$hid, $s2]));
    $handed = http($sa, 'student/homework.php', ['_csrf' => csrf($pa['body']), 'homework_id' => $hid, 'body' => 'My working', 'files[0]' => new CURLFile($pdf, 'application/pdf', 'my work.pdf')]);
    check('handing in says so inside the card (2.10.4)', (bool)preg_match('/^Location: [^\r\n]*done=1/mi', $handed['head'])
        && str_contains(http($sa, 'student/homework.php?id=' . $hid . '&done=1')['body'], 'Handed in. Your teacher will check it'));
    $sub =Homework::submission((int)Db::value('SELECT id FROM homework_submissions WHERE homework_id = ? AND student_id = ?', [$hid, $s1]));
    check('the student hands in a PDF and a written answer', $sub && $sub['status'] === 'submitted' && (int)$sub['is_late'] === 0 && $sub['body'] === 'My working'
        && count($sub['files']) === 1 && $sub['files'][0]['name'] === 'my work.pdf' && is_file(APP_ROOT . '/' . $sub['files'][0]['path']));
    $subId = (int)$sub['id'];
    check('the student opens their own file', str_starts_with(http($sa, "student/homework_file.php?s=$subId&i=0")['body'], '%PDF'));
    check('another student cannot open it', http($sb, "student/homework_file.php?s=$subId&i=0")['code'] === 404);
    check('the teacher\'s bell lists it', (bool)array_filter(Homework::waitingForTeacher($staff['t']), static fn($r) => (int)$r['id'] === $subId));

    // ---- teachers check ---------------------------------------------------------------------
    $t2 = $sign('t2');
    check('another batch\'s teacher cannot open it', http($t2, "teacher/homework_view.php?id=$hid")['code'] === 302
        && http($t2, "teacher/homework_file.php?s=$subId&i=0")['code'] === 404);
    $v = http($t, "teacher/homework_view.php?id=$hid");
    check('the teacher sees the batch with who handed in', $v['code'] === 200 && str_contains($v['body'], 'ZZ Hw A') && str_contains($v['body'], 'my work.pdf')
        && !str_contains($v['body'], 'ZZ Hw B'));
    check('the teacher opens the work', str_starts_with(http($t, "teacher/homework_file.php?s=$subId&i=0")['body'], '%PDF'));
    http($t, 'teacher/homework_view.php', ['_csrf' => csrf($v['body']), 'homework_id' => $hid, 'submission_id' => $subId, 'status' => 'checked', 'marks' => '12']);
    check('marks above the most are refused', Db::value('SELECT status FROM homework_submissions WHERE id = ?', [$subId]) === 'submitted');
    http($t, 'teacher/homework_view.php', ['_csrf' => csrf($v['body']), 'homework_id' => $hid, 'submission_id' => $subId, 'status' => 'redo', 'feedback' => '']);
    check('do again needs a word', Db::value('SELECT status FROM homework_submissions WHERE id = ?', [$subId]) === 'submitted');
    http($t, 'teacher/homework_view.php', ['_csrf' => csrf($v['body']), 'homework_id' => $hid, 'submission_id' => $subId, 'status' => 'redo', 'feedback' => 'Show the units']);
    check('sent back to do again', Db::value('SELECT status FROM homework_submissions WHERE id = ?', [$subId]) === 'redo');
    $pa = http($sa, 'student/homework.php');
    check('the student reads the word and may hand in again', str_contains($pa['body'], 'Show the units') && str_contains($pa['body'], 'Hand in again'));
    $oldFile = APP_ROOT . '/' . $sub['files'][0]['path'];
    http($sa, 'student/homework.php', ['_csrf' => csrf($pa['body']), 'homework_id' => $hid, 'body' => 'With units', 'files[0]' => new CURLFile($pdf, 'application/pdf', 'again.pdf')]);
    $sub = Homework::submission($subId);
    clearstatcache();
    check('handed in again: new file replaces the old', $sub['status'] === 'submitted' && $sub['files'][0]['name'] === 'again.pdf' && !is_file($oldFile));
    http($t, 'teacher/homework_view.php', ['_csrf' => csrf($v['body']), 'homework_id' => $hid, 'submission_id' => $subId, 'status' => 'checked', 'marks' => '8', 'feedback' => 'Good']);
    $row = Db::one('SELECT * FROM homework_submissions WHERE id = ?', [$subId]);
    check('checked with marks and who checked', $row['status'] === 'checked' && (float)$row['marks'] === 8.0 && (int)$row['checked_by_id'] === $staff['t']);
    $pa = http($sa, 'student/homework.php');
    check('the student sees 8 / 10 and no form', str_contains($pa['body'], '8 / 10') && !str_contains($pa['body'], 'Hand in again'));
    http($sa, 'student/homework.php', ['_csrf' => csrf($pa['body']), 'homework_id' => $hid, 'body' => 'sneaky']);
    check('checked work is not handed in again', Db::value('SELECT body FROM homework_submissions WHERE id = ?', [$subId]) === 'With units');

    // ---- late work ----------------------------------------------------------------------------
    $h2 = Homework::create(['id' => $staff['t']], ['batch_id' => $b1, 'title' => "Late one $tag", 'due' => date('Y-m-d\TH:i', strtotime('-1 hour')), 'allow_late' => 0], null);
    http($sa, 'student/homework.php', ['_csrf' => csrf($pa['body']), 'homework_id' => $h2, 'body' => 'late']);
    check('past due with late off: refused', !Db::value('SELECT 1 FROM homework_submissions WHERE homework_id = ?', [$h2]));
    Homework::update($staff['t'], $h2, ['title' => "Late one $tag", 'due' => date('Y-m-d\TH:i', strtotime('-1 hour')), 'allow_late' => 1]);
    http($sa, 'student/homework.php', ['_csrf' => csrf($pa['body']), 'homework_id' => $h2, 'body' => 'late']);
    check('past due with late on: kept, marked late', (int)Db::value('SELECT is_late FROM homework_submissions WHERE homework_id = ?', [$h2]) === 1);

    // ---- the admin reads -------------------------------------------------------------------
    $ad = $sign('ad');
    $al = http($ad, 'admin/homework.php');
    check('the admin sees every batch\'s homework', $al['code'] === 200 && str_contains($al['body'], "Ex 3.1 $tag") && str_contains($al['body'], "Late one $tag"));
    $ao = http($ad, "admin/homework.php?id=$hid");
    check('and opens one with the work and marks', $ao['code'] === 200 && str_contains($ao['body'], 'again.pdf') && str_contains($ao['body'], 'Good'));
    check('and its files', str_starts_with(http($ad, "admin/homework_file.php?s=$subId&i=0")['body'], '%PDF'));

    // ---- changing and deleting -------------------------------------------------------------
    try {
        Homework::delete($staff['t2'], $hid);
        check('another teacher cannot delete it', false);
    } catch (InvalidArgumentException $e) {
        check('another teacher cannot delete it', (bool)Db::value('SELECT 1 FROM homework WHERE id = ?', [$hid]));
    }

    // ---- the student's data -----------------------------------------------------------------
    $exp = MyData::export($s1);
    check('the data download lists the homework, without a staff name', count($exp['homework'] ?? []) === 2 && !str_contains(json_encode($exp['homework']), 'ZZ hw t'));
    $file = APP_ROOT . '/' . Homework::submission($subId)['files'][0]['path'];
    Homework::erase($s1);
    clearstatcache();
    check('erasing removes the work and its files', !Db::value('SELECT 1 FROM homework_submissions WHERE student_id = ?', [$s1]) && !is_file($file));

    $sheetFile = APP_ROOT . '/' . $hw['file_path'];
    $p = http($t, 'teacher/homework.php');
    http($t, 'teacher/homework.php', ['_csrf' => csrf($p['body']), 'action' => 'delete', 'id' => $hid]);
    clearstatcache();
    check('the teacher deletes their own, with its sheet', !Db::value('SELECT 1 FROM homework WHERE id = ?', [$hid]) && !is_file($sheetFile));

    // ---- switches ------------------------------------------------------------------------------
    set_setting('feature_homework', '0');
    check('Control Panel off: the pages are not there', http($t, 'teacher/homework.php')['code'] === 404 && http($sa, 'student/homework.php')['code'] === 404
        && http($ad, 'admin/homework.php')['code'] === 404);
    check('and the student menu drops it', !str_contains(http($sa, 'student/home.php')['body'], 'student/homework.php'));
    set_setting('feature_homework', '1');
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.homework' => false], ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    check('Control access locks it for teachers: 403', http($t, 'teacher/homework.php')['code'] === 403);
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach (Db::all('SELECT id, created_by_id FROM homework WHERE title LIKE ?', ["% $tag"]) as $h) {
        Homework::delete((int)$h['created_by_id'], (int)$h['id']);
    }
    foreach ($students as $id) {
        Homework::erase($id);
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
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_hw_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'test'");
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
    @unlink($pdf);
    @unlink($fake);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
