<?php

/**
 * The courses this site offers, each a card linking to its own page
 * (courses/<slug>). Only published pages of active courses, written by
 * the institute in admin/course_pages.php; with none, this answers 404.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/public_shell.php';

if (!PublicSite::has('courses')) {
    http_response_code(404);
    header('X-Robots-Tag: noindex');
    exit('Not found.');
}

$x = PublicSite::ctx();
$pages = $x['coursePages'];
$names = SiteProfile::listWords(array_column($pages, 'short_name'));
$self = PublicSite::abs('courses');
$updated = max(array_map(static fn($p) => substr((string)($p['updated_at'] ?: $p['created_at']), 0, 10), $pages));

$items = [];
foreach ($pages as $i => $p) {
    $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'url' => public_url(CoursePage::path($p)), 'name' => (string)$p['headline']];
}

pub_open([
    'key'         => 'courses',
    'title'       => 'Courses: Chapter Practice and Mock Tests | {brand}',
    'description' => 'The courses you can practise on {brand}: ' . $names . '. Chapter practice and full mock papers for each, marked by the server.',
    'crumbs'      => ['Courses'],
    'updated'     => $updated,
    'ld'          => [['@type' => 'ItemList', '@id' => $self . '#courses', 'name' => 'Courses', 'numberOfItems' => count($items), 'itemListElement' => $items]],
]);
pub_page_head('Courses', 'Courses you can practise', 'Chapter practice and full mock papers for ' . $names . '. Open a course to see what it covers, its chapters and how to start.');
?>
    <section id="list" class="h-sec h-sec-tight" aria-label="Courses">
        <div class="h-wrap">
            <ul class="h-courses">
                <?php foreach ($pages as $p): ?><li><?php pub_course_card($p, 'h2'); ?></li><?php endforeach; ?>
            </ul>
        </div>
    </section>

    <?php pub_figures(); ?>
<?php
pub_related([
    ['chapters', 'book', 'Every chapter you can practise, in one list.'],
    ['how-it-works', 'layers', 'From choosing a test to reading the result, step by step.'],
    ['pricing', 'tag', 'What the free account and each plan include.'],
]);
pub_cta();
pub_close();
