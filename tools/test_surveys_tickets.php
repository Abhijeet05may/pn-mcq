<?php
// Feedback surveys and tickets (lib/Survey.php, lib/Ticket.php, migration
// 086, release 1.66.0; decisions F71, F72).
// Surveys: a draft and its checks, only a batch's students (and parents),
// opening emails them, an answer once and never joined to who gave it,
// nothing shown before five answers, the NPS score, a teacher's own average,
// closing, deleting, an admin kept to a branch. Tickets: raising (a student,
// a parent about their child only), who sees which, the office's answer
// signed "The office" with an email, a reply opening it again, resolving,
// giving it to an admin, files read only by their own people, the daily
// limit, the figures, the bell and the inbox, the data download, erasing and
// Retention. The pages over HTTP and the Control Panel switches. Removes
// every row and file it made and puts every setting back.
//
//     php tools/test_surveys_tickets.php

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
        $post = captcha_add($jar, $p, $post);
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(.+)$/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'loc' => trim($m[1] ?? ''), 'body' => substr($r, $hs)];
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

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = $batches = $branches = $students = $parents = $surveys = $tickets = $jars = $tmp = [];
$keys = ['staff_2step', 'staff_alert_email', 'branches_enabled', 'student_login', 'feature_surveys', 'feature_tickets', 'feature_parents', 'mail_driver', 'mail_host'];
$saved = [];
foreach ($keys as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('branches_enabled', '1');
set_setting('student_login', 'optional');
set_setting('feature_parents', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
Db::run("DELETE FROM app_settings WHERE setting_key IN ('feature_surveys', 'feature_tickets')");
settings_cache(true);
Branch::forget();
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience IN ('role:teacher', 'role:admin')");
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$upload = static function (string $name) use ($png, &$tmp): array {
    $f = (string)tempnam(sys_get_temp_dir(), 'tk');
    file_put_contents($f, $png);
    $tmp[] = $f;
    return ['name' => $name, 'type' => 'image/png', 'tmp_name' => $f, 'error' => UPLOAD_ERR_OK, 'size' => strlen($png)];
};

try {
    Db::run("DELETE FROM staff_permissions WHERE audience IN ('role:teacher', 'role:admin')");
    StaffAccess::reset();
    foreach (['ad' => ROLE_ADMIN, 'lim' => ROLE_ADMIN, 'ad2' => ROLE_ADMIN, 't' => ROLE_TEACHER, 'ed' => ROLE_EDITOR] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_st_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ st $k",
            'role' => $role, 'email' => "zz.st.$k.$tag@example.com"]);
    }
    $st = static fn(string $k): array => Db::one('SELECT * FROM admin_users WHERE id = ?', [$staff[$k]]);
    $br1 = Branch::save(['name' => "ZZ ST North $tag", 'is_active' => 1]);
    $br2 = Branch::save(['name' => "ZZ ST South $tag", 'is_active' => 1]);
    array_push($branches, $br1, $br2);
    Db::insert('staff_branches', ['admin_user_id' => $staff['lim'], 'branch_id' => $br2]);
    $b1 = Batch::save(['name' => "ZZ ST1 $tag", 'is_active' => 1, 'branch_id' => $br1]);
    $b2 = Batch::save(['name' => "ZZ ST2 $tag", 'is_active' => 1, 'branch_id' => $br2]);
    array_push($batches, $b1, $b2);
    Batch::addTeacher($b1, $staff['t'], 0);
    $mk = static function (string $x, int $batch, int $branch) use ($TAG, $tag, &$students): int {
        $id = Student::save(0, ['roll_no' => "ZZST$TAG$x", 'name' => "ZZ St $x", 'email' => "zz.st.$x.$tag@example.com",
            'batch_id' => $batch, 'branch_id' => $branch, 'is_active' => 1], 'secret123');
        Db::run('UPDATE students SET branch_id = ? WHERE id = ?', [$branch, $id]);
        consent_ok($id);
        $students[$x] = $id;
        return $id;
    };
    $sA = $mk('A', $b1, $br1);
    foreach (['B', 'C', 'D', 'E'] as $x) {
        $mk($x, $b1, $br1);
    }
    $sZ = $mk('Z', $b2, $br2);
    $ad = $st('ad');
    Guardian::link($ad, $sA, ['name' => 'ZZ St Mother', 'email' => "zz.st.parent.$tag@example.com", 'phone' => '9810077771', 'relation' => 'mother']);
    $pid = (int)Db::value('SELECT parent_id FROM parent_students WHERE student_id = ?', [$sA]);
    $parents[] = $pid;
    $parent = Guardian::find($pid);

    // ---- surveys: a draft ------------------------------------------------------------------------
    check('a survey needs a question', refused(fn() => Survey::create($ad, ['title' => 'x', 'audience' => 'students', 'batch_id' => $b1]), 'at least one'));
    check('rating teachers needs one batch', refused(fn() => Survey::create($ad, ['title' => 'x', 'audience' => 'students', 'batch_id' => 0, 'teachers' => 1]), 'one batch'));
    check('an admin kept to a branch cannot ask every batch', refused(fn() => Survey::create($st('lim'), ['title' => 'x', 'audience' => 'students', 'batch_id' => 0, 'nps' => 1]), 'every branch'));
    check('a closing time in the past is refused', refused(fn() => Survey::create($ad, ['title' => 'x', 'audience' => 'students', 'batch_id' => $b1, 'nps' => 1, 'closes_at' => '2020-01-01 10:00']), 'later'));
    $surveys[] = $sv = Survey::create($ad, ['title' => "ZZ Term feedback $tag", 'audience' => 'both', 'batch_id' => $b1, 'teachers' => 1, 'nps' => 1,
        'ratings' => "How useful are the notes?\n\n", 'texts' => 'What should we do better?']);
    $s = Survey::forAdmin($sv, $ad);
    check('a draft with the teacher, NPS, a rating and a written question', $s && $s['status'] === 'draft' && array_column($s['questions'], 'kind') === ['teacher', 'nps', 'rating', 'text']
        && str_contains($s['questions'][0]['prompt'], 'ZZ st t'));
    check('a draft reaches nobody', Survey::forStudent($sA) === []);
    check('an admin kept to another branch does not see it', Survey::forAdmin($sv, $st('lim')) === null);
    Notify::$allowExampleDomains = true;
    $n = Survey::open($ad, $sv);
    Notify::$allowExampleDomains = false;
    check('opening emails the batch\'s students and the parent', $n === 6 && (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'survey_open' AND ref = ?", ['survey:' . $sv]) === 6);
    check('opening is a line in Staff activity', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'survey.open' AND staff_id = ?", [$staff['ad']]));
    check('it reaches the batch\'s students', count(Survey::forStudent($sA)) === 1 && Survey::forStudent($sZ) === []);
    check('and the parent, naming the child', ($fp = Survey::forParent($parent)) && $fp[0]['child'] === 'ZZ St A');
    $q = array_column($s['questions'], 'id', 'kind');
    $ans = static fn(int $t, int $nps, int $r, string $w = ''): array => ['q' . $q['teacher'] => (string)$t, 'q' . $q['nps'] => (string)$nps, 'q' . $q['rating'] => (string)$r, 'q' . $q['text'] => $w];
    check('every number must be answered', refused(fn() => Survey::answer('s', $sA, $sv, ['q' . $q['teacher'] => '4']), 'every question'));
    check('a number out of range is refused', refused(fn() => Survey::answer('s', $sA, $sv, $ans(6, 9, 3)), 'every question'));
    check('a student of another batch cannot answer', refused(fn() => Survey::answer('s', $sZ, $sv, $ans(4, 9, 3)), 'not open to you'));
    Survey::answer('s', $sA, $sv, $ans(4, 10, 3, "ZZ more tests $tag"));
    check('an answer once only', refused(fn() => Survey::answer('s', $sA, $sv, $ans(4, 10, 3)), 'already'));
    check('the list says it is answered', (int)Survey::forStudent($sA)[0]['answered'] === 1);
    $cols = array_column(Db::all('SHOW COLUMNS FROM survey_responses'), 'Field');
    check('an answer keeps no person and no time', $cols === ['id', 'survey_id', 'role', 'answers']);
    check('who answered keeps no time', array_column(Db::all('SHOW COLUMNS FROM survey_takers'), 'Field') === ['survey_id', 'taker']);
    check('nothing is shown before five answers', Survey::results(Survey::forAdmin($sv, $ad)) === null);
    check('a teacher sees the count, not the average, under five', ($ft = Survey::forTeacher($staff['t'])) && $ft[0]['n'] === 1 && !$ft[0]['shown'] && !isset($ft[0]['avg']));
    Survey::answer('p', $pid, $sv, $ans(5, 9, 5), $parent);
    check('the parent answers once too', refused(fn() => Survey::answer('p', $pid, $sv, $ans(5, 9, 5), $parent), 'already'));
    foreach (['B' => [2, 6, 2], 'C' => [3, 8, 4], 'D' => [5, 0, 1]] as $x => [$t, $nps, $r]) {
        Survey::answer('s', $students[$x], $sv, $ans($t, $nps, $r));
    }
    $res = Survey::results(Survey::forAdmin($sv, $ad));
    check('from five answers the results show', $res !== null);
    check('the teacher\'s average', $res[(int)$q['teacher']]['avg'] == 3.8 && $res[(int)$q['teacher']]['dist'][4] === 1);
    // NPS: 10 and 9 promote, 8 passive, 6 and 0 detract: (2 - 2) / 5 = 0.
    check('the NPS score', $res[(int)$q['nps']]['score'] === 0 && $res[(int)$q['nps']]['promoters'] === 2 && $res[(int)$q['nps']]['detractors'] === 2);
    check('written answers, only those given', $res[(int)$q['text']]['texts'] === ["ZZ more tests $tag"]);
    $ft = Survey::forTeacher($staff['t']);
    check('the teacher sees their own average from five', $ft && $ft[0]['shown'] && $ft[0]['avg'] == 3.8 && !isset($ft[0]['texts']));
    check('the inbox asks a student who has not answered', in_array('A survey for you', array_column(Inbox::student($students['E']), 'title'), true)
        && !in_array('A survey for you', array_column(Inbox::student($sA), 'title'), true));
    check('the data download names the survey, not the answers', Survey::export('s', $sA) === ["ZZ Term feedback $tag"]);
    Survey::erase('s', $students['D']);
    check('erasing forgets who answered and keeps the answers', !Db::value('SELECT 1 FROM survey_takers WHERE taker = ?', ['s:' . $students['D']])
        && (int)Db::value('SELECT COUNT(*) FROM survey_responses WHERE survey_id = ?', [$sv]) === 5);
    check('an open survey cannot be deleted', refused(fn() => Survey::delete($ad, $sv), 'Close'));

    // ---- surveys over HTTP ------------------------------------------------------------------------
    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'st');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_st_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $jad = $sign('ad');
    $r = http($jad, 'admin/surveys.php');
    check('the admin\'s list shows the survey and its answers', $r['code'] === 200 && str_contains($r['body'], "ZZ Term feedback $tag"));
    $r = http($jad, 'admin/surveys.php?id=' . $sv);
    check('the admin sees the results, never a name', $r['code'] === 200 && str_contains($r['body'], "ZZ more tests $tag") && !str_contains($r['body'], 'ZZ St A') && !str_contains($r['body'], 'ZZ St Mother'));
    $p = http($jad, 'admin/surveys.php', ['_csrf' => csrf($r['body']), 'action' => 'create', 'title' => "ZZ Web survey $tag", 'audience' => 'students', 'batch_id' => $b1, 'ratings' => 'How are the classes?']);
    $sv2 = (int)Db::value('SELECT id FROM surveys WHERE title = ?', ["ZZ Web survey $tag"]);
    $surveys[] = $sv2;
    check('a survey made from the page is a draft', $p['code'] === 302 && $sv2 > 0 && Survey::forAdmin($sv2, $ad)['status'] === 'draft');
    $ja = (string)tempnam(sys_get_temp_dir(), 'st');
    $jars[] = $ja;
    $l = http($ja, 'student/login.php')['body'];
    http($ja, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZST{$TAG}E", 'password' => 'secret123']);
    $r = http($ja, 'student/surveys.php');
    check('the student\'s page lists the open survey', $r['code'] === 200 && str_contains($r['body'], "ZZ Term feedback $tag") && !str_contains($r['body'], "ZZ Web survey $tag"));
    $f = http($ja, 'student/surveys.php?id=' . $sv);
    check('the form says it is anonymous', $f['code'] === 200 && str_contains($f['body'], 'anonymous'));
    $p = http($ja, 'student/surveys.php?id=' . $sv, ['_csrf' => csrf($f['body'])] + $ans(3, 7, 4));
    check('a student answers from the page', $p['code'] === 302 && (bool)Db::value('SELECT 1 FROM survey_takers WHERE survey_id = ? AND taker = ?', [$sv, 's:' . $students['E']]));
    check('the menu has Surveys', str_contains(http($ja, 'student/home.php')['body'], 'student/surveys.php'));
    $jt = $sign('t');
    $r = http($jt, 'teacher/my_feedback.php');
    check('the teacher\'s page shows their average', $r['code'] === 200 && str_contains($r['body'], "ZZ Term feedback $tag") && str_contains($r['body'], 'Average'));
    check('an editor cannot open the surveys page', http($sign('ed'), 'admin/surveys.php')['code'] !== 200);
    Survey::close($ad, $sv);
    check('a closed survey takes no answer', refused(fn() => Survey::answer('s', $students['B'], $sv, $ans(3, 3, 3)), 'not open'));
    Survey::delete($ad, $sv2);
    check('a draft is deleted', Survey::forAdmin($sv2, $ad) === null);

    // ---- tickets ----------------------------------------------------------------------------------
    $vA = Ticket::studentViewer($sA);
    $vP = Ticket::parentViewer($parent);
    $vAd = Ticket::staffViewer($ad);
    check('a ticket needs a category', refused(fn() => Ticket::raise($vA, 0, 'nope', 'Fan broken', 'The fan in room 2'), 'what it is about'));
    check('and a subject', refused(fn() => Ticket::raise($vA, 0, 'facilities', 'x', 'The fan in room 2'), 'subject'));
    $tickets[] = $t1 = Ticket::raise($vA, 0, 'facilities', "ZZ Fan broken $tag", 'The fan in room 2 does not work.', [$upload('fan.png')]);
    check('a parent raises only about their own child', refused(fn() => Ticket::raise($vP, $sZ, 'fees', 'Fee receipt', 'Please send it'), 'your children'));
    $tickets[] = $t2 = Ticket::raise($vP, $sA, 'fees', "ZZ Fee receipt $tag", 'Please send the receipt for May.');
    $row = Ticket::find($vA, $t1);
    check('the ticket takes the student\'s branch and waits', $row && (int)$row['branch_id'] === $br1 && $row['status'] === 'open');
    check('a student does not see the parent\'s ticket', Ticket::find($vA, $t2) === null && count(Ticket::list($vA)) === 1);
    check('a parent does not see the student\'s', Ticket::find($vP, $t1) === null && count(Ticket::list($vP)) === 1);
    check('an admin of another branch does not see it', Ticket::find(Ticket::staffViewer($st('lim')), $t1) === null && Ticket::find($vAd, $t1) !== null);
    check('waiting for the office', Ticket::waitingCount($ad) >= 2 && Ticket::waitingCount($st('lim')) === 0);
    $bell = Notices::forStaff($ad, 50);
    check('the admin\'s bell lists it', (bool)array_filter($bell, static fn($i) => $i['key'] === 'tickets' && str_contains($i['text'], "ZZ Fan broken $tag")));
    Notify::$allowExampleDomains = true;
    Ticket::reply($vAd, $t1, 'We will fix it tomorrow.');
    Notify::$allowExampleDomains = false;
    $row = Ticket::find($vA, $t1);
    check('the office\'s answer marks it answered and times it', $row['status'] === 'answered' && $row['first_reply_at'] !== null);
    check('the student is emailed', (bool)Db::value("SELECT 1 FROM mail_queue WHERE kind = 'ticket_reply' AND to_email = ? AND ref LIKE ?", ["zz.st.a.$tag@example.com", 'ticket:' . $t1 . ':%']));
    $msgs = Ticket::messages($vA, $row);
    check('the student sees "The office", never the name', $msgs[1]['who'] === 'The office' && $msgs[0]['who'] === 'You');
    check('staff see who answered', Ticket::messages($vAd, $row)[1]['who'] === 'ZZ st ad');
    check('the student\'s inbox says it was answered', in_array('Ticket answered', array_column(Inbox::student($sA), 'title'), true));
    Ticket::resolve($vAd, $t1);
    check('resolved, with the time', ($row = Ticket::find($vA, $t1))['status'] === 'resolved' && $row['resolved_at'] !== null);
    Ticket::reply($vA, $t1, 'It broke again.');
    check('the person writing again opens it again', ($row = Ticket::find($vA, $t1))['status'] === 'open' && $row['resolved_at'] === null);
    check('a ticket goes only to an admin who may see it', refused(fn() => Ticket::assign($ad, $t1, $staff['ed']), 'admin') && refused(fn() => Ticket::assign($ad, $t1, $staff['lim']), 'admin'));
    Ticket::assign($ad, $t1, $staff['ad2']);
    check('given to an admin, with a line in Staff activity', (int)Ticket::find($vAd, $t1)['assigned_to'] === $staff['ad2']
        && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'ticket.assign' AND staff_id = ?", [$staff['ad']]));
    check('"given to me" filters', count(Ticket::list(Ticket::staffViewer($st('ad2')), '', '', true)) === 1 && Ticket::list($vAd, '', '', true) === []);
    $stats = Ticket::stats(30, $ad);
    check('the figures count raised and unresolved', $stats['raised'] >= 2 && $stats['unresolved'] >= 2 && $stats['first_min'] !== null);
    check('a span reads as hours and days', Ticket::span(45) === '45 min' && Ticket::span(200) === '3 h 20 min' && Ticket::span(1500) === '1 day 1 h');
    $mid = (int)Db::value('SELECT MIN(id) FROM ticket_messages WHERE ticket_id = ?', [$t1]);
    $file = Ticket::file($vA, $mid, 0);
    check('the student reads their own file', $file && $file['ext'] === 'png' && is_file(APP_ROOT . '/' . $file['path']));
    check('another student and the parent do not', Ticket::file(Ticket::studentViewer($sZ), $mid, 0) === null && Ticket::file($vP, $mid, 0) === null);
    check('an admin of another branch does not', Ticket::file(Ticket::staffViewer($st('lim')), $mid, 0) === null);
    $vB = Ticket::studentViewer($students['B']);
    for ($i = 0; $i < Ticket::DAILY_MAX; $i++) {
        $tickets[] = Ticket::raise($vB, 0, 'other', "ZZ Many $i $tag", 'One more thing.');
    }
    check('at most ' . Ticket::DAILY_MAX . ' tickets a day', refused(fn() => Ticket::raise($vB, 0, 'other', 'ZZ One too many', 'Again.'), 'today'));
    $ex = Ticket::export('student', $sA);
    check('the data download has the ticket and its messages', count($ex) === 1 && count($ex[0]['messages']) === 3 && $ex[0]['messages'][0]['files'] === ['fan.png']);
    check('the parent\'s download has theirs', count(Ticket::export('parent', $pid)) === 1);

    // ---- tickets over HTTP -----------------------------------------------------------------------
    $r = http($jad, 'admin/tickets.php');
    check('the admin\'s list shows them, a parent as "Parent of"', $r['code'] === 200 && str_contains($r['body'], "ZZ Fan broken $tag") && str_contains($r['body'], 'Parent of ZZ St A')
        && !str_contains($r['body'], "zz.st.parent.$tag"));
    $r = http($jad, 'admin/tickets.php?id=' . $t1);
    check('one ticket with its messages and file', $r['code'] === 200 && str_contains($r['body'], 'It broke again.') && str_contains($r['body'], 'ticket_file.php?m=' . $mid));
    check('the admin opens the file', http($jad, 'admin/ticket_file.php?m=' . $mid . '&i=0')['code'] === 200);
    $p = http($jad, 'admin/tickets.php', ['_csrf' => csrf($r['body']), 'action' => 'reply', 'id' => $t1, 'body' => 'Fixed now.', 'resolve' => 1]);
    check('the admin answers and resolves from the page', $p['code'] === 302 && Ticket::find($vA, $t1)['status'] === 'resolved');
    $r = http($ja, 'student/tickets.php');
    check('a student without tickets sees the form', $r['code'] === 200 && str_contains($r['body'], 'Raise a ticket'));
    $p = http($ja, 'student/tickets.php', ['_csrf' => csrf($r['body']), 'action' => 'raise', 'category' => 'technical', 'subject' => "ZZ App slow $tag", 'body' => 'The test page loads slowly.']);
    $t3 = (int)Db::value('SELECT id FROM tickets WHERE subject = ?', ["ZZ App slow $tag"]);
    $tickets[] = $t3;
    check('a student raises one from the page', $p['code'] === 302 && $t3 > 0 && (int)Db::value('SELECT student_id FROM tickets WHERE id = ?', [$t3]) === $students['E']);
    check('they open it, not another\'s', http($ja, 'student/tickets.php?id=' . $t3)['code'] === 200 && str_contains(http($ja, 'student/tickets.php?id=' . $t1)['loc'], 'tickets'));
    check('and not another\'s file', http($ja, 'student/ticket_file.php?m=' . $mid . '&i=0')['code'] === 404);
    $r = http($ja, 'student/tickets.php?id=' . $t3);
    http($ja, 'student/tickets.php?id=' . $t3, ['_csrf' => csrf($r['body']), 'action' => 'resolve', 'id' => $t3]);
    check('they mark it solved', Ticket::find(Ticket::studentViewer($students['E']), $t3)['status'] === 'resolved');

    // The parent, signed in with a code.
    $pj = (string)tempnam(sys_get_temp_dir(), 'st');
    $jars[] = $pj;
    $lg = http($pj, 'parent/login.php');
    http($pj, 'parent/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => "zz.st.parent.$tag@example.com"]);
    $cp = http($pj, 'parent/login.php');
    http($pj, 'parent/login.php', ['_csrf' => csrf($cp['body']), 'step' => 'code', 'code' => lastCode("zz.st.parent.$tag@example.com")]);
    $r = http($pj, 'parent/tickets.php');
    check('the parent\'s page lists their ticket, not the child\'s', $r['code'] === 200 && str_contains($r['body'], "ZZ Fee receipt $tag") && !str_contains($r['body'], "ZZ Fan broken $tag"));
    $p = http($pj, 'parent/tickets.php', ['_csrf' => csrf($r['body']), 'action' => 'raise', 'child' => $sA, 'category' => 'academic', 'subject' => "ZZ Extra class $tag", 'body' => 'Is there an extra class on Sunday?']);
    $t4 = (int)Db::value('SELECT id FROM tickets WHERE subject = ?', ["ZZ Extra class $tag"]);
    $tickets[] = $t4;
    check('a parent raises one from the page', $p['code'] === 302 && $t4 > 0 && (int)Db::value('SELECT parent_id FROM tickets WHERE id = ?', [$t4]) === $pid);
    check('the parent\'s menu has Tickets', str_contains($r['body'], 'parent/tickets.php'));

    // ---- erasing, Retention, the switches -------------------------------------------------------
    $path = APP_ROOT . '/' . $file['path'];
    Db::run("UPDATE tickets SET status = 'resolved', updated_at = NOW() - INTERVAL " . (Privacy::TICKET_MONTHS + 1) . ' MONTH WHERE id = ?', [$t1]);
    check('Retention deletes an old resolved ticket and its file', Ticket::purgeOld(date('Y-m-d H:i:s', strtotime('-' . Privacy::TICKET_MONTHS . ' months'))) >= 1
        && !Db::value('SELECT 1 FROM tickets WHERE id = ?', [$t1]) && !is_file($path));
    Ticket::eraseParent($pid);
    check('a parent\'s erase takes their tickets', !Db::value('SELECT 1 FROM tickets WHERE parent_id = ?', [$pid]));
    Ticket::eraseStudent($students['B']);
    check('a student\'s erase takes the tickets about them', !Db::value('SELECT 1 FROM tickets WHERE student_id = ?', [$students['B']]));
    Features::set('tickets', false);
    Features::set('surveys', false);
    check('switched off, the pages are not there', http($jad, 'admin/tickets.php')['code'] === 404 && http($jad, 'admin/surveys.php')['code'] === 404
        && http($ja, 'student/tickets.php')['code'] === 404 && http($jt, 'teacher/my_feedback.php')['code'] === 404);
    check('and nothing reaches students', Survey::forStudent($sA) === [] && !str_contains(http($ja, 'student/home.php')['body'], 'student/tickets.php'));
} finally {
    Notify::$allowExampleDomains = false;
    foreach ($tickets as $id) {
        foreach (Db::all('SELECT files FROM ticket_messages WHERE ticket_id = ? AND files IS NOT NULL', [$id]) as $m) {
            foreach (Homework::files($m['files']) as $f) {
                Homework::remove($f['path'], Ticket::DIR);
            }
        }
        Db::run('DELETE FROM tickets WHERE id = ?', [$id]);
    }
    foreach ($surveys as $id) {
        Db::run('DELETE FROM surveys WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM mail_queue WHERE (kind = 'survey_open' AND ref IN ('survey:" . implode("','survey:", array_map('intval', $surveys ?: [0])) . "')) OR to_email LIKE ?", ["zz.st.%.$tag@example.com"]);
    Db::run("DELETE FROM staff_permissions WHERE audience IN ('role:teacher', 'role:admin')");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($parents as $id) {
        Db::run('DELETE FROM parents WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM otp_codes WHERE target = ?', ["zz.st.parent.$tag@example.com"]);
    Db::run('DELETE FROM consents WHERE email = ?', ["zz.st.parent.$tag@example.com"]);
    foreach ($students as $id) {
        foreach (['consents', 'student_logins', 'student_sessions'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM survey_takers WHERE taker = ?', ['s:' . $id]);
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $id]);
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_st_{$k}_$tag"]);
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
