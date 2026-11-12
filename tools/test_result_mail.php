<?php
// The result by email after every paper (Attempt::submit -> mailResult):
// an account gets "test_result", a guest gets their result link with the
// score; once per paper; not while results are hidden; not when stopped.
// Mail driver "file"; every setting put back.
//     php tools/test_result_mail.php
require __DIR__ . '/../config/config.php';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }

$tag = substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 6);
$keep = ['mail_driver', 'site_address', 'show_result_to_student'];
$before = [];
foreach ($keep as $k) { $before[$k] = get_setting($k); }
set_setting('mail_driver', 'file');
set_setting('site_address', 'https://site.example.com');
set_setting('show_result_to_student', '1');
Notify::$allowExampleDomains = true;
$acc = "zz.res.$tag@example.com";
$gst = "zz.gst.$tag@example.com";
$cat = 'IIT-JEE Mains';
$pattern = Pattern::resolvePracticePattern($cat);
$chap = (int)Db::value("SELECT c.id FROM chapters c JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1 WHERE c.category = ? GROUP BY c.id HAVING COUNT(*) > 30 LIMIT 1", [$cat]);
$made = [];
$sid = Student::save(0, ['roll_no' => 'ZZR' . strtoupper($tag), 'name' => 'ZZ Result', 'email' => $acc, 'is_active' => 1], 'secret1');
$sid2 = Student::save(0, ['roll_no' => 'ZZS' . strtoupper($tag), 'name' => 'ZZ No Mail', 'is_active' => 1], 'secret1');
$paper = static function (array $who) use (&$made, $pattern, $chap, $cat): array {
    $id = Attempt::start($who, 'practice', (int)$pattern['id'], [$chap], $cat, 'mixed', 10);
    $made[] = $id;
    Attempt::submit($id);
    return Attempt::find($id);
};
$mails = static fn(string $to, string $kind): array => Db::all('SELECT * FROM mail_queue WHERE to_email = ? AND kind = ?', [$to, $kind]);

try {
    $a = $paper(['id' => $sid, 'name' => 'ZZ Result', 'phone' => '', 'email' => $acc]);
    $m = $mails($acc, 'test_result');
    check('an account gets its result by email', count($m) === 1 && $m[0]['ref'] === 'result:' . $a['id']);
    check('the email gives the score and links to the dashboard', str_contains($m[0]['body_text'], 'You scored ' . rtrim(rtrim(number_format((float)$a['score'], 2, '.', ''), '0'), '.') . ' out of')
        && str_contains($m[0]['body_text'], 'https://site.example.com/student/home.php') && str_contains($m[0]['body_text'], 'unsubscribe.php'), $m[0]['body_text']);
    Attempt::submit((int)$a['id']);
    check('submitting again sends nothing more', count($mails($acc, 'test_result')) === 1);
    Notify::stop($acc, 'test_result');
    $paper(['id' => $sid, 'name' => 'ZZ Result', 'phone' => '', 'email' => $acc]);
    check('a student who stopped them gets none', count($mails($acc, 'test_result')) === 1);
    Notify::resume($acc, 'test_result');
    set_setting('show_result_to_student', '0');
    $paper(['id' => $sid, 'name' => 'ZZ Result', 'phone' => '', 'email' => $acc]);
    check('none while the institute hides results', count($mails($acc, 'test_result')) === 1);
    set_setting('show_result_to_student', '1');
    $paper(['id' => $sid2, 'name' => 'ZZ No Mail', 'phone' => '', 'email' => '']);
    check('an account with no email: nothing queued, the paper still closes', Attempt::find(end($made))['status'] === 'submitted');

    $g = $paper(['name' => 'Zz Guest Mail', 'phone' => '9' . random_int(600000000, 999999999), 'email' => $gst]);
    $gm = $mails($gst, 'result_link');
    check('a guest gets one email: the score and their result link', count($gm) === 1 && str_contains($gm[0]['body_text'], 'You scored')
        && str_contains($gm[0]['body_text'], '/r.php?t=') && !$mails($gst, 'test_result'));
    check('and the link exists for the result page to show', (bool)Db::value('SELECT 1 FROM result_links WHERE attempt_id = ? AND revoked_at IS NULL', [$g['id']]));

    set_setting('site_address', '');
    $paper(['id' => $sid, 'name' => 'ZZ Result', 'phone' => '', 'email' => $acc]);
    check('from the command line with no site address, nothing (the link would be wrong)', count($mails($acc, 'test_result')) === 1);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($made as $id) {
        Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [$id]);
        Db::run('DELETE FROM attempt_questions WHERE attempt_id = ?', [$id]);
        Db::run('DELETE FROM result_links WHERE attempt_id = ?', [$id]);
        Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM mail_queue WHERE to_email IN (?, ?)', [$acc, $gst]);
    Db::run('DELETE FROM mail_optouts WHERE email IN (?, ?)', [$acc, $gst]);
    Db::run('DELETE FROM students WHERE id IN (?, ?)', [$sid, $sid2]);
    foreach ($before as $k => $v) { $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, (string)$v); }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
