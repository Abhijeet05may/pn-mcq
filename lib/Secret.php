<?php

/**
 * A password or key pasted into a super admin page, kept in app_settings
 * encrypted with APP_KEY (AES-256-GCM). APP_KEY lives in the credentials
 * file, so a copy of the database alone, such as a backup download, does
 * not give the secret away. Never logged, never shown back beyond its
 * last four characters.
 */

declare(strict_types=1);

final class Secret
{
    public static function encrypt(string $plain): string
    {
        if (!function_exists('openssl_encrypt')) {
            throw new RuntimeException('This server cannot encrypt the secret (OpenSSL is missing). Put it in the credentials file instead.');
        }
        $iv  = random_bytes(12);
        $tag = '';
        $ct  = openssl_encrypt($plain, 'aes-256-gcm', hash('sha256', APP_KEY, true), OPENSSL_RAW_DATA, $iv, $tag);
        return 'v1:' . base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(string $stored): ?string
    {
        if (!str_starts_with($stored, 'v1:') || !function_exists('openssl_decrypt')) {
            return null;
        }
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', APP_KEY, true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        // A changed APP_KEY makes an old saved secret unreadable; it is
        // then treated as missing rather than sent as rubbish.
        return $plain === false ? null : $plain;
    }

    /** The secret saved under a setting, or null. */
    public static function setting(string $key): ?string
    {
        $stored = get_setting($key);
        return $stored ? self::decrypt($stored) : null;
    }

    /** "…a1b2", so the super admin can tell which one is saved without seeing it. */
    public static function hint(?string $plain): ?string
    {
        return $plain === null || $plain === '' ? null : '…' . substr($plain, -4);
    }
}
