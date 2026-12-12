<?php
/**
 * The demo's dashboard (lib/StudentDemo.php): the way to the demo test, the
 * parts of the student side an account opens, and a sample of the score
 * chart, labelled as a sample. Nothing here is anyone's.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/demo_shell.php';

if (!StudentDemo::offered()) {
    redirect('index.php');
}

$chapter = StudentDemo::chapter();
$count   = count(StudentDemo::ids());
$minutes = StudentDemo::minutes();
$paper   = StudentDemo::paper();
$result  = StudentDemo::result();
$join    = StudentDemo::joinLink();
$fmt = static fn(float $n): string => rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');

// The sample chart: made-up scores out of 100, said so beside it.
$sample = [['Test 1', 32], ['Test 2', 41], ['Test 3', 38], ['Test 4', 55], ['Test 5', 61], ['Test 6', 70]];

demo_shell_start('Demo', 'home');
?>
<main class="s-main">
    <div class="s-head">
        <h1>See what a student gets</h1>
        <p>Look round as a student would. The demo test is real and marked on the server; the figures on this page are a sample.</p>
    </div>

    <section class="s-card dm-hero">
        <div class="dm-hero-text">
            <div class="s-label">Demo test</div>
            <h2><?= $count ?> questions<?= $chapter ? ' from ' . e((string)$chapter['name']) : '' ?>, <?= $minutes ?> minutes</h2>
            <p class="s-muted">The real test screen: the question palette, Save &amp; Next, Mark for Review, and a clock. Marked the exam's way when you hand it in, with the answer and solution for each question.</p>
            <div class="dm-actions">
                <a class="s-btn" href="<?= e(url('demo/test.php')) ?>"><?= $paper ? 'Go back to your demo test' : 'Take the demo test' ?></a>
                <?php if ($result): ?><a class="s-btn quiet" href="<?= e(url('demo/result.php')) ?>">See your result</a><?php endif; ?>
            </div>
        </div>
        <?php if ($result): ?>
            <div class="dm-hero-score" aria-label="Your demo result">
                <b><?= e($fmt((float)$result['total'])) ?></b><span>of <?= e($fmt((float)$result['max'])) ?></span>
                <small><?= (int)$result['counts'][Scorer::CORRECT] ?> right · <?= (int)$result['counts'][Scorer::WRONG] ?> wrong</small>
            </div>
        <?php endif; ?>
    </section>

    <div class="s-cols">
        <div class="s-grid">
            <?php $locked = StudentDemo::locked(); if ($locked): ?>
                <section class="s-card">
                    <h2>With a free account</h2>
                    <p class="s-muted" style="margin-bottom: 12px;">Open one to see what it gives. They need an account because they keep your own work.</p>
                    <div class="dm-tiles">
                        <?php foreach ($locked as $key => $l): ?>
                            <a class="dm-tile" href="<?= e(url('demo/locked.php?f=' . rawurlencode($key))) ?>">
                                <span class="dm-tile-ic"><?= student_icon($key) ?></span>
                                <span class="dm-tile-tx"><b><?= e($l['title']) ?></b><span><?= e($l['text']) ?></span></span>
                                <?= demo_lock_icon() ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>
        </div>
        <div class="s-side">
            <section class="s-card">
                <h2>Your scores over time</h2>
                <p class="s-small" style="margin: 0 0 12px;">A sample: these are not anyone's scores. With an account this shows your own tests.</p>
                <div class="dm-bars" role="img" aria-label="Sample scores rising from 32 to 70 out of 100 over six tests">
                    <?php foreach ($sample as [$label, $score]): ?>
                        <div class="dm-bar"><span class="dm-bar-n"><?= $score ?></span><i style="height: <?= $score ?>%"></i><span class="dm-bar-l"><?= e($label) ?></span></div>
                    <?php endforeach; ?>
                </div>
            </section>
            <?php if ($join): ?>
                <section class="s-card">
                    <h2>Ready for your own?</h2>
                    <p class="s-muted" style="margin-bottom: 12px;">An account keeps every test, result and mistake, and opens the parts listed here.</p>
                    <a class="s-btn block" href="<?= e($join[1]) ?>"><?= e($join[0]) ?></a>
                </section>
            <?php endif; ?>
        </div>
    </div>
</main>
<?php demo_shell_end();
