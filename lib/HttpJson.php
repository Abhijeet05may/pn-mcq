<?php

/**
 * One small HTTPS client for the outside services of Phase 8 (lib/VideoHost.php,
 * lib/Zoom.php, lib/Messaging.php): JSON or a form in, JSON out, a short
 * timeout, and never the body of an error in a message a page could show
 * (a provider's reply can carry a key back). Callers log what they need.
 */

declare(strict_types=1);

final class HttpJson
{
    public const TIMEOUT = 15;

    /** A service's address, or the test's stand-in from INTEG_CRED. */
    public static function base(string $key, string $real): string
    {
        $mock = INTEG_CRED[$key] ?? null;
        return is_string($mock) && $mock !== '' ? rtrim($mock, '/') : $real;
    }

    /**
     * @param array<string,string> $headers name => value
     * @param array|string|null    $body    an array is sent as JSON unless $form
     * @return array{code:int, json:?array, raw:string}
     * @throws RuntimeException when the service cannot be reached
     */
    public static function send(string $method, string $url, array $headers = [], array|string|null $body = null, bool $form = false): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('This server cannot make web requests (curl is missing).');
        }
        $h = [];
        foreach ($headers as $k => $v) {
            $h[] = $k . ': ' . $v;
        }
        $c = curl_init($url);
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => self::TIMEOUT, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_CUSTOMREQUEST => $method];
        if ($body !== null) {
            if (is_array($body)) {
                $body = $form ? http_build_query($body) : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $h[] = 'Content-Type: ' . ($form ? 'application/x-www-form-urlencoded' : 'application/json');
            }
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        $h[] = 'Accept: application/json';
        $opts[CURLOPT_HTTPHEADER] = $h;
        curl_setopt_array($c, $opts);
        $raw = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $err = curl_error($c);
        curl_close($c);
        if ($raw === false) {
            throw new RuntimeException('The service could not be reached' . ($err !== '' ? ' (' . mb_substr($err, 0, 80) . ')' : '') . '.');
        }
        $json = json_decode((string)$raw, true);
        return ['code' => $code, 'json' => is_array($json) ? $json : null, 'raw' => (string)$raw];
    }
}
