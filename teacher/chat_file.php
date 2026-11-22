<?php
/**
 * A file sent in a conversation this person may read (lib/Chat.php,
 * migration 071). Chat::file() decides, as for the conversation itself.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('chat');

$f = Chat::file(Chat::staffViewer(Auth::user()), (int)($_GET['m'] ?? 0), (int)($_GET['i'] ?? 0));
if (!$f) {
    http_response_code(404);
    exit('No such file.');
}
Chat::sendFile($f, empty($_GET['dl']));
