<?php

/**
 * Why us: the reasons a score here can be trusted, each a fact about how
 * the site works, and a checklist any student can hold any test portal
 * to. No comparison names another company. Words: 'reasons' and
 * 'checklist' in includes/home_content.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_shell.php';

$x = PublicSite::ctx();
$c = $x['c'];
$pg = $c['pages']['why-us'];
$self = PublicSite::abs('why-us');
$faq = array_slice(array_values(array_filter($c['faq'], static fn($f) => in_array($f[2], ['start', 'plans', 'privacy', 'marks'], true))), 0, 8);

pub_open([
    'key'         => 'why-us',
    'title'       => $pg['title'],
    'description' => $pg['description'],
    'crumbs'      => ['Why us'],
    'updated'     => $c['updated'],
    'ld'          => [PublicSite::faqNode($self . '#faq', $faq)],
]);
pub_page_head($pg['kicker'], $pg['h1'], $pg['lead']);
?>
    <section id="reasons" class="h-sec h-sec-tight" aria-labelledby="reasons-title">
        <div class="h-wrap">
            <?php pub_h2('reasons-title', 'The short answer', 'Nine reasons, each one a fact', ''); ?>
            <p class="h-answer"><b>In short:</b> <?= pub_t("A test on {brand} is fair (the answer key never reaches your device), feels like the exam (the same screen and marking), never loses an answer, and ends with a result that shows what to revise.") ?></p>
            <?php pub_reasons($c['reasons']); ?>
        </div>
    </section>

    <?php pub_figures('The site in numbers'); ?>

    <section id="checklist" class="h-sec" aria-labelledby="check-title">
        <div class="h-wrap">
            <?php pub_h2('check-title', 'Before you choose', 'What to check in any test portal', "Whichever site you practise on, ask these questions. A practice score is only as good as the answers."); ?>
            <?php pub_checklist(); ?>
        </div>
    </section>

    <section id="screen" class="h-sec" aria-labelledby="screen-title">
        <div class="h-wrap">
            <?php pub_h2('screen-title', 'See it', 'The screen you will meet on the day', "Exam Center follows the layout of the computer-based test, down to the five colours of the question palette."); ?>
            <div class="h-prose"><?php pub_block(['split', [['mock']], [['palette']]]); ?></div>
        </div>
    </section>

    <section id="day" class="h-sec" aria-labelledby="day-title">
        <div class="h-wrap">
            <?php pub_h2('day-title', $c['day']['kicker'], $c['day']['title'], $c['day']['lead']); ?>
            <?php pub_day(); ?>
        </div>
    </section>

    <?php if ($faq): ?>
        <section id="faq" class="h-sec" aria-labelledby="faq-title">
            <div class="h-wrap h-narrow">
                <?php pub_h2('faq-title', 'Questions', 'Questions students and parents ask', '', true); ?>
                <?php pub_faq_list($faq); ?>
                <?php pub_more('faq', 'All questions', '', true); ?>
            </div>
        </section>
    <?php endif; ?>
<?php
pub_related([
    ['features', 'spark', 'Every feature, grouped by when it helps.'],
    ['pricing', 'tag', 'Start free; see what each plan adds.'],
    ['about', 'home', 'The institute behind the portal.'],
    ['guide', 'book', 'How to prepare for physics with practice tests.'],
]);
pub_cta('See for yourself', 'Sit one chapter test. If the result does not show you something new about your preparation, you have lost ten minutes.');
pub_close();
