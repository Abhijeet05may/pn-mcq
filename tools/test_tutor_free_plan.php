<?php
// Teacher users, 1.79.0: the free plan (owner's rule of 7 Dec 2026). A
// teacher with no access makes papers, the setting's number a month (1 to
// start); sees them only inside the panel (tutor/paper_view.php framing
// tutor/paper_out.php?view=1), with their name and email across the page and
// no download; any print of either page is the "NOT TO BE SOLD" notice; the
// free view records no download. A plan gives Download PDF back; 0 switches
// the free plan off. Removes everything it made, and puts settings back.
//
//     php tools/test_tutor_free_plan.php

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
function threw(callable $f, string $has = ''): bool
{
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return $has === '' || str_contains($e->getMessage(), $has);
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

$tag = strtolower(bin2hex(random_bytes(3)));
$email = "zz.fp.$tag@example.com";
$chapter = 0;
$qids = [];
$products = [];
$suId = 0;
$jars = [];
$saved = [];
foreach (['tutor_free_papers_month', 'tutors_enabled', 'mail_driver', 'mail_host'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('tutors_enabled', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
Db::run("DELETE FROM app_settings WHERE setting_key = 'tutor_free_papers_month'");
settings_cache(true);
$openBefore = array_map('intval', array_column(Db::all('SELECT id FROM chapters WHERE tutor_open = 1'), 'id'));

try {
    $suId = Db::insert('admin_users', ['username' => "zz_fp_su_$tag", 'password_hash' => password_hash('x' . $tag, PASSWORD_DEFAULT), 'display_name' => 'ZZ fp su', 'role' => ROLE_SUPER]);
    $su = (array)Db::one('SELECT * FROM admin_users WHERE id = ?', [$suId]);
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapter = Db::insert('chapters', ['name' => "ZZ FP chapter $tag", 'category' => $course, 'is_visible' => 1, 'tutor_open' => 1]);
    for ($i = 1; $i <= 4; $i++) {
        $qids[] = Db::insert('questions', ['chapter_id' => $chapter, 'category' => $course, 'question_type' => 'single', 'question' => "ZZ FP q$i $tag",
            'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '2', 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    }
    $products['paid'] = Db::insert('tutor_products', ['name' => "ZZ FP monthly $tag", 'price_paise' => 49900, 'days' => 30, 'papers_month' => 5, 'paper_questions' => 10, 'is_active' => 1]);

    // ---- a teacher with no access is on the free plan ------------------------------------------------
    $tid = Tutor::create($email, ['name' => 'Rohan Das', 'institute_name' => "ZZ Rohan Classes $tag", 'phone' => '9876501111', 'consent' => 1]);
    Db::run('UPDATE tutors SET phone = ? WHERE id = ?', ['9876501111', $tid]);
    $tu = Tutor::find($tid);
    $a = Tutor::paperAccess($tu);
    check('with no access: the free plan, 1 paper a month, may start and edit, may not print', $a['free'] && !$a['open'] && $a['edit'] && $a['can_start']
        && $a['per_month'] === 1 && Tutor::printBlock($tu) !== null && Tutor::viewOnly($tu), json_encode($a));
    $who = Tutor::who($tu);
    $made = PrintPaper::quick($who, 'dpp', [$chapter], 3, 'mix', "ZZ FP paper $tag");
    $pid = $made['id'];
    check('they make a paper', $made['added'] === 3);
    check('a second paper this month is refused, saying it is the free plan', threw(static fn() => PrintPaper::quick($who, 'dpp', [$chapter], 2, 'mix'), 'On the free plan you can make 1 paper a month')
        && !Tutor::paperAccess(Tutor::find($tid))['can_start']);
    PrintPaper::addRandom($who, $pid, $chapter, '', '', 1);
    check('but they may still add questions to the paper they made', count(PrintPaper::items(PrintPaper::find($pid))) === 4);

    $t = (string)tempnam(sys_get_temp_dir(), 'fp');
    $jars[] = $t;
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($email)]);

    // ---- seen inside the panel only ------------------------------------------------------------------
    $pg = http($t, 'tutor/paper.php?id=' . $pid);
    check('the paper page offers View paper and View answer key, never Download PDF', str_contains($pg['body'], 'tutor/paper_view.php?id=' . $pid)
        && str_contains($pg['body'], 'tutor/paper_view.php?id=' . $pid . '&amp;key=1') && !str_contains($pg['body'], 'download=1')
        && !str_contains($pg['body'], 'target="_blank"') && str_contains($pg['body'], 'Buy a plan to download'));
    $pl = http($t, 'tutor/papers.php');
    check('My papers says it is the free plan, and its card has View, not Download', str_contains($pl['body'], '<b>Free plan</b> · 1 paper a month')
        && str_contains($pl['body'], 'tutor/paper_view.php?id=' . $pid) && !str_contains($pl['body'], 'Download PDF</a>'));
    $direct = http($t, 'tutor/paper_out.php?id=' . $pid . '&download=1');
    check('the print page itself sends them to the view inside the panel', $direct['code'] === 302 && str_contains($direct['loc'], 'tutor/paper_view.php?id=' . $pid)
        && str_contains(http($t, 'tutor/paper_out.php?id=' . $pid . '&key=1')['loc'], 'tutor/paper_view.php?id=' . $pid . '&key=1'));
    $view = http($t, 'tutor/paper_view.php?id=' . $pid);
    check('the view is a page of the panel framing the paper, no new tab', $view['code'] === 200 && str_contains($view['body'], 'class="s-sidebar')
        && str_contains($view['body'], 'tutor/paper_out.php?id=' . $pid . '&amp;view=1') && str_contains($view['body'], '<iframe') && !str_contains($view['body'], 'target="_blank"'));
    check('it says it is the free plan, with Buy a plan, and printing it gives the notice alone', str_contains($view['body'], 'Free plan: you can see your paper here')
        && str_contains($view['body'], 'Buy a plan') && str_contains($view['body'], 'class="tv-nts"') && str_contains($view['body'], 'NOT TO BE SOLD')
        && str_contains($view['body'], e($email)));
    check('the answer key opens the same way', str_contains(http($t, 'tutor/paper_view.php?id=' . $pid . '&key=1')['body'], '&amp;view=1&amp;key=1'));
    $fr = http($t, 'tutor/paper_out.php?id=' . $pid . '&view=1');
    check('the framed paper carries their name, email and mobile across it with NOT TO BE SOLD', $fr['code'] === 200 && str_contains($fr['body'], 'class="free-view"')
        && str_contains($fr['body'], 'class="fv-mark"') && str_contains($fr['body'], e('NOT TO BE SOLD · Rohan Das · ' . $email . ' · 9876501111')));
    check('it has no Download, no Print button, no guide and never opens the print window', !str_contains($fr['body'], 'class="bar"') && !str_contains($fr['body'], 'pdf-guide')
        && !str_contains($fr['body'], 'window.print') && !str_contains($fr['body'], 'class="trial-mark"'));
    check('and printing it gives only the NOT TO BE SOLD notice', str_contains($fr['body'], 'body.free-view > *:not(.nts) { display: none !important; }')
        && (bool)preg_match('/<div class="nts" role="note">\s*<h1>NOT TO BE SOLD<\/h1>/', $fr['body']));
    check('seeing it records no download', empty(Db::value('SELECT printed_at FROM print_papers WHERE id = ?', [$pid])) && empty(Tutor::find($tid)['first_print_at']));
    $home = http($t, 'tutor/index.php');
    check('Home names the free plan, and the last step is to buy a plan to download', str_contains($home['body'], 'Free plan · 1 paper a month')
        && str_contains($home['body'], 'On the free plan papers are seen here only') && str_contains($home['body'], '>Buy a plan</a>'));

    // ---- a plan gives Download back -------------------------------------------------------------------
    TutorShop::grant($tid, $products['paid'], 'staff', 0, null, 'ZZ by hand', $su);
    $tu = Tutor::find($tid);
    check('with a plan they are off the free plan and print', !Tutor::paperAccess($tu)['free'] && Tutor::printBlock($tu) === null && !Tutor::viewOnly($tu));
    $vr = http($t, 'tutor/paper_view.php?id=' . $pid);
    check('the view sends them back to the paper, where Download PDF is', $vr['code'] === 302 && str_contains($vr['loc'], 'tutor/paper.php?id=' . $pid)
        && str_contains(http($t, 'tutor/paper.php?id=' . $pid)['body'], 'download=1'));
    check('and the framed view is a normal print page again', !str_contains(http($t, 'tutor/paper_out.php?id=' . $pid . '&view=1')['body'], 'class="free-view"'));
    Db::run('DELETE FROM tutor_purchases WHERE tutor_id = ?', [$tid]);

    // ---- 0 switches the free plan off ----------------------------------------------------------------
    set_setting('tutor_free_papers_month', '0');
    settings_cache(true);
    $tu = Tutor::find($tid);
    check('with 0, no access means no paper and no view, as before the free plan', !Tutor::paperAccess($tu)['free'] && !Tutor::paperAccess($tu)['can_start'] && !Tutor::viewOnly($tu));
    $nv = http($t, 'tutor/paper_view.php?id=' . $pid);
    check('the view then sends them to the paper with the reason', $nv['code'] === 302 && str_contains($nv['loc'], 'tutor/paper.php?id=' . $pid));
    set_setting('tutor_free_papers_month', '3');
    settings_cache(true);
    check('the super admin sets the number (3 here)', Tutor::paperAccess(Tutor::find($tid))['per_month'] === 3 && Tutor::paperAccess(Tutor::find($tid))['can_start']);
} finally {
    Db::run('UPDATE chapters SET tutor_open = 0');
    if ($openBefore) {
        Db::run('UPDATE chapters SET tutor_open = 1 WHERE id IN (' . implode(',', $openBefore) . ')');
    }
    foreach (Db::all('SELECT id FROM tutors WHERE email = ?', [$email]) as $row) {
        Db::run("DELETE i FROM print_paper_items i JOIN print_papers p ON p.id = i.paper_id WHERE p.owner_kind = 'tutor' AND p.owner_id = ?", [$row['id']]);
        Db::run("DELETE FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ?", [$row['id']]);
        Db::run('DELETE FROM tutor_purchases WHERE tutor_id = ?', [$row['id']]);
        Db::run('DELETE FROM tutors WHERE id = ?', [$row['id']]);
    }
    Db::run('DELETE FROM consents WHERE email = ?', [$email]);
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$email]);
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$email]);
    foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $email) . '.eml') ?: [] as $fl) {
        @unlink($fl);
    }
    foreach ($products as $id) {
        Db::run('DELETE FROM tutor_purchases WHERE product_id = ?', [$id]);
        Db::run('DELETE FROM tutor_products WHERE id = ?', [$id]);
    }
    if ($qids) {
        Db::run('DELETE FROM questions WHERE id IN (' . implode(',', array_map('intval', $qids)) . ')');
    }
    if ($chapter) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapter]);
    }
    if ($suId) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$suId]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$suId]);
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
