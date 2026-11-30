<?php
/**
 * The one address for signing in (owner's request, 1.63.0): students,
 * parents and teacher users each have a tab, and each tab is its own page
 * (student/login.php, parent/login.php, tutor/login.php), which keeps its own
 * checks. This page only sends the visitor to one: the tab named by ?as=,
 * else the first open (PublicSite::waysIn()). Staff sign in at login.php and
 * the super admin at super/login.php, never here.
 *
 * Nothing is remembered between visits: a cookie for the last tab would be
 * one more thing kept in the browser for the Privacy Policy to name.
 */
require_once __DIR__ . '/config/config.php';

$tabs = PublicSite::waysIn('signin');
if (!$tabs) {
    redirect('student/info.php');
}
$as = (string)($_GET['as'] ?? '');
redirect($tabs[isset($tabs[$as]) ? $as : array_key_first($tabs)][1]);
