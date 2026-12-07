<?php
// Teacher users, 1.88.0: building papers. Level mixes (ready ones and the
// teacher's own numbers) and adding by level; questions never on their papers
// first, then the ones used longest ago; Swap, Easier and Harder; passages;
// the next paper of a series (title number, same kinds, levels, sections and
// marks, a passage for a passage, one of the month's papers); the Chapters
// page's counts; sections renamed, marked and moved; arranging; numbers kept
// as printed. Another teacher touches nothing. Removes everything it made.
//
//     php tools/test_tutor_paper_tools.php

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
function threw(callable $f): bool
{
    try {
        $f();
    } catch (InvalidArgumentException | RuntimeException $e) {
        return true;
    }
    return false;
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
/** Each item's level, in order. */
function levels(int $pid): array
{
    return array_map(static fn($it) => (string)$it['q']['difficulty'], PrintPaper::items(PrintPaper::find($pid)));
}
function qids(int $pid): array
{
    return array_map(static fn($it) => (int)$it['bank_question_id'], PrintPaper::items(PrintPaper::find($pid)));
}
if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}

$tag = strtolower(bin2hex(random_bytes(3)));
$email = "zz.pt.$tag@example.com";
$email2 = "zz.pt2.$tag@example.com";
$chapters = [];
$qids = [];
$passages = [];
$suId = 0;
$jars = [];
$saved = [];
foreach (['tutors_enabled', 'mail_driver', 'mail_host', 'tutor_free_papers_month'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('tutors_enabled', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
set_setting('tutor_free_papers_month', '0');
settings_cache(true);
$openBefore = array_map('intval', array_column(Db::all('SELECT id FROM chapters WHERE tutor_open = 1'), 'id'));

try {
    $suId = Db::insert('admin_users', ['username' => "zz_pt_su_$tag", 'password_hash' => password_hash('x' . $tag, PASSWORD_DEFAULT), 'display_name' => 'ZZ pt su', 'role' => ROLE_SUPER]);
    $su = (array)Db::one('SELECT * FROM admin_users WHERE id = ?', [$suId]);
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    // Only this test's chapters are open, so every pick is from them.
    Db::run('UPDATE chapters SET tutor_open = 0');
    foreach (['A' => 1, 'B' => 1, 'shut' => 0] as $k => $open) {
        $chapters[$k] = Db::insert('chapters', ['name' => "ZZ PT $k $tag", 'category' => $course, 'is_visible' => 1, 'tutor_open' => $open]);
    }
    $q = static function (string $ch, string $level, string $type = 'single', ?int $passage = null, int $order = 0) use (&$qids, $chapters, $course, $tag): int {
        $row = ['chapter_id' => $chapters[$ch], 'category' => $course, 'question_type' => $type, 'question' => "ZZ PT $ch $level " . count($qids) . " $tag",
            'difficulty' => $level, 'is_active' => 1, 'source' => 'manual'];
        $row += $type === 'numerical' ? ['numerical_answer' => '2.5'] : ['option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '2'];
        if ($passage) {
            $row += ['passage_id' => $passage, 'passage_order' => $order];
        }
        return $qids[] = Db::insert('questions', $row);
    };
    for ($i = 0; $i < 6; $i++) { $q('A', 'easy'); }
    for ($i = 0; $i < 6; $i++) { $q('A', 'medium'); }
    for ($i = 0; $i < 4; $i++) { $q('A', 'hard'); }
    for ($i = 0; $i < 4; $i++) { $q('A', 'medium', 'numerical'); }
    for ($i = 0; $i < 5; $i++) { $q('B', 'medium'); }
    $q('shut', 'easy');
    foreach ([1, 2] as $n) {
        $passages[$n] = Db::insert('passages', ['chapter_id' => $chapters['A'], 'category' => $course, 'title' => "ZZ PT passage $n $tag", 'content' => "A passage $n to read."]);
        $q('A', 'medium', 'single', $passages[$n], 1);
        $q('A', 'medium', 'single', $passages[$n], 2);
    }
    $tid = Tutor::create($email, ['name' => 'Asha Nair', 'institute_name' => "ZZ Asha $tag", 'consent' => 1]);
    Tutor::setAccess($su, $tid, date('Y-m-d', strtotime('+20 days')), '30', '60');
    $who = Tutor::who((array)Tutor::find($tid));
    $tid2 = Tutor::create($email2, ['name' => 'Other Teacher', 'consent' => 1]);
    Tutor::setAccess($su, $tid2, date('Y-m-d', strtotime('+20 days')), '30', '60');
    $who2 = Tutor::who((array)Tutor::find($tid2));

    // ---- levels --------------------------------------------------------------------------------------
    check('a balanced 10 is 4 easy, 4 medium, 2 hard', PrintPaper::levelTargets('balanced', 10) === ['easy' => 4, 'medium' => 4, 'hard' => 2]);
    check('a ready mix always adds up', array_sum(PrintPaper::levelTargets('harder', 15)) === 15 && array_sum(PrintPaper::levelTargets('easier', 7)) === 7);
    check('their own numbers are kept, and none at all is refused', PrintPaper::levelTargets('custom', 0, ['easy' => 2, 'hard' => 1]) === ['easy' => 2, 'hard' => 1]
        && threw(static fn() => PrintPaper::levelTargets('custom', 0, ['easy' => 0])));

    $p1 = PrintPaper::quick($who, 'dpp', [$chapters['A']], 10, 'balanced');
    check('a balanced quick paper has 4 easy, 4 medium, 2 hard, easy first', levels($p1['id']) === ['easy', 'easy', 'easy', 'easy', 'medium', 'medium', 'medium', 'medium', 'hard', 'hard'], implode(',', levels($p1['id'])));
    check('a DPP with no title is numbered', str_starts_with((string)PrintPaper::find($p1['id'])['title'], 'DPP 01 · ZZ PT A'), (string)PrintPaper::find($p1['id'])['title']);
    $p2 = PrintPaper::quick($who, 'dpp', [$chapters['A']], 10, 'balanced');
    check('the next DPP is number 02', str_starts_with((string)PrintPaper::find($p2['id'])['title'], 'DPP 02 · '));
    $easyAll = array_map('intval', array_column(Db::all("SELECT id FROM questions WHERE chapter_id = ? AND difficulty = 'easy' AND passage_id IS NULL", [$chapters['A']]), 'id'));
    $newEasy = array_values(array_diff($easyAll, qids($p1['id'])));
    check('new questions first: the 2 easy ones not used come in, then 2 used ones', $p2['reused'] === 2 && !array_diff($newEasy, qids($p2['id'])), 'reused ' . $p2['reused']);
    check('their own numbers make a paper of that size', ($c = PrintPaper::quick($who, 'practice', [$chapters['A'], $chapters['B']], 0, 'custom', '', true, ['easy' => 1, 'medium' => 3]))['added'] === 4
        && levels($c['id']) === ['easy', 'medium', 'medium', 'medium']);
    $short = PrintPaper::quick($who, 'test', [$chapters['B']], 5, 'balanced');
    check('a mix short of a level is made up from the others, and says so', $short['added'] === 5 && isset($short['short']['easy']) && isset($short['short']['hard']));

    // ---- adding by level -----------------------------------------------------------------------------
    $e = PrintPaper::create($who, ['kind' => 'test', 'title' => "ZZ PT empty $tag"]);
    $got = PrintPaper::addMix($who, $e, $chapters['A'], '', ['easy' => 2, 'hard' => 1], 'Section A', '4');
    check('adding by level adds each level asked for', $got['added'] === 3 && levels($e) === ['easy', 'easy', 'hard']);
    $got = PrintPaper::addMix($who, $e, $chapters['A'], 'numerical', ['medium' => 5], 'Section B', '3');
    check('a level and kind with fewer left adds what there is and says so', $got['added'] === 4 && ($got['short']['medium'] ?? null) === [4, 5]);
    check('a closed chapter is refused', threw(static fn() => PrintPaper::addMix($who, $e, $chapters['shut'], '', ['easy' => 1])));
    check('another teacher cannot add to it', threw(static fn() => PrintPaper::addMix($who2, $e, $chapters['A'], '', ['easy' => 1])));

    // ---- swapping ------------------------------------------------------------------------------------
    $items = PrintPaper::items(PrintPaper::find($e));
    $first = $items[0];
    $newQ = PrintPaper::swap($who, $e, (int)$first['id']);
    $after = (array)Db::one('SELECT * FROM print_paper_items WHERE id = ?', [$first['id']]);
    $nq = (array)Db::one('SELECT chapter_id, question_type, difficulty FROM questions WHERE id = ?', [$newQ]);
    check('Swap puts another of the same chapter, kind and level in the same place, section and marks', $newQ !== (int)$first['bank_question_id']
        && (int)$after['bank_question_id'] === $newQ && $nq['difficulty'] === 'easy' && (int)$nq['chapter_id'] === $chapters['A']
        && $after['section'] === 'Section A' && (float)$after['marks'] === 4.0 && (int)$after['pos'] === (int)$first['pos']);
    $hardItem = $items[2];
    PrintPaper::swap($who, $e, (int)$hardItem['id'], 'easier');
    check('Easier puts a medium one in place of a hard one', Db::value('SELECT q.difficulty FROM print_paper_items i JOIN questions q ON q.id = i.bank_question_id WHERE i.id = ?', [$hardItem['id']]) === 'medium');
    check('Easier on an easy one is refused', threw(static fn() => PrintPaper::swap($who, $e, (int)$first['id'], 'easier')));
    check('another teacher cannot swap', threw(static fn() => PrintPaper::swap($who2, $e, (int)$first['id'])));

    // ---- passages ------------------------------------------------------------------------------------
    check('the passages of a chapter are offered', count(PrintPaper::passages($who, $chapters['A'])) === 2);
    $n = PrintPaper::addPassage($who, $e, $passages[1], 'Section C', '2');
    $pItem = Db::one('SELECT i.id FROM print_paper_items i JOIN questions q ON q.id = i.bank_question_id WHERE i.paper_id = ? AND q.passage_id = ? LIMIT 1', [$e, $passages[1]]);
    check('a passage comes with all its questions, and is never swapped alone', $n === 2 && $pItem && threw(static fn() => PrintPaper::swap($who, $e, (int)$pItem['id'])));

    // ---- sections and arranging ----------------------------------------------------------------------
    check('sections are listed in the order they print', PrintPaper::sectionNames($e) === ['Section A', 'Section B', 'Section C']);
    PrintPaper::moveSection($who, $e, 'Section C', -1);
    check('a section moves up as a whole', PrintPaper::sectionNames($e) === ['Section A', 'Section C', 'Section B']);
    PrintPaper::renameSection($who, $e, 'Section B', 'Numericals');
    PrintPaper::sectionMarks($who, $e, 'Numericals', '5');
    check('a section is renamed and its marks set at once', PrintPaper::sectionNames($e) === ['Section A', 'Section C', 'Numericals']
        && (int)Db::value("SELECT COUNT(*) FROM print_paper_items WHERE paper_id = ? AND section = 'Numericals' AND marks = 5", [$e]) === 4);
    PrintPaper::addMix($who, $e, $chapters['B'], '', ['medium' => 1], 'Section A', '');
    $secs = array_map(static fn($it) => (string)$it['section'], PrintPaper::items(PrintPaper::find($e)));
    check('a question added to an earlier section joins it, so the numbers are the printed ones', $secs === ['Section A', 'Section A', 'Section A', 'Section A', 'Section C', 'Section C', 'Numericals', 'Numericals', 'Numericals', 'Numericals'], implode(',', $secs));
    PrintPaper::arrange($who, $e, 'level');
    $lv = array_slice(levels($e), 0, 4);
    check('Easy first arranges inside each section', $lv === ['easy', 'easy', 'medium', 'medium'], implode(',', $lv));
    $order = array_map(static fn($it) => (int)$it['id'], PrintPaper::items(PrintPaper::find($e)));
    PrintPaper::moveTo($who, $e, $order[3], 1);
    check('a question put at number 1 goes there', (int)PrintPaper::items(PrintPaper::find($e))[0]['id'] === $order[3]);
    PrintPaper::arrange($who, $e, 'shuffle');
    $ids = array_map(static fn($it) => (int)$it['bank_question_id'], PrintPaper::items(PrintPaper::find($e)));
    $pq = array_map('intval', array_column(Db::all('SELECT id FROM questions WHERE passage_id = ? ORDER BY passage_order', [$passages[1]]), 'id'));
    $at = array_search($pq[0], $ids, true);
    check('shuffling keeps a passage\'s questions together and in order', $at !== false && ($ids[$at + 1] ?? 0) === $pq[1]);
    check('another teacher cannot arrange', threw(static fn() => PrintPaper::arrange($who2, $e, 'level')));

    // ---- the next paper of a series ------------------------------------------------------------------
    check('next titles move the number on', PrintPaper::nextTitle('DPP 07: Laws of motion') === 'DPP 08: Laws of motion' && PrintPaper::nextTitle('Test 9') === 'Test 10'
        && PrintPaper::nextTitle('DPP 099') === 'DPP 100' && PrintPaper::nextTitle('Weekly 3 quiz') === 'Weekly 4 quiz'
        && PrintPaper::nextTitle('Practice paper · Friction · 7 Dec') === 'Practice paper · Friction 2 · ' . date('j M'));
    $used = Tutor::papersThisMonth($tid);
    // A small paper whose chapters still have others of each kind, level and passage.
    $s = PrintPaper::create($who, ['kind' => 'test', 'title' => "Test 04 ZZ $tag", 'header_name' => 'ZZ Head', 'duration_min' => '45', 'instructions' => 'Read well.', 'show_marks' => 1]);
    PrintPaper::addMix($who, $s, $chapters['A'], 'single', ['easy' => 2], 'S1', '4');
    PrintPaper::addMix($who, $s, $chapters['A'], 'numerical', ['medium' => 1], 'S2', '3');
    PrintPaper::addPassage($who, $s, $passages[1], 'S3', '2');
    $nx = PrintPaper::next($who, $s);
    $np = (array)PrintPaper::find($nx['id']);
    $old = PrintPaper::items(PrintPaper::find($s));
    $new = PrintPaper::items($np);
    $shape = static fn(array $list) => array_map(static fn($it) => [(string)$it['section'], $it['marks'] === null ? null : (float)$it['marks'], (int)$it['q']['chapter_id'],
        (string)$it['q']['question_type'], (string)$it['q']['difficulty'], !empty($it['q']['passage_id'])], $list);
    check('the next paper has the same sections, marks, chapters, kinds, levels and passages', $shape($old) === $shape($new));
    check('with other questions, the passage another passage', !array_intersect(qids($s), qids($nx['id'])) && $nx['added'] === $nx['want']
        && (int)Db::value('SELECT COUNT(DISTINCT q.passage_id) FROM print_paper_items i JOIN questions q ON q.id = i.bank_question_id WHERE i.paper_id = ? AND q.passage_id = ?', [$nx['id'], $passages[2]]) === 1);
    check('its title moves on and its details are copied', $np['title'] === "Test 05 ZZ $tag" && $np['header_name'] === 'ZZ Head' && (int)$np['duration_min'] === 45 && $np['instructions'] === 'Read well.');
    check('it is one of the month\'s papers', Tutor::papersThisMonth($tid) === $used + 2);
    check('another teacher cannot follow it', threw(static fn() => PrintPaper::next($who2, $s)));
    Tutor::setAccess($su, $tid, date('Y-m-d', strtotime('+20 days')), (string)Tutor::papersThisMonth($tid), '60');
    check('with the month\'s papers used, the next one is refused', threw(static fn() => PrintPaper::next($who, $s)));
    Tutor::setAccess($su, $tid, date('Y-m-d', strtotime('+20 days')), '30', '60');

    // ---- what they have used -------------------------------------------------------------------------
    $cov = PrintPaper::coverage($who);
    $usedA = (int)Db::value("SELECT COUNT(DISTINCT i.bank_question_id) FROM print_paper_items i JOIN print_papers p ON p.id = i.paper_id JOIN questions q ON q.id = i.bank_question_id
                              WHERE p.owner_kind = 'tutor' AND p.owner_id = ? AND q.chapter_id = ? AND q.passage_id IS NULL", [$tid, $chapters['A']]);
    check('Chapters counts the bank and what they used', ($cov[$chapters['A']]['all'] ?? 0) === 20 && $cov[$chapters['A']]['used'] === $usedA && $cov[$chapters['A']]['passages'] === 2
        && $cov[$chapters['A']]['easy'][0] === 6 && !isset($cov[$chapters['shut']]), json_encode($cov[$chapters['A']] ?? null));
    check('another teacher\'s papers are not their use', (PrintPaper::coverage($who2)[$chapters['A']]['used'] ?? -1) === 0);
    $used1 = PrintPaper::usedOn($who, qids($p1['id']), 0);
    check('a used question names their paper', count($used1) === 10 && in_array((string)PrintPaper::find($p1['id'])['title'], $used1, true) || in_array((string)PrintPaper::find($p2['id'])['title'], $used1, true));
    $fresh = PrintPaper::search($who, (array)PrintPaper::find($e), $chapters['A'], '', 'easy', '', 1, true);
    check('"only new to me" leaves out every question on their other papers', !array_intersect(array_map('intval', array_column($fresh['rows'], 'id')), array_keys(PrintPaper::usedOn($who, $easyAll, $e))));

    // ---- the pages -----------------------------------------------------------------------------------
    $t = (string)tempnam(sys_get_temp_dir(), 'pt');
    $jars[] = $t;
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($email)]);
    $ch = http($t, 'tutor/chapters.php');
    check('the Chapters page lists their chapters with what is new, and is in the menu', $ch['code'] === 200 && str_contains($ch['body'], "ZZ PT A $tag")
        && !str_contains($ch['body'], "ZZ PT shut $tag") && str_contains($ch['body'], 'tutor/papers.php?chapter=' . $chapters['A']) && str_contains($ch['body'], '>Chapters<'));
    $pg = http($t, 'tutor/paper.php?id=' . $e);
    check('the paper page has level chips, Swap, sections and the next paper', str_contains($pg['body'], 'tp-lv lv-easy') && str_contains($pg['body'], 'value="swap-')
        && str_contains($pg['body'], 'id="sections"') && str_contains($pg['body'], 'Make the next one') && str_contains($pg['body'], 'id="passage"'));
    $before = qids($e);
    $sw = null;
    foreach (PrintPaper::items(PrintPaper::find($e)) as $it) {
        if (empty($it['q']['passage_id'])) {
            $sw = $it;
            break;
        }
    }
    http($t, 'tutor/paper.php?id=' . $e, ['_csrf' => csrf($pg['body']), 'action' => 'items', 'op' => 'swap-' . $sw['id']]);
    check('Swap works from the page', (int)Db::value('SELECT bank_question_id FROM print_paper_items WHERE id = ?', [$sw['id']]) !== (int)$sw['bank_question_id']);
    $pg = http($t, 'tutor/paper.php?id=' . $e);
    http($t, 'tutor/paper.php?id=' . $e, ['_csrf' => csrf($pg['body']), 'action' => 'random', 'chapter_id' => $chapters['B'], 'type' => '', 'n_easy' => '0', 'n_medium' => '1', 'n_hard' => '0', 'fresh' => '1', 'section' => 'Section A', 'marks' => '']);
    check('adding by level works from the page', count(qids($e)) === count($before) + 1);
    $pp = http($t, 'tutor/papers.php?chapter=' . $chapters['A']);
    check('a chapter from the Chapters page comes ticked, with the level mixes', str_contains($pp['body'], 'value="' . $chapters['A'] . '" checked') && str_contains($pp['body'], 'value="custom"') && str_contains($pp['body'], 'name="q_fresh"'));
    $r = http($t, 'tutor/papers.php', ['_csrf' => csrf($pp['body']), 'action' => 'quick', 'q_kind' => 'dpp', 'chapter_ids' => [$chapters['A']], 'q_count' => '99', 'q_level' => 'custom',
        'q_easy' => '2', 'q_medium' => '0', 'q_hard' => '1', 'q_fresh' => '1', 'q_title' => '']);
    preg_match('/id=(\d+)/', $r['loc'], $m);
    check('a quick paper with their own numbers, from the page', isset($m[1]) && levels((int)$m[1]) === ['easy', 'easy', 'hard']);
    $pp = http($t, 'tutor/papers.php');
    check('each card offers the next paper', str_contains($pp['body'], 'name="action" value="next"'));
} finally {
    Db::run('UPDATE chapters SET tutor_open = 0');
    if ($openBefore) {
        Db::run('UPDATE chapters SET tutor_open = 1 WHERE id IN (' . implode(',', $openBefore) . ')');
    }
    foreach ([$email, $email2] as $em) {
        foreach (Db::all('SELECT id FROM tutors WHERE email = ?', [$em]) as $row) {
            Db::run("DELETE i FROM print_paper_items i JOIN print_papers p ON p.id = i.paper_id WHERE p.owner_kind = 'tutor' AND p.owner_id = ?", [$row['id']]);
            Db::run("DELETE FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ?", [$row['id']]);
            Db::run('DELETE FROM tutors WHERE id = ?', [$row['id']]);
        }
        Db::run('DELETE FROM consents WHERE email = ?', [$em]);
        Db::run('DELETE FROM otp_codes WHERE target = ?', [$em]);
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$em]);
        foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $em) . '.eml') ?: [] as $fl) {
            @unlink($fl);
        }
    }
    if ($qids) {
        Db::run('DELETE FROM questions WHERE id IN (' . implode(',', array_map('intval', $qids)) . ')');
    }
    if ($passages) {
        Db::run('DELETE FROM passages WHERE id IN (' . implode(',', array_map('intval', $passages)) . ')');
    }
    if ($chapters) {
        Db::run('DELETE FROM chapters WHERE id IN (' . implode(',', array_map('intval', $chapters)) . ')');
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
