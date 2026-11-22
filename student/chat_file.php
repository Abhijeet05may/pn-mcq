<?php
/**
 * A file sent in one of the signed-in student's conversations (lib/Chat.php,
 * migration 071). Chat::file() decides, as for the conversation itself.
 */
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();
Features::guard('chat');
$sid = Student::id();
$f = $sid ? Chat::file(Chat::studentViewer($sid), (int)($_GET['m'] ?? 0), (int)($_GET['i'] ?? 0)) : null;
if (!$f) {
    http_response_code(404);
    exit('No such file.');
}
Chat::sendFile($f, empty($_GET['dl']));
