<?php
/**
 * Paying for one plan: what it costs and what it gives, then off to the
 * gateway's own page (lib/Payments.php). Only a personal account may buy.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('plans');
$studentId = Student::id();
if ($studentId === null || ($_SESSION['student']['type'] ?? '') !== Student::TYPE_USER) {
    redirect('student/plans.php');
}
$plan = Plans::find((int)($_GET['plan'] ?? $_POST['plan'] ?? 0));
if (!$plan || !(int)$plan['is_active']) {
    redirect('student/plans.php');
}
$me = Db::one('SELECT name, email, phone FROM students WHERE id = ?', [$studentId]);
$needPhone = Payments::gateway() === 'payu' && !preg_match('/^[6-9]\d{9}$/', (string)$me['phone']);
$current = Plans::active($studentId);
$error = null;
$form = null;
$couponCode = Coupons::normalise((string)($_POST['coupon'] ?? $_GET['coupon'] ?? ''));
$applied = null;
$canPay = Payments::ready();

// A code carried from the plans page is shown applied; checking it changes nothing.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $couponCode !== '') {
    try {
        $applied = Coupons::apply($couponCode, $plan, $studentId);
    } catch (RuntimeException $e) {
        $error = error_text($e);
        $couponCode = '';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if ($couponCode !== '') {
        try {
            $applied = Coupons::apply($couponCode, $plan, $studentId);
        } catch (RuntimeException $e) {
            $error = error_text($e);
            $couponCode = '';
        }
    }
    if (($_POST['action'] ?? '') === 'pay' && $error === null) {
        if (empty($_POST['agree'])) {
            $error = 'Tick the box to agree to the Terms, including the refund rule.';
        } else {
            try {
                $go = Payments::start($studentId, (int)$plan['id'], (string)($_POST['phone'] ?? ''), $couponCode);
                if ($go['kind'] === 'redirect') {
                    header('Location: ' . $go['url'], true, 303);
                    exit;
                }
                if ($go['kind'] === 'free') {
                    flash('Your code covers the whole price: ' . $plan['name'] . ' is on.');
                    redirect('student/home.php');
                }
                $form = $go;
            } catch (RuntimeException $e) {
                $error = error_text($e);
            }
        }
    }
}

// PayU's form, posted on from the student's browser.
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

$listNow = Plans::price($plan);
$price = $applied !== null ? ($applied['price'] === 0 ? 0 : max(100, $applied['price'])) : $listNow;
student_shell_start('Checkout', 'plans');
?>
<main class="s-main">
    <div class="s-head">
        <a class="s-back" href="<?= e(url('student/plans.php')) ?>">&lsaquo; All plans</a>
        <h1><?= e($plan['name']) ?></h1>
        <p><?= (int)$plan['days'] ?> days, paid once. It does not renew by itself.</p>
    </div>
    <?php if ($error !== null): ?>
        <div class="s-note bad"><?= e($error) ?></div>
    <?php endif; ?>
    <div class="s-cols">
        <form method="post" action="checkout.php" class="s-card" style="display: flex; flex-direction: column; gap: 14px;">
            <?= csrf_field() ?>
            <input type="hidden" name="plan" value="<?= (int)$plan['id'] ?>">
            <div style="font-size: 30px; font-weight: 800;"><?= e(Plans::money($price)) ?>
                <?php if ($price < (int)$plan['price_paise']): ?><s class="s-muted" style="font-size: 16px; font-weight: 400;"><?= e(Plans::money((int)$plan['price_paise'])) ?></s><?php endif; ?></div>
            <?php if (Features::on('coupons')): ?>
            <div class="s-field">
                <label for="coupon">Offer code (optional)</label>
                <div style="display: flex; gap: 8px;">
                    <input type="text" id="coupon" name="coupon" class="s-input" maxlength="30" autocomplete="off" autocapitalize="characters" spellcheck="false"
                           value="<?= e($couponCode) ?>" style="text-transform: uppercase;">
                    <button type="submit" name="action" value="apply" class="s-btn outline" formnovalidate>Apply</button>
                </div>
                <?php if ($applied !== null): ?>
                    <p class="s-small" style="margin: 0; color: var(--s-ok);">Code <?= e($couponCode) ?> applied: you save <?= e(Plans::money($listNow - $price)) ?>.</p>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($current): ?>
                <div class="s-note">You are on <?= e($current['plan_name']) ?> until <?= e(date('j M Y', strtotime((string)$current['ends_at']))) ?>. This plan starts as soon as you pay, and those days are added to it.</div>
            <?php endif; ?>
            <ul class="s-small" style="margin: 0; padding-left: 18px; display: grid; gap: 4px;">
                <?php foreach (Plans::features((int)$plan['id']) as $line): ?><li><?= e($line) ?></li><?php endforeach; ?>
            </ul>
            <p class="s-small" style="margin: 0;">Receipt to <strong><?= e((string)$me['email']) ?></strong>.</p>
            <?php if ($needPhone): ?>
                <div class="s-field">
                    <label for="pay-phone">Mobile number (PayU asks for one)</label>
                    <input type="tel" id="pay-phone" name="phone" class="s-input" required maxlength="10" inputmode="numeric" pattern="[6-9][0-9]{9}" data-rule="phone">
                </div>
            <?php endif; ?>
            <label class="s-check">
                <input type="checkbox" name="agree" value="1" required>
                <span>I agree to the <a href="<?= e(url('terms.php')) ?>" target="_blank" rel="noopener">Terms</a>: the plan starts at once, and is not refunded once it has started.</span>
            </label>
            <?php if ($price === 0): ?>
                <button type="submit" name="action" value="pay" class="s-btn block">Start the plan (nothing to pay)</button>
            <?php elseif ($canPay): ?>
                <button type="submit" name="action" value="pay" class="s-btn block">Pay <?= e(Plans::money($price)) ?> with <?= e(Payments::GATEWAYS[Payments::gateway() ?? 'razorpay']) ?></button>
                <p class="s-small" style="margin: 0;">You pay on <?= e(Payments::GATEWAYS[Payments::gateway() ?? 'razorpay']) ?>'s own secure page, by UPI, card or net banking. We never see your card or bank details.</p>
            <?php else: ?>
                <div class="s-note">Online payment opens soon. An offer code that covers the whole price works now; your institute can also give you this plan at the office.</div>
            <?php endif; ?>
        </form>
    </div>
</main>
<?php student_shell_end(); ?>
