<?php
/**
 * "Continue with Google": off to Google's sign-in page. A plain link is
 * enough to start, because nothing changes until the way back, which
 * checks the one-time state kept in this session (lib/Google.php).
 * ?link=1 from the profile joins Google to the signed-in account.
 */
require_once __DIR__ . '/../config/config.php';

if (!Google::enabled()) {
    redirect(Student::loginMode() === Student::LOGIN_OFF ? 'student/info.php' : 'student/login.php');
}
$link = ($_GET['link'] ?? '') === '1' && Student::id() !== null;
header('Location: ' . Google::start($link ? 'link' : 'signin'), true, 302);
exit;
