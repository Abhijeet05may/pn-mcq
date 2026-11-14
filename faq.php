<?php

/**
 * Every question and answer, grouped by topic. Words: 'faq' and
 * 'faqTopics' in includes/home_content.php; each answer is worded from
 * the settings, so it never describes a feature that is switched off.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_shell.php';

$x = PublicSite::ctx();
$c = $x['c'];
$pg = $c['pages']['faq'];
$self = PublicSite::abs('faq');

$byTopic = [];
foreach ($c['faq'] as $f) {
    $byTopic[$f[2]][] = $f;
}
$all = $c['faq'];
if ($c['group']) {
    foreach ($c['group']['faq'] as $f) {
        $f[2] = 'study';
        $byTopic['study'][] = $f;
        $all[] = $f;
    }
}

pub_open([
    'key'         => 'faq',
    'title'       => $pg['title'],
    'description' => $pg['description'],
    'crumbs'      => ['FAQ'],
    'updated'     => $c['updated'],
    'ld'          => [PublicSite::faqNode($self . '#faq', $all)],
]);
pub_page_head($pg['kicker'], $pg['h1'], $pg['lead']);
?>
    <div class="h-wrap">
        <ul class="h-toc" aria-label="Topics">
            <?php foreach ($c['faqTopics'] as $key => $label): if (empty($byTopic[$key])) continue; ?>
                <li><a href="#<?= e($key) ?>"><?= e($label) ?> (<?= count($byTopic[$key]) ?>)</a></li>
            <?php endforeach; ?>
        </ul>
    </div>

    <section id="faq" class="h-sec h-sec-tight" aria-label="Questions by topic">
        <div class="h-wrap h-narrow h-faq-groups">
            <?php foreach ($c['faqTopics'] as $key => $label): if (empty($byTopic[$key])) continue; ?>
                <div class="h-faq-group">
                    <h2 id="<?= e($key) ?>"><?= e($label) ?></h2>
                    <?php pub_faq_list($byTopic[$key]); ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="h-sec h-sec-tight" aria-labelledby="ask-title">
        <div class="h-wrap h-narrow">
            <div class="h-card h-center">
                <h2 id="ask-title" class="h-related-title">Did not find your question?</h2>
                <p>Write to us and we will answer.</p>
                <?php pub_more('contact', 'Contact us', '', true); ?>
            </div>
        </div>
    </section>
<?php
pub_related([
    ['how-it-works', 'layers', 'How a test works, step by step.'],
    ['pricing', 'tag', 'What each plan includes.'],
    ['guide', 'book', 'How to prepare for physics with practice tests.'],
]);
pub_cta();
pub_close();
