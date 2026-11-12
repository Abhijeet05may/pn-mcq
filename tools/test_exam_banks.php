<?php
// One question bank offered under several exams (lib/ExamBank.php): NEET
// and BITSAT offer the JEE Mains chapters by default; papers keep the exam
// chosen and its marking; the admin setting changes it.
//     php tools/test_exam_banks.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
// Not a test of the free limits: guests and users may take any test here.
access_open();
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

$keep = ['exam_banks', 'guest_verify'];
$before = [];
foreach ($keep as $k) { $before[$k] = get_setting($k); }
Db::run("DELETE FROM app_settings WHERE setting_key = 'exam_banks'");
settings_cache(true);
set_setting('guest_verify', 'off');
$jee = 'IIT-JEE Mains';
$chap = (int)Db::value("SELECT c.id FROM chapters c JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1 WHERE c.category = ? AND c.is_visible = 1 GROUP BY c.id HAVING COUNT(*) > 40 LIMIT 1", [$jee]);
$made = [];
$uid = 0;
$phone = '96' . random_int(10000000, 99999999);

try {
    // ---- the map -----------------------------------------------------------------------
    check('by default NEET offers its own and the JEE Mains chapters', ExamBank::sources('NEET') === ['NEET', $jee]);
    check('BITSAT too', ExamBank::sources('BITSAT') === ['BITSAT', $jee]);
    check('JEE Mains and JEE Advanced offer their own only', ExamBank::sources($jee) === [$jee] && ExamBank::sources('IIT-JEE Advanced') === ['IIT-JEE Advanced']);
    check('JEE Mains is shared with NEET and BITSAT', ExamBank::sharedWith($jee) === ['NEET', 'BITSAT']);
    ExamBank::save(['NEET' => [$jee, 'NEET', 'Nonsense'], 'Nowhere' => [$jee], 'BITSAT' => []]);
    check('saving drops itself, unknown exams and empty rows', ExamBank::map() === ['NEET' => [$jee]], json_encode(ExamBank::map()));
    ExamBank::save([]);
    check('saved empty means no sharing, not the default', ExamBank::map() === [] && ExamBank::sources('NEET') === ['NEET']);
    Db::run("DELETE FROM app_settings WHERE setting_key = 'exam_banks'");
    settings_cache(true);

    // ---- marking and papers ----------------------------------------------------------------
    $neetPat = Pattern::resolvePracticePattern('NEET');
    $bitsPat = Pattern::resolvePracticePattern('BITSAT');
    check('NEET papers use the NEET practice pattern', stripos((string)$neetPat['name'], 'neet') !== false, (string)$neetPat['name']);
    check('BITSAT, with none of its own, uses the JEE Mains one', stripos((string)$bitsPat['name'], 'main') !== false, (string)$bitsPat['name']);
    $a = Attempt::start(['name' => 'zz banks', 'phone' => $phone, 'email' => ''], 'practice', (int)$neetPat['id'], [$chap], 'NEET', 'mixed', 10);
    $made[] = $a;
    $row = Attempt::find($a);
    check('a NEET paper from a JEE Mains chapter: 10 questions, filed under NEET', (int)$row['total_questions'] === 10 && $row['category'] === 'NEET' && (int)$row['pattern_id'] === (int)$neetPat['id']);
    $mock = (int)Db::value("SELECT id FROM exam_patterns WHERE mode = 'mock' AND is_active = 1 AND (category IS NULL OR category = '') LIMIT 1");
    if ($mock) {
        check('a mock under BITSAT draws from the shared bank', Attempt::countAvailable($mock, null, 'BITSAT') > 0);
    }

    // ---- the student's pages ------------------------------------------------------------------
    $b = new Browser();
    $h = $b->get('student/info.php');
    $b->post('student/info.php', ['_csrf' => Browser::csrf($h), 'name' => 'zz banks', 'phone' => $phone, 'email' => '']);
    $h = $b->get('student/select.php?mode=practice');
    preg_match('/const categoriesData = (\{.*?\});/s', $h, $m);
    $data = json_decode($m[1] ?? '{}', true) ?: [];
    check('the practice page offers NEET and BITSAT with the JEE Mains chapters', isset($data['NEET'], $data['BITSAT'], $data[$jee])
        && count($data['NEET']) === count($data[$jee]) && count($data['BITSAT']) === count($data[$jee]) && clean($h), implode(', ', array_keys($data)));
    check('the exam box is sent with the form', str_contains($h, 'id="exam-type" name="category"'));
    $h = $b->get('student/select.php?mode=mock');
    check('mock papers are listed under NEET and BITSAT too', str_contains($h, 'NEET') && str_contains($h, 'BITSAT') && clean($h));
    $h = $b->get('student/instructions.php?mode=practice&category=NEET&chapter_ids[]=' . $chap . '&level=mixed&count=10');
    check('instructions keep NEET', str_contains($h, 'name="category" value="NEET"') && clean($h));
    $b->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'practice', 'chapters' => (string)$chap, 'level' => 'mixed', 'count' => '10', 'category' => 'NEET']);
    $started = (int)Db::value('SELECT id FROM quiz_attempts WHERE phone = ? ORDER BY id DESC LIMIT 1', [$phone]);
    if ($started) $made[] = $started;
    check('the paper starts, under NEET with NEET marking', str_contains($b->location, 'quiz.php') && Attempt::find($started)['category'] === 'NEET'
        && (int)Attempt::find($started)['pattern_id'] === (int)$neetPat['id'], $b->location);
    $h = $b->get('student/instructions.php?mode=practice&category=IIT-JEE+Advanced&chapter_ids[]=' . $chap . '&level=mixed');
    check('an exam that does not offer the chapter falls back to the chapter\'s own', str_contains($h, 'name="category" value="' . $jee . '"'));
    $h = $b->get('');
    check('the homepage says the chapters are for NEET and BITSAT too', str_contains($h, e("$jee, NEET, BITSAT")) && clean($h));

    // ---- the admin setting ----------------------------------------------------------------------
    $pw = 'Bk#' . bin2hex(random_bytes(3));
    $uid = Db::insert('admin_users', ['username' => 'zz_banks', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'admin']);
    $s = new Browser();
    $h = $s->get('login.php');
    $s->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_banks', 'password' => $pw]);
    $h = $s->get('admin/settings.php');
    check('the settings page shows the table, NEET ticked for JEE Mains', str_contains($h, 'Questions offered under each exam')
        && (bool)preg_match('/name="exam_banks\[NEET\]\[\]" value="' . preg_quote($jee, '/') . '" checked/', $h) && clean($h));
    $s->post('admin/settings.php', ['_csrf' => Browser::csrf($h), 'action' => 'exam_banks', 'exam_banks' => ['BITSAT' => [$jee]]]);
    settings_cache(true);
    check('unticking NEET stops the sharing for NEET only', ExamBank::sources('NEET') === ['NEET'] && ExamBank::sources('BITSAT') === ['BITSAT', $jee]);
    $h = $b->get('student/select.php?mode=practice');
    check('and the practice page no longer offers NEET', !str_contains($h, '<option value="NEET">'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($made as $id) {
        Db::run('DELETE FROM attempt_questions WHERE attempt_id = ?', [$id]);
        Db::run('DELETE FROM result_links WHERE attempt_id = ?', [$id]);
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM quiz_attempts WHERE phone = ?', [$phone]);
    if ($uid) Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
    foreach ($before as $k => $v) { $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, (string)$v); }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
