<?php

/**
 * One blog post, at blog/<slug> (rewritten here in .htaccess). A draft,
 * or a post whose date is still to come, answers 404, except to signed-in
 * staff previewing it (?preview=1), and then it is noindex.
 *
 * The body is Blog::render()'s HTML: escaped, with only the tags it adds.
 * Maths is drawn by the self-hosted KaTeX, loaded only when the post has
 * any.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/public_shell.php';
Features::guard('blog');

$slug = (string)($_GET['s'] ?? '');
$preview = isset($_GET['preview']) && Auth::check();
$post = preg_match('/^[a-z0-9-]{1,120}$/', $slug) ? Blog::bySlug($slug, $preview) : null;
if (!$post) {
    http_response_code(404);
    header('X-Robots-Tag: noindex');
    $x = PublicSite::ctx();
    pub_open(['key' => 'blog', 'title' => 'Article not found | {brand}', 'description' => 'This article is not here. It may have moved.', 'crumbs' => [['Blog', PublicSite::abs('blog')], 'Not found'], 'robots' => 'noindex, follow']);
    pub_page_head('Blog', 'This article is not here', 'It may have moved, or the address may be mistyped. The latest articles are on the blog.');
    echo '<div class="h-wrap">';
    pub_more('blog', 'Go to the blog');
    echo '</div>';
    pub_close();
    exit;
}

$x = PublicSite::ctx();
$self = public_url(Blog::path($post));
$cover = $post['cover_image'] ? public_url(ltrim((string)preg_replace('#^(\.\./)+#', '', (string)$post['cover_image']), '/')) : null;
$hasMath = str_contains((string)$post['body'], '$');
$toc = Blog::toc((string)$post['body']);
$related = Blog::related($post, 3);
$published = (string)$post['published_at'];
$modified = (string)($post['updated_at'] ?: $published);
$author = trim((string)$post['author_name']);
$minutes = Blog::minutes((string)$post['body']);

$head = '';
if ($hasMath) {
    $head = '<link rel="stylesheet" href="' . e(asset_url('assets/vendor/katex/katex.min.css')) . '">'
        . '<script defer src="' . e(asset_url('assets/vendor/katex/katex.min.js')) . '"></script>'
        . '<script defer src="' . e(asset_url('assets/vendor/katex/contrib/auto-render.min.js')) . '"></script>';
}
$head .= '<meta property="article:published_time" content="' . e(date('c', strtotime($published ?: 'now'))) . '">'
    . '<meta property="article:modified_time" content="' . e(date('c', strtotime($modified ?: 'now'))) . '">'
    . ($post['category'] !== '' ? '<meta property="article:section" content="' . e($post['category']) . '">' : '');

$crumbs = [['Blog', PublicSite::abs('blog')]];
if ($post['category'] !== '') {
    $crumbs[] = [(string)$post['category'], PublicSite::abs('blog') . '?' . http_build_query(['c' => $post['category']])];
}
$crumbs[] = (string)$post['title'];

pub_open([
    'key'         => 'blog',
    'title'       => $post['title'] . ' | {brand}',
    'description' => $post['summary'] !== '' ? (string)$post['summary'] : mb_strimwidth(strip_tags(Blog::render((string)$post['body'])), 0, 160, '…'),
    'crumbs'      => $crumbs,
    'canonical'   => $self,
    'og_type'     => 'article',
    'image'       => $cover,
    'updated'     => substr($modified, 0, 10),
    'robots'      => $post['status'] !== 'published' ? 'noindex, nofollow' : null,
    'head'        => $head,
    'ld'          => [[
        '@type' => 'BlogPosting', '@id' => $self . '#article', 'headline' => (string)$post['title'],
        'description' => (string)$post['summary'], 'inLanguage' => 'en-IN', 'mainEntityOfPage' => $self,
        'datePublished' => date('c', strtotime($published ?: 'now')), 'dateModified' => date('c', strtotime($modified ?: 'now')),
        'author' => $author !== '' ? ['@type' => 'Person', 'name' => $author] : ['@id' => public_url('') . '#organization'],
        'publisher' => ['@id' => public_url('') . '#organization'],
        'image' => $cover ?? (PublicSite::shareImage() ?: null),
        'wordCount' => str_word_count(strip_tags((string)$post['body'])),
        'articleSection' => (string)$post['category'],
    ]],
]);
?>
    <section class="h-phero" id="hero-actions" aria-labelledby="page-title">
        <div class="h-wrap h-article">
            <nav class="h-crumbs" aria-label="Breadcrumb">
                <ol>
                    <li><a href="<?= e(url('')) ?>">Home</a></li>
                    <li><a href="<?= e(PublicSite::href('blog')) ?>">Blog</a></li>
                    <?php if ($post['category'] !== ''): ?><li><a href="<?= e(PublicSite::href('blog') . '?' . http_build_query(['c' => $post['category']])) ?>"><?= e($post['category']) ?></a></li><?php endif; ?>
                </ol>
            </nav>
            <?php if ($post['status'] !== 'published'): ?><p class="h-note">Preview of a draft. Students cannot see this page.</p><?php endif; ?>
            <h1 id="page-title" class="h-title h-title-sub"><?= e($post['title']) ?></h1>
            <?php if ($post['summary'] !== ''): ?><p class="h-hero-lead"><?= e($post['summary']) ?></p><?php endif; ?>
            <p class="h-article-meta">
                <?php if ($author !== ''): ?><span>By <?= e($author) ?></span><?php endif; ?>
                <?php if ($published): ?><span><time datetime="<?= e(substr($published, 0, 10)) ?>"><?= e(date('j F Y', strtotime($published))) ?></time></span><?php endif; ?>
                <span><?= $minutes ?> min read</span>
                <?php if (substr($modified, 0, 10) !== substr($published, 0, 10) && $published): ?><span>Updated <time datetime="<?= e(substr($modified, 0, 10)) ?>"><?= e(date('j F Y', strtotime($modified))) ?></time></span><?php endif; ?>
            </p>
        </div>
    </section>

    <article class="h-sec h-sec-tight" aria-labelledby="page-title">
        <div class="h-wrap h-article">
            <?php if ($cover): ?><div class="h-article-cover"><img src="<?= e(image_url($post['cover_image'])) ?>" alt=""></div><?php endif; ?>
            <?php if (count($toc) >= 3): ?>
                <nav class="h-card h-article-toc" aria-label="In this article">
                    <h2 class="h-related-title">In this article</h2>
                    <ol><?php foreach ($toc as [$id, $label]): ?><li><a href="#<?= e($id) ?>"><?= e($label) ?></a></li><?php endforeach; ?></ol>
                </nav>
            <?php endif; ?>
            <div class="h-article-body" id="article-body"><?= Blog::render((string)$post['body']) ?></div>
            <div class="h-share">
                <span>Share:</span>
                <a class="h-btn ghost sm" href="https://wa.me/?text=<?= rawurlencode($post['title'] . ' ' . $self) ?>" rel="noopener" target="_blank"><?= pub_icon('whatsapp') ?>WhatsApp</a>
                <a class="h-btn ghost sm" href="https://t.me/share/url?url=<?= rawurlencode($self) ?>&amp;text=<?= rawurlencode((string)$post['title']) ?>" rel="noopener" target="_blank">Telegram</a>
                <a class="h-btn ghost sm" href="https://twitter.com/intent/tweet?url=<?= rawurlencode($self) ?>&amp;text=<?= rawurlencode((string)$post['title']) ?>" rel="noopener" target="_blank">X</a>
            </div>
        </div>
    </article>

    <?php if ($related): ?>
        <section class="h-sec" aria-labelledby="more-title">
            <div class="h-wrap">
                <h2 id="more-title" class="h-related-title">More articles</h2>
                <ul class="h-posts"><?php foreach ($related as $r): ?><li><?php pub_post_card($r); ?></li><?php endforeach; ?></ul>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($hasMath): ?>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                var el = document.getElementById('article-body');
                if (el && window.renderMathInElement) {
                    try {
                        renderMathInElement(el, { delimiters: [{ left: '$$', right: '$$', display: true }, { left: '$', right: '$', display: false }], throwOnError: false });
                    } catch (e) {}
                }
            });
        </script>
    <?php endif; ?>
<?php
pub_cta('Put it into practice', 'Sit a chapter test on what you just read about, and see where the marks go.');
pub_close();
