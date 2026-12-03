<?php
/**
 * A file on one of the parent's own tickets (lib/Ticket.php, migration
 * 086). Ticket::file() decides, as for the ticket itself.
 */
require_once __DIR__ . '/../config/config.php';

$parent = Guardian::requireParent();
Features::guard('tickets');
$f = Ticket::file(Ticket::parentViewer($parent), (int)($_GET['m'] ?? 0), (int)($_GET['i'] ?? 0));
if (!$f) {
    http_response_code(404);
    exit('No such file.');
}
Ticket::sendFile($f, empty($_GET['dl']));
