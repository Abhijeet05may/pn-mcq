<?php
// Teacher users, 1.76.0: the free trial on sign-up (a product chosen by the
// super admin, given once per account, shown as "Free trial", never confused
// with a staff grant); "Open all" / "Close all" of a course or a subject on
// the super admin's chapters list; exam patterns as templates (only those
// offered, only open chapters, sections with the pattern's own names, kinds,
// counts and marks, shared between the chapters in turn, a pattern too big
// refused before anything is made, a short section reported). 1.76.1: with
// more than one subject, chapter lists are grouped by course and subject, and
// a section of one subject takes only that subject's chapters. Removes
// everything it made, and puts settings back.
//
//     php tools/test_tutor_trial_templates.php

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
$pw = 'Zz#' . bin2hex(random_bytes(4));
$emails = ["zz.tt1.$tag@example.com", "zz.tt2.$tag@example.com"];
$staff = [];
$chapters = [];
$qids = [];
$patterns = [];
$products = [];
$subject = 0;
$subject2 = 0;
$jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'tutors_enabled', 'tutor_trial_product', 'tutor_templates', 'mail_driver', 'mail_host'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('tutors_enabled', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
Db::run("DELETE FROM app_settings WHERE setting_key IN ('tutor_trial_product', 'tutor_templates')");
settings_cache(true);
$openBefore = array_map('intval', array_column(Db::all('SELECT id FROM chapters WHERE tutor_open = 1'), 'id'));
$jar = static function () use (&$jars): string {
    $j = (string)tempnam(sys_get_temp_dir(), 'tt');
    $jars[] = $j;
    return $j;
};

try {
    // ---- what the test needs: a super admin, chapters, questions, patterns, a product --------------
    $staff['su'] = Db::insert('admin_users', ['username' => "zz_tt_su_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ tt su', 'role' => ROLE_SUPER]);
    $suRow = Db::one('SELECT * FROM admin_users WHERE id = ?', [$staff['su']]);
    $subject = Db::insert('subjects', ['name' => "ZZ TT subject $tag"]);
    $c1 = "ZZ TT course one $tag";
    $c2 = "ZZ TT course two $tag";
    $chapters = [
        'a' => Db::insert('chapters', ['name' => "ZZ TT chapter A $tag", 'category' => $c1, 'subject_id' => $subject, 'is_visible' => 1]),
        'b' => Db::insert('chapters', ['name' => "ZZ TT chapter B $tag", 'category' => $c1, 'is_visible' => 1]),
        'c' => Db::insert('chapters', ['name' => "ZZ TT chapter C $tag", 'category' => $c2, 'subject_id' => $subject, 'is_visible' => 1]),
    ];
    $q = static function (int $ch, string $type, string $text) use (&$qids, $c1): void {
        $qids[] = Db::insert('questions', ['chapter_id' => $ch, 'category' => $c1, 'question_type' => $type, 'question' => $text,
            'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => $type === 'numerical' ? null : '2',
            'numerical_answer' => $type === 'numerical' ? '4.5' : null, 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    };
    foreach (['a', 'b'] as $k) {
        for ($i = 1; $i <= 3; $i++) {
            $q($chapters[$k], 'single', "ZZ TT $k single $i $tag");
        }
    }
    $q($chapters['a'], 'numerical', "ZZ TT a numerical 1 $tag");
    $q($chapters['b'], 'numerical', "ZZ TT b numerical 1 $tag");
    $q($chapters['b'], 'numerical', "ZZ TT b numerical 2 $tag");
    $q($chapters['c'], 'single', "ZZ TT c single closed $tag");
    $pattern = static function (string $name, array $sections) use (&$patterns, $tag): int {
        $id = Db::insert('exam_patterns', ['name' => "$name $tag", 'code' => 'zztt' . count($patterns) . $tag, 'mode' => 'practice', 'duration_min' => 60, 'is_active' => 1]);
        foreach ($sections as $i => $sec) {
            [$sn, $type, $count, $marks] = $sec;
            Db::insert('exam_sections', ['pattern_id' => $id, 'section_no' => $i + 1, 'sort_order' => $i + 1, 'name' => $sn, 'question_type' => $type,
                'question_count' => $count, 'marks_correct' => $marks, 'marks_wrong' => -1, 'subject_id' => $sec[4] ?? null]);
        }
        return $patterns[] = $id;
    };
    $pA = $pattern('ZZ TT fits', [['Section A', 'single', 4, 4], ['Section B', 'numerical', 2, 3], ['Section C', 'passage', 2, 3]]);
    $pBig = $pattern('ZZ TT too big', [['Big', 'single', 12, 4]]);
    $pShort = $pattern('ZZ TT short', [['Numbers', 'numerical', 5, 4]]);
    $pOnlyPassage = $pattern('ZZ TT passages only', [['Paragraph', 'passage', 3, 3]]);
    $products['trial'] = Db::insert('tutor_products', ['name' => "ZZ TT trial $tag", 'price_paise' => 100, 'days' => 7, 'papers_month' => 3, 'paper_questions' => 10, 'is_active' => 0]);

    // ---- the free trial ---------------------------------------------------------------------------
    check('no trial until the super admin chooses one', TutorShop::trialProduct() === null);
    TutorShop::setTrialProduct($suRow, $products['trial']);
    check('the trial product is chosen, logged', (int)(TutorShop::trialProduct()['id'] ?? 0) === $products['trial']
        && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'tutor.trial' AND staff_id = ?", [$staff['su']]));
    check('a product that does not exist is refused', threw(static fn() => TutorShop::setTrialProduct($suRow, 999999999)));

    $t1 = $jar();
    $lg = http($t1, 'tutor/login.php');
    http($t1, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $emails[0]]);
    $lg = http($t1, 'tutor/login.php');
    http($t1, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($emails[0])]);
    $su1 = http($t1, 'tutor/signup.php');
    http($t1, 'tutor/signup.php', ['_csrf' => csrf($su1['body']), 'name' => 'Asha Rao', 'institute_name' => "ZZ Asha Classes $tag", 'phone' => '9876501234', 'consent' => '1']);
    $tu1 = Tutor::byEmail($emails[0]);
    $buys = $tu1 ? TutorShop::purchases((int)$tu1['id']) : [];
    check('a new account starts the trial at once: the product, 7 days, no money', count($buys) === 1 && (int)$buys[0]['product_id'] === $products['trial']
        && $buys[0]['starts_on'] === date('Y-m-d') && $buys[0]['ends_on'] === date('Y-m-d', strtotime('+6 days')) && (int)$buys[0]['amount_paise'] === 0
        && TutorShop::isTrial($buys[0]), json_encode($buys));
    $home = http($t1, 'tutor/index.php');
    check('their home says so, and the paper builder is open with the trial\'s numbers', str_contains($home['body'], 'Free trial until ' . date('j M Y', strtotime('+6 days')))
        && str_contains($home['body'], 'Paper builder open until') && str_contains($home['body'], '0 / 3'));
    $shop = http($t1, 'tutor/products.php');
    check('their purchases call it "Free trial"', str_contains($shop['body'], 'Free trial'));
    check('a second trial for the same account is never given', TutorShop::startTrial((int)$tu1['id']) === null && count(TutorShop::purchases((int)$tu1['id'])) === 1);

    TutorShop::setTrialProduct($suRow, 0);
    $tid2 = Tutor::create($emails[1], ['name' => 'Ravi Jain', 'institute_name' => "ZZ Ravi $tag", 'consent' => 1]);
    check('with the trial off, a new account gets nothing', TutorShop::trialProduct() === null && TutorShop::startTrial($tid2) === null && !TutorShop::purchases($tid2));
    $gid = TutorShop::grant($tid2, $products['trial'], 'staff', 0, null, TutorShop::TRIAL_NOTE, $suRow);
    check('a staff grant with the same words is not a trial', !TutorShop::isTrial((array)Db::one('SELECT * FROM tutor_purchases WHERE id = ?', [$gid])) && TutorShop::trialUntil($tid2) === null);

    // ---- Open all / Close all on the super admin's chapters ---------------------------------------
    $su = $jar();
    $h = http($su, 'super/login.php')['body'];
    http($su, 'super/login.php', ['_csrf' => csrf($h), 'username' => "zz_tt_su_$tag", 'password' => $pw]);
    $sp = http($su, 'superadmin/admin/tutors.php');
    check('the chapters list offers Open all / Close all for a course and a subject', str_contains($sp['body'], 'value="open-course:' . e($c1) . '"')
        && str_contains($sp['body'], 'value="open-subject"') && str_contains($sp['body'], "ZZ TT subject $tag"));
    $open = static fn(string $k): bool => (int)Db::value('SELECT tutor_open FROM chapters WHERE id = ?', [$chapters[$k]]) === 1;
    http($su, 'superadmin/admin/tutors.php', ['_csrf' => csrf($sp['body']), 'action' => 'chapters', 'chapter_ids' => $openBefore, 'bulk' => 'open-course:' . $c1]);
    check('Open all of a course opens its chapters only, keeping the others as ticked', $open('a') && $open('b') && !$open('c')
        && count(array_intersect($openBefore, array_map('intval', array_column(Db::all('SELECT id FROM chapters WHERE tutor_open = 1'), 'id')))) === count($openBefore));
    $now = array_map('intval', array_column(Db::all('SELECT id FROM chapters WHERE tutor_open = 1'), 'id'));
    http($su, 'superadmin/admin/tutors.php', ['_csrf' => csrf($sp['body']), 'action' => 'chapters', 'chapter_ids' => $now, 'bulk' => 'open-subject', 'bulk_subject' => $subject]);
    check('Open all of a subject opens its chapters in every course', $open('a') && $open('b') && $open('c'));
    $now = array_map('intval', array_column(Db::all('SELECT id FROM chapters WHERE tutor_open = 1'), 'id'));
    http($su, 'superadmin/admin/tutors.php', ['_csrf' => csrf($sp['body']), 'action' => 'chapters', 'chapter_ids' => $now, 'bulk' => 'close-course:' . $c2]);
    check('Close all of a course closes its chapters only', $open('a') && $open('b') && !$open('c'));
    $r = http($su, 'superadmin/admin/tutors.php', ['_csrf' => csrf($sp['body']), 'action' => 'chapters', 'chapter_ids' => $now, 'bulk' => 'open-subject', 'bulk_subject' => '0']);
    check('a subject must be chosen, and nothing changes without one', $r['code'] === 200 && str_contains($r['body'], 'Choose a subject first.') && $open('a') && !$open('c'));
    check('each change is a staff log line', (int)Db::value("SELECT COUNT(*) FROM staff_audit WHERE action = 'tutor.chapters' AND staff_id = ?", [$staff['su']]) === 3);

    // ---- exam patterns as templates ---------------------------------------------------------------
    $all = array_column(PrintPaper::templates(true), null, 'id');
    check('patterns with a single, multiple or numerical section are templates, every one offered until saved', isset($all[$pA], $all[$pBig], $all[$pShort]) && !isset($all[$pOnlyPassage])
        && $all[$pA]['offered'] && $all[$pA]['total'] === 6 && $all[$pA]['skipped'] === 1 && (float)$all[$pA]['marks'] === 22.0, json_encode($all[$pA] ?? null));
    $r = http($su, 'superadmin/admin/tutors.php', ['_csrf' => csrf($sp['body']), 'action' => 'templates', 'pattern_ids' => [$pA, $pShort, $pOnlyPassage]]);
    settings_cache(true);    // the page saved it; this process read the settings before
    $offered = array_column(PrintPaper::templates(), 'id');
    check('the super admin chooses which are offered (a pattern that cannot be a template is ignored), logged', in_array($pA, $offered, true) && in_array($pShort, $offered, true)
        && !in_array($pBig, $offered, true) && !in_array($pOnlyPassage, $offered, true) && (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'tutor.templates' AND staff_id = ?", [$staff['su']]));

    $who = Tutor::who(Tutor::find($tid2));
    Tutor::setAccess($suRow, $tid2, date('Y-m-d', strtotime('+30 days')), '10', '10');
    check('a pattern not offered is refused', threw(static fn() => PrintPaper::fromTemplate($who, $pBig, [$chapters['a']]), 'patterns offered'));
    PrintPaper::setTemplates($suRow, [$pA, $pBig, $pShort]);
    $papersBefore = (int)Db::value("SELECT COUNT(*) FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ?", [$tid2]);
    check('a pattern larger than their papers is refused before anything is made', threw(static fn() => PrintPaper::fromTemplate($who, $pBig, [$chapters['a']]), 'up to 10')
        && (int)Db::value("SELECT COUNT(*) FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ?", [$tid2]) === $papersBefore);
    check('only chapters they may use count', threw(static fn() => PrintPaper::fromTemplate($who, $pA, [$chapters['c']]), 'Tick at least one chapter'));

    $made = PrintPaper::fromTemplate($who, $pA, [$chapters['a'], $chapters['b'], $chapters['c']]);
    $paper = PrintPaper::find($made['id']);
    $items = PrintPaper::items($paper);
    $fromCh = [];
    foreach ($items as $it) {
        $row = Db::one('SELECT chapter_id, question_type FROM questions WHERE id = ?', [(int)$it['bank_question_id']]);
        $fromCh[$it['section'] . ':' . $row['question_type'] . ':' . $row['chapter_id']] = ($fromCh[$it['section'] . ':' . $row['question_type'] . ':' . $row['chapter_id']] ?? 0) + 1;
    }
    check('the paper has the pattern\'s sections, kinds, counts and marks, the passage section left out', $made['added'] === 6 && !$made['short']
        && count(array_filter($items, static fn($i) => $i['section'] === 'Section A' && (float)$i['marks'] === 4.0)) === 4
        && count(array_filter($items, static fn($i) => $i['section'] === 'Section B' && (float)$i['marks'] === 3.0)) === 2, json_encode($fromCh));
    check('the questions are shared between the chapters in turn, never from a closed one', ($fromCh['Section A:single:' . $chapters['a']] ?? 0) === 2 && ($fromCh['Section A:single:' . $chapters['b']] ?? 0) === 2
        && ($fromCh['Section B:numerical:' . $chapters['a']] ?? 0) === 1 && ($fromCh['Section B:numerical:' . $chapters['b']] ?? 0) === 1
        && !array_filter(array_keys($fromCh), static fn($k) => str_ends_with($k, ':' . $chapters['c'])));
    check('it is a test paper with the pattern\'s name, time and their institute', $paper['kind'] === 'test' && $paper['title'] === "ZZ TT fits $tag"
        && (int)$paper['duration_min'] === 60 && $paper['header_name'] === "ZZ Ravi $tag");
    $short = PrintPaper::fromTemplate($who, $pShort, [$chapters['a'], $chapters['b']], 'ZZ TT my own title');
    check('a section short of questions is filled as far as it goes and reported', $short['added'] === 3 && $short['short'] === [['name' => 'Numbers', 'got' => 3, 'want' => 5]]
        && PrintPaper::find($short['id'])['title'] === 'ZZ TT my own title');

    // ---- on the teacher's page --------------------------------------------------------------------
    Tutor::setAccess($suRow, (int)$tu1['id'], date('Y-m-d', strtotime('+30 days')), '10', '10');
    $pp = http($t1, 'tutor/papers.php');
    check('My papers offers the patterns, a too big one greyed out, and their chapters', str_contains($pp['body'], 'Start from an exam pattern') && str_contains($pp['body'], "ZZ TT fits $tag")
        && (bool)preg_match('/<option value="' . $pBig . '" disabled/', $pp['body']) && str_contains($pp['body'], "ZZ TT chapter A $tag") && !str_contains($pp['body'], "ZZ TT chapter C $tag"));
    $r = http($t1, 'tutor/papers.php', ['_csrf' => csrf($pp['body']), 'action' => 'template', 'pattern_id' => $pA, 'chapter_ids' => [$chapters['a'], $chapters['b']], 'tpl_title' => '']);
    $pid = (int)Db::value("SELECT id FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ? ORDER BY id DESC LIMIT 1", [(int)$tu1['id']]);
    check('making it from the page opens the new paper with its questions', $pid > 0 && str_contains($r['loc'], 'tutor/paper.php?id=' . $pid) && count(PrintPaper::items(PrintPaper::find($pid))) === 6);
    $r = http($t1, 'tutor/papers.php', ['_csrf' => csrf($pp['body']), 'action' => 'template', 'pattern_id' => $pA, 'tpl_title' => '']);
    check('without a chapter the page says why, beside the pattern form', $r['code'] === 200 && str_contains($r['body'], 'Tick at least one chapter'));

    // ---- more than one subject (1.76.1) ------------------------------------------------------------
    $subject2 = Db::insert('subjects', ['name' => "ZZ TT chem $tag"]);
    $chapters['d'] = Db::insert('chapters', ['name' => "ZZ TT chapter D $tag", 'category' => $c1, 'subject_id' => $subject2, 'is_visible' => 1, 'tutor_open' => 1]);
    for ($i = 1; $i <= 3; $i++) {
        $q($chapters['d'], 'single', "ZZ TT d single $i $tag");
    }
    $groups = Tutor::chapterGroups(PrintPaper::chapters($who));
    check('chapter lists are grouped by course and subject once there are several', isset($groups["$c1 · ZZ TT chem $tag"], $groups["$c1 · ZZ TT subject $tag"])
        && array_column($groups["$c1 · ZZ TT chem $tag"], 'id') === [$chapters['d']], json_encode(array_keys($groups)));
    check('with one subject a list is grouped by course alone, as before', array_keys(Tutor::chapterGroups([['category' => 'X', 'subject_id' => 1, 'subject_name' => 'P'], ['category' => 'Y', 'subject_id' => 1, 'subject_name' => 'P']])) === ['X', 'Y']);

    $pSubj = $pattern('ZZ TT two subjects', [['Phys part', 'single', 2, 4, $subject], ['Chem part', 'single', 2, 4, $subject2], ['Any part', 'single', 2, 4]]);
    PrintPaper::setTemplates($suRow, [$pA, $pShort, $pSubj]);
    $tplS = array_column(PrintPaper::templates(), null, 'id')[$pSubj] ?? null;
    check('a template knows each section\'s subject', $tplS && $tplS['sections'][0]['subject_id'] === $subject && $tplS['sections'][1]['subject'] === "ZZ TT chem $tag" && $tplS['sections'][2]['subject_id'] === null);
    $made = PrintPaper::fromTemplate($who, $pSubj, [$chapters['a'], $chapters['b'], $chapters['d']]);
    $bySec = [];
    foreach (PrintPaper::items(PrintPaper::find($made['id'])) as $it) {
        $bySec[$it['section']][] = (int)Db::value('SELECT chapter_id FROM questions WHERE id = ?', [(int)$it['bank_question_id']]);
    }
    check('a section of one subject takes only that subject\'s chapters', $made['added'] === 6 && !$made['short']
        && array_unique($bySec['Phys part'] ?? []) === [$chapters['a']] && array_unique($bySec['Chem part'] ?? []) === [$chapters['d']], json_encode($bySec));
    check('a section of no subject still takes every chapter ticked', count($bySec['Any part'] ?? []) === 2 && !array_diff($bySec['Any part'], [$chapters['a'], $chapters['b'], $chapters['d']]));
    $made = PrintPaper::fromTemplate($who, $pSubj, [$chapters['a'], $chapters['b']]);
    $chemShort = array_values(array_filter($made['short'], static fn($s) => $s['name'] === 'Chem part'));
    check('with no chapter of its subject ticked, the section stays empty and says why', count($made['short']) === 1 && $chemShort
        && $chemShort[0]['got'] === 0 && !empty($chemShort[0]['no_chapter']) && $chemShort[0]['subject'] === "ZZ TT chem $tag" && $made['added'] === 4, json_encode($made['short']));

    $pp = http($t1, 'tutor/papers.php');
    check('My papers groups the pattern\'s chapters by subject', str_contains($pp['body'], '<span class="t-chap-group">' . e("$c1 · ZZ TT chem $tag") . '</span>'));
    http($t1, 'tutor/papers.php', ['_csrf' => csrf($pp['body']), 'action' => 'template', 'pattern_id' => $pSubj, 'chapter_ids' => [$chapters['a']], 'tpl_title' => '']);
    $pid2 = (int)Db::value("SELECT id FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ? ORDER BY id DESC LIMIT 1", [(int)$tu1['id']]);
    $pg = http($t1, 'tutor/paper.php?id=' . $pid2);
    check('the paper page names the section with no chapter of its subject', str_contains($pg['body'], 'Chem part: 0 of 2 (no ZZ TT chem ' . $tag . ' chapter was ticked).'));
    check('the paper page\'s chapter lists are grouped by course and subject', str_contains($pg['body'], '<optgroup label="' . e("$c1 · ZZ TT chem $tag") . '">'));

    $sp = http($su, 'superadmin/admin/tutors.php');
    check('the super admin\'s chapters show a heading per subject, and each pattern its subjects', str_contains($sp['body'], "<b>ZZ TT chem $tag</b>")
        && str_contains($sp['body'], "ZZ TT subject $tag, ZZ TT chem $tag"));
    $prod = http($su, 'superadmin/admin/tutor_products.php');
    check('a product\'s chapters are grouped by course and subject', str_contains($prod['body'], '<b>' . e("$c1 · ZZ TT chem $tag") . '</b>'));
} finally {
    Db::run('UPDATE chapters SET tutor_open = 0');
    if ($openBefore) {
        Db::run('UPDATE chapters SET tutor_open = 1 WHERE id IN (' . implode(',', $openBefore) . ')');
    }
    foreach ($emails as $em) {
        foreach (Db::all('SELECT id FROM tutors WHERE email = ?', [$em]) as $row) {
            Db::run("DELETE i FROM print_paper_items i JOIN print_papers p ON p.id = i.paper_id WHERE p.owner_kind = 'tutor' AND p.owner_id = ?", [$row['id']]);
            Db::run("DELETE FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ?", [$row['id']]);
            Db::run('DELETE FROM tutor_purchases WHERE tutor_id = ?', [$row['id']]);
            Db::run('DELETE FROM tutors WHERE id = ?', [$row['id']]);
        }
        Db::run('DELETE FROM consents WHERE email = ?', [$em]);
        Db::run('DELETE FROM otp_codes WHERE target = ?', [$em]);
        foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $em) . '.eml') ?: [] as $fl) {
            @unlink($fl);
        }
    }
    foreach ($products as $id) {
        Db::run('DELETE FROM tutor_purchases WHERE product_id = ?', [$id]);
        Db::run('DELETE FROM tutor_products WHERE id = ?', [$id]);
    }
    foreach ($patterns as $id) {
        Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$id]);
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$id]);
    }
    if ($qids) {
        Db::run('DELETE FROM questions WHERE id IN (' . implode(',', array_map('intval', $qids)) . ')');
    }
    foreach ($chapters as $id) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$id]);
    }
    foreach ([$subject, $subject2] as $sid) {
        if ($sid) {
            Db::run('DELETE FROM subjects WHERE id = ?', [$sid]);
        }
    }
    foreach ($staff as $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_tt_su_$tag"]);
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
