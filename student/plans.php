<?php
/**
 * The plans a student can buy (lib/Plans.php), with what each includes,
 * worded from its column on Feature access, and the plan they hold now.
 * Buying goes through student/checkout.php once online payment is set up.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('plans');
$studentId = Student::id();
$plans = Plans::all(true);
$isUser = $studentId !== null && ($_SESSION['student']['type'] ?? '') === Student::TYPE_USER;
$current = $studentId !== null ? Plans::active($studentId) : null;
$canPay = class_exists('Payments') && Payments::ready();
// The course this student works in (the one they set, else their latest
// paper's): plans for it come first. PHP 8 keeps the admin's order otherwise.
$myCourse = '';
if ($isUser && count(Course::all(true)) > 1) {
    $myCourse = (string)(Db::value('SELECT course FROM students WHERE id = ?', [$studentId])
        ?: Db::value("SELECT category FROM quiz_attempts WHERE student_id = ? AND category IS NOT NULL AND category <> '' ORDER BY id DESC LIMIT 1", [$studentId])
        ?: '');
    if ($myCourse !== '') {
        usort($plans, static fn($x, $y) => (int)Plans::covers((int)$y['id'], $myCourse) <=> (int)Plans::covers((int)$x['id'], $myCourse));
    }
}
// An offer code from the redeem page: each plan's price with it, or why not.
$offer = $isUser ? Coupons::normalise((string)($_GET['offer'] ?? '')) : '';
$offerPrice = [];
$offerWhy = null;
if ($offer !== '') {
    foreach ($plans as $p) {
        try {
            $a = Coupons::apply($offer, $p, (int)$studentId);
            $offerPrice[(int)$p['id']] = $a['price'] === 0 ? 0 : max(100, $a['price']);
        } catch (RuntimeException $e) {
            $offerWhy ??= error_text($e);
        }
    }
}

student_shell_start('Plans', 'plans');
?>
<main class="s-main">
    <div class="s-head">
        <h1>Plans</h1>
        <p>Pay once for the days shown. A plan does not renew by itself.</p>
    </div>

    <?php if ($studentId === null): ?>
        <div class="s-note">Plans are for students with an account.
            <?php if (Student::signupOpen()): ?><a href="<?= e(url('student/signup.php')) ?>">Create a free account</a>, then choose a plan.<?php else: ?><a href="<?= e(url('student/login.php')) ?>">Sign in</a> to choose a plan.<?php endif; ?>
        </div>
    <?php elseif (!$isUser): ?>
        <div class="s-note">You are an institute student, so everything your institute has opened for you is already yours. You do not need a plan.</div>
    <?php elseif ($current): ?>
        <div class="s-note">You are on <strong><?= e($current['plan_name']) ?></strong><?= count(Course::all(true)) > 1 ? ' (' . e(lcfirst(Plans::coverageLine((int)$current['plan_id']))) . ')' : '' ?> until <?= e(fmt_datetime($current['ends_at'])) ?>.
            Buying a plan now starts it at once, and the days you have left are added to it.</div>
    <?php endif; ?>

    <?php if (!$plans): ?>
        <div class="s-card"><p class="s-muted">No plans are on offer just now.</p></div>
    <?php endif; ?>
    <?php if ($offer !== '' && $offerPrice): ?>
        <div class="s-note ok"><strong><?= e($offer) ?></strong> is an offer code. Choose a plan below: the code is already applied at checkout.</div>
    <?php elseif ($offer !== ''): ?>
        <div class="s-note bad"><?= e($offerWhy ?? 'That code is not for any plan on sale now.') ?></div>
    <?php endif; ?>
    <?php if ($isUser): ?>
        <?php if ($myCourse !== ''): ?><p class="s-small" style="margin: 0 0 6px;">Plans for <?= e(Course::label($myCourse)) ?> are shown first.</p><?php endif; ?>
        <?php if (Features::on('coupons')): ?><p class="s-small" style="margin: 0 0 12px;">Have a code from the institute? <a href="<?= e(url('student/redeem.php')) ?>">Redeem it</a>. An offer code is typed at checkout.</p><?php endif; ?>
    <?php endif; ?>

    <div class="s-grid" style="grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); display: grid; gap: 14px;">
        <?php foreach ($plans as $p): $price = Plans::price($p); ?>
            <section class="s-card" style="display: flex; flex-direction: column; gap: 10px;" aria-label="<?= e($p['name']) ?>">
                <h2 style="margin: 0;"><?= e($p['name']) ?></h2>
                <div>
                    <span style="font-size: 28px; font-weight: 800;"><?= e(Plans::money($price)) ?></span>
                    <?php if (Plans::onSale($p)): ?>
                        <s class="s-muted"><?= e(Plans::money((int)$p['price_paise'])) ?></s>
                        <?php if ($p['sale_ends_at']): ?><div class="s-small">Offer until <?= e(date('j M Y', strtotime((string)$p['sale_ends_at']))) ?></div><?php endif; ?>
                    <?php endif; ?>
                    <div class="s-small"><?= (int)$p['days'] ?> days</div>
                </div>
                <?php if (trim((string)$p['description']) !== ''): ?>
                    <p class="s-small" style="margin: 0;"><?= e((string)$p['description']) ?></p>
                <?php endif; ?>
                <ul class="s-small" style="margin: 0; padding-left: 18px; display: grid; gap: 4px;">
                    <?php foreach (Plans::features((int)$p['id']) as $line): ?>
                        <li><?= e($line) ?></li>
                    <?php endforeach; ?>
                </ul>
                <div style="margin-top: auto;">
                    <?php if ($isUser && isset($offerPrice[(int)$p['id']]) && ($canPay || $offerPrice[(int)$p['id']] === 0)): $op = $offerPrice[(int)$p['id']]; ?>
                        <a class="s-btn block" href="<?= e(url('student/checkout.php?plan=' . (int)$p['id'] . '&coupon=' . rawurlencode($offer))) ?>"><?= $op === 0
                            ? 'Get it free with ' . e($offer)
                            : 'Buy for ' . e(Plans::money($op)) . ' with ' . e($offer) ?></a>
                    <?php elseif ($isUser && $canPay): ?>
                        <a class="s-btn block" href="<?= e(url('student/checkout.php?plan=' . (int)$p['id'])) ?>">Buy for <?= e(Plans::money($price)) ?></a>
                    <?php elseif ($isUser): ?>
                        <p class="s-small" style="margin: 0;">Online payment opens soon. Your institute can also give you this plan at the office.
                            An offer code that covers the whole price works now: <a href="<?= e(url('student/checkout.php?plan=' . (int)$p['id'])) ?>">use a code</a>.</p>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </div>
</main>
<?php student_shell_end(); ?>
