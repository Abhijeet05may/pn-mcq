<?php
/**
 * Pieces shared by the Exam Center pages (the two instruction pages and
 * the test screen): our own brand strip, the candidate panel and the five
 * palette symbols. Our logo and name only; the exam's own are never used.
 */

/** Logo (or the short name) and institute name, with the test name. */
function ec_brand(string $testName): string
{
    $logo = brand_logo_url();
    $mark = $logo
        ? '<img class="ec-brand-logo" src="' . e($logo) . '" alt="">'
        : '<span class="ec-brand-short" aria-hidden="true">' . e(brand_short()) . '</span>';
    $tagline = trim((string)get_setting('brand_tagline'));
    return '<header class="ec-brand">' . $mark
        . '<div class="ec-brand-text"><b>' . e(brand_name()) . '</b>'
        . ($tagline !== '' ? '<span>' . e($tagline) . '</span>' : '') . '</div>'
        . '<div class="ec-brand-test">' . e($testName) . '</div></header>';
}

/** A neutral head-and-shoulders figure; the app keeps no photos. */
function ec_avatar(): string
{
    return '<svg class="ec-avatar" viewBox="0 0 80 80" aria-hidden="true" focusable="false">'
        . '<rect width="80" height="80" rx="6" class="ec-avatar-bg"/>'
        . '<circle cx="40" cy="30" r="15" fill="currentColor"/>'
        . '<path d="M12 78c0-17 12.5-28 28-28s28 11 28 28z" fill="currentColor"/>'
        . '</svg>';
}

function ec_candidate(string $name): string
{
    return '<div class="ec-candidate">' . ec_avatar()
        . '<div class="ec-candidate-name">' . e($name) . '</div></div>';
}

/**
 * Covers an Exam Center page below 900px (CSS only, so it works before any
 * script runs) with the way back to Modern. $switch is the markup of the
 * link or button that does it, or null when the test allows Exam Center only.
 */
function ec_phone_block(string $text, ?string $switch): string
{
    return '<div class="ec-phone-block" role="alertdialog" aria-labelledby="ec-phone-title">'
        . '<div class="ec-phone-box"><h2 id="ec-phone-title">' . e(ExamCenterText::t('phone.title')) . '</h2>'
        . '<p>' . e($switch !== null ? $text : ExamCenterText::t('phone.no_switch')) . '</p>'
        . ($switch ?? '') . '</div></div>';
}

/**
 * One palette symbol. $state is one of the engine's five states:
 * answered, not-answered, not-visited, marked, marked-answered.
 */
function ec_symbol(string $state, string $label): string
{
    return '<span class="ec-sym ec-' . e($state) . '"><span>' . e($label) . '</span><i class="ec-tick"></i></span>';
}
