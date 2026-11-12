<?php

/**
 * What a student may type into their own details, checked on the server
 * (assets/js/inputs.js stops the same characters in the browser, but a
 * request can come from anywhere, so this is the rule).
 *
 *   name     letters of any script, and spaces; no digits or symbols
 *   phone    an Indian mobile: exactly ten digits, starting 6 to 9
 *   email    an ordinary address: letters, digits and . _ % + - before @
 *   password eight to 72 characters, typed twice the same
 *
 * Each returns the cleaned value or throws a RuntimeException whose
 * message is written for the student.
 */

declare(strict_types=1);

final class Validate
{
    public const NAME_MAX     = 80;
    public const PASSWORD_MIN = 8;
    // bcrypt reads no further than 72 bytes.
    public const PASSWORD_MAX = 72;

    /** @throws RuntimeException */
    public static function name(string $s): string
    {
        $s = trim((string)preg_replace('/\s+/u', ' ', $s));
        if ($s === '') {
            throw new RuntimeException('Please enter your name.');
        }
        // \p{M} keeps the vowel signs of Hindi and other scripts.
        if (!preg_match('/^[\p{L}\p{M} ]+$/u', $s)) {
            throw new RuntimeException('Use letters and spaces only in your name, no numbers or symbols.');
        }
        if (mb_strlen($s) < 2 || mb_strlen($s) > self::NAME_MAX) {
            throw new RuntimeException('Your name should be between 2 and ' . self::NAME_MAX . ' letters.');
        }
        return $s;
    }

    /**
     * @return string|null the ten digits, or null when empty and not required
     * @throws RuntimeException
     */
    public static function phone(string $s, bool $required = false): ?string
    {
        $s = trim($s);
        if ($s === '') {
            if ($required) {
                throw new RuntimeException('Please enter your mobile number.');
            }
            return null;
        }
        if (!preg_match('/^\d+$/', $s)) {
            throw new RuntimeException('Use digits only in the mobile number.');
        }
        if (strlen($s) !== 10) {
            throw new RuntimeException(strlen($s) < 10 ? 'The mobile number needs all 10 digits.' : 'The mobile number has more than 10 digits.');
        }
        if (!preg_match('/^[6-9]/', $s)) {
            throw new RuntimeException('An Indian mobile number starts with 6, 7, 8 or 9.');
        }
        return $s;
    }

    /**
     * @return string|null the address in lower case, or null when empty and not required
     * @throws RuntimeException
     */
    public static function email(string $s, bool $required = true): ?string
    {
        $s = mb_strtolower(trim($s));
        if ($s === '') {
            if ($required) {
                throw new RuntimeException('Please enter your email address.');
            }
            return null;
        }
        if (strlen($s) > 160
            || !preg_match('/^[a-z0-9._%+-]+@[a-z0-9-]+(\.[a-z0-9-]+)*\.[a-z]{2,}$/', $s)
            || str_contains($s, '..') || str_starts_with($s, '.') || str_contains($s, '.@')
            || !filter_var($s, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('That email address does not look right. Check it, for example name@gmail.com.');
        }
        return $s;
    }

    /** @throws RuntimeException */
    public static function password(string $password, string $confirm): string
    {
        $len = strlen($password);
        if ($len < self::PASSWORD_MIN) {
            throw new RuntimeException('Choose a password of at least ' . self::PASSWORD_MIN . ' characters.');
        }
        if ($len > self::PASSWORD_MAX) {
            throw new RuntimeException('A password can be at most ' . self::PASSWORD_MAX . ' characters.');
        }
        if (!hash_equals($password, $confirm)) {
            throw new RuntimeException('The two passwords are not the same.');
        }
        return $password;
    }

    /**
     * Run one check and file its message under $key.
     *
     * @param array<string,string> $errors
     */
    public static function collect(array &$errors, string $key, callable $check): mixed
    {
        try {
            return $check();
        } catch (RuntimeException $e) {
            $errors[$key] = $e->getMessage();
            return null;
        }
    }
}
