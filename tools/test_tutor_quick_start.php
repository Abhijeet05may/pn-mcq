<?php
// Teacher users, 1.78.0: the way from sign-up to a PDF. A quick paper from
// one form (chapters shared in turn, a level, a title made when empty; a
// search that finds nothing makes no paper and uses none of the month);
// "Download PDF" opens the print window by itself, names the file after the
// paper and shows the guide; a download is remembered on the paper (its
// "Changed" date kept) and on the account; the Home checklist leads through
// access, institute, first paper and first download, and goes when all are
// done; a purchase just made is shown on Home once. Removes everything it
// made, and puts settings back.
//
//     php tools/test_tutor_quick_start.php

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
check('migration 092 has run here', Tutor::downloadsReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$email = "zz.qs.$tag@example.com";
$chapters = [];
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
// These checks are about accounts with no free plan (1.79.0 adds one; tools/test_tutor_free_plan.php covers it).
set_setting('tutor_free_papers_month', '0');
settings_cache(true);
$openBefore = array_map('intval', array_column(Db::all('SELECT id FROM chapters WHERE tutor_open = 1'), 'id'));

try {
    $suId = Db::insert('admin_users', ['username' => "zz_qs_su_$tag", 'password_hash' => password_hash('x' . $tag, PASSWORD_DEFAULT), 'display_name' => 'ZZ qs su', 'role' => ROLE_SUPER]);
    $su = (array)Db::one('SELECT * FROM admin_users WHERE id = ?', [$suId]);
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    foreach (['a', 'b'] as $k) {
        $chapters[$k] = Db::insert('chapters', ['name' => "ZZ QS chapter $k $tag", 'category' => $course, 'is_visible' => 1, 'tutor_open' => 1]);
        for ($i = 1; $i <= 4; $i++) {
            $qids[] = Db::insert('questions', ['chapter_id' => $chapters[$k], 'category' => $course, 'question_type' => 'single', 'question' => "ZZ QS $k q$i $tag",
                'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '2', 'difficulty' => $i === 1 ? 'easy' : 'medium', 'is_active' => 1, 'source' => 'manual']);
        }
    }
    $products['paid'] = Db::insert('tutor_products', ['name' => "ZZ QS monthly $tag", 'price_paise' => 49900, 'days' => 30, 'papers_month' => 5, 'paper_questions' => 10, 'is_active' => 1]);

    // ---- a new teacher: the checklist starts at access -------------------------------------------
    $tid = Tutor::create($email, ['name' => 'Ishita Sen', 'institute_name' => '', 'consent' => 1]);
    $t = (string)tempnam(sys_get_temp_dir(), 'qs');
    $jars[] = $t;
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($email)]);
    $home = http($t, 'tutor/index.php');
    check('a new teacher sees the checklist, 0 of 4, access first', str_contains($home['body'], 'Getting started') && str_contains($home['body'], '0 of 4 done')
        && (bool)preg_match('/<li class="next">\s*<span class="tw-step-n"[^>]*>1<\/span>\s*<div><b>Open the paper builder/', $home['body']));

    // ---- a purchase just made: Home says so, once ---------------------------------------------------
    TutorShop::grant($tid, $products['paid'], 'staff', 0, null, 'ZZ by hand', $su);
    $home = http($t, 'tutor/index.php');
    check('a purchase just made is on Home with what it gives and the way to a quick paper', str_contains($home['body'], 'class="tw-plan"')
        && str_contains($home['body'], "ZZ QS monthly $tag is on.")
        && str_contains($home['body'], '5 papers a month') && str_contains($home['body'], 'tutor/papers.php#quick'));
    check('and only once in this browser', !str_contains(http($t, 'tutor/index.php')['body'], 'class="tw-plan"'));
    check('the checklist moves on to the institute', str_contains($home['body'], '1 of 4 done') && (bool)preg_match('/<li class="next">.*?Put your institute on your papers/s', $home['body']));
    Db::run('UPDATE tutors SET institute_name = ? WHERE id = ?', ["ZZ Ishita Classes $tag", $tid]);
    $who = Tutor::who(Tutor::find($tid));

    // ---- the quick paper -------------------------------------------------------------------------------
    $logBefore = Tutor::papersThisMonth($tid);
    check('it needs a chapter they may use, a kind, and a count within their limit', threw(static fn() => PrintPaper::quick($who, 'dpp', [], 5, 'mix'), 'Tick at least one chapter')
        && threw(static fn() => PrintPaper::quick($who, 'essay', [$chapters['a']], 5, 'mix'), 'Choose DPP')
        && threw(static fn() => PrintPaper::quick($who, 'dpp', [$chapters['a']], 11, 'mix'), '1 to 10'));
    check('a level the chapters do not have makes no paper and uses none of the month', threw(static fn() => PrintPaper::quick($who, 'dpp', [$chapters['a']], 3, 'hard'), 'no hard questions')
        && Tutor::papersThisMonth($tid) === $logBefore);
    $pp = http($t, 'tutor/papers.php');
    check('My papers opens with the Quick paper form, the empty paper folded under it', str_contains($pp['body'], 'id="quick"') && str_contains($pp['body'], 'name="action" value="quick"')
        && (bool)preg_match('/<details class="s-card tq-more" id="start"\s*>/', $pp['body']) && strpos($pp['body'], 'id="quick"') < strpos($pp['body'], 'id="start"'));
    $r = http($t, 'tutor/papers.php', ['_csrf' => csrf($pp['body']), 'action' => 'quick', 'q_kind' => 'test', 'chapter_ids' => [$chapters['a'], $chapters['b']], 'q_count' => '6', 'q_level' => 'mix', 'q_title' => '']);
    $pid = (int)Db::value("SELECT id FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ? ORDER BY id DESC LIMIT 1", [$tid]);
    $paper = PrintPaper::find($pid);
    $byCh = [];
    foreach (PrintPaper::items($paper) as $it) {
        $c = (int)Db::value('SELECT chapter_id FROM questions WHERE id = ?', [(int)$it['bank_question_id']]);
        $byCh[$c] = ($byCh[$c] ?? 0) + 1;
    }
    check('one press makes the paper: its kind, a title made for it, the questions shared between the chapters', $pid > 0 && str_contains($r['loc'], 'tutor/paper.php?id=' . $pid)
        && $paper['kind'] === 'test' && $paper['title'] === 'Test paper · ZZ QS chapter a ' . $tag . ' + 1 more · ' . date('j M')
        && ($byCh[$chapters['a']] ?? 0) === 3 && ($byCh[$chapters['b']] ?? 0) === 3 && $paper['header_name'] === "ZZ Ishita Classes $tag", json_encode($byCh));
    $pg = http($t, 'tutor/paper.php?id=' . $pid);
    check('it lands on the paper with Download PDF first', str_contains($pg['body'], 'Paper ready: 6 questions') && str_contains($pg['body'], 'tutor/paper_out.php?id=' . $pid . '&amp;download=1')
        && str_contains($pg['body'], 'tutor/paper_out.php?id=' . $pid . '&amp;key=1&amp;download=1'));
    $easy = PrintPaper::quick($who, 'dpp', [$chapters['a'], $chapters['b']], 5, 'easy', 'ZZ QS easy');
    check('fewer found than asked: the paper has what there was, and says so', $easy['added'] === 2 && $easy['want'] === 5 && PrintPaper::find($easy['id'])['title'] === 'ZZ QS easy');
    check('the checklist moves on to the download', str_contains(http($t, 'tutor/index.php')['body'], '3 of 4 done'));

    // ---- Download PDF -------------------------------------------------------------------------------
    Db::run("UPDATE print_papers SET updated_at = '2026-01-02 03:04:05' WHERE id = ?", [$pid]);
    $out = http($t, 'tutor/paper_out.php?id=' . $pid . '&download=1');
    check('Download PDF opens the print window by itself and shows the guide', $out['code'] === 200 && str_contains($out['body'], 'window.print(); }, 250)')
        && str_contains($out['body'], 'id="pdf-guide"') && str_contains($out['body'], 'Save as PDF') && str_contains($out['body'], 'Download PDF / Print'));
    check('the file is named after the paper, the answer key after it too', str_contains($out['body'], '<title>' . e((string)$paper['title']) . '</title>')
        && str_contains(http($t, 'tutor/paper_out.php?id=' . $pid . '&key=1')['body'], '<title>' . e((string)$paper['title']) . ' - Answer key</title>'));
    check('a preview (no download) never opens the print window by itself', !str_contains(http($t, 'tutor/paper_out.php?id=' . $pid)['body'], 'window.print(); }, 250)'));
    $row = Db::one('SELECT printed_at, updated_at FROM print_papers WHERE id = ?', [$pid]);
    check('the download is remembered on the paper, and its "Changed" date is kept', !empty($row['printed_at']) && $row['updated_at'] === '2026-01-02 03:04:05', json_encode($row));
    check('and on the account', !empty(Tutor::find($tid)['first_print_at']));
    check('the card says when it was downloaded', str_contains(http($t, 'tutor/papers.php')['body'], 'Downloaded ' . date('j M')));
    check('with every step done, the checklist is gone', !str_contains(http($t, 'tutor/index.php')['body'], 'Getting started'));
    check('a staff print page has neither the guide nor the print-by-itself', !str_contains((string)file_get_contents(APP_ROOT . '/qbank/print_paper_out.php'), 'printGuide'));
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
    foreach ($chapters as $id) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$id]);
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
