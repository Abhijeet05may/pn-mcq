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
$signupOpen      = $x['signupOpen'];
$guestName   = (string)($_SESSION['student']['name'] ?? '');
$practiceUrl = $x['practiceUrl'];
$mockUrl     = $x['mockUrl'];
$googleOn    = !$studentKnown && Google::enabled();
[$startUrl, $startLabel] = PublicSite::start(true);

// The ways to start, for the choice in the hero. Each opens its own page.
$choices = [];
if (!$studentKnown) {
    if ($loginMode !== Student::LOGIN_REQUIRED) {
        $choices[] = [url('student/info.php'), 'Continue as a guest', 'No account. Your name and email, then choose a test.'];
    }
    if ($loginMode !== Student::LOGIN_OFF) {
        $choices[] = [url('student/login.php?as=student'), 'Sign in as a student', 'With the roll number and password from the institute.'];
        // Accounts made by students themselves: while sign-up is open, or once any exist.
        if ($x['selfAccounts']) {
            $choices[] = [url('student/login.php?as=account'), 'Sign in to my account', 'With the email and password you signed up with, or an email code.'];
        }
        if ($signupOpen) {
            $choices[] = [url('student/signup.php'), 'Create a new account', 'Free. Keep every test, result and your mistake notebook.'];
        }
    }
}

// Plans, for the pricing band: only where people can make their own account.
$plans = $x['plans'];
$freeLines = $plans ? Plans::freeFeatures() : [];
$joinUrl  = url($signupOpen ? 'student/signup.php' : 'student/login.php?as=account');
$plansUrl = url('student/plans.php');
$group = $c['group'];
// The sample breakdown names real chapters; its percentages are labelled a sample.
$sampleChapters = array_slice(array_column($x['chapterRows'], 'name'), 0, 5);
$updatedLabel = date('j F Y', strtotime($c['updated']));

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
        PublicSite::faqNode($home . '#faq', $c['faq']),
    ],
]);
?>
    <!-- ================= hero ================= -->
    <section class="h-hero" aria-labelledby="hero-title">
        <div class="h-wrap h-hero-in">
            <?php if ($c['badge'] !== ''): ?>
                <p class="h-badge"><b>New</b> <?= $t($c['badge']) ?></p>
            <?php else: ?>
                <p class="h-kicker"><?= $t($c['hero']['kicker']) ?></p>
            <?php endif; ?>
            <h1 id="hero-title" class="h-title"><?= $t($c['hero']['title']) ?></h1>
            <p class="h-hero-lead"><?= $t($c['hero']['text']) ?></p>
            <ul class="h-points">
                <?php foreach ($c['hero']['points'] as $pt): ?>
                    <li><?= $icon('check') ?><?= $t($pt) ?></li>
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
                                <?= $icon('arrow') ?>
                            </a>
                        <?php endforeach; ?>
                    </nav>
                    <?php if ($googleOn): ?>
                        <div class="h-or-row"><span class="h-or">or</span><?= google_button('h-btn ghost h-google') ?></div>
                    <?php endif; ?>
                <?php else: ?>
                    <h2 class="h-start-title">Welcome back<?= $guestName !== '' ? ', ' . e($guestName) : '' ?></h2>
                    <div class="h-start-actions">
                        <a class="h-btn solid lg" href="<?= e($studentSignedIn ? url('student/home.php') : url('student/select.php')) ?>"><?= $studentSignedIn ? 'Open my dashboard' : 'Choose a test' ?><?= $icon('arrow') ?></a>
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
                            <?php foreach ($c['exams']['items'] as $ex): ?><span><?= e($ex['name']) ?></span><?php endforeach; ?>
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
                <p class="h-shot-note"><?= $t($c['showcase']) ?></p>
            </div>
        </div>

        <?php if ($questionCount > 0): ?>
            <div class="h-wrap h-strip">
                <p><?= $t($c['strip']) ?></p>
                <div class="h-strip-exams">
                    <?php foreach ($c['exams']['items'] as $ex): ?>
                        <a href="#exam-<?= e($ex['id']) ?>"><?= e($ex['name']) ?></a>
                    <?php endforeach; ?>
                </div>
                <dl class="h-stats">
                    <div><dt>Physics questions</dt><dd><?= e(number_format($questionCount)) ?></dd></div>
                    <div><dt>Chapters to practise</dt><dd><?= $chapterCount ?></dd></div>
                    <?php if ($mockCount > 0): ?>
                        <div><dt>Mock papers</dt><dd><?= $mockCount ?></dd></div>
                    <?php endif; ?>
                    <div><dt>Exam patterns</dt><dd>4</dd></div>
                </dl>
            </div>
        <?php endif; ?>
    </section>

    <!-- ================= in short ================= -->
    <section class="h-sec h-sec-tight" aria-labelledby="summary-title">
        <div class="h-wrap">
            <div class="h-summary">
                <h2 id="summary-title"><?= $t($c['summary']['title']) ?></h2>
                <p><?= $t($c['summary']['text']) ?></p>
                <p class="h-meta"><?= $icon('calendar') ?>Last updated <time datetime="<?= e($c['updated']) ?>"><?= e($updatedLabel) ?></time></p>
            </div>
        </div>
    </section>

    <!-- ================= exams ================= -->
    <section id="exams" class="h-sec" aria-labelledby="exams-title">
        <div class="h-wrap">
            <div class="h-head">
                <p class="h-k">The four exams</p>
                <h2 id="exams-title"><?= $t($c['exams']['title']) ?></h2>
                <p class="h-lead"><?= $t($c['exams']['lead']) ?></p>
            </div>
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
                            <p class="h-exam-tag"><?= $t($ex['tag']) ?></p>
                            <h3><?= e($ex['name']) ?></h3>
                            <p class="h-xsum"><?= $t($ex['summary']) ?></p>
                            <dl class="h-chips">
                                <?php foreach ($ex['chips'] as [$value, $label]): ?>
                                    <div><dt><?= $t($label) ?></dt><dd><?= $t($value) ?></dd></div>
                                <?php endforeach; ?>
                            </dl>
                        </div>
                        <div class="h-xpane-r h-prose">
                            <?php foreach ($ex['blocks'] as $b) $renderBlock($b); ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
            <div class="h-prose h-after-grid">
                <?php foreach ($c['exams']['intro'] as $b) $renderBlock($b); ?>
                <?php foreach ($c['exams']['after'] as $b) $renderBlock($b); ?>
            </div>
        </div>
    </section>

    <!-- ================= how it works ================= -->
    <section id="how-it-works" class="h-sec" aria-labelledby="how-title">
        <div class="h-wrap">
            <div class="h-head h-center">
                <p class="h-k">How it works</p>
                <h2 id="how-title"><?= $t($c['steps']['title']) ?></h2>
                <p class="h-lead"><?= $t($c['steps']['lead']) ?></p>
            </div>
            <ol class="h-steps">
                <?php foreach ($c['steps']['items'] as $i => [$title, $text]): ?>
                    <li>
                        <span class="h-step-n" aria-hidden="true">0<?= $i + 1 ?></span>
                        <h3><?= $t($title) ?></h3>
                        <p><?= $t($text) ?></p>
                    </li>
                <?php endforeach; ?>
            </ol>
            <p class="h-center h-dim h-small"><?= $t($c['steps']['note']) ?></p>
        </div>
    </section>

    <!-- ================= test screen, results, chapters ================= -->
    <?php foreach ($c['sections'] as $id => $s): ?>
        <section id="<?= e($id) ?>" class="h-sec" aria-labelledby="<?= e($id) ?>-title">
            <div class="h-wrap">
                <?php if ($id === 'results'): ?>
                    <div class="h-row">
                        <div>
                            <div class="h-head">
                                <p class="h-k">After every paper</p>
                                <h2 id="<?= e($id) ?>-title"><?= $t($s['title']) ?></h2>
                                <p class="h-lead"><?= $t($s['lead']) ?></p>
                            </div>
                            <div class="h-prose"><?php foreach ($s['blocks'] as $b) $renderBlock($b); ?></div>
                        </div>
                        <?php if ($sampleChapters): ?>
                            <div class="h-vis" aria-hidden="true"><div>
                                <p class="h-vis-k">Sample breakdown</p>
                                <?php foreach ($sampleChapters as $k => $name): $pct = [42, 58, 76, 81, 88][$k]; ?>
                                    <div class="h-hbar"><span><?= e($name) ?></span><i class="t<?= $k ?>" style="--w: <?= $pct ?>%"></i><b><?= $pct ?>%</b></div>
                                <?php endforeach; ?>
                            </div></div>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="h-head<?= $id === 'test-screen' ? ' h-center' : '' ?>">
                        <p class="h-k"><?= $id === 'chapters' ? 'Chapter practice' : 'The exam screen' ?></p>
                        <h2 id="<?= e($id) ?>-title"><?= $t($s['title']) ?></h2>
                        <p class="h-lead"><?= $t($s['lead']) ?></p>
                    </div>
                    <div class="h-prose h-prose-wide">
                        <?php foreach ($s['blocks'] as $b) $renderBlock($b); ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($id === 'results' && $group): ?>
            <!-- ================= group tests ================= -->
            <section id="group-tests" class="h-sec" aria-labelledby="group-title">
                <div class="h-wrap h-row rev">
                    <div>
                        <div class="h-head">
                            <p class="h-k"><?= $t($group['kicker']) ?></p>
                            <h2 id="group-title"><?= $t($group['title']) ?></h2>
                            <p class="h-lead"><?= $t($group['lead']) ?></p>
                        </div>
                        <ul class="h-checks">
                            <?php foreach ($group['points'] as $pt): ?>
                                <li><?= $icon('check') ?><span><?= $t($pt) ?></span></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <div class="h-vis" aria-hidden="true"><div>
                        <p class="h-vis-k"><?= $t($group['sample']) ?></p>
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
    <?php endforeach; ?>

    <!-- ================= why ================= -->
    <section id="features" class="h-sec" aria-labelledby="features-title">
        <div class="h-wrap">
            <div class="h-head h-center">
                <p class="h-k">Built for the exam hall</p>
                <h2 id="features-title"><?= $t($c['features']['title']) ?></h2>
                <p class="h-lead"><?= $t($c['features']['lead']) ?></p>
            </div>
            <ul class="h-features">
                <?php foreach ($c['features']['items'] as [$ic, $title, $text]): ?>
                    <li>
                        <span class="h-feat-ic"><?= $icon($ic) ?></span>
                        <h3><?= $t($title) ?></h3>
                        <p><?= $t($text) ?></p>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <?php if ($plans): ?>
        <!-- ================= pricing ================= -->
        <section id="pricing" class="h-sec" aria-labelledby="pricing-title">
            <div class="h-wrap">
                <div class="h-head h-center">
                    <p class="h-k"><?= $t($c['pricing']['kicker']) ?></p>
                    <h2 id="pricing-title"><?= $t($c['pricing']['title']) ?></h2>
                    <p class="h-lead"><?= $t($c['pricing']['lead']) ?></p>
                </div>
                <div class="h-plans">
                    <div class="h-plan">
                        <h3><?= $t($c['pricing']['free']) ?></h3>
                        <p class="h-price"><?= e(Plans::money(0)) ?></p>
                        <p class="h-plan-sub"><?= $t($c['pricing']['free_sub']) ?></p>
                        <ul class="h-checks"><?php foreach ($freeLines as $line): ?><li><?= $icon('check') ?><span><?= e($line) ?></span></li><?php endforeach; ?></ul>
                        <a class="h-btn ghost h-block" href="<?= e($joinUrl) ?>"><?= $signupOpen ? 'Create a free account' : 'Sign in to my account' ?></a>
                    </div>
                    <?php foreach ($plans as $i => $p): ?>
                        <div class="h-plan<?= $i === 0 ? ' hot' : '' ?>">
                            <h3><?= e($p['name']) ?></h3>
                            <p class="h-price"><?= e(Plans::money(Plans::price($p))) ?> <small>/ <?= (int)$p['days'] ?> days</small>
                                <?php if (Plans::onSale($p)): ?><s><?= e(Plans::money((int)$p['price_paise'])) ?></s><?php endif; ?></p>
                            <?php if (trim((string)$p['description']) !== ''): ?><p class="h-plan-sub"><?= e((string)$p['description']) ?></p><?php endif; ?>
                            <ul class="h-checks"><?php foreach (Plans::features((int)$p['id']) as $line): ?><li><?= $icon('check') ?><span><?= e($line) ?></span></li><?php endforeach; ?></ul>
                            <a class="h-btn <?= $i === 0 ? 'solid' : 'ghost' ?> h-block" href="<?= e($plansUrl) ?>">Choose <?= e($p['name']) ?></a>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="h-center h-dim h-small"><?= $t($c['pricing']['note']) ?></p>
            </div>
        </section>
    <?php endif; ?>

    <!-- ================= study guide and FAQ ================= -->
    <section class="h-sec" aria-label="Study guide and questions">
        <div class="h-wrap h-gf">
            <div id="guide">
                <div class="h-head">
                    <p class="h-k">Study guide</p>
                    <h2 id="guide-title"><?= $t($c['guide']['title']) ?></h2>
                    <p class="h-lead"><?= $t($c['guide']['lead']) ?></p>
                </div>
                <div class="h-accordion h-prose">
                    <?php foreach ($c['guide']['items'] as $i => [$title, $blocks]): ?>
                        <details class="h-acc"<?= $i === 0 ? ' open' : '' ?>>
                            <summary><span class="h-acc-n"><?= $i + 1 ?></span><h3><?= $t($title) ?></h3></summary>
                            <div class="h-acc-body">
                                <?php foreach ($blocks as $b) $renderBlock($b); ?>
                            </div>
                        </details>
                    <?php endforeach; ?>
                </div>
            </div>
            <div id="faq">
                <div class="h-head">
                    <p class="h-k">Questions</p>
                    <h2 id="faq-title">Frequently asked questions</h2>
                    <p class="h-lead">Short answers to what students and parents ask most. Tap a question to open it.</p>
                </div>
                <div class="h-accordion h-prose">
                    <?php foreach ($c['faq'] as [$q, $a]): ?>
                        <details class="h-acc">
                            <summary><h3><?= $t($q) ?></h3></summary>
                            <div class="h-acc-body"><p><?= $t($a) ?></p></div>
                        </details>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- ================= parents ================= -->
    <section id="parents" class="h-sec" aria-labelledby="parents-title">
        <div class="h-wrap h-row">
            <div>
                <div class="h-head">
                    <p class="h-k">For parents</p>
                    <h2 id="parents-title">For parents</h2>
                    <p class="h-lead"><?= $t($c['parents']['lead']) ?></p>
                </div>
                <div class="h-prose">
                    <p><?= $t($c['parents']['text']) ?></p>
                    <p><?= $t($c['parents']['close']) ?></p>
                </div>
            </div>
            <div class="h-card">
                <h3>What parents often ask about</h3>
                <ul class="h-checks">
                    <?php foreach ($c['parents']['points'] as $pt): ?>
                        <li><?= $icon('check') ?><span><?= $t($pt) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </section>

    <!-- ================= about and contact ================= -->
    <section id="<?= $hasContact ? 'contact' : 'about' ?>" class="h-sec" aria-labelledby="about-title">
        <div class="h-wrap">
            <div class="h-head">
                <p class="h-k"><?= $hasContact ? 'Contact' : 'About us' ?></p>
                <h2 id="about-title"><?= $hasContact ? 'Talk to us' : $t($about['title']) ?></h2>
                <p class="h-lead"><?= $t($about['text']) ?></p>
            </div>

            <?php if ($hasContact): ?>
                <ul class="h-contact">
                    <?php if ($telHref): ?>
                        <li><a href="<?= e($telHref) ?>"><span class="h-feat-ic"><?= $icon('call') ?></span><span><strong>Call</strong><?= e($phone) ?></span></a></li>
                    <?php endif; ?>
                    <?php if ($waHref): ?>
                        <li><a href="<?= e($waHref) ?>" rel="noopener" target="_blank" class="wa"><span class="h-feat-ic"><?= $icon('whatsapp') ?></span><span><strong>WhatsApp</strong>Send us a message<span class="h-sr"> (opens WhatsApp)</span></span></a></li>
                    <?php endif; ?>
                    <?php if ($mailHref): ?>
                        <li><a href="<?= e($mailHref) ?>"><span class="h-feat-ic"><?= $icon('mail') ?></span><span><strong>Email</strong><?= e($email) ?></span></a></li>
                    <?php endif; ?>
                    <?php if (!empty($addr['street']) || $about['map_url'] !== ''): ?>
                        <li>
                            <?php $place = implode(', ', array_filter([$addr['street'] ?? '', $addr['locality'] ?? '', $addr['postcode'] ?? ''])); ?>
                            <?php if ($about['map_url'] !== ''): ?>
                                <a href="<?= e($about['map_url']) ?>" rel="noopener" target="_blank"><span class="h-feat-ic"><?= $icon('map') ?></span><span><strong>Visit</strong><?= e($place !== '' ? $place : 'Open the map') ?></span></a>
                            <?php else: ?>
                                <div><span class="h-feat-ic"><?= $icon('map') ?></span><span><strong>Visit</strong><?= e($place) ?></span></div>
                            <?php endif; ?>
                        </li>
                    <?php endif; ?>
                </ul>
                <?php if ($about['hours'] !== ''): ?>
                    <p class="h-center h-dim"><?= $icon('clock') ?> <?= e($about['hours']) ?></p>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($about['founded'] !== '' || $about['teachers'] || $about['courses'] || $about['social']): ?>
                <div class="h-prose h-about-more">
                    <?php if ($about['founded'] !== ''): ?>
                        <p>Teaching since <?= e($about['founded']) ?>.</p>
                    <?php endif; ?>
                    <?php if ($about['teachers']): ?>
                        <h3>Teachers</h3>
                        <ul>
                            <?php foreach ($about['teachers'] as $tch): ?>
                                <li><strong><?= e($tch['name'] ?? '') ?></strong><?= !empty($tch['about']) ? ' — ' . e($tch['about']) : '' ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($about['courses']): ?>
                        <h3>Courses</h3>
                        <ul>
                            <?php foreach ($about['courses'] as $course): ?>
                                <li><?= e($course) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($about['social']): ?>
                        <p class="h-links">
                            <?php foreach ($about['social'] as $label => $href): ?>
                                <a href="<?= e($href) ?>" rel="noopener me" target="_blank"><?= e($label) ?></a>
                            <?php endforeach; ?>
                        </p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

<?php
pub_cta();
pub_close();
