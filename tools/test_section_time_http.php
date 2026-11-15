<?php
// Time for each section over HTTP: a guest starts a paper timed by
// section; the test screen is told each section's clock; a save in the
// open section is kept and the reply names the section and its time; one
// in a section not yet open is not kept; "next section" refuses a section
// that is not the open one and a pattern that does not allow it, and moves
// on otherwise. Makes its own patterns and papers and removes them.
//
//     php tools/test_section_time_http.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
access_open();

const BASE = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
final class Browser
{
    public string $jar;
    public function __construct() { $this->jar = (string)tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f, bool $captcha = false): string { return $this->go($p, $f, $captcha); }
    private function go(string $p, ?array $f, bool $captcha = false): string
    {
        if ($f !== null && $captcha) { $f = captcha_add($this->jar, $p, $f); }
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        return (string)curl_exec($c);
    }
}
function csrfOf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function quizToken(string $h): string
{
    preg_match('/csrfToken: "([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function makePattern(string $cat, int $early): array
{
    $pid = Db::insert('exam_patterns', ['name' => 'ZZ Timed http', 'code' => 'zz_timed_http_' . bin2hex(random_bytes(3)), 'mode' => 'mock',
        'category' => $cat, 'duration_min' => 10, 'is_active' => 1, 'section_early_next' => $early]);
    $s = [];
    foreach ([1, 2] as $n) {
        $s[] = Db::insert('exam_sections', ['pattern_id' => $pid, 'section_no' => $n, 'name' => "ZZ Part $n", 'question_type' => 'single',
            'question_count' => 2, 'time_limit_min' => 5, 'marks_correct' => 4, 'marks_wrong' => -1, 'sort_order' => $n]);
    }
    return [$pid, $s];
}
function startPaper(int $pid, string $cat): array
{
    $b = new Browser();
    $h = $b->get('student/info.php');
    $b->post('student/info.php', ['_csrf' => csrfOf($h), 'name' => 'zz section time ' . substr(str_shuffle('abcdefghij'), 0, 5),
        'phone' => '9000000' . random_int(100, 999), 'email' => ''], true);
    $h = $b->get('student/instructions.php?mode=mock&pattern_id=' . $pid . '&category=' . urlencode($cat));
    $quiz = $b->post('student/start.php', ['_csrf' => csrfOf($h), 'mode' => 'mock', 'pattern_id' => $pid, 'category' => $cat]);
    $aid = (int)Db::value('SELECT id FROM quiz_attempts WHERE pattern_id = ? ORDER BY id DESC LIMIT 1', [$pid]);
    return [$b, $quiz, $aid, $h];
}

$guestVerifyBefore = get_setting('guest_verify');
set_setting('guest_verify', 'off');
$patterns = [];
try {
    $cat = (string)Db::value("SELECT c.category FROM chapters c JOIN questions q ON q.chapter_id = c.id AND q.question_type = 'single' AND q.is_active = 1 WHERE c.is_visible = 1 GROUP BY c.category ORDER BY COUNT(*) DESC LIMIT 1");
    [$pid, [$s1, $s2]] = makePattern($cat, 1);
    $patterns[] = $pid;
    [$b, $quiz, $aid, $instr] = startPaper($pid, $cat);
    check('the instructions say each section has its own time', str_contains($instr, 'Each section has its own time') && str_contains($instr, '2 Q · 5 min') && str_contains($instr, 'end a section early'));
    check('the test screen opens with each section\'s clock', $aid > 0 && str_contains($quiz, 'timing: {"current":' . $s1) && str_contains($quiz, '"state":"later"'));
    check('and no answer key', !str_contains($quiz, 'correct_options') && !str_contains($quiz, 'numerical_answer'));
    $tok = quizToken($quiz);
    $q1 = (int)Db::value('SELECT question_id FROM attempt_questions WHERE attempt_id = ? AND section_id = ? LIMIT 1', [$aid, $s1]);
    $q2 = (int)Db::value('SELECT question_id FROM attempt_questions WHERE attempt_id = ? AND section_id = ? LIMIT 1', [$aid, $s2]);

    $r = json_decode($b->post('student/save_answer.php', ['csrf_token' => $tok, 'attempt_id' => $aid,
        'items' => json_encode([['q' => $q1, 'a' => '2', 'm' => 0, 'v' => 1, 's' => 1, 't' => 3], ['q' => $q2, 'a' => '3', 'm' => 0, 'v' => 1, 's' => 2, 't' => 1]])]), true);
    check('a save is answered with the open section and its time', ($r['success'] ?? false) && ($r['section']['id'] ?? 0) === $s1 && ($r['section']['left'] ?? 0) > 280);
    check('the answer in the open section is kept', Db::value('SELECT answer_value FROM attempt_answers WHERE attempt_id = ? AND question_id = ?', [$aid, $q1]) === '2');
    check('the one in a section not yet open is not', Db::value('SELECT answer_value FROM attempt_answers WHERE attempt_id = ? AND question_id = ?', [$aid, $q2]) === null);

    $r = json_decode($b->post('student/next_section.php', ['csrf_token' => $tok, 'attempt_id' => $aid, 'section_id' => $s2]), true);
    check('"next section" for a section that is not the open one changes nothing', ($r['success'] ?? false) && ($r['moved'] ?? true) === false && ($r['section']['id'] ?? 0) === $s1);
    $r = json_decode($b->post('student/next_section.php', ['csrf_token' => 'wrong', 'attempt_id' => $aid, 'section_id' => $s1]), true);
    check('without the token it is refused', ($r['success'] ?? true) === false && ($r['code'] ?? '') === 'session');
    $r = json_decode($b->post('student/next_section.php', ['csrf_token' => $tok, 'attempt_id' => $aid, 'section_id' => $s1]), true);
    check('"next section" from the open one moves on', ($r['moved'] ?? false) === true && ($r['section']['id'] ?? 0) === $s2 && ($r['seconds_left'] ?? 999) <= 300);
    $r = json_decode($b->post('student/next_section.php', ['csrf_token' => $tok, 'attempt_id' => $aid, 'section_id' => $s1]), true);
    check('a second tap does not end the next section too', ($r['moved'] ?? true) === false && ($r['section']['id'] ?? 0) === $s2);

    [$pid2, [$t1]] = makePattern($cat, 0);
    $patterns[] = $pid2;
    [$b2, $quiz2, $aid2] = startPaper($pid2, $cat);
    $r = json_decode($b2->post('student/next_section.php', ['csrf_token' => quizToken($quiz2), 'attempt_id' => $aid2, 'section_id' => $t1]), true);
    check('where the pattern does not allow it, it is refused', ($r['success'] ?? true) === false && ($r['code'] ?? '') === 'refused');
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    set_setting('guest_verify', $guestVerifyBefore ?? 'off');
    foreach ($patterns as $p) {
        foreach (Db::all('SELECT id FROM quiz_attempts WHERE pattern_id = ?', [$p]) as $r) {
            foreach (['attempt_answers', 'attempt_questions', 'attempt_sections', 'result_links'] as $t) {
                Db::run("DELETE FROM $t WHERE attempt_id = ?", [(int)$r['id']]);
            }
            Db::run('DELETE FROM quiz_attempts WHERE id = ?', [(int)$r['id']]);
        }
        Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$p]);
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$p]);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
