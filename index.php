<?php
declare(strict_types=1);
require_once __DIR__ . '/config/config.php';

if (Auth::check()) {
    redirect(Auth::homeFor(Auth::role()));
} else {
    redirect('login.php');
}
