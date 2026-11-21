<?php
// A stand-in for Zoom, Bunny Stream, VdoCipher, MSG91 and the WhatsApp Cloud
// API, for tools/test_integrations.php. Never used by the app itself;
// answers this machine only. Every request it takes is written, one JSON
// line each (service, path, the auth header's kind, body), to
// <temp>/pn_integ_mock.log, so the test can see what was sent.
//
//   ?svc=zoom_oauth...            the token: needs Basic auth
//   ?svc=zoom/users/me/meetings   a meeting: needs the Bearer token
//   ?svc=bunny/library/<id>/videos/fetch   needs AccessKey; returns an id
//   ?svc=vdocipher/videos/<id>/otp         needs "Apisecret ..."
//   ?svc=msg91/flow/                       needs authkey
//   ?svc=whatsapp/<phone id>/messages      needs the Bearer token
//
// Point the app at it with, in the credentials:
//   'integrations' => ['zoom_oauth' => '.../tools/integrations_mock.php?svc=zoom_oauth', 'zoom_api' => '...?svc=zoom', ...]

declare(strict_types=1);

if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}

header('Content-Type: application/json');
$svc = (string)($_GET['svc'] ?? '');
// Apache does not always hand Authorization to PHP in $_SERVER; the headers do.
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if ($auth === '' && function_exists('getallheaders')) {
    foreach (getallheaders() as $name => $value) {
        if (strcasecmp($name, 'Authorization') === 0) {
            $auth = (string)$value;
        }
    }
}
$body = (string)file_get_contents('php://input');
$kind = str_starts_with($auth, 'Basic ') ? 'basic' : (str_starts_with($auth, 'Bearer ') ? 'bearer' : (str_starts_with($auth, 'Apisecret ') ? 'apisecret' : ''));
if (!empty($_SERVER['HTTP_ACCESSKEY'])) {
    $kind = 'accesskey';
}
if (!empty($_SERVER['HTTP_AUTHKEY'])) {
    $kind = 'authkey';
}
file_put_contents(sys_get_temp_dir() . '/pn_integ_mock.log', json_encode(['svc' => $svc, 'auth' => $kind, 'body' => json_decode($body, true) ?? $body]) . "\n", FILE_APPEND);

$out = static function (int $code, array $json): void {
    http_response_code($code);
    echo json_encode($json);
    exit;
};

if (str_starts_with($svc, 'zoom_oauth')) {
    $kind === 'basic' ? $out(200, ['access_token' => 'mock-zoom-token', 'expires_in' => 3600]) : $out(401, ['reason' => 'Invalid client']);
}
if (str_starts_with($svc, 'zoom/users/me/meetings')) {
    if ($auth !== 'Bearer mock-zoom-token') {
        $out(401, ['message' => 'Invalid access token']);
    }
    $id = (string)random_int(80000000000, 89999999999);
    $out(201, ['id' => (int)$id, 'join_url' => 'https://zoom.us/j/' . $id . '?pwd=mock']);
}
if (preg_match('~^bunny/library/[^/]+/videos/fetch$~', $svc)) {
    $kind === 'accesskey' ? $out(200, ['success' => true, 'message' => 'OK', 'id' => '1a2b3c4d-1111-2222-3333-444455556666']) : $out(401, ['success' => false]);
}
if (preg_match('~^vdocipher/videos/[0-9a-f]{32}/otp$~', $svc)) {
    $kind === 'apisecret' ? $out(200, ['otp' => 'mockotp123', 'playbackInfo' => 'mockplayback456']) : $out(401, ['message' => 'Invalid']);
}
if ($svc === 'msg91/flow/') {
    $kind === 'authkey' ? $out(200, ['type' => 'success', 'message' => 'mock']) : $out(401, ['type' => 'error']);
}
if (preg_match('~^whatsapp/[^/]+/messages$~', $svc)) {
    str_starts_with($auth, 'Bearer ') ? $out(200, ['messages' => [['id' => 'wamid.mock']]]) : $out(401, ['error' => ['message' => 'Invalid']]);
}
$out(404, ['error' => 'unknown ' . $svc]);
