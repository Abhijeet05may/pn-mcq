<?php

/**
 * Super admin: the state of the install at a glance.
 *
 * Nothing here is about questions or students. It answers the
 * questions that come up when something is wrong: is the site open,
 * is anything being logged, how big has it grown, and is somebody
 * locked out of signing in.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (($_POST['action'] ?? '') === 'clear_locks') {
        $n = Db::run('DELETE FROM login_attempts')->rowCount();
        flash($n === 0
            ? 'There were no failed sign-ins to clear.'
            : 'Cleared ' . $n . ' failed sign-in' . ($n === 1 ? '' : 's') . '. Anyone who was locked out can try again now.');
    }
    redirect('super/index.php');
}

/** "1.4 MB" from a byte count. */
function human_bytes(float $bytes): string
{
    $units = ['bytes', 'KB', 'MB', 'GB'];
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) {
        $bytes /= 1024;
        $i++;
    }
    return ($i === 0 ? (string)(int)$bytes : number_format($bytes, 1)) . ' ' . $units[$i];
}

$dbBytes = (float)Db::value(
    'SELECT COALESCE(SUM(data_length + index_length), 0)
       FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
);

$uploadBytes = 0.0;
$uploadFiles = 0;
foreach (['questions', 'solutions', 'options', 'passages', 'branding', 'posters'] as $sub) {
    foreach (glob(UPLOAD_DIR . '/' . $sub . '/*') ?: [] as $file) {
        if (is_file($file) && basename($file) !== 'index.html') {
            $uploadBytes += (float)filesize($file);
            $uploadFiles++;
        }
    }
}

$logBytes   = APP_LOG !== null && is_file(APP_LOG) ? (float)filesize(APP_LOG) : 0.0;
$lastBackup = get_setting('last_backup_at');
$maintenance = get_setting('maintenance_mode') === '1';
// Written by install.php; a copy set up before the installer has neither.
$installedAt      = (string)get_setting('installed_at');
$installedVersion = (string)get_setting('installed_version');

$counts = [
    'Questions' => (int)Db::value('SELECT COUNT(*) FROM questions'),
    'Chapters'  => (int)Db::value('SELECT COUNT(*) FROM chapters'),
    'Attempts'  => (int)Db::value('SELECT COUNT(*) FROM quiz_attempts'),
    'Staff accounts' => (int)Db::value('SELECT COUNT(*) FROM admin_users WHERE is_active = 1'),
];

// Who is being kept out right now, and by how many tries.
$failed = Db::all(
    'SELECT username, ip_address, COUNT(*) AS tries, MAX(attempted_at) AS last_try
       FROM login_attempts
      WHERE attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
      GROUP BY username, ip_address
      ORDER BY last_try DESC
      LIMIT 20'
);

$pageTitle = 'Super admin';
$area      = AREA_SUPER;
$navKey    = 'super-home';
require __DIR__ . '/../includes/header.php';
?>

<?php if (SiteProfile::needsSetup()): ?>
    <div class="notice notice-info">
        This site is newly installed. Tell it what kind of institute it is for, and it sets up the subjects and courses.
        <a href="<?= e(url('super/setup.php')) ?>">Open Site profile</a>
    </div>
<?php endif; ?>

<?php if ($maintenance): ?>
    <div class="notice notice-warn">
        Maintenance mode is on. Students and other staff see a "come back later" page.
        <a href="<?= e(url('super/app.php')) ?>#maintenance">Switch it off</a>
    </div>
<?php endif; ?>

<div class="stat-grid">
    <div class="stat-card">
        <div class="stat-val"><?= $maintenance ? 'Closed' : 'Open' ?></div>
        <div class="stat-label">Site status</div>
    </div>
    <div class="stat-card">
        <div class="stat-val"><?= e(human_bytes($dbBytes)) ?></div>
        <div class="stat-label">Database</div>
    </div>
    <div class="stat-card">
        <div class="stat-val"><?= e(human_bytes($uploadBytes)) ?></div>
        <div class="stat-label"><?= number_format($uploadFiles) ?> uploaded images</div>
    </div>
    <div class="stat-card">
        <div class="stat-val"><?= e(human_bytes($logBytes)) ?></div>
        <div class="stat-label">Error log</div>
    </div>
</div>

<div class="panel">
    <div class="panel-head">This install</div>
    <div class="table-wrap">
        <table class="table">
            <tbody>
                <tr>
                    <td>App version</td>
                    <td class="num"><?= e(APP_VERSION) ?></td>
                </tr>
                <?php if ($installedAt): ?>
                    <tr>
                        <td>Installed</td>
                        <td class="num"><?= e(fmt_datetime($installedAt)) ?><?= $installedVersion !== '' ? ', version ' . e($installedVersion) : '' ?></td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($counts as $label => $n): ?>
                    <tr>
                        <td><?= e($label) ?></td>
                        <td class="num"><?= number_format($n) ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr>
                    <td>Last database backup downloaded</td>
                    <td class="num"><?= $lastBackup ? e(fmt_datetime($lastBackup)) : 'Never' ?></td>
                </tr>
                <tr>
                    <td>Mode</td>
                    <td class="num"><?= e(APP_ENV) ?></td>
                </tr>
                <tr>
                    <td>PHP</td>
                    <td class="num"><?= e(PHP_VERSION) ?></td>
                </tr>
                <tr>
                    <td>Database server</td>
                    <td class="num"><?= e((string)Db::value('SELECT VERSION()')) ?></td>
                </tr>
                <tr>
                    <td>Largest upload PHP accepts</td>
                    <td class="num"><?= e((string)ini_get('upload_max_filesize')) ?> per file, <?= e((string)ini_get('post_max_size')) ?> per request</td>
                </tr>
                <tr>
                    <td>Word import (zip, dom)</td>
                    <td class="num"><?= extension_loaded('zip') && extension_loaded('dom') ? 'Available' : 'Missing — bulk upload will not work' ?></td>
                </tr>
                <tr>
                    <td>Error log file</td>
                    <td class="num"><?= APP_LOG !== null ? 'logs/app-error.log' : 'Not writable — errors go to the server\'s own log' ?></td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<div class="panel">
    <div class="panel-head">Failed sign-ins in the last 15 minutes</div>
    <?php if (!$failed): ?>
        <div class="panel-body">
            <p class="hint">None. Nobody is locked out.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Username tried</th>
                        <th>From</th>
                        <th class="num">Tries</th>
                        <th>Last try</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($failed as $row): ?>
                        <tr>
                            <td><?= e($row['username']) ?></td>
                            <td><?= e($row['ip_address']) ?></td>
                            <td class="num"><?= (int)$row['tries'] ?></td>
                            <td><?= e(fmt_datetime($row['last_try'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="panel-body">
            <form method="post" action="index.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="clear_locks">
                <button type="submit" class="btn">Clear these and let them try again</button>
                <p class="hint">Five wrong passwords lock a sign-in for fifteen minutes. Use this when a colleague has locked themselves out.</p>
            </form>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
