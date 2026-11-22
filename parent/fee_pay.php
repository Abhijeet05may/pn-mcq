<?php
/**
 * A parent pays their child's fees online (lib/Payments.php startFee(),
 * migration 074): one of the choices on the dashboard, then off to the
 * payment company's page. Only a child of theirs; the amount is worked out
 * on the server.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/pay_go.php';

$parent = Guardian::requireParent();
Features::guard('fees');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('parent/index.php');
}
csrf_check();
$feeId = (int)($_POST['fee'] ?? 0);
$back = 'parent/index.php' . (($acct = Fees::account($feeId)) && Guardian::child((int)$parent['id'], (int)$acct['student_id']) ? '?child=' . (int)$acct['student_id'] : '');
try {
    pay_go(Payments::startFee('parent', (int)$parent['id'], $feeId, (string)($_POST['choice'] ?? ''), (string)($_POST['phone'] ?? '')));
} catch (RuntimeException $e) {
    flash(error_text($e), 'error');
    redirect($back);
}
