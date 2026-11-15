<?php
/**
 * Forms in a window, for the staff pages (assets/css/popups.css,
 * assets/js/popups.js). A page prints a button with pp_button() and the
 * window with pp_open() … pp_close() around its form.
 *
 * Without script the button is a link to ?open=<id>, and the page prints
 * that window open in its own place, so every form still works. A page
 * also opens a window itself (pp_open(..., true)) when its form came back
 * with an error, so what was typed is shown again with the reason.
 */

/** The window asked for in the address (?open=<id>), if any. */
function pp_requested(): string
{
    $id = (string)($_GET['open'] ?? '');
    return preg_match('/^[a-z0-9-]{1,40}$/', $id) ? $id : '';
}

/** A button that opens window $id. */
function pp_button(string $id, string $label, string $class = 'btn', string $icon = ''): string
{
    $q = $_GET;
    $q['open'] = $id;
    return '<a class="' . e($class) . '" href="?' . e(http_build_query($q)) . '#pp-' . e($id) . '" data-pp="pp-' . e($id) . '">'
        . $icon . e($label) . '</a>';
}

/** The start of window $id; $open prints it open (asked for, or a form that came back). */
function pp_open(string $id, string $title, string $sub = '', bool $open = false, string $size = ''): string
{
    $open = $open || pp_requested() === $id;
    $q = $_GET;
    unset($q['open']);
    $back = '?' . http_build_query($q);
    return '<dialog class="pp' . ($size !== '' ? ' pp-' . e($size) : '') . '" id="pp-' . e($id) . '" aria-labelledby="pp-' . e($id) . '-title"' . ($open ? ' open' : '') . '>'
        . '<div class="pp-head"><div><h2 id="pp-' . e($id) . '-title">' . e($title) . '</h2>'
        . ($sub !== '' ? '<p>' . e($sub) . '</p>' : '') . '</div>'
        . '<a class="pp-x pp-close" href="' . e($back === '?' ? '?' : $back) . '" aria-label="Close">&times;</a></div>';
}

/** The end of a window. */
function pp_close(): string
{
    return '</dialog>';
}

/** A Cancel link for a window's foot: closes it, or without script reloads the page. */
function pp_cancel(string $label = 'Cancel'): string
{
    $q = $_GET;
    unset($q['open']);
    return '<a class="btn pp-close" href="?' . e(http_build_query($q)) . '">' . e($label) . '</a>';
}

/** The window's styles and script, once per page. */
function pp_assets(): string
{
    return '<link rel="stylesheet" href="' . e(asset_url('assets/css/popups.css')) . '">'
        . '<script src="' . e(asset_url('assets/js/popups.js')) . '" defer></script>';
}
