<?php

/**
 * Group tests, explained for someone who has not made one. Offered only
 * while student accounts are on (a group test needs one); otherwise the
 * address answers 404. Words: 'group' in includes/home_content.php; the
 * numbers are GroupTest's own limits.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_shell.php';

if (!PublicSite::has('group-tests')) {
    http_response_code(404);
    header('X-Robots-Tag: noindex');
    exit('Not found.');
}

$x = PublicSite::ctx();
$c = $x['c'];
$g = $c['group'];
$pg = $c['pages']['group-tests'];
$self = PublicSite::abs('group-tests');
$makeUrl = url($x['studentSignedIn'] ? 'student/groups.php' : ($x['signupOpen'] ? 'student/signup.php' : 'student/login.php'));

$howLd = [];
foreach ($g['steps'] as $i => [$name, $text]) {
    $howLd[] = ['@type' => 'HowToStep', 'position' => $i + 1, 'name' => PublicSite::fill($name), 'text' => PublicSite::fill($text)];
}

pub_open([
    'key'         => 'group-tests',
    'title'       => $pg['title'],
    'description' => $pg['description'],
    'crumbs'      => ['Group tests'],
    'updated'     => $c['updated'],
    'ld'          => [
        ['@type' => 'HowTo', '@id' => $self . '#howto', 'name' => PublicSite::fill('How to sit a group test with friends on {brand}'), 'step' => $howLd],
        PublicSite::faqNode($self . '#faq', $g['faq']),
    ],
]);
pub_page_head($pg['kicker'], $pg['h1'], $pg['lead']);
?>
    <div class="h-wrap"><p class="h-actions h-actions-left"><a class="h-btn solid lg" href="<?= e($makeUrl) ?>"><?= $x['studentSignedIn'] ? 'Make a group test' : 'Sign in to make one' ?><?= pub_icon('arrow') ?></a></p></div>

    <section id="how" class="h-sec h-sec-tight" aria-labelledby="how-title">
        <div class="h-wrap">
            <?php pub_h2('how-title', 'How it works', 'Four steps, one start time', ''); ?>
            <ol class="h-steps">
                <?php foreach ($g['steps'] as $i => [$title, $text]): ?>
                    <li><span class="h-step-n" aria-hidden="true">0<?= $i + 1 ?></span><h3><?= pub_t($title) ?></h3><p><?= pub_t($text) ?></p></li>
                <?php endforeach; ?>
            </ol>
        </div>
    </section>

    <section id="rules" class="h-sec" aria-labelledby="rules-title">
        <div class="h-wrap h-row rev">
            <div>
                <?php pub_h2('rules-title', 'The rules', 'Fair for everyone in the group', "The same paper, the same end time, and nothing seen early."); ?>
                <ul class="h-checks"><?php foreach ($g['points'] as $pt): ?><li><?= pub_icon('check') ?><span><?= pub_t($pt) ?></span></li><?php endforeach; ?></ul>
            </div>
            <div class="h-vis" aria-hidden="true"><div>
                <p class="h-vis-k"><?= pub_t($g['sample']) ?></p>
                <div class="h-stand">
                    <div><b>1</b><span>Student A.</span><span>72 / 80</span></div>
                    <div class="me"><b>2</b><span>You</span><span>68 / 80</span></div>
                    <div><b>3</b><span>Student B.</span><span>61 / 80</span></div>
                    <div><b>4</b><span>Student C.</span><span>55 / 80</span></div>
                </div>
            </div></div>
        </div>
    </section>

    <section id="faq" class="h-sec" aria-labelledby="faq-title">
        <div class="h-wrap h-narrow">
            <?php pub_h2('faq-title', 'Questions', 'Questions about group tests', '', true); ?>
            <?php pub_faq_list($g['faq']); ?>
        </div>
    </section>
<?php
pub_related([
    ['features', 'spark', 'Everything that comes with a test.'],
    ['pricing', 'tag', 'How many group tests each plan can make.'],
    ['how-it-works', 'layers', 'How a test works, from start to result.'],
]);
pub_cta('Practise together this week', 'Pick a chapter your group finished in class, set a time, and share the link.');
pub_close();
