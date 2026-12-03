<?php
/**
 * A file on one of the student's own tickets (lib/Ticket.php, migration
 * 086). Ticket::file() decides, as for the ticket itself.
 */
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
Features::guard('tickets');
$sid = (int)Student::id();
$f = $sid ? Ticket::file(Ticket::studentViewer($sid), (int)($_GET['m'] ?? 0), (int)($_GET['i'] ?? 0)) : null;
if (!$f) {
    http_response_code(404);
    exit('No such file.');
}
Ticket::sendFile($f, empty($_GET['dl']));
