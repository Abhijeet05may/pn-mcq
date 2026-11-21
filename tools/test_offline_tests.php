<?php
// Offline tests (migration 058): a teacher adds a test sat on paper for their
// own batch only; the sheet refuses a bad value as a whole (over the marks,
// absent with marks, a remark alone, a student of another batch); a list
// from a spreadsheet is taken only when every line is right; nothing reaches
// the student or the parent before publishing, and then marks, rank and the
// class average do, never another student's; publishing is once and logged;
// details are locked after it; another teacher of the batch may type but not
// change it; an admin kept to a branch, an editor and a teacher of another
// batch are kept out; the bell, the data download and erasing; the switch
// closes it all. Removes everything it made, and puts settings back.
//
//     php tools/test_offline_tests.php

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
function http(string $jar, string $p, $post = null, bool $multipart = false): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post) && !$multipart) {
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
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'head' => substr($r, 0, $hs), 'loc' => $m[1] ?? ''];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function threw(callable $f): bool
{
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return true;
    }
    return false;
}

if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}
check('migration 058 has run here', OfflineTest::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$branches = [];
$jars = [];
$pemail = "zz.ofp.$tag@example.com";
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_offline_tests', 'feature_parents', 'show_result_to_student', 'branches_enabled', 'mail_driver', 'mail_host'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_offline_tests', '1');
set_setting('feature_parents', '1');
set_setting('show_result_to_student', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
settings_cache(true);
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$logFile = APP_ROOT . '/logs/app-error.log';
clearstatcache();
$logAt = is_file($logFile) ? filesize($logFile) : 0;

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 'ad2' => ROLE_ADMIN, 'ed' => ROLE_EDITOR, 't' => ROLE_TEACHER, 't2' => ROLE_TEACHER, 'tx' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_of_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ of $k", 'role' => $role]);
    }
    $b1 = Batch::save(['name' => "ZZ OF1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ OF2 $tag", 'is_active' => 1]);
    $batches = [$b1, $b2];
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b1, $staff['t2'], 0);
    Batch::addTeacher($b2, $staff['tx'], 0);
    foreach (['A', 'B', 'C', 'D'] as $x) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZOF{$TAG}$x", 'name' => "ZZ Of $x", 'batch_id' => $x === 'D' ? $b2 : $b1, 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    $me = static fn(string $k) => ['id' => $staff[$k], 'role' => str_starts_with($k, 't') ? ROLE_TEACHER : ($k === 'ed' ? ROLE_EDITOR : ROLE_ADMIN), 'name' => "ZZ of $k"];
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'of');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_of_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $student = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'of');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZOF$TAG$x", 'password' => 'secret123']);
        return $jar;
    };

    // ---- adding a test --------------------------------------------------------------------------
    $t = $sign('t');
    $list = http($t, 'teacher/offline_tests.php');
    check('the teacher\'s page opens with the form and their batch only', $list['code'] === 200 && str_contains($list['body'], 'Add a test sat on paper')
        && str_contains($list['body'], "ZZ OF1 $tag") && !str_contains($list['body'], "ZZ OF2 $tag"));
    $add = static fn(array $f) => http($t, 'teacher/offline_tests.php', $f + ['_csrf' => csrf($list['body']), 'batch_id' => $b1, 'title' => "ZZ Unit test $tag", 'held_on' => date('Y-m-d'), 'max_marks' => '50']);
    $add(['held_on' => date('Y-m-d', strtotime('+3 days'))]);
    $add(['max_marks' => '0']);
    $add(['batch_id' => $b2]);
    check('a future day, nothing out of, and another batch are refused', !Db::value('SELECT 1 FROM offline_tests WHERE title = ?', ["ZZ Unit test $tag"]));
    $r = $add([]);
    $id = (int)Db::value('SELECT id FROM offline_tests WHERE title = ?', ["ZZ Unit test $tag"]);
    check('a test is added and the sheet opens', $id > 0 && str_contains($r['loc'], 'offline_test.php?id=' . $id));
    $test = OfflineTest::find($id);
    $sheet = http($t, 'teacher/offline_test.php?id=' . $id);
    check('the sheet lists the batch\'s students, name and roll only', $sheet['code'] === 200 && str_contains($sheet['body'], 'ZZ Of A') && str_contains($sheet['body'], "ZZOF{$TAG}C")
        && !str_contains($sheet['body'], 'ZZ Of D'));

    // ---- typing marks ---------------------------------------------------------------------------
    $save = static function (array $rows) use ($t, $id, $sheet): array {
        $post = ['_csrf' => csrf($sheet['body']), 'action' => 'marks', 'shown' => array_keys($rows)];
        foreach ($rows as $sid => $r) {
            $post['marks'][$sid] = $r[0];
            if (!empty($r[1])) {
                $post['absent'][$sid] = '1';
            }
            $post['remark'][$sid] = $r[2] ?? '';
        }
        return http($t, 'teacher/offline_test.php?id=' . $id, $post);
    };
    $r = $save([$students['A'] => ['42', false, 'Good'], $students['B'] => ['55']]);
    check('marks over "out of" refuse the whole sheet', (int)Db::value('SELECT COUNT(*) FROM offline_marks WHERE test_id = ?', [$id]) === 0 && str_contains($r['body'], 'from 0 to 50'));
    $save([$students['A'] => ['42', true]]);
    check('absent with marks is refused', !Db::value('SELECT 1 FROM offline_marks WHERE test_id = ?', [$id]));
    $save([$students['A'] => ['', false, 'Only words']]);
    check('a remark alone is refused', !Db::value('SELECT 1 FROM offline_marks WHERE test_id = ?', [$id]));
    $save([$students['D'] => ['10']]);
    check('a student of another batch is refused', !Db::value('SELECT 1 FROM offline_marks WHERE test_id = ?', [$id]));
    $r = $save([$students['A'] => ['42', false, 'Good, check units'], $students['B'] => ['37.5'], $students['C'] => ['', true]]);
    $m = Db::all('SELECT student_id, marks, absent, remark, entered_by_id FROM offline_marks WHERE test_id = ? ORDER BY student_id', [$id]);
    check('marks, a half mark and absent are saved', count($m) === 3 && (float)$m[0]['marks'] === 42.0 && (float)$m[1]['marks'] === 37.5 && (int)$m[2]['absent'] === 1
        && $m[0]['remark'] === 'Good, check units' && (int)$m[0]['entered_by_id'] === $staff['t'], json_encode($m));
    $save([$students['A'] => ['42', false, 'Good, check units'], $students['B'] => ['37.5'], $students['C'] => ['', false]]);
    check('an emptied row is cleared', (int)Db::value('SELECT COUNT(*) FROM offline_marks WHERE test_id = ?', [$id]) === 2);
    $save([$students['C'] => ['', true]]);
    $st = OfflineTest::stats($id);
    check('the numbers: typed, absent, average, highest, lowest', $st['entered'] === 3 && $st['absent'] === 1 && abs($st['average'] - 39.75) < 0.001 && $st['top'] === 42.0 && $st['bottom'] === 37.5, json_encode($st));
    $csv = http($t, 'teacher/offline_test.php?id=' . $id . '&csv=1');
    check('the marks download as CSV', str_contains($csv['head'], 'text/csv') && str_contains($csv['body'], "ZZOF{$TAG}A,\"ZZ Of A\",42,\"Good, check units\"") && str_contains($csv['body'], "ZZOF{$TAG}C,\"ZZ Of C\",AB"), substr($csv['body'], 0, 300));

    // ---- a list from a spreadsheet ---------------------------------------------------------------------
    $t2test = OfflineTest::create($me('t2'), ['batch_id' => $b1, 'title' => "ZZ CSV test $tag", 'held_on' => date('Y-m-d', strtotime('-1 day')), 'max_marks' => '20']);
    $ct = OfflineTest::find($t2test);
    $bad = OfflineTest::importCsv($me('t2'), $ct, "Roll,Marks,Remark\nZZOF{$TAG}A,18,Neat\nZZOF{$TAG}D,10\nZZOF{$TAG}B,25\n");
    check('a list with a wrong line saves nothing and names each line', $bad['saved'] === 0 && count($bad['errors']) === 2
        && str_contains($bad['errors'][0], 'Line 3') && str_contains($bad['errors'][1], 'Line 4') && !Db::value('SELECT 1 FROM offline_marks WHERE test_id = ?', [$t2test]), json_encode($bad));
    $dup = OfflineTest::importCsv($me('t2'), $ct, "ZZOF{$TAG}A,18\nzzof{$tag}a,12\n");
    check('a roll number twice is refused', $dup['saved'] === 0 && str_contains($dup['errors'][0] ?? '', 'twice'));
    $ok = OfflineTest::importCsv($me('t2'), $ct, "Roll number\tMarks\tRemark\nZZOF{$TAG}A\t18\tNeat\nzzof{$tag}b\tAB\n");
    $cm = Db::all('SELECT student_id, marks, absent, remark FROM offline_marks WHERE test_id = ? ORDER BY student_id', [$t2test]);
    check('a tab list with a heading, any case and AB is taken', $ok['saved'] === 2 && count($cm) === 2 && (float)$cm[0]['marks'] === 18.0 && $cm[0]['remark'] === 'Neat' && (int)$cm[1]['absent'] === 1, json_encode([$ok, $cm]));
    $up = http($t, 'teacher/offline_test.php?id=' . $t2test);
    $file = sys_get_temp_dir() . "/zz_of_$tag.csv";
    file_put_contents($file, "\xEF\xBB\xBFZZOF{$TAG}C,15\n");
    http($t, 'teacher/offline_test.php?id=' . $t2test, ['_csrf' => csrf($up['body']), 'action' => 'csv', 'csv_text' => '', 'csv_file' => new CURLFile($file, 'text/csv', 'marks.csv')], true);
    @unlink($file);
    check('a CSV file (with a BOM) is taken through the page, by any teacher of the batch', (float)Db::value('SELECT marks FROM offline_marks WHERE test_id = ? AND student_id = ?', [$t2test, $students['C']]) === 15.0);
    check('another teacher of the batch cannot change the test or delete it', !OfflineTest::mayEdit($me('t'), $ct) && OfflineTest::mayEdit($me('t2'), $ct)
        && threw(static fn() => OfflineTest::delete($me('t'), $t2test)));

    // ---- before publishing -------------------------------------------------------------------------
    $sa = $student('A');
    $mk = http($sa, 'student/marks.php');
    check('before publishing the student sees nothing', !str_contains($mk['body'], "ZZ Unit test $tag") && OfflineTest::forStudent($students['A']) === []);
    check('nor the menu item', !str_contains(http($sa, 'student/home.php')['body'], 'Test marks'));
    $bell = Notices::forStaff($me('t'));
    check('the teacher\'s bell says marks wait to be published', (bool)array_filter($bell, static fn($i) => $i['key'] === 'teacher-offline' && str_contains($i['text'], "ZZ Unit test $tag")), json_encode(array_slice($bell, 0, 3)));

    // ---- publishing -----------------------------------------------------------------------------------
    $empty = OfflineTest::create($me('t'), ['batch_id' => $b1, 'title' => "ZZ Empty $tag", 'held_on' => date('Y-m-d'), 'max_marks' => '10']);
    check('a test with no marks cannot be published', threw(static fn() => OfflineTest::publish($me('t'), $empty)));
    $tx = $sign('tx');
    check('a teacher of another batch cannot open the sheet', !str_contains(http($tx, 'teacher/offline_test.php?id=' . $id)['body'], 'ZZ Of A'));
    check('nor publish it', threw(static fn() => OfflineTest::publish($me('tx'), $id)));
    $sheet = http($t, 'teacher/offline_test.php?id=' . $id);
    http($t, 'teacher/offline_test.php?id=' . $id, ['_csrf' => csrf($sheet['body']), 'action' => 'publish']);
    $test = OfflineTest::find($id);
    check('published, by whom, logged', $test['results_at'] !== null && (int)$test['results_by'] === $staff['t']
        && (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'offline.publish' AND staff_id = ?", [$staff['t']]) === 1);
    check('only once', threw(static fn() => OfflineTest::publish($me('t'), $id)));
    check('its details are locked now', !OfflineTest::mayEdit($me('t'), $test) && threw(static fn() => OfflineTest::update($me('t'), $id, ['title' => 'x', 'held_on' => date('Y-m-d'), 'max_marks' => '50'])));

    // ---- what the student and the parent see -----------------------------------------------------------
    $rowA = OfflineTest::forStudent($students['A'])[0] ?? [];
    $rowB = OfflineTest::forStudent($students['B'])[0] ?? [];
    check('the student\'s row: marks, rank, sat, average', (float)($rowA['marks'] ?? 0) === 42.0 && (int)$rowA['rank_no'] === 1 && (int)$rowA['sat'] === 2
        && abs((float)$rowA['average'] - 39.75) < 0.001 && (int)$rowB['rank_no'] === 2, json_encode([$rowA, $rowB]));
    $mk = http($sa, 'student/marks.php');
    check('the student\'s page shows marks, rank, average and the remark', $mk['code'] === 200 && str_contains($mk['body'], "ZZ Unit test $tag") && str_contains($mk['body'], '42')
        && str_contains($mk['body'], 'Rank <b>1</b> of 2') && str_contains($mk['body'], 'Good, check units') && !str_contains($mk['body'], 'ZZ CSV test'));
    check('the menu offers Test marks now', str_contains(http($sa, 'student/home.php')['body'], 'Test marks'));
    $sc = http($student('C'), 'student/marks.php');
    check('an absent student sees Absent, and not another student\'s remark', str_contains($sc['body'], 'Absent') && !str_contains($sc['body'], 'Good, check units'));
    Guardian::link($me('ad'), $students['A'], ['name' => 'ZZ Of Parent', 'email' => $pemail, 'relation' => 'mother']);
    $pv = Guardian::overview($students['A']);
    check('the parent sees the published test, the marks and the remark', count($pv['offline']) === 1 && (float)$pv['offline'][0]['marks'] === 42.0 && $pv['offline'][0]['remark'] === 'Good, check units');
    set_setting('show_result_to_student', '0');
    settings_cache(true);
    check('with results hidden from students, neither sees it', OfflineTest::forStudent($students['A']) === [] && Guardian::overview($students['A'])['offline'] === [] && !OfflineTest::hasAny($students['A']));
    set_setting('show_result_to_student', '1');
    settings_cache(true);

    // ---- a correction after publishing --------------------------------------------------------------------
    OfflineTest::saveMarks($me('t2'), $test, [$students['B'] => ['marks' => '44', 'absent' => false, 'remark' => '']]);
    check('a correction after publishing reaches the student and is logged', (float)(OfflineTest::forStudent($students['B'])[0]['marks'] ?? 0) === 44.0
        && (int)(OfflineTest::forStudent($students['A'])[0]['rank_no'] ?? 0) === 2
        && (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'offline.change' AND staff_id = ?", [$staff['t2']]) === 1);

    // ---- the teacher's student page, the admin, the editor -------------------------------------------------
    check('the teacher\'s student page lists the tests on paper', str_contains(http($t, 'teacher/student.php?id=' . $students['A'])['body'], "ZZ Unit test $tag"));
    $ad = $sign('ad');
    $al = http($ad, 'admin/offline_tests.php');
    check('the admin sees every batch\'s tests', $al['code'] === 200 && str_contains($al['body'], "ZZ Unit test $tag") && str_contains($al['body'], "ZZ CSV test $tag"));
    $adTest = OfflineTest::create($me('ad'), ['batch_id' => $b2, 'title' => "ZZ Admin test $tag", 'held_on' => date('Y-m-d'), 'max_marks' => '30']);
    check('the admin adds a test for any batch and types its marks', $adTest > 0
        && OfflineTest::saveMarks($me('ad'), OfflineTest::find($adTest), [$students['D'] => ['marks' => '21', 'absent' => false, 'remark' => '']]) === 1);
    check('the admin opens a sheet', str_contains(http($ad, 'admin/offline_test.php?id=' . $id)['body'], 'ZZ Of A'));
    $ed = $sign('ed');
    check('an editor is kept out', http($ed, 'admin/offline_tests.php')['code'] !== 200 && !str_contains(http($ed, 'admin/offline_test.php?id=' . $id)['body'], 'ZZ Of A'));

    // ---- an admin kept to a branch ---------------------------------------------------------------------------
    set_setting('branches_enabled', '1');
    settings_cache(true);
    $br1 = Branch::save(['name' => "ZZ OF branch1 $tag"]);
    $br2 = Branch::save(['name' => "ZZ OF branch2 $tag"]);
    $branches = [$br1, $br2];
    Db::run('UPDATE batches SET branch_id = ? WHERE id = ?', [$br1, $b1]);
    Db::run('UPDATE batches SET branch_id = ? WHERE id = ?', [$br2, $b2]);
    Db::run('INSERT INTO staff_branches (admin_user_id, branch_id) VALUES (?, ?)', [$staff['ad2'], $br2]);
    $ad2 = $sign('ad2');
    $l2 = http($ad2, 'admin/offline_tests.php');
    check('an admin kept to a branch sees only its batches\' tests', str_contains($l2['body'], "ZZ Admin test $tag") && !str_contains($l2['body'], "ZZ Unit test $tag"));
    check('and cannot open another branch\'s sheet', !str_contains(http($ad2, 'admin/offline_test.php?id=' . $id)['body'], 'ZZ Of A'));
    set_setting('branches_enabled', (string)$saved['branches_enabled']);
    settings_cache(true);

    // ---- data download and erasing ----------------------------------------------------------------------------
    $ex = MyData::export($students['A']);
    check('the data download lists the published marks, without who typed them', count($ex['offline_tests'] ?? []) === 1 && (float)$ex['offline_tests'][0]['marks'] === 42.0
        && !isset($ex['offline_tests'][0]['entered_by']));
    MyData::erase($students['A']);
    $after = Db::one('SELECT marks, remark FROM offline_marks WHERE test_id = ? AND student_id = ?', [$id, $students['A']]);
    check('erasing keeps the marks and removes the remark', $after && (float)$after['marks'] === 42.0 && $after['remark'] === null);

    // ---- the switch -------------------------------------------------------------------------------------------
    $sb = $student('B'); // A has just been erased
    set_setting('feature_offline_tests', '0');
    settings_cache(true);
    $codes = [http($t, 'teacher/offline_tests.php')['code'], http($sb, 'student/marks.php')['code'], http($ad, 'admin/offline_tests.php')['code']];
    check('switched off: the pages answer not available', $codes === [404, 404, 404], json_encode($codes));
    check('and the menu leaves it out', !str_contains(http($t, 'teacher/index.php')['body'], 'teacher/offline_tests.php') && Guardian::overview($students['B'])['offline'] === []);
    set_setting('feature_offline_tests', '1');
    settings_cache(true);

    clearstatcache();
    $logged = is_file($logFile) ? (string)file_get_contents($logFile, false, null, $logAt) : '';
    check('no PHP warning was logged', !preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $logged), substr($logged, 0, 300));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM offline_tests WHERE batch_id = ?', [$id]); // marks go with them
    }
    Db::run('DELETE FROM parents WHERE email = ?', [$pemail]);
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$pemail]);
    foreach ($students as $id) {
        Db::run('DELETE FROM offline_marks WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM parent_students WHERE student_id = ?', [$id]);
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
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_of_{$k}_$tag"]);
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
