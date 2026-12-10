<?php

/**
 * Nightly database backup, run by the host's scheduler (cron), never by a
 * browser.
 *
 * Writes one dated, gzipped .sql into the backup folder (outside the web
 * root; see Backup::dir()) and keeps the newest Backup::KEEP; then removes
 * personal data past the periods in the Privacy Policy (lib/Retention.php),
 * works out students' results for each question (lib/ItemStats.php),
 * and gives the badges settled by tests that finished lately (lib/Badges.php).
 * Prints a line for each, which the host can e-mail; exits 1 on failure so
 * the scheduler knows.
 *
 * Hostinger: hPanel > Advanced > Cron Jobs > "Custom", every day at, say,
 * 02:30, command:
 *
 *     /usr/bin/php /home/USER/domains/SITE/public_html/cron/backup.php
 *
 * The exact command for this installation is shown on Super admin >
 * Backup.
 */

declare(strict_types=1);

// Command line only. Over the web it does not exist; cron/.htaccess
// refuses the folder as well.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/config.php';

@set_time_limit(0);
$failed = false;
try {
    $r = Backup::toFile();
    set_setting('last_auto_backup_at', date('Y-m-d H:i:s'));
    echo sprintf("Backup written: %s (%.1f MB)%s\n", $r['file'], $r['bytes'] / 1048576,
        $r['deleted'] ? ', ' . $r['deleted'] . ' older removed' : '');
} catch (Throwable $e) {
    error_log('Nightly backup failed: ' . $e->getMessage());
    fwrite(STDERR, 'Backup failed: ' . $e->getMessage() . "\n");
    $failed = true;
}

// Then personal data past its time (lib/Retention.php), on the same
// nightly run so the host needs one cron job, not two. After the backup,
// so tonight's copy is whole; it ages out of the backups in 14 days.
try {
    $done = array_filter(Retention::run());
    echo 'Old personal data removed: ' . ($done ? http_build_query($done, '', ', ') : 'nothing due') . "\n";
} catch (Throwable $e) {
    error_log('Nightly retention failed: ' . $e->getMessage());
    fwrite(STDERR, 'Retention failed: ' . $e->getMessage() . "\n");
    $failed = true;
}

// What students' answers say about each question (lib/ItemStats.php):
// read by staff only, so a night it fails just leaves yesterday's figures.
if (ItemStats::ready()) {
    try {
        $r = ItemStats::refresh();
        echo 'Question results: ' . $r['questions'] . ' questions, ' . $r['doubts'] . ' keys in doubt (' . $r['seconds'] . " s)\n";
    } catch (Throwable $e) {
        error_log('Nightly question results failed: ' . $e->getMessage());
        fwrite(STDERR, 'Question results failed: ' . $e->getMessage() . "\n");
        $failed = true;
    }
}

// Badges (lib/Badges.php): a first place is settled only once its test has
// finished, so the accounts of tests that finished lately are checked again.
if (Badges::ready()) {
    echo 'Badges: ' . Badges::sweep() . " accounts checked
";
}

// DPP drafts the AI wrote (lib/Dpp.php): kept Dpp::KEEP_DAYS, with any
// picture of a teacher's notes still waiting.
if (Dpp::ready()) {
    try {
        echo 'Old DPP drafts deleted: ' . Dpp::purgeOld() . "\n";
    } catch (Throwable $e) {
        error_log('Nightly DPP draft clean-up failed: ' . $e->getMessage());
    }
}
exit($failed ? 1 : 0);
