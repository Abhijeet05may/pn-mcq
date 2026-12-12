<?php
// Feature access (migration 024, lib/Access.php): the admin's table, one
// student's own values with an end date, and the checks that use them:
// tests left, the first chapter, several chapters, mock papers, retry,
// question count, Exam Center, AI and doubts, the progress map, devices.
// Every value the admin had saved is put back.
//     php tools/test_access.php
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

$keepRows = Db::all("SELECT * FROM feature_access WHERE audience IN ('guest', 'user', 'student')");
Db::run("DELETE FROM feature_access WHERE audience IN ('guest', 'user', 'student')");
$keepSet = ['guest_verify' => get_setting('guest_verify')];
set_setting('guest_verify', 'off');
$tag = strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5));
$cat = 'IIT-JEE Mains';
$first = Access::firstChapter($cat);
$second = (int)Db::value("SELECT c.id FROM chapters c WHERE c.category = ? AND c.is_visible = 1 AND c.id <> ? AND EXISTS (SELECT 1 FROM questions q WHERE q.chapter_id = c.id AND q.is_active = 1) LIMIT 1", [$cat, $first]);
$phone = '95' . random_int(10000000, 99999999);
$ids = []; $uid = 0;
$user = Student::createSelf('ZZ Free User', "zz.acc.$tag@example.com", null, 'secret12');
$inst = Student::save(0, ['roll_no' => 'ZZI' . $tag, 'name' => 'ZZ Institute', 'is_active' => 1], 'secret1');
$ids = [$user, $inst];
consent_ok($user); consent_ok($inst);
$U = ['id' => $user]; $I = ['id' => $inst];

try {
    // ---- values ------------------------------------------------------------------------
    check('starting values: a guest 1 test, first chapter only', Access::value('tests', []) === 1 && Access::value('first_chapter_only', []) === 1);
    check('a free user: 1 test a day, 20 questions, no mocks', Access::value('tests', $U) === 1 && Access::value('max_questions', $U) === 20 && !Access::allows('mock_papers', $U));
    check('an institute student: no limit on tests, mocks on', Access::value('tests', $I) === null && Access::allows('mock_papers', $I));
    Access::save('user', ['tests' => '3', 'mock_papers' => 'on'], 'test');
    check('the admin\'s value wins over the starting one', Access::value('tests', $U) === 3 && Access::allows('mock_papers', $U));
    check('a feature left out goes back to its starting value', Access::value('max_questions', $U) === 20);
    Access::save('person:' . $user, ['tests' => ''], 'test');
    check('one student\'s own value wins over their type', Access::value('tests', $U) === null);
    Access::save('person:' . $user, ['tests' => '0'], 'test', date('Y-m-d H:i:s', time() - 60));
    check('after its end date, their type\'s value again', Access::value('tests', $U) === 3);
    Access::save('person:' . $user, [], 'test');
    Access::save('user', [], 'test');

    // ---- starting papers -----------------------------------------------------------------
    check('first chapter only: another chapter is refused for a guest', Access::startBlock('practice', [$second], $cat, 'test', ['phone' => $phone]) !== null);
    check('first chapter only: the first one is fine', Access::startBlock('practice', [$first], $cat, 'test', ['phone' => $phone]) === null);
    check('several chapters refused for a free user', str_contains((string)Access::startBlock('practice', [$first, $second], $cat, 'test', $U), 'not in your plan'));
    check('mock papers refused for a free user, open for a student', Access::startBlock('mock', [], $cat, 'test', $U) !== null && Access::startBlock('mock', [], $cat, 'test', $I) === null);
    check('retry refused for a guest', Access::startBlock('practice', [], $cat, 'retry', ['phone' => $phone]) !== null);
    check('the count is cut to the limit', Access::clampCount(45, 30, $U) === 20 && Access::clampCount(10, 30, $U) === 10 && Access::clampCount(null, 30, $U) === 20 && Access::clampCount(null, 15, $U) === null);
    $pat = Pattern::resolvePracticePattern($cat);
    // 2.11.4: a paper sat today as a guest and joined to the account at sign-in is not one of its tests.
    $gc = Consent::record(['name' => 'ZZ Free User', 'email' => "zz.acc.$tag@example.com"], 'guest', ['age' => 'adult'], false);
    $g0 = Attempt::start(['name' => 'ZZ Free User', 'email' => "zz.acc.$tag@example.com", 'phone' => '', 'consent_id' => $gc], 'practice', (int)$pat['id'], [$first], $cat, 'mixed', 10);
    Attempt::submit($g0);
    $joined = Student::claimGuestAttempts(Student::find($user));
    check('a guest paper joined to the account leaves today\'s test to take', $joined === 1 && (int)Attempt::find($g0)['student_id'] === $user && Access::testsLeft($U) === 1);
    $a1 = Attempt::start($U + ['name' => 'ZZ Free User'], 'practice', (int)$pat['id'], [$first], $cat, 'mixed', 10);
    check('a free user who took today\'s test is refused another', Access::testsLeft($U) === 0 && str_contains((string)Access::startBlock('practice', [$first], $cat, 'test', $U), 'today'));

    // ---- the guest's way through the pages ----------------------------------------------------
    $b = new Browser();
    $h = $b->get('student/info.php');
    $b->post('student/info.php', ['_csrf' => Browser::csrf($h), 'name' => 'zz access guest', 'phone' => $phone, 'email' => '']);
    $h = $b->get('student/select.php?mode=practice');
    check('the practice page says 1 test left, one chapter at a time', str_contains($h, 'As a guest you can take 1 more free test') && str_contains($h, 'one at a time') && str_contains($h, 'Without an account you can practise') && clean($h));
    check('counts above the limit are not offered', !str_contains($h, 'name="count" value="20"') && str_contains($h, 'Up to 10 questions'));
    $h = $b->get('student/instructions.php?mode=practice&category=' . urlencode($cat) . '&chapter_ids[]=' . $second . '&level=mixed');
    check('instructions for another chapter: not available, with the reason', str_contains($h, 'Without an account you can practise') && str_contains($h, 'Not available'));
    $h = $b->get('student/instructions.php?mode=practice&category=' . urlencode($cat) . '&chapter_ids[]=' . $first . '&level=mixed&count=45');
    $b->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'practice', 'chapters' => (string)$first, 'level' => 'mixed', 'count' => '45', 'category' => $cat]);
    $g1 = (int)Db::value('SELECT id FROM quiz_attempts WHERE phone = ? ORDER BY id DESC LIMIT 1', [$phone]);
    check('the guest\'s first test starts, cut to 10 questions', str_contains($b->location, 'quiz.php') && (int)Attempt::find($g1)['total_questions'] <= 10, $b->location);
    Attempt::submit($g1);
    $h = $b->get('student/instructions.php?mode=practice&category=' . urlencode($cat) . '&chapter_ids[]=' . $first . '&level=mixed');
    $out = $b->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'practice', 'chapters' => (string)$first, 'level' => 'mixed', 'category' => $cat]);
    check('a second test is refused, the reason said', (int)Db::value('SELECT COUNT(*) FROM quiz_attempts WHERE phone = ?', [$phone]) === 1 && str_contains($out, 'free test'));
    $h = $b->get('student/select.php?mode=mock');
    check('the mock page says mock papers need an account', str_contains($h, 'Mock papers are for students with an account'));

    // ---- the admin's pages -----------------------------------------------------------------------
    $pw = 'Ac#' . bin2hex(random_bytes(3));
    $uid = Db::insert('admin_users', ['username' => 'zz_access', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'admin']);
    $s = new Browser();
    $h = $s->get('login.php');
    $s->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_access', 'password' => $pw]);
    $h = $s->get('admin/access.php');
    check('the table shows three columns and the starting values', str_contains($h, 'Free user') && str_contains($h, 'Institute student')
        && (bool)preg_match('/name="v\[guest\]\[tests\]"[^>]*value="1"/', $h) && clean($h));
    preg_match_all('/name="(v\[[^"]+\])"[^>]*?(?:value="([^"]*)")?[^>]*>/', $h, $m, PREG_SET_ORDER);
    $post = ['_csrf' => Browser::csrf($h), 'action' => 'save'];
    $form = [];
    foreach (Access::BASE as $aud => $_) foreach (Access::FEATURES as $f => [, $kind, $acc]) {
        if ($aud === 'guest' && $acc) continue;
        $form[$aud][$f] = $kind === 'bool' ? ((int)(Access::DEFAULTS[$aud][$f] ?? 0) ? '1' : '0') : ((Access::DEFAULTS[$aud][$f] ?? null) === null ? '' : (string)Access::DEFAULTS[$aud][$f]);
    }
    $form['user']['tests'] = '5';
    $form['user']['mock_papers'] = '1';
    $s->post('admin/access.php', $post + ['v' => $form]);
    Access::forget();
    check('saving the table changes a free user', Access::value('tests', $U) === 5 && Access::allows('mock_papers', $U));
    $planCol = (int)Db::value("SELECT id FROM plans WHERE seed_key = 'all_tests'");
    check('a column the form did not send (a plan) is left as it was', !$planCol || Access::audienceValue('plan:' . $planCol, 'mock_papers') === 1);
    $h = $s->get('admin/access.php');
    $s->post('admin/access.php', ['_csrf' => Browser::csrf($h), 'action' => 'defaults', 'audience' => 'user']);
    Access::forget();
    check('"Start again" puts a column back', Access::value('tests', $U) === 1 && !Access::allows('mock_papers', $U));
    $h = $s->get('admin/student_edit.php?id=' . $user);
    check('the student\'s page has their own feature access', str_contains($h, 'Feature access for this student') && clean($h));
    $s->post('admin/student_edit.php?id=' . $user, ['_csrf' => Browser::csrf($h), 'action' => 'access', 'id' => $user,
        'acc_set' => ['mock_papers' => '1'], 'acc' => ['mock_papers' => '1', 'tests' => '9'], 'access_until' => date('Y-m-d', time() + 7 * 86400)]);
    Access::forget();
    check('a week of mock papers for one free user, nothing else changed', Access::allows('mock_papers', $U) && Access::value('tests', $U) === 1);

    // ---- AI, doubts, progress ------------------------------------------------------------------------
    check('AI: none for a free user, the student\'s 20 within the site\'s cap', Ai::remaining($user) === 0 && Ai::remaining($inst) === min(20, Ai::dailyLimit()));
    $u = new Browser();
    $h = $u->get('student/login.php');
    $u->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => Student::find($user)['roll_no'], 'password' => 'secret12']);
    $h = $u->get('student/progress.php');
    check('the progress map is closed to a free user', str_contains($u->location, 'home.php'));
    $h = $u->get('student/home.php');
    // 2.11.3: a page locked for them is not offered in Quick access (the menu still says how to get it).
    check('the dashboard offers no progress map, and says today\'s test is used', !str_contains($h, 'Chapter map') && str_contains($h, 'tests are used') && clean($h));
    $qid = (int)Db::value('SELECT question_id FROM attempt_questions WHERE attempt_id = ? LIMIT 1', [$a1]);
    Attempt::submit($a1);
    $h = $u->get('student/doubts.php?question_id=' . $qid);
    $u->post('student/doubts.php', ['_csrf' => Browser::csrf($h), 'question_id' => $qid, 'body' => 'Why is the answer (b)?']);
    check('a free user cannot send a doubt (0 a day)', !Db::value('SELECT 1 FROM doubts WHERE student_id = ?', [$user]));

    // ---- devices ----------------------------------------------------------------------------------
    $v = new Browser();
    $h = $v->get('student/login.php');
    // Past the limit (one device for this user) a sign-in asks which device to sign out (migration 036).
    Db::insert('feature_access', ['audience' => 'person:' . $user, 'feature' => 'devices', 'value' => 1, 'updated_by' => 'test']);
    $v->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => Student::find($user)['roll_no'], 'password' => 'secret12']);
    check('a sign-in past the limit asks which device to sign out', str_contains($v->location, 'devices_choose.php'), $v->location);
    check('and nothing is signed out yet', (int)Db::value('SELECT COUNT(*) FROM student_sessions WHERE student_id = ?', [$user]) === 1
        && !str_contains($u->get('student/home.php') . $u->location, 'login.php'));
    $h = $v->get('student/devices_choose.php');
    $dev = (int)Db::value('SELECT id FROM student_sessions WHERE student_id = ?', [$user]);
    check('the question lists the device with its IP', str_contains($h, 'name="device" value="' . $dev . '"') && (bool)preg_match('/IP (127\.0\.0\.1|::1)/', $h) && clean($h));
    $v->post('student/devices_choose.php', ['_csrf' => Browser::csrf($h), 'action' => 'revoke', 'device' => $dev]);
    check('choosing it signs this one in', str_contains($v->location, 'home.php') && (int)Db::value('SELECT COUNT(*) FROM student_sessions WHERE student_id = ? AND id <> ?', [$user, $dev]) === 1);
    $h = $u->get('student/home.php');
    check('the first device is signed out on its next page', str_contains($u->location, 'login.php'), $u->location);
    $h = $u->get('student/login.php');
    check('and told why', str_contains($h, 'This device was signed out of your account'));
    check('the second device carries on', !str_contains($v->get('student/home.php') . $v->location, 'login.php'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run("DELETE FROM feature_access WHERE audience IN ('guest', 'user', 'student') OR audience IN (?, ?)", ['person:' . $user, 'person:' . $inst]);
    foreach ($keepRows as $r) { unset($r['id']); Db::insert('feature_access', $r); }
    foreach ($keepSet as $k => $v) { set_setting($k, (string)($v ?? 'off')); }
    foreach (array_merge(array_column(Db::all('SELECT id FROM quiz_attempts WHERE phone = ? OR student_id IN (?, ?)', [$phone, $user, $inst]), 'id')) as $aid) {
        Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [$aid]);
        Db::run('DELETE FROM attempt_questions WHERE attempt_id = ?', [$aid]);
        Db::run('DELETE FROM result_links WHERE attempt_id = ?', [$aid]);
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$aid]);
    }
    foreach ($ids as $id) {
        foreach (['student_sessions', 'student_logins', 'consents', 'doubts'] as $t) Db::run("DELETE FROM $t WHERE student_id = ?", [$id]);
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM consents WHERE email = ?', ["zz.acc.$tag@example.com"]);
    if ($uid) Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
