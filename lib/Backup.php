<?php

declare(strict_types=1);

/**
 * The database as SQL, for the super admin's download (super/backup.php)
 * and the nightly copy (cron/backup.php). One writer for both, so a file
 * from either restores the same way.
 *
 * Plain PHP on purpose: the host switches off shell commands, so
 * mysqldump is not available. Built from SHOW CREATE TABLE and the rows,
 * streamed table by table and row by row, so a bank of any size goes out
 * without being held in memory.
 *
 * The SQL holds every student's name and phone number and every staff
 * password hash. The nightly copies go outside the web root.
 */
final class Backup
{
    /** Nightly copies kept; older ones are deleted. */
    public const KEEP = 14;

    /**
     * Write the whole database as SQL through $write, in pieces.
     *
     * @param callable(string):void $write
     */
    public static function writeDump(callable $write): void
    {
        $pdo = Db::pdo();

        $write("-- " . brand_name() . " — database backup\n");
        $write("-- Database: " . Db::name() . "\n");
        $write("-- Made: " . date('Y-m-d H:i:s') . " (Asia/Kolkata)\n");
        $write("-- Restore into an empty database:  mysql -u USER -p DATABASE < this-file.sql\n");
        $write("-- or phpMyAdmin > Import.\n\n");
        $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET time_zone = '+05:30';\n\n");

        $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'')->fetchAll(PDO::FETCH_NUM);

        try {
            foreach ($tables as [$table]) {
                $quoted = '`' . str_replace('`', '``', $table) . '`';
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
                $create = $pdo->query('SHOW CREATE TABLE ' . $quoted)->fetch(PDO::FETCH_NUM);
                // Rows are read one at a time from the server instead of
                // all at once; the questions table alone is tens of MB.
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

                $write("-- ------------------------------------------------------------\n-- $table\n"
                    . "-- ------------------------------------------------------------\n"
                    . "DROP TABLE IF EXISTS $quoted;\n" . $create[1] . ";\n\n");

                $stmt = $pdo->query('SELECT * FROM ' . $quoted);
                $batch = [];
                $cols = null;
                while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    if ($cols === null) {
                        $cols = '`' . implode('`,`', array_keys($row)) . '`';
                    }
                    $values = [];
                    foreach ($row as $value) {
                        $values[] = $value === null ? 'NULL' : $pdo->quote((string)$value);
                    }
                    $batch[] = '(' . implode(',', $values) . ')';
                    // Many short statements rather than one enormous one: a
                    // restore then never trips max_allowed_packet.
                    if (count($batch) >= 100) {
                        $write("INSERT INTO $quoted ($cols) VALUES\n" . implode(",\n", $batch) . ";\n");
                        $batch = [];
                    }
                }
                if ($batch) {
                    $write("INSERT INTO $quoted ($cols) VALUES\n" . implode(",\n", $batch) . ";\n");
                }
                $stmt->closeCursor();
                $write("\n");
            }
        } finally {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
        $write("SET FOREIGN_KEY_CHECKS = 1;\n-- End of backup.\n");
    }

    /**
     * Where the nightly copies go: BACKUP_DIR from the credentials file,
     * else a folder beside the app's own, which on the host is outside
     * public_html and so never served.
     */
    public static function dir(): string
    {
        $dir = defined('BACKUP_DIR') && BACKUP_DIR !== null ? BACKUP_DIR : dirname(APP_ROOT) . '/pn-backups';
        return rtrim(str_replace('\\', '/', $dir), '/');
    }

    /**
     * Write one dated, gzipped copy and delete the oldest beyond KEEP.
     *
     * @return array{file:string,bytes:int,deleted:int}
     * @throws RuntimeException when it cannot be written
     */
    public static function toFile(?string $dir = null, int $keep = self::KEEP): array
    {
        $dir ??= self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create the backup folder $dir.");
        }
        if (str_starts_with(str_replace('\\', '/', (string)realpath($dir)), str_replace('\\', '/', (string)realpath(APP_ROOT)) . '/')) {
            // Inside the app folder it could be downloaded by anyone who
            // guesses the name.
            throw new RuntimeException('The backup folder must be outside the app folder.');
        }
        // Outside the app is not always outside the web root (on this
        // machine htdocs itself is served), so the folder refuses every
        // request too.
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        }

        // Two runs at once (a slow night and the next cron tick) would
        // write the same file twice and prune each other's.
        $lock = fopen($dir . '/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another backup is still running.');
        }

        $gz = function_exists('gzopen');
        $name = Db::name() . '-' . date('Y-m-d_His') . ($gz ? '.sql.gz' : '.sql');
        $tmp = $dir . '/.' . $name . '.part';
        try {
            $fh = $gz ? gzopen($tmp, 'wb6') : fopen($tmp, 'wb');
            if ($fh === false) {
                throw new RuntimeException("Cannot write $tmp.");
            }
            $write = $gz
                ? static function (string $s) use ($fh): void { gzwrite($fh, $s); }
                : static function (string $s) use ($fh): void { fwrite($fh, $s); };
            self::writeDump($write);
            $gz ? gzclose($fh) : fclose($fh);
            // Only a finished file gets its real name, so a run cut short
            // never leaves something that looks like a good backup.
            if (!rename($tmp, $dir . '/' . $name)) {
                throw new RuntimeException("Cannot finish $name.");
            }
            @chmod($dir . '/' . $name, 0640);
        } catch (Throwable $e) {
            @unlink($tmp);
            throw $e;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $deleted = 0;
        $all = self::files($dir);
        foreach (array_slice($all, $keep) as $old) {
            if (@unlink($dir . '/' . $old['name'])) {
                $deleted++;
            }
        }
        return ['file' => $dir . '/' . $name, 'bytes' => (int)filesize($dir . '/' . $name), 'deleted' => $deleted];
    }

    /**
     * The nightly copies, newest first.
     *
     * @return array<int,array{name:string,bytes:int,at:int}>
     */
    public static function files(?string $dir = null): array
    {
        $dir ??= self::dir();
        $out = [];
        foreach (glob($dir . '/' . Db::name() . '-*.sql*') ?: [] as $f) {
            if (is_file($f) && !str_ends_with($f, '.part')) {
                $out[] = ['name' => basename($f), 'bytes' => (int)filesize($f), 'at' => (int)filemtime($f)];
            }
        }
        usort($out, static fn($a, $b) => strcmp($b['name'], $a['name']));
        return $out;
    }
}
