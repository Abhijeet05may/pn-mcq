<?php
/**
 * A teacher user's "Continue with Google" (migration 083, decision F84): off
 * to Google's sign-in page. The way back is the one address registered with
 * Google, student/google_callback.php, which hands a teacher's sign-in to
 * Tutor::googleLanding() and never touches a student's account.
 */
require_once __DIR__ . '/../config/config.php';

if (!Tutor::googleOffered()) {
    redirect('tutor/login.php');
}
header('Location: ' . Google::start('tutor'), true, 302);
exit;
