<?php

/**
 * llms.txt, served from here (see .htaccess): the public site's own words
 * as plain Markdown, for AI assistants that read a site before quoting
 * it. Built from includes/home_content.php through PublicSite, so it can
 * never say something the pages do not, and it lists every public page
 * that exists (PublicSite::PAGES) and the latest blog posts.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';

$x = PublicSite::ctx();
$c = $x['c'];
$f = [PublicSite::class, 'fill'];

header('Content-Type: text/plain; charset=utf-8');

$out = [];
$out[] = '# ' . $x['brand'];
$out[] = '';
$out[] = '> ' . $f($c['what']['answer']);
$out[] = '';
$out[] = 'Last updated: ' . $c['updated'];
$out[] = '';
foreach ($c['what']['cards'] as [$q, $a]) {
    $out[] = '- ' . $f($q) . ' ' . $f($a);
}
$out[] = '';

$out[] = '## Pages';
$out[] = '';
foreach (PublicSite::PAGES as $key => $_) {
    if (!PublicSite::has($key)) {
        continue;
    }
    $desc = $key === 'home' ? $c['meta']['description'] : ($c['pages'][$key]['description'] ?? '');
    $out[] = '- [' . PublicSite::label($key) . '](' . PublicSite::abs($key) . '): ' . $f($desc);
}
$out[] = '';

$out[] = '## In numbers';
$out[] = '';
foreach (PublicSite::figures() as [, $shown, $label]) {
    $out[] = '- ' . $shown . ' ' . $label;
}
$out[] = '';

$out[] = '## ' . $f($c['steps']['title']);
$out[] = '';
foreach ($c['steps']['items'] as $i => [$title, $text]) {
    $out[] = ($i + 1) . '. ' . $f($title) . ': ' . $f($text);
}
$out[] = '';

$out[] = '## What comes with every paper';
$out[] = '';
foreach ($c['offer']['items'] as [, $title, $text]) {
    $out[] = '- ' . $f($title) . ': ' . $f($text);
}
$out[] = '';

$out[] = '## Why ' . $x['brand'];
$out[] = '';
foreach ($c['reasons'] as [$title, $text]) {
    $out[] = '- ' . $f($title) . ': ' . $f($text);
}
$out[] = '';

if ($c['exams']['items']) {
    $out[] = '## ' . $f($c['exams']['title']);
    $out[] = '';
    foreach ($c['exams']['items'] as $ex) {
        $chips = implode(', ', array_map(static fn($ch) => $ch[0] . ' ' . $ch[1], $ex['chips']));
        $out[] = '- ' . $ex['name'] . ' (' . $f($ex['tag']) . '; ' . $chips . '): ' . $f($ex['summary']);
    }
    $out[] = '';
}

if ($x['plans']) {
    $out[] = '## Plans';
    $out[] = '';
    $out[] = '- Free account: ' . implode('; ', Plans::freeFeatures());
    foreach ($x['plans'] as $p) {
        $out[] = '- ' . $p['name'] . ' (' . Plans::money(Plans::price($p)) . ' for ' . (int)$p['days'] . ' days, paid once, no renewal): '
            . implode('; ', Plans::features((int)$p['id']));
    }
    $out[] = '';
}

if ($c['guide']['items']) {
    $out[] = '## ' . $f($c['guide']['title']);
    $out[] = '';
    foreach ($c['guide']['items'] as $i => [$title]) {
        $out[] = ($i + 1) . '. ' . $f($title);
    }
    $out[] = '';
}

if ($x['coursePages']) {
    $out[] = '## Courses';
    $out[] = '';
    foreach ($x['coursePages'] as $p) {
        $out[] = '- [' . $p['headline'] . '](' . public_url(CoursePage::path($p)) . '): ' . $p['summary'];
    }
    $out[] = '';
}

if (PublicSite::has('blog') && class_exists('Blog')) {
    $posts = Blog::latest(10);
    if ($posts) {
        $out[] = '## Latest articles';
        $out[] = '';
        foreach ($posts as $p) {
            $out[] = '- [' . $p['title'] . '](' . public_url(Blog::path($p)) . '): ' . $p['summary'];
        }
        $out[] = '';
    }
}

$out[] = '## Frequently asked questions';
$out[] = '';
foreach ($c['faq'] as [$q, $a]) {
    $out[] = '### ' . $f($q);
    $out[] = '';
    $out[] = $f($a);
    $out[] = '';
}

$out[] = '## About';
$out[] = '';
$out[] = $f($c['about']['text']);
if ($x['phone'] !== '') {
    $out[] = '- Phone: ' . $x['phone'];
}
if ($x['email'] !== '') {
    $out[] = '- Email: ' . $x['email'];
}

echo implode("\n", $out) . "\n";
