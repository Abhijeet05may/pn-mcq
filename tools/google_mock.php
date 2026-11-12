<?php
// A stand-in for Google's sign-in, for tools/test_google_http.php. Never
// used by the app itself; answers this machine only.
//
//   ?step=auth  (GET)  Google's sign-in page. Instead of asking anyone, it
//                      signs in whoever the test names (as_email, as_sub,
//                      as_name, as_verified=0, as_deny=1) and sends the
//                      browser back with a code, as Google does.
//   ?step=token (POST) Google's token endpoint: checks the client, the
//                      secret, the redirect address and the PKCE verifier
//                      like Google, and returns an ID token (as_badaud=1 /
//                      as_badnonce=1 at the auth step spoil one claim).
//
// Point the app at it with, in the credentials:
//   'google' => ['client_id' => 'mock-client.apps.googleusercontent.com', 'client_secret' => 'mock-secret',
//                'auth_url' => '.../tools/google_mock.php?step=auth', 'token_url' => '.../tools/google_mock.php?step=token']

declare(strict_types=1);

if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}

const MOCK_CLIENT = 'mock-client.apps.googleusercontent.com';
const MOCK_SECRET = 'mock-secret';

$b64url = static fn(string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$unb64 = static fn(string $s): string => (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
$bad = static function (int $code, string $error): never {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['error' => $error]);
    exit;
};

if (($_GET['step'] ?? '') === 'auth') {
    $q = $_GET;
    $redirect = (string)($q['redirect_uri'] ?? '');
    if (($q['client_id'] ?? '') !== MOCK_CLIENT || $redirect === '' || ($q['response_type'] ?? '') !== 'code'
        || !str_contains((string)($q['scope'] ?? ''), 'openid') || !str_contains((string)($q['scope'] ?? ''), 'email')
        || ($q['code_challenge_method'] ?? '') !== 'S256' || empty($q['code_challenge']) || empty($q['state']) || empty($q['nonce'])) {
        http_response_code(400);
        echo 'bad auth request';
        exit;
    }
    $back = $redirect . (str_contains($redirect, '?') ? '&' : '?');
    if (!empty($q['as_deny'])) {
        header('Location: ' . $back . http_build_query(['error' => 'access_denied', 'state' => $q['state']]));
        exit;
    }
    $code = $b64url(json_encode([
        'email' => (string)($q['as_email'] ?? 'someone@example.com'),
        'sub' => (string)($q['as_sub'] ?? '100000000000000000001'),
        'name' => (string)($q['as_name'] ?? 'Mock Person'),
        'verified' => ($q['as_verified'] ?? '1') !== '0',
        'nonce' => !empty($q['as_badnonce']) ? 'wrong-nonce' : (string)$q['nonce'],
        'aud' => !empty($q['as_badaud']) ? 'someone-else.apps.googleusercontent.com' : MOCK_CLIENT,
        'challenge' => (string)$q['code_challenge'],
        'redirect' => $redirect,
    ]));
    header('Location: ' . $back . http_build_query(['code' => $code, 'state' => $q['state']]));
    exit;
}

if (($_GET['step'] ?? '') === 'token' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $p = $_POST;
    if (($p['grant_type'] ?? '') !== 'authorization_code') $bad(400, 'unsupported_grant_type');
    if (($p['client_id'] ?? '') !== MOCK_CLIENT || ($p['client_secret'] ?? '') !== MOCK_SECRET) $bad(401, 'invalid_client');
    $c = json_decode($unb64((string)($p['code'] ?? '')), true);
    if (!is_array($c)) $bad(400, 'invalid_grant');
    if (($p['redirect_uri'] ?? '') !== $c['redirect']) $bad(400, 'redirect_uri_mismatch');
    if ($b64url(hash('sha256', (string)($p['code_verifier'] ?? ''), true)) !== $c['challenge']) $bad(400, 'invalid_grant');
    $claims = [
        'iss' => 'https://accounts.google.com', 'aud' => $c['aud'], 'sub' => $c['sub'],
        'email' => $c['email'], 'email_verified' => $c['verified'], 'name' => $c['name'],
        'nonce' => $c['nonce'], 'iat' => time(), 'exp' => time() + 3600,
    ];
    header('Content-Type: application/json');
    echo json_encode([
        'access_token' => 'mock-access', 'token_type' => 'Bearer', 'expires_in' => 3599,
        'id_token' => $b64url('{"alg":"RS256","typ":"JWT"}') . '.' . $b64url(json_encode($claims)) . '.' . $b64url('not-checked'),
    ]);
    exit;
}

http_response_code(404);
