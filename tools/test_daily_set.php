<?php
// The daily revision set (migration 029, lib/DailySet.php, student/daily.php):
// one set a day, built from earlier mistakes first; a question's key and
// solution reach the browser only after its answer is locked; a locked
// answer cannot be changed; the set is not a test and sends no result mail.
//     php tools/test_daily_set.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public string $location = '';
    public int $status = 0;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        if ($f !== null) { $f = captcha_add($this->jar, $p, $f); }
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HEADER => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $raw = (string)curl_exec($c);
        $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
        $this->status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
        $this->location = trim($m[1] ?? '');
        return substr($raw, $hs);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }
/** The answer that is right for a served question, and one that is wrong. */
function keys(array $q): array
{
    if ($q['question_type'] === 'numerical') {
        return [(string)(float)$q['numerical_answer'], (string)((float)$q['numerical_answer'] + 1000)];
    }
    $right = parse_options((string)$q['correct_options']);
    $all = array_keys(question_options($q)) ?: [1, 2, 3, 4];
    $wrong = array_values(array_diff($all, $right));
    return [implode(',', $right), (string)($wrong[0] ?? 1)];
}

$tag = strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5));
$sid = 0; $other = 0; $made = [];
$keepShow = get_setting('show_result_to_student');
try {
    set_setting('show_result_to_student', '1');
    $exam = Exams::offered()[0];
    $sid = (int)Student::save(0, ['roll_no' => 'ZZD' . $tag, 'name' => 'ZZ Daily', 'is_active' => 1], 'secret1');
    $other = (int)Student::save(0, ['roll_no' => 'ZZE' . $tag, 'name' => 'ZZ Daily Other', 'is_active' => 1], 'secret1');
    consent_ok($sid); consent_ok($other);
    $me = Student::find($sid) + ['name' => 'ZZ Daily'];

    // Yesterday's practice paper with three wrong answers.
    $prac = Pattern::resolvePracticePattern($exam);
    $sec = Pattern::sections((int)$prac['id'])[0];
    [$inSql, $params] = [null, []];
    $inSql = ExamBank::sqlIn($exam, 'c.category', $params);
    $qs = Db::all("SELECT q.id FROM questions q JOIN chapters c ON c.id = q.chapter_id WHERE q.is_active = 1 AND q.question_type = 'single' AND $inSql ORDER BY q.id LIMIT 3", $params);
    $old = (int)Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => 'ZZ Daily', 'mode' => 'practice', 'pattern_id' => (int)$prac['id'], 'category' => $exam,
        'status' => 'submitted', 'total_questions' => 3, 'started_at' => date('Y-m-d H:i:s', strtotime('-1 day')), 'submitted_at' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
    $made[] = $old;
    foreach ($qs as $i => $q) {
        Db::insert('attempt_questions', ['attempt_id' => $old, 'question_id' => (int)$q['id'], 'section_id' => (int)$sec['id'], 'q_order' => $i]);
        Db::insert('attempt_answers', ['attempt_id' => $old, 'question_id' => (int)$q['id'], 'answer_value' => '9', 'result' => 'wrong']);
    }
    $mistakeIds = array_map('intval', array_column($qs, 'id'));

    check('a student with an account may have a set; a guest may not', DailySet::available(['id' => $sid]) && !DailySet::available([]));
    check('yesterday\'s mistakes are brought back', array_column(DailySet::mistakes($sid), 'question_id') === $mistakeIds, json_encode(DailySet::mistakes($sid)));
    $used = Access::testsUsed(['id' => $sid]);
    $id = DailySet::start($me);
    $made[] = $id;
    $a = Attempt::find($id);
    $served = array_map('intval', array_column(Db::all('SELECT question_id FROM attempt_questions WHERE attempt_id = ? ORDER BY q_order', [$id]), 'question_id'));
    check('today\'s set has ten questions, the mistakes first', $a['mode'] === 'daily' && count($served) === Attempt::DAILY_SIZE && array_slice($served, 0, 3) === $mistakeIds, json_encode($served));
    check('asking again the same day gives the same set', DailySet::start($me) === $id);
    check('the set is not counted as a test', Access::testsUsed(['id' => $sid]) === $used);
    check('its title says what it is', str_starts_with(Attempt::title($a), 'Daily revision'));

    $b = new Browser();
    $h = $b->get('student/login.php');
    $b->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => 'ZZD' . $tag, 'password' => 'secret1']);
    $h = $b->get('student/daily.php');
    $full = Attempt::questions($id, true);
    $first = $full[0];
    $sol = trim((string)$first['solution']);
    check('the page shows the set and the menu item', str_contains($h, 'class="s-card dl-q"') && str_contains($h, 'Daily revision') && clean($h));
    check('no key or solution is on the page before an answer', str_contains($h, 'const REVEALS = {}')
        && ($sol === '' || !str_contains($h, e(mb_substr($sol, 0, 40)))));
    $csrf = Browser::csrf($h);

    $noToken = $b->post('student/daily_answer.php', ['attempt' => $id, 'q' => $first['id'], 'a' => '1']);
    // csrf_check() sends 419, which Apache turns into 500; either way it is refused.
    check('an answer without the form token is refused', $b->status >= 400 && str_contains($noToken, 'This form expired') && !Db::value('SELECT answer_value FROM attempt_answers WHERE attempt_id = ? AND question_id = ?', [$id, $first['id']]),
        $b->status . ' ' . substr($noToken, 0, 120));
    [$right, $wrong] = keys($first);
    $r = json_decode($b->post('student/daily_answer.php', ['_csrf' => $csrf, 'attempt' => $id, 'q' => $first['id'], 'a' => $wrong]), true);
    check('a wrong answer is marked wrong at once, with the key', ($r['ok'] ?? false) && $r['result'] === 'wrong' && ($first['question_type'] === 'numerical' ? $r['numerical'] !== null : $r['key'] === parse_options((string)$first['correct_options'])), json_encode($r));
    $r2 = json_decode($b->post('student/daily_answer.php', ['_csrf' => $csrf, 'attempt' => $id, 'q' => $first['id'], 'a' => $right]), true);
    check('a locked answer cannot be changed', ($r2['ok'] ?? false) && $r2['result'] === 'wrong' && $r2['answer'] === $r['answer']);
    $h = $b->get('student/home.php');
    check('the dashboard shows today\'s revision, not a test in progress', str_contains($h, 'Today\'s revision') && !str_contains($h, 'Test in progress') && clean($h));
    $b->post('student/open_attempt.php', ['_csrf' => $csrf, 'id' => $id]);
    check('reopening the set goes to its own page, not the test screen', str_contains($b->location, 'student/daily.php'), $b->location);
    $h = $b->get('student/daily.php');
    check('after a reload the answered one comes back with its result', str_contains($h, '"' . (int)$first['id'] . '":{') && !str_contains($h, 'const REVEALS = {}'));

    $o = new Browser();
    $h2 = $o->get('student/login.php');
    $o->post('student/login.php', ['_csrf' => Browser::csrf($h2), 'roll_no' => 'ZZE' . $tag, 'password' => 'secret1']);
    $h2 = $o->get('student/daily.php');
    $r3 = json_decode($o->post('student/daily_answer.php', ['_csrf' => Browser::csrf($h2), 'attempt' => $id, 'q' => $full[1]['id'], 'a' => keys($full[1])[0]]), true);
    check('another student cannot answer in this set', ($r3['ok'] ?? true) === false && str_contains((string)$r3['error'], 'not yours'));

    foreach (array_slice($full, 1) as $i => $q) {
        $r = json_decode($b->post('student/daily_answer.php', ['_csrf' => $csrf, 'attempt' => $id, 'q' => $q['id'], 'a' => keys($q)[0]]), true);
    }
    check('the last answer closes the set', ($r['done'] ?? false) === true && Attempt::find($id)['status'] === 'submitted');
    $a = Attempt::find($id);
    check('it is marked like any paper: nine right, one wrong', (int)$a['correct_count'] === 9 && (int)$a['wrong_count'] === 1, json_encode([$a['correct_count'], $a['wrong_count']]));
    check('no result email is queued for it', !Db::value("SELECT 1 FROM mail_queue WHERE kind = 'test_result' AND ref LIKE ?", ['%' . $id]));
    $h = $b->get('student/daily.php');
    check('the page now shows today\'s summary', str_contains($h, '9 of 10 right') && str_contains($h, 'Review with solutions') && clean($h));
    check('the week shows today as done', str_contains($h, 'class="ok today"') && DailySet::streak($sid) === 1);
    check('the mistake left from yesterday is still in the notebook', isset(Notebook::items($sid, 'mistakes')[$mistakeIds[0]]));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    set_setting('show_result_to_student', (string)$keepShow);
    foreach (array_merge($made, array_column(Db::all('SELECT id FROM quiz_attempts WHERE student_id IN (?, ?)', [$sid, $other]), 'id')) as $aid) {
        Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [(int)$aid]);
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [(int)$aid]);
    }
    foreach ([$sid, $other] as $s) {
        if (!$s) continue;
        Db::run('DELETE FROM mail_queue WHERE to_email IN (SELECT email FROM students WHERE id = ?)', [$s]);
        foreach (['student_sessions', 'student_logins', 'consents', 'student_questions'] as $t) Db::run("DELETE FROM $t WHERE student_id = ?", [$s]);
        Db::run('DELETE FROM students WHERE id = ?', [$s]);
    }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
