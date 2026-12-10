<?php
/**
 * "Got it" in the window of what is new at sign-in (lib/SignInNews.php), for
 * every staff role: the bell's news counts as read, as opening the bell does.
 * POST with the token; a fetch gets JSON, a plain form goes back to its page.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(Auth::homeFor((string)(Auth::user()['role'] ?? '')));
}
csrf_check();
SignInNews::seen('staff', (int)(Auth::user()['id'] ?? 0));
if (str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(['ok' => true]));
}
redirect(SignInNews::back((string)($_POST['back'] ?? ''), Auth::homeFor((string)(Auth::user()['role'] ?? ''))));
