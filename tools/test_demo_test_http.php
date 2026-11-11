<?php
// The staff demo test (qbank/demo_test.php) through HTTP: random questions
// from the list as filtered, the students' screen without the key, marking
// on hand-in, and nothing written to the database.
//     php tools/test_demo_test_http.php
require __DIR__ . '/../config/config.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public int $status = 0;
    public string $location = '';
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HEADER => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $raw = (string)curl_exec($c);
        $this->status = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
        curl_close($c);
        preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
        $this->location = trim($m[1] ?? '');
        return substr($raw, $hs);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }
/** The QUIZ_DATA sections the page sends. */
function payload(string $html): array
{
    preg_match('/sections: (\[.*?\]),\n\s*answers:/s', $html, $m);
    return json_decode($m[1] ?? '[]', true) ?: [];
}
$counts = static fn() => Db::value('SELECT CONCAT((SELECT COUNT(*) FROM quiz_attempts), "/", (SELECT COUNT(*) FROM attempt_questions), "/", (SELECT COUNT(*) FROM attempt_answers))');

$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$ch = Db::insert('chapters', ['name' => 'ZZ demo test', 'category' => $cat, 'is_visible' => 0]);
$pw = 'Demo#' . bin2hex(random_bytes(3));
$uid = Db::insert('admin_users', ['username' => 'zz_demo', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ Demo', 'role' => 'editor']);
try {
    $aiIds = [];
    for ($i = 1; $i <= 30; $i++) {
        $id = Question::save(['question_type' => 'single', 'question' => "ZZ demo question $i, about speed $i m/s.", 'option1' => "A$i", 'option2' => "B$i",
            'option3' => "C$i", 'option4' => "D$i", 'correct_options' => (string)(($i % 4) + 1), 'solution' => "Solution $i.", 'category' => $cat,
            'chapter_id' => $ch, 'difficulty' => 'easy', 'is_active' => $i % 3 ? 1 : 0, 'source' => $i <= 10 ? 'ai' : 'manual']);
        if ($i <= 10) $aiIds[] = $id;
    }
    $num = Question::save(['question_type' => 'numerical', 'question' => 'ZZ demo numerical.', 'numerical_answer' => '7', 'numerical_tolerance' => '0',
        'solution' => 'Seven.', 'category' => $cat, 'chapter_id' => $ch, 'difficulty' => 'easy', 'is_active' => 1, 'source' => 'ai']);
    $aiIds[] = $num;
    $before = $counts();

    $b = new Browser();
    $h = $b->get('login.php');
    $b->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_demo', 'password' => $pw]);

    $html = $b->get('qbank/questions.php?chapter_id=' . $ch);
    check('Questions page has the demo button with its filters', str_contains($html, 'action="demo_test.php"') && str_contains($html, 'Try a demo test')
        && str_contains($html, 'name="filters" value="chapter_id=' . $ch . '"') && clean($html));
    preg_match_all('/level-card level-(\w+)[^>]*>\s*<div class="stat-val">([\d,]+)</', $html, $lv, PREG_SET_ORDER);
    $lv = array_column($lv, 2, 1);
    check('chapter chosen: counts by level and the total', ($lv['easy'] ?? '') === '31' && ($lv['medium'] ?? '') === '0' && ($lv['hard'] ?? '') === '0'
        && ($lv['total'] ?? '') === '31', json_encode($lv));
    $csrf = Browser::csrf($html);

    $b->post('qbank/demo_test.php', ['_csrf' => 'wrong', 'list' => '', 'filters' => 'chapter_id=' . $ch]);
    $b->get('qbank/demo_test.php');
    check('a wrong CSRF token starts nothing', $b->status === 302 && str_contains($b->location, 'questions.php'), $b->status . ' ' . $b->location);

    $b->post('qbank/demo_test.php', ['_csrf' => $csrf, 'list' => '', 'filters' => 'chapter_id=' . $ch]);
    check('start goes to the test', $b->status === 302 && str_ends_with($b->location, 'demo_test.php'), $b->location);
    $html = $b->get('qbank/demo_test.php');
    $secs = payload($html);
    $qs = $secs[0]['questions'] ?? [];
    check('the students\' screen, in demo mode, with 25 questions', $b->status === 200 && str_contains($html, 'class="quiz-layout"') && str_contains($html, 'demo: true,')
        && count($qs) === 25 && str_contains($html, 'Nothing is saved') && clean($html), (string)count($qs));
    check('all from the filtered chapter, none twice', count(array_unique(array_column($qs, 'id'))) === 25
        && (int)Db::value('SELECT COUNT(*) FROM questions WHERE chapter_id = ? AND id IN (' . implode(',', array_map('intval', array_column($qs, 'id'))) . ')', [$ch]) === 25);
    check('no answer key or solution in the page', !preg_match('/"(correct_options|numerical_answer|solution|solution_image)"/', $html) && !str_contains($html, 'Solution 1'));

    // Three right, two wrong, the rest blank. The paper may hold the
    // numerical one, which is answered by number and loses nothing when wrong.
    $items = [];
    $expected = 0;
    foreach ($qs as $k => $q) {
        $row = Db::one('SELECT correct_options, numerical_answer FROM questions WHERE id = ?', [$q['id']]);
        $isNum = $q['question_type'] === 'numerical';
        $right = $isNum ? '7' : (string)$row['correct_options'];
        $wrong = $isNum ? '3' : (string)(((int)$row['correct_options'] % 4) + 1);
        $a = $k < 3 ? $right : ($k < 5 ? $wrong : '');
        $expected += $k < 3 ? 4 : ($k < 5 && !$isNum ? -1 : 0);
        $items[] = ['q' => $q['id'], 'a' => $a, 'm' => 0, 'v' => 1, 's' => $k + 1, 't' => 5, 'c' => ''];
    }
    $singles = count(array_filter($qs, fn($q) => $q['question_type'] === 'single'));
    $items[] = ['q' => 999999999, 'a' => '1'];
    $b->post('qbank/demo_test.php', ['_csrf' => Browser::csrf($html), 'items' => json_encode($items), 'tab_switches' => 0]);
    check('hand-in goes to the result', $b->status === 302 && str_contains($b->location, 'demo_test.php?result=1'), $b->location);
    $html = $b->get('qbank/demo_test.php?result=1');
    check("marked on the server: 3 right, 2 wrong = $expected out of 100", str_contains($html, "Score $expected out of 100") && str_contains($html, '3 correct') && str_contains($html, '2 wrong') && clean($html));
    check('the result shows the key, the answer given and the solutions', str_contains($html, 'tag tag-ok">Key') && str_contains($html, '>Your answer<')
        && preg_match_all('/Solution \d+\./', $html) === $singles, (string)preg_match_all('/Solution \d+\./', $html));
    check('nothing was written to the database', $counts() === $before, $before . ' vs ' . $counts());
    $b->get('qbank/demo_test.php');
    check('after hand-in the paper is gone', $b->status === 302);

    // From the AI page: AI questions only.
    $html = $b->get('qbank/ai_questions.php?chapter_id=' . $ch);
    check('AI questions page has the button too', str_contains($html, 'Try a demo test') && str_contains($html, 'name="list" value="ai"') && clean($html));
    $b->post('qbank/demo_test.php', ['_csrf' => Browser::csrf($html), 'list' => 'ai', 'filters' => 'chapter_id=' . $ch]);
    $qs = payload($b->get('qbank/demo_test.php'))[0]['questions'] ?? [];
    check('from the AI page: only AI questions (all 11, fewer than 25)', count($qs) === 11 && !array_diff(array_column($qs, 'id'), $aiIds), (string)count($qs));
    check('a numerical question comes without its answer', (bool)array_filter($qs, fn($q) => $q['question_type'] === 'numerical'));

    $b->post('qbank/demo_test.php', ['_csrf' => Browser::csrf($html), 'list' => '', 'filters' => 'chapter_id=' . $ch . '&q=nothingmatchesthis']);
    check('no matching questions: back to the list with a reason', $b->status === 302 && str_contains($b->location, 'q=nothingmatchesthis'), $b->location);
    check('still nothing written to the database', $counts() === $before);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run('DELETE FROM question_revisions WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?)', [$ch]);
    Db::run('DELETE FROM questions WHERE chapter_id = ?', [$ch]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$ch]);
    Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
    Db::run("DELETE FROM login_attempts WHERE username = 'zz_demo'");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
