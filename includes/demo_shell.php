<?php
/**
 * The frame round the demo's pages (demo/): the student side's own look
 * (student-ui.css, the sidebar, the phone tab bar, day and night), with the
 * demo's menu. Its first items are the demo's pages; the rest are the
 * student side's parts, each opening a page that says what it gives and
 * that it needs an account (lib/StudentDemo.php, LOCKED).
 *
 * A band on every page says it is a demo and nothing is kept, with the way
 * to an account and the way out.
 *
 *     demo_shell_start('Demo', 'home');
 *     ... page ...
 *     demo_shell_end();
 */

declare(strict_types=1);

require_once __DIR__ . '/student_shell.php';

/** A small padlock, beside a locked part in the menu. */
function demo_lock_icon(): string
{
    return '<svg class="dm-lock" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>';
}

function demo_shell_start(string $title, string $active = '', array $opts = []): void
{
    $svg  = 'student_icon';
    $join = StudentDemo::joinLink();
    $own  = [
        ['home', 'Home', url('demo/index.php')],
        ['test', 'Demo test', url('demo/test.php')],
    ];
    if (StudentDemo::result()) {
        $own[] = ['result', 'Your demo result', url('demo/result.php')];
    }
    $icon = static fn(string $k): string => $svg($k === 'test' ? 'practice' : ($k === 'result' ? 'results' : $k));
    $link = static function (array $it) use ($active, $icon): string {
        [$key, $label, $href] = $it;
        return '<a href="' . e($href) . '"' . ($key === $active ? ' aria-current="page"' : '') . ' title="' . e($label) . '">'
            . $icon($key) . '<span class="s-tx">' . e($label) . '</span>' . (!empty($it[3]) ? demo_lock_icon() : '') . '</a>';
    };
    $locked = [];
    foreach (StudentDemo::locked() as $key => $l) {
        $locked[] = [$key, $l['title'], url('demo/locked.php?f=' . rawurlencode($key)), true];
    }
    $tabs = [$own[0], $own[1], isset($own[2]) ? ['result', 'Result', $own[2][2]] : ['results', 'Results', url('demo/locked.php?f=results'), true]];
    if ($join) {
        $tabs[] = ['profile', $join[0] === 'Sign in' ? 'Sign in' : 'Join free', $join[1]];
    }
    $GLOBALS['__demo_shell'] = ['tabs' => $tabs, 'link' => $link];

    $brand = '<a class="s-brand" href="' . e(url('demo/index.php')) . '">'
        . (brand_logo_url()
            ? '<img src="' . e(brand_logo_url()) . '" alt="">'
            : '<span class="s-brand-mark" aria-hidden="true">' . e(brand_short()) . '</span>')
        . '<span class="s-tx">' . e(brand_name()) . '<small>Demo</small></span></a>';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title><?= e($title) ?> - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-ui.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/site.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-demo.css')) ?>">
    <?= theme_head() ?>
    <script>try{if(localStorage.getItem('pn-s-side')==='mini')document.documentElement.classList.add('s-mini');}catch(e){}</script>
    <script defer src="<?= e(asset_url('assets/js/student-shell.js')) ?>"></script>
    <?= $opts['head'] ?? '' ?>
</head>
<body class="s-page s-themed dm-page">
<aside class="s-sidebar" id="s-sidebar" aria-label="Demo menu">
    <div class="s-side-head">
        <?= $brand ?>
        <button type="button" class="s-icon-btn s-side-fold" data-side-fold aria-label="Fold the menu" title="Fold the menu"><?= $svg('fold') ?></button>
        <button type="button" class="s-icon-btn s-side-close" data-drawer-close aria-label="Close the menu"><?= $svg('close') ?></button>
    </div>
    <nav class="s-side-nav">
        <div class="s-side-group"><?php foreach ($own as $it) echo $link($it); ?></div>
        <?php if ($locked): ?>
            <div class="s-side-group">
                <div class="s-side-label">With an account</div>
                <?php foreach ($locked as $it) echo $link($it); ?>
            </div>
        <?php endif; ?>
    </nav>
    <div class="s-side-foot">
        <div class="s-side-user">
            <img src="<?= e(avatar_url()) ?>" alt="">
            <span class="s-tx"><b>Demo student</b><span>Nothing is kept</span></span>
        </div>
        <div class="s-side-actions">
            <?= theme_switch() ?>
            <a class="s-btn quiet sm" href="<?= e(url('index.php')) ?>" title="Leave the demo"><?= $svg('signout') ?><span class="s-tx">Leave the demo</span></a>
        </div>
    </div>
</aside>
<div class="s-scrim" data-drawer-close></div>
<header class="s-topbar">
    <div class="s-topbar-in">
        <?= $brand ?>
        <div class="s-top-right">
            <?= theme_button() ?>
            <button type="button" class="s-icon-btn" data-drawer-open aria-controls="s-sidebar" aria-expanded="false" aria-label="Open the menu"><?= $svg('menu') ?></button>
        </div>
    </div>
</header>
<div class="dm-band" role="note">
    <span><b>This is a demo.</b> Nothing you do here is saved, and you are not asked for anything.</span>
    <span class="dm-band-go">
        <?php if ($join): ?><a class="s-btn sm" href="<?= e($join[1]) ?>"><?= e($join[0]) ?></a><?php endif; ?>
        <a class="s-btn sm quiet" href="<?= e(url('index.php')) ?>">Leave the demo</a>
    </span>
</div>
    <?php
    foreach (flash_take() as $f) {
        echo '<div class="s-main" style="padding-bottom:0">' . flash_box($f) . '</div>';
    }
}

function demo_shell_end(): void
{
    $s = $GLOBALS['__demo_shell'] ?? ['tabs' => [], 'link' => null];
    echo site_footer();
    if ($s['tabs'] && $s['link']): ?>
<nav class="s-tabbar" aria-label="Demo menu">
    <?php foreach ($s['tabs'] as $it) echo ($s['link'])($it); ?>
</nav>
    <?php endif; ?>
</body>
</html>
    <?php
}
