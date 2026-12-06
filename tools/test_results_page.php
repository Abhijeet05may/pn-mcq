<?php
// The student's Results page (student/results.php): the menu opens it, it
// lists only the student's own papers the result page would show (a class
// test waiting to be published is left out), filters by kind, finds by
// name, and shows no score while the institute hides results.
//     php tools/test_results_page.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        if ($f !== null) { $f = captcha_add($this->jar, $p, $f); }
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $r = (string)curl_exec($c);
        curl_close($c);
        return $r;
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
/** The list under the tabs, without the tiles and the trend. */
function listPart(string $h): string { $i = strpos($h, 'class="rs-tools"'); return $i === false ? $h : substr($h, $i); }
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }

$tag = strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5));
$ids = [];
$showWas = get_setting('show_result_to_student');
try {
    set_setting('show_result_to_student', '1');
    settings_cache(true);
    foreach (['a' => 'ZZRSA', 'b' => 'ZZRSB'] as $k => $roll) {
        $ids[$k] = Student::save(0, ['roll_no' => $roll . $tag, 'name' => "Zz results $k", 'is_active' => 1], 'secret12');
        Db::run("UPDATE students SET signup_source = 'staff' WHERE id = ?", [$ids[$k]]);
        consent_ok($ids[$k]);
    }
    $ch = Db::all('SELECT id, name FROM chapters ORDER BY id LIMIT 2');
    $mock = (int)Db::value("SELECT id FROM exam_patterns WHERE mode = 'mock' LIMIT 1");
    $paper = static function (int $sid, string $mode, array $extra) {
        return Db::insert('quiz_attempts', $extra + [
            'student_id' => $sid, 'student_name' => 'Zz', 'pattern_id' => 1, 'mode' => $mode, 'status' => 'submitted',
            'score' => 30, 'max_score' => 40, 'total_questions' => 10, 'correct_count' => 8, 'wrong_count' => 1, 'attempted_count' => 9,
            'started_at' => date('Y-m-d H:i:s', time() - 86400), 'submitted_at' => date('Y-m-d H:i:s', time() - 86000),
        ]);
    };
    $paper($ids['a'], 'practice', ['chapter_id' => $ch[0]['id'], 'score' => 37]);
    $paper($ids['a'], 'practice', ['chapter_id' => $ch[1]['id'], 'score' => -2, 'status' => 'expired', 'started_at' => date('Y-m-d H:i:s', time() - 40 * 86400)]);
    $paper($ids['a'], 'mock', ['pattern_id' => $mock, 'score' => 50, 'max_score' => 100]);
    $paper($ids['a'], 'teacher', ['result_hidden' => 1, 'score' => 39]);
    $paper($ids['b'], 'practice', ['chapter_id' => $ch[0]['id'], 'score' => 11]);

    $br = new Browser();
    $h = $br->get('student/login.php');
    $br->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => 'ZZRSA' . $tag, 'password' => 'secret12']);
    $home = $br->get('student/home.php');
    check('the menu\'s Results opens the page, and the dashboard links it', str_contains($home, 'student/results.php') && !str_contains($home, 'home.php#results') && str_contains($home, 'See all results'));

    $r = $br->get('student/results.php');
    check('the page opens clean, with the tiles and the trend', clean($r) && str_contains($r, 'Tests finished') && str_contains($r, 'Score trend') && str_contains($r, 'Average score'));
    check('it lists the student\'s own papers and their scores', substr_count($r, 'name="id"') === 3 && str_contains($r, '93%') && str_contains($r, '-5%') && str_contains($r, 'time ran out'));
    check('not another student\'s paper', !str_contains($r, '28%'));
    check('a class test waiting to be published is left out', !str_contains($r, 'Class tests') && !str_contains($r, '98%'));
    check('the papers are grouped by month', substr_count($r, 'class="rs-month"') === 2);
    check('the tabs name the kinds sat, with counts', str_contains($r, 'kind=practice') && str_contains($r, 'kind=mock') && !str_contains($r, 'kind=group'));

    $r = $br->get('student/results.php?kind=mock');
    $l = listPart($r);
    check('a tab shows only its kind', substr_count($l, 'name="id"') === 1 && str_contains($l, '50%') && !str_contains($l, '93%') && str_contains($r, 'Mock tests · last') === false);
    $r = $br->get('student/results.php?q=' . urlencode($ch[1]['name']));
    $l = listPart($r);
    check('the search finds a paper by its chapter', substr_count($l, 'name="id"') === 1 && str_contains($l, '-5%') && !str_contains($l, '50%'));
    $r = $br->get('student/results.php?q=' . urlencode('zz nothing ' . $tag));
    check('a search with no match says so', str_contains($r, 'No test found') && !str_contains($r, 'name="id"'));
    $r = $br->get('student/results.php?kind=nonsense&p=99');
    check('a strange kind or page falls back safely', clean($r) && substr_count($r, 'name="id"') === 3);

    set_setting('show_result_to_student', '0');
    settings_cache(true);
    $r = $br->get('student/results.php');
    check('while results are hidden, no score, tile or trend is shown', clean($r) && !str_contains($r, '93%') && !str_contains($r, 'Score trend') && !str_contains($r, 'Average score')
        && !str_contains($r, '/ 40 marks') && substr_count($r, 'name="id"') === 3);

    $g = new Browser();
    $g->get('student/results.php');
    check('a visitor not signed in has no results page', !str_contains($g->get('student/results.php'), 'Tests finished'));
} finally {
    set_setting('show_result_to_student', (string)$showWas);
    foreach ($ids as $id) {
        Db::run('DELETE FROM quiz_attempts WHERE student_id = ?', [$id]);
        foreach (['student_sessions', 'student_logins', 'consents', 'student_batches'] as $t) {
            Db::run("DELETE FROM $t WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
