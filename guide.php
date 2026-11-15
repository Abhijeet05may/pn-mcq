<?php

/**
 * The study guide in full: ten steps, each its own section with an
 * anchor, written as advice a teacher would give. Words: 'guide' in
 * includes/home_content.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_shell.php';

// Written only for the exams this site was built for; the generic words leave it out.
if (!PublicSite::has('guide')) {
    http_response_code(404);
    header('X-Robots-Tag: noindex');
    exit('Not found.');
}

$x = PublicSite::ctx();
$c = $x['c'];
$pg = $c['pages']['guide'];
$g = $c['guide'];
$self = PublicSite::abs('guide');
$slug = static fn(string $s): string => trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-');

$sections = [];
foreach ($g['items'] as $i => [$title]) {
    $sections[] = ['@type' => 'WebPageElement', 'name' => PublicSite::fill($title), 'url' => $self . '#' . $slug($title)];
}

pub_open([
    'key'         => 'guide',
    'title'       => $pg['title'],
    'description' => $pg['description'],
    'crumbs'      => ['Study guide'],
    'updated'     => $c['updated'],
    'og_type'     => 'article',
    'ld'          => [[
        '@type' => 'Article', '@id' => $self . '#article', 'headline' => PublicSite::fill($pg['h1']),
        'description' => PublicSite::fill($pg['description']), 'inLanguage' => 'en-IN',
        'author' => ['@id' => public_url('') . '#organization'], 'publisher' => ['@id' => public_url('') . '#organization'],
        'dateModified' => $c['updated'], 'mainEntityOfPage' => $self, 'image' => PublicSite::shareImage(),
        'hasPart' => $sections,
    ]],
]);
pub_page_head($pg['kicker'], $pg['h1'], $pg['lead']);
?>
    <div class="h-wrap">
        <ol class="h-toc" aria-label="The ten steps">
            <?php foreach ($g['items'] as $i => [$title]): ?>
                <li><a href="#<?= e($slug($title)) ?>"><?= $i + 1 ?>. <?= pub_t($title) ?></a></li>
            <?php endforeach; ?>
        </ol>
    </div>

    <section class="h-sec h-sec-tight" aria-label="The guide">
        <div class="h-wrap h-article">
            <div class="h-article-body">
                <?php foreach ($g['items'] as $i => [$title, $blocks]): ?>
                    <h2 id="<?= e($slug($title)) ?>"><?= $i + 1 ?>. <?= pub_t($title) ?></h2>
                    <div class="h-prose"><?php foreach ($blocks as $b) pub_block($b); ?></div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <section id="try" class="h-sec" aria-labelledby="play-title">
        <div class="h-wrap">
            <?php pub_h2('play-title', 'Put it to work', 'Check the sums for your exam', '', true); ?>
            <div class="h-play"><?php pub_calc(); ?><?php pub_try(); ?></div>
        </div>
    </section>
<?php
pub_related([
    ['exams', 'target', 'Each exam\'s pattern and time per question.'],
    ['blog', 'pen', 'More articles on preparing for physics.'],
    ['features', 'spark', 'The notebook, the daily set and the result page that this guide relies on.'],
]);
pub_cta('Start with one chapter', 'Practise the chapter you finished this week, then come back to it in seven days.');
pub_close();
