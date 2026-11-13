<?php
/**
 * The posters carousel at the top of a student page (lib/Posters.php).
 * Prints nothing when this viewer has no poster, so the page keeps no
 * empty band.
 *
 * Without JavaScript it is a row of pictures to swipe or scroll through;
 * assets/js/carousel.js adds the arrows, the dots and the turning every
 * few seconds (never for someone who asked for less motion, and paused
 * while the pointer or keyboard is on it).
 */
declare(strict_types=1);

function poster_carousel(): string
{
    $posters = Posters::forViewer();
    if (!$posters) {
        return '';
    }
    $n = count($posters);
    $h = '<section class="pc" aria-roledescription="carousel" aria-label="News and offers" data-carousel>'
        . '<div class="pc-track" id="pc-track" aria-live="off">';
    foreach ($posters as $i => $p) {
        $img = '<picture>'
            . ($p['image_mobile'] ? '<source media="(max-width: 699px)" srcset="' . e(image_url($p['image_mobile'])) . '">' : '')
            . '<img src="' . e(image_url($p['image'])) . '" alt="' . e($p['title']) . '"'
            . ($i === 0 ? ' fetchpriority="high"' : ' loading="lazy"') . ' decoding="async">'
            . '</picture>';
        $link = Posters::href($p['link_url']);
        if ($link) {
            [$href, $away] = $link;
            $img = '<a href="' . e($href) . '"' . ($away ? ' target="_blank" rel="noopener"' : '') . '>' . $img . '</a>';
        }
        $h .= '<div class="pc-slide' . ($p['image_mobile'] ? ' has-phone' : '') . '" role="group" aria-roledescription="slide"'
            . ' aria-label="' . ($i + 1) . ' of ' . $n . '">' . $img . '</div>';
    }
    $h .= '</div>';
    if ($n > 1) {
        $arrow = static fn(string $d): string =>
            '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $d . '"/></svg>';
        $h .= '<button type="button" class="pc-arrow pc-prev" data-pc-prev aria-controls="pc-track" aria-label="Previous poster" hidden>' . $arrow('M15 6l-6 6 6 6') . '</button>'
            . '<button type="button" class="pc-arrow pc-next" data-pc-next aria-controls="pc-track" aria-label="Next poster" hidden>' . $arrow('M9 6l6 6-6 6') . '</button>'
            . '<div class="pc-bar" hidden>'
            . '<button type="button" class="pc-play" data-pc-play aria-label="Stop the posters turning">'
            . '<svg class="pc-i-pause" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><rect x="7" y="5" width="3.5" height="14" rx="1"/><rect x="13.5" y="5" width="3.5" height="14" rx="1"/></svg>'
            . '<svg class="pc-i-play" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>'
            . '</button><div class="pc-dots">';
        for ($i = 0; $i < $n; $i++) {
            $h .= '<button type="button" class="pc-dot" data-pc-dot="' . $i . '" aria-label="Poster ' . ($i + 1) . '"></button>';
        }
        $h .= '</div></div>';
    }
    $h .= '</section>';
    static $js = false;
    if (!$js) {
        $js = true;
        $h .= '<script defer src="' . e(asset_url('assets/js/carousel.js')) . '"></script>';
    }
    return $h;
}
