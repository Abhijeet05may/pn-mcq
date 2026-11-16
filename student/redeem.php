<?php
/**
 * A student types a redeem code (lib/Coupons.php) and its plan starts.
 * Ten wrong codes a day lock it; every code works once.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('coupons');
$studentId = Student::id();
if ($studentId === null || ($_SESSION['student']['type'] ?? '') !== Student::TYPE_USER) {
    redirect('student/plans.php');
}
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    // An offer code takes money off a plan at checkout; it is not a wrong try here.
    $offer = Coupons::offerInstead((string)($_POST['code'] ?? ''));
    if ($offer !== null) {
        redirect('student/plans.php?offer=' . rawurlencode($offer));
    }
    try {
        $plan = Coupons::redeem($studentId, (string)($_POST['code'] ?? ''));
        flash('Code accepted: ' . $plan['name'] . ' is on.');
        redirect('student/home.php');
    } catch (RuntimeException $e) {
        $error = error_text($e);
    }
}

student_shell_start('Redeem a code', 'plans');
?>
<main class="s-main">
    <div class="s-head">
        <a class="s-back" href="<?= e(url('student/plans.php')) ?>">&lsaquo; Plans</a>
        <h1>Redeem a code</h1>
        <p>A code from the institute starts its plan at once. Any days left on your current plan are added to it. An offer code works here too: you choose the plan next.</p>
    </div>
    <?php if ($error !== null): ?><div class="s-note bad"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="redeem.php" class="s-card" style="display: flex; flex-direction: column; gap: 12px; max-width: 420px;">
        <?= csrf_field() ?>
        <div class="s-field">
            <label for="rd-code">Your code</label>
            <input type="text" id="rd-code" name="code" class="s-input" required maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false"
                   placeholder="ABCD-EFGH-JKLM" style="text-transform: uppercase; letter-spacing: 2px;">
        </div>
        <button type="submit" class="s-btn">Redeem</button>
    </form>
</main>
<?php student_shell_end(); ?>
