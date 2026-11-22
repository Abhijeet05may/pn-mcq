<?php
/**
 * A student pays their own fees online (lib/Payments.php startFee(),
 * migration 074): one of the choices on the fees page, then off to the
 * payment company's page. The amount is worked out on the server.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/pay_go.php';

Student::requireStudent();
Features::guard('fees');
$sid = (int)Student::id();
if ($sid === 0 || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('student/fees.php');
}
csrf_check();
try {
    pay_go(Payments::startFee('student', $sid, (int)($_POST['fee'] ?? 0), (string)($_POST['choice'] ?? ''), (string)($_POST['phone'] ?? '')));
} catch (RuntimeException $e) {
    flash(error_text($e), 'error');
    redirect('student/fees.php');
}
