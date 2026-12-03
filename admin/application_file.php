<?php
/**
 * The photo or marksheet of an admission form from the website
 * (lib/Admission.php, migration 085), for an admin of the form's branch.
 * The files sit in uploads/applications/, which denies every request.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('admission');

$f = Admission::file((int)($_GET['id'] ?? 0));
if (!$f) {
    http_response_code(404);
    exit('No such file.');
}
Admission::sendFile($f, empty($_GET['dl']));
