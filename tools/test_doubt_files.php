<?php
// Doubts with pictures, doubts about a subject, and replies with files and
// a video link (migration 067, decisions F43, F44): a student of a batch
// asks about a subject with a photo; the type is taken from the content and
// more than three files are refused; a student in no batch cannot ask
// without a question; the doubt reaches the teacher of that subject only;
// each file opens only for the student, their teacher and the admin, never
// from the uploads folder; the reply carries a PDF and an https link (any
// other link refused); the student marks it clear; the teacher sees their
// count; the data download names the files and erasing deletes them; the
// Privacy Policy names them. Removes everything it made.
//
//     php tools/test_doubt_files.php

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
/** $post: an array (form fields, CURLFile values for files) or null. */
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

check('migration 067 has run here', Doubts::filesReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$subjects = [];
$jars = [];
$tmp = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_doubts'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_doubts', '1');
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$file = static function (string $name, string $bytes) use (&$tmp): CURLFile {
    $path = (string)tempnam(sys_get_temp_dir(), 'df');
    file_put_contents($path, $bytes);
    $tmp[] = $path;
    return new CURLFile($path, '', $name);
};
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't1' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_df_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ df $k", 'role' => $role]);
    }
    $subjects[] = $sj1 = Db::insert('subjects', ['name' => "ZZ Subject one $tag"]);
    $subjects[] = $sj2 = Db::insert('subjects', ['name' => "ZZ Subject two $tag"]);
    $b1 = Batch::save(['name' => "ZZ DF1 $tag", 'is_active' => 1]);
    $batches[] = $b1;
    Batch::addTeacher($b1, $staff['t1'], $sj1);
    Batch::addTeacher($b1, $staff['t2'], $sj2);
    $students['A'] = Student::save(0, ['roll_no' => "ZZDF{$TAG}A", 'name' => 'ZZ Df A', 'batch_id' => $b1, 'is_active' => 1], 'secret123');
    $students['G'] = Student::save(0, ['roll_no' => "ZZDF{$TAG}G", 'name' => 'ZZ Df G', 'is_active' => 1], 'secret123');
    foreach ($students as $id) {
        consent_ok($id);
    }
    access_open();
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'df');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_df_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $student = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'df');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZDF$TAG$x", 'password' => 'secret123']);
        return $jar;
    };

    // ---- asking --------------------------------------------------------------------------------
    $a = $student('A');
    $p = http($a, 'student/doubts.php');
    check('a student of a batch is offered a doubt about a subject', $p['code'] === 200 && str_contains($p['body'], 'name="subject_id"') && str_contains($p['body'], "ZZ Subject one $tag"));
    $tk = csrf($p['body']);
    http($a, 'student/doubts.php', ['_csrf' => $tk, 'subject_id' => (string)$sj1, 'body' => 'Not a picture at all', 'files[0]' => $file('fake.png', 'just some text')]);
    check('a "picture" that is not one is refused', !Db::value('SELECT 1 FROM doubts WHERE student_id = ?', [$students['A']]));
    $four = [];
    for ($i = 0; $i < 4; $i++) {
        $four["files[$i]"] = $file("p$i.png", $png);
    }
    http($a, 'student/doubts.php', ['_csrf' => $tk, 'subject_id' => (string)$sj1, 'body' => 'Four pictures here'] + $four);
    check('more than three files are refused', !Db::value('SELECT 1 FROM doubts WHERE student_id = ?', [$students['A']]));
    http($a, 'student/doubts.php', ['_csrf' => $tk, 'subject_id' => (string)$sj1, 'body' => "Why is the normal force not mg here $tag", 'files[0]' => $file('my working.png', $png)]);
    $d = Db::one('SELECT * FROM doubts WHERE student_id = ?', [$students['A']]);
    $files = $d ? Doubts::files($d['files']) : [];
    check('asked: no question, the subject, one picture kept by our name', $d && $d['question_id'] === null && (int)$d['subject_id'] === $sj1 && count($files) === 1
        && $files[0]['ext'] === 'png' && $files[0]['name'] === 'my working.png' && !str_contains($files[0]['path'], 'working') && is_file(APP_ROOT . '/' . $files[0]['path']));
    $g = $student('G');
    $pg = http($g, 'student/doubts.php');
    check('a student in no batch is not offered it', !str_contains($pg['body'], 'name="subject_id"'));
    http($g, 'student/doubts.php', ['_csrf' => csrf($pg['body']), 'subject_id' => (string)$sj1, 'body' => 'Trying without a batch']);
    check('and cannot post it', !Db::value('SELECT 1 FROM doubts WHERE student_id = ?', [$students['G']]));

    // ---- who sees it -----------------------------------------------------------------------------
    $id = (int)$d['id'];
    check('the subject\'s teacher sees it; the other subject\'s does not', Teacher::seesDoubt($staff['t1'], $id) && !Teacher::seesDoubt($staff['t2'], $id));
    $t1 = $sign('t1');
    $tp = http($t1, 'teacher/doubts.php');
    check('the teacher\'s page shows it, not about a test question, with the file', str_contains($tp['body'], "normal force not mg here $tag") && str_contains($tp['body'], 'not about a test question')
        && str_contains($tp['body'], 'teacher/doubt_file.php?d=' . $id));
    $tf = http($t1, "teacher/doubt_file.php?d=$id&w=ask&i=0");
    check('the teacher opens the picture', $tf['code'] === 200 && str_starts_with($tf['type'], 'image/png') && $tf['body'] === $png);
    $t2 = $sign('t2');
    check('the other teacher cannot', http($t2, "teacher/doubt_file.php?d=$id&w=ask&i=0")['code'] === 404);
    check('the student opens their own picture', http($a, "student/doubt_file.php?d=$id&w=ask&i=0")['code'] === 200);
    check('another student cannot', http($g, "student/doubt_file.php?d=$id&w=ask&i=0")['code'] === 404);
    check('the uploads folder never serves it', in_array(http($g, $files[0]['path'])['code'], [403, 404], true));

    // ---- the reply ----------------------------------------------------------------------------------
    http($t1, 'teacher/doubts.php', ['_csrf' => csrf($tp['body']), 'id' => (string)$id, 'action' => 'reply', 'reply' => 'See the picture', 'reply_link' => 'javascript:alert(1)']);
    check('a link that is not https is refused', Db::value('SELECT status FROM doubts WHERE id = ?', [$id]) === 'open');
    http($t1, 'teacher/doubts.php', ['_csrf' => csrf($tp['body']), 'id' => (string)$id, 'action' => 'reply', 'reply' => "Draw the free body diagram $tag",
        'reply_link' => 'https://www.youtube.com/watch?v=zz' . $tag, 'files[0]' => $file('solution.pdf', $pdf)]);
    $d = Db::one('SELECT * FROM doubts WHERE id = ?', [$id]);
    $rf = Doubts::files($d['reply_files']);
    check('replied with a PDF and the link', $d['status'] === 'answered' && count($rf) === 1 && $rf[0]['ext'] === 'pdf' && str_starts_with((string)$d['reply_link'], 'https://www.youtube.com/')
        && (int)$d['replied_by_id'] === $staff['t1']);
    $sp = http($a, 'student/doubts.php');
    check('the student sees the reply, its file and the video, as from "Teacher"', str_contains($sp['body'], "free body diagram $tag") && str_contains($sp['body'], 'Watch the explanation')
        && str_contains($sp['body'], 'w=reply') && !str_contains($sp['body'], 'ZZ df t1'));
    $sf = http($a, "student/doubt_file.php?d=$id&w=reply&i=0");
    check('and opens the reply\'s PDF', $sf['code'] === 200 && str_starts_with($sf['type'], 'application/pdf'));
    $ad = $sign('ad');
    $ap = http($ad, 'admin/doubts.php?status=all');
    check('the admin sees it, with both files', str_contains($ap['body'], "normal force not mg here $tag") && str_contains($ap['body'], 'admin/doubt_file.php?d=' . $id . '&amp;w=reply'));
    check('and opens them', http($ad, "admin/doubt_file.php?d=$id&w=ask&i=0")['code'] === 200);
    check('the teacher\'s own count', Doubts::mine($staff['t1'])['answered'] === 1);

    // ---- clear, data, erase -------------------------------------------------------------------------
    http($a, 'student/doubts.php', ['_csrf' => csrf($sp['body']), 'action' => 'resolve', 'id' => (string)$id]);
    $d = Db::one('SELECT * FROM doubts WHERE id = ?', [$id]);
    check('the student marks it clear', $d['status'] === 'closed' && $d['resolved_at'] !== null && str_contains(http($a, 'student/doubts.php')['body'], 'Clear'));
    $export = MyData::export($students['A'])['doubts'] ?? [];
    check('the data download names the files', ($export[0]['files'] ?? []) === ['my working.png'] && ($export[0]['reply_files'] ?? []) === ['solution.pdf']);
    check('the Privacy Policy names doubt pictures', str_contains(http($a, 'privacy.php')['body'], 'with any photo or PDF you add'));
    $paths = array_map(static fn($f) => APP_ROOT . '/' . $f['path'], array_merge(Doubts::files($d['files']), Doubts::files($d['reply_files'])));
    MyData::erase($students['A']);
    check('erasing the account deletes the doubt and its files', !Db::value('SELECT 1 FROM doubts WHERE id = ?', [$id]) && !array_filter($paths, 'is_file'));
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($students as $id) {
        foreach (Db::all('SELECT files, reply_files FROM doubts WHERE student_id = ?', [$id]) as $r) {
            foreach (array_merge(Doubts::files($r['files']), Doubts::files($r['reply_files'])) as $f) {
                @unlink(APP_ROOT . '/' . $f['path']);
            }
        }
        Db::run('DELETE FROM doubts WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'mail_optouts'] as $tb) {
            try {
                Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
            } catch (PDOException $e) {
                // mail_optouts is keyed by email, not student.
            }
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($subjects as $id) {
        Db::run('DELETE FROM subjects WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_df_{$k}_$tag"]);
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
