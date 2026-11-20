<?php
/**
 * A homework file for an admin: the sheet (?h=) or a file a student handed
 * in (?s=&i=), within the admin's branches when kept to some.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('homework');

$inline = empty($_GET['dl']);

if (isset($_GET['h'])) {
    $hw = Homework::forAdmin((int)$_GET['h']);
    if (!$hw || !$hw['file_path']) {
        http_response_code(404);
        exit('No such file.');
    }
    Homework::send((string)$hw['file_path'], (string)$hw['file_name'], (string)$hw['file_ext'], $inline);
}

$sub = Homework::submission((int)($_GET['s'] ?? 0));
$f = $sub['files'][(int)($_GET['i'] ?? 0)] ?? null;
if (!$sub || !$f || !Branch::allows($sub['branch_id'] !== null ? (int)$sub['branch_id'] : null)) {
    http_response_code(404);
    exit('No such file.');
}
Homework::send($f['path'], $f['name'], $f['ext'], $inline);
