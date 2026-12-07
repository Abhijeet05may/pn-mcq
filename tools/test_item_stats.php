<?php
// What students' answers say about each question (lib/ItemStats.php, 1.53.0):
// the figures, the first-paper rule, the doubted key, the level, and the
// pages that show them. Builds its own chapter, papers and staff; cleans up.
//     php tools/test_item_stats.php
require __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/item_stats_view.php';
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
    return $r['loc'] === '' ? $r : http($jar, ltrim(substr($r['loc'], strpos($r['loc'], '/pn-mcq/') + 8), '/'));
}
function csrf(string $html): string { preg_match('/name="_csrf" value="([^"]+)"/', $html, $m); return $m[1] ?? ''; }
function clean(string $html): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught /i', $html); }

check('the table is there (migration 078)', ItemStats::ready());

$chapterId = $patternId = 0;
$staff = $students = [];
$jar = tempnam(sys_get_temp_dir(), 'is');
$savedAt = get_setting('item_stats_at');
try {
    $cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
    $chapterId = Db::insert('chapters', ['name' => 'ZZ item stats test', 'category' => $cat, 'is_visible' => 0]);
    $q = static function (array $o) use ($chapterId, $cat): int {
        $text = $o['question'];
        return Db::insert('questions', $o + ['chapter_id' => $chapterId, 'category' => $cat, 'option1' => 'one', 'option2' => 'two', 'option3' => 'three', 'option4' => 'four',
            'difficulty' => 'medium', 'fingerprint' => question_fingerprint($text), 'skeleton_fingerprint' => QuestionMatch::skeletonFingerprint($text), 'is_active' => 1]);
    };
    $single = $q(['question' => 'ZZ single: which is right?', 'question_type' => 'single', 'correct_options' => '2', 'difficulty' => 'easy']);
    $multi = $q(['question' => 'ZZ multiple: which are right?', 'question_type' => 'multiple', 'correct_options' => '1,3']);
    $num = $q(['question' => 'ZZ numerical: the value?', 'question_type' => 'numerical', 'numerical_answer' => 4.5, 'numerical_tolerance' => 0.01, 'option1' => '', 'option2' => '', 'option3' => '', 'option4' => '']);
    $few = $q(['question' => 'ZZ few sat this one', 'question_type' => 'single', 'correct_options' => '1', 'difficulty' => 'hard']);
    $patternId = Db::insert('exam_patterns', ['name' => 'ZZ item stats paper', 'code' => 'zz_is_' . bin2hex(random_bytes(3)), 'mode' => 'mock', 'is_active' => 0]);

    // Thirty papers, strongest first. The strongest eight pick (c) on the
    // single question; the middle pick the key; the weakest pick (a).
    $paper = static function (?int $studentId, float $pct, array $answers, string $at) use ($patternId, $cat): int {
        $id = Db::insert('quiz_attempts', ['student_id' => $studentId, 'student_name' => 'ZZ', 'mode' => 'mock', 'pattern_id' => $patternId, 'category' => $cat,
            'total_questions' => count($answers), 'max_score' => 100, 'score' => $pct * 100, 'status' => 'submitted',
            'started_at' => $at, 'deadline_at' => $at, 'submitted_at' => $at]);
        $o = 0;
        foreach ($answers as $qid => [$value, $result, $time]) {
            Db::insert('attempt_questions', ['attempt_id' => $id, 'question_id' => $qid, 'q_order' => $o++]);
            Db::insert('attempt_answers', ['attempt_id' => $id, 'question_id' => $qid, 'answer_value' => $value, 'result' => $result, 'time_spent_sec' => $time]);
        }
        return $id;
    };
    $ids = [];
    for ($i = 0; $i < 30; $i++) {
        $s = $i < 8 ? ['3', 'wrong', 40] : ($i < 20 ? ['2', 'correct', 60] : ($i < 26 ? ['1', 'wrong', 20] : [null, 'unattempted', 0]));
        $m = $i < 10 ? ['1,3', 'correct', 90] : ($i < 20 ? ['1', 'partial', 70] : ['2', 'wrong', 30]);
        $n = $i < 15 ? [$i % 2 ? '4.50' : '4.5', 'correct', 100] : ['9', 'wrong', 50];
        $ids[] = $paper(null, (30 - $i) / 30, [$single => $s, $multi => $m, $num => $n], date('Y-m-d H:i:s', time() - 3600 + $i));
    }
    for ($i = 0; $i < 5; $i++) {
        $paper(null, 0.5, [$few => ['2', 'wrong', 10]], date('Y-m-d H:i:s', time() - 3000));
    }
    // One account sits the single question twice: only the first counts.
    $stu = Db::insert('students', ['roll_no' => 'ZZIS' . random_int(1000, 9999), 'name' => 'ZZ item stats', 'password_hash' => 'x']);
    $students[] = $stu;
    $paper($stu, 0.1, [$single => ['4', 'wrong', 15]], date('Y-m-d H:i:s', time() - 7200));
    $paper($stu, 0.1, [$single => ['2', 'correct', 15]], date('Y-m-d H:i:s', time() - 60));
    // A paper still being sat counts for nothing.
    $open = Db::insert('quiz_attempts', ['student_name' => 'ZZ', 'mode' => 'mock', 'pattern_id' => $patternId, 'category' => $cat, 'total_questions' => 1,
        'max_score' => 100, 'status' => 'in_progress', 'started_at' => date('Y-m-d H:i:s'), 'deadline_at' => date('Y-m-d H:i:s', time() + 600)]);
    Db::insert('attempt_answers', ['attempt_id' => $open, 'question_id' => $single, 'answer_value' => '1', 'result' => 'unattempted']);

    $r = ItemStats::refresh();
    check('refresh reports what it did', $r['questions'] >= 4 && $r['doubts'] >= 1 && get_setting('item_stats_at') !== null, json_encode($r));
    $all = ItemStats::of([$single, $multi, $num, $few]);
    $s = $all[$single] ?? [];
    check('single: 31 sat (30 guests, the account once, not the open paper)', (int)($s['sitters'] ?? 0) === 31, json_encode($s));
    check('single: answered, right and wrong counted', (int)$s['answered'] === 27 && (int)$s['correct'] === 12 && (int)$s['wrong'] === 15);
    check('single: the account\'s first paper is the one counted', (int)$s['picks']['4'] === 1 && (int)$s['picks']['2'] === 12, json_encode($s['picks']));
    check('single: picks per option', $s['picks'] == ['1' => 6, '2' => 12, '3' => 8, '4' => 1]);
    check('single: the average time of those who answered', (int)$s['avg_time_sec'] === (int)round((8 * 40 + 12 * 60 + 6 * 20 + 15) / 27));
    check('single: the strongest picked (c) — key in doubt', (int)$s['key_doubt'] === 1 && $s['top_pick'] === '3' && (float)$s['top_share'] === 1.0);
    check('single: the doubt in words', ItemStats::doubtWords($s + ['question_type' => 'single']) === 'Most of the strongest students (100%) answered (c), not the key; 31 sat it.');
    check('single: the level the results suggest', $s['level_hint'] === 'medium', (string)$s['level_hint']);
    $m = $all[$multi] ?? [];
    check('multiple: right, part right, wrong', (int)$m['correct'] === 10 && (int)$m['partial'] === 10 && (int)$m['wrong'] === 10);
    check('multiple: each option chosen counted', $m['picks'] == ['1' => 20, '2' => 10, '3' => 10], json_encode($m['picks']));
    check('multiple: the strongest got it, no doubt; it tells strong from weak', (int)$m['key_doubt'] === 0 && (float)$m['discrimination'] === 1.0, json_encode($m));
    $n = $all[$num] ?? [];
    check('numerical: 4.50 and 4.5 are one answer', $n['picks'] == ['4.5' => 15, '9' => 15], json_encode($n['picks']));
    check('numerical: key agreed, no doubt', (int)$n['key_doubt'] === 0 && $n['top_pick'] === '4.5');
    $f = $all[$few] ?? [];
    check('fewer than the minimum: figures, but no level and no doubt', (int)$f['sitters'] === 5 && $f['level_hint'] === null && (int)$f['key_doubt'] === 0 && $f['discrimination'] === null);
    check('a one-line summary', ItemStats::line($s) === '39% right · 31 sat · ' . ItemStats::duration((int)$s['avg_time_sec']));

    check('"Has problem" lists the doubted key', in_array($single, Question::problemIds(), true) && !in_array($multi, Question::problemIds(), true));
    [$w, $p] = Question::listWhere(['chapter_id' => $chapterId, 'results' => 'doubt']);
    check('the list filters by a key in doubt', array_map('intval', array_column(Db::all("SELECT q.id FROM questions q LEFT JOIN chapters c ON q.chapter_id = c.id WHERE $w", $p), 'id')) === [$single]);
    [$w, $p] = Question::listWhere(['chapter_id' => $chapterId, 'results' => 'level']);
    check('and by a level the results disagree with', in_array($single, array_map('intval', array_column(Db::all("SELECT q.id FROM questions q LEFT JOIN chapters c ON q.chapter_id = c.id WHERE $w", $p), 'id')), true));
    $local = (new ReflectionMethod('AiFixer', 'localWithKatex'));
    $local->setAccessible(true);
    $issues = $local->invoke(null, Question::find($single));
    check('the AI checker gives a doubted key a full look', (bool)array_filter($issues, static fn($i) => $i['type'] === 'answer_suspect'));

    $box = item_stats_box(Question::find($single), $s);
    check('the box: every answer\'s bar, the key\'s marked', substr_count($box, 'istat-fill') === 4 && substr_count($box, 'istat-fill is-key') === 1 && str_contains($box, '(b) <span class="tag tag-ok">Key</span>'));
    check('the box says the doubt and the level', str_contains($box, 'answered (c), not the key') && str_contains($box, 'The results suggest <strong>medium</strong>'));
    check('the box with nobody', str_contains(item_stats_box(Question::find($few), null), 'Nobody has sat it yet'));

    // The key put right: the doubt goes with it.
    Db::update('questions', ['correct_options' => '3'], 'id = ?', [$single]);
    ItemStats::refresh();
    check('a key put right clears the doubt', (int)ItemStats::of([$single])[$single]['key_doubt'] === 0);
    Db::update('questions', ['correct_options' => '2'], 'id = ?', [$single]);
    ItemStats::refresh();

    $t = ItemStats::forAttempts(array_slice($ids, 0, 20));
    check('one test\'s figures from its own papers', (int)$t[$single]['sitters'] === 20 && (int)$t[$single]['correct'] === 12 && (int)$t[$multi]['correct'] === 10);
    check('nothing for no papers', ItemStats::forAttempts([]) === []);

    // Over HTTP: an editor and an admin.
    $pw = 'Zz#' . bin2hex(random_bytes(4));
    foreach (['editor', 'admin'] as $role) {
        $staff[$role] = Db::insert('admin_users', ['username' => "zz_is_$role", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ $role", 'role' => $role]);
    }
    $h = http($jar, 'login.php')['body'];
    http($jar, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_is_editor', 'password' => $pw]);
    $list = http($jar, "qbank/questions.php?chapter_id=$chapterId")['body'];
    check('the list: a line and the doubt under the level', clean($list) && str_contains($list, '39% right · 31 sat') && str_contains($list, 'Key in doubt') && str_contains($list, 'Plays medium'));
    check('the list: the preview carries the bars', str_contains($list, 'class="istat-bars"'));
    $only = http($jar, "qbank/questions.php?chapter_id=$chapterId&results=doubt")['body'];
    check('the filter on the page', substr_count($only, 'class="bulk-cb"') === 1 && str_contains($only, 'value="doubt" selected'));
    check('the demo test takes the filter', str_contains(http($jar, 'qbank/demo_test.php', ['_csrf' => csrf($list), 'list' => '', 'filters' => "chapter_id=$chapterId&results=doubt"])['loc'], 'demo_test.php'));
    $edit = http($jar, "qbank/question_edit.php?id=$single")['body'];
    check('the editor: results, open because of the doubt', clean($edit) && str_contains($edit, "Students' results: 39% right") && preg_match('/<details class="[^"]*istat-wrap[^"]*"[^>]* open>/', $edit) === 1);
    set_setting('item_stats_at', date('Y-m-d H:i:s'));
    $r = follow($jar, http($jar, 'qbank/item_stats_refresh.php', ['_csrf' => csrf($list), 'return' => "chapter_id=$chapterId&results=doubt&evil=1"]));
    check('a press within minutes is refused', str_contains($r['body'], 'less than ' . ItemStats::PRESS_GAP_MIN . ' minutes ago'));
    set_setting('item_stats_at', date('Y-m-d H:i:s', time() - 3600));
    $raw = http($jar, 'qbank/item_stats_refresh.php', ['_csrf' => csrf($list), 'return' => "chapter_id=$chapterId&results=doubt&evil=1"]);
    $r = follow($jar, $raw);
    check('a press works them out, back to the list as filtered', str_contains($r['body'], 'Students&#039; results worked out for') && str_contains($raw['loc'], "results=doubt") && !str_contains($raw['loc'], 'evil'), $raw['loc']);
    http($jar, 'qbank/item_stats_refresh.php', ['_csrf' => 'wrong']);
    check('the press needs the token', strtotime((string)get_setting('item_stats_at')) > time() - 60);

    $jar2 = tempnam(sys_get_temp_dir(), 'is');
    $h = http($jar2, 'login.php')['body'];
    http($jar2, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_is_admin', 'password' => $pw]);
    $pat = http($jar2, 'admin/patterns.php')['body'];
    check('patterns link a sat paper to its questions', clean($pat) && str_contains($pat, 'paper_analysis.php?pattern=' . $patternId));
    $an = http($jar2, "admin/paper_analysis.php?pattern=$patternId")['body'];
    check('the paper\'s questions, doubts first', clean($an) && str_contains($an, 'Keys in doubt') && strpos($an, 'ZZ single') < strpos($an, 'ZZ multiple') && str_contains($an, 'Key in doubt'));
    check('the paper counts each of its closed papers', preg_match('#<div class="stat-val">37</div><div class="stat-label">Papers closed#', $an) === 1);
    $paperOrder = http($jar2, "admin/paper_analysis.php?pattern=$patternId&order=paper")['body'];
    check('in paper order too', clean($paperOrder) && str_contains($paperOrder, 'aria-current="page">Paper order'));
    check('an unknown paper goes back', str_contains(http($jar2, 'admin/paper_analysis.php?pattern=999999999')['loc'], 'patterns.php'));
    $ed = http($jar, "admin/paper_analysis.php?pattern=$patternId");
    check('an editor cannot open it', $ed['code'] === 403 || $ed['loc'] !== '');
    @unlink($jar2);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($patternId) {
        Db::run('DELETE FROM quiz_attempts WHERE pattern_id = ?', [$patternId]);
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$patternId]);
    }
    foreach ($students as $sid) {
        Db::run('DELETE FROM quiz_attempts WHERE student_id = ?', [$sid]);
        Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    }
    if ($chapterId) {
        Db::run('DELETE FROM question_revisions WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?)', [$chapterId]);
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    }
    foreach ($staff as $role => $id) {
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_is_$role"]);
    }
    $savedAt === null ? Db::run("DELETE FROM app_settings WHERE setting_key = 'item_stats_at'") : set_setting('item_stats_at', $savedAt);
    @unlink($jar);
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
