<?php

/**
 * sitemap.xml, served from here (see .htaccess). One page today: the
 * homepage is the only page meant for search results. Its date is the
 * one the homepage content carries, so the two never disagree.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';

$build = require __DIR__ . '/includes/home_content.php';
$content = $build([
    'brand' => brand_name(), 'loginMode' => Student::loginMode(),
    'showResult' => false, 'showSolutions' => false, 'ai' => false,
    'leaderboard' => false, 'phone' => '', 'email' => '', 'whatsapp' => '',
]);

header('Content-Type: application/xml; charset=utf-8');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
  <url>
    <loc><?= e(public_url('')) ?></loc>
    <lastmod><?= e($content['updated']) ?></lastmod>
  </url>
</urlset>
