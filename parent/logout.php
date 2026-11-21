<?php
/** A parent signs out (lib/Guardian.php). POST with the token only. */
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('parent/login.php');
}
csrf_check();
Guardian::signOut();
session_regenerate_id(true);
flash('You are signed out.');
redirect('parent/login.php');
