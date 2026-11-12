<?php
/**
 * Day and night for the pages a student sees: the homepage, the entry
 * pages and the dashboard pages. Not the test screens (Modern, Exam
 * Center), which stay light like the real exam.
 *
 * The page follows the device until the visitor picks; the pick is kept
 * in this browser (localStorage 'pn-home-theme', the homepage's key from
 * before, so an earlier pick still holds) and written to <html> as
 * data-theme by theme_head() before anything paints. The colours are the
 * --h- set (homepage) and, on pages with body class "s-themed", the dark
 * --s- set, both in assets/css/tokens.css.
 */

/** Inside <head>, before the stylesheets. */
function theme_head(): string
{
    return '<meta name="color-scheme" content="light dark">'
        . '<script>(function(){var d=document.documentElement;d.className=(d.className.replace(/\bno-js\b/,"")+" js").trim();'
        . 'try{var t=localStorage.getItem("pn-home-theme");if(t==="dark"||t==="light")d.setAttribute("data-theme",t);}catch(e){}})();</script>'
        . '<script defer src="' . e(asset_url('assets/js/site-theme.js')) . '"></script>';
}

/**
 * The switch. It shows what it would switch to: a moon by day, a sun by
 * night. Hidden until JavaScript has run, since it can do nothing without.
 *
 * @param string $class the button's own classes
 * @param string $ic    the icons' size class
 */
function theme_button(string $class = 't-toggle', string $ic = 't-ic'): string
{
    $svg = static fn(string $which, string $paths): string =>
        '<svg class="' . e($ic) . ' t-' . $which . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"'
        . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths . '</svg>';
    return '<button type="button" class="' . e($class) . '" data-theme-toggle aria-label="Switch to night mode" title="Day or night">'
        . $svg('moon', '<path d="M20 14.5A8 8 0 1 1 9.5 4a6.5 6.5 0 0 0 10.5 10.5z"/>')
        . $svg('sun', '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>')
        . '</button>';
}
