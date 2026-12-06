<?php
/**
 * What a teacher user can buy (lib/TutorShop.php, migration 065), what they
 * hold, and paying: off to the gateway's own page through Payments::startTutor(),
 * back through pay/return.php. A product starts only when the gateway confirms.
 * An offer code for products (migration 083) is checked on "Apply" and again
 * when paying; one that leaves nothing to pay starts the product at once.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$error = null;
$form = null;
$chosen = (int)($_POST['product'] ?? $_GET['buy'] ?? 0);
$needPhone = Payments::gateway() === 'payu' && !preg_match('/^[6-9]\d{9}$/', (string)$tutor['phone']);

$codesOn = Features::on('coupons') && Coupons::kindReady();
$code = $codesOn ? Coupons::normalise((string)($_POST['coupon'] ?? '')) : '';
$applied = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $product = TutorShop::product($chosen);
    if ($code !== '' && $product) {
        try {
            $applied = Coupons::applyProduct($code, $product, (int)$tutor['id']);
        } catch (RuntimeException $e) {
            $error = error_text($e);
            $code = '';
        }
    }
    if (isset($_POST['apply']) || $error !== null) {
        // Only the price with the code is shown; nothing is paid yet.
    } elseif (empty($_POST['agree'])) {
        $error = 'Tick the box to agree to the Terms, including the refund rule.';
    } else {
        try {
            $go = Payments::startTutor((int)$tutor['id'], $chosen, (string)($_POST['phone'] ?? ''), $code);
            if ($go['kind'] === 'free') {
                // Home shows what it gives and the way to the first paper (1.78.0).
                flash('The code covers the whole price: your access has started.');
                redirect('tutor/index.php');
            }
            if ($go['kind'] === 'redirect') {
                header('Location: ' . $go['url'], true, 303);
                exit;
            }
            $form = $go;
        } catch (RuntimeException | InvalidArgumentException $e) {
            $error = error_text($e);
        }
    }
}

// PayU's form, posted on from the teacher's browser.
if ($form !== null): ?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Opening PayU…</title></head>
<body>
    <form method="post" action="<?= e($form['action']) ?>" id="payu">
        <?php foreach ($form['fields'] as $k => $v): ?>
            <input type="hidden" name="<?= e($k) ?>" value="<?= e((string)$v) ?>">
        <?php endforeach; ?>
        <p>Opening PayU to take the payment…</p>
        <button type="submit">Continue to PayU</button>
    </form>
    <script>document.getElementById('payu').submit();</script>
</body>
</html>
<?php exit; endif;

$products = TutorShop::products(true);
$mine = TutorShop::purchases((int)$tutor['id']);
$access = Tutor::paperAccess($tutor);
$canPay = Payments::ready();
$buying = $chosen ? TutorShop::product($chosen) : null;
if ($buying && !(int)$buying['is_active']) {
    $buying = null;
}
$today = date('Y-m-d');

tutor_open('Buy access', $tutor, 'products');
?>
<h1 style="margin: 0;">Buy access</h1>
<?php if ($error !== null): ?>
    <div class="s-note bad"><?= e($error) ?></div>
<?php endif; ?>

<section class="s-card">
    <div class="s-label">Now</div>
    <p style="margin: 6px 0 0;"><?= $access['open']
        ? 'Your paper builder is open until <b>' . e(date('j M Y', (int)strtotime((string)$access['until']))) . '</b> · ' . (int)$access['per_month'] . ' papers a month · up to ' . (int)$access['max_questions'] . ' questions a paper.'
        : ($access['free']
            ? '<b>Free plan</b>: ' . (int)$access['per_month'] . ' paper' . ((int)$access['per_month'] === 1 ? '' : 's') . ' a month, seen on screen only with your details across it; no download or print. A plan below gives more papers and clean PDFs to download and print.'
            : e($access['why'])) ?></p>
</section>

<?php if ($buying): ?>
    <form method="post" action="products.php" class="s-card" style="display: grid; gap: 12px;">
        <?= csrf_field() ?>
        <input type="hidden" name="product" value="<?= (int)$buying['id'] ?>">
        <div class="s-label">Checkout</div>
        <?php $toPay = $applied ? (int)$applied['price'] : (int)$buying['price_paise']; ?>
        <div><b style="font-size: 20px;"><?= e((string)$buying['name']) ?></b> ·
            <?php if ($applied): ?><s class="s-muted"><?= e(Plans::money((int)$buying['price_paise'])) ?></s> <?php endif; ?><b style="font-size: 20px;"><?= e(Plans::money($toPay)) ?></b>
            <?php if ($applied): ?><span class="s-small"> with <?= e($code) ?>, <?= e(Plans::money((int)$applied['saved'])) ?> off</span><?php endif; ?></div>
        <ul class="s-small" style="margin: 0; padding-left: 18px; display: grid; gap: 4px;">
            <?php foreach (TutorShop::lines($buying) as $line): ?><li><?= e($line) ?></li><?php endforeach; ?>
        </ul>
        <?php
        $held = Db::value('SELECT MAX(ends_on) FROM tutor_purchases WHERE tutor_id = ? AND product_id = ? AND ends_on >= CURDATE()', [(int)$tutor['id'], (int)$buying['id']]);
        ?>
        <p class="s-small" style="margin: 0;"><?= $held
            ? 'You hold this product until ' . e(date('j M Y', (int)strtotime((string)$held))) . '. The new days start the day after.'
            : 'It starts as soon as the payment is confirmed, and does not renew by itself.' ?> Receipt to <b><?= e((string)$tutor['email']) ?></b>.</p>
        <?php if ($needPhone): ?>
            <div class="t-field">
                <label for="pay-phone">Mobile number (PayU asks for one)</label>
                <input type="tel" id="pay-phone" name="phone" class="s-input" required maxlength="10" inputmode="numeric" pattern="[6-9][0-9]{9}" data-rule="phone">
            </div>
        <?php endif; ?>
        <?php if ($codesOn): ?>
            <div class="t-field">
                <label for="coupon">Offer code <span class="s-small s-muted">if you have one</span></label>
                <div style="display: flex; gap: 8px;">
                    <input type="text" id="coupon" name="coupon" class="s-input" maxlength="30" value="<?= e($code) ?>" autocomplete="off" style="flex: 1; min-width: 0; text-transform: uppercase;">
                    <button type="submit" name="apply" value="1" class="s-btn quiet sm" formnovalidate>Apply</button>
                </div>
            </div>
        <?php endif; ?>
        <label class="s-check">
            <input type="checkbox" name="agree" value="1" required>
            <span>I agree to the <a href="<?= e(url('terms.php')) ?>" target="_blank" rel="noopener">Terms</a>: access starts at once and is not refunded once it has started. Papers are for my own students only.</span>
        </label>
        <?php if ($toPay === 0): ?>
            <button type="submit" class="s-btn block">Start my access</button>
        <?php elseif ($canPay): ?>
            <button type="submit" class="s-btn block">Pay <?= e(Plans::money($toPay)) ?> with <?= e(Payments::GATEWAYS[Payments::gateway() ?? 'razorpay']) ?></button>
            <p class="s-small" style="margin: 0;">You pay on <?= e(Payments::GATEWAYS[Payments::gateway() ?? 'razorpay']) ?>'s own secure page, by UPI, card or net banking. We never see your card or bank details.</p>
        <?php else: ?>
            <div class="s-note">Online payment opens soon. Until then, write to the institute and they can give you this product.</div>
        <?php endif; ?>
        <a class="s-btn quiet" href="<?= e(url('tutor/products.php')) ?>">Back to all products</a>
    </form>
<?php endif; ?>

<?php if (!$products): ?>
    <section class="s-card"><p class="s-muted" style="margin: 0;">Nothing is on sale just now. Please write to the institute.</p></section>
<?php else: ?>
    <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 14px;">
        <?php foreach ($products as $p): ?>
            <section class="s-card" style="display: flex; flex-direction: column; gap: 10px;">
                <div class="s-label"><?= e((string)$p['name']) ?></div>
                <div style="font-size: 26px; font-weight: 800;"><?= e(Plans::money((int)$p['price_paise'])) ?></div>
                <?php if ($p['description']): ?><p class="s-small" style="margin: 0;"><?= e((string)$p['description']) ?></p><?php endif; ?>
                <ul class="s-small" style="margin: 0; padding-left: 18px; display: grid; gap: 4px;">
                    <?php foreach (TutorShop::lines($p) as $line): ?><li><?= e($line) ?></li><?php endforeach; ?>
                </ul>
                <?php $names = TutorShop::productChapterNames((int)$p['id']); if ($names): ?>
                    <details class="s-small"><summary>The chapters</summary><?= e(implode(', ', $names)) ?></details>
                <?php endif; ?>
                <a class="s-btn" style="margin-top: auto;" href="<?= e(url('tutor/products.php?buy=' . (int)$p['id'])) ?>">Buy</a>
            </section>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($mine): ?>
    <section class="s-card">
        <div class="s-label">What you bought</div>
        <ul class="t-list" style="margin-top: 8px;">
            <?php foreach ($mine as $u): ?>
                <li><span><?= e((string)$u['name']) ?><span class="s-small s-muted" style="display: block;"><?= TutorShop::isTrial($u) ? 'Free trial' : match ($u['source']) { 'payment' => e(Plans::money((int)$u['amount_paise'])) . ' paid online', 'coupon' => 'With an offer code', default => 'Given by the institute' } ?></span></span>
                    <b class="s-small"><?= e(date('j M Y', (int)strtotime((string)$u['starts_on']))) ?> – <?= e(date('j M Y', (int)strtotime((string)$u['ends_on']))) ?>
                        <?= $u['ends_on'] < $today ? '<span class="s-muted">(over)</span>' : ($u['starts_on'] > $today ? '<span class="s-muted">(starts later)</span>' : '') ?></b></li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
<?php tutor_close(); ?>
