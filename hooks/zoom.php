<?php
/**
 * Zoom's messages to us (lib/Zoom.php, migration 057): the address check Zoom
 * makes when the webhook is first saved, and "recording completed", which
 * sends a class's recording to the video host and makes it a lecture. No
 * session, no CSRF: Zoom's signature over the timestamp and body is the
 * proof, and a stale timestamp is refused. Off with the Zoom switch.
 * Registered with Zoom at this address: never move it.
 */
require_once __DIR__ . '/../config/config.php';

header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('{"error":"POST only"}');
}
if (!Features::on('zoom')) {
    http_response_code(404);
    exit('{"error":"not available"}');
}
$body = (string)file_get_contents('php://input');
if (!Zoom::verify($body, (string)($_SERVER['HTTP_X_ZM_REQUEST_TIMESTAMP'] ?? ''), (string)($_SERVER['HTTP_X_ZM_SIGNATURE'] ?? ''))) {
    http_response_code(401);
    exit('{"error":"signature"}');
}
$event = json_decode($body, true);
if (!is_array($event)) {
    http_response_code(400);
    exit('{"error":"body"}');
}
try {
    switch ((string)($event['event'] ?? '')) {
        case 'endpoint.url_validation':
            echo json_encode(Zoom::urlValidation((string)($event['payload']['plainToken'] ?? '')));
            exit;
        case 'recording.completed':
            echo json_encode(['result' => Zoom::recordingCompleted($event)]);
            exit;
        default:
            echo '{"result":"ignored"}';
    }
} catch (Throwable $e) {
    error_log('Zoom webhook: ' . $e->getMessage());
    http_response_code(500);
    echo '{"error":"failed"}';
}
