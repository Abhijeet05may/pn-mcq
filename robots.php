<?php

/**
 * robots.txt, served from here (see .htaccess) so the sitemap line names
 * whatever host the site runs on; a static file would need the domain
 * written into it.
 *
 * Staff areas are closed to crawlers outright. The student pages are
 * left crawlable on purpose: they answer with a noindex header (see
 * config.php), and a crawler can only see that header if it may fetch
 * the page.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';

header('Content-Type: text/plain; charset=utf-8');

$base = BASE_URL . '/';
$lines = ['User-agent: *'];
foreach (['admin/', 'qbank/', 'super/', 'sync/', 'tools/', 'cron/', 'config/', 'lib/', 'includes/', 'migrations/', 'logs/', 'uploads/temp/'] as $dir) {
    $lines[] = 'Disallow: ' . $base . $dir;
}
$lines[] = 'Allow: ' . $base;
$lines[] = '';
$lines[] = 'Sitemap: ' . public_url('sitemap.xml');

echo implode("\n", $lines) . "\n";
