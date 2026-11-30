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
 *         <?= entry_top() ?><?= entry_open() ?> …the card… <?= entry_close() ?><?= entry_foot() ?>
 *     (the Privacy and Terms pages keep a plain <main class="entry-main">: no panel)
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

/**
 * The page's middle: on a computer (900px and wider) a panel about the
 * site beside the form card; on a phone the card alone. Close it with
 * entry_close().
 */
function entry_open(string $for = 'student'): string
{
    return '<main class="entry-main"><div class="entry-split">' . entry_aside($for);
}

/**
 * The tabs above the form: Student, Parent, Teacher on a sign-in page,
 * Student account, Teacher account on a sign-up page
 * (PublicSite::waysIn()). Each tab is a link to its own page; with fewer
 * than two open there is no bar.
 *
 * @param string $kind    'signin' or 'signup'
 * @param string $current the tab this page is
 */
function entry_tabs(string $kind, string $current): string
{
    $tabs = PublicSite::waysIn($kind);
    if (count($tabs) < 2) {
        return '';
    }
    $out = '';
    foreach ($tabs as $key => [$label, $path]) {
        $out .= '<a class="entry-tab" href="' . e(url($path)) . '"' . ($key === $current ? ' aria-current="page"' : '') . '>' . e($label) . '</a>';
    }
    return '<nav class="entry-tabs" aria-label="' . ($kind === 'signup' ? 'Kind of account' : 'Who is signing in') . '">' . $out . '</nav>';
}

function entry_close(): string
{
    return '</div></main>';
}

/**
 * The panel beside the form. Each line is true of this site as it is set
 * up (AGENTS.md, public homepage: nothing untrue).
 */
function entry_aside(string $for = 'student'): string
{
    $title = 'Practise the way the exam is sat';
    $sub = 'Timed tests on the real exam layout, marked the exam\'s own way.';
    if ($for === 'parent') {
        $title = 'Follow your child\'s progress';
        $sub = 'What your child sees of their tests and results, on your own sign-in.';
        $points = [
            'Only your own child\'s details, never another student\'s',
            'A code to your email each time; no password to remember',
            'One sign-in for every child of yours who studies here',
        ];
    } elseif ($for === 'teacher') {
        $title = 'Test papers from our question bank';
        $sub = 'For teachers outside the institute who set papers for their own students.';
        $points = [
            'Pick questions by chapter and build a paper in minutes',
            'Print it with your own institute\'s name and logo, with its answer key',
            'A code to your email each time; no password to remember',
        ];
    } else {
        $points = [
            'The exam\'s own screen: question palette, Save & Next, Mark for Review',
            'Answers kept safe on your device if the internet drops',
            'Marked on the server; the answer key never reaches your phone',
        ];
        if (Student::loginMode() !== Student::LOGIN_OFF) {
            $points[] = 'With an account, every result and mistake in one place';
        }
    }
    $tick = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"'
        . ' stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12.5l4.5 4.5L19 7"/></svg>';
    $list = '';
    foreach ($points as $p) {
        $list .= '<li><span class="ea-tick">' . $tick . '</span><span>' . e($p) . '</span></li>';
    }

    // This institute's own copy: a fixed figure at the owner's word (12
    // November 2026), not a count: the bank here then held about 24,000,
    // the institute's own material more. Change it here if it stops being
    // true. Any other client's copy shows its own bank, counted and
    // rounded down, and nothing while it is small.
    $stats = '';
    if (SiteProfile::publicContent() === 'original') {
        $stats = '<p class="ea-stat"><b>1 Lakh+</b> questions</p>';
    } else {
        $n = (int)Db::value('SELECT COUNT(*) FROM questions WHERE is_active = 1');
        if ($n >= 100) {
            $stats = '<p class="ea-stat"><b>' . e(PublicSite::approx($n)) . '</b> questions</p>';
        }
    }

    return '<aside class="entry-aside" aria-label="About ' . e(brand_name()) . '">'
        . '<p class="ea-eyebrow">' . e(brand_name()) . '</p>'
        . '<h2 class="ea-title">' . e($title) . '</h2>'
        . '<p class="ea-sub">' . e($sub) . '</p>'
        . '<ul class="ea-list">' . $list . '</ul>'
        . '<div class="ea-stats">' . $stats . '</div>'
        . '</aside>';
}

function entry_foot(): string
{
    return site_footer();
}
