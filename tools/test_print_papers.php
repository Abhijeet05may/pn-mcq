<?php
// Papers to print (migration 059): an editor starts a paper and fills it at
// random and by hand; a question is never on it twice; a passage's question,
// a hidden one, a class test's copy and one fixed in a group test still to
// come are never offered; sections, marks, order and removal; the answer key
// and Set B (questions and options in another order, the same every time,
// the key following, a figure's options never moved); the print page shows
// no answer, the key page does; a teacher only from their subjects and their
// own pool; who may open and change a paper; the switch. Removes everything
// it made, and puts settings back.
//
//     php tools/test_print_papers.php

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
        $post = http_build_query($post);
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

check('migration 059 has run here', PrintPaper::ready());

$tag = strtolower(bin2hex(random_bytes(3)));
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$jars = [];
$chapters = [];
$subjects = [];
$qids = [];
$passage = 0;
$group = 0;
$batches = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'feature_paper_builder', 'institute_name'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('feature_paper_builder', '1');
settings_cache(true);
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience IN ('role:teacher', 'role:editor')");
$logFile = APP_ROOT . '/logs/app-error.log';
clearstatcache();
$logAt = is_file($logFile) ? filesize($logFile) : 0;

try {
    Db::run("DELETE FROM staff_permissions WHERE audience IN ('role:teacher', 'role:editor')");
    StaffAccess::reset();
    foreach (['ed' => ROLE_EDITOR, 'ed2' => ROLE_EDITOR, 'ad' => ROLE_ADMIN, 't' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_pp_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ pp $k", 'role' => $role]);
    }
    $me = static fn(string $k) => ['id' => $staff[$k], 'role' => match ($k[0]) { 't' => ROLE_TEACHER, 'a' => ROLE_ADMIN, default => ROLE_EDITOR }, 'name' => "ZZ pp $k"];
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $subjects = [Db::insert('subjects', ['name' => "ZZ PP Physics $tag"]), Db::insert('subjects', ['name' => "ZZ PP Chemistry $tag"])];
    $chapters = [
        Db::insert('chapters', ['name' => "ZZ PP motion $tag", 'category' => $course, 'subject_id' => $subjects[0], 'is_visible' => 1]),
        Db::insert('chapters', ['name' => "ZZ PP bonds $tag", 'category' => $course, 'subject_id' => $subjects[1], 'is_visible' => 1]),
    ];
    [$ch, $ch2] = $chapters;
    $q = static function (array $f) use ($ch, $course, $tag, &$qids): int {
        return $qids[] = Db::insert('questions', $f + ['chapter_id' => $ch, 'category' => $course, 'question_type' => 'single',
            'option1' => 'apple', 'option2' => 'banana', 'option3' => 'cherry', 'option4' => 'damson', 'correct_options' => '2',
            'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    };
    $plain = [];
    for ($i = 1; $i <= 8; $i++) {
        $plain[] = $q(['question' => "ZZ plain $tag $i: speed of \$v = u + at\$", 'solution' => "Worked $tag $i", 'difficulty' => $i <= 4 ? 'easy' : 'hard']);
    }
    $multi = $q(['question' => "ZZ multi $tag", 'question_type' => 'multiple', 'correct_options' => '1,3']);
    $num = $q(['question' => "ZZ number $tag", 'question_type' => 'numerical', 'option1' => null, 'option2' => null, 'option3' => null, 'option4' => null, 'correct_options' => null, 'numerical_answer' => 9.8, 'numerical_tolerance' => 0.1]);
    $fig = $q(['question' => "ZZ figure options $tag", 'options_in_figure' => 1, 'option1' => '', 'option2' => '', 'option3' => '', 'option4' => '', 'correct_options' => '4']);
    $passage = Db::insert('passages', ['content' => "ZZ PP passage $tag", 'chapter_id' => $ch]);
    $inPassage = $q(['question' => "ZZ in passage $tag", 'passage_id' => $passage]);
    $hidden = $q(['question' => "ZZ hidden $tag", 'is_active' => 0]);
    $copy = $q(['question' => "ZZ teacher copy $tag", 'source' => 'teacher']);
    $fixed = $q(['question' => "ZZ in a group test $tag"]);
    $pattern = (int)Db::value('SELECT id FROM exam_patterns ORDER BY id LIMIT 1');
    $group = Db::insert('group_tests', ['code' => 'ZZ' . strtoupper($tag), 'title' => "ZZ PP group $tag", 'made_by' => 'staff', 'category' => $course, 'pattern_id' => $pattern,
        'question_count' => 1, 'starts_at' => date('Y-m-d H:i:s', strtotime('+1 day')), 'duration_min' => 60, 'ends_at' => date('Y-m-d H:i:s', strtotime('+1 day +1 hour')), 'status' => 'scheduled']);
    Db::insert('group_test_questions', ['group_test_id' => $group, 'question_id' => $fixed, 'section_id' => 0, 'q_order' => 1]);
    $other = $qids[] = Db::insert('questions', ['chapter_id' => $ch2, 'category' => $course, 'question_type' => 'single', 'question' => "ZZ chemistry $tag",
        'option1' => 'a', 'option2' => 'b', 'correct_options' => '1', 'difficulty' => 'easy', 'is_active' => 1, 'source' => 'manual']);

    $sign = static function (string $k, string $page = 'login.php') use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'pp');
        $jars[] = $jar;
        $h = http($jar, $page)['body'];
        http($jar, $page, ['_csrf' => csrf($h), 'username' => "zz_pp_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };

    // ---- what may go on a paper -----------------------------------------------------------------
    $offered = array_map('intval', array_column(Db::all('SELECT q.id FROM questions q WHERE q.chapter_id = ? AND ' . PrintPaper::bankSql('q'), [$ch]), 'id'));
    check('a passage\'s, a hidden, a class test\'s copy and a coming group test\'s question are never offered',
        !array_intersect([$inPassage, $hidden, $copy, $fixed], $offered) && count($offered) === 11, json_encode($offered));
    Db::run('UPDATE group_tests SET ends_at = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [$group]);
    check('once the group test is over, its question is offered again', (bool)Db::value('SELECT 1 FROM questions q WHERE q.id = ? AND ' . PrintPaper::bankSql('q'), [$fixed]));
    Db::run('UPDATE group_tests SET ends_at = NOW() + INTERVAL 1 DAY WHERE id = ?', [$group]);

    // ---- an editor builds a paper -----------------------------------------------------------------
    $ed = $sign('ed');
    $list = http($ed, 'editor/print_papers.php');
    check('the editor\'s page opens', $list['code'] === 200 && str_contains($list['body'], 'Start a paper'));
    http($ed, 'editor/print_papers.php', ['_csrf' => csrf($list['body']), 'kind' => 'dpp', 'title' => '', 'header_name' => 'X']);
    check('a paper needs a title', !Db::value('SELECT 1 FROM print_papers WHERE owner_id = ?', [$staff['ed']]));
    $r = http($ed, 'editor/print_papers.php', ['_csrf' => csrf($list['body']), 'kind' => 'dpp', 'title' => "ZZ DPP $tag", 'header_name' => "ZZ Institute $tag", 'duration_min' => '45',
        'instructions' => "All questions carry marks.\nNo calculators.", 'show_marks' => '1']);
    $pid = (int)Db::value('SELECT id FROM print_papers WHERE owner_id = ?', [$staff['ed']]);
    check('a paper is started and opens to its builder', $pid > 0 && str_contains($r['loc'], 'print_paper.php?id=' . $pid));
    $b = http($ed, 'editor/print_paper.php?id=' . $pid);
    check('the builder opens with the ways to add', $b['code'] === 200 && str_contains($b['body'], 'Add questions at random') && str_contains($b['body'], 'Choose questions from the bank')
        && !str_contains($b['body'], 'Add from your own questions'));
    $post = static fn(array $f) => http($ed, 'editor/print_paper.php?id=' . $pid, $f + ['_csrf' => csrf($b['body'])]);
    $post(['action' => 'random', 'chapter_id' => $ch, 'type' => 'single', 'level' => 'easy', 'count' => '3', 'section' => 'Section A', 'marks' => '4']);
    $items = PrintPaper::items(PrintPaper::find($pid));
    check('three easy single questions at random, in Section A, 4 marks each', count($items) === 3
        && !array_filter($items, static fn($i) => $i['q']['difficulty'] !== 'easy' || $i['section'] !== 'Section A' || (float)$i['marks'] !== 4.0));
    $post(['action' => 'random', 'chapter_id' => $ch, 'type' => 'single', 'level' => 'easy', 'count' => '10', 'section' => 'Section A', 'marks' => '4']);
    check('asking again adds only those not on it yet', count(PrintPaper::items(PrintPaper::find($pid))) === 4);
    check('more than one chapter\'s worth at a time is refused', threw(static fn() => PrintPaper::addRandom($me('ed'), $pid, $ch, '', '', PrintPaper::MAX_PICK + 1)));
    $found = PrintPaper::search($me('ed'), PrintPaper::find($pid), $ch, '', '', '', 1);
    check('choosing by hand lists the chapter, marking what is on the paper', $found['total'] === 11 && count(array_filter($found['rows'], static fn($r) => (int)$r['on_paper'])) === 4);
    check('words narrow it', PrintPaper::search($me('ed'), PrintPaper::find($pid), $ch, '', '', 'number', 1)['total'] === 1);
    $pick = http($ed, 'editor/print_paper.php?id=' . $pid . '&chapter=' . $ch . '&type=multiple');
    check('the search shows the multiple question to tick', str_contains($pick['body'], 'name="q[]" value="' . $multi . '"'));
    $post(['action' => 'bank', 'q' => [$multi, $num, $fig, $fixed, $inPassage], 'section' => 'Section B', 'marks' => '']);
    $items = PrintPaper::items(PrintPaper::find($pid));
    check('ticked questions are added; ones never offered are skipped', count($items) === 7 && !array_filter($items, static fn($i) => in_array((int)$i['bank_question_id'], [$fixed, $inPassage], true)));

    // ---- sections, marks, order ---------------------------------------------------------------------
    $byQ = array_column($items, null, 'bank_question_id');
    $post(['action' => 'items', 'sec' => [$byQ[$num]['id'] => 'Section B', $byQ[$multi]['id'] => 'Section B'], 'mk' => [$byQ[$num]['id'] => '3', $byQ[$multi]['id'] => 'abc']]);
    check('a bad mark refuses the save', PrintPaper::items(PrintPaper::find($pid))[5]['marks'] === null);
    $post(['action' => 'items', 'sec' => [$byQ[$num]['id'] => 'Section B', $byQ[$multi]['id'] => 'Section B', $byQ[$fig]['id'] => 'Section B'], 'mk' => [$byQ[$num]['id'] => '3', $byQ[$multi]['id'] => '4', $byQ[$fig]['id'] => '4']]);
    $post(['action' => 'items', 'op' => 'up-' . $byQ[$fig]['id']]);
    $order = array_map(static fn($i) => (int)$i['bank_question_id'], PrintPaper::items(PrintPaper::find($pid)));
    check('marks saved, and a question moved up', array_search($fig, $order, true) === array_search($num, $order, true) - 1);
    $first = PrintPaper::items(PrintPaper::find($pid))[0];
    $post(['action' => 'items', 'op' => 'remove-' . $first['id']]);
    check('a question is removed', count(PrintPaper::items(PrintPaper::find($pid))) === 6);

    // ---- the key and Set B ----------------------------------------------------------------------------
    $paper = PrintPaper::find($pid);
    $A = PrintPaper::layout($paper, 'A');
    $B = PrintPaper::layout($paper, 'B');
    check('Set A: two sections, 6 questions, total marks', count($A['sections']) === 2 && $A['count'] === 6 && abs($A['total'] - 23.0) < 0.001, json_encode([$A['count'], $A['total']]));
    $rowOf = static function (array $L, int $qid): ?array {
        foreach ($L['sections'] as $s) {
            foreach ($s['rows'] as $r) {
                if ((int)$r['q']['id'] === $qid) {
                    return $r;
                }
            }
        }
        return null;
    };
    $ra = $rowOf($A, $multi);
    check('Set A keys a multiple by its letters, a numerical with its tolerance', $A['key'][$ra['n']] === '(a) (c)' && $A['key'][$rowOf($A, $num)['n']] === '9.8 ± 0.1');
    $rb = $rowOf($B, $multi);
    $letters = [];
    foreach ($rb['order'] as $pos => $orig) {
        if (in_array($orig, [1, 3], true)) {
            $letters[] = '(' . option_letter($pos + 1) . ')';
        }
    }
    check('Set B\'s key follows its own option order', $B['key'][$rb['n']] === implode(' ', $letters));
    $secQ = static fn(array $L, int $i) => array_map(static fn($r) => (int)$r['q']['id'], $L['sections'][$i]['rows']);
    check('Set B keeps each section\'s questions, in its own order', $secQ($B, 0) !== $secQ($A, 0) || $secQ($B, 1) !== $secQ($A, 1));
    $s0a = $secQ($A, 0);
    sort($s0a);
    $s0b = $secQ($B, 0);
    sort($s0b);
    check('and the same questions in each section', $s0b === $s0a);
    check('Set B is the same every time', json_encode(PrintPaper::layout($paper, 'B')['key']) === json_encode($B['key']));
    check('options drawn in a figure are never moved', $rowOf($B, $fig)['order'] === [1, 2, 3, 4] && $B['key'][$rowOf($B, $fig)['n']] === '(d)');

    // ---- the print page ---------------------------------------------------------------------------------
    $out = http($ed, 'editor/print_paper_out.php?id=' . $pid);
    check('the print page: light, the name at the top, the questions, the time and marks', $out['code'] === 200 && str_contains($out['body'], 'data-theme="light"')
        && str_contains($out['body'], "ZZ Institute $tag") && str_contains($out['body'], "ZZ multi $tag") && str_contains($out['body'], 'Time: 45 min') && str_contains($out['body'], 'Maximum marks: 23')
        && str_contains($out['body'], 'No calculators.'));
    check('it gives no answer away: no key, no solution', !str_contains($out['body'], 'Answer key ·') && !str_contains($out['body'], "Worked $tag") && !str_contains($out['body'], '9.8'));
    $key = http($ed, 'editor/print_paper_out.php?id=' . $pid . '&key=1&set=B');
    check('the key page has Set B\'s key and the solutions', str_contains($key['body'], 'Answer key · Set B') && str_contains($key['body'], e($B['key'][$rb['n']]))
        && str_contains($key['body'], '9.8 ± 0.1'));

    // ---- who may open and change it ---------------------------------------------------------------------
    $ed2 = $sign('ed2');
    check('another editor cannot open it', !str_contains(http($ed2, 'editor/print_paper.php?id=' . $pid)['body'], "ZZ multi $tag")
        && !str_contains(http($ed2, 'editor/print_paper_out.php?id=' . $pid)['body'], "ZZ multi $tag") && threw(static fn() => PrintPaper::addBank($me('ed2'), $pid, [$plain[5]])));
    $ad = $sign('ad');
    $av = http($ad, 'admin/qbank/print_paper.php?id=' . $pid);
    $parts = [str_contains($av['body'], "ZZ multi $tag"), !str_contains($av['body'], 'name="action" value="random"'),
        str_contains(http($ad, 'admin/qbank/print_paper_out.php?id=' . $pid)['body'], "ZZ multi $tag"), threw(static fn() => PrintPaper::delete($me('ad'), $pid))];
    check('an admin may view and print it, not change it', !in_array(false, $parts, true), json_encode($parts) . ' ' . $av['code']);
    check('the admin\'s list shows everyone\'s papers', str_contains(http($ad, 'admin/qbank/print_papers.php')['body'], "ZZ DPP $tag"));

    // ---- a teacher -------------------------------------------------------------------------------------
    $b1 = Batch::save(['name' => "ZZ PP batch $tag", 'is_active' => 1]);
    $batches = [$b1];
    Batch::addTeacher($b1, $staff['t'], $subjects[0]);
    Batch::addTeacher($b1, $staff['t2'], 0);
    $tp = PrintPaper::create($me('t'), ['kind' => 'test', 'title' => "ZZ teacher paper $tag", 'header_name' => '', 'show_marks' => '1']);
    check('a teacher takes bank questions only from the subjects they teach', threw(static fn() => PrintPaper::addRandom($me('t'), $tp, $ch2, '', '', 2))
        && PrintPaper::addRandom($me('t'), $tp, $ch, 'numerical', '', 2) === 1 && threw(static fn() => PrintPaper::addBank($me('t'), $tp, [$other])));
    $mine = TeacherTest::poolSave($staff['t'], ['question_type' => 'subjective', 'chapter_id' => $ch, 'difficulty' => 'medium', 'marks' => '5', 'question' => "ZZ explain $tag", 'solution' => 'Model.']);
    $theirs = TeacherTest::poolSave($staff['t2'], ['question_type' => 'single', 'chapter_id' => $ch, 'difficulty' => 'easy', 'question' => "ZZ not yours $tag",
        'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => [1]]);
    check('another teacher\'s pool question is refused', threw(static fn() => PrintPaper::addPool($me('t'), $tp, [$theirs])));
    check('their own is added, with its marks', PrintPaper::addPool($me('t'), $tp, [$mine]) === 1 && (float)PrintPaper::items(PrintPaper::find($tp))[1]['marks'] === 5.0);
    check('an editor has no pool', threw(static fn() => PrintPaper::addPool($me('ed'), $pid, [$mine])));
    $t = $sign('t');
    $tb = http($t, 'teacher/print_paper.php?id=' . $tp);
    check('the teacher\'s builder offers their pool, and only their subjects\' chapters', $tb['code'] === 200 && str_contains($tb['body'], 'Add from your own questions')
        && str_contains($tb['body'], "ZZ PP motion $tag") && !str_contains($tb['body'], "ZZ PP bonds $tag"));
    $tout = http($t, 'teacher/print_paper_out.php?id=' . $tp);
    check('a written question prints with space to write; the name falls back to the institute\'s', str_contains($tout['body'], 'class="write"') && str_contains($tout['body'], e(brand_name())));
    check('a teacher cannot open an editor\'s paper', !str_contains(http($t, 'teacher/print_paper.php?id=' . $pid)['body'], "ZZ multi $tag"));
    check('nor the bank\'s paper pages', http($t, 'qbank/print_papers.php')['code'] !== 200);

    // ---- locked for one role, and the switch -------------------------------------------------------------
    Db::insert('staff_permissions', ['audience' => 'role:editor', 'perm_key' => 'bank.papers', 'value' => 0]);
    StaffAccess::reset();
    check('locked for editors under Control access, the page is refused', http($ed, 'editor/print_papers.php')['code'] === 403);
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:editor' AND perm_key = 'bank.papers'");
    StaffAccess::reset();
    set_setting('feature_paper_builder', '0');
    settings_cache(true);
    check('switched off: the pages answer not available', http($ed, 'editor/print_papers.php')['code'] === 404 && http($t, 'teacher/print_papers.php')['code'] === 404
        && !str_contains(http($t, 'teacher/index.php')['body'], 'teacher/print_papers.php'));
    set_setting('feature_paper_builder', '1');
    settings_cache(true);

    // ---- deleting ----------------------------------------------------------------------------------------
    $b = http($ed, 'editor/print_paper.php?id=' . $pid);
    http($ed, 'editor/print_paper.php?id=' . $pid, ['_csrf' => csrf($b['body']), 'action' => 'delete']);
    check('the editor deletes the paper and its list goes with it, the questions stay', !PrintPaper::find($pid) && !Db::value('SELECT 1 FROM print_paper_items WHERE paper_id = ?', [$pid])
        && (bool)Db::value('SELECT 1 FROM questions WHERE id = ?', [$multi]));

    clearstatcache();
    $logged = is_file($logFile) ? (string)file_get_contents($logFile, false, null, $logAt) : '';
    check('no PHP warning was logged', !preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $logged), substr($logged, 0, 300));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience IN ('role:teacher', 'role:editor')");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM print_papers WHERE owner_id = ?', [$id]);
        Db::run('DELETE FROM teacher_questions WHERE owner_id = ?', [$id]);
    }
    if ($group) {
        Db::run('DELETE FROM group_tests WHERE id = ?', [$group]); // its questions go with it
    }
    if ($qids) {
        Db::run('DELETE FROM questions WHERE id IN (' . implode(',', array_map('intval', $qids)) . ')');
    }
    if ($passage) {
        Db::run('DELETE FROM passages WHERE id = ?', [$passage]);
    }
    foreach ($chapters as $id) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$id]);
    }
    foreach ($batches as $id) {
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($subjects as $id) {
        Db::run('DELETE FROM subjects WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_pp_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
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
