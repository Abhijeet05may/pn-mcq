<?php

/**
 * Sign-in codes by SMS.
 *
 * Not connected yet: every Indian provider needs DLT registration (a
 * sender id and an approved message template) before it will deliver,
 * and the owner has not chosen one. Until then configured() is false,
 * every page offers email only, and nothing here is ever called.
 *
 * To connect one, add its request to sendCode() and its settings to
 * super/signin.php; Otp needs no change.
 */

declare(strict_types=1);

final class Sms
{
    public static function configured(): bool
    {
        return false;
    }

    /** @throws RuntimeException */
    public static function sendCode(string $phone, string $code): void
    {
        throw new RuntimeException('No SMS provider is set up.');
    }
}
