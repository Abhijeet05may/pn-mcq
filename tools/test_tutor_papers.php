<?php
// Teacher users' papers (migration 064): no access, no paper; the super admin
// opens access until a day and chooses the chapters teachers may use (both in
// the staff log); a teacher user takes questions only from those chapters,
// never a coming group test's, within the papers a month and questions a paper
// they are allowed; staff and teacher users never see each other's papers;
// the print carries the teacher's own institute and logo and a line naming
// them as licensee; access that ended stops new papers, new questions and
// printing (1.77.0); deleting the account takes their papers. Removes everything
// it made, and puts settings back.
//
//     php tools/test_tutor_papers.php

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
check('migration 064 has run here', (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chapters' AND COLUMN_NAME = 'tutor_open'"));

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$email = "zz.tp.$tag@example.com";
$staff = [];
$chapters = [];
$qids = [];
$group = 0;
$jars = [];
$saved = [];
foreach (['tutor_free_papers_month', 'staff_2step', 'staff_alert_email', 'tutors_enabled', 'tutor_papers_month', 'tutor_paper_questions', 'mail_driver', 'mail_host'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('tutors_enabled', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
// These checks are about accounts with no free plan (1.79.0 adds one; tools/test_tutor_free_plan.php covers it).
set_setting('tutor_free_papers_month', '0');
settings_cache(true);
$openBefore = array_map('intval', array_column(Db::all('SELECT id FROM chapters WHERE tutor_open = 1'), 'id'));
$logFile = APP_ROOT . '/logs/app-error.log';
clearstatcache();
$logAt = is_file($logFile) ? filesize($logFile) : 0;
$jar = static function () use (&$jars): string {
    $j = (string)tempnam(sys_get_temp_dir(), 'tp');
    $jars[] = $j;
    return $j;
};

try {
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapters = [
        Db::insert('chapters', ['name' => "ZZ TP sold $tag", 'category' => $course, 'is_visible' => 1]),
        Db::insert('chapters', ['name' => "ZZ TP kept $tag", 'category' => $course, 'is_visible' => 1]),
    ];
    [$sold, $kept] = $chapters;
    for ($i = 1; $i <= 6; $i++) {
        $qids[] = Db::insert('questions', ['chapter_id' => $sold, 'category' => $course, 'question_type' => 'single', 'question' => "ZZ TP sold q$i $tag",
            'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '2', 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    }
    $keptQ = $qids[] = Db::insert('questions', ['chapter_id' => $kept, 'category' => $course, 'question_type' => 'single', 'question' => "ZZ TP kept q $tag",
        'option1' => 'a', 'option2' => 'b', 'correct_options' => '1', 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    $fixed = $qids[] = Db::insert('questions', ['chapter_id' => $sold, 'category' => $course, 'question_type' => 'single', 'question' => "ZZ TP in a coming group test $tag",
        'option1' => 'a', 'option2' => 'b', 'correct_options' => '1', 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    $pattern = (int)Db::value('SELECT id FROM exam_patterns ORDER BY id LIMIT 1');
    $group = Db::insert('group_tests', ['code' => 'ZT' . strtoupper($tag), 'title' => "ZZ TP group $tag", 'made_by' => 'staff', 'category' => $course, 'pattern_id' => $pattern,
        'question_count' => 1, 'starts_at' => date('Y-m-d H:i:s', strtotime('+1 day')), 'duration_min' => 60, 'ends_at' => date('Y-m-d H:i:s', strtotime('+1 day +1 hour')), 'status' => 'scheduled']);
    Db::insert('group_test_questions', ['group_test_id' => $group, 'question_id' => $fixed, 'section_id' => 0, 'q_order' => 1]);

    // ---- a teacher user signs up --------------------------------------------------------------------
    $tid = Tutor::create($email, ['name' => 'Meera Joshi', 'institute_name' => "ZZ Meera Classes $tag", 'consent' => 1]);
    $tu = Tutor::find($tid);
    $who = Tutor::who($tu);
    $t = $jar();
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($email)]);
    $pp = http($t, 'tutor/papers.php');
    check('without access, no paper can be started', $pp['code'] === 200 && str_contains($pp['body'], 'do not have access') && !str_contains($pp['body'], 'Start a paper')
        && threw(static fn() => PrintPaper::create($who, ['kind' => 'dpp', 'title' => 'x'])));

    // ---- the super admin opens access and chooses chapters --------------------------------------------
    $staff['su'] = Db::insert('admin_users', ['username' => "zz_tp_su_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ tp su', 'role' => ROLE_SUPER]);
    $su = $jar();
    $h = http($su, 'super/login.php')['body'];
    http($su, 'super/login.php', ['_csrf' => csrf($h), 'username' => "zz_tp_su_$tag", 'password' => $pw]);
    $sp = http($su, 'superadmin/admin/tutors.php');
    check('the super admin\'s page lists chapters to open', str_contains($sp['body'], 'Chapters teachers may use') && str_contains($sp['body'], "ZZ TP sold $tag"));
    http($su, 'superadmin/admin/tutors.php', ['_csrf' => csrf($sp['body']), 'action' => 'access', 'id' => $tid, 'until' => date('Y-m-d', strtotime('+30 days')), 'papers' => '2', 'questions' => '4']);
    http($su, 'superadmin/admin/tutors.php', ['_csrf' => csrf($sp['body']), 'action' => 'chapters', 'chapter_ids' => array_merge($openBefore, [$sold])]);
    $tu = Tutor::find($tid);
    check('access until a day, with limits of their own, logged', $tu['access_until'] === date('Y-m-d', strtotime('+30 days')) && (int)$tu['papers_month'] === 2 && (int)$tu['paper_questions'] === 4
        && (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'tutor.access' AND staff_id = ?", [$staff['su']]) === 1);
    check('only the ticked chapters are open, logged', (int)Db::value('SELECT tutor_open FROM chapters WHERE id = ?', [$sold]) === 1 && (int)Db::value('SELECT tutor_open FROM chapters WHERE id = ?', [$kept]) === 0
        && (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'tutor.chapters' AND staff_id = ?", [$staff['su']]) === 1);

    // ---- building a paper -----------------------------------------------------------------------------
    $pp = http($t, 'tutor/papers.php');
    check('with access the page offers to start a paper', str_contains($pp['body'], 'Start an empty paper') && str_contains($pp['body'], '0 of 2 papers'));
    $r = http($t, 'tutor/papers.php', ['_csrf' => csrf($pp['body']), 'title' => "ZZ TP DPP $tag", 'kind' => 'dpp', 'header_name' => "ZZ Meera Classes $tag", 'show_marks' => '1']);
    $pid = (int)Db::value("SELECT id FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ?", [$tid]);
    check('a paper is started as theirs', $pid > 0 && str_contains($r['loc'], 'tutor/paper.php?id=' . $pid));
    $chs = array_map('intval', array_column(PrintPaper::chapters($who), 'id'));
    check('they are offered only the open chapters', in_array($sold, $chs, true) && !in_array($kept, $chs, true));
    check('a closed chapter\'s questions are refused', threw(static fn() => PrintPaper::addRandom($who, $pid, $kept, '', '', 2)) && threw(static fn() => PrintPaper::addBank($who, $pid, [$keptQ])));
    $bp = http($t, 'tutor/paper.php?id=' . $pid);
    http($t, 'tutor/paper.php?id=' . $pid, ['_csrf' => csrf($bp['body']), 'action' => 'random', 'chapter_id' => $sold, 'count' => '10', 'section' => 'A', 'marks' => '4']);
    $items = PrintPaper::items(PrintPaper::find($pid));
    check('questions a paper is their limit (4), and a coming group test\'s is never offered', count($items) === 4
        && !in_array($fixed, array_map(static fn($i) => (int)$i['bank_question_id'], $items), true), (string)count($items));
    check('a fifth is refused', threw(static fn() => PrintPaper::addBank($who, $pid, [$qids[0], $qids[1], $qids[2], $qids[3], $qids[4], $qids[5]])) || count(PrintPaper::items(PrintPaper::find($pid))) === 4);

    // ---- printing -------------------------------------------------------------------------------------
    $out = http($t, 'tutor/paper_out.php?id=' . $pid);
    check('the print carries their institute and the licence line, not ours', $out['code'] === 200 && str_contains($out['body'], "ZZ Meera Classes $tag")
        && str_contains($out['body'], 'Licensed to Meera Joshi (' . $email . ')') && str_contains($out['body'], 'ZZ TP sold q'));
    $key = http($t, 'tutor/paper_out.php?id=' . $pid . '&key=1');
    check('they print the answer key too', str_contains($key['body'], 'Answer key · Set A') && str_contains($key['body'], '(b)'));

    // ---- staff and teacher users apart -----------------------------------------------------------------
    $staffPaper = PrintPaper::create(['id' => $staff['su'], 'role' => ROLE_SUPER], ['kind' => 'test', 'title' => "ZZ TP staff paper $tag"]);
    check('a teacher user never sees a staff paper, nor the staff theirs', !PrintPaper::forStaff($who, $staffPaper) && !PrintPaper::forStaff(['id' => $staff['su'], 'role' => ROLE_SUPER], $pid)
        && !in_array($pid, array_map('intval', array_column(PrintPaper::listFor(['id' => $staff['su'], 'role' => ROLE_SUPER]), 'id')), true)
        && array_map('intval', array_column(PrintPaper::listFor($who), 'id')) === [$pid]);
    check('a staff member with the same id is not the teacher user', !PrintPaper::forStaff(['id' => $tid, 'role' => ROLE_EDITOR], $pid));

    // ---- the month's limit and access that ends ----------------------------------------------------------
    $second = PrintPaper::create($who, ['kind' => 'dpp', 'title' => "ZZ TP second $tag"]);
    check('papers a month is their limit (2)', threw(static fn() => PrintPaper::create($who, ['kind' => 'dpp', 'title' => 'third'])) && !Tutor::paperAccess(Tutor::find($tid))['can_start']);
    check('a refused paper leaves nothing behind', (int)Db::value("SELECT COUNT(*) FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ?", [$tid]) === 2
        && (int)Db::value('SELECT COUNT(*) FROM tutor_paper_log WHERE tutor_id = ?', [$tid]) === 2);
    // Migration 091: a paper made, printed and deleted still counts, so deleting never gives its place back.
    $dp = http($t, 'tutor/paper.php?id=' . $second);
    http($t, 'tutor/paper.php?id=' . $second, ['_csrf' => csrf($dp['body']), 'action' => 'delete']);
    check('a deleted paper still counts this month, and no new one can be made', !PrintPaper::find($second) && Tutor::papersThisMonth($tid) === 2
        && threw(static fn() => PrintPaper::create($who, ['kind' => 'dpp', 'title' => 'after delete']), 'papers'));
    $pp = http($t, 'tutor/papers.php');
    check('the page says the month is used up after a delete', str_contains($pp['body'], '2 of 2 papers') && !str_contains($pp['body'], 'name="action" value="template"'));
    // 1.76.3: the papers as cards, with tabs by kind and a search.
    check('each paper is a card with Open, Print and Answer key', substr_count($pp['body'], 'class="tp-card"') === 1
        && str_contains($pp['body'], 'tutor/paper_out.php?id=' . $pid . '&amp;key=1') && str_contains($pp['body'], 'class="tp-kind k-')
        && str_contains($pp['body'], 'class="tp-usage full"'));
    $kindOf = (string)PrintPaper::find($pid)['kind'];
    check('a tab for each kind they have, with its count', (bool)preg_match('/kind=' . $kindOf . '"[^>]*>[^<]+<span class="tp-n">1<\/span>/', $pp['body']));
    $other = $kindOf === 'test' ? 'dpp' : 'test';
    check('a tab filters the cards, and a kind they have none of shows none', str_contains(http($t, 'tutor/papers.php?kind=' . $kindOf)['body'], 'class="tp-card"')
        && str_contains(http($t, 'tutor/papers.php?kind=' . $other)['body'], 'No paper matches'));
    check('the search finds by title, and says when nothing matches', str_contains(http($t, 'tutor/papers.php?q=' . rawurlencode(mb_substr((string)PrintPaper::find($pid)['title'], 0, 6)))['body'], 'class="tp-card"')
        && str_contains(http($t, 'tutor/papers.php?q=zz-no-such-paper')['body'], 'No paper matches'));
    Db::run('UPDATE tutors SET access_until = ? WHERE id = ?', [date('Y-m-d', strtotime('-1 day')), $tid]);
    $bp = http($t, 'tutor/paper.php?id=' . $pid);
    check('access that ended stops new questions, and says so', str_contains($bp['body'], 'Your access ended') && !str_contains($bp['body'], 'name="action" value="random"'));
    // 1.77.0: printing is the plan's too; the papers stay.
    $po = http($t, 'tutor/paper_out.php?id=' . $pid . '&key=1');
    check('nor do papers print once access ended (the answer key neither); the papers stay', $po['code'] === 302 && str_contains($po['loc'], 'tutor/paper.php?id=' . $pid)
        && !str_contains($bp['body'], 'tutor/paper_out.php?id=' . $pid) && str_contains($bp['body'], 'Renew it to print') && (bool)PrintPaper::find($pid));

    // ---- deleting the account ----------------------------------------------------------------------------
    Tutor::deleteSelf($tid);
    check('deleting the account takes their papers; the questions stay', !Db::value("SELECT 1 FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ?", [$tid])
        && (bool)Db::value('SELECT 1 FROM questions WHERE id = ?', [$qids[0]]));

    clearstatcache();
    $logged = is_file($logFile) ? (string)file_get_contents($logFile, false, null, $logAt) : '';
    check('no PHP warning was logged', !preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $logged), substr($logged, 0, 300));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run('UPDATE chapters SET tutor_open = 0');
    if ($openBefore) {
        Db::run('UPDATE chapters SET tutor_open = 1 WHERE id IN (' . implode(',', $openBefore) . ')');
    }
    foreach (Db::all('SELECT id FROM tutors WHERE email = ?', [$email]) as $row) {
        Db::run("DELETE FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ?", [$row['id']]);
        Db::run('DELETE FROM tutors WHERE id = ?', [$row['id']]);
    }
    Db::run('DELETE FROM consents WHERE email = ?', [$email]);
    Db::run("DELETE FROM consents WHERE context = 'tutor' AND email IS NULL AND name IS NULL AND withdrawn_at >= NOW() - INTERVAL 1 HOUR");
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$email]);
    foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $email) . '.eml') ?: [] as $fl) {
        @unlink($fl);
    }
    foreach ($staff as $id) {
        Db::run("DELETE FROM print_papers WHERE owner_kind = 'staff' AND owner_id = ?", [$id]);
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_tp_su_$tag"]);
    if ($group) {
        Db::run('DELETE FROM group_tests WHERE id = ?', [$group]);
    }
    if ($qids) {
        Db::run('DELETE FROM questions WHERE id IN (' . implode(',', array_map('intval', $qids)) . ')');
    }
    foreach ($chapters as $id) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$id]);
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
