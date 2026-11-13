<?php
// "What went wrong?" (migration 029, Notebook::setMistakeType()): only on the
// student's own closed paper (or a locked answer of today's daily set), only
// for a wrong or part-right answer; shown on the result page, counted and
// filtered in the notebook.
//     php tools/test_mistake_types.php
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
        $raw = (string)curl_exec($c);
        curl_close($c);
        return $raw;
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }

$tag = strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5));
$sid = $other = 0; $made = [];
$keepShow = get_setting('show_result_to_student');
try {
    set_setting('show_result_to_student', '1');
    $sid = (int)Student::save(0, ['roll_no' => 'ZZM' . $tag, 'name' => 'ZZ Mistakes', 'is_active' => 1], 'secret1');
    $other = (int)Student::save(0, ['roll_no' => 'ZZN' . $tag, 'name' => 'ZZ Other', 'is_active' => 1], 'secret1');
    consent_ok($sid); consent_ok($other);
    $exam = Exams::offered()[0];
    $prac = Pattern::resolvePracticePattern($exam);
    $sec = Pattern::sections((int)$prac['id'])[0];
    $params = [];
    $in = ExamBank::sqlIn($exam, 'c.category', $params);
    $qs = array_map('intval', array_column(Db::all("SELECT q.id FROM questions q JOIN chapters c ON c.id = q.chapter_id WHERE q.is_active = 1 AND $in ORDER BY q.id LIMIT 4", $params), 'id'));
    $paper = static function (int $student, string $status, string $mode = 'practice') use ($prac, $exam, $sec, $qs, &$made): int {
        $id = (int)Db::insert('quiz_attempts', ['student_id' => $student, 'student_name' => 'ZZ', 'mode' => $mode, 'pattern_id' => (int)$prac['id'], 'category' => $exam,
            'status' => $status, 'total_questions' => 4, 'started_at' => date('Y-m-d H:i:s', time() - 7200), 'submitted_at' => $status === 'in_progress' ? null : date('Y-m-d H:i:s', time() - 3600)]);
        $made[] = $id;
        foreach ($qs as $i => $q) {
            Db::insert('attempt_questions', ['attempt_id' => $id, 'question_id' => $q, 'section_id' => (int)$sec['id'], 'q_order' => $i]);
            Db::insert('attempt_answers', ['attempt_id' => $id, 'question_id' => $q, 'answer_value' => '1', 'result' => $i === 0 ? 'correct' : 'wrong']);
        }
        return $id;
    };
    $a = $paper($sid, 'submitted');
    $open = $paper($sid, 'in_progress', 'mock');
    $daily = $paper($sid, 'in_progress', 'daily');
    $theirs = $paper($other, 'submitted');

    check('a wrong answer on one\'s own closed paper takes a type', Notebook::setMistakeType($sid, $a, $qs[1], 'careless') && Notebook::setMistakeType($sid, $a, $qs[2], 'careless') && Notebook::setMistakeType($sid, $a, $qs[3], 'concept'));
    check('a right answer does not', !Notebook::setMistakeType($sid, $a, $qs[0], 'careless'));
    check('an unknown type is refused', !Notebook::setMistakeType($sid, $a, $qs[1], 'luck'));
    check('another student\'s paper is refused', !Notebook::setMistakeType($sid, $theirs, $qs[1], 'careless') && Db::value('SELECT mistake_type FROM attempt_answers WHERE attempt_id = ? AND question_id = ?', [$theirs, $qs[1]]) === null);
    check('a paper still running is refused', !Notebook::setMistakeType($sid, $open, $qs[1], 'time'));
    check('a locked answer in today\'s daily set takes one', Notebook::setMistakeType($sid, $daily, $qs[1], 'time'));
    Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [$daily]);
    Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$daily]);
    Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [$open]);
    Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$open]);
    check('clearing works', Notebook::setMistakeType($sid, $a, $qs[3], null) && Notebook::setMistakeType($sid, $a, $qs[3], 'concept'));
    $items = Notebook::items($sid, 'mistakes');
    check('the notebook knows each mistake\'s type and paper', ($items[$qs[1]]['last_type'] ?? '') === 'careless' && (int)$items[$qs[1]]['last_attempt'] === $a);
    $counts = Notebook::typeCounts($items);
    check('and counts them', $counts['careless'] === 2 && $counts['concept'] === 1 && $counts['time'] === 0, json_encode($counts));

    $b = new Browser();
    $h = $b->get('student/login.php');
    $b->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => 'ZZM' . $tag, 'password' => 'secret1']);
    $h = $b->post('student/open_attempt.php', ['_csrf' => Browser::csrf($b->get('student/home.php')), 'id' => $a]);
    check('the result page asks what went wrong under each wrong answer only', substr_count($h, 'class="mt-box') === 3 && str_contains($h, 'mistake-type.js') && clean($h), (string)substr_count($h, 'class="mt-box'));
    check('the chosen type is shown chosen', (bool)preg_match('/data-q="' . $qs[3] . '".*?data-mt="concept" aria-pressed="true"/s', $h));
    $r = json_decode($b->post('student/mistake_type.php', ['_csrf' => Browser::csrf($h), 'attempt' => $a, 'q' => $qs[1], 'type' => 'calculation']), true);
    check('choosing one saves it and gives the advice', ($r['ok'] ?? false) && $r['type'] === 'calculation' && $r['tip'] === Notebook::MISTAKE_TYPES['calculation'][1]);
    $r = json_decode($b->post('student/mistake_type.php', ['_csrf' => Browser::csrf($h), 'attempt' => $theirs, 'q' => $qs[1], 'type' => 'calculation']), true);
    check('through the page, another student\'s paper is still refused', ($r['ok'] ?? true) === false);
    $h = $b->get('student/notebook.php');
    check('the notebook shows the types, the most common and its advice', str_contains($h, 'Your mistakes by type') && str_contains($h, 'Most of yours:') && clean($h));
    $h = $b->get('student/notebook.php?view=mistakes&type=concept');
    check('filtering by type lists only those', substr_count($h, 'class="s-card nb-q"') === 1 && str_contains($h, 'id="nq-' . $qs[3] . '"'), (string)substr_count($h, 'class="s-card nb-q"'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    set_setting('show_result_to_student', (string)$keepShow);
    foreach ($made as $id) { Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [$id]); Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]); }
    foreach ([$sid, $other] as $s) {
        if (!$s) continue;
        foreach (['student_sessions', 'student_logins', 'consents', 'student_questions'] as $t) Db::run("DELETE FROM $t WHERE student_id = ?", [$s]);
        Db::run('DELETE FROM students WHERE id = ?', [$s]);
    }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
