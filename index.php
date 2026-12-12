<?php

/**
 * The public homepage: the address a student reaches from Google.
 *
 * Every word comes from includes/home_content.php and the live numbers
 * from PublicSite; this file only draws. The head, top bar, footer and
 * floating buttons are includes/public_shell.php, shared with the other
 * public pages. Signed-in students and staff see the same page with a
 * way back to their own area, never a redirect, so the page Google
 * indexes is the page people land on.
 *
 * Content is plain text escaped on output. The only markup is ours.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_shell.php';

$x = PublicSite::ctx();
$c = $x['c'];
$brand = $x['brand'];
$loginMode = $x['loginMode'];
$t = 'pub_t';
$icon = 'pub_icon';
$renderBlock = 'pub_block';

$questionCount = $x['questionCount'];
$chapterCount  = $x['chapterCount'];
$mockCount     = $x['mockCount'];
$phone = $x['phone'];
$email = $x['email'];
$telHref  = $x['telHref'];
$waHref   = $x['waHref'];
$mailHref = $x['mailHref'];
$about = $c['about'];
$addr  = array_filter($about['address'] ?? []);
$hasContact = $telHref || $waHref || $mailHref || !empty($addr['street']) || $about['map_url'] !== '';

$studentSignedIn = $x['studentSignedIn'];
$studentKnown    = $x['studentKnown'];
$guestName   = (string)($_SESSION['student']['name'] ?? '');
$practiceUrl = $x['practiceUrl'];
$mockUrl     = $x['mockUrl'];
[$startUrl, $startLabel] = PublicSite::start(true);

// The ways to start, for the choice in the hero (owner's request, 1.63.0):
// one sign-in and one sign-up, each with a tab for whoever it is for
// (PublicSite::waysIn()), and the guest's way. Each opens its own page.
$choices = [];
if (!$studentKnown) {
    $signInTabs = PublicSite::waysIn('signin');
    $signUpTabs = PublicSite::waysIn('signup');
    if ($signInTabs) {
        $who = array_values(array_intersect_key(['student' => 'students', 'parent' => 'parents', 'teacher' => 'teachers'], $signInTabs));
        $sub = count($who) > 1
            ? ucfirst(implode(', ', array_slice($who, 0, -1)) . ' and ' . end($who)) . ': one page, a tab for each.'
            : ($who[0] === 'students' ? 'With your roll number or email, and your password.' : 'With a code sent to your email.');
        $choices[] = [url('signin'), 'Sign in', $sub];
    }
    if ($signUpTabs) {
        $choices[] = [url('signup'), 'Create an account', isset($signUpTabs['student'])
            ? 'Free. Keep every test, result and your mistake notebook.'
            : 'For teachers: make test papers from our question bank.'];
    }
    if ($loginMode !== Student::LOGIN_REQUIRED) {
        $choices[] = [url('student/info.php'), 'Continue as a guest', 'No account. Your name and email, then choose a test.'];
    }
    // The demo (lib/StudentDemo.php, 2.12.0): nothing typed, nothing kept.
    if (StudentDemo::offered()) {
        $choices[] = [url('demo/index.php'), 'Try the app first', 'No sign-up and nothing to type: a short demo test and a look round.'];
    }
}


// Plans, for the pricing band: only where people can make their own account.
$plans = $x['plans'];
$group = $c['group'];
// The sample breakdown names real chapters; its percentages are labelled a sample.
$sampleChapters = array_slice(array_column($x['chapterRows'], 'name'), 0, 5);

// The homepage shows the questions people ask first; the FAQ page has them all.
$homeFaq = array_slice($c['faq'], 0, 8);
$posts = PublicSite::has('blog') ? Blog::latest(3) : [];

$howLd = [];
foreach ($c['steps']['items'] as $i => [$name, $text]) {
    $howLd[] = ['@type' => 'HowToStep', 'position' => $i + 1, 'name' => PublicSite::fill($name), 'text' => PublicSite::fill($text)];
}
$home = public_url('');

pub_open([
    'key'         => 'home',
    'title'       => $c['meta']['title'],
    'description' => $c['meta']['description'],
    'updated'     => $c['updated'],
    'ld'          => [
        ['@type' => 'HowTo', '@id' => $home . '#how-it-works', 'name' => 'How to take a test on the ' . $brand . ' portal', 'step' => $howLd],
        PublicSite::faqNode($home . '#faq', $homeFaq),
    ],
]);
?>
    <!-- ================= hero ================= -->
    <section class="h-hero" aria-labelledby="hero-title">
        <div class="h-wrap h-hero-in">
            <?php if ($c['badge'] !== ''): ?>
                <p class="h-badge"><b>New</b> <?= pub_t($c['badge']) ?></p>
            <?php else: ?>
                <p class="h-kicker"><?= pub_t($c['hero']['kicker']) ?></p>
            <?php endif; ?>
            <h1 id="hero-title" class="h-title"><?= pub_t($c['hero']['title']) ?></h1>
            <p class="h-hero-lead"><?= pub_t($c['hero']['text']) ?></p>
            <ul class="h-points">
                <?php foreach ($c['hero']['points'] as $pt): ?>
                    <li><?= pub_icon('check') ?><?= pub_t($pt) ?></li>
                <?php endforeach; ?>
            </ul>

            <?php /* The way in, in the hero itself: the student says how they
                     want to start, and each choice opens its own page, where
                     the form, its checks, the agreement and the CAPTCHA live
                     (owner's request: a choice here, not a form). Only the
                     ways the settings allow are offered. */ ?>
            <div class="h-start" id="start">
                <?php if (!$studentKnown): ?>
                    <h2 class="h-start-title">How do you want to start?</h2>
                    <nav class="h-choices" aria-label="Ways to start">
                        <?php foreach ($choices as $i => [$href, $title, $sub]): ?>
                            <a class="h-choice<?= $i === 0 ? ' first' : '' ?>" href="<?= e($href) ?>">
                                <span class="h-choice-text"><b><?= e($title) ?></b><span><?= e($sub) ?></span></span>
                                <?= pub_icon('arrow') ?>
                            </a>
                        <?php endforeach; ?>
                    </nav>
                    <?php if (isset($signInTabs['parent'])): ?>
                        <p class="h-start-alt">A parent? <a href="<?= e(url('signin?as=parent')) ?>" rel="nofollow">Sign in on the Parent tab</a> with the email your child or the institute gave for you.</p>
                    <?php endif; ?>
                <?php else: ?>
                    <h2 class="h-start-title">Welcome back<?= $guestName !== '' ? ', ' . e($guestName) : '' ?></h2>
                    <div class="h-start-actions">
                        <a class="h-btn solid lg" href="<?= e($studentSignedIn ? url('student/home.php') : url('student/select.php')) ?>"><?= $studentSignedIn ? 'Open my dashboard' : 'Choose a test' ?><?= pub_icon('arrow') ?></a>
                        <a class="h-btn ghost lg" href="<?= e($practiceUrl) ?>">Chapter practice</a>
                        <a class="h-btn ghost lg" href="<?= e($mockUrl) ?>">Mock papers</a>
                    </div>
                    <?php if (!$studentSignedIn): ?>
                        <p class="h-start-alt">Not <?= e($guestName) ?>? <a href="<?= e(url('student/info.php')) ?>">Change details</a></p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <p class="h-hero-more" id="hero-actions">
                <a href="<?= e($practiceUrl) ?>">Practise a chapter</a>
                <span aria-hidden="true">·</span> <a href="<?= e($mockUrl) ?>">See the mock papers</a>
                <?php if (PublicSite::has('features')): ?>
                    <span aria-hidden="true">·</span> <a href="<?= e(PublicSite::href('features')) ?>">See every feature</a>
                <?php endif; ?>
            </p>
        </div>

        <?php /* A picture of the student's dashboard, drawn in HTML so it
                 costs nothing to load. Decorative, and labelled a sample. */ ?>
        <div class="h-wrap">
            <div class="h-shot" aria-hidden="true">
                <div class="h-frame">
                    <div class="h-chrome"><i></i><i></i><i></i></div>
                    <div class="h-app">
                        <div class="h-app-side">
                            <small>Learn</small><span class="on">Home</span><span>Practice</span><span>Daily revision</span><span>Group tests</span>
                            <small>Mock tests</small>
                            <?php foreach ($c['exams']['items'] ? array_column($c['exams']['items'], 'name') : array_slice(array_column(Course::all(true), 'short_name'), 0, 5) as $exName): ?><span><?= e($exName) ?></span><?php endforeach; ?>
                        </div>
                        <div class="h-app-main">
                            <div class="h-app-stats"><div><b>18</b><span>tests taken</span></div><div><b>71%</b><span>accuracy</span></div><div><b>6</b><span>day streak</span></div></div>
                            <div class="h-app-chart"><span>Score, last 10 tests</span>
                                <div class="h-bars"><?php foreach ([40, 52, 48, 61, 58, 66, 64, 72, 78, 83] as $hgt): ?><i style="height: <?= $hgt ?>%"></i><?php endforeach; ?></div>
                            </div>
                        </div>
                        <div class="h-app-right">
                            <div class="h-mini"><span>Today's revision</span><div class="h-ring"><div>7/10</div></div></div>
                            <?php if ($sampleChapters): ?>
                                <div class="h-mini"><span>Weakest chapter</span><b><?= e($sampleChapters[0]) ?></b><em>42% right</em></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <p class="h-shot-note"><?= pub_t($c['showcase']) ?></p>
            </div>
        </div>

        <?php if ($questionCount > 0): ?>
            <div class="h-wrap h-strip">
                <p><?= pub_t($c['strip']) ?></p>
                <?php if ($c['exams']['items']): ?>
                <div class="h-strip-exams">
                    <?php foreach ($c['exams']['items'] as $ex): ?>
                        <a href="<?= e(PublicSite::has('exams') ? PublicSite::href('exams', $ex['id']) : '#exam-' . $ex['id']) ?>"><?= e($ex['name']) ?></a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

    <?php pub_figures(); ?>

    <!-- ================= what it is: the answer first ================= -->
    <section id="what" class="h-sec h-sec-tight" aria-labelledby="what-title">
        <div class="h-wrap">
            <?php pub_h2('what-title', 'In short', $c['what']['title'], '', true); ?>
            <div class="h-summary">
                <p class="h-what-answer"><?= pub_t($c['what']['answer']) ?></p>
                <p class="h-meta"><?= pub_icon('calendar') ?>Last updated <time datetime="<?= e($c['updated']) ?>"><?= e(date('j F Y', strtotime($c['updated']))) ?></time></p>
            </div>
            <ul class="h-trio">
                <?php foreach ($c['what']['cards'] as [$q, $a]): ?>
                    <li><h3><?= pub_t($q) ?></h3><p><?= pub_t($a) ?></p></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <!-- ================= more than a test ================= -->
    <section id="more-than-tests" class="h-sec" aria-labelledby="offer-title">
        <div class="h-wrap">
            <?php pub_h2('offer-title', $c['offer']['kicker'], $c['offer']['title'], $c['offer']['lead']); ?>
            <?php pub_tiles($c['offer']['items']); ?>
            <?php pub_more('features', 'See every feature', '', true); ?>
        </div>
    </section>

    <?php if (PublicSite::hasPlay()): ?>
    <!-- ================= try it ================= -->
    <section id="try" class="h-sec" aria-labelledby="play-title">
        <div class="h-wrap">
            <?php pub_h2('play-title', 'Try it now', 'See how a question and a score work, before you start', "No sign-in needed for these two. The question is a sample; the calculator uses each exam's own marking.", true); ?>
            <div class="h-play">
                <?php pub_try(); ?>
                <?php pub_calc(); ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- ================= how it works ================= -->
    <section id="how-it-works" class="h-sec" aria-labelledby="how-title">
        <div class="h-wrap">
            <?php pub_h2('how-title', 'How it works', $c['steps']['title'], $c['steps']['lead'], true); ?>
            <ol class="h-steps">
                <?php foreach ($c['steps']['items'] as $i => [$title, $text]): ?>
                    <li>
                        <span class="h-step-n" aria-hidden="true">0<?= $i + 1 ?></span>
                        <h3><?= pub_t($title) ?></h3>
                        <p><?= pub_t($text) ?></p>
                    </li>
                <?php endforeach; ?>
            </ol>
            <p class="h-center h-dim h-small"><?= pub_t($c['steps']['note']) ?></p>
            <?php pub_more('how-it-works', 'How a test works, step by step', '', true); ?>
        </div>
    </section>

    <?php if ($c['exams']['items']): ?>
    <!-- ================= exams ================= -->
    <section id="exams" class="h-sec" aria-labelledby="exams-title">
        <div class="h-wrap">
            <?php pub_h2('exams-title', 'The four exams', $c['exams']['title'], $c['exams']['lead']); ?>
            <?php /* Tabs once the script runs; without it every exam is shown,
                     one under another, so nothing is hidden from a reader or
                     a search engine. */ ?>
            <div class="h-xtabs" role="tablist" aria-label="Exams">
                <?php foreach ($c['exams']['items'] as $i => $ex): ?>
                    <button type="button" role="tab" id="tab-<?= e($ex['id']) ?>" aria-controls="exam-<?= e($ex['id']) ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>" data-exam-tab="exam-<?= e($ex['id']) ?>"><?= e($ex['name']) ?></button>
                <?php endforeach; ?>
            </div>
            <div class="h-xpanes">
                <?php foreach ($c['exams']['items'] as $i => $ex): ?>
                    <article class="h-xpane<?= $i === 0 ? ' on' : '' ?>" id="exam-<?= e($ex['id']) ?>" role="tabpanel" aria-labelledby="tab-<?= e($ex['id']) ?>">
                        <div class="h-xpane-l">
                            <p class="h-exam-tag"><?= pub_t($ex['tag']) ?></p>
                            <h3><?= e($ex['name']) ?></h3>
                            <p class="h-xsum"><?= pub_t($ex['summary']) ?></p>
                            <dl class="h-chips">
                                <?php foreach ($ex['chips'] as [$value, $label]): ?>
                                    <div><dt><?= pub_t($label) ?></dt><dd><?= pub_t($value) ?></dd></div>
                                <?php endforeach; ?>
                            </dl>
                        </div>
                        <div class="h-xpane-r h-prose">
                            <?php foreach ($ex['blocks'] as $b) { if ($b[0] === 'table') { pub_block($b); break; } } ?>
                            <?php pub_more('exams', 'Full ' . $ex['name'] . ' pattern', $ex['id']); ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <?php if (!$c['exams']['items'] && PublicSite::has('courses')): ?>
    <!-- ================= courses (written by the institute) ================= -->
    <section id="courses" class="h-sec" aria-labelledby="courses-title">
        <div class="h-wrap">
            <?php pub_h2('courses-title', 'Courses', 'Courses you can practise', 'Chapter practice and full mock papers for each. Open a course to see what it covers.', true); ?>
            <ul class="h-courses">
                <?php foreach (array_slice($x['coursePages'], 0, 6) as $cp): ?><li><?php pub_course_card($cp); ?></li><?php endforeach; ?>
            </ul>
            <?php pub_more('courses', 'See every course', '', true); ?>
        </div>
    </section>
    <?php endif; ?>

    <!-- ================= why us ================= -->
    <section id="why" class="h-sec" aria-labelledby="why-title">
        <div class="h-wrap">
            <?php pub_h2('why-title', 'Why ' . $brand, 'Why students trust a score from here', "Six reasons, each one a fact about how the site works.", true); ?>
            <?php pub_reasons(array_slice($c['reasons'], 0, 6)); ?>
            <?php pub_more('why-us', 'All the reasons, and what to check in any test portal', '', true); ?>
        </div>
    </section>

    <!-- ================= a day ================= -->
    <section id="day" class="h-sec" aria-labelledby="day-title">
        <div class="h-wrap">
            <?php pub_h2('day-title', $c['day']['kicker'], $c['day']['title'], $c['day']['lead']); ?>
            <?php pub_day(); ?>
        </div>
    </section>

    <?php if ($group): ?>
        <!-- ================= group tests ================= -->
        <section id="group-tests" class="h-sec" aria-labelledby="group-title">
            <div class="h-wrap h-row rev">
                <div>
                    <?php pub_h2('group-title', $group['kicker'], $group['title'], $group['lead']); ?>
                    <ul class="h-checks">
                        <?php foreach ($group['points'] as $pt): ?>
                            <li><?= pub_icon('check') ?><span><?= pub_t($pt) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php pub_more('group-tests', 'How group tests work'); ?>
                </div>
                <div class="h-vis" aria-hidden="true"><div>
                    <p class="h-vis-k"><?= pub_t($group['sample']) ?></p>
                    <div class="h-stand">
                        <div><b>1</b><span>Student A.</span><span>72 / 80</span></div>
                        <div class="me"><b>2</b><span>You</span><span>68 / 80</span></div>
                        <div><b>3</b><span>Student B.</span><span>61 / 80</span></div>
                        <div><b>4</b><span>Student C.</span><span>55 / 80</span></div>
                    </div>
                </div></div>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($plans): ?>
        <!-- ================= pricing ================= -->
        <section id="pricing" class="h-sec" aria-labelledby="pricing-title">
            <div class="h-wrap">
                <?php pub_h2('pricing-title', $c['pricing']['kicker'], $c['pricing']['title'], $c['pricing']['lead'], true); ?>
                <?php pub_plans(); ?>
                <?php pub_more('pricing', 'Compare every plan, line by line', '', true); ?>
            </div>
        </section>
    <?php endif; ?>

    <!-- ================= chapters ================= -->
    <section id="chapters" class="h-sec" aria-labelledby="chapters-title">
        <div class="h-wrap">
            <?php pub_h2('chapters-title', 'Chapter practice', $c['sections']['chapters']['title'], $c['sections']['chapters']['lead']); ?>
            <div class="h-prose h-prose-wide">
                <?php pub_block(PublicSite::has('chapters') ? ['chapters', 8] : ['chapters']); ?>
            </div>
            <?php pub_more('chapters', 'See all ' . $chapterCount . ' chapters'); ?>
        </div>
    </section>

    <!-- ================= FAQ ================= -->
    <section id="faq" class="h-sec" aria-labelledby="faq-title">
        <div class="h-wrap h-narrow">
            <?php pub_h2('faq-title', 'Questions', 'Frequently asked questions', 'Short answers to what students and parents ask most. Tap a question to open it.', true); ?>
            <?php pub_faq_list($homeFaq); ?>
            <?php pub_more('faq', 'All ' . count($c['faq']) . ' questions, by topic', '', true); ?>
        </div>
    </section>

    <?php if ($posts): ?>
        <!-- ================= blog ================= -->
        <section id="blog" class="h-sec" aria-labelledby="blog-title">
            <div class="h-wrap">
                <?php pub_h2('blog-title', 'From the blog', 'Read before your next paper', "Preparation advice from the institute's teachers."); ?>
                <ul class="h-posts">
                    <?php foreach ($posts as $p): ?><li><?php pub_post_card($p); ?></li><?php endforeach; ?>
                </ul>
                <?php pub_more('blog', 'All articles'); ?>
            </div>
        </section>
    <?php endif; ?>

    <!-- ================= parents ================= -->
    <section id="parents" class="h-sec" aria-labelledby="parents-title">
        <div class="h-wrap h-row">
            <div>
                <?php pub_h2('parents-title', 'For parents', 'What the portal gives your child', $c['parents']['lead']); ?>
                <div class="h-prose">
                    <p><?= pub_t($c['parents']['text']) ?></p>
                    <p><?= pub_t($c['parents']['close']) ?></p>
                </div>
            </div>
            <div class="h-card">
                <h3>What parents often ask about</h3>
                <ul class="h-checks">
                    <?php foreach ($c['parents']['points'] as $pt): ?>
                        <li><?= pub_icon('check') ?><span><?= pub_t($pt) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </section>

    <?php if ($hasContact || PublicSite::has('contact')): ?>
        <!-- ================= contact ================= -->
        <section id="contact" class="h-sec" aria-labelledby="contact-title">
            <div class="h-wrap">
                <?php pub_h2('contact-title', 'Contact', 'Talk to us', $about['text'], true); ?>
                <?php if ($hasContact): ?>
                    <ul class="h-contact">
                        <?php if ($telHref): ?>
                            <li><a href="<?= e($telHref) ?>"><span class="h-feat-ic"><?= pub_icon('call') ?></span><span><strong>Call</strong><?= e($phone) ?></span></a></li>
                        <?php endif; ?>
                        <?php if ($waHref): ?>
                            <li><a href="<?= e($waHref) ?>" rel="noopener" target="_blank" class="wa"><span class="h-feat-ic"><?= pub_icon('whatsapp') ?></span><span><strong>WhatsApp</strong>Send us a message<span class="h-sr"> (opens WhatsApp)</span></span></a></li>
                        <?php endif; ?>
                        <?php if ($mailHref): ?>
                            <li><a href="<?= e($mailHref) ?>"><span class="h-feat-ic"><?= pub_icon('mail') ?></span><span><strong>Email</strong><?= e($email) ?></span></a></li>
                        <?php endif; ?>
                    </ul>
                <?php endif; ?>
                <?php pub_more('contact', 'Send us a message', '', true); ?>
            </div>
        </section>
    <?php endif; ?>
<?php
pub_cta();
pub_close();
