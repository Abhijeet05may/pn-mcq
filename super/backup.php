<?php

/**
 * Super admin: download a backup.
 *
 * Two kinds, because the app keeps its data in two places: the
 * database, and the image files the database only holds paths to.
 * One without the other restores to questions with missing figures.
 *
 * Written in plain PHP on purpose. The host switches off shell
 * commands, so mysqldump is not available; the dump below is built
 * from SHOW CREATE TABLE and the rows themselves.
 *
 * Super admin only: the database dump contains every student's name
 * and phone number and every staff password hash.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

/** Image folders under uploads/ that are worth keeping. temp/ is staging and is not. */
const BACKUP_FOLDERS = [
    'questions' => 'Question figures',
    'solutions' => 'Solution figures',
    'options'   => 'Option figures',
    'passages'  => 'Passage figures',
    'branding'  => 'Logo and icon',
];

/** @return array{0:int,1:float} file count and total bytes in one uploads folder */
function folder_size(string $sub): array
{
    $n = 0;
    $bytes = 0.0;
    foreach (glob(UPLOAD_DIR . '/' . $sub . '/*') ?: [] as $file) {
        if (is_file($file) && basename($file) !== 'index.html') {
            $n++;
            $bytes += (float)filesize($file);
        }
    }
    return [$n, $bytes];
}

/**
 * Send the whole database as one .sql file.
 *
 * Streamed table by table and row by row, so a bank of any size goes
 * out without being held in memory.
 */
function send_database_dump(): never
{
    @set_time_limit(0);
    // A long download holds the session file locked, and every other
    // page this person opens waits behind it. Nothing below needs it.
    session_write_close();
    $pdo = Db::pdo();

    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . Db::name() . '-' . date('Y-m-d_Hi') . '.sql"');
    header('X-Content-Type-Options: nosniff');
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    echo "-- " . brand_name() . " — database backup\n";
    echo "-- Database: " . Db::name() . "\n";
    echo "-- Made: " . date('Y-m-d H:i:s') . " (Asia/Kolkata)\n";
    echo "-- Restore into an empty database:  mysql -u USER -p DATABASE < this-file.sql\n";
    echo "-- or phpMyAdmin > Import.\n\n";
    echo "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET time_zone = '+05:30';\n\n";

    $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'')->fetchAll(PDO::FETCH_NUM);

    // Rows are read one at a time from the server instead of all at
    // once; the questions table alone is tens of megabytes.
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

    foreach ($tables as [$table]) {
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        $create = $pdo->query('SHOW CREATE TABLE `' . str_replace('`', '``', $table) . '`')->fetch(PDO::FETCH_NUM);
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

        echo "-- ------------------------------------------------------------\n";
        echo "-- $table\n";
        echo "-- ------------------------------------------------------------\n";
        echo "DROP TABLE IF EXISTS `$table`;\n";
        echo $create[1] . ";\n\n";

        $stmt  = $pdo->query('SELECT * FROM `' . str_replace('`', '``', $table) . '`');
        $batch = [];
        $cols  = null;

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
                echo "INSERT INTO `$table` ($cols) VALUES\n" . implode(",\n", $batch) . ";\n";
                $batch = [];
                flush();
            }
        }
        if ($batch) {
            echo "INSERT INTO `$table` ($cols) VALUES\n" . implode(",\n", $batch) . ";\n";
        }
        $stmt->closeCursor();
        echo "\n";
        flush();
    }

    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    echo "SET FOREIGN_KEY_CHECKS = 1;\n-- End of backup.\n";
    exit;
}

/**
 * Send one uploads folder as a .zip.
 *
 * One folder at a time: a single archive of every image would be the
 * request most likely to run out of time on shared hosting.
 */
function send_folder_zip(string $sub): never
{
    @set_time_limit(0);

    $files = array_values(array_filter(
        glob(UPLOAD_DIR . '/' . $sub . '/*') ?: [],
        static fn(string $f): bool => is_file($f) && basename($f) !== 'index.html'
    ));
    if (!$files) {
        flash('That folder is empty, so there is nothing to download.', 'info');
        redirect('super/backup.php');
    }

    $tmpDir = UPLOAD_DIR . '/temp';
    if (!is_dir($tmpDir) && !@mkdir($tmpDir, 0755, true) && !is_dir($tmpDir)) {
        throw new RuntimeException('Cannot write to uploads/temp.');
    }
    $tmp = $tmpDir . '/backup_' . bin2hex(random_bytes(8)) . '.zip';

    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not create the archive.');
    }
    foreach ($files as $file) {
        // Kept under uploads/<folder>/ inside the archive, so unzipping
        // it over the app folder puts every file back where it was.
        $name = 'uploads/' . $sub . '/' . basename($file);
        $zip->addFile($file, $name);
        // Pictures are already compressed. Storing them as they are
        // makes the archive in a fraction of the time.
        $zip->setCompressionName($name, ZipArchive::CM_STORE);
    }
    $zip->close();

    session_write_close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="uploads-' . $sub . '-' . date('Y-m-d_Hi') . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    readfile($tmp);
    @unlink($tmp);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'database') {
            set_setting('last_backup_at', date('Y-m-d H:i:s'));
            send_database_dump();
        }
        if ($action === 'images') {
            $sub = (string)($_POST['folder'] ?? '');
            if (!isset(BACKUP_FOLDERS[$sub])) {
                throw new RuntimeException('Unknown folder.');
            }
            send_folder_zip($sub);
        }
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect('super/backup.php');
}

// A backup that failed part-way leaves its archive behind in staging.
foreach (glob(UPLOAD_DIR . '/temp/backup_*.zip') ?: [] as $stale) {
    if (filemtime($stale) < time() - 3600) {
        @unlink($stale);
    }
}

$dbBytes = (float)Db::value(
    'SELECT COALESCE(SUM(data_length + index_length), 0)
       FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
);
$lastBackup = get_setting('last_backup_at');
$zipReady   = class_exists('ZipArchive');

$pageTitle = 'Backup';
$area      = AREA_SUPER;
$navKey    = 'super-backup';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
    <div class="panel-head">Database</div>
    <div class="panel-body">
        <p>
            Every question, chapter, pattern, attempt, setting and staff account, as one <code>.sql</code> file.
            About <?= number_format($dbBytes / 1048576, 1) ?> MB.
        </p>
        <p class="hint">
            Last downloaded: <?= $lastBackup ? e(fmt_datetime($lastBackup)) : 'never' ?>.
            The file holds students' names and phone numbers and the staff password hashes. Keep it somewhere private.
        </p>
        <form method="post" action="backup.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="database">
            <button type="submit" class="btn btn-primary">Download the database</button>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head">Images</div>
    <?php if (!$zipReady): ?>
        <div class="panel-body">
            <div class="notice notice-warn">The zip extension is not available on this server, so images cannot be packed here. Copy the <code>uploads/</code> folder with your hosting file manager instead.</div>
        </div>
    <?php else: ?>
        <div class="panel-body">
            <p class="hint">
                The database stores only the path to each figure; the files themselves are here. One download per
                folder, so a large bank does not time out. Unzip each over the app folder to put the files back.
            </p>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Folder</th>
                        <th class="num">Files</th>
                        <th class="num">Size</th>
                        <th class="actions"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (BACKUP_FOLDERS as $sub => $label):
                        [$n, $bytes] = folder_size($sub); ?>
                        <tr>
                            <td>
                                <span class="cell-main"><?= e($label) ?></span>
                                <span class="cell-sub">uploads/<?= e($sub) ?>/</span>
                            </td>
                            <td class="num"><?= number_format($n) ?></td>
                            <td class="num"><?= number_format($bytes / 1048576, 1) ?> MB</td>
                            <td class="actions">
                                <?php if ($n > 0): ?>
                                    <form method="post" action="backup.php">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="images">
                                        <input type="hidden" name="folder" value="<?= e($sub) ?>">
                                        <button type="submit" class="btn btn-sm">Download .zip</button>
                                    </form>
                                <?php else: ?>
                                    <span class="cell-sub">Empty</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="panel">
    <div class="panel-head">Restoring</div>
    <div class="panel-body">
        <ol style="margin: 0; padding-left: var(--space-5); line-height: 1.7;">
            <li>Create an empty database and import the <code>.sql</code> file with phpMyAdmin (Import).</li>
            <li>Unzip each image archive into the app folder. They already contain the <code>uploads/…</code> path.</li>
            <li>Point <code>config/credentials.php</code> at that database.</li>
        </ol>
        <p class="hint">Restoring is done by hand on purpose: a button that overwrites the live database is one click away from losing everything since the backup.</p>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
