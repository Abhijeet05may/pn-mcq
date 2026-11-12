<?php
/**
 * The frame round the student entry pages (guest form, sign-in, sign-up,
 * the code page, forgot and reset password): a top bar whose name leads
 * back to the homepage, and a short footer with the way to get help.
 * Those pages were a lone card with no way back to the site.
 *
 * Usage, inside <body>:
 *     <?= entry_top() ?><main class="entry-main"> …the card… </main><?= entry_foot() ?>
 */

function entry_top(): string
{
    $home = url('');
    $logo = brand_logo_url();
    $brand = $logo
        ? '<img src="' . e($logo) . '" alt="' . e(brand_name()) . '" class="entry-logo">'
        : '<span class="entry-badge" aria-hidden="true">' . e(brand_short()) . '</span><span class="entry-name">' . e(brand_name()) . '</span>';
    return '<header class="entry-top">'
        . '<a class="entry-brand" href="' . e($home) . '" aria-label="' . e(brand_name()) . ': home">' . $brand . '</a>'
        . '<a class="entry-home" href="' . e($home) . '"><span aria-hidden="true">←</span> Home</a>'
        . '</header>';
}

function entry_foot(): string
{
    $help = array_filter([
        trim((string)get_setting('contact_phone')),
        trim((string)get_setting('contact_email')),
    ]);
    return '<footer class="entry-foot">'
        . ($help ? '<p>Need help? ' . e(implode(' · ', $help)) . '</p>' : '')
        . '<p>© ' . date('Y') . ' ' . e(brand_name()) . ' · <a href="' . e(url('')) . '">Home</a></p>'
        . '</footer>';
}
