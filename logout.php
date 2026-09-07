<?php
declare(strict_types=1);
require_once __DIR__ . '/config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('POST required');
}

csrf_check();
Auth::logout();
flash('You have been signed out.');
redirect('login.php');
