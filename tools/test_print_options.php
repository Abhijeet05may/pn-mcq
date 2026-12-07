<?php
// 1.89.0, migration 095: how a printed paper is laid out. A paper with no
// choices prints as before; the test date, room to work, each section on a
// new page and the key with answers only are saved and printed; per section
// the marks lost for a wrong answer ("+4 for a right answer, −1 for a wrong
// answer") and a line under the heading, with one sentence added to the
// instructions; wrong input is refused; a renamed section keeps its choices;
// the next paper keeps them without the date; another teacher changes
// nothing. Removes everything it made.
//
//     php tools/test_print_options.php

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
if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}
check('migration 095 has run here', PrintPaper::optionsReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$email = "zz.po.$tag@example.com";
$email2 = "zz.po2.$tag@example.com";
$chapter = 0;
$qids = [];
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
    $suId = Db::insert('admin_users', ['username' => "zz_po_su_$tag", 'password_hash' => password_hash('x' . $tag, PASSWORD_DEFAULT), 'display_name' => 'ZZ po su', 'role' => ROLE_SUPER]);
    $su = (array)Db::one('SELECT * FROM admin_users WHERE id = ?', [$suId]);
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    Db::run('UPDATE chapters SET tutor_open = 0');
    $chapter = Db::insert('chapters', ['name' => "ZZ PO chapter $tag", 'category' => $course, 'is_visible' => 1, 'tutor_open' => 1]);
    for ($i = 1; $i <= 10; $i++) {
        $qids[] = Db::insert('questions', ['chapter_id' => $chapter, 'category' => $course, 'question_type' => 'single', 'question' => "ZZ PO q$i $tag",
            'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '2', 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual',
            'solution' => "ZZ PO worked $i $tag"]);
    }
    $tid = Tutor::create($email, ['name' => 'Vikram Rao', 'institute_name' => "ZZ Vikram $tag", 'consent' => 1]);
    Tutor::setAccess($su, $tid, date('Y-m-d', strtotime('+20 days')), '30', '60');
    $who = Tutor::who((array)Tutor::find($tid));
    $tid2 = Tutor::create($email2, ['name' => 'Other Teacher', 'consent' => 1]);
    Tutor::setAccess($su, $tid2, date('Y-m-d', strtotime('+20 days')), '30', '60');
    $who2 = Tutor::who((array)Tutor::find($tid2));

    $id = PrintPaper::create($who, ['kind' => 'test', 'title' => "Test 01 ZZ $tag", 'instructions' => 'Answer every question.', 'show_marks' => 1]);
    PrintPaper::addMix($who, $id, $chapter, '', ['medium' => 3], 'Section A', '4');
    PrintPaper::addMix($who, $id, $chapter, '', ['medium' => 2], 'Section B', '');
    check('a new paper has no choices and reads as before', PrintPaper::options((array)PrintPaper::find($id)) === PrintPaper::OPTION_DEFAULTS
        && Db::value('SELECT options FROM print_papers WHERE id = ?', [$id]) === null);

    // ---- the paper's own choices ---------------------------------------------------------------------
    $day = date('Y-m-d', strtotime('+3 days'));
    PrintPaper::setOptions($who, $id, ['test_date' => $day, 'space' => 'small', 'section_page' => '1', 'key' => 'answers']);
    $o = PrintPaper::options((array)PrintPaper::find($id));
    check('date, room to work, new pages and the key are kept', $o['date'] === $day && $o['space'] === 'small' && $o['section_page'] === 1 && $o['key'] === 'answers');
    check('a date that is not a day is refused', threw(static fn() => PrintPaper::setOptions($who, $id, ['test_date' => '2026-02-30'])));
    check('an unknown choice falls back, never stored', (function () use ($who, $id, $day): bool {
        PrintPaper::setOptions($who, $id, ['test_date' => $day, 'space' => 'huge', 'section_page' => '1', 'key' => 'everything']);
        $o = PrintPaper::options((array)PrintPaper::find($id));
        return $o['space'] === 'none' && $o['key'] === 'solutions';
    })());
    PrintPaper::setOptions($who, $id, ['test_date' => $day, 'space' => 'small', 'section_page' => '1', 'key' => 'answers']);
    check('another teacher cannot change them', threw(static fn() => PrintPaper::setOptions($who2, $id, ['space' => 'large'])));

    // ---- per section ---------------------------------------------------------------------------------
    PrintPaper::setSectionOptions($who, $id, 'Section A', '−1', 'Each question has one right option.');
    $o = PrintPaper::options((array)PrintPaper::find($id));
    check('a section keeps its minus (typed with a sign) and its line', ($o['sections']['Section A']['neg'] ?? null) === 1.0 && $o['sections']['Section A']['note'] === 'Each question has one right option.');
    check('a section not on the paper is refused', threw(static fn() => PrintPaper::setSectionOptions($who, $id, 'Section Z', '1', '')));
    check('a line too long is refused', threw(static fn() => PrintPaper::setSectionOptions($who, $id, 'Section A', '1', str_repeat('x', PrintPaper::NOTE_MAX + 1))));
    check('a minus that is not a number is refused', threw(static fn() => PrintPaper::setSectionOptions($who, $id, 'Section A', 'one', '')));
    check('the heading says the marking when every question has the same marks', PrintPaper::markingLine([['marks' => 4.0], ['marks' => 4.0]], 1.0) === '+4 for a right answer, −1 for a wrong answer'
        && PrintPaper::markingLine([['marks' => 4.0], ['marks' => 3.0]], 0.5) === '−0.5 for a wrong answer' && PrintPaper::markingLine([['marks' => 4.0]], null) === '');

    // ---- printed -------------------------------------------------------------------------------------
    $t = (string)tempnam(sys_get_temp_dir(), 'po');
    $jars[] = $t;
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($email)]);
    $pr = http($t, 'tutor/paper_out.php?id=' . $id);
    $b = $pr['body'];
    check('the print has the date at the top', $pr['code'] === 200 && str_contains($b, 'Date: ' . date('j M Y', strtotime($day))));
    check('Section A\'s heading says its marking, with its line under it', str_contains($b, '(+4 for a right answer, −1 for a wrong answer)') && str_contains($b, 'Each question has one right option.'));
    check('the instructions add one sentence about wrong answers', str_contains($b, 'Each wrong answer loses 1 mark; a question left blank loses none.') === false
        && str_contains($b, 'Some sections take marks off for a wrong answer'));
    check('room to work after each question, and Section B on a new page', substr_count($b, 'room room-small') === 5 && (bool)preg_match('/class="sec new-page">Section B/', $b));
    $key = http($t, 'tutor/paper_out.php?id=' . $id . '&key=1')['body'];
    check('the key with answers only has no solutions', str_contains($key, 'Answer key · Set A') && !str_contains($key, '>Solutions<') && !str_contains($key, "ZZ PO worked 1 $tag"));
    PrintPaper::setSectionOptions($who, $id, 'Section B', '1', '');
    check('the same minus everywhere is one sentence', str_contains(http($t, 'tutor/paper_out.php?id=' . $id)['body'], 'Each wrong answer loses 1 mark; a question left blank loses none.'));

    // ---- the page ------------------------------------------------------------------------------------
    $pg = http($t, 'tutor/paper.php?id=' . $id);
    check('the paper page has the choices', str_contains($pg['body'], 'name="test_date"') && str_contains($pg['body'], 'name="space"') && str_contains($pg['body'], 'name="neg"') && str_contains($pg['body'], 'name="note"'));
    http($t, 'tutor/paper.php?id=' . $id, ['_csrf' => csrf($pg['body']), 'action' => 'details', 'title' => "Test 01 ZZ $tag", 'kind' => 'test', 'header_name' => '', 'duration_min' => '',
        'instructions' => 'Answer every question.', 'show_marks' => '1', 'test_date' => '', 'space' => 'large', 'key' => 'solutions']);
    $o = PrintPaper::options((array)PrintPaper::find($id));
    check('saving the details saves the choices from the page', $o['date'] === '' && $o['space'] === 'large' && $o['section_page'] === 0 && $o['key'] === 'solutions' && isset($o['sections']['Section A']));
    http($t, 'tutor/paper.php?id=' . $id, ['_csrf' => csrf($pg['body']), 'action' => 'section', 'name' => 'Section A', 'to' => 'Part 1', 'all_marks' => '', 'neg' => '0.25', 'note' => 'Read twice.', 'step' => 'save']);
    $o = PrintPaper::options((array)PrintPaper::find($id));
    check('a section saved and renamed from the page keeps its choices under the new heading', !isset($o['sections']['Section A']) && ($o['sections']['Part 1']['neg'] ?? null) === 0.25
        && $o['sections']['Part 1']['note'] === 'Read twice.');

    // ---- the next paper ------------------------------------------------------------------------------
    PrintPaper::setOptions($who, $id, ['test_date' => $day, 'space' => 'large', 'section_page' => '1', 'key' => 'answers']);
    $nx = PrintPaper::next($who, $id);
    $no = PrintPaper::options((array)PrintPaper::find($nx['id']));
    check('the next paper keeps the choices, not the date', $no['date'] === '' && $no['space'] === 'large' && $no['section_page'] === 1 && $no['key'] === 'answers'
        && ($no['sections']['Part 1']['neg'] ?? null) === 0.25);

    // ---- back to nothing -----------------------------------------------------------------------------
    PrintPaper::setSectionOptions($who, $id, 'Part 1', '', '');
    PrintPaper::setSectionOptions($who, $id, 'Section B', '', '');
    PrintPaper::setOptions($who, $id, ['test_date' => '', 'space' => 'none', 'key' => 'solutions']);
    check('every choice taken off stores nothing again', Db::value('SELECT options FROM print_papers WHERE id = ?', [$id]) === null);
    $plain = http($t, 'tutor/paper_out.php?id=' . $id . '&key=1')['body'];
    check('and the paper prints as before, solutions and all', str_contains($plain, '>Solutions<') && !str_contains($plain, 'class="sec-mk"') && !str_contains($plain, 'Date: '));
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
