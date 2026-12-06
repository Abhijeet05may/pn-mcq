<?php
/**
 * What a teacher user can buy (lib/TutorShop.php, migration 065), what they
 * hold, and paying: off to the gateway's own page through Payments::startTutor(),
 * back through pay/return.php. A product starts only when the gateway confirms.
 * An offer code for products (migration 083) is checked on "Apply" and again
 * when paying; one that leaves nothing to pay starts the product at once.
 *
 * 1.86.0: a status band, the free plan beside a plan, product cards with the
 * month's price worked out and "Best value" (the lowest a day), checkout as
 * the order beside the payment, purchases with their state, and questions.
 * Paying, codes and starting a product are unchanged.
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
// 1.86.0: what each product costs a day and a month is worked out, never typed; the lowest a day is "Best value".
$perDay = static fn(array $p): float => (int)$p['days'] > 0 ? (int)$p['price_paise'] / (int)$p['days'] : INF;
$bestId = 0;
if (count($products) > 1) {
    $cheapest = INF;
    foreach ($products as $p) {
        if ($perDay($p) < $cheapest) {
            $cheapest = $perDay($p);
            $bestId = (int)$p['id'];
        }
    }
}
$heldUntil = [];
foreach ($mine as $u) {
    if ($u['ends_on'] >= $today) {
        $heldUntil[(int)$u['product_id']] = max($heldUntil[(int)$u['product_id']] ?? '', (string)$u['ends_on']);
    }
}
$daysLeft = $access['open'] && $access['until'] ? (int)round(((int)strtotime((string)$access['until']) - (int)strtotime($today)) / 86400) : 0;
$usedPct = (int)$access['per_month'] > 0 ? min(100, (int)round(100 * (int)$access['used'] / (int)$access['per_month'])) : 0;
$gatewayName = Payments::GATEWAYS[Payments::gateway() ?? 'razorpay'];

tutor_open('Buy access', $tutor, 'products');
?>
<section class="tb-band">
    <div>
        <p class="th-hi">Buy access</p>
        <?php if ($access['open']): ?>
            <h1>Your paper builder is open</h1>
            <p class="tb-sub">Until <b><?= e(date('j M Y', (int)strtotime((string)$access['until']))) ?></b> · <?= $daysLeft === 0 ? 'ends today' : $daysLeft . ' day' . ($daysLeft === 1 ? '' : 's') . ' left' ?> · up to <?= (int)$access['max_questions'] ?> questions a paper</p>
        <?php elseif ($access['free']): ?>
            <h1>You are on the free plan</h1>
            <p class="tb-sub"><?= (int)$access['per_month'] ?> paper<?= (int)$access['per_month'] === 1 ? '' : 's' ?> a month, seen on screen only with your details across it. A plan gives clean PDFs to download and print.</p>
        <?php else: ?>
            <h1>Open the paper builder</h1>
            <p class="tb-sub"><?= e($access['why']) ?></p>
        <?php endif; ?>
    </div>
    <?php if ($access['open'] || $access['free']): ?>
        <div class="tb-use">
            <span>This month</span>
            <b><?= (int)$access['used'] ?> / <?= (int)$access['per_month'] ?> papers</b>
            <i aria-hidden="true"><em style="width: <?= $usedPct ?>%"></em></i>
        </div>
    <?php endif; ?>
</section>

<?php if ($error !== null): ?>
    <div class="s-note bad"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($buying):
    $toPay = $applied ? (int)$applied['price'] : (int)$buying['price_paise'];
    $held = Db::value('SELECT MAX(ends_on) FROM tutor_purchases WHERE tutor_id = ? AND product_id = ? AND ends_on >= CURDATE()', [(int)$tutor['id'], (int)$buying['id']]); ?>
    <p style="margin: 0 0 12px;"><a href="<?= e(url('tutor/products.php')) ?>">← All products</a></p>
    <form method="post" action="products.php" class="tb-checkout">
        <?= csrf_field() ?>
        <input type="hidden" name="product" value="<?= (int)$buying['id'] ?>">
        <section class="s-card">
            <div class="s-label">Your order</div>
            <div class="tb-order-head"><b><?= e((string)$buying['name']) ?></b><span><?= (int)$buying['days'] ?> days</span></div>
            <?php if ($buying['description']): ?><p class="s-small s-muted" style="margin: 0 0 8px;"><?= e((string)$buying['description']) ?></p><?php endif; ?>
            <ul class="tb-lines">
                <?php foreach (TutorShop::lines($buying) as $line): ?><li><?= tutor_icon('check') ?><span><?= e($line) ?></span></li><?php endforeach; ?>
            </ul>
            <div class="tb-facts">
                <div><span>Starts</span><b><?= $held ? 'The day after ' . e(date('j M Y', (int)strtotime((string)$held))) : 'As soon as the payment is confirmed' ?></b></div>
                <div><span>Renews</span><b>No, it ends by itself</b></div>
                <div><span>Receipt to</span><b><?= e((string)$tutor['email']) ?></b></div>
            </div>
            <?php if ($held): ?><p class="s-small s-muted" style="margin: 8px 0 0;">You hold this product until <?= e(date('j M Y', (int)strtotime((string)$held))) ?>. The new days start the day after.</p><?php endif; ?>
        </section>
        <section class="s-card tb-pay">
            <div class="s-label">Payment</div>
            <?php if ($needPhone): ?>
                <div class="t-field">
                    <label for="pay-phone">Mobile number (PayU asks for one)</label>
                    <input type="tel" id="pay-phone" name="phone" class="s-input" required maxlength="10" inputmode="numeric" pattern="[6-9][0-9]{9}" data-rule="phone">
                </div>
            <?php endif; ?>
            <?php if ($codesOn): ?>
                <div class="t-field">
                    <label for="coupon">Offer code <span class="s-small s-muted">if you have one</span></label>
                    <div class="tb-code">
                        <input type="text" id="coupon" name="coupon" class="s-input" maxlength="30" value="<?= e($code) ?>" autocomplete="off">
                        <button type="submit" name="apply" value="1" class="s-btn quiet sm" formnovalidate>Apply</button>
                    </div>
                </div>
            <?php endif; ?>
            <dl class="tb-sum">
                <div><dt>Price</dt><dd><?= e(Plans::money((int)$buying['price_paise'])) ?></dd></div>
                <?php if ($applied): ?><div class="tb-off"><dt>Discount <span>(<?= e($code) ?>)</span></dt><dd>− <?= e(Plans::money((int)$applied['saved'])) ?></dd></div><?php endif; ?>
                <div class="tb-total"><dt>Total</dt><dd><?= e(Plans::money($toPay)) ?></dd></div>
            </dl>
            <label class="s-check tb-agree">
                <input type="checkbox" name="agree" value="1" required>
                <span>I agree to the <a href="<?= e(url('terms.php')) ?>" target="_blank" rel="noopener">Terms</a>: access starts at once and is not refunded once it has started. Papers are for my own students only.</span>
            </label>
            <?php if ($toPay === 0): ?>
                <button type="submit" class="s-btn block tb-go">Start my access</button>
            <?php elseif ($canPay): ?>
                <button type="submit" class="s-btn block tb-go"><?= tutor_icon('lock') ?> Pay <?= e(Plans::money($toPay)) ?> with <?= e($gatewayName) ?></button>
                <p class="tb-secure">UPI, card or net banking on <?= e($gatewayName) ?>'s own secure page. We never see your card or bank details.</p>
            <?php else: ?>
                <div class="s-note">Online payment opens soon. Until then, write to the institute and they can give you this product.</div>
            <?php endif; ?>
        </section>
    </form>
<?php else: ?>

    <?php if ($access['free'] && $products): ?>
        <section class="s-card tb-compare" aria-label="The free plan and a plan">
            <div class="s-label">Free plan and a plan</div>
            <table>
                <thead><tr><th scope="col"></th><th scope="col">Free plan</th><th scope="col">A plan</th></tr></thead>
                <tbody>
                    <tr><th scope="row">Papers a month</th><td><?= (int)$access['per_month'] ?></td><td>As the plan says</td></tr>
                    <tr><th scope="row">Download PDF and print</th><td class="no">No: "NOT TO BE SOLD" only</td><td class="yes"><?= tutor_icon('check') ?> Yes</td></tr>
                    <tr><th scope="row">Answer key and Set B</th><td class="no">On screen only</td><td class="yes"><?= tutor_icon('check') ?> As PDFs</td></tr>
                    <tr><th scope="row">Your details across the page</th><td class="no">Always</td><td class="yes"><?= tutor_icon('check') ?> Clean pages</td></tr>
                </tbody>
            </table>
        </section>
    <?php endif; ?>

    <?php if (!$products): ?>
        <section class="s-card"><p class="s-muted" style="margin: 0;">Nothing is on sale just now. Please write to the institute.</p></section>
    <?php else: ?>
        <div class="tb-grid">
            <?php foreach ($products as $p): $pid = (int)$p['id']; $month = (int)$p['days'] > 0 ? 100 * (int)round((int)$p['price_paise'] / (int)$p['days'] * 30 / 100) : 0; ?>
                <section class="s-card tb-card<?= $pid === $bestId ? ' best' : '' ?>">
                    <?php if ($pid === $bestId): ?><span class="tb-best">Best value</span><?php endif; ?>
                    <div class="tb-name"><?= e((string)$p['name']) ?></div>
                    <div class="tb-price"><b><?= e(Plans::money((int)$p['price_paise'])) ?></b><span>for <?= (int)$p['days'] ?> days</span></div>
                    <?php if ((int)$p['days'] !== 30 && $month > 0): ?><div class="tb-month">≈ <?= e(Plans::money($month)) ?> a month</div><?php endif; ?>
                    <?php if ($p['description']): ?><p class="s-small s-muted" style="margin: 0;"><?= e((string)$p['description']) ?></p><?php endif; ?>
                    <ul class="tb-lines">
                        <?php foreach (TutorShop::lines($p) as $line): ?><li><?= tutor_icon('check') ?><span><?= e($line) ?></span></li><?php endforeach; ?>
                    </ul>
                    <?php $names = TutorShop::productChapterNames($pid); if ($names): ?>
                        <details class="s-small tb-chapters"><summary>The chapters</summary><?= e(implode(', ', $names)) ?></details>
                    <?php endif; ?>
                    <?php if (isset($heldUntil[$pid])): ?><span class="tb-held"><?= tutor_icon('key') ?> You have it until <?= e(date('j M Y', (int)strtotime($heldUntil[$pid]))) ?></span><?php endif; ?>
                    <a class="s-btn tb-choose" href="<?= e(url('tutor/products.php?buy=' . $pid)) ?>"><?= isset($heldUntil[$pid]) ? 'Add more days' : 'Choose' ?></a>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($mine): ?>
        <section class="s-card">
            <div class="s-label">What you bought</div>
            <div class="ts-table-wrap">
                <table class="ts-table tb-bought">
                    <thead><tr><th scope="col">Product</th><th scope="col">How</th><th scope="col">Days</th><th scope="col">Now</th></tr></thead>
                    <tbody>
                        <?php foreach ($mine as $u):
                            [$stLabel, $stClass] = $u['ends_on'] < $today ? ['Over', 'over'] : ($u['starts_on'] > $today ? ['Starts later', 'later'] : ['Running', 'on']); ?>
                            <tr>
                                <td><b><?= e((string)$u['name']) ?></b></td>
                                <td><?= TutorShop::isTrial($u) ? 'Free trial' : match ($u['source']) { 'payment' => e(Plans::money((int)$u['amount_paise'])) . ' paid online', 'coupon' => 'With an offer code', default => 'Given by the institute' } ?></td>
                                <td><?= e(date('j M Y', (int)strtotime((string)$u['starts_on']))) ?> – <?= e(date('j M Y', (int)strtotime((string)$u['ends_on']))) ?></td>
                                <td><span class="tb-pill <?= $stClass ?>"><?= $stLabel ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <section class="s-card tb-faq">
        <div class="s-label">Questions</div>
        <details><summary>Does a plan renew by itself?</summary><p>No. It runs for its days and ends; buy again whenever you like.</p></details>
        <details><summary>When does it start?</summary><p>As soon as the payment is confirmed. If you already hold the same product, the new days start the day after it ends.</p></details>
        <details><summary>Can I get a refund?</summary><p>Not once access has started, as the <a href="<?= e(url('terms.php')) ?>" target="_blank" rel="noopener">Terms</a> say.</p></details>
        <details><summary>What happens to my papers when a plan ends?</summary><p>They are all kept.<?= Tutor::freePapers() > 0 ? ' You can still make papers on the free plan;' : '' ?> Downloading and printing come back when you buy again.</p></details>
    </section>
<?php endif; ?>
<?php tutor_close(); ?>
