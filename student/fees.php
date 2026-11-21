<?php
/**
 * The student's own institute fees (lib/Fees.php, Phase 6): what is paid
 * and left, each instalment, and the receipts to print. Money is paid at
 * the institute office for now.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
Features::guard('fees');
$sid = (int)Student::id();
if ($sid === 0) {
    redirect('student/select.php');
}
$feeAccounts = Fees::accountsOf($sid);
$feeReceiptPage = 'student/fee_receipt.php';

student_shell_start('Fees', 'fees');
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>Fees</h1>
        <p>Your institute fees, what is paid and what is left. Pay at the institute office; each payment gets a receipt here.</p>
    </div>
    <?php if (!$feeAccounts): ?>
        <section class="s-card"><p class="s-muted">No fees on your account.</p></section>
    <?php endif; ?>
    <?php require __DIR__ . '/../includes/fee_accounts_view.php'; ?>
</main>
<?php student_shell_end(); ?>
