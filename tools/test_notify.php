<?php
// Emails with news (migration 021, lib/Notify.php): the queue, the stop
// list and its signed link, sending and retrying, the news itself (doubt
// answered, mock opened, staff summary, welcome), the Profile switches,
// erasure and retention. The mail driver is "file" for the whole run, so
// nothing leaves this machine; every setting is put back.
//     php tools/test_notify.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public int $status = 0;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        if ($f !== null) { $f = captcha_add($this->jar, $p, $f); }
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $raw = (string)curl_exec($c);
        $this->status = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        curl_close($c);
        return $raw;
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }
function queued(string $email, ?string $kind = null): int
{
    return (int)Db::value('SELECT COUNT(*) FROM mail_queue WHERE to_email = ?' . ($kind ? ' AND kind = ?' : ''), $kind ? [$email, $kind] : [$email]);
}

$tag = substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 6);
$keep = ['mail_driver', 'staff_digest_to', 'last_staff_digest', 'site_address', 'last_mail_run_at'];
$before = [];
foreach ($keep as $k) { $before[$k] = get_setting($k); }
set_setting('mail_driver', 'file');
set_setting('site_address', 'https://site.example.com');
Notify::$allowExampleDomains = true;
$mailA = "zz.a.$tag@example.com";
$mailB = "zz.b.$tag@example.com";
$made = ['students' => [], 'patterns' => [], 'batches' => [], 'doubts' => []];
$pw = 'secret' . $tag;

try {
    // ---- the queue and the stop list -----------------------------------------------
    Notify::$allowExampleDomains = false;
    check('an example.com address is never queued by default', Notify::queue($mailA, 'mock_open', 'x', ['y']) === false);
    Notify::$allowExampleDomains = true;
    check('a bad address or unknown kind is refused', !Notify::queue('nobody', 'mock_open', 'x', ['y']) && !Notify::queue($mailA, 'no_such_kind', 'x', ['y']));
    check('queued once', Notify::queue($mailA, 'mock_open', 'Hello', ['Line one', 'Line <two> & three'], ['Open', 'https://site.example.com/x'], "ref:$tag"));
    check('the same news is not queued twice', !Notify::queue($mailA, 'mock_open', 'Hello', ['again'], null, "ref:$tag") && queued($mailA) === 1);
    $row = Db::one('SELECT * FROM mail_queue WHERE to_email = ?', [$mailA]);
    check('the HTML copy escapes what it is given', str_contains($row['body_html'], 'Line &lt;two&gt; &amp; three') && !str_contains($row['body_html'], '<two>'));
    check('an optional email carries its stop link on the saved site address', str_contains($row['body_text'], 'https://site.example.com/unsubscribe.php?e=') && str_contains($row['body_html'], 'Stop these emails'));
    Notify::stop($mailA, 'doubt_answered');
    check('a stopped kind is not queued', !Notify::queue($mailA, 'doubt_answered', 'x', ['y'], null, "d:$tag"));
    check('other kinds still are', Notify::queue($mailA, 'mock_open', 'x', ['y'], null, "ref2:$tag"));
    Notify::stop($mailA, Notify::ALL);
    check('"all" stops every optional kind', !Notify::queue($mailA, 'mock_open', 'x', ['y'], null, "ref3:$tag") && Notify::stopped($mailA, 'mock_open'));
    check('an essential email ignores the stop list and has no stop link', Notify::queue($mailA, 'welcome', 'Welcome', ['Hi'], null, "w:$tag")
        && !str_contains((string)Db::value("SELECT body_text FROM mail_queue WHERE to_email = ? AND kind = 'welcome'", [$mailA]), 'unsubscribe'));
    Notify::stop($mailA, 'welcome');
    check('an essential kind cannot be put on the stop list', !Db::value("SELECT 1 FROM mail_optouts WHERE email = ? AND kind = 'welcome'", [$mailA]));
    Notify::resume($mailA, Notify::ALL);
    Notify::resume($mailA, 'doubt_answered');
    check('resume takes it off', !Notify::stopped($mailA, 'doubt_answered') && !Notify::stopped($mailA, 'mock_open'));

    // ---- the stop page ---------------------------------------------------------------
    $b = new Browser();
    $url = 'unsubscribe.php?' . http_build_query(['e' => $mailB, 'k' => 'mock_open', 't' => Notify::token($mailB, 'mock_open')]);
    $h = $b->get($url);
    check('the link opens a question, and changes nothing yet', str_contains($h, 'Stop emails to') && !Notify::stopped($mailB, 'mock_open') && clean($h));
    check('the address is half hidden on the page', str_contains($h, 'z•••@example.com') && !str_contains($h, ">$mailB<"));
    $b->post($url, ['_csrf' => Browser::csrf($h), 'what' => 'stop']);
    check('pressing the button stops that kind', Notify::stopped($mailB, 'mock_open') && !Notify::stopped($mailB, 'doubt_answered'));
    $h = $b->get($url);
    $b->post($url, ['_csrf' => Browser::csrf($h), 'what' => 'resume']);
    check('"Send them again" undoes it', !Notify::stopped($mailB, 'mock_open'));
    $h = $b->get($url);
    $b->post($url, ['_csrf' => Browser::csrf($h), 'what' => 'stop', 'all' => '1']);
    check('the box stops every optional email', Notify::stopped($mailB, 'doubt_answered'));
    Notify::resume($mailB, Notify::ALL);
    $bad = 'unsubscribe.php?' . http_build_query(['e' => $mailA, 'k' => 'mock_open', 't' => Notify::token($mailB, 'mock_open')]);
    $h = $b->get($bad);
    $b->post($bad, ['_csrf' => Browser::csrf($h), 'what' => 'stop']);
    check('a link signed for someone else stops nothing', str_contains($h, 'not complete') && !Notify::stopped($mailA, 'mock_open'));

    // ---- sending ----------------------------------------------------------------------
    Db::run("UPDATE mail_queue SET send_after = NOW() - INTERVAL 1 MINUTE WHERE to_email = ?", [$mailA]);
    Db::insert('mail_queue', ['to_email' => "broken $tag", 'kind' => 'mock_open', 'ref' => "bad:$tag", 'subject' => 'x', 'body_text' => 'x']);
    $r = Notify::sendDue(500);
    $sentA = (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE to_email = ? AND status = 'sent'", [$mailA]);
    check('due emails are sent (file driver)', $sentA === queued($mailA) && $r['sent'] >= $sentA, json_encode($r));
    $broken = Db::one('SELECT * FROM mail_queue WHERE ref = ?', ["bad:$tag"]);
    check('a failure waits and is tried again later', $broken['status'] === 'queued' && (int)$broken['tries'] === 1 && strtotime($broken['send_after']) > time() + 600 && $broken['last_error'] !== null);
    Db::run('UPDATE mail_queue SET tries = 2, send_after = NOW() WHERE ref = ?', ["bad:$tag"]);
    Notify::sendDue(500);
    check('the third failure gives up', Db::value('SELECT status FROM mail_queue WHERE ref = ?', ["bad:$tag"]) === 'failed');
    $out = glob(Mailer::outboxDir() . '/*') ?: [];
    $found = false;
    foreach ($out as $f) { if (str_contains((string)file_get_contents($f), $mailA)) { $found = true; @unlink($f); } }
    check('the message reached the outbox', $found);
    check('the run is recorded', get_setting('last_mail_run_at') !== null && Notify::status()['failed'] >= 1);

    // ---- the news ----------------------------------------------------------------------
    $sid = Student::save(0, ['roll_no' => 'ZZN' . strtoupper($tag), 'name' => 'ZZ Notify', 'email' => $mailB, 'is_active' => 1], $pw);
    $made['students'][] = $sid;
    consent_ok($sid);
    $qid = (int)Db::value('SELECT id FROM questions WHERE is_active = 1 LIMIT 1');
    $did = Db::insert('doubts', ['student_id' => $sid, 'question_id' => $qid, 'body' => 'Why?', 'reply' => 'Because of energy.', 'status' => 'answered', 'replied_by' => 'Teacher', 'replied_at' => date('Y-m-d H:i:s')]);
    $made['doubts'][] = $did;
    check('a reply to a doubt is emailed once', Notify::doubtAnswered($did) && !Notify::doubtAnswered($did) && queued($mailB, 'doubt_answered') === 1);
    check('the email quotes the reply and links to Doubts', str_contains((string)Db::value("SELECT body_text FROM mail_queue WHERE to_email = ? AND kind = 'doubt_answered'", [$mailB]), 'Because of energy.')
        && str_contains((string)Db::value("SELECT body_text FROM mail_queue WHERE to_email = ? AND kind = 'doubt_answered'", [$mailB]), 'https://site.example.com/student/doubts.php'));
    check('welcome, once', Notify::welcome($sid) && !Notify::welcome($sid));

    $bid = Db::insert('batches', ['name' => 'ZZ batch ' . $tag]);
    $made['batches'][] = $bid;
    $sid2 = Student::save(0, ['roll_no' => 'ZZM' . strtoupper($tag), 'name' => 'ZZ Batch', 'email' => $mailA, 'batch_id' => $bid, 'is_active' => 1], $pw);
    $made['students'][] = $sid2;
    $open = Db::insert('exam_patterns', ['name' => 'ZZ open ' . $tag, 'code' => 'zz_o_' . $tag, 'mode' => 'mock', 'duration_min' => 60, 'is_active' => 1, 'opens_at' => date('Y-m-d H:i:s', time() - 3600)]);
    $only = Db::insert('exam_patterns', ['name' => 'ZZ batch only ' . $tag, 'code' => 'zz_b_' . $tag, 'mode' => 'mock', 'duration_min' => 60, 'is_active' => 1, 'opens_at' => date('Y-m-d H:i:s', time() - 60)]);
    $later = Db::insert('exam_patterns', ['name' => 'ZZ later ' . $tag, 'code' => 'zz_l_' . $tag, 'mode' => 'mock', 'duration_min' => 60, 'is_active' => 1, 'opens_at' => date('Y-m-d H:i:s', time() + 86400)]);
    $made['patterns'] = [$open, $only, $later];
    Db::insert('pattern_batches', ['pattern_id' => $only, 'batch_id' => $bid]);
    Notify::queueMockOpenings();
    Notify::queueMockOpenings();
    check('an opened paper: every student hears once', (int)Db::value('SELECT COUNT(*) FROM mail_queue WHERE ref = ? AND to_email IN (?, ?)', ["mock:$open", $mailA, $mailB]) === 2);
    check('a batch paper: only its batch hears', (int)Db::value('SELECT COUNT(*) FROM mail_queue WHERE ref = ?', ["mock:$only"]) === 1
        && Db::value('SELECT to_email FROM mail_queue WHERE ref = ?', ["mock:$only"]) === $mailA);
    check('a paper not open yet: nobody hears', !Db::value('SELECT 1 FROM mail_queue WHERE ref = ?', ["mock:$later"]));

    set_setting('staff_digest_to', "zz.staff.$tag@example.com");
    set_setting('last_staff_digest', '');
    $Db9 = strtotime('today 09:00');
    Db::update('doubts', ['status' => 'open'], 'id = ?', [$did]);
    check('no summary before 8', !Notify::queueStaffDigest(strtotime('today 07:00')));
    check('the morning summary is queued', Notify::queueStaffDigest($Db9) && str_contains((string)Db::value('SELECT body_text FROM mail_queue WHERE to_email = ?', ["zz.staff.$tag@example.com"]), 'Doubts waiting'));
    check('once a day', !Notify::queueStaffDigest($Db9 + 3600));

    // ---- the Profile switches ------------------------------------------------------------
    $s = new Browser();
    $h = $s->get('student/login.php');
    $s->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => 'ZZN' . strtoupper($tag), 'password' => $pw]);
    $h = $s->get('student/profile.php');
    check('the Profile shows the email switches, on', str_contains($h, 'name="mail[]" value="doubt_answered" checked') && str_contains($h, 'name="mail[]" value="mock_open" checked') && clean($h));
    $s->post('student/profile.php', ['_csrf' => Browser::csrf($h), 'action' => 'emails', 'mail' => ['mock_open']]);
    check('unticking stops that kind only', Notify::stopped($mailB, 'doubt_answered') && !Notify::stopped($mailB, 'mock_open'));
    $h = $s->get('student/profile.php');
    check('and the Profile shows it off', str_contains($h, 'name="mail[]" value="doubt_answered" >') || !str_contains($h, 'value="doubt_answered" checked'));

    // ---- erasure, retention, the web ----------------------------------------------------------
    MyData::erase($sid);
    check('deleting the account removes its emails and stop list', queued($mailB) === 0 && !Db::value('SELECT 1 FROM mail_optouts WHERE email = ?', [$mailB]));
    Db::run('UPDATE mail_queue SET created_at = NOW() - INTERVAL ? DAY WHERE to_email = ?', [Privacy::MAIL_DAYS + 1, $mailA]);
    Retention::run();
    check('retention removes copies older than ' . Privacy::MAIL_DAYS . ' days', queued($mailA) === 0);
    $b->get('cron/mail.php');
    check('the cron script cannot be run from a browser', in_array($b->status, [403, 404], true), (string)$b->status);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run('DELETE FROM mail_queue WHERE to_email LIKE ? OR ref LIKE ? OR ref IN (' . implode(',', array_map('intval', array_merge([0], $made['patterns']))) . ')',
        ["%.$tag@example.com", "%:$tag"]);
    Db::run("DELETE FROM mail_queue WHERE ref LIKE 'mock:%' AND ref IN ('mock:" . implode("','mock:", array_map('intval', array_merge([0], $made['patterns']))) . "')");
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', ["broken $tag"]);
    Db::run('DELETE FROM mail_optouts WHERE email LIKE ?', ["%.$tag@example.com"]);
    foreach ($made['doubts'] as $id) Db::run('DELETE FROM doubts WHERE id = ?', [$id]);
    foreach ($made['patterns'] as $id) { Db::run('DELETE FROM pattern_batches WHERE pattern_id = ?', [$id]); Db::run('DELETE FROM exam_patterns WHERE id = ?', [$id]); }
    foreach ($made['students'] as $id) { Db::run('DELETE FROM student_logins WHERE student_id = ?', [$id]); Db::run('DELETE FROM consents WHERE student_id = ?', [$id]); Db::run('DELETE FROM students WHERE id = ?', [$id]); }
    foreach ($made['batches'] as $id) Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    foreach ($before as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, (string)$v);
    }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
