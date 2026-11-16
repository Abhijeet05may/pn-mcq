<?php
/**
 * A note's file, for staff: shown in the browser (?id=, a PDF or a
 * picture) or downloaded (&dl=1). Staff see every note, switched off or
 * not, whatever the student switch says.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('notes');

$note = Notes::find((int)($_GET['id'] ?? 0));
if (!$note) {
    http_response_code(404);
    exit('No such note.');
}
$inline = empty($_GET['dl']) && in_array($note['file_ext'], ['pdf', 'jpg', 'png', 'webp'], true);
Notes::send($note, $inline);
