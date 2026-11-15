<?php

/**
 * Features: everything that comes with a test, grouped by when it helps
 * (on the screen, after handing in, every day, when stuck, with friends,
 * the rules every paper follows). Words: 'featureGroups' in
 * includes/home_content.php, each group present only while the settings
 * allow what it describes.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_shell.php';

$x = PublicSite::ctx();
$c = $x['c'];
$pg = $c['pages']['features'];
$groups = $c['featureGroups'];
$groupIcon = ['screen' => 'screen', 'results' => 'chart', 'daily' => 'target', 'help' => 'chat', 'together' => 'users', 'safe' => 'shield'];

$faq = array_slice(array_values(array_filter($c['faq'], static fn($f) => in_array($f[2], ['test', 'study'], true))), 0, 8);
$self = PublicSite::abs('features');

// The features, as a list a search engine can read.
$list = [];
$n = 0;
foreach ($groups as [$gTitle, , $items]) {
    foreach ($items as [, $title, $text]) {
        $list[] = ['@type' => 'ListItem', 'position' => ++$n, 'name' => PublicSite::fill($title), 'description' => PublicSite::fill($text)];
    }
}

pub_open([
    'key'         => 'features',
    'title'       => $pg['title'],
    'description' => $pg['description'],
    'crumbs'      => ['Features'],
    'updated'     => $c['updated'],
    'ld'          => [
        ['@type' => 'ItemList', '@id' => $self . '#features', 'name' => PublicSite::fill('Features of the {brand} test portal'), 'itemListElement' => $list],
        PublicSite::faqNode($self . '#faq', $faq),
    ],
]);
pub_page_head($pg['kicker'], $pg['h1'], $pg['lead'], $c['hero']['points']);
?>
    <div class="h-wrap">
        <ul class="h-toc" aria-label="On this page">
            <?php foreach ($groups as $key => [$gTitle]): ?>
                <li><a href="#<?= e($key) ?>"><?= pub_t($gTitle) ?></a></li>
            <?php endforeach; ?>
        </ul>
    </div>

    <section class="h-sec h-sec-tight" aria-label="Features">
        <div class="h-wrap">
            <?php foreach ($groups as $key => [$gTitle, $gLead, $items]): ?>
                <section class="h-fgroup" id="<?= e($key) ?>" aria-labelledby="g-<?= e($key) ?>">
                    <div class="h-fgroup-head">
                        <span class="h-feat-ic"><?= pub_icon($groupIcon[$key] ?? 'spark') ?></span>
                        <div><h2 id="g-<?= e($key) ?>"><?= pub_t($gTitle) ?></h2><p><?= pub_t($gLead) ?></p></div>
                    </div>
                    <ul class="h-features">
                        <?php foreach ($items as [$ic, $title, $text]): ?>
                            <li>
                                <span class="h-feat-ic"><?= pub_icon($ic) ?></span>
                                <h3><?= pub_t($title) ?></h3>
                                <p><?= pub_t($text) ?></p>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($key === 'screen'): ?>
                        <div class="h-prose h-fgroup-pic"><?php pub_block(['split', [['mock']], [['palette']]]); ?></div>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
    </section>

    <?php pub_figures('The site in numbers'); ?>

    <?php if (PublicSite::hasPlay()): ?>
    <section id="try" class="h-sec" aria-labelledby="play-title">
        <div class="h-wrap">
            <?php pub_h2('play-title', 'Try it now', 'A sample question and the marks calculator', "No sign-in needed for these two.", true); ?>
            <div class="h-play"><?php pub_try(); ?><?php pub_calc(); ?></div>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($faq): ?>
        <section id="faq" class="h-sec" aria-labelledby="faq-title">
            <div class="h-wrap h-narrow">
                <?php pub_h2('faq-title', 'Questions', 'Questions about the features', '', true); ?>
                <?php pub_faq_list($faq); ?>
                <?php pub_more('faq', 'All questions', '', true); ?>
            </div>
        </section>
    <?php endif; ?>
<?php
pub_related([
    ['why-us', 'shield', 'Why a score from here can be trusted, and what to check in any test portal.'],
    ['how-it-works', 'layers', 'From choosing a test to reading the result, step by step.'],
    ['pricing', 'tag', 'What the free account and each plan include.'],
    ['exams', 'target', 'The pattern and marking of each exam, and what it means for physics.'],
]);
pub_cta('Try it on your next chapter', 'Start with one chapter you finished this week. It takes ten minutes and the result shows exactly what to revise.');
pub_close();
