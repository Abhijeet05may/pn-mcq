<?php
/**
 * Front door. Students go straight to the quiz; staff who are already
 * signed in land in whichever area their role opens.
 */
declare(strict_types=1);
require __DIR__ . '/config/config.php';

if (Auth::check()) {
    redirect(Auth::homeFor(Auth::role()));
}
redirect('student/info.php');
