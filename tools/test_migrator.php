<?php
// lib/Migrator.php: every migration file has a marker; on an empty
// database every file runs in order and leaves the same tables and
// columns as this machine's database; afterwards nothing is pending, and
// files 002 onwards are safe to run a second time. Works in a database
// of its own (pn_migrator_test), dropped at the end.
//
//     php tools/test_migrator.php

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

$gaps = Migrator::unmarked();
check('every migration file has a marker', $gaps['files'] === [], implode(', ', $gaps['files']));
check('every marker has a file', $gaps['markers'] === [], implode(', ', $gaps['markers']));
check('files come in order', Migrator::files() === array_keys(Migrator::MARKERS));

$split = Migrator::split("-- note\nINSERT INTO t VALUES ('a;b', \"c\"\"d\"); /* x; */ SELECT 1;\n# end");
check('split keeps quoted semicolons and drops comments', count($split) === 2 && str_contains($split[0], "'a;b'"), json_encode($split));

$test = 'pn_migrator_test';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$server = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, $opts);
$server->exec("DROP DATABASE IF EXISTS `$test`");
$server->exec("CREATE DATABASE `$test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ";dbname=$test;charset=utf8mb4", DB_USER, DB_PASS, $opts);
    check('server can run the migrations', Migrator::serverProblem($pdo) === null, (string)Migrator::serverProblem($pdo));
    check('a new database is empty', Migrator::isEmpty($pdo));
    check('everything is pending on an empty database', Migrator::pending($pdo) === Migrator::files());

    $t = microtime(true);
    try {
        $n = Migrator::run($pdo, Migrator::files());
        check('all migrations run on an empty database', $n > 100, "$n statements");
    } catch (Throwable $e) {
        check('all migrations run on an empty database', false, $e->getMessage());
    }
    echo '     (' . round(microtime(true) - $t, 1) . " s)\n";

    check('nothing pending afterwards', Migrator::pending($pdo) === [], implode(', ', Migrator::pending($pdo)));
    check('no longer empty', !Migrator::isEmpty($pdo));

    // Same tables and columns as the database this machine runs on.
    $shape = static function (string $db) use ($server): array {
        $st = $server->prepare('SELECT CONCAT(TABLE_NAME, ".", COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY 1');
        $st->execute([$db]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    };
    $mine = $shape(DB_NAME);
    $fresh = $shape($test);
    $onlyMine = array_diff($mine, $fresh);
    $onlyFresh = array_diff($fresh, $mine);
    check('fresh install has every column this machine has', $onlyMine === [], implode(', ', array_slice($onlyMine, 0, 12)));
    check('fresh install has nothing this machine lacks', $onlyFresh === [], implode(', ', array_slice($onlyFresh, 0, 12)));

    $seed = $pdo->query("SELECT username, role FROM admin_users")->fetchAll();
    check('the seed leaves one super admin for the installer to take over', count($seed) === 1 && $seed[0]['role'] === ROLE_SUPER, json_encode($seed));

    try {
        Migrator::run($pdo, array_slice(Migrator::files(), 1));
        check('002 onwards run a second time without harm', true);
    } catch (Throwable $e) {
        check('002 onwards run a second time without harm', false, $e->getMessage());
    }
    check('still one admin account after the rerun', (int)$pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn() === 1);

    // A database that is part way: drop a later table and only that file is pending.
    $pdo->exec('DROP TABLE blog_posts');
    check('a missing table makes its migration pending', Migrator::pending($pdo) === ['031_contact_and_blog.sql'], implode(', ', Migrator::pending($pdo)));
} finally {
    $pdo = null;
    $server->exec("DROP DATABASE IF EXISTS `$test`");
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
