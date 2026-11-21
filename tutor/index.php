<?php
/**
 * A teacher user's home (lib/Tutor.php, Phase 9). What they can do comes in
 * steps: papers from the bank with the paper builder, then products to buy.
 * Until those are switched on here it says so plainly, and promises nothing.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$access = Tutor::paperAccess($tutor);
tutor_open('Home', $tutor, 'index');
?>
<h1 style="margin: 0;">Welcome, <?= e((string)$tutor['name']) ?></h1>
<section class="s-card">
    <div class="s-label">Your papers</div>
    <p>Build test papers and DPPs from our question bank, with your own institute's name and logo at the top, and print them or save them as PDF with an answer key.</p>
    <?php if ($access['open']): ?>
        <p class="s-small" style="margin-bottom: 10px;">Open until <?= e(date('j M Y', (int)strtotime((string)$access['until']))) ?> · <?= (int)$access['used'] ?> of <?= (int)$access['per_month'] ?> papers this month.</p>
        <a class="s-btn" href="<?= e(url('tutor/papers.php')) ?>">My papers</a>
    <?php else: ?>
        <p class="s-small s-muted" style="margin-bottom: 10px;"><?= e($access['why']) ?></p>
        <?php if (TutorShop::products(true)): ?><a class="s-btn" href="<?= e(url('tutor/products.php')) ?>">Buy access</a><?php endif; ?>
    <?php endif; ?>
</section>
<section class="s-card">
    <div class="s-label">On your papers</div>
    <ul class="t-list" style="margin-top: 8px;">
        <li><span>Institute</span><b><?= $tutor['institute_name'] ? e((string)$tutor['institute_name']) : '<span class="s-muted">not given</span>' ?></b></li>
        <li><span>Logo</span><b><?= $tutor['logo_path'] ? '<img src="' . e((string)image_url((string)$tutor['logo_path'])) . '" alt="Your logo" style="max-height: 40px;">' : '<span class="s-muted">none</span>' ?></b></li>
    </ul>
    <a class="s-btn quiet" href="<?= e(url('tutor/profile.php')) ?>" style="margin-top: 10px;">Change these</a>
</section>
<?php tutor_close(); ?>
