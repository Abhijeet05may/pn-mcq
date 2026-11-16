<?php

/**
 * The blog's list: published posts, newest first, with categories, a
 * search box and pages of Blog::PER_PAGE. A category page is its own
 * search result; a search or a later page is not (noindex, follow).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/public_shell.php';
Features::guard('blog');

$x = PublicSite::ctx();
$c = $x['c'];
$pg = $c['pages']['blog'];

$cats = Blog::categories();
$cat = (string)($_GET['c'] ?? '');
$cat = isset($cats[$cat]) ? $cat : '';
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
$page = max(1, (int)($_GET['p'] ?? 1));
$res = Blog::list($page, $cat, $q);
$pages = max(1, (int)ceil($res['total'] / Blog::PER_PAGE));
if ($page > $pages && $res['total'] > 0) {
    http_response_code(404);
}

$link = static function (array $over = []) use ($cat, $q): string {
    $p = array_filter(['c' => $cat, 'q' => $q] + [], static fn($v) => $v !== '');
    $p = array_filter(array_merge($p, $over), static fn($v) => $v !== '' && $v !== 1);
    return PublicSite::href('blog') . ($p ? '?' . http_build_query($p) : '');
};
$canonical = PublicSite::abs('blog') . ($cat !== '' ? '?' . http_build_query(['c' => $cat]) : '');

$items = [];
foreach ($res['rows'] as $i => $p) {
    $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'url' => public_url(Blog::path($p)), 'name' => (string)$p['title']];
}

pub_open([
    'key'         => 'blog',
    'title'       => $cat !== '' ? $cat . ' articles | {brand} blog' : $pg['title'],
    'description' => $cat !== '' ? "Articles on $cat from the {brand} blog, for " . PublicSite::word('prep') . " preparation." : $pg['description'],
    'crumbs'      => $cat !== '' ? [['Blog', PublicSite::abs('blog')], $cat] : ['Blog'],
    'canonical'   => $canonical,
    'robots'      => ($q !== '' || $page > 1) ? 'noindex, follow' : null,
    'page_type'   => 'CollectionPage',
    'ld'          => $items ? [['@type' => 'ItemList', '@id' => $canonical . '#posts', 'itemListElement' => $items]] : [],
]);
pub_page_head($pg['kicker'], $cat !== '' ? $cat : $pg['h1'], $pg['lead']);
?>
    <section class="h-sec h-sec-tight" aria-label="Articles">
        <div class="h-wrap">
            <div class="h-blog-bar">
                <?php if ($cats): ?>
                    <ul class="h-cats" aria-label="Categories">
                        <li><a href="<?= e(PublicSite::href('blog')) ?>"<?= $cat === '' ? ' aria-current="page"' : '' ?>>All</a></li>
                        <?php foreach ($cats as $name => $n): ?>
                            <li><a href="<?= e(PublicSite::href('blog') . '?' . http_build_query(['c' => $name])) ?>"<?= $cat === $name ? ' aria-current="page"' : '' ?>><?= e($name) ?> (<?= $n ?>)</a></li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?><span></span><?php endif; ?>
                <form class="h-blog-search" method="get" action="<?= e(PublicSite::href('blog')) ?>" role="search">
                    <?php if ($cat !== ''): ?><input type="hidden" name="c" value="<?= e($cat) ?>"><?php endif; ?>
                    <label class="h-sr" for="blog-q">Search the blog</label>
                    <input type="search" id="blog-q" name="q" value="<?= e($q) ?>" placeholder="Search articles">
                    <button class="h-btn ghost sm" type="submit">Search</button>
                </form>
            </div>

            <?php if ($q !== ''): ?>
                <p class="h-dim"><?= (int)$res['total'] ?> article<?= $res['total'] === 1 ? '' : 's' ?> found for “<?= e($q) ?>”. <a class="h-links" href="<?= e($link(['q' => '', 'p' => 1])) ?>">Clear the search</a></p>
            <?php endif; ?>

            <?php if (!$res['rows']): ?>
                <div class="h-card h-center">
                    <h2 class="h-related-title"><?= $q !== '' ? 'No article matches that' : 'Articles are on their way' ?></h2>
                    <p><?= $q !== '' ? 'Try a shorter word, or read the study guide.' : 'The first articles are being written. Meanwhile, the study guide covers how to prepare.' ?></p>
                    <?php pub_more('guide', 'Read the study guide', '', true); ?>
                </div>
            <?php else: ?>
                <ul class="h-posts">
                    <?php foreach ($res['rows'] as $p): ?><li><?php pub_post_card($p, 'h2'); ?></li><?php endforeach; ?>
                </ul>
                <?php if ($pages > 1): ?>
                    <nav class="h-pager" aria-label="Pages">
                        <?php for ($i = 1; $i <= $pages; $i++): ?>
                            <?php if ($i === $page): ?><span aria-current="page"><?= $i ?></span><?php else: ?><a href="<?= e($link(['p' => $i])) ?>"><?= $i ?></a><?php endif; ?>
                        <?php endfor; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
<?php
pub_related([
    ['guide', 'book', 'The ten-step guide to preparing with practice tests.'],
    ['exams', 'target', 'Each exam\'s pattern and marking.'],
    ['features', 'spark', 'What comes with every test.'],
]);
pub_cta();
pub_close();
