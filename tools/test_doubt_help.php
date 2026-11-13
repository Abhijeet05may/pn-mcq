<?php
// Doubts: "Before you ask" shows teachers' earlier replies about the same
// question (never who asked or what they wrote); "Still not clear? Ask a
// teacher" after the AI's explanation sends the doubt with what the AI said,
// read from the AI's own cache, never from the form.
//     php tools/test_doubt_help.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public string $location = '';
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
        curl_close($c);
        preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
        $this->location = trim($m[1] ?? '');
        return substr($raw, $hs);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }
function login(string $roll): Browser
{
    $b = new Browser();
    $h = $b->get('student/login.php');
    $b->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => $roll, 'password' => 'secret1']);
    return $b;
}

$tag = strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5));
$ids = []; $made = []; $cacheKey = null;
try {
    $a = (int)Student::save(0, ['roll_no' => 'ZZA' . $tag, 'name' => 'ZZ Asker', 'is_active' => 1], 'secret1');
    $b = (int)Student::save(0, ['roll_no' => 'ZZB' . $tag, 'name' => 'ZZ Earlier Person', 'is_active' => 1], 'secret1');
    $ids = [$a, $b];
    consent_ok($a); consent_ok($b);
    $exam = Exams::offered()[0];
    $prac = Pattern::resolvePracticePattern($exam);
    $sec = Pattern::sections((int)$prac['id'])[0];
    $params = [];
    $in = ExamBank::sqlIn($exam, 'c.category', $params);
    $q = (int)Db::value("SELECT q.id FROM questions q JOIN chapters c ON c.id = q.chapter_id WHERE q.is_active = 1 AND q.question_type = 'single' AND $in ORDER BY q.id DESC LIMIT 1", $params);
    $paper = static function (int $s) use ($prac, $exam, $sec, $q, &$made): int {
        $id = (int)Db::insert('quiz_attempts', ['student_id' => $s, 'student_name' => 'ZZ', 'mode' => 'practice', 'pattern_id' => (int)$prac['id'], 'category' => $exam,
            'status' => 'submitted', 'total_questions' => 1, 'submitted_at' => date('Y-m-d H:i:s')]);
        $made[] = $id;
        Db::insert('attempt_questions', ['attempt_id' => $id, 'question_id' => $q, 'section_id' => (int)$sec['id'], 'q_order' => 0]);
        Db::insert('attempt_answers', ['attempt_id' => $id, 'question_id' => $q, 'answer_value' => '2', 'result' => 'wrong']);
        return $id;
    };
    $pa = $paper($a);
    $pb = $paper($b);
    Db::insert('doubts', ['student_id' => $b, 'question_id' => $q, 'attempt_id' => $pb, 'body' => "ZZ private worry $tag",
        'reply' => "ZZ teacher says use energy $tag", 'status' => 'answered', 'replied_by' => 'ZZ', 'replied_at' => date('Y-m-d H:i:s')]);

    $s = login('ZZA' . $tag);
    $h = $s->get("student/doubts.php?question_id=$q&attempt_id=$pa");
    check('before asking, the teacher\'s earlier reply is shown', str_contains($h, 'Before you ask') && str_contains($h, "ZZ teacher says use energy $tag") && clean($h));
    check('never who asked or what they wrote', !str_contains($h, 'ZZ Earlier Person') && !str_contains($h, "ZZ private worry $tag"));

    $h = $s->get("student/doubts.php?from=ai&question_id=$q&attempt_id=$pa");
    check('from the AI with nothing in its cache, no AI box', !str_contains($h, 'What the AI explained') && clean($h));

    // What explain() would have kept for this answer.
    $lang = (new ReflectionMethod(Ai::class, 'language'));
    $lang->setAccessible(true);
    $cacheKey = hash('sha256', $q . '|2|' . $lang->invoke(null, $a));
    Db::run('INSERT INTO ai_cache (kind, cache_key, question_id, content) VALUES (?,?,?,?)', ['explain', $cacheKey, $q, "ZZ the AI said momentum $tag"]);
    check('explainCached reads it without a model call', Ai::explainCached($a, $q, '2') === "ZZ the AI said momentum $tag");

    $h = $s->get("student/doubts.php?from=ai&question_id=$q&attempt_id=$pa");
    check('the form shows what the AI explained and starts the doubt', str_contains($h, 'What the AI explained') && str_contains($h, "ZZ the AI said momentum $tag")
        && str_contains($h, 'still do not understand') && str_contains($h, 'name="from" value="ai"'));
    $s->post('student/doubts.php', ['_csrf' => Browser::csrf($h), 'question_id' => $q, 'attempt_id' => $pa, 'from' => 'ai', 'body' => 'Still unclear about the sign', 'ai_reply' => 'forged']);
    $row = Db::one('SELECT * FROM doubts WHERE student_id = ? ORDER BY id DESC LIMIT 1', [$a]);
    check('the doubt goes with the AI\'s words from its cache, not the form', $row && $row['ai_reply'] === "ZZ the AI said momentum $tag" && $row['body'] === 'Still unclear about the sign');

    $h = $s->get("student/doubts.php?from=ai&question_id=$q&attempt_id=$pb");
    check('another student\'s paper is not taken', !str_contains($h, 'What the AI explained') && !str_contains($h, 'name="attempt_id" value="' . $pb . '"'));

    check('after an AI explanation the page offers "Ask a teacher"', str_contains((string)file_get_contents(__DIR__ . '/../assets/js/student-ai.js'), 'Still not clear? Ask a teacher'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($cacheKey) Db::run('DELETE FROM ai_cache WHERE cache_key = ?', [$cacheKey]);
    foreach ($ids as $s) Db::run('DELETE FROM doubts WHERE student_id = ?', [$s]);
    foreach ($made as $id) { Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [$id]); Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]); }
    foreach ($ids as $s) {
        foreach (['student_sessions', 'student_logins', 'consents', 'student_questions'] as $t) Db::run("DELETE FROM $t WHERE student_id = ?", [$s]);
        Db::run('DELETE FROM students WHERE id = ?', [$s]);
    }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
