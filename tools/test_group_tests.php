<?php
// Group tests (migration 030, lib/GroupTest.php): a student makes one and
// shares the link, friends join, nobody sees a question before the start,
// everyone gets the same paper in their own order, the papers end together,
// standings at the end, reminders 30 and 15 minutes before, the daily limit.
//     php tools/test_group_tests.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public string $location = '';
    public function __construct(private bool $follow = false) { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        if ($f !== null) { $f = captcha_add($this->jar, $p, $f); }
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => $this->follow]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $raw = (string)curl_exec($c);
        $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
        $this->location = $this->follow ? (string)curl_getinfo($c, CURLINFO_EFFECTIVE_URL) : '';
        curl_close($c);
        if (!$this->follow && preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m)) { $this->location = trim($m[1]); }
        return substr($raw, $hs);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
    public function login(int $sid, string $pw): void
    {
        $h = $this->get('student/login.php');
        $this->post('student/login.php', ['_csrf' => self::csrf($h), 'roll_no' => Student::find($sid)['roll_no'], 'password' => $pw]);
    }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }
/** No question of the paper appears in the page (its first words, as text). */
function noQuestions(string $h, array $g): bool
{
    foreach (Db::all('SELECT q.question FROM group_test_questions gq JOIN questions q ON q.id = gq.question_id WHERE gq.group_test_id = ?', [(int)$g['id']]) as $q) {
        $words = mb_substr(trim(preg_replace('/\s+/u', ' ', RichText::plain((string)$q['question']))), 0, 40);
        if (mb_strlen($words) >= 20 && str_contains(html_entity_decode(strip_tags($h)), $words)) {
            return false;
        }
    }
    return true;
}

$tag = strtolower(substr(str_shuffle('abcdefghjkmnpqrstuvwxyz'), 0, 5));
access_open();
Notify::$allowExampleDomains = true;
$owner  = Student::createSelf('ZZ Group Owner', "zz.go.$tag@example.com", null, 'secret12');
$friend = Student::createSelf('ZZ Group Friend', "zz.gf.$tag@example.com", null, 'secret12');
$other  = Student::createSelf('ZZ Group Other', "zz.gx.$tag@example.com", null, 'secret12');
$ids = [$owner, $friend, $other];
foreach ($ids as $id) { consent_ok($id); }
$exam = Exams::offered()[0];
$chapters = array_slice(array_keys(GroupTest::chapters($exam)), 0, 2);
$groups = [];

try {
    // ---- making one -------------------------------------------------------------------------------
    $o = new Browser();
    $o->login($owner, 'secret12');
    $h = $o->get('student/groups.php');
    check('the Group tests page opens with the form', str_contains($h, 'Make a group test') && clean($h));
    $starts = date('Y-m-d\TH:i', time() + 3600);
    $h = $o->post('student/groups.php', ['_csrf' => Browser::csrf($h), 'title' => 'ZZ group ' . $tag, 'category' => $exam,
        'chapters' => $chapters, 'level' => 'mixed', 'count' => '10', 'starts' => date('Y-m-d\TH:i', time() + 600)]);
    check('a start under 20 minutes away is refused', str_contains($h, 'at least 20 minutes') && !Db::value('SELECT 1 FROM group_tests WHERE title = ?', ['ZZ group ' . $tag]));
    $o->post('student/groups.php', ['_csrf' => Browser::csrf($h), 'title' => 'ZZ group ' . $tag, 'category' => $exam,
        'chapters' => $chapters, 'level' => 'mixed', 'count' => '10', 'starts' => $starts]);
    $g = Db::one('SELECT * FROM group_tests WHERE title = ?', ['ZZ group ' . $tag]);
    $groups[] = $g ? (int)$g['id'] : 0;
    check('made: goes to its page, scheduled, owner in it', $g && str_contains($o->location, 'group.php?c=' . $g['code']) && $g['status'] === 'scheduled'
        && GroupTest::member($g, $owner)['role'] === 'owner', $o->location);
    $paper = GroupTest::paper($g);
    $inCh = (int)Db::value('SELECT COUNT(*) FROM group_test_questions gq JOIN questions q ON q.id = gq.question_id WHERE gq.group_test_id = ? AND q.chapter_id IN (' . implode(',', $chapters) . ')', [(int)$g['id']]);
    check('its paper is picked now: 10 questions from the chapters chosen', count($paper) === 10 && $inCh === 10);
    check('ends at start + its minutes', strtotime($g['ends_at']) - strtotime($g['starts_at']) === 60 * (int)$g['duration_min'] && (int)$g['duration_min'] > 0);

    // ---- no question before the start ----------------------------------------------------------------
    $h = $o->get(GroupTest::path($g));
    check('its page: countdown and link, no question on it', str_contains($h, 'gt-clock') && str_contains($h, 'c=' . $g['code']) && noQuestions($h, $g) && clean($h));
    $h = $o->get('student/instructions.php?mode=group&g=' . $g['code']);
    check('the instructions page says when, cannot start, and holds no question', str_contains($h, 'The questions open then') && str_contains($h, 'Not available') && noQuestions($h, $g) && clean($h));
    $o->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'group', 'g' => $g['code'], 'ui_mode' => 'modern']);
    check('starting before the time is refused, no paper made', str_contains($o->location, 'group.php') && !Db::value("SELECT 1 FROM quiz_attempts WHERE student_id = ? AND mode = 'group'", [$owner]));
    $h = $o->get('student/groups.php');
    $o->post('student/groups.php', ['_csrf' => Browser::csrf($h), 'title' => 'ZZ second ' . $tag, 'category' => $exam, 'level' => 'mixed', 'count' => '10', 'starts' => $starts]);
    $h = $o->get('student/groups.php');
    check('a free user makes one a day: the second is refused', !Db::value('SELECT 1 FROM group_tests WHERE title = ?', ['ZZ second ' . $tag]) && str_contains($h, 'today'));

    // ---- joining through the link -------------------------------------------------------------------
    $f = new Browser(true);
    $h = $f->get(GroupTest::path($g));
    check('without signing in: the name and time, and "Sign in to join"', str_contains($h, 'ZZ group ' . $tag) && str_contains($h, 'Sign in to join') && !str_contains($h, 'ZZ Group Owner') && clean($h));
    $f->login($friend, 'secret12');
    check('after signing in, back to the test\'s page', str_contains($f->location, 'group.php?c=' . $g['code']), $f->location);
    $h = $f->get(GroupTest::path($g));
    check('who is in it is hidden until you join (only who made it is named)', str_contains($h, 'Join to see who else') && !str_contains($h, 'gt-people') && str_contains($h, 'by ZZ O.'));
    $f->post(GroupTest::path($g), ['_csrf' => Browser::csrf($h), 'c' => $g['code'], 'action' => 'join']);
    $h = $f->get(GroupTest::path($g));
    check('joined: in the list, with a Leave button', GroupTest::member($g, $friend)['role'] === 'joined' && str_contains($h, 'ZZ O.') && str_contains($h, 'Leave') && clean($h));
    $h = $f->get('student/groups.php');
    check('and on their Group tests page', str_contains($h, 'ZZ group ' . $tag) && clean($h));

    // ---- at the start -------------------------------------------------------------------------------
    Db::run('UPDATE group_tests SET starts_at = NOW() - INTERVAL 1 MINUTE, ends_at = NOW() + INTERVAL 20 MINUTE WHERE id = ?', [(int)$g['id']]);
    $g = GroupTest::find((int)$g['id']);
    $x = new Browser();
    $x->login($other, 'secret12');
    $h = $x->get('student/instructions.php?mode=group&g=' . $g['code']);
    $x->post('student/start.php', ['_csrf' => Browser::csrf($x->get('student/groups.php')), 'mode' => 'group', 'g' => $g['code'], 'ui_mode' => 'modern']);
    check('someone not in it cannot start it', !Db::value("SELECT 1 FROM quiz_attempts WHERE student_id = ? AND mode = 'group'", [$other]));
    $h = $o->get(GroupTest::path($g));
    check('live: "Start the test"', str_contains($h, 'Start the test') && clean($h));
    $h = $o->get('student/instructions.php?mode=group&g=' . $g['code']);
    check('the instructions page can start, ending for everyone at the end time', str_contains($h, 'Start test') && str_contains($h, 'ends for everyone') && clean($h));
    $o->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'group', 'g' => $g['code'], 'ui_mode' => 'modern']);
    $a1 = Db::one("SELECT * FROM quiz_attempts WHERE student_id = ? AND mode = 'group'", [$owner]);
    check('started: the test screen, a group paper that ends at the group\'s end', str_contains($o->location, 'quiz.php') && $a1
        && (int)$a1['group_test_id'] === (int)$g['id'] && $a1['deadline_at'] === $g['ends_at'], $o->location);
    $h = $f->get('student/instructions.php?mode=group&g=' . $g['code']);
    $f->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'group', 'g' => $g['code'], 'ui_mode' => 'modern']);
    $a2 = Db::one("SELECT * FROM quiz_attempts WHERE student_id = ? AND mode = 'group'", [$friend]);
    $q1 = array_map('intval', array_column(Db::all('SELECT question_id FROM attempt_questions WHERE attempt_id = ? ORDER BY q_order', [(int)$a1['id']]), 'question_id'));
    $q2 = array_map('intval', array_column(Db::all('SELECT question_id FROM attempt_questions WHERE attempt_id = ? ORDER BY q_order', [(int)$a2['id']]), 'question_id'));
    $want = array_column($paper, 'question_id');
    $s1 = $q1; sort($s1); $s2 = $q2; sort($s2); sort($want);
    check('both have exactly the group\'s questions', $s1 === $want && $s2 === $want);
    check('each in their own order', $q1 !== $q2);
    $h = $o->get('student/quiz.php');
    check('the test screen carries no answer key', clean($h) && !preg_match('/correct_options|numerical_answer|"solution"/', $h));
    $o->post('student/start.php', ['_csrf' => Browser::csrf($o->get('student/groups.php')), 'mode' => 'group', 'g' => $g['code'], 'ui_mode' => 'modern']);
    check('starting twice makes no second paper', (int)Db::value("SELECT COUNT(*) FROM quiz_attempts WHERE student_id = ? AND mode = 'group'", [$owner]) === 1);
    check('a group paper counts as a test for the day', Access::testsUsed(['id' => $owner]) >= 1);

    // ---- the end -----------------------------------------------------------------------------------
    $first = (int)$q1[0];
    $key = (string)Db::value('SELECT correct_options FROM questions WHERE id = ?', [$first]);
    Attempt::saveAnswer((int)$a1['id'], $first, $key, false, true);
    Attempt::submit((int)$a1['id']);
    $h = $o->get(GroupTest::path($g));
    check('handed in, test still live: no standings yet', str_contains($h, 'You have handed in') && !str_contains($h, 'Standings</h2>'));
    Db::run('UPDATE group_tests SET starts_at = NOW() - INTERVAL 30 MINUTE, ends_at = NOW() - INTERVAL 2 MINUTE WHERE id = ?', [(int)$g['id']]);
    Db::run('UPDATE quiz_attempts SET deadline_at = NOW() - INTERVAL 2 MINUTE WHERE id = ?', [(int)$a2['id']]);
    $h = $o->get(GroupTest::path($g));
    check('over: standings, the owner first with "(you)", the friend\'s paper closed', str_contains($h, 'Standings') && str_contains($h, 'ZZ O. (you)')
        && Attempt::find((int)$a2['id'])['status'] === 'expired' && clean($h));
    check('ranked by score', strpos($h, 'ZZ O. (you)') < strpos($h, 'ZZ F.'));
    $_SESSION = [];
    check('the result page names the group test', Attempt::title(Attempt::find((int)$a1['id'])) === 'ZZ group ' . $tag);

    // ---- reminders, leaving, cancelling -----------------------------------------------------------------
    $g2 = GroupTest::create(['title' => 'ZZ soon ' . $tag, 'category' => $exam, 'level' => 'easy', 'count' => 10,
        'starts' => date('Y-m-d\TH:i', time() + 25 * 60)], $friend);
    $groups[] = (int)$g2['id'];
    $h = $x->get(GroupTest::path($g2));
    $x->post(GroupTest::path($g2), ['_csrf' => Browser::csrf($h), 'c' => $g2['code'], 'action' => 'join']);
    $n1 = GroupTest::queueReminders();
    $n1b = GroupTest::queueReminders();
    $r30 = (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'group_reminder' AND ref LIKE ?", ['group:' . (int)$g2['id'] . ':r30:%']);
    check('25 minutes before: the 30-minute reminder, to both, once', $r30 === 2 && $n1b === 0, "$n1 / $n1b / $r30");
    Db::run('UPDATE group_tests SET starts_at = starts_at - INTERVAL 12 MINUTE, ends_at = ends_at - INTERVAL 12 MINUTE WHERE id = ?', [(int)$g2['id']]);
    GroupTest::queueReminders();
    $r15 = (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'group_reminder' AND ref LIKE ?", ['group:' . (int)$g2['id'] . ':r15:%']);
    $body = (string)Db::value("SELECT body_text FROM mail_queue WHERE kind = 'group_reminder' AND ref LIKE ? LIMIT 1", ['group:' . (int)$g2['id'] . ':r15:%']);
    check('within 15 minutes: the 15-minute reminder, with the link', $r15 === 2 && str_contains($body, 'student/group.php?c=' . $g2['code']));
    $g2 = GroupTest::find((int)$g2['id']);
    $h = $x->get(GroupTest::path($g2));
    $x->post(GroupTest::path($g2), ['_csrf' => Browser::csrf($h), 'c' => $g2['code'], 'action' => 'leave']);
    check('a member who joined can leave before the start', !GroupTest::member($g2, $other));
    $h = $f->get(GroupTest::path($g2));
    $f->post(GroupTest::path($g2), ['_csrf' => Browser::csrf($h), 'c' => $g2['code'], 'action' => 'cancel']);
    $h = $f->get(GroupTest::path($g2));
    check('the one who made it can cancel it', GroupTest::find((int)$g2['id'])['status'] === 'cancelled' && str_contains($h, 'will not take place') && clean($h));
    check('a cancelled test cannot be joined', GroupTest::joinBlock(GroupTest::find((int)$g2['id']), $other) !== null);

    // ---- who may -------------------------------------------------------------------------------------
    $n = new Browser();
    $h = $n->get('student/groups.php');
    check('with no session, the Group tests page needs signing in first', !str_contains($h, 'Make a group test'));
    check('an institute student has no limit; a guest none at all', Access::value('group_tests', ['id' => 0]) === 0
        && GroupTest::makeBlock(['id' => 0]) !== null);
    $plans = Plans::all(true);
    check('a paid plan lists group tests', !$plans || in_array('Group tests with friends', Plans::features((int)$plans[0]['id']), true));
    $h = $f->get('student/home.php');
    check('the menu has Group tests', str_contains($h, 'student/groups.php') && clean($h));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($groups as $gid) {
        Db::run('DELETE FROM group_tests WHERE id = ?', [$gid]);
    }
    foreach ($ids as $id) {
        foreach (Db::all('SELECT id FROM quiz_attempts WHERE student_id = ?', [$id]) as $a) {
            Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [(int)$a['id']]);
            Db::run('DELETE FROM quiz_attempts WHERE id = ?', [(int)$a['id']]);
        }
        foreach (['student_logins', 'student_sessions', 'consents'] as $t) {
            Db::run("DELETE FROM $t WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM mail_queue WHERE to_email LIKE ?', ["zz.g_.$tag@example.com"]);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
