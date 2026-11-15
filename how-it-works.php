<?php

/**
 * How it works: the four steps, the two test screens, what happens when
 * the internet drops, how a paper is marked, and what the result shows.
 * Words: 'steps', 'sections' and 'parents' in includes/home_content.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_shell.php';

$x = PublicSite::ctx();
$c = $x['c'];
$brand = $x['brand'];
$pg = $c['pages']['how-it-works'];
$self = PublicSite::abs('how-it-works');
$faq = array_values(array_filter($c['faq'], static fn($f) => in_array($f[2], ['test', 'marks'], true)));

$howLd = [];
foreach ($c['steps']['items'] as $i => [$name, $text]) {
    $howLd[] = ['@type' => 'HowToStep', 'position' => $i + 1, 'name' => PublicSite::fill($name), 'text' => PublicSite::fill($text), 'url' => $self . '#step-' . ($i + 1)];
}

pub_open([
    'key'         => 'how-it-works',
    'title'       => $pg['title'],
    'description' => $pg['description'],
    'crumbs'      => ['How it works'],
    'updated'     => $c['updated'],
    'ld'          => [
        ['@type' => 'HowTo', '@id' => $self . '#howto', 'name' => 'How to take ' . PublicSite::word('aTest') . ' on ' . $brand, 'totalTime' => 'PT3H', 'step' => $howLd],
        PublicSite::faqNode($self . '#faq', $faq),
    ],
]);
pub_page_head($pg['kicker'], $pg['h1'], $pg['lead']);
?>
    <section id="steps" class="h-sec h-sec-tight" aria-labelledby="steps-title">
        <div class="h-wrap">
            <?php pub_h2('steps-title', 'Four steps', $c['steps']['title'], $c['steps']['lead']); ?>
            <ol class="h-steps">
                <?php foreach ($c['steps']['items'] as $i => [$title, $text]): ?>
                    <li id="step-<?= $i + 1 ?>">
                        <span class="h-step-n" aria-hidden="true">0<?= $i + 1 ?></span>
                        <h3><?= pub_t($title) ?></h3>
                        <p><?= pub_t($text) ?></p>
                    </li>
                <?php endforeach; ?>
            </ol>
            <p class="h-center h-dim h-small"><?= pub_t($c['steps']['note']) ?></p>
        </div>
    </section>

    <?php foreach (['test-screen' => 'The exam screen', 'results' => 'After every paper'] as $id => $kicker): $s = $c['sections'][$id]; ?>
        <section id="<?= e($id) ?>" class="h-sec" aria-labelledby="<?= e($id) ?>-title">
            <div class="h-wrap">
                <?php pub_h2($id . '-title', $kicker, $s['title'], $s['lead']); ?>
                <div class="h-prose h-prose-wide"><?php foreach ($s['blocks'] as $b) pub_block($b); ?></div>
            </div>
        </section>
    <?php endforeach; ?>

    <section id="fair" class="h-sec" aria-labelledby="fair-title">
        <div class="h-wrap h-row">
            <div>
                <?php pub_h2('fair-title', 'Fair by design', 'How a paper is kept fair', "The rules every paper follows, whoever sits it and wherever they are."); ?>
                <ul class="h-checks"><?php foreach ($c['parents']['points'] as $pt): ?><li><?= pub_icon('check') ?><span><?= pub_t($pt) ?></span></li><?php endforeach; ?></ul>
            </div>
            <div class="h-card">
                <h3>Try the marking yourself</h3>
                <p>Use the marks calculator on the Exams page, or try a sample question below.</p>
                <?php pub_more('exams', 'Open the marks calculator', 'calculator'); ?>
            </div>
        </div>
    </section>

    <?php if (PublicSite::hasPlay()): ?>
    <section id="try" class="h-sec" aria-labelledby="play-title">
        <div class="h-wrap">
            <?php pub_h2('play-title', 'Try it now', 'Answer one question the way a test works', '', true); ?>
            <div class="h-play"><?php pub_try(); ?><?php pub_calc(); ?></div>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($faq): ?>
        <section id="faq" class="h-sec" aria-labelledby="faq-title">
            <div class="h-wrap h-narrow">
                <?php pub_h2('faq-title', 'Questions', 'Questions about tests and marking', '', true); ?>
                <?php pub_faq_list($faq); ?>
            </div>
        </section>
    <?php endif; ?>
<?php
pub_related([
    ['features', 'spark', 'Everything that comes with a test.'],
    ['exams', 'target', 'Each exam\'s pattern and marking.'],
    ['group-tests', 'users', 'Sit the same paper as your friends.'],
]);
pub_cta();
pub_close();
