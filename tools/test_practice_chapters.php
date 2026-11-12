<?php
// A practice paper from several chapters (migration 020): the chapter list
// as the forms send it, equal shares, a short chapter made up from the
// others, the stored list, titles, and the student and staff pages.
//     php tools/test_practice_chapters.php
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
    public int $status = 0;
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

// ---- the list as the forms send it -------------------------------------------
check('a comma list: whole numbers, no repeats, order kept', Attempt::chapterList('12, 15,12,abc,-3,0,7') === [12, 15, 7]);
check('an array and a single id', Attempt::chapterList(['4', 9, '4']) === [4, 9] && Attempt::chapterList(5) === [5] && Attempt::chapterList(null) === []);
check('at most MAX_CHAPTERS', count(Attempt::chapterList(range(1, 40))) === Attempt::MAX_CHAPTERS);
check('label for one chapter', Attempt::chapterLabel('Optics', null) === 'Optics' && Attempt::chapterLabel('Optics', '9') === 'Optics');
check('label for three chapters', Attempt::chapterLabel('Optics', '9,4,11') === 'Optics + 2 more');
check('label without a name', Attempt::chapterLabel(null, null) === 'Practice');

// ---- chapters to draw from -------------------------------------------------------
// Three chapters of one exam that each hold plenty for its practice paper's
// section types, and one short chapter of the same exam if there is one.
$pick = null;
foreach (Db::all('SELECT DISTINCT category FROM chapters WHERE is_visible = 1') as $r) {
    $cat = (string)$r['category'];
    $pattern = Pattern::resolvePracticePattern($cat) ?? Pattern::byCode(Pattern::PRACTICE_CODE);
    if (!$pattern) continue;
    $types = array_values(array_unique(array_column(Pattern::sections((int)$pattern['id']), 'question_type')));
    $in = implode(',', array_fill(0, count($types), '?'));
    $rows = Db::all("SELECT c.id, COUNT(q.id) n FROM chapters c JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1 AND q.question_type IN ($in)
                      WHERE c.is_visible = 1 AND c.category = ? GROUP BY c.id ORDER BY n DESC", array_merge($types, [$cat]));
    $big = array_values(array_filter($rows, static fn($x) => (int)$x['n'] >= 40));
    if (count($big) >= 3) {
        $small = array_values(array_filter($rows, static fn($x) => (int)$x['n'] > 0 && (int)$x['n'] < 6));
        $pick = ['cat' => $cat, 'pattern' => $pattern, 'ids' => array_map('intval', array_column(array_slice($big, 0, 3), 'id')),
                 'small' => $small ? (int)$small[0]['id'] : null, 'smallN' => $small ? (int)$small[0]['n'] : 0];
        break;
    }
}
if (!$pick) {
    exit("No exam has three chapters with 40 questions each; nothing to test against.\n");
}
[$c1, $c2, $c3] = $pick['ids'];
$cat = $pick['cat'];
$pid = (int)$pick['pattern']['id'];
$other = (int)Db::value('SELECT id FROM chapters WHERE is_visible = 1 AND category <> ? LIMIT 1', [$cat]);

$made = [];
$student = ['name' => 'zz chapters', 'phone' => '9333333333', 'email' => ''];
$settingsBefore = ['guest_verify' => get_setting('guest_verify')];
$uid = 0;
try {
    // ---- the paper ---------------------------------------------------------------
    $a = Attempt::start($student, 'practice', $pid, [$c1, $c2, $c3], $cat, 'mixed', 30);
    $made[] = $a;
    $row = Attempt::find($a);
    check('the first chapter is chapter_id, the list is chapter_ids', (int)$row['chapter_id'] === $c1 && $row['chapter_ids'] === "$c1,$c2,$c3", json_encode([$row['chapter_id'], $row['chapter_ids']]));
    $by = [];
    foreach (Db::all('SELECT q.chapter_id FROM attempt_questions aq JOIN questions q ON q.id = aq.question_id WHERE aq.attempt_id = ?', [$a]) as $q) {
        $by[(int)$q['chapter_id']] = ($by[(int)$q['chapter_id']] ?? 0) + 1;
    }
    check('30 questions, all from the three chapters', array_sum($by) === 30 && array_diff(array_keys($by), [$c1, $c2, $c3]) === [], json_encode($by));
    check('each chapter gives an equal share (10 ± 2)', count($by) === 3 && min($by) >= 8 && max($by) <= 12, json_encode($by));
    check('the title names the first and counts the rest', str_ends_with(Attempt::title($row), ' + 2 more practice'), Attempt::title($row));
    check('chapterIds() reads the list back', Attempt::chapterIds($row) === [$c1, $c2, $c3]);

    $one = Attempt::start($student, 'practice', $pid, $c2, $cat, 'mixed', 10);
    $made[] = $one;
    $r1 = Attempt::find($one);
    check('one chapter: no list stored, as before', (int)$r1['chapter_id'] === $c2 && $r1['chapter_ids'] === null);
    check('one chapter: the title is as before', !str_contains(Attempt::title($r1), 'more'));
    check('one chapter: every question from it', !Db::value('SELECT 1 FROM attempt_questions aq JOIN questions q ON q.id = aq.question_id WHERE aq.attempt_id = ? AND q.chapter_id <> ?', [$one, $c2]));

    // A chapter of three questions, made for this run.
    $type = (string)Pattern::sections($pid)[0]['question_type'];
    $smallCh = Db::insert('chapters', ['name' => 'ZZ short chapter', 'category' => $cat, 'is_visible' => 1,
        'subject_id' => Db::value('SELECT subject_id FROM chapters WHERE id = ?', [$c1])]);
    for ($i = 1; $i <= 3; $i++) {
        Question::save(['question_type' => $type, 'question' => "ZZ short question $i about a block on a slope numbered $i",
            'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '1',
            'numerical_answer' => '1', 'numerical_tolerance' => '0', 'category' => $cat, 'chapter_id' => $smallCh, 'difficulty' => 'easy', 'is_active' => 1]);
    }
    $short = Attempt::start($student, 'practice', $pid, [$smallCh, $c1], $cat, 'mixed', 20);
    $made[] = $short;
    $fromSmall = (int)Db::value('SELECT COUNT(*) FROM attempt_questions aq JOIN questions q ON q.id = aq.question_id WHERE aq.attempt_id = ? AND q.chapter_id = ?', [$short, $smallCh]);
    check('a short chapter gives what it has; the other makes up the paper',
        (int)Db::value('SELECT COUNT(*) FROM attempt_questions WHERE attempt_id = ?', [$short]) === 20 && $fromSmall === 3, "$fromSmall from the short chapter");

    Attempt::submit($a, false);
    $retry = Attempt::startRetry($student, $a);
    $made[] = $retry;
    check('a retry keeps the chapter list', Attempt::find($retry)['chapter_ids'] === "$c1,$c2,$c3");

    // ---- the student's pages -----------------------------------------------------------
    set_setting('guest_verify', 'off');
    $b = new Browser();
    $h = $b->get('student/info.php');
    $b->post('student/info.php', ['_csrf' => Browser::csrf($h), 'name' => 'zz chapters', 'phone' => '9444444444', 'email' => '']);
    $h = $b->get('student/select.php?mode=practice');
    check('the practice page has the chapter list and search', str_contains($h, 'id="chapter-list"') && str_contains($h, 'id="chapter-search"') && str_contains($h, "name = 'chapter_ids[]'") && clean($h));
    $q = 'mode=practice&chapter_ids[]=' . $c1 . '&chapter_ids[]=' . $c2 . '&chapter_ids[]=' . $other . '&level=mixed&count=20';
    $h = $b->get('student/instructions.php?' . $q);
    check('instructions: two chapters, the other exam\'s dropped', str_contains($h, ' + 1 more practice') && str_contains($h, 'name="chapters" value="' . $c1 . ',' . $c2 . '"') && clean($h));
    check('instructions name every chapter', substr_count($h, 'Chapters: ') === 1);
    $b->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'practice', 'chapters' => "$c1,$c2,$other", 'level' => 'mixed', 'count' => '20', 'category' => $cat]);
    $started = (int)Db::value("SELECT id FROM quiz_attempts WHERE phone = '9444444444' ORDER BY id DESC LIMIT 1");
    if ($started) $made[] = $started;
    check('start.php makes the paper from the two chapters', $b->location !== '' && str_contains($b->location, 'quiz.php')
        && Attempt::find($started)['chapter_ids'] === "$c1,$c2", $b->location . ' ' . json_encode(Attempt::find($started)['chapter_ids'] ?? null));
    $h = $b->get('student/quiz.php');
    check('the test screen opens', str_contains($h, 'QUIZ_DATA') && clean($h));
    // An old single-chapter link still works.
    $h = $b->get('student/instructions.php?mode=practice&chapter_id=' . $c3 . '&level=mixed');
    check('an old chapter_id link still opens', str_contains($h, 'name="chapters" value="' . $c3 . '"') && !str_contains($h, 'more practice'));

    // ---- staff ---------------------------------------------------------------------------
    $pw = 'Ch#' . bin2hex(random_bytes(3));
    $uid = Db::insert('admin_users', ['username' => 'zz_chapters', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'admin']);
    $s = new Browser();
    $h = $s->get('login.php');
    $s->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_chapters', 'password' => $pw]);
    $h = $s->get('admin/attempts.php?chapter_id=' . $c2 . '&q=zz+chapters');
    check('the attempts list finds the paper under its second chapter', str_contains($h, 'attempt_view.php?id=' . $a) && clean($h));
    check('the list names it with "+ 2 more"', str_contains($h, '+ 2 more'));
    $h = $s->get('admin/attempt_view.php?id=' . $a);
    $names = array_map(static fn($id) => (string)Db::value('SELECT name FROM chapters WHERE id = ?', [$id]), [$c1, $c2, $c3]);
    check('the attempt view names all three chapters', str_contains($h, e(implode(', ', $names))) && clean($h));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($settingsBefore as $k => $v) { set_setting($k, (string)($v ?? 'off')); }
    foreach ($made as $id) {
        Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [$id]);
        Db::run('DELETE FROM attempt_questions WHERE attempt_id = ?', [$id]);
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    }
    Db::run("DELETE FROM quiz_attempts WHERE phone IN ('9333333333', '9444444444')");
    if (!empty($smallCh)) {
        Db::run('DELETE FROM question_revisions WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?)', [$smallCh]);
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$smallCh]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$smallCh]);
    }
    if ($uid) Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
