<?php
/**
 * A file sent in one of the parent's conversations (lib/Chat.php,
 * migration 071). Chat::file() decides, as for the conversation itself.
 */
require_once __DIR__ . '/../config/config.php';

$parent = Guardian::requireParent();
Features::guard('chat');
$f = Chat::file(Chat::parentViewer($parent), (int)($_GET['m'] ?? 0), (int)($_GET['i'] ?? 0));
if (!$f) {
    http_response_code(404);
    exit('No such file.');
}
Chat::sendFile($f, empty($_GET['dl']));
