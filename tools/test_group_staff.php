<?php
// Group tests made by staff (lib/GroupTest.php, admin/group_tests.php,
// admin/group_test.php): a draft nobody sees, its questions with answers
// for staff, swapping one, inviting institute students only, sending with
// the email, a new time told again, and the results at the end.
//     php tools/test_group_staff.php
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
        $this->location = preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m) ? trim($m[1]) : '';
        return substr($raw, $hs);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }
function staff(string $role, string $user, string $pw): array
{
    $id = Db::insert('admin_users', ['username' => $user, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ ' . $role, 'role' => $role]);
    $b = new Browser();
    $h = $b->get('login.php');
    $b->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => $user, 'password' => $pw]);
    return [$id, $b];
}

$tag = strtolower(substr(str_shuffle('abcdefghjkmnpqrstuvwxyz'), 0, 5));
access_open();
Notify::$allowExampleDomains = true;
// Links in emails from the command line need the site address (Notify::canLink()).
$keepAddress = get_setting('site_address');
set_setting('site_address', 'http://localhost/pn-mcq');
$s1 = Student::save(0, ['roll_no' => 'ZZG1' . $tag, 'name' => 'ZZ Staff Pupil One', 'email' => "zz.sp1.$tag@example.com", 'is_active' => 1], 'secret12');
$s2 = Student::save(0, ['roll_no' => 'ZZG2' . $tag, 'name' => 'ZZ Staff Pupil Two', 'email' => "zz.sp2.$tag@example.com", 'is_active' => 1], 'secret12');
$u  = Student::createSelf('ZZ Staff Outsider', "zz.spu.$tag@example.com", null, 'secret12');
$ids = [$s1, $s2, $u];
foreach ($ids as $id) { consent_ok($id); }
$exam = Exams::offered()[0];
$staffIds = [];
$gid = 0;

try {
    [$aid, $a] = staff('admin', 'zz_gt_admin_' . $tag, 'Pw#' . $tag . '1');
    $staffIds[] = $aid;
    $h = $a->get('admin/group_tests.php');
    check('the Group tests page opens for an admin', str_contains($h, 'Make a group test for your students') && clean($h));
    $a->post('admin/group_tests.php', ['_csrf' => Browser::csrf($h), 'title' => 'ZZ staff test ' . $tag, 'category' => $exam,
        'level' => 'mixed', 'count' => '12', 'starts' => date('Y-m-d\TH:i', time() + 7200), 'minutes' => '30']);
    $g = Db::one('SELECT * FROM group_tests WHERE title = ?', ['ZZ staff test ' . $tag]);
    $gid = $g ? (int)$g['id'] : 0;
    check('made as a draft with 12 questions and 30 minutes, on to its page', $g && $g['status'] === 'draft' && $g['made_by'] === 'staff'
        && (int)$g['question_count'] === 12 && (int)$g['duration_min'] === 30 && str_contains($a->location, 'group_test.php?id=' . $gid));
    $h = $a->get('admin/group_test.php?id=' . $gid);
    check('its page shows every question with its answer', substr_count($h, 'class="gt-q"') === 12 && str_contains($h, 'Correct answer') && clean($h));
    $p = new Browser();
    $p->get('student/login.php');
    $hh = $p->get('student/login.php');
    $p->post('student/login.php', ['_csrf' => Browser::csrf($hh), 'roll_no' => 'ZZG1' . $tag, 'password' => 'secret12']);
    $h = $p->get(GroupTest::path($g));
    check('a draft is invisible to students', str_contains($h, 'was not found') && !GroupTest::forStudent($s1));

    // ---- swapping, inviting ----------------------------------------------------------------------
    $old = (int)GroupTest::paper($g)[0]['question_id'];
    $oldCh = (int)Db::value('SELECT chapter_id FROM questions WHERE id = ?', [$old]);
    $h = $a->get('admin/group_test.php?id=' . $gid);
    $a->post('admin/group_test.php', ['_csrf' => Browser::csrf($h), 'id' => $gid, 'action' => 'swap', 'question' => $old]);
    $new = (int)GroupTest::paper($g)[0]['question_id'];
    check('Swap puts another question of the same chapter in its place', $new !== $old && (int)Db::value('SELECT chapter_id FROM questions WHERE id = ?', [$new]) === $oldCh
        && count(GroupTest::paper($g)) === 12);
    $a->post('admin/group_test.php', ['_csrf' => Browser::csrf($h), 'id' => $gid, 'action' => 'invite', 'shown' => [$s1, $s2, $u], 'students' => [$s1, $s2, $u]]);
    $inv = array_map('intval', array_column(Db::all("SELECT student_id FROM group_test_members WHERE group_test_id = ? AND role = 'invited' ORDER BY student_id", [$gid]), 'student_id'));
    check('only institute students are invited (not a user)', $inv === [min($s1, $s2), max($s1, $s2)]);
    $a->post('admin/group_test.php', ['_csrf' => Browser::csrf($h), 'id' => $gid, 'action' => 'invite', 'shown' => [$s2], 'students' => []]);
    $inv = array_map('intval', array_column(Db::all("SELECT student_id FROM group_test_members WHERE group_test_id = ? AND role = 'invited'", [$gid]), 'student_id'));
    check('unticking a shown student removes only them; others filtered out stay', $inv === [$s1]);
    $a->post('admin/group_test.php', ['_csrf' => Browser::csrf($h), 'id' => $gid, 'action' => 'invite', 'shown' => [$s2], 'students' => [$s2]]);
    $h = $a->get('admin/group_test.php?id=' . $gid . '&q=ZZ+Staff+Pupil');
    check('the invite list finds students by name, ticked when invited', substr_count($h, 'name="students[]"') >= 2 && str_contains($h, 'checked') && clean($h));

    // ---- sending -------------------------------------------------------------------------------------
    $a->post('admin/group_test.php', ['_csrf' => Browser::csrf($h), 'id' => $gid, 'action' => 'send']);
    $g = GroupTest::find($gid);
    GroupTest::queueInvites($g);   // here, as the web request does not queue example.com addresses
    $mails = (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'group_invite' AND ref LIKE ?", ["group:$gid:invite:%"]);
    $body = (string)Db::value("SELECT body_text FROM mail_queue WHERE kind = 'group_invite' AND ref LIKE ? LIMIT 1", ["group:$gid:invite:%"]);
    check('Send: scheduled, one email each with the link', $g['status'] === 'scheduled' && $mails === 2 && str_contains($body, 'student/group.php?c=' . $g['code']));
    $h = $p->get(GroupTest::path($g));
    check('the invited student sees it: countdown, no invite panel, no question', str_contains($h, 'gt-clock') && !str_contains($h, 'Invite friends') && clean($h));
    $h = $p->get('student/home.php');
    check('and on their dashboard', str_contains($h, 'ZZ staff test ' . $tag) && clean($h));
    $o = new Browser();
    $hh = $o->get('student/login.php');
    $o->post('student/login.php', ['_csrf' => Browser::csrf($hh), 'roll_no' => Student::find($u)['roll_no'], 'password' => 'secret12']);
    $h = $o->get(GroupTest::path($g));
    check('someone not invited cannot join it', str_contains($h, 'students the institute invited') && !str_contains($h, 'Join this test'));

    $h = $a->get('admin/group_test.php?id=' . $gid);
    $a->post('admin/group_test.php', ['_csrf' => Browser::csrf($h), 'id' => $gid, 'action' => 'details', 'title' => 'ZZ staff test ' . $tag,
        'starts' => date('Y-m-d\TH:i', time() + 3 * 3600), 'minutes' => '40']);
    $g = GroupTest::find($gid);
    GroupTest::queueInvites($g);
    check('a new time: saved, ends 40 minutes later, the invited told again', (int)$g['duration_min'] === 40
        && strtotime($g['ends_at']) - strtotime($g['starts_at']) === 2400
        && (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'group_invite' AND ref LIKE ?", ["group:$gid:invite:%"]) === 4);

    // ---- who may -------------------------------------------------------------------------------------
    [$eid, $ed] = staff('editor', 'zz_gt_editor_' . $tag, 'Pw#' . $tag . '2');
    $staffIds[] = $eid;
    $h = $ed->get('admin/group_tests.php');
    check('an editor cannot open it', !str_contains($h, 'Make a group test for your students'));
    $sg = GroupTest::create(['title' => 'ZZ pupils own ' . $tag, 'category' => $exam, 'level' => 'easy', 'count' => 10,
        'starts' => date('Y-m-d\TH:i', time() + 3600)], $u);
    $h = $a->get('admin/group_tests.php?who=student');
    check('tests students made are listed for staff', str_contains($h, 'ZZ pupils own ' . $tag) && clean($h));
    $before = GroupTest::paper($sg);
    $h = $a->get('admin/group_test.php?id=' . (int)$sg['id']);
    $a->post('admin/group_test.php', ['_csrf' => Browser::csrf($h), 'id' => (int)$sg['id'], 'action' => 'swap', 'question' => $before[0]['question_id']]);
    check('but staff cannot change them', GroupTest::paper($sg) === $before && !str_contains($h, '>Swap<'));
    Db::run('DELETE FROM group_tests WHERE id = ?', [(int)$sg['id']]);

    // ---- results -------------------------------------------------------------------------------------
    Db::run('UPDATE group_tests SET starts_at = NOW() - INTERVAL 1 MINUTE, ends_at = NOW() + INTERVAL 39 MINUTE WHERE id = ?', [$gid]);
    $g = GroupTest::find($gid);
    $h = $p->get('student/instructions.php?mode=group&g=' . $g['code']);
    $p->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'group', 'g' => $g['code'], 'ui_mode' => 'modern']);
    $att = (int)Db::value("SELECT id FROM quiz_attempts WHERE student_id = ? AND group_test_id = ?", [$s1, $gid]);
    check('the invited student starts it at the time', $att > 0);
    $h = $a->get('admin/group_test.php?id=' . $gid);
    check('live: staff see who is sitting it, and can no longer change it', str_contains($h, 'Sitting it') && !str_contains($h, '>Swap<') && clean($h));
    Attempt::submit($att);
    Db::run('UPDATE group_tests SET starts_at = NOW() - INTERVAL 50 MINUTE, ends_at = NOW() - INTERVAL 5 MINUTE WHERE id = ?', [$gid]);
    $h = $a->get('admin/group_test.php?id=' . $gid);
    check('over: results with full names, the one who sat first, the other "Did not sit"', str_contains($h, 'Results') && str_contains($h, 'ZZ Staff Pupil One')
        && str_contains($h, 'Did not sit') && str_contains($h, 'attempt_view.php?id=' . $att) && clean($h));
    $h = $a->get('admin/attempts.php?q=ZZ+Staff+Pupil');
    check('the Attempts list names the group test', str_contains($h, 'ZZ staff test ' . $tag) && clean($h));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($gid) {
        Db::run('DELETE FROM group_tests WHERE id = ?', [$gid]);
    }
    Db::run('DELETE FROM group_tests WHERE title = ?', ['ZZ pupils own ' . $tag]);
    foreach ($ids as $id) {
        foreach (Db::all('SELECT id FROM quiz_attempts WHERE student_id = ?', [$id]) as $r) {
            Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [(int)$r['id']]);
            Db::run('DELETE FROM quiz_attempts WHERE id = ?', [(int)$r['id']]);
        }
        foreach (['student_logins', 'student_sessions', 'consents'] as $t) {
            Db::run("DELETE FROM $t WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    foreach ($staffIds as $sid) {
        Db::run('DELETE FROM admin_users WHERE id = ?', [$sid]);
    }
    Db::run('DELETE FROM mail_queue WHERE to_email LIKE ?', ["zz.sp_.$tag@example.com"]);
    set_setting('site_address', (string)$keepAddress);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
