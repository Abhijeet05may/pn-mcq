<?php
// Teachers' lectures and how much was watched (migration 081, Phase 16,
// decisions F73-F76): a teacher adds a lecture only for their own batch; it
// waits for an admin and no student sees it; sending back needs a reason
// the teacher reads; approved, only the batch's students see it; the
// progress save keeps ten-second pieces, takes no more than the time since
// the last save allows, and marks the lecture watched at 90%; the teacher
// sees their batch only; the data download and erasing carry it; "publish
// without review" skips the queue; the part and the feature lock the page.
// Removes every row it made and puts settings back.
//
//     php tools/test_lectures_watch.php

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
function http(string $jar, string $p, $post = null, bool $fetch = false): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post)) {
        $post = http_build_query(captcha_add($jar, $p, $post));
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => $fetch ? ['Accept: application/json', 'Sec-Fetch-Dest: empty'] : ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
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
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m) || preg_match('/data-token="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}

check('migration 081 has run here', Lectures::viewsReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'videos_enabled', 'student_login'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('videos_enabled', '1');
set_setting('student_login', 'optional');
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$super = ['id' => 0, 'role' => ROLE_SUPER, 'name' => 'test'];

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_lw_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ lw $k", 'role' => $role]);
    }
    $b1 = Batch::save(['name' => "ZZ LW1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ LW2 $tag", 'is_active' => 1]);
    array_push($batches, $b1, $b2);
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['t2'], 0);
    $mkS = static function (string $x, int $b) use ($TAG, &$students): int {
        $id = Student::save(0, ['roll_no' => "ZZLW$TAG$x", 'name' => "ZZ Lw $x", 'batch_id' => $b, 'is_active' => 1], 'secret123');
        consent_ok($id);
        $students[] = $id;
        return $id;
    };
    $s1 = $mkS('A', $b1);
    $s2 = $mkS('B', $b2);

    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'lw');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_lw_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $student = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'lw');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZLW$TAG$x", 'password' => 'secret123']);
        return $jar;
    };

    // ---- the teacher adds ----------------------------------------------------------------
    $t = $sign('t');
    $p = http($t, 'teacher/lectures.php');
    check('the teacher\'s page offers their own batch only', $p['code'] === 200 && str_contains($p['body'], "ZZ LW1 $tag") && !str_contains($p['body'], "ZZ LW2 $tag"));
    $tok = csrf($p['body']);
    http($t, 'teacher/lectures.php', ['_csrf' => $tok, 'action' => 'add', 'title' => "Wrong batch $tag", 'provider' => 'youtube', 'video' => 'https://youtu.be/aqz-KE-bpKQ', 'batch_id' => $b2]);
    check('a lecture for another batch is refused', !Db::value('SELECT 1 FROM lectures WHERE title = ?', ["Wrong batch $tag"]));
    http($t, 'teacher/lectures.php', ['_csrf' => $tok, 'action' => 'add', 'title' => "Optics one $tag", 'provider' => 'youtube', 'video' => 'https://www.youtube.com/watch?v=aqz-KE-bpKQ', 'batch_id' => $b1]);
    $l1 = Db::one('SELECT * FROM lectures WHERE title = ?', ["Optics one $tag"]);
    check('it is saved waiting for review, for that batch, as the teacher\'s', $l1 && $l1['status'] === 'pending' && (int)$l1['batch_id'] === $b1
        && (int)$l1['created_by'] === $staff['t'] && $l1['video_ref'] === 'aqz-KE-bpKQ');
    check('adding is in the staff record', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'lecture.add' AND staff_id = ?", [$staff['t']]));
    $sa = $student('A');
    check('no student sees it before review', !str_contains(http($sa, 'student/lectures.php')['body'], "Optics one $tag")
        && http($sa, 'student/lecture.php?id=' . (int)$l1['id'])['code'] !== 200);
    $adminRow = Db::one('SELECT * FROM admin_users WHERE id = ?', [$staff['ad']]);
    $bell = array_column(Notices::forStaff($adminRow), 'title');
    check('the admin\'s bell says a lecture waits', in_array('Lectures to review', $bell, true), implode(', ', $bell));

    // ---- the admin reviews -----------------------------------------------------------------
    $ad = $sign('ad');
    $r = http($ad, 'admin/lectures.php');
    check('the admin sees it waiting, with who added it', $r['code'] === 200 && str_contains($r['body'], 'Waiting for review') && str_contains($r['body'], "Optics one $tag") && str_contains($r['body'], 'ZZ lw t'));
    $atok = csrf($r['body']);
    try {
        Lectures::setShown((int)$l1['id'], true);
        check('a waiting lecture cannot be shown without review', false);
    } catch (InvalidArgumentException $e) {
        check('a waiting lecture cannot be shown without review', true);
    }
    http($ad, 'admin/lectures.php', ['_csrf' => $atok, 'id' => (int)$l1['id'], 'action' => 'reject', 'note' => '']);
    check('sending back needs a reason', Db::value('SELECT status FROM lectures WHERE id = ?', [(int)$l1['id']]) === 'pending');
    http($ad, 'admin/lectures.php', ['_csrf' => $atok, 'id' => (int)$l1['id'], 'action' => 'reject', 'note' => "Sound is low $tag"]);
    check('sent back, with the reason and who decided', Db::value('SELECT status FROM lectures WHERE id = ?', [(int)$l1['id']]) === 'rejected'
        && (int)Db::value('SELECT reviewed_by FROM lectures WHERE id = ?', [(int)$l1['id']]) === $staff['ad']);
    $r = http($t, 'teacher/lectures.php');
    check('the teacher reads why it was sent back', str_contains($r['body'], "Sound is low $tag") && str_contains($r['body'], 'Sent back'));
    $tRow = Db::one('SELECT * FROM admin_users WHERE id = ?', [$staff['t']]);
    check('the teacher\'s bell says so', in_array('Lecture sent back', array_column(Notices::forStaff($tRow), 'title'), true));
    $t2 = $sign('t2');
    http($t2, 'teacher/lectures.php', ['_csrf' => csrf(http($t2, 'teacher/lectures.php')['body']), 'action' => 'delete', 'id' => (int)$l1['id']]);
    check('another teacher cannot delete it', (bool)Db::value('SELECT 1 FROM lectures WHERE id = ?', [(int)$l1['id']]));
    check('nor open it', http($t2, 'teacher/lecture.php?id=' . (int)$l1['id'])['code'] !== 200);
    http($t, 'teacher/lectures.php', ['_csrf' => csrf($r['body']), 'action' => 'delete', 'id' => (int)$l1['id']]);
    check('its teacher deletes it', !Db::value('SELECT 1 FROM lectures WHERE id = ?', [(int)$l1['id']]));

    http($t, 'teacher/lectures.php', ['_csrf' => $tok, 'action' => 'add', 'title' => "Optics two $tag", 'provider' => 'youtube', 'video' => 'aqz-KE-bpKQ', 'batch_id' => $b1]);
    $lid = (int)Db::value('SELECT id FROM lectures WHERE title = ?', ["Optics two $tag"]);
    $one = http($ad, 'admin/lecture.php?id=' . $lid);
    check('the admin opens it with the player before deciding', $one['code'] === 200 && str_contains($one['body'], 'youtube-nocookie.com/embed/aqz-KE-bpKQ') && str_contains($one['body'], 'Send back'));
    http($ad, 'admin/lecture.php?id=' . $lid, ['_csrf' => csrf($one['body']), 'id' => $lid, 'action' => 'approve']);
    check('approved, it is published', Db::value('SELECT status FROM lectures WHERE id = ?', [$lid]) === 'published');
    check('the approval is in the staff record', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'lecture.approve' AND staff_id = ?", [$staff['ad']]));
    check('a decided lecture cannot be decided again', (function () use ($lid, $adminRow): bool {
        try {
            Lectures::review($lid, false, 'again', $adminRow);
            return false;
        } catch (InvalidArgumentException $e) {
            return true;
        }
    })());

    // ---- the student watches ---------------------------------------------------------------------
    $list = http($sa, 'student/lectures.php')['body'];
    check('the batch\'s student sees it, not opened yet', str_contains($list, "Optics two $tag") && str_contains($list, 'Not opened yet'));
    $sb = $student('B');
    check('a student of another batch does not', !str_contains(http($sb, 'student/lectures.php')['body'], "Optics two $tag")
        && http($sb, 'student/lecture.php?id=' . $lid)['code'] !== 200);
    $page = http($sa, 'student/lecture.php?id=' . $lid);
    check('the lecture page listens to the player', $page['code'] === 200 && str_contains($page['body'], 'enablejsapi=1&amp;origin=') && str_contains($page['body'], 'data-lecture-progress')
        && str_contains($page['body'], 'lecture-progress.js') && str_contains($page['body'], '0% watched'));
    $v = Db::one('SELECT * FROM lecture_views WHERE lecture_id = ? AND student_id = ?', [$lid, $s1]);
    check('opening it is recorded', $v !== null && (int)$v['percent'] === 0);
    $stok = csrf($page['body']);

    $save = static function (array $f) use ($sa, $stok): array {
        $r = http($sa, 'student/lecture_progress.php', ['_csrf' => $stok] + $f, true);
        return json_decode($r['body'], true) ?: ['code' => $r['code']];
    };
    $r = http($sa, 'student/lecture_progress.php', ['_csrf' => 'nope', 'id' => $lid, 'pieces' => '0,1'], true);
    check('a save without the token is refused', $r['code'] !== 200 && (int)Db::value('SELECT percent FROM lecture_views WHERE id = ?', [(int)$v['id']]) === 0);
    // 29, not 30: the request may land a second later, and 31 seconds would allow an eighth piece.
    Db::run('UPDATE lecture_views SET last_at = NOW() - INTERVAL 29 SECOND WHERE id = ?', [(int)$v['id']]);
    $r = $save(['id' => $lid, 'pieces' => '0,1,2,3,4,5,6,7,8,9,40', 'position' => 95, 'duration' => 100]);
    check('a save takes only what 30 seconds allow (7 of 10 pieces), never one past the end', ($r['ok'] ?? false) && $r['percent'] === 70 && $r['done'] === false, json_encode($r));
    $v = Db::one('SELECT * FROM lecture_views WHERE id = ?', [(int)$v['id']]);
    check('the pieces, the time played and the place are kept', $v['pieces'] === '1111111000' && (int)$v['seen_sec'] === 70 && (int)$v['position_sec'] === 95 && (int)$v['duration_sec'] === 100);
    check('the lecture learns its length', (int)Db::value('SELECT duration_sec FROM lectures WHERE id = ?', [$lid]) === 100);
    Db::run('UPDATE lecture_views SET last_at = NOW() - INTERVAL 60 SECOND WHERE id = ?', [(int)$v['id']]);
    $r = $save(['id' => $lid, 'pieces' => '7,8', 'position' => 90, 'duration' => 100]);
    check('at 90% it counts as watched', ($r['ok'] ?? false) && $r['percent'] === 90 && $r['done'] === true
        && Db::value('SELECT completed_at FROM lecture_views WHERE id = ?', [(int)$v['id']]) !== null, json_encode($r));
    $r = http($sb, 'student/lecture_progress.php', ['_csrf' => csrf(http($sb, 'student/lectures.php')['body']), 'id' => $lid, 'pieces' => '0'], true);
    check('a student of another batch cannot save progress on it', $r['code'] === 404);
    check('the student\'s list says watched', str_contains(http($sa, 'student/lectures.php')['body'], 'Watched'));

    // ---- staff see who watched -------------------------------------------------------------
    $tv = http($t, 'teacher/lecture.php?id=' . $lid);
    check('the teacher sees their batch: who watched, how much', $tv['code'] === 200 && str_contains($tv['body'], 'ZZ Lw A') && str_contains($tv['body'], 'Watched')
        && !str_contains($tv['body'], 'ZZ Lw B') && str_contains($tv['body'], '1 watched'));
    check('the teacher\'s list counts it', str_contains(http($t, 'teacher/lectures.php')['body'], '1 watched · 1 opened'));
    check('the other teacher cannot open it', http($t2, 'teacher/lecture.php?id=' . $lid)['code'] !== 200);
    $av = http($ad, 'admin/lecture.php?id=' . $lid)['body'];
    check('the admin sees who watched', str_contains($av, 'Who watched it') && str_contains($av, 'ZZ Lw A') && str_contains($av, '1:40 long'));

    // ---- the student's data ----------------------------------------------------------------
    $ex = MyData::export($s1);
    check('the data download lists the lecture and how much', ($ex['lectures_watched'][0]['title'] ?? '') === "Optics two $tag" && (int)($ex['lectures_watched'][0]['percent'] ?? 0) === 90);
    Lectures::eraseStudent($s1);
    check('erasing removes it', !Db::value('SELECT 1 FROM lecture_views WHERE student_id = ?', [$s1]));
    check('MyData::erase() calls it', str_contains((string)file_get_contents(__DIR__ . '/../lib/MyData.php'), 'Lectures::eraseStudent($id)'));

    // ---- publish without review; locks --------------------------------------------------------
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.lectures_publish' => true], $super);
    StaffAccess::reset();
    http($t, 'teacher/lectures.php', ['_csrf' => $tok, 'action' => 'add', 'title' => "Optics three $tag", 'provider' => 'youtube', 'video' => 'aqz-KE-bpKQ', 'batch_id' => $b1]);
    check('a teacher allowed to publish skips review', Db::value('SELECT status FROM lectures WHERE title = ?', ["Optics three $tag"]) === 'published');
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.lectures' => false], $super);
    StaffAccess::reset();
    check('lectures locked: the page answers 403', http($t, 'teacher/lectures.php')['code'] === 403);
    StaffAccess::saveRole(ROLE_TEACHER, ['teach.lectures' => true], $super);
    set_setting('videos_enabled', '0');
    settings_cache(true);
    check('the feature off: the teacher\'s page is gone', http($t, 'teacher/lectures.php')['code'] === 404);
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach (Db::all('SELECT id FROM lectures WHERE title LIKE ?', ["% $tag"]) as $l) {
        Db::run('DELETE FROM lecture_views WHERE lecture_id = ?', [(int)$l['id']]);
        Db::run('DELETE FROM lectures WHERE id = ?', [(int)$l['id']]);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions', 'lecture_views', 'student_batches'] as $tb) {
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
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_lw_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM staff_audit WHERE staff_name = 'test'");
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
