<?php

/**
 * The blog as an RSS feed: the twenty newest published posts, title,
 * summary and link. Plain text only, escaped.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
Features::guard('blog');

$brand = brand_name();
$posts = Blog::latest(20);

header('Content-Type: application/rss+xml; charset=utf-8');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">
<channel>
  <title><?= e($brand) ?> blog</title>
  <link><?= e(public_url('blog/')) ?></link>
  <atom:link href="<?= e(public_url('blog/feed.php')) ?>" rel="self" type="application/rss+xml"/>
  <description>Articles on preparing for <?= e(PublicSite::word('prep')) ?>.</description>
  <language>en-in</language>
<?php foreach ($posts as $p): ?>
  <item>
    <title><?= e($p['title']) ?></title>
    <link><?= e(public_url(Blog::path($p))) ?></link>
    <guid isPermaLink="true"><?= e(public_url(Blog::path($p))) ?></guid>
    <pubDate><?= e(date(DATE_RSS, strtotime((string)$p['published_at']))) ?></pubDate>
    <?php if ($p['category'] !== ''): ?><category><?= e($p['category']) ?></category><?php endif; ?>
    <description><?= e($p['summary']) ?></description>
  </item>
<?php endforeach; ?>
</channel>
</rss>
