<?php
// Moving a batch's students on to the next batch (migration 070, Phase
// 11.3): chosen students join the new batch and leave the old one, whose
// main batch moves with them; the rest stay; the old batch is switched off
// only when everyone has moved; the same batch, a student not in it, and
// another branch's batch are refused; their history in the old batch stays;
// the page makes a new batch on the same course and moves everyone; each
// move is recorded and logged. Removes everything it made.
//
//     php tools/test_batch_promote.php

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

check('migration 070 has run here', Batch::promotionsReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$branches = [];
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'branches_enabled', 'feature_branches'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');

try {
    foreach (['ad' => ROLE_ADMIN, 'ad2' => ROLE_ADMIN] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_bp_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ bp $k", 'role' => $role]);
    }
    $admin = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ bp ad'];
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $b1 = Batch::save(['name' => "ZZ BP Old $tag", 'is_active' => 1, 'category' => $course]);
    $b2 = Batch::save(['name' => "ZZ BP Next $tag", 'is_active' => 1, 'category' => $course]);
    array_push($batches, $b1, $b2);
    foreach (['A', 'B', 'C'] as $x) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZBP{$TAG}$x", 'name' => "ZZ Bp $x", 'batch_id' => $b1, 'is_active' => 1], 'secret123');
    }
    [$sA, $sB, $sC] = [$students['A'], $students['B'], $students['C']];
    // A piece of history in the old batch.
    $sess = Db::insert('class_sessions', ['slot_id' => null, 'batch_id' => $b1, 'class_date' => date('Y-m-d', strtotime('-3 days')), 'starts_at' => '10:00:00', 'ends_at' => '11:00:00', 'status' => 'done']);
    Db::insert('student_attendance', ['session_id' => $sess, 'student_id' => $sA, 'status' => 'present']);

    check('the same batch is refused', refused(fn() => Batch::promote($admin, $b1, $b1, [], false), 'different batch'));
    $other = Student::save(0, ['roll_no' => "ZZBP{$TAG}X", 'name' => 'ZZ Bp X', 'is_active' => 1], 'secret123');
    $students['X'] = $other;
    check('a student not in the batch is refused', refused(fn() => Batch::promote($admin, $b1, $b2, [$other], false), 'in "'));

    $n = Batch::promote($admin, $b1, $b2, [$sA], true);
    check('one student moved', $n === 1 && Batch::idsOf($sA) === [$b2] && (int)Db::value('SELECT batch_id FROM students WHERE id = ?', [$sA]) === $b2);
    check('they left the old batch with a date; the others stay', Db::value('SELECT left_at FROM student_batches WHERE student_id = ? AND batch_id = ?', [$sA, $b1]) !== null
        && Batch::idsOf($sB) === [$b1]);
    check('the old batch stays on while some remain', (int)Db::value('SELECT is_active FROM batches WHERE id = ?', [$b1]) === 1);
    check('their history in the old batch stays', Db::value('SELECT status FROM student_attendance WHERE session_id = ? AND student_id = ?', [$sess, $sA]) === 'present');
    check('the move is recorded and logged', (int)Db::value('SELECT students FROM batch_promotions WHERE from_batch_id = ? AND to_batch_id = ?', [$b1, $b2]) === 1
        && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'batch.promote' AND staff_id = ?", [$staff['ad']]));

    // ---- branches ----------------------------------------------------------------------------------
    $branches[] = $brB = Branch::save(['name' => "ZZ BP B $tag", 'is_active' => 1]);
    set_setting('branches_enabled', '1');
    set_setting('feature_branches', '1');
    Branch::setStaff($staff['ad2'], [$brB]);
    $jar2 = (string)tempnam(sys_get_temp_dir(), 'bp');
    $jars[] = $jar2;
    $h = http($jar2, 'login.php')['body'];
    http($jar2, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_bp_ad2_$tag", 'password' => $pw]);
    $pg2 = http($jar2, "admin/batch_promote.php?from=$b1");
    check('an admin of another branch does not see the batch', !str_contains($pg2['body'], "ZZ BP Old $tag"));
    set_setting('branches_enabled', $saved['branches_enabled'] ?? '0');

    // ---- the page: a new batch, everyone, the old one off -------------------------------------------
    $jar = (string)tempnam(sys_get_temp_dir(), 'bp');
    $jars[] = $jar;
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_bp_ad_$tag", 'password' => $pw]);
    $pg = http($jar, "admin/batch_promote.php?from=$b1");
    check('the page lists the remaining students', $pg['code'] === 200 && str_contains($pg['body'], 'ZZ Bp B') && str_contains($pg['body'], 'ZZ Bp C') && !str_contains($pg['body'], '>ZZ Bp A <'));
    http($jar, "admin/batch_promote.php?from=$b1", ['_csrf' => csrf($pg['body']), 'from' => $b1, 'to' => -1, 'name' => "ZZ BP New $tag", 'session_label' => '2027-28', 'close_old' => '1']);
    $b3 = (int)Db::value('SELECT id FROM batches WHERE name = ?', ["ZZ BP New $tag"]);
    if ($b3) {
        $batches[] = $b3;
    }
    $nb = $b3 ? Batch::find($b3) : null;
    check('a new batch is made on the same course', $nb && $nb['category'] === $course && $nb['session_label'] === '2027-28');
    check('everyone left moved into it', $b3 && Batch::idsOf($sB) === [$b3] && Batch::idsOf($sC) === [$b3]);
    check('the old batch is switched off once empty', (int)Db::value('SELECT is_active FROM batches WHERE id = ?', [$b1]) === 0
        && (int)Db::value('SELECT closed_old FROM batch_promotions WHERE from_batch_id = ? AND to_batch_id = ?', [$b1, $b3]) === 1);
    check('the moves made are listed', str_contains(http($jar, 'admin/batch_promote.php')['body'], 'Moves made'));
} finally {
    foreach ($batches as $id) {
        Db::run('DELETE FROM batch_promotions WHERE from_batch_id = ? OR to_batch_id = ?', [$id, $id]);
        foreach (Db::all('SELECT id FROM class_sessions WHERE batch_id = ?', [$id]) as $r) {
            Db::run('DELETE FROM student_attendance WHERE session_id = ?', [(int)$r['id']]);
        }
        Db::run('DELETE FROM class_sessions WHERE batch_id = ?', [$id]);
    }
    foreach ($students as $id) {
        foreach (['consents', 'student_batches', 'student_attendance'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_bp_{$k}_$tag"]);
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
