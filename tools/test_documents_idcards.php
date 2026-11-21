<?php
// A student's documents and ID cards (migration 069, Phase 11.2): staff add
// a document (a real PDF or picture, our own name), refuse an identity
// number in its title, mark it checked and delete it (the file goes); each
// is a Staff activity line; the document opens for the admin of the
// student's branch, the student and their parent only, never from the
// uploads folder; the data download lists it and erasing deletes it; ID
// cards print for a batch with the photo or initials, the admission number,
// the last day and the emergency number, only for the admin's batches, and
// the print is logged. Removes everything it made.
//
//     php tools/test_documents_idcards.php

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

check('migration 069 has run here', StudentDocs::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$branches = [];
$parents = [];
$jars = [];
$tmp = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'branches_enabled', 'feature_branches', 'feature_parents'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_parents', '1');
$pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$file = static function (string $name, string $bytes) use (&$tmp): CURLFile {
    $path = (string)tempnam(sys_get_temp_dir(), 'dc');
    file_put_contents($path, $bytes);
    $tmp[] = $path;
    return new CURLFile($path, '', $name);
};

try {
    foreach (['ad' => ROLE_ADMIN, 'ad2' => ROLE_ADMIN] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_dc_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ dc $k", 'role' => $role]);
    }
    $admin = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ dc ad'];
    $branches[] = $brA = Branch::save(['name' => "ZZ DC A $tag", 'is_active' => 1]);
    $branches[] = $brB = Branch::save(['name' => "ZZ DC B $tag", 'is_active' => 1]);
    set_setting('branches_enabled', '1');
    set_setting('feature_branches', '1');
    Branch::setStaff($staff['ad2'], [$brB]);
    $b1 = Batch::save(['name' => "ZZ DC1 $tag", 'is_active' => 1, 'branch_id' => $brA]);
    $batches[] = $b1;
    foreach (['A', 'B'] as $x) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZDC{$TAG}$x", 'name' => "ZZ Dc $x", 'batch_id' => $b1, 'is_active' => 1, 'branch_id' => $brA], 'secret123');
        consent_ok($students[$x]);
    }
    [$sA, $sB] = [$students['A'], $students['B']];
    StudentRecord::save($admin, $sA, ['admitted_on' => date('Y-m-d'), 'emergency_phone' => '9810000009']);

    // ---- documents ----------------------------------------------------------------------------------
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'dc');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_dc_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $ad = $sign('ad');
    $ed = http($ad, "admin/student_edit.php?id=$sA");
    check('the student page has the Documents panel', str_contains($ed['body'], 'id="documents"') && str_contains($ed['body'], 'Birth certificate'));
    $tk = csrf($ed['body']);
    $post = static fn(array $f) => http($ad, "admin/student_edit.php?id=$sA", $f + ['_csrf' => $tk, 'id' => (string)$sA]);
    $post(['action' => 'doc_add', 'kind' => 'photo_id', 'title' => 'Aadhaar 1234 5678 9012', 'file' => $file('id.png', $png)]);
    check('an identity number in a title is refused', !StudentDocs::of($sA));
    $post(['action' => 'doc_add', 'kind' => 'marksheet', 'title' => 'Class 10 marksheet', 'file' => $file('marks.pdf', 'not a pdf at all')]);
    check('a file that is not a PDF or picture is refused', !StudentDocs::of($sA));
    $post(['action' => 'doc_add', 'kind' => 'marksheet', 'title' => 'Class 10 marksheet', 'file' => $file('my marks.pdf', $pdf)]);
    $docs = StudentDocs::of($sA);
    $d = $docs[0] ?? null;
    check('added: our own file name, the kind and who added it', $d && $d['kind'] === 'marksheet' && $d['file_ext'] === 'pdf' && !str_contains((string)$d['file_path'], 'marks')
        && (int)$d['uploaded_by'] === $staff['ad'] && is_file(APP_ROOT . '/' . $d['file_path']));
    $did = (int)$d['id'];
    $post(['action' => 'doc_verify', 'doc_id' => (string)$did]);
    check('marked checked, with who', (int)StudentDocs::find($did)['verified_by'] === $staff['ad']);
    check('each step is in Staff activity', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'document.add' AND staff_id = ?", [$staff['ad']])
        && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'document.verify' AND staff_id = ?", [$staff['ad']]));
    $edB = http($ad, "admin/student_edit.php?id=$sB");
    http($ad, "admin/student_edit.php?id=$sB", ['_csrf' => csrf($edB['body']), 'id' => (string)$sB, 'action' => 'doc_delete', 'doc_id' => (string)$did]);
    check('another student\'s page cannot delete it', StudentDocs::find($did) !== null);
    $ap = http($ad, "admin/student_doc.php?id=$did");
    check('the admin opens it', $ap['code'] === 200 && str_starts_with($ap['type'], 'application/pdf'));
    $ad2 = $sign('ad2');
    check('an admin of another branch cannot', http($ad2, "admin/student_doc.php?id=$did")['code'] === 404);
    check('the uploads folder never serves it', in_array(http($ad2, (string)$d['file_path'])['code'], [403, 404], true));

    $st = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'dc');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZDC$TAG$x", 'password' => 'secret123']);
        return $jar;
    };
    $ja = $st('A');
    check('the student sees it on the Profile and opens it', str_contains(http($ja, 'student/profile.php')['body'], 'Class 10 marksheet') && http($ja, "student/document.php?id=$did")['code'] === 200);
    $jb = $st('B');
    check('another student cannot', http($jb, "student/document.php?id=$did")['code'] === 404);
    $parents[] = Guardian::link($admin, $sA, ['name' => 'ZZ Dc Parent', 'email' => "zz-dc-$tag@example.com", 'relation' => 'mother']);
    $pid = (int)Db::value('SELECT parent_id FROM parent_students WHERE student_id = ?', [$sA]);
    if ($pid) {
        $parents = [$pid];
    }
    check('the parent may open their child\'s document; nobody else\'s', $pid > 0 && (bool)Guardian::child($pid, $sA) && !Guardian::child($pid, $sB));

    // ---- ID cards ----------------------------------------------------------------------------------
    $page = http($ad, "admin/id_cards.php?batch=$b1");
    check('the ID card page lists the batch\'s students', $page['code'] === 200 && str_contains($page['body'], 'ZZ Dc A') && str_contains($page['body'], 'ZZ Dc B'));
    $valid = date('Y-m-d', strtotime('+200 days'));
    $print = http($ad, "admin/id_cards.php?batch=$b1&print=1&valid=$valid&s[]=$sA");
    $adm = (string)StudentRecord::of($sA)['admission_no'];
    check('the printed card has the student, admission number, last day and emergency number', $print['code'] === 200 && str_contains($print['body'], 'ZZ Dc A')
        && !str_contains($print['body'], 'ZZ Dc B') && str_contains($print['body'], $adm) && str_contains($print['body'], date('j M Y', strtotime($valid))) && str_contains($print['body'], '9810000009'));
    check('without a photo, the initials', str_contains($print['body'], '>ZD<'));
    check('the print is in Staff activity', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'idcards.print' AND staff_id = ?", [$staff['ad']]));
    $p2 = http($ad2, "admin/id_cards.php?batch=$b1&print=1&valid=$valid");
    check('an admin of another branch cannot print it', !str_contains($p2['body'], 'ZZ Dc A'));

    // ---- delete, data, erase -----------------------------------------------------------------------
    $path = APP_ROOT . '/' . $d['file_path'];
    StudentDocs::delete($admin, $did);
    check('deleting removes the row and the file', StudentDocs::find($did) === null && !is_file($path));
    $id2 = StudentDocs::add($admin, $sA, 'birth', '', ['name' => 'b.pdf', 'tmp_name' => (function () use ($pdf, &$tmp) { $p = (string)tempnam(sys_get_temp_dir(), 'dc'); file_put_contents($p, $pdf); $tmp[] = $p; return $p; })(), 'error' => UPLOAD_ERR_OK, 'size' => strlen($pdf)]);
    check('an empty title takes the kind\'s name', (string)StudentDocs::find($id2)['title'] === 'Birth certificate');
    check('the data download lists documents', (MyData::export($sA)['documents'][0]['kind'] ?? '') === 'Birth certificate');
    $p2path = APP_ROOT . '/' . StudentDocs::find($id2)['file_path'];
    MyData::erase($sA);
    check('erasing the account deletes documents and files', !StudentDocs::of($sA) && !is_file($p2path));
} finally {
    foreach ($parents as $pid) {
        Db::run('DELETE FROM parent_students WHERE parent_id = ?', [$pid]);
        Db::run('DELETE FROM parents WHERE id = ?', [$pid]);
    }
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', ["zz-dc-$tag@example.com"]);
    foreach ($students as $id) {
        StudentDocs::erase($id);
        $p = Db::value('SELECT photo FROM students WHERE id = ?', [$id]);
        if ($p) {
            @unlink(APP_ROOT . '/' . $p);
        }
        Db::run('DELETE FROM staff_data_views WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'parent_students'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_data_views WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_dc_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($branches as $id) {
        Db::run('DELETE FROM branches WHERE id = ?', [$id]);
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
