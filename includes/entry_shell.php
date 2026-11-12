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
function entry_open(): string
{
    return '<main class="entry-main"><div class="entry-split">' . entry_aside();
}

function entry_close(): string
{
    return '</div></main>';
}

/**
 * The panel beside the form. Each line is true of this site as it is set
 * up (AGENTS.md, public homepage: nothing untrue); the numbers are live
 * and a zero hides its figure.
 */
function entry_aside(): string
{
    $questions = $chapters = $mocks = 0;
    try {
        $row = Db::one(
            "SELECT COUNT(q.id) AS q, COUNT(DISTINCT c.id) AS c
               FROM chapters c JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1
              WHERE c.is_visible = 1"
        );
        $questions = (int)($row['q'] ?? 0);
        $chapters = (int)($row['c'] ?? 0);
        $mocks = (int)Db::value("SELECT COUNT(*) FROM exam_patterns WHERE mode = 'mock' AND is_active = 1");
    } catch (Throwable $e) {
        error_log('entry panel counts: ' . $e->getMessage());
    }

    $points = [
        'The exam\'s own screen: question palette, Save & Next, Mark for Review',
        'Answers kept safe on your device if the internet drops',
        'Marked on the server; the answer key never reaches your phone',
    ];
    if (Student::loginMode() !== Student::LOGIN_OFF) {
        $points[] = 'With an account, every result and mistake in one place';
    }
    $tick = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"'
        . ' stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12.5l4.5 4.5L19 7"/></svg>';
    $list = '';
    foreach ($points as $p) {
        $list .= '<li><span class="ea-tick">' . $tick . '</span><span>' . e($p) . '</span></li>';
    }

    $stats = '';
    foreach ([[$questions, 'questions'], [$chapters, 'chapters'], [$mocks, 'mock papers']] as [$n, $what]) {
        if ($n > 0) {
            $stats .= '<div class="ea-stat"><b>' . e(number_format($n)) . '</b><span>' . e($what) . '</span></div>';
        }
    }

    return '<aside class="entry-aside" aria-label="About ' . e(brand_name()) . '">'
        . '<p class="ea-eyebrow">' . e(brand_name()) . '</p>'
        . '<h2 class="ea-title">Practise the way the exam is sat</h2>'
        . '<p class="ea-sub">Timed tests on the real exam layout, marked the exam\'s own way.</p>'
        . '<ul class="ea-list">' . $list . '</ul>'
        . ($stats !== '' ? '<div class="ea-stats">' . $stats . '</div>' : '')
        . '</aside>';
}

function entry_foot(): string
{
    return site_footer();
}
