<?php
declare(strict_types=1);
require __DIR__ . '/config/config.php';

Auth::logout();
flash('Signed out.');
redirect('login.php');
