<?php
/**
 * A teacher user's home (lib/Tutor.php, Phase 9): their access to the paper
 * builder and what is left this month, their latest papers, the way to each
 * part, and how the top of their paper will look. What it shows comes from
 * Tutor::paperAccess() and their own papers only; it promises nothing that
 * is not switched on. Styles: assets/css/tutor.css.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$access = Tutor::paperAccess($tutor);
$papers = PrintPaper::listFor(Tutor::who($tutor), 200);
$recent = array_slice($papers, 0, 5);
$links = tutor_links($tutor);
$onSale = TutorShop::ready() && TutorShop::products(true);
$until = $access['until'] ? date('j M Y', (int)strtotime((string)$access['until'])) : null;
$perMonth = max(1, (int)$access['per_month']);
$usedPct = min(100, (int)round(100 * (int)$access['used'] / $perMonth));
$logo = !empty($tutor['logo_path']) ? image_url((string)$tutor['logo_path']) : null;
$trialUntil = TutorShop::ready() ? TutorShop::trialUntil((int)$tutor['id']) : null;
$first = trim(explode(' ', (string)$tutor['name'])[0]) ?: (string)$tutor['name'];
// A few days before access ends, and once it has (1.77.0).
$renew = Tutor::renewState($tutor);
$printOpen = Tutor::printBlock($tutor) === null;
// A purchase just made: shown once, with the way to the first paper (1.78.0).
$newPlan = Tutor::newPlan($tutor);
// The first steps of a new teacher (1.78.0); gone once all are done.
$steps = Tutor::firstSteps($tutor);
$stepsLeft = count(array_filter($steps, static fn($s) => !$s['done']));
$stepText = [
    'access'   => ['Open the paper builder', $onSale ? 'Buy access to start making papers.' : 'The institute opens it for you.', 'tutor/products.php', $onSale ? 'See access' : ''],
    'profile'  => ['Put your institute on your papers', 'Your institute\'s name, and a logo if you like, print at the top of every paper.', 'tutor/design.php', 'Add it'],
    // A button only where the step can be taken now.
    'paper'    => ['Make your first paper', 'A quick paper takes a minute: tick chapters, choose how many questions.', 'tutor/papers.php#quick', $access['can_start'] ? 'Quick paper' : ''],
    'download' => $access['free'] && !$printOpen
        ? ['Download it as a PDF', 'On the free plan papers are seen here only; downloading and printing come with a plan.', 'tutor/products.php', $onSale ? 'Buy a plan' : '']
        : ['Download it as a PDF', 'Open a paper and press Download PDF; print it or send it on WhatsApp.', 'tutor/papers.php', $papers && $printOpen ? 'My papers' : ''],
];

tutor_open('Home', $tutor, 'index');
?>
<section class="th-hero">
    <div>
        <p class="th-hi"><?= $papers ? 'Welcome back' : 'Welcome' ?></p>
        <h1><?= e($first) ?></h1>
        <div class="th-chips">
            <?php if ($tutor['institute_name']): ?><span class="th-chip"><?= tutor_icon('profile') ?><?= e((string)$tutor['institute_name']) ?></span><?php endif; ?>
            <span class="th-chip"><?= tutor_icon($access['open'] ? 'key' : 'lock') ?><?= $access['open'] ? 'Paper builder open until ' . e((string)$until) : ($access['free'] ? 'Free plan · ' . (int)$access['per_month'] . ' paper' . ((int)$access['per_month'] === 1 ? '' : 's') . ' a month' : ($until ? 'Access ended ' . e((string)$until) : 'No access yet')) ?></span>
            <?php if ($trialUntil): ?><span class="th-chip"><?= tutor_icon('products') ?>Free trial until <?= e(date('j M Y', (int)strtotime($trialUntil))) ?></span><?php endif; ?>
        </div>
    </div>
    <?php if ($access['can_start']): ?>
        <a class="s-btn" href="<?= e(url('tutor/papers.php')) ?>#quick"><?= tutor_icon('plus') ?> New paper</a>
    <?php elseif ($onSale): ?>
        <a class="s-btn" href="<?= e(url('tutor/products.php')) ?>"><?= tutor_icon('products') ?> Buy access</a>
    <?php endif; ?>
</section>

<?php if ($renew): $rWhen = date('j M Y', (int)strtotime($renew['until'])); $rWhat = $renew['trial'] ? 'Your free trial' : 'Your access'; ?>
    <div class="tp-renew-band <?= $renew['stage'] === 'ended' ? 'ended' : 'soon' ?>" role="<?= $renew['stage'] === 'ended' ? 'alert' : 'status' ?>">
        <span class="th-ico"><?= tutor_icon($renew['stage'] === 'ended' ? 'lock' : 'key') ?></span>
        <div>
            <?php if ($renew['stage'] === 'soon'): ?>
                <b><?= e($rWhat) ?> ends <?= $renew['days'] === 0 ? 'today' : ($renew['days'] === 1 ? 'tomorrow' : 'in ' . $renew['days'] . ' days') ?>, on <?= e($rWhen) ?>.</b>
                <span>After that you cannot start a paper or print the ones you made. <?= $onSale ? 'Buy access now and the new days follow straight on.' : 'Ask the institute to open it again.' ?></span>
            <?php else: ?>
                <b><?= e($rWhat) ?> ended on <?= e($rWhen) ?>.</b>
                <span>Your papers are all kept. <?= $onSale ? 'Buy access to start papers and print them again.' : 'Ask the institute to open it again.' ?></span>
            <?php endif; ?>
        </div>
        <?php if ($onSale): ?><a class="s-btn sm" href="<?= e(url('tutor/products.php')) ?>"><?= $renew['stage'] === 'ended' ? 'Buy access' : 'Renew' ?></a><?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($newPlan): $npLater = (string)$newPlan['starts_on'] > date('Y-m-d'); ?>
    <section class="tw-plan" role="status">
        <span class="th-ico"><?= tutor_icon('check') ?></span>
        <div class="tw-plan-text">
            <b><?= e((string)$newPlan['name']) ?> <?= $npLater ? 'starts on ' . e(date('j M Y', (int)strtotime((string)$newPlan['starts_on']))) . ', when your current access ends' : 'is on' ?>.</b>
            <span>Until <?= e(date('j M Y', (int)strtotime((string)$newPlan['ends_on']))) ?> · <?= (int)$newPlan['papers_month'] ?> papers a month · up to <?= (int)$newPlan['paper_questions'] ?> questions a paper. A receipt is in your email.</span>
        </div>
        <div class="tw-plan-go">
            <?php if ($access['can_start']): ?><a class="s-btn sm" href="<?= e(url('tutor/papers.php')) ?>#quick"><?= tutor_icon('bolt') ?> Make a quick paper</a><?php endif; ?>
            <?php if ($papers && $printOpen): ?><a class="s-btn quiet sm" href="<?= e(url('tutor/papers.php')) ?>"><?= tutor_icon('download') ?> Download your papers</a><?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($stepsLeft > 0): $stepsDone = count($steps) - $stepsLeft; ?>
    <section class="s-card tw-steps" id="first-steps" aria-label="Getting started">
        <div class="tw-steps-head">
            <div><div class="s-label" style="margin: 0;">Getting started</div><p class="th-note" style="margin: 2px 0 0;"><?= $stepsDone ?> of <?= count($steps) ?> done: a few minutes to your first PDF.</p></div>
            <button type="button" class="s-btn quiet sm" data-hide-steps hidden>Hide</button>
        </div>
        <div class="tw-steps-bar" aria-hidden="true"><i style="width: <?= (int)round(100 * $stepsDone / count($steps)) ?>%"></i></div>
        <ol class="tw-steps-list">
            <?php $nextShown = false; foreach ($steps as $i => $s): [$label, $help, $href, $btn] = $stepText[$s['key']];
                $isNext = !$s['done'] && !$nextShown; $nextShown = $nextShown || $isNext; ?>
                <li class="<?= $s['done'] ? 'done' : ($isNext ? 'next' : '') ?>">
                    <span class="tw-step-n" aria-hidden="true"><?= $s['done'] ? tutor_icon('check') : $i + 1 ?></span>
                    <div><b><?= e($label) ?></b><?= $s['done'] ? ' <span class="tw-step-ok">Done</span>' : '<span>' . e($help) . '</span>' ?></div>
                    <?php if (!$s['done'] && $btn !== ''): ?><a class="s-btn <?= $isNext ? '' : 'quiet ' ?>sm" href="<?= e(url($href)) ?>"><?= e($btn) ?></a><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
    </section>
    <script>
        (function () {
            // "Hide" keeps it away on this device until something changes how many steps are left.
            var box = document.getElementById('first-steps'), key = 'pn-tutor-steps', left = '<?= $stepsLeft ?>';
            try { if (localStorage.getItem(key) === left) { box.hidden = true; return; } } catch (e) {}
            var b = box.querySelector('[data-hide-steps]');
            b.hidden = false;
            b.addEventListener('click', function () { try { localStorage.setItem(key, left); } catch (e) {} box.hidden = true; });
        })();
    </script>
<?php endif; ?>

<div class="th-stats">
    <div class="th-stat<?= $access['edit'] ? '' : ' off' ?>">
        <b><?= (int)$access['used'] ?> / <?= (int)$access['per_month'] ?></b><span>Papers this month</span>
        <div class="th-bar<?= $usedPct >= 100 ? ' full' : '' ?>" aria-hidden="true"><i style="width: <?= $usedPct ?>%"></i></div>
    </div>
    <div class="th-stat<?= $access['open'] ? '' : ' off' ?>"><b><?= $access['open'] ? e(date('j M', (int)strtotime((string)$access['until']))) : '–' ?></b><span><?= $access['open'] ? 'Access until' : 'No access now' ?></span></div>
    <div class="th-stat"><b><?= (int)$access['max_questions'] ?></b><span>Questions a paper</span></div>
    <div class="th-stat"><b><?= count($papers) ?></b><span>Papers made</span></div>
</div>

<div class="th-grid">
    <div class="th-col">
        <?php if (!$access['open'] || $access['why'] !== ''): ?>
            <section class="s-card">
                <div class="s-label">Your access</div>
                <p class="th-note" style="margin-top: 6px;"><?= e($access['why'] !== '' ? $access['why'] : 'You are on the free plan: ' . (int)$access['per_month'] . ' paper' . ((int)$access['per_month'] === 1 ? '' : 's') . ' a month, seen here with your details across it. A plan gives more papers and clean PDFs to download and print.') ?></p>
                <?php if ($onSale): ?><a class="s-btn" href="<?= e(url('tutor/products.php')) ?>" style="margin-top: 12px;">See what you can buy</a><?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="s-card">
            <div class="th-card-head"><div class="s-label">Latest papers</div><?php if ($papers): ?><a href="<?= e(url('tutor/papers.php')) ?>">All papers</a><?php endif; ?></div>
            <?php if (!$recent): ?>
                <p class="th-empty">No papers yet. Build a test paper or a DPP from our question bank, with your institute's name and logo at the top, then print it or save it as PDF with an answer key.</p>
            <?php else: ?>
                <ul class="th-papers">
                    <?php foreach ($recent as $p): ?>
                        <li>
                            <span class="th-ico"><?= tutor_icon('papers') ?></span>
                            <div class="th-pmain">
                                <a href="<?= e(url('tutor/paper.php?id=' . (int)$p['id'])) ?>"><?= e((string)$p['title']) ?></a>
                                <span><?= e(PrintPaper::KINDS[$p['kind']] ?? '') ?> · <?= (int)$p['items'] ?> question<?= (int)$p['items'] === 1 ? '' : 's' ?> · <?= e(date('j M Y', (int)strtotime((string)$p['updated_at']))) ?></span>
                            </div>
                            <?php if ((int)$p['items'] > 0 && $printOpen): ?><a class="s-btn quiet sm" href="<?= e(url('tutor/paper_out.php?id=' . (int)$p['id'] . '&download=1')) ?>" target="_blank" rel="noopener">Download</a><?php elseif ((int)$p['items'] > 0 && $access['free']): ?><a class="s-btn quiet sm" href="<?= e(url('tutor/paper_view.php?id=' . (int)$p['id'])) ?>">View</a><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section aria-label="Go to">
            <div class="th-tools">
                <a class="th-tool<?= $access['can_start'] ? '' : ' locked' ?>" href="<?= e(url('tutor/papers.php')) ?><?= $access['can_start'] ? '#start' : '' ?>"><span class="th-ico"><?= tutor_icon('plus') ?></span><span><b>New paper</b><small><?= $access['can_start'] ? 'Test or DPP' : 'Needs access' ?></small></span></a>
                <a class="th-tool" href="<?= e(url('tutor/papers.php')) ?>"><span class="th-ico"><?= tutor_icon('print') ?></span><span><b>My papers</b><small>Open, print, answer key</small></span></a>
                <?php if (isset($links['notes'])): ?><a class="th-tool" href="<?= e(url('tutor/notes.php')) ?>"><span class="th-ico"><?= tutor_icon('notes') ?></span><span><b>Notes</b><small>In your product</small></span></a><?php endif; ?>
                <?php if (isset($links['products'])): ?><a class="th-tool" href="<?= e(url('tutor/products.php')) ?>"><span class="th-ico"><?= tutor_icon('products') ?></span><span><b>Buy access</b><small>Products and purchases</small></span></a><?php endif; ?>
                <a class="th-tool" href="<?= e(url('tutor/design.php')) ?>"><span class="th-ico"><?= tutor_icon('design') ?></span><span><b>Paper design</b><small>Name, logo and layout</small></span></a>
            </div>
        </section>
    </div>

    <aside class="th-col" aria-label="On your papers">
        <section class="s-card">
            <div class="th-card-head"><div class="s-label">On your papers</div><a href="<?= e(url('tutor/design.php')) ?>">Change</a></div>
            <?= tutor_paper_preview($tutor) ?>
            <ul class="t-list th-brand-facts">
                <li><span>Institute</span><b><?= $tutor['institute_name'] ? e((string)$tutor['institute_name']) : '<span class="s-muted">not given</span>' ?></b></li>
                <li><span>Logo</span><b><?= $logo ? 'added' : '<span class="s-muted">none</span>' ?></b></li>
            </ul>
            <?php if (!$logo || !$tutor['institute_name']): ?><p class="th-note">Add <?= !$tutor['institute_name'] ? 'your institute\'s name' : '' ?><?= !$tutor['institute_name'] && !$logo ? ' and ' : '' ?><?= !$logo ? 'a logo' : '' ?> under <a href="<?= e(url('tutor/design.php')) ?>">Paper design</a> to print it at the top of every paper.</p><?php endif; ?>
        </section>
    </aside>
</div>
<?php tutor_close(); ?>
