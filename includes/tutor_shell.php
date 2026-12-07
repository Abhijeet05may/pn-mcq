<?php
/**
 * The frame round a signed-in teacher user's pages (tutor/, lib/Tutor.php).
 * It wears the student pages' frame (student-ui.css): a sidebar with their
 * pages from 900px, foldable to icons; on a phone a top bar with the menu
 * in a drawer and a tab bar at the bottom; day and night through the --s-
 * tokens; the site footer. assets/js/student-shell.js runs the drawer and
 * the fold, as on the student pages.
 *
 *     tutor_open('Settings', $tutor, 'settings');
 *     ... page ...
 *     tutor_close();
 */

declare(strict_types=1);

require_once __DIR__ . '/theme.php';
require_once __DIR__ . '/site_footer.php';

/** Line icons for the teacher's menu, drawn in the text colour. */
function tutor_icon(string $k): string
{
    static $paths = [
        'index'    => '<path d="M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
        'papers'   => '<path d="M7 3h7l5 5v12a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z"/><path d="M14 3v5h5M9 13h6M9 17h4"/>',
        'notes'    => '<path d="M5 4.5A1.5 1.5 0 0 1 6.5 3H19v15H6.5A1.5 1.5 0 0 0 5 19.5z"/><path d="M5 19.5A1.5 1.5 0 0 0 6.5 21H19v-3M9 7h6M9 10.5h4"/>',
        'products' => '<path d="M6 7h12l-1 13H7z"/><path d="M9 7a3 3 0 0 1 6 0"/>',
        'profile'  => '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="12" r="2.5"/><path d="M14 10h4M14 14h4"/>',
        'account'  => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'fold'     => '<path d="M15 6l-6 6 6 6"/>',
        'close'    => '<path d="M6 6l12 12M18 6L6 18"/>',
        'menu'     => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'signout'  => '<path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3M10 16l-4-4 4-4M6 12h10"/>',
        'plus'     => '<path d="M12 5v14M5 12h14"/>',
        'print'    => '<path d="M7 9V3h10v6M7 17H5a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2"/><path d="M7 14h10v7H7z"/>',
        'key'      => '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M17 6l3 3"/>',
        'lock'     => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'download' => '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>',
        'check'    => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
        'bolt'     => '<path d="M13 3L5 13.5h6L10 21l8-10.5h-6z"/>',
        'design'   => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 7h8M8 10.5h5M8 15h3.5v3H8z"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'phone'    => '<rect x="6" y="2" width="12" height="20" rx="2"/><path d="M11 18h2"/>',
        'computer' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
        'chapters' => '<path d="M12 3l9 5-9 5-9-5z"/><path d="M3 13l9 5 9-5"/>',
        'support'  => '<circle cx="12" cy="12" r="9"/><path d="M9.6 9.4a2.5 2.5 0 0 1 4.8 1c0 1.7-2.4 2.2-2.4 3.6M12 17.2v.1"/>',
        'call'     => '<path d="M5 4h3.5l1.6 4.2-2.2 1.4a11 11 0 0 0 6.5 6.5l1.4-2.2L20 15.5V19a1 1 0 0 1-1 1A16 16 0 0 1 4 5a1 1 0 0 1 1-1z"/>',
        'chat'     => '<path d="M4 20l1.4-4A8 8 0 1 1 8.6 19z"/><path d="M9 10.5h6M9 13.5h4"/>',
        'mail'     => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3.5 6.5L12 13l8.5-6.5"/>',
        'place'    => '<path d="M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/>',
        'send'     => '<path d="M21 3L10 14M21 3l-7 18-4-7-7-4z"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($paths[$k] ?? '') . '</svg>';
}

/** The teacher's pages, in menu order: key => [label, path, group]. */
function tutor_links(array $tutor): array
{
    $links = ['index' => ['Home', 'tutor/index.php', 'Papers'], 'papers' => ['My papers', 'tutor/papers.php', 'Papers'],
        // How their papers look: the institute, logo and layout (1.80.0), apart from My profile.
        'design' => ['Paper design', 'tutor/design.php', 'Papers'],
        // What each chapter has and how much of it they have used (1.88.0).
        'chapters' => ['Chapters', 'tutor/chapters.php', 'Papers']];
    // Study notes in a product they hold (migration 083).
    if (TutorShop::notesAccess((int)$tutor['id']) !== null) {
        $links['notes'] = ['Notes', 'tutor/notes.php', 'Papers'];
    }
    // Products to buy (migration 065): offered while one is on sale, and always to someone who bought one.
    if (TutorShop::ready() && (TutorShop::products(true) || TutorShop::purchases((int)$tutor['id']))) {
        $links['products'] = ['Buy access', 'tutor/products.php', 'Account'];
    }
    return $links + ['profile' => ['My profile', 'tutor/profile.php', 'Account'], 'settings' => ['Settings', 'tutor/settings.php', 'Account'],
        // Write to the institute, call or WhatsApp (1.87.0).
        'support' => ['Help & support', 'tutor/support.php', 'Account']];
}

/** A small picture of the top of their paper: logo, the name printed, a title line. */
/**
 * The top of their paper as it prints, from their institute, logo and Paper
 * design (1.80.0). The data-pv hooks let the Paper design page redraw it as
 * the form is changed.
 */
function tutor_paper_preview(array $tutor): string
{
    $logo = !empty($tutor['logo_path']) ? image_url((string)$tutor['logo_path']) : null;
    $d = Tutor::design($tutor['paper_design'] ?? null);
    $lines = '<i></i><i></i><i></i><i></i>';
    return '<div class="th-sheet' . ($d['columns'] === 1 ? ' one' : '') . ($d['font'] === 'large' ? ' large' : '') . '" data-pv="sheet" role="img" aria-label="How the top of your paper looks">'
        . '<div class="th-sheet-head">'
        . '<img src="' . e((string)$logo) . '" alt="" data-pv="logo"' . ($logo ? '' : ' hidden') . '>'
        . '<span class="th-sheet-logo" data-pv="nologo"' . ($logo ? ' hidden' : '') . '>logo</span>'
        . '<div class="th-sheet-name"><span data-pv="name">' . e((string)($tutor['institute_name'] ?: $tutor['name'])) . '</span>'
        . '<em data-pv="tagline"' . ($d['tagline'] === '' ? ' hidden' : '') . '>' . e($d['tagline']) . '</em>'
        . '<small>DPP 07: Laws of motion · 30 min</small></div>'
        . '</div><div class="th-sheet-body" aria-hidden="true"><div class="th-sheet-lines">' . $lines . '</div><div class="th-sheet-lines th-col2">' . $lines . '</div></div>'
        . '<div class="th-sheet-foot" data-pv="footer"' . ($d['footer'] === '' ? ' hidden' : '') . '>' . e($d['footer']) . '</div></div>';
}

function tutor_open(string $title, array $tutor, string $page = 'index', string $head = ''): void
{
    $links = tutor_links($tutor);
    $groups = [];
    foreach ($links as $key => [$label, $href, $group]) {
        $groups[$group][$key] = [$label, $href];
    }
    $link = static function (string $key, array $it) use ($page): string {
        return '<a href="' . e(url($it[1])) . '"' . ($key === $page ? ' aria-current="page"' : '') . ' title="' . e($it[0]) . '">'
            . tutor_icon($key) . '<span class="s-tx">' . e($it[0]) . '</span></a>';
    };
    // The phone's tab bar: home, papers, notes when they have them, and the account.
    $tabs = array_intersect_key($links, array_flip(['index', 'papers', 'notes', 'settings']));
    $GLOBALS['__tutor_shell'] = ['tabs' => $tabs, 'link' => $link];
    $brand = '<a class="s-brand" href="' . e(url('tutor/index.php')) . '">'
        . (brand_logo_url()
            ? '<img src="' . e(brand_logo_url()) . '" alt="">'
            : '<span class="s-brand-mark" aria-hidden="true">' . e(brand_short()) . '</span>')
        . '<span class="s-tx">' . e(brand_name()) . '<small>Teacher account</small></span></a>';
    $logo = !empty($tutor['logo_path']) ? image_url((string)$tutor['logo_path']) : null;
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-ui.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/site.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tutor.css')) ?>">
    <?= theme_head() ?>
    <script>try{if(localStorage.getItem('pn-s-side')==='mini')document.documentElement.classList.add('s-mini');}catch(e){}</script>
    <script defer src="<?= e(asset_url('assets/js/student-shell.js')) ?>"></script>
    <?= $head ?>
</head>
<body class="s-page s-themed t-page">
<aside class="s-sidebar" id="s-sidebar" aria-label="Teacher menu">
    <div class="s-side-head">
        <?= $brand ?>
        <button type="button" class="s-icon-btn s-side-fold" data-side-fold aria-label="Fold the menu" title="Fold the menu"><?= tutor_icon('fold') ?></button>
        <button type="button" class="s-icon-btn s-side-close" data-drawer-close aria-label="Close the menu"><?= tutor_icon('close') ?></button>
    </div>
    <nav class="s-side-nav">
        <?php foreach ($groups as $label => $items): ?>
            <div class="s-side-group">
                <div class="s-side-label"><?= e($label) ?></div>
                <?php foreach ($items as $key => $it) echo $link($key, $it); ?>
            </div>
        <?php endforeach; ?>
    </nav>
    <div class="s-side-foot">
        <a class="s-side-user" href="<?= e(url('tutor/profile.php')) ?>" title="My profile">
            <img src="<?= e($logo ?? avatar_url()) ?>" alt="" class="<?= $logo ? 't-logo-img' : '' ?>">
            <span class="s-tx"><b><?= e((string)$tutor['name']) ?></b><span><?= e((string)($tutor['institute_name'] ?: 'Teacher account')) ?></span></span>
        </a>
        <div class="s-side-actions">
            <?= theme_switch() ?>
            <form method="post" action="<?= e(url('tutor/logout.php')) ?>">
                <?= csrf_field() ?>
                <button type="submit" class="s-btn quiet sm" title="Sign out"><?= tutor_icon('signout') ?><span class="s-tx">Sign out</span></button>
            </form>
        </div>
    </div>
</aside>
<div class="s-scrim" data-drawer-close></div>
<header class="s-topbar">
    <div class="s-topbar-in">
        <?= $brand ?>
        <div class="s-top-right">
            <?= theme_button() ?>
            <button type="button" class="s-icon-btn" data-drawer-open aria-controls="s-sidebar" aria-expanded="false" aria-label="Open the menu"><?= tutor_icon('menu') ?></button>
        </div>
    </div>
</header>
<?php foreach (flash_take() as $f): ?>
    <div class="s-main t-main" style="padding-bottom: 0;"><div class="notice-flash"><?= e($f['text']) ?></div></div>
<?php endforeach; ?>
<main class="s-main t-main">
    <?php
}

function tutor_close(): void
{
    $s = $GLOBALS['__tutor_shell'] ?? ['tabs' => [], 'link' => null];
    echo '</main>' . site_footer();
    if ($s['tabs'] && $s['link']) {
        echo '<nav class="s-tabbar" aria-label="Teacher menu">';
        foreach ($s['tabs'] as $key => $it) {
            echo ($s['link'])($key, $it);
        }
        echo '</nav>';
    }
    echo '</body></html>';
}
