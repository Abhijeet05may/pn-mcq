<?php
// Report cards (migration 060): an admin adds a term for a batch; each card
// is worked out from the term's published class tests and offline tests
// (an unpublished one and one outside the days left out), by subject and in
// all, rank on that share, attendance and homework in the term's days; a
// teacher of the batch writes remarks, another batch's teacher cannot;
// nothing reaches the student or the parent before publishing, then only
// their own card, without the remark's writer; publishing is once, logged
// and locks the term; an admin kept to a branch, the data download, erasing
// and the switch. Removes everything it made, and puts settings back.
//
//     php tools/test_report_cards.php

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
function threw(callable $f): bool
{
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return true;
    }
    return false;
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
check('migration 060 has run here', ReportCard::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$branches = [];
$subjects = [];
$chapters = [];
$qids = [];
$jars = [];
$ttests = [];
$pemail = "zz.rcp.$tag@example.com";
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'feature_report_cards', 'feature_parents', 'show_result_to_student', 'branches_enabled', 'mail_driver', 'mail_host'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_report_cards', '1');
set_setting('feature_parents', '1');
set_setting('show_result_to_student', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
settings_cache(true);
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$logFile = APP_ROOT . '/logs/app-error.log';
clearstatcache();
$logAt = is_file($logFile) ? filesize($logFile) : 0;
$from = date('Y-m-d', strtotime('-20 days'));
$to = date('Y-m-d', strtotime('-1 day'));
$in = date('Y-m-d', strtotime('-10 days'));
$out = date('Y-m-d', strtotime('-40 days'));

try {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 'ad2' => ROLE_ADMIN, 'ed' => ROLE_EDITOR, 't' => ROLE_TEACHER, 'tx' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_rc_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ rc $k", 'role' => $role]);
    }
    $me = static fn(string $k) => ['id' => $staff[$k], 'role' => match ($k[0]) { 't' => ROLE_TEACHER, 'e' => ROLE_EDITOR, default => ROLE_ADMIN }, 'name' => "ZZ rc $k"];
    $b1 = Batch::save(['name' => "ZZ RC1 $tag", 'is_active' => 1, 'session_label' => '2026-27']);
    $b2 = Batch::save(['name' => "ZZ RC2 $tag", 'is_active' => 1]);
    $batches = [$b1, $b2];
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['tx'], 0);
    foreach (['A', 'B', 'C', 'D'] as $x) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZRC{$TAG}$x", 'name' => "ZZ Rc $x", 'batch_id' => $x === 'D' ? $b2 : $b1, 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    [$A, $B, $C, $D] = [$students['A'], $students['B'], $students['C'], $students['D']];
    $subjects = [Db::insert('subjects', ['name' => "ZZ RC Physics $tag"]), Db::insert('subjects', ['name' => "ZZ RC Chemistry $tag"])];
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapters = [Db::insert('chapters', ['name' => "ZZ RC motion $tag", 'category' => $course, 'subject_id' => $subjects[0], 'is_visible' => 1])];
    $qids[] = Db::insert('questions', ['chapter_id' => $chapters[0], 'category' => $course, 'question_type' => 'single', 'question' => "ZZ rc q $tag",
        'option1' => 'a', 'option2' => 'b', 'correct_options' => '1', 'difficulty' => 'easy', 'is_active' => 0, 'source' => 'teacher']);

    // A published class test in the term, set for the batch: A 16/20, B 10/20, C did not sit it.
    $ct = Db::insert('teacher_tests', ['teacher_id' => $staff['t'], 'title' => "ZZ RC class test $tag", 'opens_at' => "$in 10:00:00", 'closes_at' => "$in 12:00:00",
        'duration_min' => 60, 'status' => 'sent', 'results_at' => date('Y-m-d H:i:s')]);
    $ttests[] = $ct;
    Db::insert('teacher_test_batches', ['test_id' => $ct, 'batch_id' => $b1]);
    Db::insert('teacher_test_items', ['test_id' => $ct, 'pos' => 1, 'question_id' => $qids[0]]);
    foreach ([[$A, 16], [$B, 10]] as [$sid, $score]) {
        Db::insert('quiz_attempts', ['student_name' => 'x', 'student_id' => $sid, 'teacher_test_id' => $ct, 'mode' => 'teacher', 'status' => 'submitted', 'score' => $score, 'max_score' => 20, 'result_hidden' => 0]);
    }
    // Offline tests: physics 50 (A 40, B 30, C absent), chemistry 10 (A 5, B 9, C 8); one unpublished, one outside the days.
    $adm = $me('ad');
    $p1 = OfflineTest::create($adm, ['batch_id' => $b1, 'subject_id' => $subjects[0], 'title' => "ZZ RC paper physics $tag", 'held_on' => $in, 'max_marks' => '50']);
    OfflineTest::saveMarks($adm, OfflineTest::find($p1), [$A => ['marks' => '40'], $B => ['marks' => '30'], $C => ['marks' => '', 'absent' => true]]);
    OfflineTest::publish($adm, $p1);
    $p2 = OfflineTest::create($adm, ['batch_id' => $b1, 'subject_id' => $subjects[1], 'title' => "ZZ RC paper chemistry $tag", 'held_on' => $in, 'max_marks' => '10']);
    OfflineTest::saveMarks($adm, OfflineTest::find($p2), [$A => ['marks' => '5'], $B => ['marks' => '9'], $C => ['marks' => '8']]);
    OfflineTest::publish($adm, $p2);
    $p3 = OfflineTest::create($adm, ['batch_id' => $b1, 'title' => "ZZ RC unpublished $tag", 'held_on' => $in, 'max_marks' => '10']);
    OfflineTest::saveMarks($adm, OfflineTest::find($p3), [$A => ['marks' => '0']]);
    $p4 = OfflineTest::create($adm, ['batch_id' => $b1, 'title' => "ZZ RC old $tag", 'held_on' => $out, 'max_marks' => '10']);
    OfflineTest::saveMarks($adm, OfflineTest::find($p4), [$A => ['marks' => '0']]);
    OfflineTest::publish($adm, $p4);
    // Attendance: A present, B absent, C late in the term; A absent outside it.
    $s1 = Db::insert('class_sessions', ['batch_id' => $b1, 'class_date' => $in, 'starts_at' => '07:00:00', 'ends_at' => '08:00:00', 'status' => 'done']);
    $s2 = Db::insert('class_sessions', ['batch_id' => $b1, 'class_date' => $out, 'starts_at' => '07:00:00', 'ends_at' => '08:00:00', 'status' => 'done']);
    foreach ([[$s1, $A, 'present'], [$s1, $B, 'absent'], [$s1, $C, 'late'], [$s2, $A, 'absent']] as [$ses, $sid, $st]) {
        Db::insert('student_attendance', ['session_id' => $ses, 'student_id' => $sid, 'status' => $st]);
    }
    // Homework: two due in the term; A handed both in, B one.
    $h1 = Db::insert('homework', ['batch_id' => $b1, 'title' => "ZZ RC hw1 $tag", 'due_at' => "$in 21:00:00", 'created_by_id' => $staff['t']]);
    $h2 = Db::insert('homework', ['batch_id' => $b1, 'title' => "ZZ RC hw2 $tag", 'due_at' => "$in 22:00:00", 'created_by_id' => $staff['t']]);
    foreach ([[$h1, $A], [$h2, $A], [$h1, $B]] as [$h, $sid]) {
        Db::insert('homework_submissions', ['homework_id' => $h, 'student_id' => $sid, 'body' => 'done']);
    }

    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'rc');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_rc_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $student = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'rc');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZRC$TAG$x", 'password' => 'secret123']);
        return $jar;
    };

    // ---- adding a term -----------------------------------------------------------------------------
    $ad = $sign('ad');
    $list = http($ad, 'admin/report_cards.php');
    check('the admin\'s page opens with the form', $list['code'] === 200 && str_contains($list['body'], 'Add a term for a batch'));
    $add = static fn(array $f) => http($ad, 'admin/report_cards.php', $f + ['_csrf' => csrf($list['body']), 'batch_id' => $b1, 'title' => "ZZ Term $tag", 'starts_on' => $from, 'ends_on' => $to, 'note' => 'PTM on Saturday']);
    $add(['ends_on' => date('Y-m-d', strtotime('-30 days'))]);
    check('a last day before the first is refused', !Db::value('SELECT 1 FROM report_terms WHERE title = ?', ["ZZ Term $tag"]));
    $r = $add([]);
    $tid = (int)Db::value('SELECT id FROM report_terms WHERE title = ?', ["ZZ Term $tag"]);
    check('a term is added and opens', $tid > 0 && str_contains($r['loc'], 'report_card.php?id=' . $tid));
    check('a teacher cannot add a term', threw(static fn() => ReportCard::create($me('t'), ['batch_id' => $b1, 'title' => 'x', 'starts_on' => $from, 'ends_on' => $to])));
    $term = ReportCard::find($tid);

    // ---- the cards ------------------------------------------------------------------------------------
    $cards = ReportCard::cards($term);
    $ca = $cards[$A];
    check('three tests counted: the class test and two published offline tests in the days', count($ca['tests']) === 3
        && !array_filter($ca['tests'], static fn($t) => str_contains((string)$t['title'], 'unpublished') || str_contains((string)$t['title'], 'old')), json_encode(array_column($ca['tests'], 'title')));
    check('the class test takes its subject from its questions', (bool)array_filter($ca['tests'], static fn($t) => $t['kind'] === 'class' && $t['subject'] === "ZZ RC Physics $tag"));
    check('A: physics 56/70, chemistry 5/10, in all 61/80 = 76.3%', abs($ca['subjects']["ZZ RC Physics $tag"]['pct'] - 80.0) < 0.01 && abs($ca['subjects']["ZZ RC Chemistry $tag"]['pct'] - 50.0) < 0.01
        && abs($ca['overall']['marks'] - 61.0) < 0.01 && abs($ca['overall']['out_of'] - 80.0) < 0.01 && abs($ca['overall']['pct'] - 76.3) < 0.01, json_encode($ca['overall']));
    $cc = $cards[$C];
    check('C: absent and not sat are shown but not counted; 8/10 = 80%', abs($cc['overall']['pct'] - 80.0) < 0.01
        && count(array_filter($cc['tests'], static fn($t) => $t['state'] === 'absent')) === 1 && count(array_filter($cc['tests'], static fn($t) => $t['state'] === 'not_sat')) === 1);
    check('rank on the share: C 1, A 2, B 3 of 3', $cc['rank'] === 1 && $ca['rank'] === 2 && $cards[$B]['rank'] === 3 && $ca['ranked'] === 3);
    check('attendance in the days: A 100%, B 0%, C late counts', $ca['attendance']['pct'] === 100 && $cards[$B]['attendance']['pct'] === 0 && $cc['attendance']['pct'] === 100 && $ca['attendance']['marked'] === 1);
    check('homework in the days: A 2 of 2, B 1, C 0', $ca['homework'] === ['set' => 2, 'handed' => 2] && $cards[$B]['homework']['handed'] === 1 && $cc['homework']['handed'] === 0);
    check('only the batch\'s students', !isset($cards[$D]) && count($cards) === 3);

    // ---- remarks ---------------------------------------------------------------------------------------
    $t = $sign('t');
    $tp = http($t, 'teacher/report_card.php?id=' . $tid);
    check('a teacher of the batch opens the term, names and rolls only', $tp['code'] === 200 && str_contains($tp['body'], 'ZZ Rc A') && str_contains($tp['body'], '76.3%'));
    http($t, 'teacher/report_card.php?id=' . $tid, ['_csrf' => csrf($tp['body']), 'action' => 'remarks', 'remark' => [$A => 'Steady work. Revise vectors.', $B => '']]);
    check('the teacher\'s remark is kept, with who wrote it', ReportCard::card(ReportCard::find($tid), $A)['remark'] === 'Steady work. Revise vectors.'
        && (int)Db::value('SELECT written_by_id FROM report_remarks WHERE term_id = ? AND student_id = ?', [$tid, $A]) === $staff['t']);
    check('a teacher cannot publish or change the term', !ReportCard::mayManage($me('t'), $term) && !str_contains($tp['body'], 'value="publish"') && threw(static fn() => ReportCard::publish($me('t'), $tid)));
    check('a teacher of another batch cannot open it or write on it', !str_contains(http($sign('tx'), 'teacher/report_card.php?id=' . $tid)['body'], 'ZZ Rc A')
        && threw(static fn() => ReportCard::saveRemark($me('tx'), $term, $A, 'x')));
    check('a remark for a student of another batch is refused', threw(static fn() => ReportCard::saveRemark($me('t'), $term, $D, 'x')));
    $tpr = http($t, 'teacher/report_card_print.php?id=' . $tid);
    check('the teacher prints the batch\'s cards, marked as a draft', str_contains($tpr['body'], 'ZZ Rc A') && str_contains($tpr['body'], 'ZZ Rc C') && str_contains($tpr['body'], 'Draft: not published'));

    // ---- before publishing ---------------------------------------------------------------------------------
    $sa = $student('A');
    check('before publishing the student sees nothing', ReportCard::forStudent($A) === [] && !str_contains(http($sa, 'student/report_cards.php')['body'], "ZZ Term $tag")
        && !str_contains(http($sa, 'student/report_card_print.php?id=' . $tid)['body'], '76.3%'));

    // ---- publishing ------------------------------------------------------------------------------------------
    $tp = http($ad, 'admin/report_card.php?id=' . $tid);
    http($ad, 'admin/report_card.php?id=' . $tid, ['_csrf' => csrf($tp['body']), 'action' => 'publish']);
    $term = ReportCard::find($tid);
    check('published, by whom, logged', $term['published_at'] !== null && (int)$term['published_by'] === $staff['ad']
        && (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'report.publish' AND staff_id = ?", [$staff['ad']]) === 1);
    check('only once, and the term is locked', threw(static fn() => ReportCard::publish($me('ad'), $tid))
        && threw(static fn() => ReportCard::update($me('ad'), $tid, ['title' => 'x', 'starts_on' => $from, 'ends_on' => $to])) && threw(static fn() => ReportCard::delete($me('ad'), $tid)));

    // ---- the student and the parent ---------------------------------------------------------------------------
    $ls = http($sa, 'student/report_cards.php');
    check('the student\'s page lists the term with the share and rank', str_contains($ls['body'], "ZZ Term $tag") && str_contains($ls['body'], '76.3%') && str_contains($ls['body'], '2 / 3'));
    check('the menu offers Report cards', str_contains(http($sa, 'student/home.php')['body'], 'Report cards'));
    $doc = http($sa, 'student/report_card_print.php?id=' . $tid);
    check('the card: name, roll, batch, subjects, tests, attendance, homework, the remark without its writer, the note', $doc['code'] === 200
        && str_contains($doc['body'], 'ZZ Rc A') && str_contains($doc['body'], "ZZRC{$TAG}A") && str_contains($doc['body'], '2026-27') && str_contains($doc['body'], "ZZ RC Chemistry $tag")
        && str_contains($doc['body'], "ZZ RC class test $tag") && str_contains($doc['body'], 'Steady work. Revise vectors.') && !str_contains($doc['body'], 'ZZ rc t')
        && str_contains($doc['body'], 'PTM on Saturday') && !str_contains($doc['body'], 'Draft: not published') && !str_contains($doc['body'], 'ZZ Rc B'));
    $sd = $student('D');
    check('a student of another batch cannot open it', !str_contains(http($sd, 'student/report_card_print.php?id=' . $tid)['body'], 'ZZ Rc A') && ReportCard::termForStudent($D, $tid) === null);
    Guardian::link($me('ad'), $A, ['name' => 'ZZ Rc Parent', 'email' => $pemail, 'relation' => 'father']);
    check('the parent\'s overview lists the published term', count(Guardian::overview($A)['reports']) === 1);
    $pj = (string)tempnam(sys_get_temp_dir(), 'rc');
    $jars[] = $pj;
    $lg = http($pj, 'parent/login.php');
    http($pj, 'parent/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $pemail]);
    $lg = http($pj, 'parent/login.php');
    http($pj, 'parent/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($pemail)]);
    $pd = http($pj, 'parent/index.php?child=' . $A);
    check('the parent\'s dashboard links the card', str_contains($pd['body'], 'Report cards') && str_contains($pd['body'], 'parent/report_card.php?child=' . $A . '&amp;id=' . $tid));
    check('the parent opens their child\'s card', str_contains(http($pj, 'parent/report_card.php?child=' . $A . '&id=' . $tid)['body'], 'Steady work. Revise vectors.'));
    check('and not another child\'s', !str_contains(http($pj, 'parent/report_card.php?child=' . $B . '&id=' . $tid)['body'], 'ZZ Rc B'));
    set_setting('show_result_to_student', '0');
    settings_cache(true);
    check('with results hidden from students, neither sees it', ReportCard::forStudent($A) === [] && Guardian::overview($A)['reports'] === []);
    set_setting('show_result_to_student', '1');
    settings_cache(true);

    // ---- the admin's print, an editor, a branch ----------------------------------------------------------------
    $pr = http($ad, 'admin/report_card_print.php?id=' . $tid . '&student=' . $B);
    check('the admin prints one card', str_contains($pr['body'], 'ZZ Rc B') && !str_contains($pr['body'], 'ZZ Rc A'));
    check('an editor is kept out', http($sign('ed'), 'admin/report_cards.php')['code'] !== 200);
    set_setting('branches_enabled', '1');
    settings_cache(true);
    $br1 = Branch::save(['name' => "ZZ RC branch1 $tag"]);
    $br2 = Branch::save(['name' => "ZZ RC branch2 $tag"]);
    $branches = [$br1, $br2];
    Db::run('UPDATE batches SET branch_id = ? WHERE id = ?', [$br1, $b1]);
    Db::insert('staff_branches', ['admin_user_id' => $staff['ad2'], 'branch_id' => $br2]);
    $ad2 = $sign('ad2');
    check('an admin kept to another branch neither lists nor opens it', !str_contains(http($ad2, 'admin/report_cards.php')['body'], "ZZ Term $tag")
        && !str_contains(http($ad2, 'admin/report_card.php?id=' . $tid)['body'], 'ZZ Rc A'));
    set_setting('branches_enabled', (string)$saved['branches_enabled']);
    settings_cache(true);

    // ---- data download and erasing -------------------------------------------------------------------------------
    $ex = MyData::export($A);
    check('the data download has the remark, without its writer', ($ex['report_cards'][0]['remark'] ?? '') === 'Steady work. Revise vectors.' && !isset($ex['report_cards'][0]['writer']));
    MyData::erase($A);
    check('erasing removes the remarks', !Db::value('SELECT 1 FROM report_remarks WHERE student_id = ?', [$A]));

    // ---- the switch -----------------------------------------------------------------------------------------------
    $sb = $student('B');
    set_setting('feature_report_cards', '0');
    settings_cache(true);
    $codes = [http($ad, 'admin/report_cards.php')['code'], http($t, 'teacher/report_cards.php')['code'], http($sb, 'student/report_cards.php')['code']];
    check('switched off: the pages answer not available', $codes === [404, 404, 404], json_encode($codes));
    check('and the parent\'s overview leaves it out', Guardian::overview($B)['reports'] === []);
    set_setting('feature_report_cards', '1');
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
    foreach ($ttests as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE teacher_test_id = ?', [$id]);
        Db::run('DELETE FROM teacher_tests WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM parents WHERE email = ?', [$pemail]);
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$pemail]);
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$pemail]);
    foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $pemail) . '.eml') ?: [] as $fl) {
        @unlink($fl);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM parent_students WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM homework_submissions WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM student_attendance WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM offline_marks WHERE student_id = ?', [$id]);
        Db::run('DELETE FROM quiz_attempts WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM class_sessions WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM homework WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM offline_tests WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM report_terms WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    if ($qids) {
        Db::run('DELETE FROM questions WHERE id IN (' . implode(',', array_map('intval', $qids)) . ')');
    }
    foreach ($chapters as $id) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$id]);
    }
    foreach ($subjects as $id) {
        Db::run('DELETE FROM subjects WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_rc_{$k}_$tag"]);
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
