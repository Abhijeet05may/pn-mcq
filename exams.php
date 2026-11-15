<?php

/**
 * The four exams: each pattern and marking in full, compared side by
 * side, time per question, and the marks calculator. Words: 'exams' in
 * includes/home_content.php, checked against the official bulletins each
 * year ('updated' moves when they are).
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_shell.php';

// Written only for the exams this site was built for; the generic words leave it out.
if (!PublicSite::has('exams')) {
    http_response_code(404);
    header('X-Robots-Tag: noindex');
    exit('Not found.');
}

$x = PublicSite::ctx();
$c = $x['c'];
$pg = $c['pages']['exams'];
$ex = $c['exams'];
$self = PublicSite::abs('exams');
$faq = array_values(array_filter($c['faq'], static fn($f) => $f[2] === 'exams'));

// The time-per-question table lives in the study guide's content.
$timeTable = null;
foreach ($c['guide']['items'] as [$title, $blocks]) {
    foreach ($blocks as $b) {
        if ($b[0] === 'table' && str_starts_with($b[1], 'Average time per question')) {
            $timeTable = $b;
        }
    }
}

pub_open([
    'key'         => 'exams',
    'title'       => $pg['title'],
    'description' => $pg['description'],
    'crumbs'      => ['Exams'],
    'updated'     => $c['updated'],
    'ld'          => [PublicSite::faqNode($self . '#faq', $faq)],
]);
pub_page_head($pg['kicker'], $pg['h1'], $pg['lead']);
?>
    <div class="h-wrap">
        <ul class="h-toc" aria-label="On this page">
            <li><a href="#compare">Side by side</a></li>
            <?php foreach ($ex['items'] as $e): ?><li><a href="#<?= e($e['id']) ?>"><?= e($e['name']) ?></a></li><?php endforeach; ?>
            <li><a href="#time">Time per question</a></li>
            <li><a href="#calculator">Marks calculator</a></li>
        </ul>
    </div>

    <section id="compare" class="h-sec h-sec-tight" aria-labelledby="compare-title">
        <div class="h-wrap">
            <?php pub_h2('compare-title', 'Side by side', 'The four exams compared', ''); ?>
            <div class="h-prose h-prose-wide"><?php foreach ($ex['intro'] as $b) pub_block($b); ?></div>
        </div>
    </section>

    <?php foreach ($ex['items'] as $e): ?>
        <section id="<?= e($e['id']) ?>" class="h-sec" aria-labelledby="<?= e($e['id']) ?>-title">
            <div class="h-wrap">
                <article class="h-xpane on">
                    <div class="h-xpane-l">
                        <p class="h-exam-tag"><?= pub_t($e['tag']) ?></p>
                        <h2 id="<?= e($e['id']) ?>-title" class="h-xpane-h"><?= e($e['name']) ?> exam pattern</h2>
                        <p class="h-xsum"><?= pub_t($e['summary']) ?></p>
                        <dl class="h-chips">
                            <?php foreach ($e['chips'] as [$value, $label]): ?>
                                <div><dt><?= pub_t($label) ?></dt><dd><?= pub_t($value) ?></dd></div>
                            <?php endforeach; ?>
                        </dl>
                    </div>
                    <div class="h-xpane-r h-prose">
                        <?php foreach ($e['blocks'] as $b) pub_block($b); ?>
                    </div>
                </article>
            </div>
        </section>
    <?php endforeach; ?>

    <section id="time" class="h-sec" aria-labelledby="time-title">
        <div class="h-wrap">
            <?php pub_h2('time-title', 'Pace', 'How much time you get per question', "JEE Main gives about 2 minutes 24 seconds a question, BITSAT about 1 minute 23 seconds and NEET about 1 minute, if the paper is split evenly."); ?>
            <div class="h-prose h-prose-wide">
                <?php if ($timeTable) pub_block($timeTable); ?>
                <?php foreach ($ex['after'] as $b) pub_block($b); ?>
            </div>
        </div>
    </section>

    <section id="calculator" class="h-sec" aria-labelledby="calc-sec-title">
        <div class="h-wrap">
            <?php pub_h2('calc-sec-title', 'Work it out', 'What would your score be?', "Type how many you got right and wrong, and the calculator applies the exam's own marking.", true); ?>
            <div class="h-play"><?php pub_calc(); ?><?php pub_try(); ?></div>
        </div>
    </section>

    <?php if ($faq): ?>
        <section id="faq" class="h-sec" aria-labelledby="faq-title">
            <div class="h-wrap h-narrow">
                <?php pub_h2('faq-title', 'Questions', 'Questions about the exams', '', true); ?>
                <?php pub_faq_list($faq); ?>
            </div>
        </section>
    <?php endif; ?>
<?php
pub_related([
    ['guide', 'book', 'How often to sit mocks, negative marking and the last thirty days.'],
    ['chapters', 'layers', 'Every chapter you can practise.'],
    ['how-it-works', 'screen', 'How a test works here, from start to result.'],
]);
pub_cta('Practise in the pattern of your exam', 'Pick your exam and a chapter, or sit a full mock paper with its own timing and marking.');
pub_close();
