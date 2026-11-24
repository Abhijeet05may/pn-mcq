<?php
/**
 * The frame round a signed-in teacher user's pages (tutor/, lib/Tutor.php):
 * the student pages' look and day/night tokens, a top bar with their pages
 * and Sign out, and the site footer.
 *
 *     tutor_open('My account', $tutor, 'account');
 *     ... page ...
 *     tutor_close();
 */

declare(strict_types=1);

require_once __DIR__ . '/theme.php';
require_once __DIR__ . '/site_footer.php';

function tutor_open(string $title, array $tutor, string $page = 'index', string $head = ''): void
{
    $links = ['index' => ['Home', 'tutor/index.php'], 'papers' => ['My papers', 'tutor/papers.php']];
    // Products to buy (migration 065): offered while one is on sale, and always to someone who bought one.
    if (TutorShop::ready() && (TutorShop::products(true) || TutorShop::purchases((int)$tutor['id']))) {
        $links['products'] = ['Buy access', 'tutor/products.php'];
    }
    // Study notes in a product they hold (migration 083).
    if (TutorShop::notesAccess((int)$tutor['id']) !== null) {
        $links['notes'] = ['Notes', 'tutor/notes.php'];
    }
    $links += ['profile' => ['My profile', 'tutor/profile.php'], 'account' => ['My account', 'tutor/account.php']];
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
    <?= theme_head() ?>
    <?= $head ?>
    <style>
        body.t-page { margin: 0; font-family: var(--font-ui); background: var(--s-page); color: var(--s-ink); min-height: 100vh; display: flex; flex-direction: column; }
        body.t-page > .site-foot { margin-top: auto; }
        .t-top { background: var(--s-card); border-bottom: 1px solid var(--s-line); }
        .t-top-in { max-width: 960px; margin: 0 auto; padding: 10px 16px; display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .t-brand { font-weight: 800; color: var(--s-ink); text-decoration: none; margin-right: auto; }
        .t-brand small { display: block; font-weight: 500; font-size: 12px; color: var(--s-ink-dim); }
        .t-top form { margin: 0; }
        .t-top a[aria-current="page"] { border-color: var(--s-primary); color: var(--s-primary); }
        .t-main { max-width: 960px; width: 100%; margin: 0 auto; padding: 20px 16px 32px; box-sizing: border-box; display: grid; gap: 14px; }
        .t-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
        .t-list li { display: flex; justify-content: space-between; gap: 10px; align-items: baseline; border-bottom: 1px solid var(--s-line); padding-bottom: 8px; }
        .t-list li:last-child { border-bottom: 0; padding-bottom: 0; }
        .t-field { display: grid; gap: 4px; margin-bottom: 12px; }
        .t-field label { font-weight: 600; font-size: 14px; }
    </style>
</head>
<body class="t-page s-themed">
<header class="t-top">
    <div class="t-top-in">
        <a class="t-brand" href="<?= e(url('tutor/index.php')) ?>"><?= e(brand_name()) ?><small>Teacher: <?= e((string)$tutor['name']) ?></small></a>
        <?php foreach ($links as $key => [$label, $href]): ?>
            <a class="s-btn quiet sm" href="<?= e(url($href)) ?>" <?= $page === $key ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
        <?= theme_button() ?>
        <form method="post" action="<?= e(url('tutor/logout.php')) ?>"><?= csrf_field() ?><button type="submit" class="s-btn quiet sm">Sign out</button></form>
    </div>
</header>
<?php foreach (flash_take() as $f): ?>
    <div class="t-main" style="padding-bottom: 0;"><div class="notice-flash"><?= e($f['text']) ?></div></div>
<?php endforeach; ?>
<main class="t-main">
    <?php
}

function tutor_close(): void
{
    echo '</main>' . site_footer() . '</body></html>';
}
