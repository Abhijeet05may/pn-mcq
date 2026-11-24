<?php

/**
 * Sign in with Google, for students: the server-side OAuth 2.0 flow
 * (authorization code with PKCE), so no Google script is ever loaded
 * on our pages.
 *
 *   start()  — remembers a one-time state, nonce and PKCE verifier in the
 *              session and gives the Google address to send the browser to.
 *   finish() — on the way back: checks the state, swaps the code for an
 *              ID token at Google's token endpoint (with our secret), and
 *              checks the token: issuer, audience, expiry, nonce, and
 *              that Google has verified the email.
 *
 * The ID token comes straight from Google's token endpoint over HTTPS in
 * answer to our own authenticated request, which Google's documentation
 * says is enough to trust it without checking its signature. Only
 * openid, email and profile are asked for.
 *
 * What happens to the person (account, new account, guest) is decided
 * in student/google_callback.php, which calls Student like every other
 * way in.
 */

declare(strict_types=1);

final class Google
{
    private const AUTH_URL  = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const ISSUERS   = ['https://accounts.google.com', 'accounts.google.com'];
    private const MAX_AGE   = 600;

    public static function fromCredentials(): bool
    {
        return !empty(GOOGLE_CRED['client_id']);
    }

    public static function clientId(): string
    {
        return trim((string)(self::fromCredentials() ? GOOGLE_CRED['client_id'] : (get_setting('google_client_id') ?? '')));
    }

    public static function clientSecret(): ?string
    {
        $s = self::fromCredentials() ? (string)(GOOGLE_CRED['client_secret'] ?? '') : (string)(Secret::setting('google_client_secret') ?? '');
        return $s !== '' ? $s : null;
    }

    public static function configured(): bool
    {
        return self::clientId() !== '' && self::clientSecret() !== null && function_exists('curl_init');
    }

    /** Is the button shown? Keys present and switched on by the super admin. */
    public static function enabled(): bool
    {
        return self::configured() && get_setting('google_signin') === '1';
    }

    /** The exact address to register in Google Cloud Console. */
    public static function redirectUri(): string
    {
        return public_url('student/google_callback.php');
    }

    /**
     * Begin: the address of Google's sign-in page.
     *
     * @param string $intent 'signin' (any entry page), 'link' (profile) or
     *                       'tutor' (a teacher user's sign-in, migration 083)
     */
    public static function start(string $intent): string
    {
        $verifier = self::b64url(random_bytes(32));
        $_SESSION['google_oauth'] = [
            'state'    => bin2hex(random_bytes(16)),
            'nonce'    => bin2hex(random_bytes(16)),
            'verifier' => $verifier,
            'intent'   => in_array($intent, ['link', 'tutor'], true) ? $intent : 'signin',
            'at'       => time(),
        ];
        $q = [
            'client_id'             => self::clientId(),
            'redirect_uri'          => self::redirectUri(),
            'response_type'         => 'code',
            'scope'                 => 'openid email profile',
            'state'                 => $_SESSION['google_oauth']['state'],
            'nonce'                 => $_SESSION['google_oauth']['nonce'],
            'code_challenge'        => self::b64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'prompt'                => 'select_account',
        ];
        $base = (string)(GOOGLE_CRED['auth_url'] ?? self::AUTH_URL);
        return $base . (str_contains($base, '?') ? '&' : '?') . http_build_query($q);
    }

    /**
     * Back from Google: who signed in.
     *
     * @param array $query the callback's $_GET
     * @return array{sub:string,email:string,name:string,intent:string}
     * @throws RuntimeException with a message safe to show the student
     */
    public static function finish(array $query): array
    {
        $s = $_SESSION['google_oauth'] ?? null;
        unset($_SESSION['google_oauth']);   // one use, whatever happens next
        if (!is_array($s) || !is_string($query['state'] ?? null)
            || !hash_equals((string)$s['state'], (string)$query['state']) || time() - (int)$s['at'] > self::MAX_AGE) {
            throw new RuntimeException('That Google sign-in had expired. Please try again.');
        }
        if (isset($query['error'])) {
            throw new RuntimeException($query['error'] === 'access_denied'
                ? 'Google sign-in was cancelled.'
                : 'Google could not sign you in just now. Please try again.');
        }
        $code = (string)($query['code'] ?? '');
        if ($code === '' || !self::configured()) {
            throw new RuntimeException('Google could not sign you in just now. Please try again.');
        }

        $token = self::post((string)(GOOGLE_CRED['token_url'] ?? self::TOKEN_URL), [
            'code'          => $code,
            'client_id'     => self::clientId(),
            'client_secret' => (string)self::clientSecret(),
            'redirect_uri'  => self::redirectUri(),
            'grant_type'    => 'authorization_code',
            'code_verifier' => (string)$s['verifier'],
        ]);
        $claims = self::claims((string)($token['id_token'] ?? ''));

        $email = mb_strtolower(trim((string)($claims['email'] ?? '')));
        $ok = in_array($claims['iss'] ?? '', self::ISSUERS, true)
            && ($claims['aud'] ?? '') === self::clientId()
            && (int)($claims['exp'] ?? 0) > time() - 60
            && hash_equals((string)$s['nonce'], (string)($claims['nonce'] ?? ''))
            && preg_match('/^[0-9A-Za-z_-]{1,64}$/', (string)($claims['sub'] ?? ''));
        if (!$ok) {
            error_log('Google sign-in: ID token failed a check.');
            throw new RuntimeException('Google could not sign you in just now. Please try again.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || ($claims['email_verified'] ?? false) !== true && ($claims['email_verified'] ?? '') !== 'true') {
            throw new RuntimeException('This Google account has no confirmed email address, so it cannot be used here.');
        }
        $name = trim((string)($claims['name'] ?? ''));
        return [
            'sub'    => (string)$claims['sub'],
            'email'  => $email,
            'name'   => mb_substr($name !== '' ? $name : strstr($email, '@', true), 0, 120),
            'intent' => (string)$s['intent'],
        ];
    }

    // ---- inside ---------------------------------------------------------

    /** @throws RuntimeException */
    private static function post(string $url, array $fields): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        $json = is_string($body) ? json_decode($body, true) : null;
        if ($code !== 200 || !is_array($json)) {
            // Google's error names the problem (redirect_uri_mismatch,
            // invalid_client) and never echoes the secret.
            error_log('Google sign-in: token request failed, HTTP ' . $code . ' ' . ($err !== '' ? $err : substr((string)$body, 0, 300)));
            throw new RuntimeException('Google could not sign you in just now. Please try again.');
        }
        return $json;
    }

    private static function claims(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return [];
        }
        $json = base64_decode(strtr($parts[1], '-_', '+/') . str_repeat('=', (4 - strlen($parts[1]) % 4) % 4), true);
        $c = $json === false ? null : json_decode($json, true);
        return is_array($c) ? $c : [];
    }

    private static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
