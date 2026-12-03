<?php
/**
 * A file on a ticket's message (lib/Ticket.php, migration 086), for an admin
 * who may open the ticket (kept to their branches). Ticket::file() decides.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('tickets');
$f = Ticket::file(Ticket::staffViewer(Auth::user()), (int)($_GET['m'] ?? 0), (int)($_GET['i'] ?? 0));
if (!$f) {
    http_response_code(404);
    exit('No such file.');
}
Ticket::sendFile($f, empty($_GET['dl']));
