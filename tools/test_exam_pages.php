<?php
// The student sidebar's exams and each exam's full mock tests page
// (lib/Exams.php, student/select.php?mode=mock&exam=...): the four exams
// with their paper counts, a tied paper under its own exam only, a paper
// the student has sat shown as taken with its best score, an exam with no
// papers, and a paper tied to an exam that can still find questions.
//     php tools/test_exam_pages.php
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

$tag = strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5));
$sid = 0; $pid = 0; $aid = 0;
try {
    // A paper tied to NEET, and an attempt at it.
    $pid = (int)Db::insert('exam_patterns', ['name' => "ZZ NEET Mock $tag", 'mode' => 'mock', 'category' => 'NEET', 'duration_min' => 60, 'is_active' => 1]);
    Db::insert('exam_sections', ['pattern_id' => $pid, 'section_no' => 1, 'name' => 'Physics', 'question_count' => 5, 'marks_correct' => 4, 'marks_wrong' => -1, 'sort_order' => 1]);
    $sid = (int)Student::save(0, ['roll_no' => 'ZZX' . $tag, 'name' => 'ZZ Exam Pages', 'is_active' => 1], 'secret1');
    consent_ok($sid);
    access_open();
    $aid = (int)Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => 'ZZ Exam Pages', 'mode' => 'mock', 'pattern_id' => $pid, 'category' => 'NEET',
        'status' => 'submitted', 'score' => 12, 'max_score' => 20, 'total_questions' => 5, 'started_at' => date('Y-m-d H:i:s', time() - 3600), 'submitted_at' => date('Y-m-d H:i:s', time() - 1800)]);

    check('every exam with chapters to draw on is offered', Exams::offered() === array_values(array_filter(Course::names(true), static fn($x) => in_array($x, Exams::offered(), true))) && in_array('NEET', Exams::offered(), true));
    check('a paper tied to NEET is listed under NEET and no other exam',
        in_array($pid, array_column(Exams::mockPapers('NEET'), 'id'), false) && !in_array($pid, array_column(Exams::mockPapers('IIT-JEE Mains'), 'id'), false));
    check('names, badges and colour keys', Exams::label('IIT-JEE Mains') === 'JEE Mains' && Exams::badge('IIT-JEE Advanced') === 'JA' && Exams::key('BITSAT') === 'orange');
    foreach (Exams::offered() as $x) {
        foreach (Exams::mockPapers($x) as $p) {
            check('"' . $p['name'] . '" under ' . $x . ' finds questions', Attempt::countAvailable((int)$p['id'], null, $x) > 0);
        }
    }

    $b = new Browser();
    $h = $b->get('student/login.php');
    $b->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => 'ZZX' . $tag, 'password' => 'secret1']);
    $h = $b->get('student/select.php?mode=mock&exam=NEET');
    check('the NEET page has its heading and the sidebar group', str_contains($h, 'NEET full mock tests') && str_contains($h, 'Full mock tests') && clean($h));
    check('the sidebar lists every offered exam with its count', substr_count($h, 'class="s-xlink') === count(Exams::offered()) && str_contains($h, 'aria-label="' . count(Exams::mockPapers('NEET')) . ' papers"'));
    check('the NEET link is the current page', (bool)preg_match('/class="s-xlink x-green"[^>]*aria-current="page"/', $h));
    check('the paper shows as taken, with its best score', str_contains($h, e("ZZ NEET Mock $tag")) && str_contains($h, 'data-st="done"') && str_contains($h, '60%'));
    check('a taken paper offers its result and another go', str_contains($h, 'See result') && str_contains($h, 'Take again'));
    $h = $b->get('student/select.php?mode=mock&exam=IIT-JEE+Mains');
    check('the JEE Mains page does not list the NEET paper', !str_contains($h, e("ZZ NEET Mock $tag")) && str_contains($h, 'JEE Mains full mock tests') && clean($h));
    $h = $b->get('student/select.php?mode=mock&exam=Nonsense');
    check('an unknown exam falls back to the student\'s own', str_contains($h, e(Exams::label(Exams::forStudent($sid))) . ' full mock tests'));
    // 2.10.4: the Mocks tab and an unnamed exam open the course the student prepares for.
    $offeredX = Exams::offered();
    $mineX = in_array('IIT-JEE Mains', $offeredX, true) ? 'IIT-JEE Mains' : (string)$offeredX[count($offeredX) - 1];
    Db::run('UPDATE students SET course = ? WHERE id = ?', [$mineX, $sid]);
    check('a student\'s own course is their exam', Exams::forStudent($sid) === $mineX);
    $h = $b->get('student/home.php');
    check('the Mocks tab opens it', str_contains($h, e('student/select.php?mode=mock&exam=' . urlencode($mineX))));
    $h = $b->get('student/select.php?mode=mock');
    check('the mock page with no exam named opens it', str_contains($h, e(Exams::label($mineX)) . ' full mock tests'));
    // 2.10.6: the student's own exam stands first; the others fold under "Other exams".
    check('the student\'s own exams', Exams::mine($sid) === [$mineX] && Exams::mine(null) === []);
    $side = substr($h, (int)strpos($h, 'class="s-side-nav"'));
    $side = substr($side, 0, (int)strpos($side, '</nav>'));
    $more = (int)strpos($side, 's-side-more');
    check('own exam before the fold, the others inside it', $more > 0
        && strpos($side, 'exam=' . urlencode($mineX)) < $more
        && substr_count(substr($side, $more), 'class="s-xlink') === count($offeredX) - 1
        && substr_count($side, 'class="s-xlink') === count($offeredX));
    check('the fold is closed on the student\'s own exam', !preg_match('/class="s-side-more" open/', $h));
    $otherX = array_values(array_diff($offeredX, [$mineX]))[0] ?? '';
    if ($otherX !== '') {
        $h = $b->get('student/select.php?mode=mock&exam=' . urlencode($otherX));
        check('another exam\'s page opens the fold', str_contains($h, 'class="s-side-more" open') && clean($h));
    }
    Db::run('UPDATE exam_patterns SET opens_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() + 86400), $pid]);
    $h = $b->get('student/select.php?mode=mock&exam=NEET');
    check('a paper not open yet is upcoming, with no start button for it', str_contains($h, 'data-st="soon"') && str_contains($h, 'Opens '));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($aid) { Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [$aid]); Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$aid]); }
    if ($pid) { Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$pid]); Db::run('DELETE FROM exam_patterns WHERE id = ?', [$pid]); }
    if ($sid) {
        foreach (['student_sessions', 'student_logins', 'consents'] as $t) Db::run("DELETE FROM $t WHERE student_id = ?", [$sid]);
        Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
