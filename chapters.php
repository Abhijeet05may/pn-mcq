<?php

/**
 * Every chapter a student can practise, live from the bank, with the
 * number of active questions in each and a search box. Words: the
 * 'chapters' section in includes/home_content.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_shell.php';

$x = PublicSite::ctx();
$c = $x['c'];
$pg = $c['pages']['chapters'];
$s = $c['sections']['chapters'];
$self = PublicSite::abs('chapters');

$items = [];
foreach ($x['chapterRows'] as $i => $r) {
    $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => (string)$r['name']];
}

pub_open([
    'key'         => 'chapters',
    'title'       => $pg['title'],
    'description' => $pg['description'],
    'crumbs'      => ['Chapters'],
    'updated'     => date('Y-m-d'),
    'ld'          => $items ? [['@type' => 'ItemList', '@id' => $self . '#chapters', 'name' => PublicSite::word('chapterList'), 'numberOfItems' => count($items), 'itemListElement' => $items]] : [],
]);
pub_page_head($pg['kicker'], $pg['h1'], $pg['lead']);
?>
    <section id="list" class="h-sec h-sec-tight" aria-label="Chapters">
        <div class="h-wrap h-prose h-prose-wide">
            <?php foreach ($s['blocks'] as $b) pub_block($b); ?>
            <p class="h-actions h-actions-left"><a class="h-btn solid" href="<?= e($x['practiceUrl']) ?>">Practise a chapter<?= pub_icon('arrow') ?></a></p>
        </div>
    </section>

    <?php pub_figures(); ?>
<?php
pub_related([
    ['guide', 'book', 'When to practise a chapter, and how often to come back to it.'],
    ['exams', 'target', 'How many physics questions each exam has.'],
    ['features', 'spark', 'Several chapters in one test, the notebook and the daily set.'],
]);
pub_cta('Pick a chapter you finished this week', 'One set within a day of the lesson shows whether the idea landed.');
pub_close();
