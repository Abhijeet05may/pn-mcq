<?php
// The headers every page sends (config/config.php): no framing by other
// sites, no content sniffing, a referrer policy, no PHP version; HSTS
// only over HTTPS, so not here. Also that the old debug page is gone.
// Reads only; changes nothing.
//
//     php tools/test_security_headers.php

declare(strict_types=1);

const BASE = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}

/** @return array{code:int, headers:array<string,string>} lower-case names */
function head_of(string $p): array
{
    $headers = [];
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => 1,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    return ['code' => $code, 'headers' => $headers];
}

// A public page, a staff sign-in, the super admin's sign-in, a student page.
foreach (['', 'login.php', 'super/login.php', 'student/info.php', 'qbank/questions.php'] as $p) {
    $r = head_of($p);
    $h = $r['headers'];
    $at = '/' . $p;
    check("$at answers", $r['code'] > 0 && $r['code'] < 500, 'status ' . $r['code']);
    check("$at may not be framed by another site", ($h['x-frame-options'] ?? '') === 'SAMEORIGIN', $h['x-frame-options'] ?? 'missing');
    check("$at says nosniff", ($h['x-content-type-options'] ?? '') === 'nosniff');
    check("$at has a referrer policy", ($h['referrer-policy'] ?? '') === 'strict-origin-when-cross-origin');
    check("$at does not name the PHP version", !isset($h['x-powered-by']), $h['x-powered-by'] ?? '');
    check("$at sends no HSTS over plain HTTP", !isset($h['strict-transport-security']));
}

check('the old debug page is gone from the code', !is_file(__DIR__ . '/../qbank/chapter_probe.php'));
check('and answers 404', head_of('qbank/chapter_probe.php')['code'] === 404);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
