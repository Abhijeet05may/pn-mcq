<?php
/** A teacher user signs out (lib/Tutor.php). POST with the token only. */
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('tutor/login.php');
}
csrf_check();
Tutor::signOut();
session_regenerate_id(true);
flash('You are signed out.');
redirect('tutor/login.php');
