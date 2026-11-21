<?php
// The dashboard's count of questions with a problem is shared by every staff
// member (Question::problemCount()), worked out by the list, the cron job or a
// dashboard that finds it too old. Run: php tools/test_problem_count.php

declare(strict_types=1);
require __DIR__ . '/../config/config.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
}

$saved = get_setting('problem_count');
try {
    Db::run("DELETE FROM app_settings WHERE setting_key = 'problem_count'");
    settings_cache(true);
    $n = Question::problemCount();
    $stored = json_decode((string)get_setting('problem_count'), true);
    check('with nothing remembered, the count is worked out and stored', is_array($stored) && (int)$stored['n'] === $n && (int)$stored['at'] >= time() - 5);
    check('the stored count is the size of the list', $n === count(Question::problemIds()));

    set_setting('problem_count', json_encode(['at' => time() - 60, 'n' => 98765]));
    check('a recent count is read, not worked out again', Question::problemCount() === 98765);

    set_setting('problem_count', json_encode(['at' => time() - Question::PROBLEM_COUNT_SECONDS - 5, 'n' => 98765]));
    check('an old count is worked out again', Question::problemCount() === $n);

    set_setting('problem_count', 'not json');
    check('a damaged value is worked out again', Question::problemCount() === $n);

    set_setting('problem_count', json_encode(['at' => time() - 60, 'n' => 98765]));
    Question::problemIds();
    check('opening the list refreshes the count', Question::problemCount() === $n);
} finally {
    $saved === null ? Db::run("DELETE FROM app_settings WHERE setting_key = 'problem_count'") : set_setting('problem_count', $saved);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
