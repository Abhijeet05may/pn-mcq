<?php
// Nightly backup (lib/Backup.php, cron/backup.php): a complete, gzipped
// dump; only the newest copies kept; a folder inside the app refused;
// two runs never at once; the folder refuses web requests; the cron
// script exists only on the command line. Cleans up after itself.
//
//     php tools/test_backup.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . substr($detail, 0, 300)) . "\n";
}
function rmtree(string $dir): void
{
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
        if (in_array(basename($f), ['.', '..'], true)) {
            continue;
        }
        is_dir($f) ? rmtree($f) : @unlink($f);
    }
    @rmdir($dir);
}

$dir = str_replace('\\', '/', sys_get_temp_dir()) . '/pn_backup_test_' . bin2hex(random_bytes(4));
$settingBackup = get_setting('last_auto_backup_at');

try {
    $r1 = Backup::toFile($dir, 2);
    $sql = (string)gzdecode((string)file_get_contents($r1['file']));
    check('a dated, gzipped dump is written', str_ends_with($r1['file'], '.sql.gz') && $r1['bytes'] > 0);
    check('it holds the schema and rows', str_contains($sql, 'CREATE TABLE `questions`') && str_contains($sql, 'INSERT INTO `chapters`'));
    check('it is complete', str_ends_with(rtrim($sql), '-- End of backup.'));
    $tables = Db::all("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
    check('every table is in it', substr_count($sql, 'DROP TABLE IF EXISTS') === count($tables), substr_count($sql, 'DROP TABLE IF EXISTS') . ' of ' . count($tables));
    check('the folder refuses web requests', is_file($dir . '/.htaccess') && str_contains((string)file_get_contents($dir . '/.htaccess'), 'denied'));
    check('nothing half-written is left behind', glob($dir . '/.*.part') === []);

    sleep(1);
    Backup::toFile($dir, 2);
    sleep(1);
    $r3 = Backup::toFile($dir, 2);
    $files = Backup::files($dir);
    check('only the newest copies are kept', count($files) === 2 && $files[0]['name'] === basename($r3['file']) && $r3['deleted'] === 1, json_encode(array_column($files, 'name')));

    // A second run while one holds the lock.
    $lock = fopen($dir . '/.lock', 'c');
    flock($lock, LOCK_EX);
    $msg = '';
    try {
        Backup::toFile($dir, 2);
    } catch (RuntimeException $e) {
        $msg = $e->getMessage();
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    check('two runs never write at once', str_contains($msg, 'still running'), $msg);

    $inside = APP_ROOT . '/uploads/temp/zz_backup_test';
    $msg = '';
    try {
        Backup::toFile($inside, 2);
    } catch (RuntimeException $e) {
        $msg = $e->getMessage();
    }
    @rmdir($inside);
    check('a folder inside the app is refused', str_contains($msg, 'outside the app'), $msg);

    // The cron script: over the web it is not there.
    $c = curl_init('http://localhost/pn-mcq/cron/backup.php');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true]);
    $body = (string)curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    check('cron/backup.php is refused over the web', in_array($code, [403, 404], true) && !str_contains($body, 'Backup written'), (string)$code);

    // And from the command line it runs, into its real folder. Only what
    // this run adds is removed afterwards.
    $real = Backup::dir();
    $existed = is_dir($real);
    $before = $existed ? array_column(Backup::files($real), 'name') : [];
    $out = [];
    $code = 0;
    exec('"' . PHP_BINARY . '" "' . APP_ROOT . '/cron/backup.php" 2>&1', $out, $code);
    $after = is_dir($real) ? array_column(Backup::files($real), 'name') : [];
    $new = array_values(array_diff($after, $before));
    check('the cron script runs from the command line', $code === 0 && count($new) === 1 && str_contains(implode('', $out), 'Backup written'), implode("\n", $out));
    check('it records when it ran, for the Backup page', get_setting('last_auto_backup_at') !== null || (bool)Db::value("SELECT 1 FROM app_settings WHERE setting_key = 'last_auto_backup_at'"));

    // On this machine the folder sits in htdocs, which is served: it must refuse.
    if (str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', dirname(APP_ROOT)))) {
        $c = curl_init('http://localhost/' . basename($real) . '/' . ($new[0] ?? ''));
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true]);
        curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        check('a nightly copy cannot be downloaded over the web', in_array($code, [403, 404], true), (string)$code);
    }
    foreach ($new as $n) {
        @unlink($real . '/' . $n);
    }
    if (!$existed) {
        rmtree($real);
    }
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    rmtree($dir);
    if ($settingBackup === null) {
        Db::run("DELETE FROM app_settings WHERE setting_key = 'last_auto_backup_at'");
    } else {
        set_setting('last_auto_backup_at', $settingBackup);
    }
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
