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
    'posters'   => 'Posters',
    'blog'      => 'Blog and course page pictures',
    'notes'     => 'Study notes',
    'notes_thumbs' => 'Study notes pictures',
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

    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . Db::name() . '-' . date('Y-m-d_Hi') . '.sql"');
    header('X-Content-Type-Options: nosniff');
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    // The same writer as the nightly copy (lib/Backup.php).
    Backup::writeDump(static function (string $s): void {
        echo $s;
        flush();
    });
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
        flash(error_text($e), 'error');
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

$lastAuto   = get_setting('last_auto_backup_at');
$autoStale  = !$lastAuto || strtotime((string)$lastAuto) < time() - 2 * 86400;
$autoDir    = Backup::dir();
$autoFiles  = is_dir($autoDir) ? Backup::files($autoDir) : [];
$cronLine   = '/usr/bin/php ' . str_replace('\\', '/', (string)realpath(APP_ROOT)) . '/cron/backup.php';

$pageTitle = 'Backup';
$area      = AREA_SUPER;
$navKey    = 'super-backup';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';

$folders = [];
$imgFiles = 0;
$imgBytes = 0.0;
foreach (BACKUP_FOLDERS as $sub => $label) {
    [$n, $bytes] = folder_size($sub);
    $folders[$sub] = ['label' => $label, 'n' => $n, 'bytes' => $bytes];
    $imgFiles += $n;
    $imgBytes += $bytes;
}
$maxFolder = max(array_column($folders, 'bytes') ?: [1]) ?: 1;
$lastRetention = get_setting('last_retention_at');
$downloadOld = !$lastBackup || strtotime((string)$lastBackup) < time() - 30 * 86400;
$ico = static fn(string $p): string => '<span class="ps-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $p . '</svg></span>';
$mb = static fn(float $b): string => number_format($b / 1048576, 1) . ' MB';
?>
<?= pp_assets() ?>
<style>
    .bk-state { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px var(--space-3); padding: var(--space-3) var(--space-4); border-radius: var(--radius); margin-bottom: var(--space-3); }
    .bk-state.is-ok { background: var(--state-success-soft); color: var(--state-success); }
    .bk-state.is-warn { background: var(--state-warning-soft); color: var(--state-warning); }
    .bk-state b { font-size: 16px; }
    .bk-code { margin: var(--space-2) 0 0; padding: var(--space-2) var(--space-3); border-radius: var(--radius); background: var(--surface-sunken); font-family: var(--font-mono); font-size: 12px; white-space: pre-wrap; overflow-wrap: anywhere; }
    .bk-copies { list-style: none; margin: var(--space-3) 0 0; padding: 0; display: grid; gap: 4px; font-size: 13px; }
    .bk-copies li { display: flex; justify-content: space-between; gap: var(--space-2); padding: 6px 10px; border: 1px solid var(--border); border-radius: var(--radius); }
    .bk-copies span { font-family: var(--font-mono); font-size: 12px; color: var(--text-secondary); overflow-wrap: anywhere; }
    .bk-copies b { white-space: nowrap; color: var(--text-primary); font-weight: 600; }
    .bk-bar { height: 6px; border-radius: 3px; background: var(--surface-sunken); overflow: hidden; margin-top: 4px; min-width: 80px; }
    .bk-bar i { display: block; height: 100%; background: var(--accent); }
    .bk-steps { margin: 0; padding-left: var(--space-5); line-height: 1.8; font-size: 14px; color: var(--text-secondary); }
    .bk-text { margin: 0 0 var(--space-3); font-size: 14px; color: var(--text-secondary); line-height: 1.5; }
</style>

<div class="ps-head">
    <div class="grow">
        <h2>Backup</h2>
        <p>The app keeps its data in two places: the database, and the picture files it only holds paths to. Keep both; one without the other restores to questions with missing figures.</p>
    </div>
    <div class="ps-actions">
        <?= pp_button('database', 'Download the database', 'btn btn-primary') ?>
    </div>
</div>

<div class="ps-figs">
    <div class="ps-fig"><b><?= e($mb($dbBytes)) ?></b><span>Database · last downloaded <?= $lastBackup ? e(fmt_datetime($lastBackup)) : 'never' ?></span></div>
    <div class="ps-fig"><b><?= $lastAuto ? e(date('d M, H:i', (int)strtotime((string)$lastAuto))) : 'Never' ?></b><span>Last nightly copy · <?= count($autoFiles) ?> kept</span></div>
    <div class="ps-fig"><b><?= number_format($imgFiles) ?></b><span>Pictures · <?= e($mb($imgBytes)) ?> in <?= count($folders) ?> folders</span></div>
</div>

<div class="ps-cards">
    <section class="ps-card">
        <div class="ps-card-head"><?= $ico('<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>') ?><div class="grow"><h3>Database</h3><p>Everything but the pictures, as one .sql file.</p></div></div>
        <div class="ps-card-body">
            <div class="bk-state <?= $downloadOld ? 'is-warn' : 'is-ok' ?>"><b><?= $lastBackup ? 'Downloaded' : 'Never downloaded' ?></b><span><?= $lastBackup ? e(fmt_datetime($lastBackup)) : 'Download one to your own computer.' ?></span></div>
            <p class="bk-text">Every question, chapter, pattern, attempt, setting and account. About <?= e($mb($dbBytes)) ?>. It holds students' names and phone numbers and the staff password hashes: keep it somewhere private.</p>
        </div>
        <div class="ps-card-foot"><span class="grow"></span><?= pp_button('database', 'Download', 'btn btn-sm btn-primary') ?></div>
    </section>

    <section class="ps-card">
        <div class="ps-card-head"><?= $ico('<path d="M12 8v4l3 2"/><circle cx="12" cy="12" r="9"/>') ?><div class="grow"><h3>Nightly backup</h3><p>A compressed copy of the database every night, outside the website.</p></div></div>
        <div class="ps-card-body">
            <div class="bk-state <?= $autoStale ? 'is-warn' : 'is-ok' ?>"><b><?= $autoStale ? ($lastAuto ? 'Late' : 'Not set up') : 'Running' ?></b><span><?= $lastAuto ? 'Last ' . e(fmt_datetime($lastAuto)) . ($autoStale ? ', more than two days ago. Check the cron job.' : '') : 'Set up the cron job below.' ?></span></div>
            <p class="bk-text">Kept in <code><?= e($autoDir) ?></code>, the newest <?= Backup::KEEP ?>. The same run removes personal data the Privacy Policy no longer lets us keep (last run: <?= $lastRetention ? e(fmt_datetime($lastRetention)) : 'not yet' ?>).</p>
            <?php if ($autoFiles): ?>
                <ul class="bk-copies">
                    <?php foreach (array_slice($autoFiles, 0, 4) as $f): ?><li><span><?= e($f['name']) ?></span><b><?= e($mb((float)$f['bytes'])) ?></b></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <p class="hint" style="margin: var(--space-3) 0 0;">hPanel → Advanced → Cron Jobs → Custom, once a day (for example 02:30):</p>
            <pre class="bk-code"><?= e($cronLine) ?></pre>
        </div>
    </section>

    <section class="ps-card">
        <div class="ps-card-head"><?= $ico('<path d="M3 7l9-4 9 4-9 4z"/><path d="M3 12l9 4 9-4M3 17l9 4 9-4"/>') ?><div class="grow"><h3>Restoring</h3><p>By hand, on purpose.</p></div></div>
        <div class="ps-card-body">
            <ol class="bk-steps">
                <li>Create an empty database and import the <code>.sql</code> file with phpMyAdmin (Import).</li>
                <li>Unzip each picture archive into the app folder; they already hold the <code>uploads/…</code> path.</li>
                <li>Point <code>config/credentials.php</code> at that database.</li>
            </ol>
            <p class="hint" style="margin: var(--space-3) 0 0;">A button that overwrote the live database would be one click from losing everything since the backup. A copy on the same server does not survive the server: download one now and then.</p>
        </div>
    </section>
</div>

<div class="panel">
    <div class="panel-head panel-head-split"><span>Pictures</span><span class="cell-sub">One download per folder, so a large bank does not time out</span></div>
    <?php if (!$zipReady): ?>
        <div class="panel-body"><div class="notice notice-warn" style="margin: 0;">The zip extension is not available on this server, so pictures cannot be packed here. Copy the <code>uploads/</code> folder with your hosting file manager instead.</div></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Folder</th><th class="num">Files</th><th>Size</th><th class="actions"></th></tr></thead>
                <tbody>
                    <?php foreach ($folders as $sub => $f): ?>
                        <tr>
                            <td><span class="cell-main"><?= e($f['label']) ?></span><div class="cell-sub">uploads/<?= e($sub) ?>/</div></td>
                            <td class="num"><?= number_format($f['n']) ?></td>
                            <td style="min-width: 140px;"><?= e($mb($f['bytes'])) ?><div class="bk-bar"><i style="width: <?= $f['bytes'] / $maxFolder * 100 ?>%;"></i></div></td>
                            <td class="actions">
                                <?php if ($f['n'] > 0): ?>
                                    <form method="post" action="backup.php" style="margin: 0;">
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

<?= pp_open('database', 'Download the database', 'One .sql file of about ' . $mb($dbBytes) . '.', false, 'small') ?>
<form method="post" action="backup.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="database">
    <div class="pp-body">
        <p class="pp-warn" style="margin: 0;">The file holds every student's name and phone number and the staff password hashes. Keep it on your own computer or a private drive, never in a shared folder or an email.</p>
        <p class="hint" style="margin: 0;">The download starts at once; a large database takes a minute.</p>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Download</button></div>
</form>
<?= pp_close() ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
