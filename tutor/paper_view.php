<?php
/**
 * A teacher user's paper seen inside the panel, on the free plan (1.79.0,
 * owner's rule: a free account makes papers but never downloads them). The
 * paper is tutor/paper_out.php?view=1 in a frame of this page, with the
 * teacher's details across it; printing either page gives the "NOT TO BE
 * SOLD" notice alone. A teacher who may print is sent back to their paper,
 * where Download PDF is.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$id = (int)($_GET['id'] ?? 0);
$paper = PrintPaper::forStaff(Tutor::who($tutor), $id);
if (!$paper) {
    flash('That paper is not one you can open.', 'error');
    redirect('tutor/papers.php');
}
if (!Tutor::viewOnly($tutor)) {
    // A plan prints and downloads from the paper itself; without one and without the free plan there is nothing to show.
    $why = Tutor::printBlock($tutor);
    if ($why !== null) {
        flash($why, 'error');
    }
    redirect('tutor/paper.php?id=' . $id);
}
$keyMode = !empty($_GET['key']);
$onSale = TutorShop::ready() && TutorShop::products(true);
$frame = url('tutor/paper_out.php?id=' . $id . '&view=1' . ($keyMode ? '&key=1' : ''));

tutor_open((string)$paper['title'], $tutor, 'papers');
?>
<div class="tv-page">
<p style="margin: 0;"><a href="<?= e(url('tutor/paper.php?id=' . $id)) ?>">← Back to the paper</a></p>
<h1 style="margin: 0;"><?= e((string)$paper['title']) ?></h1>

<div class="tv-band" role="note">
    <span class="th-ico"><?= tutor_icon('lock') ?></span>
    <div>
        <b>Free plan: you can see your paper here, but not download or print it.</b>
        <span>Your name and email are across the page, and a print or PDF shows only "NOT TO BE SOLD". <?= $onSale ? 'Buy a plan to download clean PDFs, with the answer key and Set B.' : 'Ask the institute to open the paper builder for you.' ?></span>
    </div>
    <?php if ($onSale): ?><a class="s-btn sm" href="<?= e(url('tutor/products.php')) ?>"><?= tutor_icon('products') ?> Buy a plan</a><?php endif; ?>
</div>

<nav class="tp-tabs" aria-label="What to see">
    <a href="<?= e(url('tutor/paper_view.php?id=' . $id)) ?>" <?= $keyMode ? '' : 'aria-current="page"' ?>>The paper</a>
    <a href="<?= e(url('tutor/paper_view.php?id=' . $id . '&key=1')) ?>" <?= $keyMode ? 'aria-current="page"' : '' ?>>Answer key</a>
</nav>

<div class="tv-frame-wrap">
    <iframe class="tv-frame" id="tv-frame" src="<?= e($frame) ?>" title="<?= e((string)$paper['title']) ?><?= $keyMode ? ', answer key' : '' ?>" loading="eager"></iframe>
</div>
</div>

<div class="tv-nts" role="note">
    <h2>NOT TO BE SOLD</h2>
    <p>This paper was made on a free account and cannot be printed or downloaded.</p>
    <p>Account: <?= e((string)$tutor['name']) ?> · <?= e((string)$tutor['email']) ?></p>
    <p>Buy a plan on <?= e(brand_name()) ?> (<?= e(public_url('tutor/products.php')) ?>) to download and print your papers.</p>
</div>

<script>
    (function () {
        // The frame grows to the paper's height, so the panel scrolls as one page.
        var f = document.getElementById('tv-frame');
        var fit = function () {
            try {
                var d = f.contentDocument;
                if (d && d.documentElement) { f.style.height = (d.documentElement.scrollHeight + 4) + 'px'; }
            } catch (e) {}
        };
        f.addEventListener('load', function () { fit(); setTimeout(fit, 400); setTimeout(fit, 1500); });
        window.addEventListener('resize', fit);
    })();
</script>
<?php tutor_close(); ?>
