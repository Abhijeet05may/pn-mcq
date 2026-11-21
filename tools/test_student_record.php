<?php
// A student's full record and who opened it (migration 068, decision F29):
// details are checked and saved; an admission number is made from the
// prefix, the year and a running number, and a typed one must be free;
// the photo is a real picture under the size, kept by our name, and opens
// for the admin, the student's teacher and the student only; the student
// corrects only address, school and class; the CSV import carries details
// and skips a row with a wrong one; opening a record is logged once per
// gap and read by the super admin only; old lines go; the download has the
// record and erasing empties it; the Privacy Policy says so.
//
//     php tools/test_student_record.php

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
function http(string $jar, string $p, ?array $post = null): array
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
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

check('migration 068 has run here', StudentRecord::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$jars = [];
$tmp = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'admission_prefix'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('admission_prefix', 'Z' . substr($TAG, 0, 5));
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$file = static function (string $name, string $bytes) use (&$tmp): CURLFile {
    $path = (string)tempnam(sys_get_temp_dir(), 'sr');
    file_put_contents($path, $bytes);
    $tmp[] = $path;
    return new CURLFile($path, '', $name);
};

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['su' => ROLE_SUPER, 'ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 'o' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_sr_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ sr $k", 'role' => $role]);
    }
    $admin = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ sr ad'];
    $b1 = Batch::save(['name' => "ZZ SR1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ SR2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['o'], 0);
    foreach (['A', 'B'] as $x) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZSR{$TAG}$x", 'name' => "ZZ Sr $x", 'batch_id' => $b1, 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    [$sA, $sB] = [$students['A'], $students['B']];
    $year = date('Y');
    $stem = 'Z' . substr($TAG, 0, 5) . '-' . $year . '-';

    // ---- details and admission numbers ---------------------------------------------------------------
    check('a wrong date of birth is refused', refused(fn() => StudentRecord::save($admin, $sA, ['dob' => date('Y-m-d')]), 'date of birth'));
    check('a wrong emergency mobile is refused', refused(fn() => StudentRecord::save($admin, $sA, ['emergency_phone' => '12345']), 'Emergency contact'));
    StudentRecord::save($admin, $sA, ['dob' => '2009-04-23', 'gender' => 'nonsense', 'address' => '  12  Park   Road ', 'school' => 'ZZ School', 'class_level' => 'Class 11',
        'admitted_on' => date('Y-m-d'), 'emergency_name' => 'Asha Devi', 'emergency_relation' => 'Mother', 'emergency_phone' => '9810000001']);
    $r = StudentRecord::of($sA);
    check('saved: details tidied, an unknown gender left empty', $r['dob'] === '2009-04-23' && $r['gender'] === null && $r['address'] === '12 Park Road' && $r['emergency_phone'] === '9810000001');
    check('an admission date with no number makes one from the prefix and year', $r['admission_no'] === $stem . '0001', (string)$r['admission_no']);
    StudentRecord::admit($sB);
    check('the next admission takes the next number', StudentRecord::of($sB)['admission_no'] === $stem . '0002' && StudentRecord::of($sB)['admitted_on'] === date('Y-m-d'));
    check('a typed number already taken is refused', refused(fn() => StudentRecord::save($admin, $sB, ['admission_no' => $stem . '0001']), 'already another'));
    StudentRecord::save($admin, $sA, array_merge(StudentRecord::of($sA), ['gender' => 'female']));
    check('saving again keeps the number', StudentRecord::of($sA)['admission_no'] === $stem . '0001' && StudentRecord::of($sA)['gender'] === 'female');

    // ---- the photo ----------------------------------------------------------------------------------
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'sr');
        $jars[] = $jar;
        $page = $k === 'su' ? 'super/login.php' : 'login.php';
        $h = http($jar, $page)['body'];
        http($jar, $page, ['_csrf' => csrf($h), 'username' => "zz_sr_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $ad = $sign('ad');
    $ed = http($ad, "admin/student_edit.php?id=$sA");
    check('the admin page has the details form', $ed['code'] === 200 && str_contains($ed['body'], 'Save details') && str_contains($ed['body'], $stem . '0001'));
    $tk = csrf($ed['body']);
    $base = ['_csrf' => $tk, 'action' => 'record', 'id' => (string)$sA, 'admission_no' => $stem . '0001', 'dob' => '2009-04-23'];
    http($ad, "admin/student_edit.php?id=$sA", $base + ['photo' => $file('me.png', 'not a picture')]);
    check('a "photo" that is not a picture is refused', StudentRecord::of($sA)['photo'] === null);
    http($ad, "admin/student_edit.php?id=$sA", $base + ['photo' => $file('me.png', $png . str_repeat("\0", StudentRecord::PHOTO_BYTES + 10))]);
    check('a photo over the size is refused', StudentRecord::of($sA)['photo'] === null);
    http($ad, "admin/student_edit.php?id=$sA", $base + ['photo' => $file('my face.png', $png)]);
    $photo = (string)StudentRecord::of($sA)['photo'];
    check('a photo is kept by our name', $photo !== '' && str_starts_with($photo, 'uploads/students/') && !str_contains($photo, 'face') && is_file(APP_ROOT . '/' . $photo));
    $ap = http($ad, "admin/student_photo.php?id=$sA");
    check('the admin opens it', $ap['code'] === 200 && str_starts_with($ap['type'], 'image/png'));
    $t = $sign('t');
    check('the student\'s teacher opens it, and sees it on the student page', http($t, "teacher/student_photo.php?id=$sA")['code'] === 200
        && str_contains(http($t, "teacher/student.php?id=$sA")['body'], 'teacher/student_photo.php?id=' . $sA));
    $o = $sign('o');
    check('another batch\'s teacher cannot', http($o, "teacher/student_photo.php?id=$sA")['code'] === 404);
    check('the uploads folder never serves it', in_array(http($o, $photo)['code'], [403, 404], true));
    $stA = (string)tempnam(sys_get_temp_dir(), 'sr');
    $jars[] = $stA;
    $l = http($stA, 'student/login.php')['body'];
    http($stA, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZSR{$TAG}A", 'password' => 'secret123']);
    check('the student opens their own', http($stA, 'student/photo.php')['code'] === 200);

    // ---- the student corrects their own ----------------------------------------------------------------
    $pf = http($stA, 'student/profile.php');
    check('the Profile shows the admission number and the form', str_contains($pf['body'], $stem . '0001') && str_contains($pf['body'], 'Address and school'));
    http($stA, 'student/profile.php', ['_csrf' => csrf($pf['body']), 'action' => 'record', 'address' => '7 New Street', 'school' => 'ZZ New School', 'class_level' => 'Class 12',
        'dob' => '2001-01-01', 'admission_no' => 'HACK-1']);
    $r = StudentRecord::of($sA);
    check('address, school and class change; nothing else does', $r['address'] === '7 New Street' && $r['school'] === 'ZZ New School' && $r['dob'] === '2009-04-23' && $r['admission_no'] === $stem . '0001');

    // ---- the CSV import -------------------------------------------------------------------------------
    $imp = http($ad, 'admin/student_import.php');
    $csv = "roll_no,name,dob,gender,school,class,admitted_on,emergency_phone\n"
        . "ZZSR{$TAG}C,ZZ Sr C,2010-02-02,male,ZZ School,Class 10," . date('Y-m-d') . ",9810000003\n"
        . "ZZSR{$TAG}D,ZZ Sr D,not-a-date,male,,,,\n";
    http($ad, 'admin/student_import.php', ['_csrf' => csrf($imp['body']), 'csv' => $file('list.csv', $csv)]);
    $students['C'] = $sC = (int)Db::value('SELECT id FROM students WHERE roll_no = ?', ["ZZSR{$TAG}C"]);
    $dId = (int)Db::value('SELECT id FROM students WHERE roll_no = ?', ["ZZSR{$TAG}D"]);
    if ($dId) {
        $students['D'] = $dId;
    }
    $rc = $sC ? StudentRecord::of($sC) : [];
    check('a row with details is imported with them and a number', $sC > 0 && ($rc['dob'] ?? '') === '2010-02-02' && ($rc['class_level'] ?? '') === 'Class 10' && ($rc['admission_no'] ?? '') === $stem . '0003');
    check('a row with a wrong detail is skipped whole', $dId === 0);

    // ---- who opened a record ----------------------------------------------------------------------------
    Db::run('DELETE FROM staff_data_views WHERE student_id IN (?, ?)', [$sA, $sB]);
    http($ad, "admin/student_edit.php?id=$sA");
    http($ad, "admin/student_edit.php?id=$sA");
    http($ad, "admin/student_view.php?id=$sA&part=1");
    http($t, "teacher/student.php?id=$sA");
    $rows = Db::all('SELECT staff_id, page FROM staff_data_views WHERE student_id = ? ORDER BY id', [$sA]);
    $pages = array_map(static fn($r) => $r['staff_id'] . ':' . $r['page'], $rows);
    check('each opening is noted, once per page in the gap', $pages === [$staff['ad'] . ':admin/student_edit.php', $staff['ad'] . ':admin/student_view.php', $staff['t'] . ':teacher/student.php'], json_encode($pages));
    $su = $sign('su');
    $dv = http($su, 'superadmin/data_views.php?q=' . urlencode("ZZSR{$TAG}A"));
    check('the super admin reads it', $dv['code'] === 200 && str_contains($dv['body'], 'ZZ sr t') && str_contains($dv['body'], 'Student page (teacher)'));
    check('an admin cannot open that page', http($ad, 'super/data_views.php')['code'] !== 200 || !str_contains(http($ad, 'super/data_views.php')['body'], 'Who opened records'));
    Db::insert('staff_data_views', ['staff_id' => $staff['ad'], 'student_id' => $sA, 'page' => 'admin/student_edit.php', 'viewed_at' => date('Y-m-d H:i:s', strtotime('-' . (Privacy::DATA_VIEW_MONTHS + 1) . ' months'))]);
    $gone = StudentRecord::purgeViews(date('Y-m-d H:i:s', strtotime('-' . Privacy::DATA_VIEW_MONTHS . ' months')));
    check('lines past the period are deleted, newer ones stay', $gone >= 1 && (int)Db::value('SELECT COUNT(*) FROM staff_data_views WHERE student_id = ?', [$sA]) === 3);

    // ---- data rights ----------------------------------------------------------------------------------------
    $export = MyData::export($sA)['record'] ?? [];
    check('the data download has the record', ($export['school'] ?? '') === 'ZZ New School' && ($export['admission_no'] ?? '') === $stem . '0001');
    check('the Privacy Policy names the record and the log', str_contains(http($stA, 'privacy.php')['body'], 'never keep an Aadhaar'));
    MyData::erase($sA);
    $r = StudentRecord::of($sA);
    check('erasing empties the record and deletes the photo', $r['dob'] === null && $r['photo'] === null && $r['admission_no'] === null && !is_file(APP_ROOT . '/' . $photo));
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($students as $id) {
        $p = Db::value('SELECT photo FROM students WHERE id = ?', [$id]);
        if ($p) {
            @unlink(APP_ROOT . '/' . $p);
        }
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
        Db::run('DELETE FROM staff_data_views WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_sr_{$k}_$tag"]);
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
