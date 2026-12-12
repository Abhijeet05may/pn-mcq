<?php
// A guest's result link (migration 022, lib/ResultLink.php, r.php): made
// once per guest paper, emailed once, opened only with the name and the
// email or mobile on the paper, locked after five wrong tries, deleted by
// the guest, and kept out of the 24-month clean-up while it lives.
//     php tools/test_result_link.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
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
function token_of(string $url): string { parse_str((string)parse_url($url, PHP_URL_QUERY), $q); return (string)($q['t'] ?? ''); }

$tag = substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 6);
$phone = '98' . random_int(10000000, 99999999);
$email = "zz.link.$tag@example.com";
$keep = ['guest_verify', 'show_result_to_student', 'mail_driver', 'site_address', 'student_login'];
$before = [];
foreach ($keep as $k) { $before[$k] = get_setting($k); }
set_setting('guest_verify', 'off');
set_setting('student_login', 'optional');
set_setting('show_result_to_student', '1');
set_setting('mail_driver', 'file');
set_setting('site_address', '');
Notify::$allowExampleDomains = true;
$made = [];
$consent = Db::insert('consents', ['name' => "ZZ Link $tag", 'context' => 'guest', 'version' => Privacy::VERSION, 'age_basis' => 'adult', 'ip_address' => '127.0.0.1']);
$guest = static function (array $over = []) use (&$made, $tag, $phone, $email, $consent): array {
    $id = Db::insert('quiz_attempts', $over + ['student_name' => "Zz Link $tag", 'phone' => $phone, 'email' => $email, 'consent_id' => $consent,
        'mode' => 'practice', 'status' => 'submitted', 'score' => 8, 'max_score' => 12, 'total_questions' => 3, 'submitted_at' => date('Y-m-d H:i:s'),
        'pattern_id' => (int)Db::value("SELECT id FROM exam_patterns WHERE mode = 'practice' LIMIT 1"),
        'chapter_id' => (int)Db::value('SELECT id FROM chapters WHERE is_visible = 1 LIMIT 1')]);
    $made[] = $id;
    return Attempt::find($id);
};

try {
    // ---- which papers get one --------------------------------------------------------
    $a = $guest();
    $url = ResultLink::ensure($a);
    check('a guest paper gets a link', $url !== null && str_contains($url, '/r.php?t='), (string)$url);
    check('asked again, the same link', ResultLink::ensure($a) === $url && (int)Db::value('SELECT COUNT(*) FROM result_links WHERE attempt_id = ?', [$a['id']]) === 1);
    $row = Db::one('SELECT * FROM result_links WHERE attempt_id = ?', [$a['id']]);
    check('the database holds no readable token', !str_contains($row['token_hash'] . $row['token_enc'], token_of($url)) && $row['token_hash'] === hash('sha256', token_of($url)));
    check('emailed once, with the link', (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE kind = 'result_link' AND ref = ?", ['result:' . $a['id']]) === 1
        && str_contains((string)Db::value("SELECT body_text FROM mail_queue WHERE ref = ?", ['result:' . $a['id']]), token_of($url)));
    $sid = Student::save(0, ['roll_no' => 'ZZL' . strtoupper($tag), 'name' => 'ZZ Link Account', 'is_active' => 1], 'secret1');
    check('an account\'s paper gets none', ResultLink::ensure($guest(['student_id' => $sid])) === null);
    check('a running paper gets none', ResultLink::ensure($guest(['status' => 'in_progress'])) === null);
    check('a name-only guest gets none', ResultLink::ensure($guest(['phone' => null, 'email' => null])) === null);
    set_setting('show_result_to_student', '0');
    check('none while the institute hides results', ResultLink::ensure($guest()) === null);
    set_setting('show_result_to_student', '1');

    // ---- opening it -------------------------------------------------------------------
    $t = token_of($url);
    $b = new Browser();
    $h = $b->get('r.php?t=' . $t);
    check('the link asks for the details', str_contains($h, 'Open your result') && str_contains($h, 'name="contact"') && clean($h));
    check('the link page sends no referrer', str_contains($h, 'name="referrer" content="no-referrer"'));
    $b->post('r.php?t=' . $t, ['_csrf' => Browser::csrf($h), 't' => $t, 'name' => "Zz Link $tag", 'contact' => '9000000000']);
    check('a wrong mobile is refused and counted', $b->location === '' && (int)Db::value('SELECT fail_count FROM result_links WHERE attempt_id = ?', [$a['id']]) === 1);
    $h = $b->get('r.php?t=' . $t);
    $b->post('r.php?t=' . $t, ['_csrf' => Browser::csrf($h), 't' => $t, 'name' => "  zz   LINK $tag ", 'contact' => '+91 ' . substr($phone, 0, 5) . ' ' . substr($phone, 5)]);
    check('the right name and mobile open it (case, spaces and +91 forgiven)', str_contains($b->location, 'guest/result.php'), $b->location);
    $h = $b->get('student/result.php');
    check('the result page shows the paper and the link box', str_contains($h, 'Your score') && str_contains($h, 'Keep this result') && str_contains($h, 'r.php?t=' . $t) && clean($h),
        json_encode(['score' => str_contains($h, 'Your score'), 'box' => str_contains($h, 'Keep this result'), 'tok' => str_contains($h, 'r.php?t=' . $t), 'clean' => clean($h), 'url' => $url]));
    check('the open is counted', (int)Db::value('SELECT open_count FROM result_links WHERE attempt_id = ?', [$a['id']]) === 1);
    $c = new Browser();
    $h = $c->get('r.php?t=' . $t);
    $c->post('r.php?t=' . $t, ['_csrf' => Browser::csrf($h), 't' => $t, 'name' => "Zz Link $tag", 'contact' => strtoupper($email)]);
    check('the email works as well', str_contains($c->location, 'guest/result.php'));
    $h = $c->get('r.php?t=' . substr($t, 0, -3) . 'xyz');
    check('a changed token opens nothing', str_contains($h, 'does not open a result'));

    // ---- guests closed (sign-in required): the link still opens its result -----------------
    // Opened by mobile, with guests' email codes required: the link proved
    // the details, so the result still opens (it went to the form before 2.12.2).
    set_setting('guest_verify', 'email');
    $v = new Browser();
    $h = $v->get('r.php?t=' . $t);
    $v->post('r.php?t=' . $t, ['_csrf' => Browser::csrf($h), 't' => $t, 'name' => "Zz Link $tag", 'contact' => $phone]);
    $h = $v->get('student/result.php');
    check('opened by mobile with email codes required, the result opens', str_contains($h, 'Your score') && clean($h), $v->status . ' ' . $v->location);
    $v->get('student/select.php');
    check('but a test still needs the email code', str_contains($v->location, 'info.php'), $v->location);

    set_setting('student_login', 'required');
    $g = new Browser();
    $h = $g->get('r.php?t=' . $t);
    $g->post('r.php?t=' . $t, ['_csrf' => Browser::csrf($h), 't' => $t, 'name' => "Zz Link $tag", 'contact' => $phone]);
    $h = $g->get('student/result.php');
    check('with guests closed, the link still opens the result', str_contains($h, 'Your score') && clean($h), $g->status . ' ' . $g->location);
    check('and offers no "Another test"', !str_contains($h, '>Another test<'));
    $g->get('student/select.php');
    check('but no other student page', str_contains($g->location, 'login.php'), $g->location);
    $h = $g->get('student/result.php');
    check('and the result opens again after that', str_contains($h, 'Your score'));
    $n = new Browser();
    $n->get('student/info.php');
    check('the guest form sends to sign-in', str_contains($n->location, 'login.php'), $n->location);
    set_setting('student_login', 'optional');
    set_setting('guest_verify', 'off');

    // ---- the lock ---------------------------------------------------------------------
    $d = new Browser();
    for ($i = 0; $i < ResultLink::MAX_FAILS; $i++) {
        $h = $d->get('r.php?t=' . $t);
        $d->post('r.php?t=' . $t, ['_csrf' => Browser::csrf($h), 't' => $t, 'name' => 'Somebody', 'contact' => $email]);
    }
    $h = $d->get('r.php?t=' . $t);
    $d->post('r.php?t=' . $t, ['_csrf' => Browser::csrf($h), 't' => $t, 'name' => "Zz Link $tag", 'contact' => $email]);
    check('five wrong tries lock it, even against the right details', $d->location === '' && ResultLink::lockedMinutes(Db::one('SELECT * FROM result_links WHERE attempt_id = ?', [$a['id']])) > 0);
    Db::run('UPDATE result_links SET locked_until = NULL, fail_count = 0 WHERE attempt_id = ?', [$a['id']]);

    // ---- the 24-month clean-up ------------------------------------------------------------
    Db::run('UPDATE quiz_attempts SET started_at = NOW() - INTERVAL ? MONTH WHERE id IN (' . implode(',', $made) . ')', [Privacy::GUEST_MONTHS + 1]);
    $cut = date('Y-m-d H:i:s', strtotime('-' . Privacy::GUEST_MONTHS . ' months'));
    check('a guest with a live link is kept by the clean-up', !in_array('p:' . $phone, Guest::staleKeys($cut, 100000), true));

    // ---- deleting their own details ----------------------------------------------------------
    $h = $b->get('student/result.php');
    $b->post('r.php', ['_csrf' => Browser::csrf($h), 'action' => 'forget']);
    $forgetTo = $b->location;
    $after = Attempt::find((int)$a['id']);
    check('"Delete my details" removes who sat the papers, keeps the marks', $after['student_name'] === Guest::FORGOTTEN_NAME && $after['phone'] === null && (float)$after['score'] === 8.0);
    check('their links stop opening', Db::value('SELECT revoked_at FROM result_links WHERE attempt_id = ?', [$a['id']]) !== null
        && str_contains($b->get('r.php?t=' . $t), 'does not open a result'));
    check('and the guest is signed out', str_contains($forgetTo, 'student/info.php') && !str_contains($b->get('student/result.php'), 'Your score'), $forgetTo);
    check('their queued emails are gone', !Db::value('SELECT 1 FROM mail_queue WHERE to_email = ?', [$email]));

    // ---- staff deleting a guest also ends the link ---------------------------------------------
    $other = $guest(['phone' => '97' . random_int(10000000, 99999999), 'email' => null]);
    $u2 = ResultLink::ensure($other);
    Guest::forget('p:' . $other['phone']);
    check('staff "Delete details" ends the guest\'s link', $u2 !== null && ResultLink::find(token_of($u2)) === null);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($made) {
        Db::run('DELETE FROM result_links WHERE attempt_id IN (' . implode(',', $made) . ')');
        Db::run("DELETE FROM mail_queue WHERE ref IN ('result:" . implode("','result:", $made) . "')");
        Db::run('DELETE FROM quiz_attempts WHERE id IN (' . implode(',', $made) . ')');
    }
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$email]);
    Db::run('DELETE FROM consents WHERE id = ?', [$consent]);
    if (!empty($sid)) Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    foreach ($before as $k => $v) { $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, (string)$v); }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
