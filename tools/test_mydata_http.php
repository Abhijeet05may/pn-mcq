<?php
// A student's rights over their own data (lib/MyData.php, the profile's
// "My data"): correcting the name and mobile under the same rules as the
// forms, downloading everything kept (and no answer key), and deleting
// the account: identity, doubts, notebook and sign-ins gone, agreement
// withdrawn, marks kept unnamed, no way back in. Cleans up.
//
//     php tools/test_mydata_http.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';

$base = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . substr($detail, 0, 300)) . "\n";
}
function http(string $jar, string $path, ?array $post = null): array
{
    global $base;
    if ($post !== null) { $post = captcha_add($jar, $path, $post); }
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($ch);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $hs), $m);
    return ['code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'loc' => $m[1] ?? '', 'head' => substr($raw, 0, $hs), 'body' => substr($raw, $hs)];
}
function csrf(string $html): string
{
    return preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) ? $m[1] : '';
}

$tag = strtoupper(bin2hex(random_bytes(3)));
$roll = 'ZZMD' . $tag;
$email = strtolower("zz.md.$tag@example.com");
$saved = ['student_login' => get_setting('student_login')];
set_setting('student_login', 'optional');
$sid = Db::insert('students', ['roll_no' => $roll, 'name' => 'ZZ Mydata', 'email' => $email, 'phone' => '9811111111',
    'phone_verified_at' => date('Y-m-d H:i:s'), 'password_hash' => password_hash('md-pass-123', PASSWORD_DEFAULT)]);
Consent::record(['student_id' => $sid, 'name' => 'ZZ Mydata', 'email' => $email], 'account', ['age' => 'guardian', 'guardian' => 'zz.parent@example.com']);
$q = Db::one('SELECT id, correct_options FROM questions WHERE is_active = 1 AND correct_options IS NOT NULL LIMIT 1');
$aid = Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => 'ZZ Mydata', 'email' => $email, 'phone' => '9811111111',
    'ip_address' => '10.1.2.3', 'mode' => 'practice', 'status' => 'submitted', 'submitted_at' => date('Y-m-d H:i:s'), 'score' => 4, 'max_score' => 4, 'total_questions' => 1]);
Db::insert('attempt_answers', ['attempt_id' => $aid, 'question_id' => (int)$q['id'], 'answer_value' => '2', 'marks_awarded' => 4, 'result' => 'correct']);
Db::insert('doubts', ['student_id' => $sid, 'question_id' => (int)$q['id'], 'attempt_id' => $aid, 'body' => 'ZZ why is it so']);
Db::run('INSERT INTO student_questions (student_id, question_id, bookmarked) VALUES (?, ?, 1)', [$sid, (int)$q['id']]);
$jar = (string)tempnam(sys_get_temp_dir(), 'm');

try {
    $l = http($jar, 'student/login.php')['body'];
    http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => $roll, 'password' => 'md-pass-123']);
    $p = http($jar, 'student/profile.php');
    check('the profile offers My data', $p['code'] === 200 && str_contains($p['body'], 'Download my data') && str_contains($p['body'], 'Delete my account'));

    $r = http($jar, 'student/profile.php', ['_csrf' => csrf($p['body']), 'action' => 'details', 'name' => 'ZZ 123', 'phone' => '9811111111']);
    check('a name with digits is refused', str_contains($r['body'], 'letters and spaces only') && Db::value('SELECT name FROM students WHERE id = ?', [$sid]) === 'ZZ Mydata');
    $r = http($jar, 'student/profile.php', ['_csrf' => csrf($r['body']), 'action' => 'details', 'name' => 'ZZ Mydata New', 'phone' => '98111']);
    check('a short mobile is refused', str_contains($r['body'], 'all 10 digits'));
    $r = http($jar, 'student/profile.php', ['_csrf' => csrf($r['body']), 'action' => 'details', 'name' => '  ZZ   Mydata New ', 'phone' => '9822222222']);
    $row = Db::one('SELECT * FROM students WHERE id = ?', [$sid]);
    check('name and mobile are corrected', str_contains($r['loc'], 'profile.php') && $row['name'] === 'ZZ Mydata New' && $row['phone'] === '9822222222');
    check('a changed mobile is no longer marked confirmed', $row['phone_verified_at'] === null);

    $p = http($jar, 'student/profile.php');
    $d = http($jar, 'student/profile.php', ['_csrf' => csrf($p['body']), 'action' => 'download']);
    $j = json_decode($d['body'], true);
    check('the download is a JSON file', str_contains($d['head'], 'application/json') && str_contains($d['head'], 'attachment') && is_array($j));
    check('it holds the account, agreements, tests with answers, doubts and notebook',
        ($j['account']['name'] ?? '') === 'ZZ Mydata New' && count($j['agreements'] ?? []) === 1 && ($j['tests'][0]['answers'][0]['your_answer'] ?? '') === '2'
        && ($j['doubts'][0]['your_question'] ?? '') === 'ZZ why is it so' && count($j['notebook'] ?? []) === 1 && count($j['sign_ins'] ?? []) >= 1);
    // ("password" itself appears: it is how a sign-in was made.)
    $hits = array_filter(['correct_options', 'numerical_answer', 'password_hash', '$2y$', 'google_sub'], fn($w) => str_contains($d['body'], $w));
    check('it never holds the answer key or a password', !$hits,
        implode(',', $hits) . ' @ ' . substr($d['body'], max(0, (int)strpos($d['body'], (string)reset($hits)) - 100), 200));

    $p = http($jar, 'student/profile.php');
    $r = http($jar, 'student/profile.php', ['_csrf' => csrf($p['body']), 'action' => 'erase', 'understood' => '1', 'confirm' => 'delete']);
    check('deleting needs DELETE typed exactly', str_contains($r['body'], 'type DELETE') && (int)Db::value('SELECT is_active FROM students WHERE id = ?', [$sid]) === 1);
    $r = http($jar, 'student/profile.php', ['_csrf' => csrf($r['body']), 'action' => 'erase', 'understood' => '1', 'confirm' => 'DELETE']);
    $row = Db::one('SELECT * FROM students WHERE id = ?', [$sid]);
    check('the account loses its identity', $row['name'] === MyData::DELETED_NAME && $row['email'] === null && $row['phone'] === null
        && $row['roll_no'] === 'DEL-' . $sid && (int)$row['is_active'] === 0 && $row['deleted_at'] !== null);
    $a = Db::one('SELECT * FROM quiz_attempts WHERE id = ?', [$aid]);
    check('its marks stay, unnamed', (float)$a['score'] === 4.0 && $a['student_name'] === MyData::DELETED_NAME && $a['email'] === null && $a['ip_address'] === null);
    check('doubts, notebook and sign-ins are gone', !Db::value('SELECT 1 FROM doubts WHERE student_id = ?', [$sid])
        && !Db::value('SELECT 1 FROM student_questions WHERE student_id = ?', [$sid]) && !Db::value('SELECT 1 FROM student_logins WHERE student_id = ?', [$sid]));
    $c = Db::one('SELECT * FROM consents WHERE student_id = ?', [$sid]);
    check('the agreement is withdrawn, its fact kept without a name', $c && $c['withdrawn_at'] !== null && $c['email'] === null && $c['guardian_contact'] === null);
    check('the student is signed out and told', str_contains($r['loc'], 'login.php') && str_contains(http($jar, 'student/login.php')['body'], 'Your account is deleted')
        && !str_contains(http($jar, 'student/home.php')['loc'], 'consent.php'));
    $l = http($jar, 'student/login.php')['body'];
    $r = http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => $roll, 'password' => 'md-pass-123']);
    check('and cannot sign in again', str_contains($r['body'], 'do not match') && $r['loc'] === '');
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($saved as $k => $v) { $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v); }
    Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [$aid]);
    Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$aid]);
    Db::run('DELETE FROM doubts WHERE student_id = ?', [$sid]);
    Db::run('DELETE FROM student_questions WHERE student_id = ?', [$sid]);
    Db::run('DELETE FROM student_logins WHERE student_id = ?', [$sid]);
    Db::run('DELETE FROM consents WHERE student_id = ?', [$sid]);
    Db::run('DELETE FROM login_attempts WHERE username IN (?, ?)', ['student:' . $roll, 'student:' . $email]);
    Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    @unlink($jar);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
