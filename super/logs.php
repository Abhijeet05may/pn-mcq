<?php

/**
 * Super admin: the error log, readable from a browser.
 *
 * In production PHP errors are logged and never shown. That keeps SQL
 * and file paths away from students, and on shared hosting it also
 * used to keep them away from the one person who needed them. This
 * page is the other half of that arrangement.
 *
 * Super admin only: a log line can hold a query, a path or a
 * student's input.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

/** How much of the end of the file is read. A log can grow without limit; this page must not. */
const LOG_TAIL_BYTES = 512 * 1024;

$logFile = APP_LOG;
if ($logFile === null) {
    // logs/ is not writable, so the app could not point PHP at its own
    // file. Fall back to wherever PHP says it is logging, if we may read it.
    $phpLog  = (string)ini_get('error_log');
    $logFile = $phpLog !== '' && is_file($phpLog) && is_readable($phpLog) ? $phpLog : null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'download' && $logFile !== null && is_file($logFile)) {
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="error-log-' . date('Y-m-d_Hi') . '.txt"');
        header('Content-Length: ' . filesize($logFile));
        readfile($logFile);
        exit;
    }

    // Only the app's own file is ever emptied. The server's log, when
    // that is what is being shown, belongs to the host.
    if ($action === 'clear' && APP_LOG !== null) {
        if (is_file(APP_LOG)) {
            file_put_contents(APP_LOG, '');
        }
        error_log('Error log cleared by ' . (Auth::user()['name'] ?? 'super admin'));
        flash('The error log has been emptied.');
    }
    redirect('super/logs.php');
}

$show   = (int)($_GET['show'] ?? 200);
$show   = in_array($show, [100, 200, 500, 1000], true) ? $show : 200;
$search = trim((string)($_GET['q'] ?? ''));

$lines     = [];
$totalSize = 0;
$truncated = false;

if ($logFile !== null && is_file($logFile)) {
    $totalSize = (int)filesize($logFile);
    $handle = fopen($logFile, 'rb');
    if ($handle !== false) {
        if ($totalSize > LOG_TAIL_BYTES) {
            fseek($handle, -LOG_TAIL_BYTES, SEEK_END);
            fgets($handle); // the first line is probably cut in half; drop it
            $truncated = true;
        }
        $lines = preg_split('/\r\n|\r|\n/', (string)stream_get_contents($handle));
        fclose($handle);
    }
    $lines = array_values(array_filter($lines, static fn(string $l): bool => trim($l) !== ''));

    if ($search !== '') {
        $lines = array_values(array_filter(
            $lines,
            static fn(string $l): bool => stripos($l, $search) !== false
        ));
    }
    $matching = count($lines);
    $lines = array_reverse(array_slice($lines, -$show)); // newest first
}

$pageTitle = 'Error log';
$area      = AREA_SUPER;
$navKey    = 'super-logs';
require __DIR__ . '/../includes/header.php';
?>

<?php if ($logFile === null): ?>
    <div class="notice notice-warn">
        There is no log this page can read. The <code>logs/</code> folder is missing or not writable, and the
        server's own error log is somewhere this account cannot open. Create <code>logs/</code> beside
        <code>uploads/</code> and make it writable; errors will be collected there from then on.
    </div>
<?php else: ?>

    <div class="panel">
        <div class="panel-body">
            <form method="get" action="logs.php" style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: flex-end;">
                <div class="form-group" style="margin-bottom: 0; flex: 1; min-width: 200px;">
                    <label class="form-label" for="l-q">Find text</label>
                    <input type="text" id="l-q" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Fatal, a file name, a word from the message">
                </div>
                <div class="form-group" style="margin-bottom: 0;">
                    <label class="form-label" for="l-show">Show</label>
                    <select id="l-show" name="show" class="form-control">
                        <?php foreach ([100, 200, 500, 1000] as $n): ?>
                            <option value="<?= $n ?>" <?= $show === $n ? 'selected' : '' ?>>Latest <?= $n ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <button type="submit" class="btn btn-primary">Show</button>
                    <a href="logs.php" class="btn">Reset</a>
                </div>
            </form>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">
            <?= APP_LOG !== null ? 'logs/app-error.log' : 'Server error log' ?>
            <span class="hint" style="font-weight: normal; margin-left: var(--space-2);">
                <?= number_format($totalSize / 1024, 1) ?> KB
            </span>
        </div>

        <?php if (!$lines): ?>
            <div class="panel-body">
                <p class="hint">
                    <?= $search !== '' ? 'Nothing in the log matches that.' : 'The log is empty. Nothing has gone wrong since it was last cleared.' ?>
                </p>
            </div>
        <?php else: ?>
            <div class="panel-body">
                <p class="hint">
                    Newest first. Showing <?= count($lines) ?> of <?= number_format($matching) ?> line<?= $matching === 1 ? '' : 's' ?><?= $search !== '' ? ' that match' : '' ?>.
                    <?php if ($truncated): ?>
                        Only the last <?= (int)(LOG_TAIL_BYTES / 1024) ?> KB of the file is read here; download it for the rest.
                    <?php endif; ?>
                </p>
                <pre class="log-view"><?php foreach ($lines as $line): ?><?= e($line) ?>

<?php endforeach; ?></pre>
            </div>
        <?php endif; ?>

        <div class="panel-body" style="display: flex; gap: var(--space-3); flex-wrap: wrap; border-top: 1px solid var(--border);">
            <form method="post" action="logs.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="download">
                <button type="submit" class="btn">Download the whole log</button>
            </form>
            <?php if (APP_LOG !== null): ?>
                <form method="post" action="logs.php" onsubmit="return confirm('Empty the error log? Download it first if you might need it.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="clear">
                    <button type="submit" class="btn btn-danger">Empty the log</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

<?php endif; ?>

<style>
    .log-view {
        margin: 0;
        padding: var(--space-3);
        max-height: 70vh;
        overflow: auto;
        font-family: var(--font-mono, monospace);
        font-size: 12px;
        line-height: 1.5;
        white-space: pre-wrap;
        overflow-wrap: anywhere;
        background: var(--surface-sunken);
        border: 1px solid var(--border);
        border-radius: var(--radius);
        color: var(--text);
    }
</style>

<?php require __DIR__ . '/../includes/footer.php'; ?>
