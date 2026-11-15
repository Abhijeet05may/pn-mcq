<?php

/**
 * sitemap.xml, served from here (see .htaccess): every public page that
 * exists with today's settings (PublicSite::PAGES), then each published
 * blog post. The pages' date is the one the content file carries, so the
 * sitemap and the pages never disagree.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';

$x = PublicSite::ctx();
$updated = $x['c']['updated'];

$urls = [];
foreach (PublicSite::PAGES as $key => $_) {
    if (PublicSite::has($key)) {
        $urls[] = [PublicSite::abs($key), $updated];
    }
}
if (PublicSite::has('blog') && class_exists('Blog')) {
    foreach (Blog::sitemap() as [$path, $date]) {
        $urls[] = [public_url($path), $date];
    }
}

foreach ($x['coursePages'] as $p) {
    $urls[] = [public_url(CoursePage::path($p)), substr((string)($p['updated_at'] ?: $p['created_at']), 0, 10)];
}

header('Content-Type: application/xml; charset=utf-8');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
<?php foreach ($urls as [$loc, $date]): ?>
  <url>
    <loc><?= e($loc) ?></loc>
    <lastmod><?= e($date) ?></lastmod>
  </url>
<?php endforeach; ?>
</urlset>
