<?php
// error_text(): what a caught exception may say on the page. A database
// error or a PHP Error never shows its own text; our own messages do.
//
//     php tools/test_error_text.php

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

// Keep the test's own log lines out of the screen output.
ini_set('error_log', sys_get_temp_dir() . '/pn_error_text_test.log');

check('our own message is shown as written', error_text(new RuntimeException('That chapter still holds questions.')) === 'That chapter still holds questions.');
check('an InvalidArgumentException too', error_text(new InvalidArgumentException('Chapter name and category are required.')) === 'Chapter name and category are required.');

$pdo = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
$t = error_text($pdo);
check('a database error never shows its SQL text', !str_contains($t, 'SQLSTATE') && str_contains($t, 'Try again'), $t);

// A real duplicate from the database, to get the driver's own code.
try {
    Db::run('CREATE TEMPORARY TABLE zz_et (k INT PRIMARY KEY)');
    Db::run('INSERT INTO zz_et VALUES (1)');
    Db::run('INSERT INTO zz_et VALUES (1)');
    check('duplicate insert threw', false);
} catch (PDOException $e) {
    $t = error_text($e);
    check('a duplicate says it clashes, without the SQL', str_contains($t, 'clashes') && !str_contains($t, 'Duplicate entry'), $t);
}

$t = error_text(new TypeError('Argument #1 must be of type int, string given, called in D:\\x\\lib\\Foo.php on line 12'));
check('a PHP Error never shows its file path', !str_contains($t, 'Foo.php') && str_contains($t, 'server'), $t);

echo "\n$pass passed, $fail failed\n";
