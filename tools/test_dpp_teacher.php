<?php
// A teacher's DPP written with the AI (migration 097, lib/Dpp.php), through
// tools/ai_mock.php: the form refuses another teacher's batch, too many
// questions, no kind and the day's limit; a photo of the notes is read once
// and deleted; the questions come in the kinds and levels asked, each solved
// again by the reviewer (a disagreement says "Check this"); the teacher
// changes one, swaps one and takes one out; "Make the DPP" puts them in the
// teacher's own pool (source 'ai', never the bank) and makes a draft DPP,
// once. Sent, a student of the batch does it with no clock (deadline = its
// close) and sees the result at once; it is not a class test (lists, report
// cards), the print page is the teacher's, the switches close it, and an
// old draft is cleared at night. Removes everything it made.
//
//     php tools/scratch/run_with_mock.php tools/test_dpp_teacher.php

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
function http(string $jar, string $p, $post = null, array $files = []): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post)) {
        $post = captcha_add($jar, $p, $post);
        if ($files) {
            // Multipart: nested arrays flattened by hand, the files added as CURLFile.
            $flat = [];
            foreach ($post as $k => $v) {
                if (is_array($v)) {
                    foreach (array_values($v) as $i => $vv) {
                        $flat[$k . '[' . $i . ']'] = (string)$vv;
                    }
                } else {
                    $flat[$k] = (string)$v;
                }
            }
            foreach ($files as $i => $f) {
                $flat['pictures[' . $i . ']'] = new CURLFile($f, 'image/png', 'notes' . $i . '.png');
            }
            $post = $flat;
        } else {
            $post = http_build_query($post);
        }
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1, CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'head' => substr($r, 0, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function loc(array $r): string
{
    preg_match('/^Location: (.+)$/mi', $r['head'], $m);
    return trim($m[1] ?? '');
}

check('migration 097 has run here', Dpp::ready() && TeacherTest::kindReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$jars = [];
$bank = [];
$chapter = 0;
$topic = 0;
$png = '';
$settingsBackup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usageBackup = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$savedPerm = Db::all("SELECT * FROM staff_permissions WHERE audience = 'role:teacher'");
$fmt = static fn(string $when): string => date('Y-m-d\TH:i', strtotime($when));
$set = static function (string $k, string $v): void {
    set_setting($k, $v);
    settings_cache(true);
};

try {
    $set('staff_2step', '0');
    $set('staff_alert_email', '');
    $set('student_login', 'optional');
    $set('feature_class_tests', '1');
    $set('feature_dpp', '1');
    $set('show_result_to_student', '1');
    $set('ai_key_claude', Ai::encrypt('test-key-claude'));
    $set('ai_key_gemini', Ai::encrypt('test-key-gemini'));
    $set('aigen_provider', 'claude');
    $set('aigen_model', 'claude-haiku-4-5');
    $set('aireview_provider', 'gemini');
    $set('aireview_model', 'gemini-3.8-flash');
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();

    foreach (['t' => ROLE_TEACHER, 't2' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_dp_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ dp $k", 'role' => $role]);
    }
    $b1 = Batch::save(['name' => "ZZ DP1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ DP2 $tag", 'is_active' => 1]);
    $batches = [$b1, $b2];
    Batch::addTeacher($b1, $staff['t'], 0);
    Batch::addTeacher($b2, $staff['t2'], 0);
    foreach (['A' => $b1, 'C' => $b2] as $x => $b) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZDP{$TAG}$x", 'name' => "ZZ Dp $x", 'batch_id' => $b, 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapter = Db::insert('chapters', ['name' => "ZZ DP chapter $tag", 'category' => $course, 'is_visible' => 1]);
    $topic = Db::insert('topics', ['chapter_id' => $chapter, 'name' => "ZZ DP topic $tag"]);
    for ($i = 1; $i <= 2; $i++) {
        $bank[] = Db::insert('questions', ['chapter_id' => $chapter, 'category' => $course, 'question_type' => 'single', 'question' => "ZZ dp bank $tag $i",
            'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '2', 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    }
    // A small picture of "notes".
    $png = (string)tempnam(sys_get_temp_dir(), 'dpn') . '.png';
    $im = imagecreatetruecolor(40, 30);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    imagepng($im, $png);

    $sign = static function (string $k) use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'dp');
        $jars[] = $jar;
        $h = http($jar, 'login.php')['body'];
        http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_dp_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $student = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'dp');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZDP$TAG$x", 'password' => 'secret123']);
        return $jar;
    };
    $tid = $staff['t'];

    // ---- the page and the form ----------------------------------------------------------------
    $t = $sign('t');
    $page = http($t, 'teacher/dpp.php');
    check('the DPP page opens with the AI form', $page['code'] === 200 && str_contains($page['body'], 'Write a DPP with the AI') && str_contains($page['body'], "ZZ DP topic $tag"));
    check('the teacher menu has DPP', str_contains($page['body'], 'teacher/dpp.php') || str_contains($page['body'], '/dpp'));
    $form = ['_csrf' => csrf($page['body']), 'action' => 'ai', 'batch_ids' => [$b1], 'chapter_id' => $chapter, 'topic_id' => $topic, 'level' => 'mix', 'count' => 6,
        'types' => ['single', 'numerical'], 'notes' => 'Taught: motion in a straight line, equations of motion. MOCK:disagree'];
    $drafts = static fn(): int => (int)Db::value('SELECT COUNT(*) FROM dpp_drafts WHERE teacher_id = ?', [$tid]);
    $r = http($t, 'teacher/dpp.php', ['batch_ids' => [$b2]] + $form);
    check('another teacher\'s batch is refused', $drafts() === 0 && str_contains($r['body'], 'Choose only batches you teach'));
    $r = http($t, 'teacher/dpp.php', ['count' => 30] + $form);
    check('more than 25 questions is refused', $drafts() === 0 && str_contains($r['body'], '5 to 25 questions'));
    $r = http($t, 'teacher/dpp.php', ['types' => []] + $form);
    check('no kind of question is refused', $drafts() === 0 && str_contains($r['body'], 'Tick at least one kind'));
    AiClient::countItems('dpp:' . $tid, 98);
    $r = http($t, 'teacher/dpp.php', $form);
    check('the day\'s limit is kept', $drafts() === 0 && str_contains($r['body'], 'can write 2 more questions'));
    Db::run('DELETE FROM ai_usage WHERE who = ? AND day = CURDATE()', ['dpp:' . $tid]);

    $r = http($t, 'teacher/dpp.php', $form, [$png]);
    $d = Db::one('SELECT * FROM dpp_drafts WHERE teacher_id = ? ORDER BY id DESC LIMIT 1', [$tid]);
    $id = (int)($d['id'] ?? 0);
    $pics = json_decode((string)($d['pictures'] ?? ''), true) ?: [];
    check('the draft starts and opens its page', $id > 0 && str_contains(loc($r), 'dpp_draft.php?id=' . $id), loc($r));
    check('the picture is kept by our own name until read', $d && $d['stage'] === 'read' && count($pics) === 1 && str_starts_with($pics[0], 'uploads/temp/dpp-' . $tid . '-') && is_file(APP_ROOT . '/' . $pics[0]));

    // ---- writing ---------------------------------------------------------------------------------
    $dp = http($t, "teacher/dpp_draft.php?id=$id");
    check('the draft page shows the progress', $dp['code'] === 200 && str_contains($dp['body'], 'Reading your notes') && str_contains($dp['body'], 'dpp-draft.js'));
    $t2 = $sign('t2');
    check('another teacher cannot open it', http($t2, "teacher/dpp_draft.php?id=$id")['code'] === 302);
    $c = curl_init(BASE . 'teacher/dpp_step.php');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEFILE => $t, CURLOPT_COOKIEJAR => $t, CURLOPT_TIMEOUT => 120, CURLOPT_POST => 1,
        CURLOPT_POSTFIELDS => http_build_query(['_csrf' => csrf($dp['body']), 'draft' => $id, 'action' => 'step'])]);
    $j = json_decode((string)curl_exec($c), true);
    $d = Dpp::find($tid, $id);
    check('one step reads the notes', ($j['ok'] ?? false) && $d['stage'] === 'write' && $d['pictures'] === null, json_encode($j));
    clearstatcache();
    check('the picture is deleted once read', !is_file(APP_ROOT . '/' . $pics[0]));
    check('what was read joins the notes, markers broken', str_contains((string)$d['notes'], 'MOCK notes from 1 page') && !str_contains((string)$d['notes'], '[[img'));
    $c = curl_init(BASE . 'teacher/dpp_step.php');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEFILE => $t2, CURLOPT_COOKIEJAR => $t2, CURLOPT_TIMEOUT => 60, CURLOPT_POST => 1,
        CURLOPT_POSTFIELDS => http_build_query(['_csrf' => csrf(http($t2, 'teacher/dpp.php')['body']), 'draft' => $id])]);
    $j2 = json_decode((string)curl_exec($c), true);
    check('another teacher cannot step it', ($j2['ok'] ?? true) === false);

    $steps = 0;
    do {
        $p = Dpp::step($tid, $id);
        $steps++;
    } while (!$p['done'] && $steps < 40);
    $items = Dpp::items($id);
    $kinds = array_count_values(array_column($items, 'question_type'));
    $levels = array_count_values(array_column($items, 'difficulty'));
    check("ready after $steps steps", $p['done'] && $p['status'] === 'ready', json_encode($p));
    check('six questions in the kinds asked', count($items) === 6 && ($kinds['single'] ?? 0) === 3 && ($kinds['numerical'] ?? 0) === 3, json_encode($kinds));
    check('a mix of levels', ($levels['easy'] ?? 0) === 2 && ($levels['medium'] ?? 0) === 2 && ($levels['hard'] ?? 0) === 2, json_encode($levels));
    $rev = array_count_values(array_column($items, 'review_status'));
    check('the reviewer agrees with five and doubts one', ($rev['agree'] ?? 0) === 5 && ($rev['check'] ?? 0) === 1, json_encode($rev));
    check('the questions count against the day', Dpp::usedToday($tid) === 6);
    $doubted = array_values(array_filter($items, static fn($i) => $i['review_status'] === 'check'))[0] ?? null;
    check('the doubt carries the reviewer\'s answer', $doubted && $doubted['review_answer'] !== null && $doubted['review_answer'] !== $doubted['correct_options']);

    $dp = http($t, "teacher/dpp_draft.php?id=$id");
    check('the page shows each question with what the reviewer found', $dp['code'] === 200 && str_contains($dp['body'], 'Check this') && str_contains($dp['body'], 'Second AI agrees')
        && str_contains($dp['body'], 'The second AI\'s answer') && str_contains($dp['body'], 'Make the DPP'));

    // ---- the teacher's changes ------------------------------------------------------------------------
    $single = array_values(array_filter($items, static fn($i) => $i['question_type'] === 'single' && $i['review_status'] === 'agree'))[0];
    $edit = ['_csrf' => csrf($dp['body']), 'id' => $id, 'action' => 'edit', 'item' => $single['id'], 'question' => 'ZZ edited question $x^2$', 'option1' => 'p', 'option2' => 'q', 'option3' => 'r', 'option4' => 's',
        'solution' => 'Because s.', 'difficulty' => 'hard'];
    http($t, 'teacher/dpp_draft.php', $edit);
    check('a change without a tick is refused', Db::value('SELECT question FROM dpp_draft_items WHERE id = ?', [$single['id']]) === $single['question']);
    http($t, 'teacher/dpp_draft.php', $edit + ['correct_options' => [4]]);
    $e = Db::one('SELECT * FROM dpp_draft_items WHERE id = ?', [$single['id']]);
    check('the teacher\'s change is kept', $e['question'] === 'ZZ edited question $x^2$' && $e['correct_options'] === '4' && (int)$e['edited'] === 1 && $e['difficulty'] === 'hard');

    http($t, 'teacher/dpp_draft.php', ['_csrf' => csrf($dp['body']), 'id' => $id, 'action' => 'replace', 'item' => $doubted['id']]);
    $nw = Db::one('SELECT * FROM dpp_draft_items WHERE id = ?', [$doubted['id']]);
    check('a new question takes the doubted one\'s place', $nw['question'] !== $doubted['question'] && $nw['review_status'] === 'waiting' && Dpp::find($tid, $id)['status'] === 'writing');
    $p = Dpp::step($tid, $id);
    $p = $p['done'] ? $p : Dpp::step($tid, $id);
    check('it is checked again', $p['done'] && Db::value('SELECT review_status FROM dpp_draft_items WHERE id = ?', [$doubted['id']]) === 'agree');
    $gone = (int)$items[count($items) - 1]['id'];
    http($t, 'teacher/dpp_draft.php', ['_csrf' => csrf($dp['body']), 'id' => $id, 'action' => 'remove', 'item' => $gone]);
    check('a question is taken out', count(Dpp::items($id)) === 5);
    http($t2, 'teacher/dpp_draft.php', ['_csrf' => csrf(http($t2, 'teacher/dpp.php')['body']), 'id' => $id, 'action' => 'remove', 'item' => (int)$items[0]['id']]);
    check('another teacher cannot take one out', count(Dpp::items($id)) === 5);

    // ---- making the DPP -------------------------------------------------------------------------------
    check('nothing is in the bank yet', !(int)Db::value("SELECT COUNT(*) FROM questions WHERE chapter_id = ? AND source <> 'manual'", [$chapter]));
    $r = http($t, 'teacher/dpp_draft.php', ['_csrf' => csrf($dp['body']), 'id' => $id, 'action' => 'confirm', 'title' => "ZZ DPP $tag"]);
    $test = Db::one("SELECT * FROM teacher_tests WHERE teacher_id = ? AND kind = 'dpp'", [$tid]);
    $x = (int)($test['id'] ?? 0);
    check('a draft DPP is made and opened', $x > 0 && str_contains(loc($r), 'dpp_paper.php?id=' . $x), loc($r));
    check('no clock and no challenges', $test && $test['status'] === 'draft' && (int)$test['duration_min'] === 0 && (int)($test['challenge_hours'] ?? 0) === 0 && $test['title'] === "ZZ DPP $tag");
    $pool = Db::all('SELECT * FROM teacher_questions WHERE owner_id = ?', [$tid]);
    check('the questions go to the teacher\'s pool, marked as the AI\'s', count($pool) === 5 && !array_filter($pool, static fn($q) => $q['source'] !== 'ai'));
    check('the edited question kept its key', (bool)array_filter($pool, static fn($q) => $q['question'] === 'ZZ edited question $x^2$' && $q['correct_options'] === '4'));
    check('the DPP holds them', count(TeacherTest::items($x)) === 5 && Dpp::find($tid, $id)['status'] === 'used' && (int)Dpp::find($tid, $id)['test_id'] === $x);
    http($t, 'teacher/dpp_draft.php', ['_csrf' => csrf($dp['body']), 'id' => $id, 'action' => 'confirm', 'title' => 'again']);
    check('a second press makes no second DPP', (int)Db::value("SELECT COUNT(*) FROM teacher_tests WHERE teacher_id = ? AND kind = 'dpp'", [$tid]) === 1);
    check('the used draft goes to its DPP', str_contains(loc(http($t, "teacher/dpp_draft.php?id=$id")), 'dpp_paper.php?id=' . $x));

    // ---- the DPP's page ---------------------------------------------------------------------------------
    $b = http($t, "teacher/dpp_paper.php?id=$x");
    check('the DPP page opens', $b['code'] === 200 && str_contains($b['body'], "ZZ DPP $tag") && str_contains($b['body'], 'no time limit') && str_contains($b['body'], 'dpp_print.php?id=' . $x));
    check('the class test page sends it to its own', str_contains(loc(http($t, "teacher/test.php?id=$x")), 'dpp_paper.php?id=' . $x));
    check('class tests do not list it, DPPs do', !str_contains(http($t, 'teacher/tests.php')['body'], "ZZ DPP $tag") && str_contains(http($t, 'teacher/dpp.php')['body'], "ZZ DPP $tag"));
    http($t, "teacher/dpp_paper.php?id=$x", ['_csrf' => csrf($b['body']), 'action' => 'add_bank', 'chapter_id' => $chapter, 'type' => 'single', 'level' => '', 'count' => 1]);
    check('a bank question can be added', count(TeacherTest::items($x)) === 6);
    $pr = http($t, "teacher/dpp_print.php?id=$x");
    check('the print page draws it', $pr['code'] === 200 && str_contains($pr['body'], "ZZ DPP $tag") && str_contains($pr['body'], 'ZZ edited question') && !str_contains($pr['body'], 'Because s.'));
    $pk = http($t, "teacher/dpp_print.php?id=$x&key=1");
    check('with answers it adds the key and solutions', str_contains($pk['body'], 'Answers') && str_contains($pk['body'], 'Because s.') && str_contains($pk['body'], '(d)'));
    check('another teacher cannot print it', http($t2, "teacher/dpp_print.php?id=$x")['code'] === 302);

    // ---- sending and doing it -----------------------------------------------------------------------------
    http($t, "teacher/dpp_paper.php?id=$x", ['_csrf' => csrf($b['body']), 'action' => 'details', 'title' => "ZZ DPP $tag", 'duration_min' => 0,
        'opens' => $fmt('-2 minutes'), 'closes' => $fmt('+1 day 22:00')]);
    http($t, "teacher/dpp_paper.php?id=$x", ['_csrf' => csrf($b['body']), 'action' => 'send']);
    $test = TeacherTest::find($x);
    $pattern = Pattern::find((int)$test['pattern_id']);
    check('sent, its result out from the start', $test['status'] === 'sent' && $test['results_at'] !== null && $pattern && $pattern['ui_allowed'] === 'modern', json_encode([$test['status'], $test['results_at'], $pattern['ui_allowed'] ?? null]));
    check('the AI\'s questions never reach the bank', !(int)Db::value("SELECT COUNT(*) FROM questions q WHERE q.chapter_id = ? AND q.source = 'teacher' AND " . Question::bankSql('q'), [$chapter]));

    $sa = $student('A');
    $home = http($sa, 'student/home.php');
    check('the student menu has DPP with one to do', str_contains($home['body'], 'student/dpp.php') && TeacherTest::openCount($students['A'], 'dpp') === 1);
    $sd = http($sa, 'student/dpp.php');
    check('the DPP page lists it to do', $sd['code'] === 200 && str_contains($sd['body'], "ZZ DPP $tag") && str_contains($sd['body'], 'To do') && str_contains($sd['body'], 'no time limit'));
    check('class tests do not list it', !str_contains(http($sa, 'student/tests.php')['body'], "ZZ DPP $tag") && !TeacherTest::forStudent($students['A']));
    $inbox = Inbox::student($students['A']);
    check('the inbox says a DPP is set', (bool)array_filter($inbox, static fn($i) => ($i['key'] ?? '') === 'dpp'));
    $sc = $student('C');
    check('a student of another batch is sent away', str_contains(loc(http($sc, "student/instructions.php?mode=teacher&t=$x")), 'student/dpp.php'));

    $in = http($sa, "student/instructions.php?mode=teacher&t=$x");
    check('the instructions say no time limit', $in['code'] === 200 && str_contains($in['body'], 'DPP from your teacher') && str_contains($in['body'], 'Hand in by') && str_contains($in['body'], 'no time limit'));
    check('"Good to know" speaks of no clock (2.10.6)', str_contains($in['body'], 'There is no time limit') && !str_contains($in['body'], 'The clock keeps running') && !str_contains($in['body'], 'When time runs out'));
    http($sa, 'student/start.php', ['_csrf' => csrf($in['body']), 'mode' => 'teacher', 't' => $x, 'ui_mode' => 'modern']);
    $a = TeacherTest::attemptOf($x, $students['A']);
    check('the paper runs until the DPP closes', $a && (int)$a['result_hidden'] === 0 && abs(strtotime((string)$a['deadline_at']) - strtotime((string)$test['closes_at'])) <= 1, json_encode([$a['deadline_at'] ?? null, $test['closes_at']]));
    $q = http($sa, 'student/quiz.php');
    check('the test screen shows when to hand in, not a clock', $q['code'] === 200 && str_contains($q['body'], 'Hand in by') && str_contains($q['body'], 'untimed: true'));
    Attempt::submit((int)$a['id']);
    $a = Attempt::find((int)$a['id']);
    check('handed in, the result shows at once', $a['status'] === 'submitted' && Attempt::resultShown($a));
    check('it is not one of the day\'s tests', Access::testsUsed(['id' => $students['A']]) === 0);
    $sd = http($sa, 'student/dpp.php');
    check('the DPP page shows it done with marks', str_contains($sd['body'], 'Done') && str_contains($sd['body'], 'See answers and solutions'));
    check('nothing waits to be published', !in_array($x, array_map('intval', array_column(TeacherTest::waitingToPublish($tid), 'id')), true));
    check('not a test for report cards', !(int)Db::value("SELECT COUNT(*) FROM teacher_tests t WHERE t.id = ? AND " . TeacherTest::kindSql('t', 'test'), [$x]));

    // ---- the switches -----------------------------------------------------------------------------------
    $set('feature_dpp', '0');
    check('switched off, the teacher page is gone', http($t, 'teacher/dpp.php')['code'] === 404);
    // A student who may make their own DPP (2.8.0) keeps the page, without the teacher's.
    check('the student\'s DPP page loses the teacher\'s DPPs', !str_contains(http($sa, 'student/dpp.php?tab=teacher')['body'], "ZZ DPP $tag"));
    $set('feature_own_dpp', '0');
    check('and with own DPPs off too, the menu leaves it', !str_contains(http($sa, 'student/home.php')['body'], 'student/dpp.php'));
    $set('feature_own_dpp', '1');
    $set('feature_dpp', '1');
    Db::insert('staff_permissions', ['audience' => 'role:teacher', 'perm_key' => 'teach.dpp', 'value' => 0]);
    StaffAccess::reset();
    check('with the part shut, the teacher page is locked', http($t, 'teacher/dpp.php')['code'] === 403);
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    StaffAccess::reset();

    // ---- deleting and the night's clean-up -------------------------------------------------------------
    $form['_csrf'] = csrf(http($t, 'teacher/dpp.php')['body']);
    http($t, 'teacher/dpp.php', ['notes' => 'Second.'] + $form);
    $id2 = (int)Db::value("SELECT id FROM dpp_drafts WHERE teacher_id = ? AND status = 'writing' ORDER BY id DESC LIMIT 1", [$tid]);
    check('a draft with no pictures starts at writing', $id2 > 0 && Dpp::find($tid, $id2)['stage'] === 'write');
    http($t, 'teacher/dpp.php', ['_csrf' => $form['_csrf'], 'action' => 'delete_draft', 'draft' => $id2]);
    check('a draft is deleted', !Dpp::find($tid, $id2));
    Db::run('UPDATE dpp_drafts SET updated_at = NOW() - INTERVAL 20 DAY WHERE id = ?', [$id]);
    check('an old draft is cleared at night', Dpp::purgeOld() >= 1 && !Dpp::find($tid, $id) && TeacherTest::find($x) !== null);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run("DELETE FROM staff_permissions WHERE audience = 'role:teacher'");
    foreach ($savedPerm as $row) {
        Db::insert('staff_permissions', $row);
    }
    StaffAccess::reset();
    $ids = implode(',', array_map('intval', $staff ?: [0]));
    foreach (Db::all("SELECT pictures FROM dpp_drafts WHERE teacher_id IN ($ids)") as $dr) {
        foreach (json_decode((string)$dr['pictures'], true) ?: [] as $p) {
            if (str_starts_with((string)$p, 'uploads/temp/dpp-')) {
                @unlink(APP_ROOT . '/' . $p);
                @rmdir(dirname(APP_ROOT . '/' . $p));
            }
        }
    }
    foreach (glob(APP_ROOT . '/uploads/temp/dpp-{' . $ids . '}-*', GLOB_BRACE) ?: [] as $dir) {
        array_map('unlink', glob($dir . '/*') ?: []);
        @rmdir($dir);
    }
    Db::run("DELETE FROM dpp_drafts WHERE teacher_id IN ($ids)");
    foreach (Db::all("SELECT id, pattern_id FROM teacher_tests WHERE teacher_id IN ($ids)") as $row) {
        $id = (int)$row['id'];
        $qids = array_map('intval', array_column(Db::all('SELECT question_id FROM teacher_test_items WHERE test_id = ? AND pool_question_id IS NOT NULL AND question_id IS NOT NULL', [$id]), 'question_id'));
        foreach (Db::all('SELECT id FROM quiz_attempts WHERE teacher_test_id = ?', [$id]) as $att) {
            Db::run('DELETE FROM mail_queue WHERE ref = ?', ['result:' . (int)$att['id']]);
            Db::run('DELETE FROM quiz_attempts WHERE id = ?', [(int)$att['id']]);
        }
        Db::run('DELETE FROM mail_queue WHERE ref LIKE ?', ['ctest:%:' . $id]);
        Db::run('DELETE FROM teacher_tests WHERE id = ?', [$id]);
        if ($qids) {
            Db::run('DELETE FROM questions WHERE id IN (' . implode(',', $qids) . ')');
        }
        if (!empty($row['pattern_id'])) {
            Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [(int)$row['pattern_id']]);
            Db::run('DELETE FROM exam_patterns WHERE id = ?', [(int)$row['pattern_id']]);
        }
    }
    Db::run("DELETE FROM teacher_questions WHERE owner_id IN ($ids)");
    foreach ($students as $sid) {
        foreach (Db::all('SELECT id FROM quiz_attempts WHERE student_id = ?', [$sid]) as $att) {
            Db::run('DELETE FROM quiz_attempts WHERE id = ?', [(int)$att['id']]);
        }
        Db::run('DELETE FROM mail_queue WHERE to_email IN (SELECT email FROM students WHERE id = ?)', [$sid]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'student_questions', 'student_badges'] as $tb) {
            try {
                Db::run("DELETE FROM $tb WHERE student_id = ?", [$sid]);
            } catch (Throwable) {
            }
        }
        Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    }
    if ($bank) {
        Db::run('DELETE FROM questions WHERE id IN (' . implode(',', $bank) . ')');
    }
    if ($topic) {
        Db::run('DELETE FROM topics WHERE id = ?', [$topic]);
    }
    if ($chapter) {
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapter]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapter]);
    }
    foreach ($batches as $bid) {
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$bid]);
        Db::run('DELETE FROM batches WHERE id = ?', [$bid]);
    }
    foreach ($staff as $k => $sid) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$sid]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$sid]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_dp_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$sid]);
    }
    Db::run('DELETE FROM app_settings');
    foreach ($settingsBackup as $s) {
        Db::run('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', [$s['setting_key'], $s['setting_value']]);
    }
    settings_cache(true);
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usageBackup as $u) {
        Db::insert('ai_usage', $u);
    }
    if ($png !== '') {
        @unlink($png);
        @unlink(substr($png, 0, -4));
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
    echo "\ncleaned up\n";
}

echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
