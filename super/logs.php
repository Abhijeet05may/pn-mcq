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

$entries   = [];
$totalSize = 0;
$truncated = false;
$matching  = 0;
$recent    = 0;
$lastAt    = null;

/** fatal, warning, notice or app: how loud a log entry is. */
$levelOf = static function (string $msg): string {
    return match (true) {
        (bool)preg_match('/PHP (Fatal|Parse) error|Uncaught /i', $msg) => 'fatal',
        (bool)preg_match('/PHP Warning/i', $msg) => 'warning',
        (bool)preg_match('/PHP (Notice|Deprecated)/i', $msg) => 'notice',
        default => 'app',
    };
};

if ($logFile !== null && is_file($logFile)) {
    $totalSize = (int)filesize($logFile);
    $handle = fopen($logFile, 'rb');
    $raw = [];
    if ($handle !== false) {
        if ($totalSize > LOG_TAIL_BYTES) {
            fseek($handle, -LOG_TAIL_BYTES, SEEK_END);
            fgets($handle); // the first line is probably cut in half; drop it
            $truncated = true;
        }
        $raw = preg_split('/\r\n|\r|\n/', (string)stream_get_contents($handle)) ?: [];
        fclose($handle);
    }
    // One entry per "[date] message"; the lines after it (a stack trace) belong to it.
    foreach ($raw as $line) {
        if (trim($line) === '') {
            continue;
        }
        if (preg_match('/^\[([^\]]+)\]\s?(.*)$/', $line, $m) && ($ts = strtotime(preg_replace('/\s+[A-Za-z_]+\/[A-Za-z_\/]+$/', '', $m[1]))) !== false) {
            // The same message again within a minute (a loop, a page drawing a
            // warning per row) is one entry, counted, not a screenful of copies.
            $last = $entries ? $entries[count($entries) - 1] : null;
            if ($last && $last['msg'] === $m[2] && !$last['more'] && $last['at'] !== null && $ts - $last['at'] <= 60) {
                $entries[count($entries) - 1]['times']++;
                continue;
            }
            $entries[] = ['at' => $ts, 'msg' => $m[2], 'more' => [], 'times' => 1];
        } elseif ($entries) {
            $entries[count($entries) - 1]['more'][] = $line;
        } else {
            $entries[] = ['at' => null, 'msg' => $line, 'more' => [], 'times' => 1];
        }
    }
    foreach ($entries as $en) {
        if ($en['at'] !== null && $en['at'] >= time() - 86400) {
            $recent += $en['times'];
        }
    }
    $lastAt = $entries ? end($entries)['at'] : null;
    if ($search !== '') {
        $entries = array_values(array_filter($entries, static fn(array $en): bool =>
            stripos($en['msg'] . "\n" . implode("\n", $en['more']), $search) !== false));
    }
    $matching = count($entries);
    $entries = array_reverse(array_slice($entries, -$show)); // newest first
    foreach ($entries as &$en) {
        $en['level'] = $levelOf($en['msg'] . ' ' . implode(' ', $en['more']));
    }
    unset($en);
}
$levels = ['fatal' => 0, 'warning' => 0, 'notice' => 0, 'app' => 0];
foreach ($entries as $en) {
    $levels[$en['level']]++;
}
$ago = static function (?int $ts): string {
    if ($ts === null) {
        return '';
    }
    $s = max(0, time() - $ts);
    return match (true) {
        $s < 90    => 'just now',
        $s < 3600  => round($s / 60) . ' min ago',
        $s < 86400 => ($h = (int)round($s / 3600)) . ($h === 1 ? ' hour ago' : ' hours ago'),
        default    => ($d = (int)round($s / 86400)) . ($d === 1 ? ' day ago' : ' days ago'),
    };
};
$levelLabel = ['fatal' => 'Fatal', 'warning' => 'Warning', 'notice' => 'Notice', 'app' => 'App'];

$pageTitle = 'Error log';
$area      = AREA_SUPER;
$navKey    = 'super-logs';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';
?>
<?= pp_assets() ?>
<style>
    .lg-bar { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: center; justify-content: space-between; padding: var(--space-3) var(--space-4); border-bottom: 1px solid var(--border); }
    .lg-find { display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: center; }
    .lg-find .form-control { width: auto; }
    .lg-find input[type=search] { min-width: 240px; }
    .lg-tabs { display: flex; flex-wrap: wrap; gap: var(--space-2); }
    .lg-tab { padding: 5px 12px; border-radius: var(--radius-pill); border: 1px solid var(--border); color: var(--text-secondary); font: inherit; font-size: 13px; background: var(--surface-raised); cursor: pointer; }
    .lg-tab b { font-weight: 600; color: var(--text-muted); margin-left: 4px; }
    .lg-tab[aria-pressed="true"] { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); }
    .lg-list { list-style: none; margin: 0; padding: 0; max-height: 70vh; overflow: auto; }
    .lg-item { display: grid; grid-template-columns: 130px 78px minmax(0, 1fr); gap: var(--space-3); align-items: start; padding: 10px var(--space-4); border-top: 1px solid var(--border); }
    .lg-item:first-child { border-top: 0; }
    .lg-item[hidden] { display: none; }
    @media (max-width: 720px) { .lg-item { grid-template-columns: minmax(0, 1fr) auto; } .lg-msg { grid-column: 1 / -1; } }
    .lg-when { font-size: 12px; color: var(--text-muted); line-height: 1.4; }
    .lg-when b { display: block; color: var(--text-secondary); font-weight: 600; }
    .lg-lv { justify-self: start; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: var(--radius-pill); background: var(--surface-sunken); color: var(--text-secondary); }
    .lg-lv.is-fatal { background: var(--state-danger-soft); color: var(--state-danger); }
    .lg-lv.is-warning { background: var(--state-warning-soft); color: var(--state-warning); }
    .lg-msg { font-family: var(--font-mono); font-size: 12px; line-height: 1.55; color: var(--text-primary); white-space: pre-wrap; overflow-wrap: anywhere; margin: 0; }
    .lg-msg details summary { cursor: pointer; color: var(--text-muted); font-family: var(--font-ui); font-size: 12px; margin-top: 4px; }
    .lg-msg mark { background: var(--state-warning-soft); color: inherit; border-radius: 2px; }
    .lg-times { display: inline-block; font-family: var(--font-ui); font-size: 11px; font-weight: 700; padding: 0 6px; border-radius: var(--radius-pill); background: var(--surface-sunken); color: var(--text-secondary); }
    .lg-empty { padding: var(--space-6) var(--space-4); text-align: center; color: var(--text-muted); }
</style>

<?php if ($logFile === null): ?>
    <div class="notice notice-warn">
        There is no log this page can read. The <code>logs/</code> folder is missing or not writable, and the
        server's own error log is somewhere this account cannot open. Create <code>logs/</code> beside
        <code>uploads/</code> and make it writable; errors will be collected there from then on.
    </div>
<?php else: ?>

<div class="ps-head">
    <div class="grow">
        <h2><?= APP_LOG !== null ? 'logs/app-error.log' : 'Server error log' ?></h2>
        <p>What went wrong, newest first. Students never see these; a line can hold a query, a path or a student's input, so the page is the super admin's only.</p>
    </div>
    <div class="ps-actions">
        <form method="post" action="logs.php" style="margin: 0;">
            <?= csrf_field() ?><input type="hidden" name="action" value="download">
            <button type="submit" class="btn">Download the whole log</button>
        </form>
        <?php if (APP_LOG !== null): ?><?= pp_button('clear', 'Empty the log', 'btn') ?><?php endif; ?>
    </div>
</div>

<div class="ps-figs">
    <div class="ps-fig"><b><?= number_format($totalSize / 1024, 1) ?> KB</b><span>Size of the file</span></div>
    <div class="ps-fig"><b><?= number_format($recent) ?></b><span>Entries in the last day<?= $truncated ? ' (of the part read)' : '' ?></span></div>
    <div class="ps-fig"><b style="font-size: 18px;"><?= $lastAt ? e($ago($lastAt)) : 'None' ?></b><span><?= $lastAt ? 'Latest entry, ' . e(date('d M Y, H:i', $lastAt)) : 'The log is empty' ?></span></div>
</div>

<div class="panel">
    <div class="lg-bar">
        <div class="lg-tabs" role="group" aria-label="Show">
            <button type="button" class="lg-tab" data-level="" aria-pressed="true">All<b><?= count($entries) ?></b></button>
            <?php foreach ($levels as $lv => $n): if (!$n) continue; ?>
                <button type="button" class="lg-tab" data-level="<?= e($lv) ?>" aria-pressed="false"><?= e($levelLabel[$lv]) ?><b><?= $n ?></b></button>
            <?php endforeach; ?>
        </div>
        <form method="get" action="logs.php" class="lg-find">
            <input type="search" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Find text: Fatal, a file, a word" aria-label="Find text">
            <select name="show" class="form-control" aria-label="How many">
                <?php foreach ([100, 200, 500, 1000] as $n): ?>
                    <option value="<?= $n ?>" <?= $show === $n ? 'selected' : '' ?>>Latest <?= $n ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-primary">Show</button>
            <?php if ($search !== '' || $show !== 200): ?><a href="logs.php" class="btn">Reset</a><?php endif; ?>
        </form>
    </div>
    <?php if (!$entries): ?>
        <div class="lg-empty"><?= $search !== '' ? 'Nothing in the log matches that.' : 'The log is empty. Nothing has gone wrong since it was last cleared.' ?></div>
    <?php else: ?>
        <p class="hint" style="margin: var(--space-3) var(--space-4) 0;">
            Showing <?= count($entries) ?> of <?= number_format($matching) ?> <?= $matching === 1 ? 'entry' : 'entries' ?><?= $search !== '' ? ' that match' : '' ?>.
            <?php if ($truncated): ?>Only the last <?= (int)(LOG_TAIL_BYTES / 1024) ?> KB of the file is read here; download it for the rest.<?php endif; ?>
        </p>
        <ul class="lg-list" id="lg-list">
            <?php foreach ($entries as $en):
                $msg = e($en['msg']);
                if ($search !== '') {
                    $msg = (string)preg_replace('/' . preg_quote(e($search), '/') . '/i', '<mark>$0</mark>', $msg);
                } ?>
                <li class="lg-item" data-level="<?= e($en['level']) ?>">
                    <span class="lg-when"><?php if ($en['at'] !== null): ?><b><?= e($ago($en['at'])) ?></b><?= e(date('d M, H:i:s', $en['at'])) ?><?php endif; ?></span>
                    <span class="lg-lv is-<?= e($en['level']) ?>"><?= e($levelLabel[$en['level']]) ?></span>
                    <div class="lg-msg"><?php if ($en['times'] > 1): ?><span class="lg-times" title="The same line <?= (int)$en['times'] ?> times within a minute">×<?= (int)$en['times'] ?></span> <?php endif; ?><?= $msg ?><?php if ($en['more']): ?><details><summary><?= count($en['more']) ?> more <?= count($en['more']) === 1 ? 'line' : 'lines' ?></summary><?= e(implode("\n", $en['more'])) ?></details><?php endif; ?></div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>

<?php if (APP_LOG !== null): ?>
<?= pp_open('clear', 'Empty the error log?', 'Everything in logs/app-error.log is deleted. One line saying who emptied it is written.', false, 'small') ?>
<form method="post" action="logs.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="clear">
    <div class="pp-body">
        <p class="pp-warn" style="margin: 0;">This cannot be undone. Download the log first if you might need it to find a problem.</p>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-danger">Empty the log</button></div>
</form>
<?= pp_close() ?>
<?php endif; ?>

<script>
(function () {
    var list = document.getElementById('lg-list');
    if (!list) return;
    var tabs = document.querySelectorAll('.lg-tab');
    tabs.forEach(function (t) {
        t.addEventListener('click', function () {
            tabs.forEach(function (o) { o.setAttribute('aria-pressed', String(o === t)); });
            list.querySelectorAll('.lg-item').forEach(function (li) { li.hidden = t.dataset.level !== '' && li.dataset.level !== t.dataset.level; });
        });
    });
})();
</script>

<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
