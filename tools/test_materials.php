<?php
// Study material and its review (migration 047, Phase 2.1, decision F26):
// a teacher uploads a DPP for their batch; it waits for review and no
// student sees it; an editor approves it and only that batch's students
// see it, from its time; a file sent back needs a reason, which the
// teacher reads; a teacher deletes only their own unapproved upload and
// opens only their own file; "publish without review" skips the queue.
// Removes every row and file it made, and puts settings back.
//
//     php tools/test_materials.php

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
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}

check('migration 047 has run here', Notes::materialsReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$folders = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'notes_enabled', 'student_login'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('notes_enabled', '1');
set_setting('student_login', 'optional');
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$pdf = sys_get_temp_dir() . "/zz_mat_$tag.pdf";
file_put_contents($pdf, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ed' => ROLE_EDITOR, 't' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_mt_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ mt $k", 'role' => $role]);
    }
    $sec = Notes::saveClass(0, ['name' => "ZZ Sec $tag", 'is_active' => 1]);
    $cat = Notes::saveSubject(0, ['section_id' => $sec, 'name' => "ZZ Cat $tag", 'colour' => 'blue', 'is_active' => 1]);
    $chap = Notes::saveChapter(0, ['category_id' => $cat, 'name' => "ZZ Chap $tag", 'is_active' => 1]);
    $folders = [$chap, $cat, $sec];
    $b1 = Batch::save(['name' => "ZZ MT1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ MT2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['t2'], 0);
    $mkS = static function (string $x, int $b) use ($TAG, &$students): int {
        $id = Student::save(0, ['roll_no' => "ZZMT$TAG$x", 'name' => "ZZ Mt $x", 'batch_id' => $b, 'is_active' => 1], 'secret123');
        consent_ok($id);
        $students[] = $id;
        return $id;
    };
    $s1 = $mkS('A', $b1);
    $s2 = $mkS('B', $b2);

    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'mt');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_mt_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $student = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'mt');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZMT$TAG$x", 'password' => 'secret123']);
        return $jar;
    };

    // ---- the teacher uploads -------------------------------------------------------------
    $t = $sign('t');
    check('a teacher\'s uploads are off until the admin opens them (090)', http($t, 'teacher/materials.php')['code'] === 403);
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.materials' => true], ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    $p = http($t, 'teacher/materials.php');
    check('the teacher\'s page offers their batch and the folders', $p['code'] === 200 && str_contains($p['body'], "ZZ MT1 $tag") && !str_contains($p['body'], "ZZ MT2 $tag") && str_contains($p['body'], "ZZ Chap $tag"));
    http($t, 'teacher/materials.php', ['_csrf' => csrf($p['body']), 'action' => 'upload', 'kind' => 'dpp', 'batch_id' => $b2, 'place' => 'h:' . $chap,
        'title' => "Wrong batch $tag", 'file' => new CURLFile($pdf, 'application/pdf', 'dpp.pdf')]);
    check('an upload for another batch is refused', !Db::value('SELECT 1 FROM notes WHERE title = ?', ["Wrong batch $tag"]));
    http($t, 'teacher/materials.php', ['_csrf' => csrf($p['body']), 'action' => 'upload', 'kind' => 'dpp', 'batch_id' => $b1, 'place' => 'h:' . $chap,
        'title' => "DPP one $tag", 'description' => 'Vectors', 'file' => new CURLFile($pdf, 'application/pdf', 'dpp.pdf')]);
    $n1 = Db::one('SELECT * FROM notes WHERE title = ?', ["DPP one $tag"]);
    check('it is saved waiting for review, for that batch', $n1 && $n1['status'] === 'pending' && $n1['kind'] === 'dpp' && (int)$n1['batch_id'] === $b1 && (int)$n1['uploaded_by_id'] === $staff['t']);
    $sa = $student('A');
    check('no student sees it before review', !str_contains(http($sa, 'student/dpp.php?q=' . urlencode("DPP one $tag"))['body'], "DPP one $tag")
        && http($sa, 'student/note.php?id=' . (int)$n1['id'])['code'] !== 200);

    // ---- the editor reviews ----------------------------------------------------------------
    $ed = $sign('ed');
    $r = http($ed, 'editor/notes_review.php');
    check('the editor\'s review page lists it, with who uploaded it', $r['code'] === 200 && str_contains($r['body'], "DPP one $tag") && str_contains($r['body'], 'ZZ mt t'));
    $tok = csrf($r['body']);
    http($ed, 'editor/notes_review.php', ['_csrf' => $tok, 'id' => (int)$n1['id'], 'action' => 'reject', 'note' => '']);
    check('sending back needs a reason', Db::value('SELECT status FROM notes WHERE id = ?', [(int)$n1['id']]) === 'pending');
    http($ed, 'editor/notes_review.php', ['_csrf' => $tok, 'id' => (int)$n1['id'], 'action' => 'approve']);
    check('approved, it is published, with who decided', Db::value('SELECT status FROM notes WHERE id = ?', [(int)$n1['id']]) === 'published'
        && (int)Db::value('SELECT reviewed_by_id FROM notes WHERE id = ?', [(int)$n1['id']]) === $staff['ed']);
    check('the decision is in the staff record', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'material.approve' AND staff_id = ?", [$staff['ed']]));
    $h = http($sa, 'student/dpp.php?q=' . urlencode("DPP one $tag"))['body'];
    check('the batch\'s student sees it on the DPP page', str_contains($h, "DPP one $tag") && http($sa, 'student/note.php?id=' . (int)$n1['id'])['code'] === 200);
    $sb = $student('B');
    check('a student of another batch does not', !str_contains(http($sb, 'student/dpp.php?q=' . urlencode("DPP one $tag"))['body'], "DPP one $tag")
        && http($sb, 'student/note.php?id=' . (int)$n1['id'])['code'] !== 200);

    // A release time.
    Db::update('notes', ['opens_at' => date('Y-m-d H:i:s', time() + 3600)], 'id = ?', [(int)$n1['id']]);
    check('with a release time ahead, it is hidden', http($sa, 'student/note.php?id=' . (int)$n1['id'])['code'] !== 200);
    Db::update('notes', ['opens_at' => date('Y-m-d H:i:s', time() - 60)], 'id = ?', [(int)$n1['id']]);
    check('once the time has come, it shows', http($sa, 'student/note.php?id=' . (int)$n1['id'])['code'] === 200);

    // Sent back.
    $p = http($t, 'teacher/materials.php');
    http($t, 'teacher/materials.php', ['_csrf' => csrf($p['body']), 'action' => 'upload', 'kind' => 'worksheet', 'batch_id' => $b1, 'place' => 'h:' . $chap,
        'title' => "Key two $tag", 'file' => new CURLFile($pdf, 'application/pdf', 'key.pdf')]);
    $n2 = (int)Db::value('SELECT id FROM notes WHERE title = ?', ["Key two $tag"]);
    http($ed, 'editor/notes_review.php', ['_csrf' => $tok, 'id' => $n2, 'action' => 'reject', 'note' => "Q7 is wrong $tag"]);
    $r = http($t, 'teacher/materials.php');
    check('the teacher reads why it was sent back', str_contains($r['body'], "Q7 is wrong $tag") && str_contains($r['body'], 'Sent back'));
    $t2 = $sign('t2');
    check('another teacher cannot open it', http($t2, 'teacher/material_file.php?id=' . $n2)['code'] === 404);
    check('its teacher can', http($t, 'teacher/material_file.php?id=' . $n2)['code'] === 200);
    http($t2, 'teacher/materials.php', ['_csrf' => csrf(http($t2, 'teacher/materials.php')['body']), 'action' => 'delete', 'id' => $n2]);
    check('another teacher cannot delete it', (bool)Db::value('SELECT 1 FROM notes WHERE id = ?', [$n2]));
    http($t, 'teacher/materials.php', ['_csrf' => csrf($r['body']), 'action' => 'delete', 'id' => $n2]);
    check('its teacher deletes it', !Db::value('SELECT 1 FROM notes WHERE id = ?', [$n2]));
    http($t, 'teacher/materials.php', ['_csrf' => csrf($r['body']), 'action' => 'delete', 'id' => (int)$n1['id']]);
    check('an approved file stays (the editor removes it)', (bool)Db::value('SELECT 1 FROM notes WHERE id = ?', [(int)$n1['id']]));
    check('the staff list filters what waits', http($ed, 'editor/notes.php?status=pending')['code'] === 200);

    // Publish without review.
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.publish' => true], ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    $p = http($t, 'teacher/materials.php');
    http($t, 'teacher/materials.php', ['_csrf' => csrf($p['body']), 'action' => 'upload', 'kind' => 'worksheet', 'batch_id' => $b1, 'place' => 'h:' . $chap,
        'title' => "Sheet three $tag", 'file' => new CURLFile($pdf, 'application/pdf', 'sheet.pdf')]);
    check('a teacher allowed to publish skips review', Db::value('SELECT status FROM notes WHERE title = ?', ["Sheet three $tag"]) === 'published');
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.materials' => false], ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test']);
    check('uploads locked: the page answers 403', http($t, 'teacher/materials.php')['code'] === 403);
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach (Db::all('SELECT id FROM notes WHERE title LIKE ?', ["% $tag"]) as $n) {
        Notes::delete((int)$n['id']);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'note_views'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    if ($folders) {
        Db::run('DELETE FROM note_chapters WHERE id = ?', [$folders[0]]);
        Db::run('DELETE FROM note_categories WHERE id = ?', [$folders[1]]);
        Db::run('DELETE FROM note_sections WHERE id = ?', [$folders[2]]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_mt_{$k}_$tag"]);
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
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
