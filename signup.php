<?php
/**
 * The one address for making an account (owner's request, 1.63.0): a
 * student account (student/signup.php) or a teacher user's
 * (tutor/login.php?new=1), each a tab of its own page. A parent fills no
 * form: their account comes from the child giving their email, or from the
 * institute. With nothing open it sends the visitor to sign in.
 */
require_once __DIR__ . '/config/config.php';

$tabs = PublicSite::waysIn('signup');
if (!$tabs) {
    redirect('signin');
}
$as = (string)($_GET['as'] ?? '');
redirect($tabs[isset($tabs[$as]) ? $as : array_key_first($tabs)][1]);
