<?php
/**
 * What a teacher user can buy (lib/TutorShop.php, migration 065), what they
 * hold, and paying: off to the gateway's own page through Payments::startTutor(),
 * back through pay/return.php. A product starts only when the gateway confirms.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$error = null;
$form = null;
$chosen = (int)($_POST['product'] ?? $_GET['buy'] ?? 0);
$needPhone = Payments::gateway() === 'payu' && !preg_match('/^[6-9]\d{9}$/', (string)$tutor['phone']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (empty($_POST['agree'])) {
        $error = 'Tick the box to agree to the Terms, including the refund rule.';
    } else {
        try {
            $go = Payments::startTutor((int)$tutor['id'], $chosen, (string)($_POST['phone'] ?? ''));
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
        : e($access['why']) ?></p>
</section>

<?php if ($buying): ?>
    <form method="post" action="products.php" class="s-card" style="display: grid; gap: 12px;">
        <?= csrf_field() ?>
        <input type="hidden" name="product" value="<?= (int)$buying['id'] ?>">
        <div class="s-label">Checkout</div>
        <div><b style="font-size: 20px;"><?= e((string)$buying['name']) ?></b> · <b style="font-size: 20px;"><?= e(Plans::money((int)$buying['price_paise'])) ?></b></div>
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
        <label class="s-check">
            <input type="checkbox" name="agree" value="1" required>
            <span>I agree to the <a href="<?= e(url('terms.php')) ?>" target="_blank" rel="noopener">Terms</a>: access starts at once and is not refunded once it has started. Papers are for my own students only.</span>
        </label>
        <?php if ($canPay): ?>
            <button type="submit" class="s-btn block">Pay <?= e(Plans::money((int)$buying['price_paise'])) ?> with <?= e(Payments::GATEWAYS[Payments::gateway() ?? 'razorpay']) ?></button>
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
                <li><span><?= e((string)$u['name']) ?><span class="s-small s-muted" style="display: block;"><?= $u['source'] === 'payment' ? e(Plans::money((int)$u['amount_paise'])) . ' paid online' : 'Given by the institute' ?></span></span>
                    <b class="s-small"><?= e(date('j M Y', (int)strtotime((string)$u['starts_on']))) ?> – <?= e(date('j M Y', (int)strtotime((string)$u['ends_on']))) ?>
                        <?= $u['ends_on'] < $today ? '<span class="s-muted">(over)</span>' : ($u['starts_on'] > $today ? '<span class="s-muted">(starts later)</span>' : '') ?></b></li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
<?php tutor_close(); ?>
