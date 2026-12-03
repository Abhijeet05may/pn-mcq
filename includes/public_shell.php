<?php

/**
 * Markup shared by every public page (PublicSite::PAGES): the head with
 * its search and share tags, the top bar, the footer, the floating
 * buttons, and the pieces pages repeat (a page's own header, the numbers
 * band, "read next", the closing call, content blocks).
 *
 * A page calls pub_open() first and pub_close() last. Words come from
 * includes/home_content.php through PublicSite; everything printed goes
 * through e().
 */

declare(strict_types=1);

require_once __DIR__ . '/theme.php';
require_once __DIR__ . '/google_button.php';

/** Line icons, drawn inline so nothing extra is downloaded. */
function pub_icon(string $name, string $class = 'h-ic'): string
{
    static $icons = [
        'phone'  => '<rect x="7" y="2.5" width="10" height="19" rx="2"/><path d="M11 18.5h2"/>',
        'screen' => '<rect x="2.5" y="4" width="19" height="13" rx="2"/><path d="M8 21h8M12 17v4"/>',
        'wifi'   => '<path d="M2.5 9a14 14 0 0 1 19 0M5.5 12.5a9.5 9.5 0 0 1 13 0M8.8 15.8a4.7 4.7 0 0 1 6.4 0"/><circle cx="12" cy="19" r="1"/>',
        'clock'  => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'shield' => '<path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z"/><path d="M8.5 12l2.5 2.5 4.5-5"/>',
        'chart'  => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'book'   => '<path d="M5 4h11a3 3 0 0 1 3 3v13H8a3 3 0 0 1-3-3z"/><path d="M5 17a3 3 0 0 1 3-3h11"/>',
        'chat'   => '<path d="M4 5h16v11H9l-5 4z"/><path d="M8 9.5h8M8 12.5h5"/>',
        'spark'  => '<path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z"/><path d="M19 16l.7 2.3L22 19l-2.3.7L19 22l-.7-2.3L16 19l2.3-.7z"/>',
        'call'   => '<path d="M5 3h4l2 5-2.5 1.5a11 11 0 0 0 6 6L16 13l5 2v4a2 2 0 0 1-2 2A17 17 0 0 1 3 5a2 2 0 0 1 2-2"/>',
        'whatsapp' => '<path d="M4 20l1.3-4A8.5 8.5 0 1 1 8.4 19z"/><path d="M9 9.2c.3 2.4 2.4 4.6 5 5l1.2-1.2-1.8-1-1 .8c-1-.5-1.6-1.1-2-2l.8-1-1-1.8z"/>',
        'mail'   => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3.5 6l8.5 7 8.5-7"/>',
        'map'    => '<path d="M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/>',
        'sun'    => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
        'moon'   => '<path d="M20 14.5A8 8 0 1 1 9.5 4a6.5 6.5 0 0 0 10.5 10.5z"/>',
        'menu'   => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'close'  => '<path d="M6 6l12 12M18 6L6 18"/>',
        'check'  => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
        'cross'  => '<path d="M7 7l10 10M17 7L7 17"/>',
        'up'     => '<path d="M12 19V5M5.5 11.5L12 5l6.5 6.5"/>',
        'arrow'  => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'layers' => '<path d="M12 3l9 5-9 5-9-5z"/><path d="M3 13l9 5 9-5"/>',
        'users'  => '<circle cx="9" cy="8" r="3.2"/><path d="M3 20a6 6 0 0 1 12 0"/><circle cx="17" cy="9" r="2.6"/><path d="M15.5 14.2A5 5 0 0 1 21 19"/>',
        'target' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.2"/>',
        'bolt'   => '<path d="M13 2L4 14h7l-1 8 9-12h-7z"/>',
        'repeat' => '<path d="M4 12a8 8 0 0 1 14-5.3L20 9M20 4v5h-5"/><path d="M20 12a8 8 0 0 1-14 5.3L4 15M4 20v-5h5"/>',
        'calc'   => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M8 7h8M8 11h2M12 11h2M16 11h0M8 15h2M12 15h2M8 18h2M12 18h2M16 15v3"/>',
        'pen'    => '<path d="M4 20l4-1 11-11-3-3L5 16z"/><path d="M14 6l3 3"/>',
        'lock'   => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
        'bell'   => '<path d="M6 16V11a6 6 0 0 1 12 0v5l2 2H4z"/><path d="M10 20a2 2 0 0 0 4 0"/>',
        'trophy' => '<path d="M8 4h8v5a4 4 0 0 1-8 0z"/><path d="M8 6H5a3 3 0 0 0 3 4M16 6h3a3 3 0 0 1-3 4M12 13v4M8 21h8M9.5 17h5"/>',
        'help'   => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 0 1 5 .2c0 1.8-2.5 2-2.5 3.8"/><circle cx="12" cy="17" r=".8"/>',
        'tag'    => '<path d="M3 12V4h8l10 10-8 8z"/><circle cx="7.5" cy="8.5" r="1.3"/>',
        'home'   => '<path d="M4 11l8-7 8 7v9H4z"/><path d="M10 20v-6h4v6"/>',
        'eye'    => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
    ];
    return '<svg class="' . e($class) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . ($icons[$name] ?? '') . '</svg>';
}

/** Content text, live values filled in, escaped. */
function pub_t(string $s): string
{
    return e(PublicSite::fill($s));
}

/**
 * Open a public page: everything up to and including <main>.
 *
 * @param array $p key (PublicSite::PAGES), title, description, crumbs
 *                 (labels after Home, last one this page; [] on the
 *                 homepage), ld (more schema.org nodes), updated (Y-m-d),
 *                 canonical (absolute; defaults to the page's own),
 *                 og_type, image (absolute), head (extra raw tags, ours),
 *                 robots (the meta robots value), page_type (schema.org)
 */
function pub_open(array $p): void
{
    $x = PublicSite::ctx();
    $brand = $x['brand'];
    $key = $p['key'];
    $onHome = $key === 'home';
    $canonical = $p['canonical'] ?? PublicSite::abs($key);
    $title = PublicSite::fill($p['title']);
    $desc = PublicSite::fill($p['description']);
    $image = $p['image'] ?? PublicSite::shareImage();

    $crumbs = [];
    if (!$onHome) {
        $crumbs[] = ['Home', public_url('')];
        foreach ($p['crumbs'] ?? [] as $i => $c) {
            // A crumb is a label (this page) or [label, absolute url].
            $crumbs[] = is_array($c) ? $c : [$c, $canonical];
        }
    }
    $graph = PublicSite::graph([
        'url' => $canonical, 'title' => $title, 'description' => $desc,
        'crumbs' => $crumbs, 'updated' => $p['updated'] ?? null, 'type' => $p['page_type'] ?? null,
    ], $p['ld'] ?? []);

    [$startUrl, $startLabel] = PublicSite::start($onHome);
    $GLOBALS['pub_page'] = ['key' => $key, 'crumbs' => $crumbs, 'start' => [$startUrl, $startLabel]];
    ?>
<!DOCTYPE html>
<html lang="en-IN" class="no-js">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= e($title) ?></title>
    <meta name="description" content="<?= e($desc) ?>">
    <meta name="robots" content="<?= e($p['robots'] ?? 'index, follow, max-snippet:-1, max-image-preview:large') ?>">
    <link rel="canonical" href="<?= e($canonical) ?>">
    <meta property="og:type" content="<?= e($p['og_type'] ?? 'website') ?>">
    <meta property="og:site_name" content="<?= e($brand) ?>">
    <meta property="og:title" content="<?= e($title) ?>">
    <meta property="og:description" content="<?= e($desc) ?>">
    <meta property="og:url" content="<?= e($canonical) ?>">
    <meta property="og:locale" content="en_IN">
    <?php if ($image !== ''): ?>
        <meta property="og:image" content="<?= e($image) ?>">
        <meta property="og:image:alt" content="<?= e($brand) ?>">
    <?php endif; ?>
    <meta name="twitter:card" content="<?= $image !== '' ? 'summary_large_image' : 'summary' ?>">
    <meta name="twitter:title" content="<?= e($title) ?>">
    <meta name="twitter:description" content="<?= e($desc) ?>">
    <?php if ($image !== ''): ?><meta name="twitter:image" content="<?= e($image) ?>"><?php endif; ?>
    <?php /* Before the stylesheet, so a visitor who chose night never
             sees a flash of day. */ ?>
    <?= theme_head() ?>
    <?= favicon_tag() ?>
    <?php if (PublicSite::has('blog')): ?>
        <link rel="alternate" type="application/rss+xml" title="<?= e($brand) ?> blog" href="<?= e(url('blog/feed.php')) ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/home.css')) ?>">
    <script defer src="<?= e(asset_url('assets/js/home.js')) ?>"></script>
    <?= $p['head'] ?? '' ?>
    <script type="application/ld+json"><?= json_encode($graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
</head>
<body class="h-page h-p-<?= e($key) ?>" id="top">
<a class="h-skip" href="#main">Skip to the content</a>
<div class="h-glow" aria-hidden="true"></div>

<header class="h-top">
    <div class="h-wrap h-top-in">
        <a class="h-brand" href="<?= e(url('')) ?>"<?= $onHome ? ' aria-current="page"' : '' ?>>
            <?php if (brand_logo_url()): ?>
                <img src="<?= e(brand_logo_url()) ?>" alt="" height="30">
            <?php else: ?>
                <span class="h-brand-mark" aria-hidden="true"><?= e(brand_short()) ?></span>
            <?php endif; ?>
            <span class="h-brand-name"><?= e($brand) ?></span>
        </a>

        <nav class="h-nav" aria-label="Main">
            <?php foreach (PublicSite::nav() as [$k, $label, $href]): ?>
                <a href="<?= e($href) ?>"<?= $k === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>

        <div class="h-top-actions">
            <button type="button" class="h-iconbtn" id="theme-toggle" aria-label="Switch to night mode" title="Day or night">
                <?= pub_icon('moon', 'h-ic h-ic-moon') ?><?= pub_icon('sun', 'h-ic h-ic-sun') ?>
            </button>
            <?php if ($x['staffHome']): ?>
                <a class="h-btn ghost sm h-hide-sm" href="<?= e($x['staffHome']) ?>">Staff area</a>
            <?php endif; ?>
            <?php if ($x['showSignIn']): ?>
                <a class="h-btn ghost sm h-hide-sm" href="<?= e(url('signin')) ?>" rel="nofollow">Sign in</a>
            <?php endif; ?>
            <a class="h-btn solid sm h-hide-xs" href="<?= e($startUrl) ?>"><?= e($startLabel) ?></a>
            <button type="button" class="h-iconbtn h-menu-btn" id="menu-toggle" aria-expanded="false" aria-controls="menu-panel" aria-label="Open the menu">
                <?= pub_icon('menu', 'h-ic h-ic-open') ?><?= pub_icon('close', 'h-ic h-ic-close') ?>
            </button>
        </div>
    </div>

    <div class="h-menu" id="menu-panel" hidden>
        <nav class="h-wrap" aria-label="Menu">
            <?php foreach (PublicSite::PAGES as $k => $_): if ($k === 'home' || !PublicSite::has($k)) continue; ?>
                <a href="<?= e(PublicSite::href($k)) ?>"<?= $k === $key ? ' aria-current="page"' : '' ?>><?= e(PublicSite::label($k)) ?></a>
            <?php endforeach; ?>
            <div class="h-menu-actions">
                <a class="h-btn solid" href="<?= e($startUrl) ?>"><?= e($startLabel) ?></a>
                <?php if ($x['showSignIn']): ?>
                    <a class="h-btn ghost" href="<?= e(url('signin')) ?>" rel="nofollow">Sign in</a>
                <?php endif; ?>
                <?php if ($x['showSignUp']): ?>
                    <a class="h-btn ghost" href="<?= e(url('signup')) ?>" rel="nofollow">Create an account</a>
                <?php endif; ?>
                <?php if ($x['staffHome']): ?>
                    <a class="h-btn ghost" href="<?= e($x['staffHome']) ?>">Staff area</a>
                <?php endif; ?>
            </div>
        </nav>
    </div>
</header>

<main id="main">
    <?php
}

/**
 * A page's own header: breadcrumb, kicker, the one h1, and the answer
 * first (lead), so a search engine or an AI assistant quoting the page
 * finds the point in the first lines.
 */
function pub_page_head(string $kicker, string $h1, string $lead, array $points = []): void
{
    $crumbs = $GLOBALS['pub_page']['crumbs'] ?? [];
    ?>
    <section class="h-phero" id="hero-actions" aria-labelledby="page-title">
        <div class="h-wrap">
            <?php if ($crumbs): ?>
                <nav class="h-crumbs" aria-label="Breadcrumb">
                    <ol>
                        <?php foreach ($crumbs as $i => [$label, $abs]): $last = $i === count($crumbs) - 1; ?>
                            <li><?php if ($last): ?><span aria-current="page"><?= e($label) ?></span><?php else: ?><a href="<?= e($abs) ?>"><?= e($label) ?></a><?php endif; ?></li>
                        <?php endforeach; ?>
                    </ol>
                </nav>
            <?php endif; ?>
            <p class="h-k"><?= pub_t($kicker) ?></p>
            <h1 id="page-title" class="h-title h-title-sub"><?= pub_t($h1) ?></h1>
            <p class="h-hero-lead"><?= pub_t($lead) ?></p>
            <?php if ($points): ?>
                <ul class="h-points">
                    <?php foreach ($points as $pt): ?>
                        <li><?= pub_icon('check') ?><?= pub_t($pt) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </section>
    <?php
}

/**
 * The numbers band. Each figure is counted from the database and rounded
 * down; the script counts up to it when it comes into view, and without
 * the script the figure is simply there.
 */
function pub_figures(string $title = ''): void
{
    $figs = PublicSite::figures();
    if (!$figs) {
        return;
    }
    ?>
    <section class="h-figs" aria-label="<?= e($title !== '' ? $title : 'The site in numbers') ?>">
        <div class="h-wrap">
            <?php if ($title !== ''): ?><p class="h-k h-center"><?= e($title) ?></p><?php endif; ?>
            <dl class="h-figs-grid">
                <?php foreach ($figs as [$value, $shown, $label]): ?>
                    <div>
                        <dt><?= e($label) ?></dt>
                        <dd data-count="<?= (int)preg_replace('/\D/', '', $shown) ?>" data-plus="<?= str_ends_with($shown, '+') ? '1' : '0' ?>"><?= e($shown) ?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
            <p class="h-figs-note">Counted live from the question bank and the papers handed in, and rounded down.</p>
        </div>
    </section>
    <?php
}

/**
 * "Read next": cards to other public pages, so every page leads on.
 *
 * @param array<int, array{0:string,1:string,2:string}> $items key, icon, line
 */
function pub_related(array $items, string $title = 'Read next'): void
{
    $items = array_values(array_filter($items, static fn($i) => PublicSite::has($i[0])));
    if (!$items) {
        return;
    }
    ?>
    <section class="h-sec h-sec-tight" aria-labelledby="related-title">
        <div class="h-wrap">
            <h2 id="related-title" class="h-related-title"><?= e($title) ?></h2>
            <ul class="h-related">
                <?php foreach ($items as [$k, $ic, $line]): ?>
                    <li>
                        <a href="<?= e(PublicSite::href($k)) ?>">
                            <span class="h-feat-ic"><?= pub_icon($ic) ?></span>
                            <span><b><?= e(PublicSite::label($k)) ?></b><span><?= pub_t($line) ?></span></span>
                            <?= pub_icon('arrow') ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>
    <?php
}

/** The closing call to start. */
function pub_cta(string $title = 'Ready for your next test?', string $text = "Pick a chapter you finished this week, or sit a full mock paper on the exam's own clock."): void
{
    $x = PublicSite::ctx();
    [$startUrl, $startLabel] = $GLOBALS['pub_page']['start'] ?? PublicSite::start(false);
    ?>
    <section class="h-final" aria-labelledby="final-title">
        <div class="h-wrap h-final-in">
            <h2 id="final-title"><?= pub_t($title) ?></h2>
            <p><?= pub_t($text) ?></p>
            <div class="h-actions">
                <a class="h-btn solid lg" href="<?= e($startUrl) ?>"><?= e($startLabel) ?><?= pub_icon('arrow') ?></a>
                <a class="h-btn ghost lg" href="<?= e($x['practiceUrl']) ?>">Practise a chapter</a>
            </div>
        </div>
    </section>
    <?php
}

/** Close a public page: </main>, the footer, the floating buttons. */
function pub_close(): void
{
    $x = PublicSite::ctx();
    $brand = $x['brand'];
    [$startUrl, $startLabel] = $GLOBALS['pub_page']['start'] ?? PublicSite::start(false);
    $exams = $x['c']['exams']['items'];
    $link = static function (string $k, string $hash = '', ?string $label = null): string {
        return PublicSite::has($k)
            ? '<a href="' . e(PublicSite::href($k, $hash)) . '">' . e($label ?? PublicSite::label($k)) . '</a>'
            : '';
    };
    ?>
</main>

<footer class="h-foot">
    <div class="h-wrap h-foot-grid">
        <div>
            <a class="h-brand" href="<?= e(url('')) ?>">
                <?php if (brand_logo_url()): ?>
                    <img src="<?= e(brand_logo_url()) ?>" alt="" height="28">
                <?php else: ?>
                    <span class="h-brand-mark" aria-hidden="true"><?= e(brand_short()) ?></span>
                <?php endif; ?>
                <span class="h-brand-name"><?= e($brand) ?></span>
            </a>
            <?php if (trim((string)get_setting('brand_tagline')) !== ''): ?>
                <p class="h-dim"><?= e(get_setting('brand_tagline')) ?></p>
            <?php endif; ?>
            <?php if (PublicSite::word('tagline') !== ''): ?><p class="h-dim"><?= pub_t(PublicSite::word('tagline')) ?></p><?php endif; ?>
            <?php if ($x['telHref'] || $x['waHref'] || $x['mailHref']): ?>
                <p class="h-foot-contact">
                    <?php if ($x['telHref']): ?><a href="<?= e($x['telHref']) ?>"><?= pub_icon('call') ?><?= e($x['phone']) ?></a><?php endif; ?>
                    <?php if ($x['waHref']): ?><a href="<?= e($x['waHref']) ?>" rel="noopener" target="_blank"><?= pub_icon('whatsapp') ?>WhatsApp</a><?php endif; ?>
                    <?php if ($x['mailHref']): ?><a href="<?= e($x['mailHref']) ?>"><?= pub_icon('mail') ?><?= e($x['email']) ?></a><?php endif; ?>
                </p>
            <?php endif; ?>
        </div>
        <nav aria-label="Product">
            <p class="h-foot-h">Product</p>
            <?= $link('features') ?><?= $link('why-us') ?><?= $link('how-it-works') ?><?= $link('group-tests') ?><?= $link('pricing') ?>
            <a href="<?= e($x['practiceUrl']) ?>">Chapter practice</a>
            <a href="<?= e($x['mockUrl']) ?>">Mock papers</a>
        </nav>
        <nav aria-label="Exams">
            <p class="h-foot-h">Exams</p>
            <?php foreach ($exams as $ex): ?>
                <?php if (PublicSite::has('exams')): ?>
                    <a href="<?= e(PublicSite::href('exams', $ex['id'])) ?>"><?= e($ex['name']) ?></a>
                <?php else: ?>
                    <a href="<?= e(url('') . '#exam-' . $ex['id']) ?>"><?= e($ex['name']) ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
            <?= $link('chapters', '', 'All chapters') ?>
        </nav>
        <nav aria-label="Learn">
            <p class="h-foot-h">Learn</p>
            <?= $link('guide') ?><?= $link('faq') ?><?= $link('blog') ?><?= $link('about', 'parents', 'For parents') ?>
        </nav>
        <nav aria-label="Institute">
            <p class="h-foot-h">Institute</p>
            <?= $link('about', '', 'About us') ?><?= $link('admission', '', 'Admission') ?><?= $link('contact', '', 'Contact us') ?>
            <a href="<?= e(url('privacy.php')) ?>">Privacy Policy</a>
            <a href="<?= e(url('terms.php')) ?>">Terms</a>
            <?php if ($x['showSignIn']): ?>
                <a href="<?= e(url('signin')) ?>" rel="nofollow">Sign in</a>
            <?php endif; ?>
            <?php if ($x['showSignUp']): ?>
                <a href="<?= e(url('signup')) ?>" rel="nofollow">Create an account</a>
            <?php endif; ?>
        </nav>
    </div>
    <div class="h-wrap h-foot-base">
        <p>© <?= date('Y') ?> <?= e($brand) ?>. Exam names belong to the bodies that conduct them; this site is not connected with any of them.</p>
        <p><a href="<?= e(url('sitemap.xml')) ?>">Sitemap</a> · <a href="<?= e(url('login.php')) ?>" rel="nofollow">Staff sign-in</a></p>
    </div>
</footer>

<?php /* Floating help. On a phone: a bar at the bottom once the page's
         own buttons have scrolled away. On a computer: round buttons in
         the corner. Contact buttons appear only for details that are set. */ ?>
<div class="h-dock" id="dock">
    <a class="h-btn solid" href="<?= e($startUrl) ?>"><?= e($startLabel) ?></a>
    <?php if ($x['waHref']): ?>
        <a class="h-dock-ic wa" href="<?= e($x['waHref']) ?>" rel="noopener" target="_blank" aria-label="WhatsApp us"><?= pub_icon('whatsapp') ?></a>
    <?php endif; ?>
    <?php if ($x['telHref']): ?>
        <a class="h-dock-ic" href="<?= e($x['telHref']) ?>" aria-label="Call us"><?= pub_icon('call') ?></a>
    <?php endif; ?>
</div>

<div class="h-fab" id="fab">
    <?php if ($x['waHref']): ?>
        <a class="h-fab-btn wa" href="<?= e($x['waHref']) ?>" rel="noopener" target="_blank" aria-label="WhatsApp us" title="WhatsApp us"><?= pub_icon('whatsapp') ?></a>
    <?php endif; ?>
    <?php if ($x['telHref']): ?>
        <a class="h-fab-btn" href="<?= e($x['telHref']) ?>" aria-label="Call us" title="Call <?= e($x['phone']) ?>"><?= pub_icon('call') ?></a>
    <?php endif; ?>
    <?php if ($x['mailHref']): ?>
        <a class="h-fab-btn" href="<?= e($x['mailHref']) ?>" aria-label="Email us" title="Email <?= e($x['email']) ?>"><?= pub_icon('mail') ?></a>
    <?php endif; ?>
    <a class="h-fab-btn h-fab-top" href="#top" aria-label="Back to the top" title="Back to the top"><?= pub_icon('up') ?></a>
</div>
</body>
</html>
    <?php
}

/** A section heading: kicker, h2 (with its id), lead. */
function pub_h2(string $id, string $kicker, string $title, string $lead = '', bool $center = false): void
{
    ?>
    <div class="h-head<?= $center ? ' h-center' : '' ?>">
        <?php if ($kicker !== ''): ?><p class="h-k"><?= pub_t($kicker) ?></p><?php endif; ?>
        <h2 id="<?= e($id) ?>"><?= pub_t($title) ?></h2>
        <?php if ($lead !== ''): ?><p class="h-lead"><?= pub_t($lead) ?></p><?php endif; ?>
    </div>
    <?php
}

/** "Read more" link to a public page, shown only when that page exists. */
function pub_more(string $key, string $label, string $hash = '', bool $center = false): void
{
    if (!PublicSite::has($key)) {
        return;
    }
    echo '<p class="h-more' . ($center ? ' h-center' : '') . '"><a href="' . e(PublicSite::href($key, $hash)) . '">' . e($label) . pub_icon('arrow') . '</a></p>';
}

/**
 * @param array $items [icon, title, text, big?] A tile marked big spans two
 *                     columns, but only as many are drawn big as it takes
 *                     to fill the last row of four, so no gap is left.
 */
function pub_tiles(array $items): void
{
    $spare = (4 - count($items) % 4) % 4;
    echo '<ul class="h-tiles">';
    foreach ($items as $it) {
        $big = !empty($it[3]) && $spare > 0;
        $spare -= $big ? 1 : 0;
        echo '<li' . ($big ? ' class="big"' : '') . '><span class="h-feat-ic">' . pub_icon($it[0]) . '</span><h3>'
            . pub_t($it[1]) . '</h3><p>' . pub_t($it[2]) . '</p></li>';
    }
    echo '</ul>';
}

/** @param array $items [title, text] */
function pub_reasons(array $items): void
{
    echo '<ol class="h-reasons">';
    foreach ($items as [$title, $text]) {
        echo '<li><h3>' . pub_t($title) . '</h3><p>' . pub_t($text) . '</p></li>';
    }
    echo '</ol>';
}

function pub_checklist(): void
{
    $x = PublicSite::ctx();
    echo '<div class="h-table h-check-table" role="region" aria-label="What to check in any test portal" tabindex="0"><table>'
        . '<caption>What to check in any test portal</caption><thead><tr><th scope="col">Ask this</th><th scope="col">Why it matters</th><th scope="col">On '
        . e($x['brand']) . '</th></tr></thead><tbody>';
    foreach ($x['c']['checklist'] as [$q, $why, $ours]) {
        echo '<tr><th scope="row">' . pub_t($q) . '</th><td>' . pub_t($why) . '</td><td class="ok">' . pub_icon('check') . pub_t($ours) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

function pub_day(): void
{
    $d = PublicSite::ctx()['c']['day'];
    echo '<ol class="h-day">';
    foreach ($d['items'] as [$ic, $when, $title, $text]) {
        echo '<li><span class="h-day-dot">' . pub_icon($ic) . '</span><time>' . pub_t($when) . '</time><h3>' . pub_t($title) . '</h3><p>' . pub_t($text) . '</p></li>';
    }
    echo '</ol>';
}

/**
 * The sample question. Its answer is in the page on purpose: it is
 * written for this page and appears in no test (rule 1 is about tests).
 */
function pub_try(): void
{
    $t = PublicSite::ctx()['c']['try'];
    if (!$t) {
        return;
    }
    ?>
    <form class="h-panel" data-try data-answer="<?= (int)$t['answer'] ?>" aria-labelledby="try-title">
        <h3 id="try-title"><?= pub_t($t['title']) ?></h3>
        <p class="h-dim"><?= pub_t($t['lead']) ?></p>
        <p class="h-try-q"><?= pub_t($t['question']) ?></p>
        <fieldset class="h-try-opts">
            <legend class="h-sr">Options</legend>
            <?php foreach ($t['options'] as $i => $opt): ?>
                <label><input type="radio" name="try" value="<?= $i ?>"> <span>(<?= chr(65 + $i) ?>) <?= pub_t($opt) ?></span></label>
            <?php endforeach; ?>
        </fieldset>
        <p class="h-try-out" aria-live="polite"></p>
        <p class="h-js-only"><button type="submit" class="h-btn solid">Check my answer</button></p>
        <details class="h-try-sol">
            <summary>See the solution</summary>
            <p><strong>Answer: (<?= chr(65 + (int)$t['answer']) ?>) <?= pub_t($t['options'][(int)$t['answer']]) ?>.</strong> <?= pub_t($t['solution']) ?></p>
        </details>
    </form>
    <?php
}

function pub_calc(): void
{
    $c = PublicSite::ctx()['c']['calc'];
    if (!$c) {
        return;
    }
    $first = $c['exams'][0];
    ?>
    <form class="h-panel" data-calc aria-labelledby="calc-title">
        <h3 id="calc-title"><?= pub_t($c['title']) ?></h3>
        <p class="h-dim"><?= pub_t($c['lead']) ?></p>
        <div class="h-calc-grid">
            <label class="h-field h-span">Exam
                <select name="exam">
                    <?php foreach ($c['exams'] as [$id, $label, $q, $plus, $minus]): ?>
                        <option value="<?= e($id) ?>" data-q="<?= (int)$q ?>" data-right="<?= (int)$plus ?>" data-wrong="<?= (int)$minus ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="h-field">Right<input type="number" name="right" min="0" max="<?= (int)$first[2] ?>" value="40" inputmode="numeric"></label>
            <label class="h-field">Wrong<input type="number" name="wrong" min="0" max="<?= (int)$first[2] ?>" value="12" inputmode="numeric"></label>
        </div>
        <div class="h-calc-out h-js-only" aria-live="polite">
            <div class="main"><span>Your score</span><b data-out="score">148</b></div>
            <div><span>Out of</span><b data-out="max">300</b></div>
            <div><span>Left</span><b data-out="left">23</b></div>
        </div>
        <p class="h-calc-msg h-js-only"></p>
        <p class="h-calc-msg h-nojs-only">Score = right × marks for a right answer − wrong × marks for a wrong one. For JEE Main and NEET that is 4 × right − wrong; for BITSAT, 3 × right − wrong.</p>
        <p class="h-dim h-small"><?= pub_t($c['note']) ?></p>
    </form>
    <?php
}

/** The plan cards: the free account, then each plan on sale. */
function pub_plans(?array $plans = null, bool $withFree = true): void
{
    $x = PublicSite::ctx();
    $c = $x['c']['pricing'];
    $plans ??= $x['plans'];
    if (!$plans) {
        return;
    }
    $joinUrl = url($x['signupOpen'] ? 'student/signup.php' : 'student/login.php?as=account');
    $plansUrl = url('student/plans.php');
    ?>
    <div class="h-plans">
        <?php if ($withFree): ?>
        <div class="h-plan">
            <h3><?= pub_t($c['free']) ?></h3>
            <p class="h-price"><?= e(Plans::money(0)) ?></p>
            <p class="h-plan-sub"><?= pub_t($c['free_sub']) ?></p>
            <ul class="h-checks"><?php foreach (Plans::freeFeatures() as $line): ?><li><?= pub_icon('check') ?><span><?= e($line) ?></span></li><?php endforeach; ?></ul>
            <a class="h-btn ghost h-block" href="<?= e($joinUrl) ?>"><?= $x['signupOpen'] ? 'Create a free account' : 'Sign in to my account' ?></a>
        </div>
        <?php endif; ?>
        <?php foreach ($plans as $i => $p): ?>
            <div class="h-plan<?= $i === 0 ? ' hot' : '' ?>">
                <h3><?= e($p['name']) ?></h3>
                <p class="h-price"><?= e(Plans::money(Plans::price($p))) ?> <small>/ <?= (int)$p['days'] ?> days</small>
                    <?php if (Plans::onSale($p)): ?><s><?= e(Plans::money((int)$p['price_paise'])) ?></s><?php endif; ?></p>
                <?php if (trim((string)$p['description']) !== ''): ?><p class="h-plan-sub"><?= e((string)$p['description']) ?></p><?php endif; ?>
                <ul class="h-checks"><?php foreach (Plans::features((int)$p['id']) as $line): ?><li><?= pub_icon('check') ?><span><?= e($line) ?></span></li><?php endforeach; ?></ul>
                <a class="h-btn <?= $i === 0 ? 'solid' : 'ghost' ?> h-block" href="<?= e($plansUrl) ?>">Choose <?= e($p['name']) ?></a>
            </div>
        <?php endforeach; ?>
    </div>
    <p class="h-center h-dim h-small"><?= pub_t($c['note']) ?></p>
    <?php
}

/** Questions and answers, folded. @param array $pairs [question, answer, …] */
function pub_faq_list(array $pairs, bool $openFirst = false): void
{
    echo '<div class="h-accordion h-prose">';
    foreach (array_values($pairs) as $i => $f) {
        echo '<details class="h-acc"' . ($openFirst && $i === 0 ? ' open' : '') . '><summary><h3>' . pub_t($f[0]) . '</h3></summary>'
            . '<div class="h-acc-body"><p>' . pub_t($f[1]) . '</p></div></details>';
    }
    echo '</div>';
}

/** A blog post as a card. */
function pub_post_card(array $p, string $tag = 'h3'): void
{
    $cover = image_url($p['cover_image'] ?? null);
    $href = Blog::href($p);
    ?>
    <a class="h-post-card" href="<?= e($href) ?>">
        <div class="h-post-cover"><?php if ($cover): ?><img src="<?= e($cover) ?>" alt="" loading="lazy"><?php else: ?><?= pub_icon('pen') ?><?php endif; ?></div>
        <div class="h-post-body">
            <?php if (($p['category'] ?? '') !== ''): ?><span class="h-post-cat"><?= e($p['category']) ?></span><?php endif; ?>
            <<?= $tag ?>><?= e($p['title']) ?></<?= $tag ?>>
            <p><?= e($p['summary']) ?></p>
            <span class="h-post-meta"><time datetime="<?= e(substr((string)$p['published_at'], 0, 10)) ?>"><?= e(date('j M Y', strtotime((string)$p['published_at']))) ?></time><span aria-hidden="true">·</span><?= (int)Blog::minutes((string)$p['body']) ?> min read</span>
        </div>
    </a>
    <?php
}

/** A course's badge in its colour (the --s-x-<key> tokens). */
function pub_course_badge(array $p): string
{
    $key = isset(Course::COLOURS[$p['colour'] ?? '']) ? (string)$p['colour'] : 'grey';
    return '<span class="h-cbadge" style="background: var(--s-x-' . e($key) . '-soft); color: var(--s-x-' . e($key) . ');" aria-hidden="true">'
        . e((string)$p['badge']) . '</span>';
}

/** A published course page as a card: badge, heading, summary, its first facts. */
function pub_course_card(array $p, string $tag = 'h3'): void
{
    ?>
    <a class="h-course-card" href="<?= e(CoursePage::href($p)) ?>">
        <span class="h-course-head"><?= pub_course_badge($p) ?><span class="h-k"><?= e($p['short_name']) ?></span></span>
        <<?= $tag ?>><?= e($p['headline']) ?></<?= $tag ?>>
        <?php if ($p['summary'] !== ''): ?><p><?= e($p['summary']) ?></p><?php endif; ?>
        <?php if ($p['facts']): ?>
            <dl class="h-chips">
                <?php foreach (array_slice($p['facts'], 0, 4) as [$label, $value]): ?>
                    <div><dt><?= e($label) ?></dt><dd><?= e($value) ?></dd></div>
                <?php endforeach; ?>
            </dl>
        <?php endif; ?>
    </a>
    <?php
}

/** A picture of the test screen, drawn in HTML. Decorative. */
function pub_mock(): string
{
    $pal = '';
    foreach (['a', 'a', 'n', 'a', 'm', 'a', 'c', 'v', 'v', 'ma', 'v', 'v', 'v', 'v', 'v'] as $i => $s) {
        $pal .= '<span class="h-pal p-' . $s . '">' . ($i + 1) . '</span>';
    }
    return '<div class="h-mock" aria-hidden="true">'
        . '<div class="h-mock-bar"><span>' . e(PublicSite::word('mockSection') ?: 'Section A') . '</span><span class="h-mock-time">02:41:16</span></div>'
        . '<div class="h-mock-q"><p class="h-mock-qn">Question 7 <span>+4 / −1</span></p>'
        . '<div class="h-mock-line w90"></div><div class="h-mock-line w70"></div>'
        . '<div class="h-mock-opt on"><b>A</b><span class="h-mock-line w50"></span></div>'
        . '<div class="h-mock-opt"><b>B</b><span class="h-mock-line w60"></span></div>'
        . '<div class="h-mock-opt"><b>C</b><span class="h-mock-line w40"></span></div>'
        . '<div class="h-mock-opt"><b>D</b><span class="h-mock-line w55"></span></div>'
        . '<div class="h-mock-btns"><span>Mark for review</span><span class="go">Save &amp; Next</span></div></div>'
        . '<div class="h-mock-pal">' . $pal . '</div></div>';
}

/**
 * One content block from home_content.php. Types: p, h3, note, ul, ol,
 * checks, table, cards, palette, mock, split, links, chapters, answer
 * (a short direct answer, set apart for readers and answer engines).
 */
function pub_block(array $b): void
{
    $x = PublicSite::ctx();
    switch ($b[0]) {
        case 'mock':
            echo pub_mock();
            break;
        case 'split':
            echo '<div class="h-split2"><div>';
            foreach ($b[1] as $inner) {
                pub_block($inner);
            }
            echo '</div><div>';
            foreach ($b[2] as $inner) {
                pub_block($inner);
            }
            echo '</div></div>';
            break;
        case 'p':
            echo '<p>' . pub_t($b[1]) . '</p>';
            break;
        case 'h3':
            echo '<h3>' . pub_t($b[1]) . '</h3>';
            break;
        case 'note':
            echo '<p class="h-note">' . pub_t($b[1]) . '</p>';
            break;
        case 'answer':
            echo '<p class="h-answer"><b>In short:</b> ' . pub_t($b[1]) . '</p>';
            break;
        case 'ul':
        case 'ol':
            echo '<' . $b[0] . '>';
            foreach ($b[1] as $li) {
                echo '<li>' . pub_t($li) . '</li>';
            }
            echo '</' . $b[0] . '>';
            break;
        case 'checks':
            echo '<ul class="h-checks">';
            foreach ($b[1] as $li) {
                echo '<li>' . pub_icon('check') . '<span>' . pub_t($li) . '</span></li>';
            }
            echo '</ul>';
            break;
        case 'table':
            $last = end($b[3]);
            $total = $last && str_starts_with((string)$last[0], 'Total');
            echo '<div class="h-table" role="region" aria-label="' . pub_t($b[1]) . '" tabindex="0"><table' . ($total ? ' class="has-total"' : '') . '><caption>' . pub_t($b[1]) . '</caption><thead><tr>';
            foreach ($b[2] as $th) {
                echo '<th scope="col">' . pub_t($th) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($b[3] as $row) {
                echo '<tr>';
                foreach ($row as $i => $cell) {
                    echo $i === 0 ? '<th scope="row">' . pub_t($cell) . '</th>' : '<td>' . pub_t($cell) . '</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table></div>';
            break;
        case 'cards':
            echo '<div class="h-duo">';
            foreach ($b[1] as [$title, $text]) {
                echo '<div class="h-card"><h3>' . pub_t($title) . '</h3><p>' . pub_t($text) . '</p></div>';
            }
            echo '</div>';
            break;
        case 'palette':
            $states = [
                ['v', 'Not visited', 'You have not opened the question yet.'],
                ['n', 'Not answered', 'You opened it and left it without an answer.'],
                ['a', 'Answered', 'Your answer is saved.'],
                ['m', 'Marked for review', 'You want to come back to it, with no answer saved.'],
                ['ma', 'Answered and marked', 'An answer is saved and you still want another look.'],
            ];
            echo '<p>The palette uses the same five states as the computer-based exam, so you learn to read it at a glance:</p><ul class="h-legend">';
            foreach ($states as $i => [$cls, $label, $text]) {
                echo '<li><span class="h-pal p-' . $cls . '" aria-hidden="true">' . ($i + 1) . '</span><span><strong>' . e($label) . ':</strong> ' . e($text) . '</span></li>';
            }
            echo '</ul>';
            break;
        case 'links':
            echo '<p class="h-links"><span>Official websites:</span> ';
            $out = [];
            foreach ($b[1] as [$label, $href]) {
                $out[] = '<a href="' . e($href) . '" rel="noopener" target="_blank">' . pub_t($label) . '<span class="h-sr"> (opens in a new tab)</span></a>';
            }
            echo implode('<span aria-hidden="true"> · </span>', $out) . '</p>';
            break;
        case 'chapters':
            $limit = (int)($b[1] ?? 0);
            if (!$x['byCategory']) {
                echo '<p>Chapters are being added. Check back soon.</p>';
                break;
            }
            if ($limit === 0) {
                echo '<div class="h-search"><label for="chapter-search" class="h-sr">Find a chapter</label>' . pub_icon('search')
                    . '<input type="search" id="chapter-search" placeholder="Find a chapter, for example Optics" autocomplete="off"></div>'
                    . '<p class="h-search-empty" id="chapter-none" hidden>No chapter matches that. Try a shorter word.</p>';
            }
            foreach ($x['byCategory'] as $cat => $rows) {
                // The exams that offer these same chapters (ExamBank).
                $also = ExamBank::sharedWith((string)$cat);
                // Names only: the owner asked for no question counts on the chapters.
                echo '<div class="h-chgroup"><h3>' . e($cat . ($also ? ', ' . implode(', ', $also) : '')) . ' <span class="h-count">' . count($rows) . ' chapters'
                    . '</span></h3><ul class="h-chapters">';
                foreach ($limit > 0 ? array_slice($rows, 0, $limit) : $rows as $r) {
                    echo '<li><span>' . e($r['name']) . '</span></li>';
                }
                echo '</ul></div>';
            }
            break;
    }
}
