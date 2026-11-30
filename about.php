<?php

/**
 * About the institute and the portal, for parents as much as students.
 * Only facts: the fields left empty in 'about' (founded, teachers,
 * courses, hours, map, social) hide their part. The postal address and
 * the Grievance Officer come from super/app.php, as in the Privacy Policy.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_shell.php';

$x = PublicSite::ctx();
$c = $x['c'];
$about = $c['about'];
$pg = $c['pages']['about'];
$self = PublicSite::abs('about');
$address = trim((string)get_setting('legal_address'));
$gName = trim((string)get_setting('grievance_name'));
$gEmail = trim((string)get_setting('grievance_email'));

pub_open([
    'key'         => 'about',
    'title'       => $pg['title'],
    'description' => $pg['description'],
    'crumbs'      => ['About'],
    'updated'     => $c['updated'],
    'page_type'   => 'AboutPage',
]);
pub_page_head($pg['kicker'], $pg['h1'], $pg['lead']);
?>
    <section id="story" class="h-sec h-sec-tight" aria-labelledby="story-title">
        <div class="h-wrap h-row">
            <div>
                <?php pub_h2('story-title', 'The portal', 'Why the institute built it', ''); ?>
                <div class="h-prose">
                    <p><?= pub_t($about['text']) ?></p>
                    <p><?= pub_t("Regular tests matter most in the months before " . PublicSite::word('anExam') . ", and only when they feel like the exam. So the portal gives every paper the exam's own screen, clock and marking, and gives the teachers a clear picture of which chapters a batch finds hard.") ?></p>
                    <?php if ($about['founded'] !== ''): ?><p>Teaching since <?= e($about['founded']) ?>.</p><?php endif; ?>
                </div>
            </div>
            <div class="h-card">
                <h3>At a glance</h3>
                <ul class="h-checks">
                    <li><?= pub_icon('check') ?><span><?= pub_t(PublicSite::word('teaches')) ?></span></li>
                    <?php if ($x['questionCount'] > 0): ?><li><?= pub_icon('check') ?><span><?= pub_t('{questions+} questions in {chapters} chapters') ?></span></li><?php endif; ?>
                    <?php if (PublicSite::word('city') !== ''): ?><li><?= pub_icon('check') ?><span><?= pub_t('Based in ' . PublicSite::word('city')) ?></span></li><?php endif; ?>
                    <li><?= pub_icon('check') ?><span><?= pub_t('Works on any phone, nothing to install') ?></span></li>
                </ul>
            </div>
        </div>
    </section>

    <section id="principles" class="h-sec" aria-labelledby="principles-title">
        <div class="h-wrap">
            <?php pub_h2('principles-title', 'How we run it', 'Four rules the portal keeps', ''); ?>
            <ul class="h-principles">
                <?php foreach ($about['principles'] as [$ic, $title, $text]): ?>
                    <li><span class="h-feat-ic"><?= pub_icon($ic) ?></span><div><h3><?= pub_t($title) ?></h3><p><?= pub_t($text) ?></p></div></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <?php pub_figures('The portal in numbers'); ?>

    <?php if ($about['teachers'] || $about['courses']): ?>
        <section id="teaching" class="h-sec" aria-labelledby="teaching-title">
            <div class="h-wrap h-prose">
                <?php pub_h2('teaching-title', 'Teaching', 'Teachers and courses', ''); ?>
                <?php if ($about['teachers']): ?>
                    <h3>Teachers</h3>
                    <ul><?php foreach ($about['teachers'] as $tch): ?><li><strong><?= e($tch['name'] ?? '') ?></strong><?= !empty($tch['about']) ? ' — ' . e($tch['about']) : '' ?></li><?php endforeach; ?></ul>
                <?php endif; ?>
                <?php if ($about['courses']): ?>
                    <h3>Courses</h3>
                    <ul><?php foreach ($about['courses'] as $course): ?><li><?= e($course) ?></li><?php endforeach; ?></ul>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>

    <section id="parents" class="h-sec" aria-labelledby="parents-title">
        <div class="h-wrap h-row">
            <div>
                <?php pub_h2('parents-title', 'For parents', 'What the portal gives your child', $c['parents']['lead']); ?>
                <div class="h-prose">
                    <p><?= pub_t($c['parents']['text']) ?></p>
                    <p><?= pub_t($c['parents']['close']) ?></p>
                    <?php if ($x['parentSignIn']): ?>
                        <p>A parent follows their child's tests and results with a parent sign-in, using the email the child gave when making their account or the one the institute has: a code comes to that email each time, with no password.</p>
                        <p><a class="h-btn solid" href="<?= e(url('parent/login.php')) ?>" rel="nofollow">Parent sign-in</a></p>
                    <?php endif; ?>
                </div>
            </div>
            <div class="h-card">
                <h3>What parents often ask about</h3>
                <ul class="h-checks"><?php foreach ($c['parents']['points'] as $pt): ?><li><?= pub_icon('check') ?><span><?= pub_t($pt) ?></span></li><?php endforeach; ?></ul>
            </div>
        </div>
    </section>

    <?php if ($address !== '' || $gName !== '' || $gEmail !== '' || $about['social']): ?>
        <section id="details" class="h-sec" aria-labelledby="details-title">
            <div class="h-wrap h-prose">
                <?php pub_h2('details-title', 'Details', 'Where to find us', ''); ?>
                <?php if ($address !== ''): ?><p><strong>Address:</strong> <?= e($address) ?></p><?php endif; ?>
                <?php if ($gName !== '' || $gEmail !== ''): ?>
                    <p><strong>Grievance Officer:</strong> <?= e($gName) ?><?php if ($gEmail !== ''): ?> (<a href="mailto:<?= e($gEmail) ?>"><?= e($gEmail) ?></a>)<?php endif; ?>, as named in the <a href="<?= e(url('privacy.php')) ?>">Privacy Policy</a>.</p>
                <?php endif; ?>
                <?php if ($about['social']): ?>
                    <p class="h-links"><?php foreach ($about['social'] as $label => $href): ?><a href="<?= e($href) ?>" rel="noopener me" target="_blank"><?= e($label) ?></a> <?php endforeach; ?></p>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
<?php
pub_related([
    ['why-us', 'shield', 'Why a score from here can be trusted.'],
    ['contact', 'chat', 'Call, WhatsApp or write to us.'],
    ['features', 'spark', 'Everything that comes with a test.'],
]);
pub_cta();
pub_close();
