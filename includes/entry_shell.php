<?php
/**
 * The frame round the student entry pages (guest form, sign-in, sign-up,
 * the code page, forgot and reset password), in the homepage's look: a
 * top bar whose name leads back to the homepage, with the day/night
 * switch and a Home button, and the site footer.
 *
 * Usage:
 *     in <head>:  <?= entry_head() ?>   (after student-entry.css)
 *     in <body class="s-themed">:
 *         <?= entry_top() ?><main class="entry-main"> …the card… </main><?= entry_foot() ?>
 */

require_once __DIR__ . '/theme.php';
require_once __DIR__ . '/site_footer.php';
require_once __DIR__ . '/form_fields.php';
require_once __DIR__ . '/captcha_field.php';
require_once __DIR__ . '/consent_field.php';

function entry_head(): string
{
    return '<link rel="stylesheet" href="' . e(asset_url('assets/css/site.css')) . '">' . theme_head()
        . '<script defer src="' . e(asset_url('assets/js/inputs.js')) . '"></script>';
}

function entry_top(): string
{
    $home = url('');
    $logo = brand_logo_url();
    $brand = $logo
        ? '<img src="' . e($logo) . '" alt="" class="entry-logo"><span class="entry-name">' . e(brand_name()) . '</span>'
        : '<span class="entry-badge" aria-hidden="true">' . e(brand_short()) . '</span><span class="entry-name">' . e(brand_name()) . '</span>';
    // A message left by the page before (an account deleted, say), shown once.
    $flash = '';
    foreach (flash_take() as $f) {
        $flash .= '<div class="entry-flash notice notice-success" role="status">' . e($f['text']) . '</div>';
    }
    return '<header class="entry-top"><div class="entry-top-in">'
        . '<a class="entry-brand" href="' . e($home) . '" aria-label="' . e(brand_name()) . ': home">' . $brand . '</a>'
        . '<div class="entry-actions">' . theme_button()
        . '<a class="entry-home" href="' . e($home) . '"><span aria-hidden="true">←</span> Home</a></div>'
        . '</div></header>' . $flash;
}

function entry_foot(): string
{
    return site_footer();
}
