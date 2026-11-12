<?php
// Keeping personal data no longer than the Privacy Policy says
// (lib/Retention.php): old sign-in records, test IPs, failed sign-ins and
// codes go; a guest silent for Privacy::GUEST_MONTHS is forgotten, marks
// kept; recent records and accounts are untouched. Makes its own rows.
//
//     php tools/test_retention.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
$ago = static fn(string $spec): string => date('Y-m-d H:i:s', strtotime($spec));
$tag = bin2hex(random_bytes(3));
$sid = Db::insert('students', ['roll_no' => 'ZZRET' . strtoupper($tag), 'name' => 'ZZ Ret', 'password_hash' => 'x']);
$ids = [];
$lastRun = get_setting('last_retention_at');

try {
    $oldLogin = Db::insert('student_logins', ['student_id' => $sid, 'method' => 'password', 'ip_address' => '10.0.0.1', 'created_at' => $ago('-' . (Privacy::LOGIN_RECORD_DAYS + 2) . ' days')]);
    $newLogin = Db::insert('student_logins', ['student_id' => $sid, 'method' => 'password', 'ip_address' => '10.0.0.2', 'created_at' => $ago('-2 days')]);
    $oldIp = Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => 'ZZ Ret', 'ip_address' => '10.0.0.3', 'status' => 'submitted', 'score' => 5,
        'started_at' => $ago('-' . (Privacy::ATTEMPT_IP_DAYS + 2) . ' days')]);
    $newIp = Db::insert('quiz_attempts', ['student_id' => $sid, 'student_name' => 'ZZ Ret', 'ip_address' => '10.0.0.4', 'status' => 'submitted', 'started_at' => $ago('-1 day')]);
    $oldGuest = Db::insert('quiz_attempts', ['student_name' => 'ZZ Old Guest', 'email' => "zz.old.$tag@example.com", 'phone' => '9833333333', 'ip_address' => '10.0.0.5',
        'status' => 'submitted', 'score' => 7, 'started_at' => $ago('-' . (Privacy::GUEST_MONTHS + 1) . ' months')]);
    $newGuest = Db::insert('quiz_attempts', ['student_name' => 'ZZ New Guest', 'email' => "zz.new.$tag@example.com", 'status' => 'submitted', 'started_at' => $ago('-1 month')]);
    // A guest whose first test is old but whose last is recent is kept.
    $mixA = Db::insert('quiz_attempts', ['student_name' => 'ZZ Mix', 'email' => "zz.mix.$tag@example.com", 'status' => 'submitted', 'started_at' => $ago('-' . (Privacy::GUEST_MONTHS + 3) . ' months')]);
    $mixB = Db::insert('quiz_attempts', ['student_name' => 'ZZ Mix', 'email' => "zz.mix.$tag@example.com", 'status' => 'submitted', 'started_at' => $ago('-2 days')]);
    $ids = [$oldIp, $newIp, $oldGuest, $newGuest, $mixA, $mixB];
    $oldConsent = Db::insert('consents', ['name' => 'ZZ Old Guest', 'email' => "zz.old.$tag@example.com", 'context' => 'guest', 'version' => Privacy::VERSION,
        'age_basis' => 'adult', 'ip_address' => '10.0.0.6', 'created_at' => $ago('-' . (Privacy::GUEST_MONTHS + 1) . ' months')]);
    $newConsent = Db::insert('consents', ['name' => 'ZZ New Guest', 'email' => "zz.new.$tag@example.com", 'context' => 'guest', 'version' => Privacy::VERSION,
        'age_basis' => 'adult', 'ip_address' => '10.0.0.7']);
    Db::insert('login_attempts', ['username' => "zz-ret-$tag", 'ip_address' => '10.0.0.8', 'attempted_at' => $ago('-' . (Privacy::FAILED_LOGIN_DAYS + 1) . ' days')]);
    Db::insert('otp_codes', ['channel' => 'email', 'target' => "zz.otp.$tag@example.com", 'purpose' => 'login', 'code_hash' => str_repeat('a', 64),
        'expires_at' => $ago('-2 days'), 'ip_address' => '10.0.0.9', 'created_at' => $ago('-2 days')]);

    $r = Retention::run();

    check('old sign-in records go, recent ones stay', !Db::value('SELECT 1 FROM student_logins WHERE id = ?', [$oldLogin]) && Db::value('SELECT 1 FROM student_logins WHERE id = ?', [$newLogin]));
    check('an old test loses its IP, keeps its marks', Db::value('SELECT ip_address FROM quiz_attempts WHERE id = ?', [$oldIp]) === null
        && (float)Db::value('SELECT score FROM quiz_attempts WHERE id = ?', [$oldIp]) === 5.0);
    check('a recent test keeps its IP', Db::value('SELECT ip_address FROM quiz_attempts WHERE id = ?', [$newIp]) === '10.0.0.4');
    $g = Db::one('SELECT * FROM quiz_attempts WHERE id = ?', [$oldGuest]);
    check('a long-silent guest is forgotten, marks kept', $g['student_name'] === Guest::FORGOTTEN_NAME && $g['email'] === null && $g['phone'] === null && (float)$g['score'] === 7.0);
    check('a recent guest is kept', Db::value('SELECT student_name FROM quiz_attempts WHERE id = ?', [$newGuest]) === 'ZZ New Guest');
    check('a guest with a recent test is kept, old tests and all', Db::value('SELECT email FROM quiz_attempts WHERE id = ?', [$mixA]) === "zz.mix.$tag@example.com");
    $c = Db::one('SELECT * FROM consents WHERE id = ?', [$oldConsent]);
    check('an old guest agreement keeps its fact, not the person', $c['email'] === null && $c['name'] === null && $c['ip_address'] === '' && $c['version'] === Privacy::VERSION);
    check('a recent agreement is untouched', Db::value('SELECT email FROM consents WHERE id = ?', [$newConsent]) === "zz.new.$tag@example.com");
    check('old failed sign-ins and codes go', !Db::value('SELECT 1 FROM login_attempts WHERE username = ?', ["zz-ret-$tag"])
        && !Db::value('SELECT 1 FROM otp_codes WHERE target = ?', ["zz.otp.$tag@example.com"]));
    check('accounts are not touched', Db::value('SELECT name FROM students WHERE id = ?', [$sid]) === 'ZZ Ret');
    check('it reports what it did and when', ($r['guests'] ?? 0) >= 1 && get_setting('last_retention_at') !== null, json_encode($r));
    check('the notice quotes the same periods', str_contains((string)file_get_contents(APP_ROOT . '/includes/legal_content.php'), 'Privacy::GUEST_MONTHS'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($ids) {
        Db::run('DELETE FROM quiz_attempts WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
    }
    Db::run('DELETE FROM student_logins WHERE student_id = ?', [$sid]);
    Db::run("DELETE FROM consents WHERE email LIKE ? OR (email IS NULL AND context = 'guest' AND ip_address = '' AND created_at < NOW() - INTERVAL 1 YEAR AND id = ?)", ["zz.%.$tag@example.com", $oldConsent ?? 0]);
    Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    $lastRun === null ? Db::run("DELETE FROM app_settings WHERE setting_key = 'last_retention_at'") : set_setting('last_retention_at', $lastRun);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
