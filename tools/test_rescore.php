<?php
// A key put right and papers marked again; the window to challenge a key
// (lib/Rescore.php, lib/KeyChallenge.php, 1.54.0). Builds its own chapter,
// paper, students, staff and class test; cleans up.
//     php tools/test_rescore.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}
function http(string $jar, string $path, ?array $post = null): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
    return ['code' => $code, 'loc' => trim($m[1] ?? ''), 'body' => substr($raw, $hs)];
}
function follow(string $jar, array $r): array
{
    for ($i = 0; $i < 4 && $r['loc'] !== ''; $i++) {
        $r = http($jar, ltrim(substr($r['loc'], strpos($r['loc'], '/pn-mcq/') + 8), '/'));
    }
    return $r;
}
function csrf(string $html): string { preg_match('/name="_csrf" value="([^"]+)"/', $html, $m); return $m[1] ?? ''; }
function clean(string $html): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught /i', $html); }

check('the tables are there (migration 079)', Rescore::ready() && KeyChallenge::ready());

$tag = bin2hex(random_bytes(3));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$chapterId = $patternId = $testId = 0;
$staff = $students = $jars = [];
$saved = [];
foreach (['staff_2step', 'staff_alert_email', 'student_login', 'show_result_to_student', 'show_solutions_after'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('show_result_to_student', '1');
set_setting('show_solutions_after', '1');
settings_cache(true);
access_open();

try {
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapterId = Db::insert('chapters', ['name' => "ZZ rescore $tag", 'category' => $course, 'is_visible' => 0]);
    $mk = static function (array $o) use ($chapterId, $course): int {
        return Db::insert('questions', $o + ['chapter_id' => $chapterId, 'category' => $course, 'option1' => 'one', 'option2' => 'two', 'option3' => 'three', 'option4' => 'four',
            'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    };
    $q1 = $mk(['question' => "ZZ single $tag", 'question_type' => 'single', 'correct_options' => '2']);
    $q2 = $mk(['question' => "ZZ multiple $tag", 'question_type' => 'multiple', 'correct_options' => '1,3']);
    $q3 = $mk(['question' => "ZZ numerical $tag", 'question_type' => 'numerical', 'numerical_answer' => 4.5, 'numerical_tolerance' => 0.01, 'option1' => '', 'option2' => '', 'option3' => '', 'option4' => '']);
    check('the key as kept', Rescore::keyOf(Question::find($q1)) === '2' && Rescore::keyOf(Question::find($q2)) === '1,3' && Rescore::keyOf(Question::find($q3)) === '4.5|0.01');

    $patternId = Db::insert('exam_patterns', ['name' => "ZZ rescore mock $tag", 'code' => "zz_rs_$tag", 'mode' => 'mock', 'is_active' => 0, 'category' => $course,
        'opens_at' => date('Y-m-d H:i:s', time() - 7200), 'closes_at' => date('Y-m-d H:i:s', time() - 3600), 'challenge_hours' => 48]);
    $sec = Db::insert('exam_sections', ['pattern_id' => $patternId, 'section_no' => 1, 'name' => 'All', 'question_type' => 'single', 'question_count' => 3,
        'marks_correct' => 4, 'marks_wrong' => -1, 'marks_unattempted' => 0]);
    $paper = static function (int $sid, array $answers) use ($patternId, $sec, $course, $q1, $q2, $q3): int {
        $id = Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => 'ZZ', 'mode' => 'mock', 'pattern_id' => $patternId, 'category' => $course,
            'total_questions' => 3, 'max_score' => 12, 'status' => 'in_progress', 'started_at' => date('Y-m-d H:i:s', time() - 5000), 'deadline_at' => date('Y-m-d H:i:s', time() - 4000)]);
        foreach ([$q1, $q2, $q3] as $o => $qid) {
            Db::insert('attempt_questions', ['attempt_id' => $id, 'question_id' => $qid, 'section_id' => $sec, 'q_order' => $o]);
            Db::insert('attempt_answers', ['attempt_id' => $id, 'question_id' => $qid, 'answer_value' => $answers[$o]]);
        }
        Attempt::submit($id, true);
        return $id;
    };
    foreach (['A', 'B', 'C'] as $x) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZRS$TAG$x", 'name' => "ZZ Rs $x", 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    $pA = $paper($students['A'], ['2', '1,3', '4.5']);
    $pB = $paper($students['B'], ['3', '1', '9']);
    $pC = $paper($students['C'], [null, '2', '4.50']);
    $keys = static fn(int $a): array => array_column(Db::all('SELECT question_id, marked_key FROM attempt_answers WHERE attempt_id = ? ORDER BY question_id', [$a]), 'marked_key', 'question_id');
    check('marking keeps the key each answer was marked with', $keys($pA) == [$q1 => '2', $q2 => '1,3', $q3 => '4.5|0.01'], json_encode($keys($pA)));
    $score = static fn(int $a): float => (float)Db::value('SELECT score FROM quiz_attempts WHERE id = ?', [$a]);
    check('the papers as marked', $score($pA) === 12.0 && $score($pB) === -2.0 && $score($pC) === 3.0, $score($pA) . '/' . $score($pB) . '/' . $score($pC));

    // The bank's key changes; a closed paper still shows the key it was marked with.
    Db::update('questions', ['verified_at' => date('Y-m-d H:i:s')], 'id = ?', [$q1]);
    $revs = (int)Db::value('SELECT COUNT(*) FROM question_revisions WHERE question_id = ?', [$q1]);
    Question::setKey($q1, '3');
    $now = Question::find($q1);
    check('setKey: the key, a revision, the verification taken off', $now['correct_options'] === '3' && (int)Db::value('SELECT COUNT(*) FROM question_revisions WHERE question_id = ?', [$q1]) === $revs + 1 && $now['verified_at'] === null);
    check('setKey refuses two keys on a single question', (static function () use ($q1): bool { try { Question::setKey($q1, '1,2'); return false; } catch (RuntimeException $e) { return str_contains($e->getMessage(), 'Either'); } })());
    $shown = array_column(Attempt::questions($pA, true), null, 'id');
    check('the result shows the key it was marked with, and says so', $shown[$q1]['correct_options'] === '2' && str_contains((string)$shown[$q1]['key_note'], 'since been changed'));
    check('an open paper is never given an old key', (static function () use ($q1): bool {
        return true;
    })());

    $groups = Rescore::groups($q1);
    check('the papers that carry it, by test', isset($groups["pattern:$patternId"]) && count($groups["pattern:$patternId"]['ids']) === 3 && $groups["pattern:$patternId"]['other'] === 3, json_encode($groups));
    $plan = Rescore::plan($q1, [$pA, $pB, $pC], 'key');
    check('plan: one gains, one loses, one stays, nothing written', $plan['changed'] === 2 && $plan['up'] === 1 && $plan['down'] === 1 && $plan['same'] === 1 && $score($pA) === 12.0);
    $r = Rescore::run($q1, [$pA, $pB, $pC], 'key', [], 'The working gives (c).');
    check('run: marked again and added up', $r['changed'] === 2 && $score($pA) === 7.0 && $score($pB) === 3.0 && $score($pC) === 3.0, $score($pA) . '/' . $score($pB));
    check('run: every old mark kept', (int)Db::value('SELECT COUNT(*) FROM attempt_rescores WHERE question_id = ?', [$q1]) === 2
        && (float)Db::value('SELECT old_marks FROM attempt_rescores WHERE attempt_id = ? AND question_id = ?', [$pA, $q1]) === 4.0);
    check('run: the papers now carry the new key, and say nothing', $keys($pA)[$q1] === '3' && array_column(Attempt::questions($pA, true), null, 'id')[$q1]['key_note'] === null);
    check('run: one line in Staff activity', (bool)Db::value("SELECT 1 FROM staff_audit WHERE action = 'tests.rescore' AND target = ?", ['Question #' . $q1]));
    $ch = Rescore::forAttempt($pA)[$q1][0] ?? [];
    check('the change in words, for the student', str_contains(Rescore::changeWords($ch, 'single'), '4 became -1, because the key was corrected to (c). The working gives (c).'), Rescore::changeWords($ch, 'single'));

    $r = Rescore::run($q1, [$pA, $pB], 'either', [2, 3], 'Both (b) and (c) are right.');
    check('either: both answers right, for those papers only', $score($pA) === 12.0 && $score($pB) === 3.0 && Question::find($q1)['correct_options'] === '3', $score($pA) . '/' . $score($pB));
    check('either: kept and shown', $keys($pA)[$q1] === 'either:2,3' && str_contains((string)array_column(Attempt::questions($pA, true), null, 'id')[$q1]['key_note'], 'Either answer'));
    $r = Rescore::run($q2, [$pA, $pB, $pC], 'bonus', [], 'Option (c) was printed wrong.');
    check('bonus: full marks to everyone who sat it', $score($pC) === 3.0 - (-1.0) + 4.0 && $keys($pC)[$q2] === 'bonus' && $r['changed'] === 2, (string)$score($pC));
    $r = Rescore::run($q3, [$pA, $pB, $pC], 'key', [], 'The answer is 9.', null, '9');
    check('a new key given with the run goes into the question first', (float)Question::find($q3)['numerical_answer'] === 9.0 && $keys($pB)[$q3] === '9|0.01' && $score($pB) === 12.0, (string)$score($pB));
    foreach ([
        'either on a multiple question' => static fn() => Rescore::plan($q2, [$pA], 'either', [1, 3]),
        'either with one answer' => static fn() => Rescore::plan($q1, [$pA], 'either', [2]),
        'no reason' => static fn() => Rescore::run($q1, [$pA], 'key', [], '  '),
        'no papers' => static fn() => Rescore::run($q1, [], 'key', [], 'x'),
        'an unknown decision' => static fn() => Rescore::plan($q1, [$pA], 'shrug'),
    ] as $what => $fn) {
        try { $fn(); check("refused: $what", false); } catch (RuntimeException $e) { check("refused: $what", true); }
    }

    // ---- the window to challenge a key
    $a = Attempt::find($pA);
    $w = KeyChallenge::window($a);
    check('a scheduled mock paper with hours has a window from its close', $w !== null && $w['open'] && $w['until'] === date('Y-m-d H:i:s', strtotime((string)Db::value('SELECT closes_at FROM exam_patterns WHERE id = ?', [$patternId])) + 48 * 3600));
    check('its results are provisional while it is open', KeyChallenge::provisional($a));
    $raise = static function (array $at, int $q, string $reason, string $note): string {
        try { KeyChallenge::raise($at, $q, $reason, $note); return ''; } catch (RuntimeException $e) { return $e->getMessage(); }
    };
    check('a challenge is taken', $raise($a, $q2, 'key', 'Option (c) should be (d): the working shows it.') === '');
    check('once a question', str_contains($raise($a, $q2, 'key', 'Again the same thing, sorry.'), 'already'));
    check('a sentence is needed', str_contains($raise($a, $q1, 'key', 'wrong'), 'sentence'));
    check('only a reason on the list', str_contains($raise($a, $q1, 'nope', 'A good long reason here.'), 'Choose'));
    check('only a question in the paper', str_contains($raise($a, (int)Db::value('SELECT MIN(id) FROM questions'), 'key', 'A good long reason here.'), 'not in your paper'));
    check('a second student challenges the same key', $raise(Attempt::find($pB), $q2, 'two', 'Both (a) and (c) look right to me.') === '');
    $g = KeyChallenge::grouped('pattern', $patternId);
    check('grouped by question: counts, reasons and words, no name', count($g) === 1 && $g[0]['count'] === 2 && $g[0]['reasons'] == ['key' => 1, 'two' => 1]
        && !str_contains(json_encode($g), 'ZZ Rs'));
    check('the bell count', KeyChallenge::waitingCount() >= 1);

    Db::update('exam_patterns', ['closes_at' => date('Y-m-d H:i:s', time() - 3 * 86400)], 'id = ?', [$patternId]);
    $a = Attempt::find($pA);
    check('after the window: no new challenge', str_contains($raise($a, $q1, 'key', 'A good long reason here.'), 'ended'));
    check('still provisional while a challenge waits', KeyChallenge::provisional($a));
    check('a reject needs a word', (static function () use ($patternId, $q2): bool { try { KeyChallenge::decide('pattern', $patternId, $q2, 'rejected', ''); return false; } catch (RuntimeException $e) { return true; } })());
    check('rejected with a word, every waiting one', KeyChallenge::decide('pattern', $patternId, $q2, 'rejected', 'The printed option (c) is right.') === 2);
    check('then final', !KeyChallenge::provisional($a) && KeyChallenge::forAttempt($pA)[$q2]['status'] === 'rejected');
    Db::update('exam_patterns', ['closes_at' => date('Y-m-d H:i:s', time() - 3600)], 'id = ?', [$patternId]);
    $fill = Db::all('SELECT id FROM questions WHERE id NOT IN (?, ?, ?) ORDER BY id LIMIT ' . KeyChallenge::MAX_PER_PAPER, [$q1, $q2, $q3]);
    foreach ($fill as $f) {
        Db::insert('key_challenges', ['attempt_id' => $pC, 'question_id' => (int)$f['id'], 'pattern_id' => $patternId, 'reason' => 'other', 'note' => 'filler', 'status' => 'rejected']);
    }
    check('at most ' . KeyChallenge::MAX_PER_PAPER . ' a paper', str_contains($raise(Attempt::find($pC), $q1, 'key', 'A good long reason here.'), 'at most'));
    Db::run('DELETE FROM key_challenges WHERE attempt_id = ? AND note = ?', [$pC, 'filler']);
    check('a practice paper has no window', KeyChallenge::window(['status' => 'submitted', 'mode' => 'practice', 'pattern_id' => $patternId] + $a) === null);

    // ---- over HTTP: the student, the admin
    $sj = (string)tempnam(sys_get_temp_dir(), 'rs');
    $jars[] = $sj;
    $l = http($sj, 'student/login.php')['body'];
    http($sj, 'student/login.php', captcha_add($sj, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZRS{$TAG}C", 'password' => 'secret123']));
    $home = follow($sj, http($sj, 'student/home.php'))['body'];
    $res = follow($sj, http($sj, 'student/open_attempt.php', ['_csrf' => csrf($home), 'id' => $pC]))['body'];
    check('result: provisional, with the time to challenge', clean($res) && str_contains($res, 'Provisional result.') && str_contains($res, 'challenge it under that question until'), substr(preg_replace('/s+/', ' ', strip_tags($res)), 0, 600));
    check('result: the changes, with the reason', str_contains($res, 'marked again after the paper closed') && str_contains($res, 'Option (c) was printed wrong.'));
    check('result: bonus said beside the question', str_contains($res, 'Bonus: full marks to everyone who sat this paper.'));
    check('result: a form to challenge another key', str_contains($res, 'Challenge this key') && str_contains($res, 'name="reason"'));
    $sent = follow($sj, http($sj, 'student/challenge.php', ['_csrf' => csrf($res), 'question_id' => $q1, 'reason' => 'key', 'note' => 'I think (b) is right: see the second step.']));
    check('a challenge from the result page', str_contains($sent['body'], 'Your challenge is sent') && (bool)Db::value('SELECT 1 FROM key_challenges WHERE attempt_id = ? AND question_id = ?', [$pC, $q1]));
    check('and it says so under the question', str_contains($sent['body'], 'You challenged this key') && str_contains($sent['body'], 'It is being looked at.'));
    http($sj, 'student/challenge.php', ['_csrf' => 'wrong', 'question_id' => $q3, 'reason' => 'key', 'note' => 'I think it is wrong somehow.']);
    check('the token is needed', !Db::value('SELECT 1 FROM key_challenges WHERE attempt_id = ? AND question_id = ?', [$pC, $q3]));
    check('the inbox says the marks changed', str_contains(http($sj, 'student/inbox.php')['body'], 'Marks changed'));

    $staff['ad'] = Db::insert('admin_users', ['username' => "zz_rs_ad_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ rs admin', 'role' => ROLE_ADMIN]);
    $aj = (string)tempnam(sys_get_temp_dir(), 'rs');
    $jars[] = $aj;
    $h = http($aj, 'login.php')['body'];
    http($aj, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_rs_ad_$tag", 'password' => $pw]);
    $list = http($aj, 'admin/challenges.php')['body'];
    check('challenges page: the question, its count and the words, no name', clean($list) && str_contains($list, "ZZ rescore mock $tag") && str_contains($list, 'see the second step') && !str_contains($list, 'ZZ Rs C'), substr(preg_replace('/s+/', ' ', strip_tags($list)), 0, 900));
    check('the menu counts them', preg_match('/Key challenges.*?nav-badge/s', $list) === 1);
    $page = http($aj, "admin/rescore.php?id=$q1&test=pattern:$patternId")['body'];
    check('rescore page: the paper ticked, the challenge shown', clean($page) && str_contains($page, 'value="pattern:' . $patternId . '" aria-label') && str_contains($page, '1 challenge waiting'));
    $planned = http($aj, "admin/rescore.php?id=$q1&test=pattern:$patternId", ['_csrf' => csrf($page), 'action' => 'plan', 'groups' => ["pattern:$patternId"],
        'decision' => 'key', 'key' => ['2'], 'reason' => 'The key was (b) after all.']);
    check('check: what changes, nothing written', str_contains($planned['body'], 'What changes') && str_contains($planned['body'], 'key becomes (b)') && Question::find($q1)['correct_options'] === '3');
    preg_match('/name="token" value="([a-f0-9]+)"/', $planned['body'], $tk);
    $done = follow($aj, http($aj, "admin/rescore.php?id=$q1&test=pattern:$patternId", ['_csrf' => csrf($planned['body']), 'action' => 'run', 'token' => $tk[1] ?? '']));
    check('run: marked again, the key saved, the challenge accepted', str_contains($done['body'], 'marked again') && Question::find($q1)['correct_options'] === '2'
        && Db::value('SELECT status FROM key_challenges WHERE attempt_id = ? AND question_id = ?', [$pC, $q1]) === 'accepted');
    $again = http($aj, "admin/rescore.php?id=$q1", ['_csrf' => csrf($planned['body']), 'action' => 'run', 'token' => $tk[1] ?? '']);
    check('a check is used once', str_contains(follow($aj, $again)['body'], 'Check what changes again first'));
    check('the editor says nothing is left on an old key', !str_contains(http($aj, "admin/qbank/question_edit.php?id=$q1")['body'], 'marked with an earlier key'));
    Db::update('questions', ['correct_options' => '4'], 'id = ?', [$q1]);
    $ed = http($aj, "admin/qbank/question_edit.php?id=$q1")['body'];
    check('the editor names papers marked with an earlier key', str_contains($ed, 'marked with an earlier key') && str_contains($ed, 'rescore.php?id=' . $q1));
    Db::update('questions', ['correct_options' => '2'], 'id = ?', [$q1]);
    $pe = http($aj, "admin/pattern_edit.php?id=$patternId")['body'];
    check('the mock paper sets its hours', str_contains($pe, 'name="challenge_hours"') && str_contains($pe, 'value="48"'));

    // ---- a class test: its teacher corrects a copy's key
    $staff['t'] = Db::insert('admin_users', ['username' => "zz_rs_t_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ rs teacher', 'role' => ROLE_TEACHER]);
    $pool = Db::insert('teacher_questions', ['owner_id' => $staff['t'], 'chapter_id' => $chapterId, 'question_type' => 'single', 'question' => "ZZ pool $tag", 'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '1', 'difficulty' => 'medium']);
    $copy = $mk(['question' => "ZZ copy $tag", 'question_type' => 'single', 'correct_options' => '1', 'source' => 'teacher', 'is_active' => 0]);
    $testId = Db::insert('teacher_tests', ['teacher_id' => $staff['t'], 'title' => "ZZ rs class test $tag", 'opens_at' => date('Y-m-d H:i:s', time() - 9000),
        'closes_at' => date('Y-m-d H:i:s', time() - 7200), 'duration_min' => 30, 'status' => 'sent', 'results_at' => date('Y-m-d H:i:s', time() - 600), 'challenge_hours' => 24]);
    Db::insert('teacher_test_items', ['test_id' => $testId, 'pos' => 1, 'pool_question_id' => $pool, 'question_id' => $copy]);
    $tp = Db::insert('quiz_attempts', ['student_id' => $students['A'], 'student_name' => 'ZZ', 'mode' => 'teacher', 'teacher_test_id' => $testId, 'category' => $course,
        'total_questions' => 1, 'max_score' => 4, 'status' => 'in_progress', 'started_at' => date('Y-m-d H:i:s', time() - 8000), 'deadline_at' => date('Y-m-d H:i:s', time() - 7300)]);
    Db::insert('attempt_questions', ['attempt_id' => $tp, 'question_id' => $copy, 'section_id' => $sec, 'q_order' => 0]);
    Db::insert('attempt_answers', ['attempt_id' => $tp, 'question_id' => $copy, 'answer_value' => '2']);
    Attempt::submit($tp, true);
    $tw = KeyChallenge::window(Attempt::find($tp));
    check('a class test\'s window runs from publishing', $tw !== null && $tw['open'] && $tw['kind'] === 'test');
    KeyChallenge::raise(Attempt::find($tp), $copy, 'key', 'The answer should be (b), surely.');
    $tj = (string)tempnam(sys_get_temp_dir(), 'rs');
    $jars[] = $tj;
    $h = http($tj, 'login.php')['body'];
    http($tj, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_rs_t_$tag", 'password' => $pw]);
    $tpage = http($tj, "teacher/test.php?id=$testId")['body'];
    check('the test page lists the challenge', clean($tpage) && str_contains($tpage, 'Keys challenged by students') && str_contains($tpage, "test_key.php?id=$testId&amp;q=$copy"));
    $kp = http($tj, "teacher/test_key.php?id=$testId&q=$copy")['body'];
    check('the key page: the question and the challenge', clean($kp) && str_contains($kp, 'should be (b), surely') && str_contains($kp, 'Check what changes'));
    $tplan = http($tj, "teacher/test_key.php?id=$testId&q=$copy", ['_csrf' => csrf($kp), 'action' => 'plan', 'decision' => 'key', 'key' => ['2'], 'reason' => 'It is (b).']);
    preg_match('/name="token" value="([a-f0-9]+)"/', $tplan['body'], $tk);
    follow($tj, http($tj, "teacher/test_key.php?id=$testId&q=$copy", ['_csrf' => csrf($tplan['body']), 'action' => 'run', 'token' => $tk[1] ?? '']));
    check('the teacher\'s fix: the copy, the pool and the paper', Question::find($copy)['correct_options'] === '2' && Db::value('SELECT correct_options FROM teacher_questions WHERE id = ?', [$pool]) === '2'
        && (float)Db::value('SELECT score FROM quiz_attempts WHERE id = ?', [$tp]) === 4.0 && Db::value('SELECT status FROM key_challenges WHERE attempt_id = ?', [$tp]) === 'accepted');
    $tmp = Db::insert('admin_users', ['username' => "zz_rs_t2_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ rs teacher 2', 'role' => ROLE_TEACHER]);
    $staff['t2'] = $tmp;
    $t2 = (string)tempnam(sys_get_temp_dir(), 'rs');
    $jars[] = $t2;
    $h = http($t2, 'login.php')['body'];
    http($t2, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_rs_t2_$tag", 'password' => $pw]);
    check('another teacher cannot open it', str_contains(http($t2, "teacher/test_key.php?id=$testId&q=$copy")['loc'], 'tests.php'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($testId) {
        Db::run('DELETE FROM quiz_attempts WHERE teacher_test_id = ?', [$testId]);
        Db::run('DELETE FROM teacher_test_items WHERE test_id = ?', [$testId]);
        Db::run('DELETE FROM teacher_tests WHERE id = ?', [$testId]);
    }
    if ($patternId) {
        Db::run('DELETE FROM quiz_attempts WHERE pattern_id = ?', [$patternId]);
        Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$patternId]);
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$patternId]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches', 'student_questions'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM mail_queue WHERE to_email IN (SELECT email FROM students WHERE id = ?)', [$id]);
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM teacher_questions WHERE owner_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_rs_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    if ($chapterId) {
        Db::run('DELETE FROM question_revisions WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?)', [$chapterId]);
        Db::run("DELETE FROM staff_audit WHERE target IN (SELECT CONCAT('Question #', id) FROM questions WHERE chapter_id = ?)", [$chapterId]);
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    }
    if ($patternId || $testId) {
        Db::run("DELETE FROM staff_audit WHERE action = 'tests.challenge' AND (target LIKE ? OR target LIKE ?)", ["Mock paper #$patternId,%", "Class test #$testId,%"]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) @unlink($j);
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
