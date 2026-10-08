<?php

/**
 * Shared front door for the three publish endpoints.
 *
 * The request is an ordinary form post with three fields:
 *
 *     payload   JSON
 *     ts        Unix time the sender signed at
 *     sig       HMAC-SHA256 of ts + "\n" + payload, keyed by sync_secret
 *
 * A form post rather than a raw JSON body because receive.php also
 * carries image files, and keeping one shape for all three endpoints
 * means qbank/publish_api.php signs in exactly one way.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

/** How old a signed request may be, and how far ahead its clock may run. */
const SYNC_MAX_AGE  = 300;
const SYNC_MAX_SKEW = 60;

function sync_fail(int $status, string $message): never
{
    http_response_code($status);
    exit(json_encode(['error' => $message]));
}

/**
 * Check the signature and hand back the decoded payload.
 * Nothing touches the database before this returns.
 */
function sync_read_request(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        sync_fail(405, 'Method not allowed.');
    }

    if (empty(SYNC_SECRET)) {
        sync_fail(500, 'SYNC_SECRET is not configured on the server.');
    }

    $payload   = (string)($_POST['payload'] ?? '');
    $timestamp = (string)($_POST['ts'] ?? '');
    $signature = (string)($_POST['sig'] ?? '');

    if ($payload === '' || $timestamp === '' || $signature === '') {
        sync_fail(401, 'Not authorised.');
    }

    // A little slack for a sender whose clock runs ahead. Without it a
    // laptop one second fast is refused every time.
    $age = time() - (int)$timestamp;
    if (!ctype_digit($timestamp) || $age < -SYNC_MAX_SKEW || $age > SYNC_MAX_AGE) {
        sync_fail(401, 'Not authorised.');
    }

    $expected = hash_hmac('sha256', $timestamp . "\n" . $payload, (string)SYNC_SECRET);
    if (!hash_equals($expected, $signature)) {
        sync_fail(401, 'Not authorised.');
    }

    if (!sync_first_use($signature)) {
        sync_fail(401, 'Not authorised.');
    }

    $data = json_decode($payload, true);
    if (!is_array($data)) {
        sync_fail(400, 'Invalid JSON payload.');
    }
    return $data;
}

/**
 * True the first time a signature is seen, false on a replay.
 *
 * A valid signed request copied off the wire stays valid for five
 * minutes. Remembering each signature for that long is what stops it
 * being sent a second time. One empty file per signature: fopen 'x'
 * creates it or fails, in one step, so two copies arriving together
 * cannot both win. No table, so nothing to migrate on the live side.
 */
function sync_first_use(string $signature): bool
{
    if (!preg_match('/^[0-9a-f]{64}$/', $signature)) {
        return false;
    }

    $dir = UPLOAD_DIR . '/temp/sync_seen';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        sync_fail(500, 'The server cannot record requests (uploads/temp is not writable).');
    }

    foreach (glob($dir . '/*') ?: [] as $old) {
        if (@filemtime($old) < time() - (SYNC_MAX_AGE + SYNC_MAX_SKEW)) {
            @unlink($old);
        }
    }

    $handle = @fopen($dir . '/' . $signature, 'x');
    if ($handle === false) {
        // Already there is a replay. Anything else is a folder we
        // cannot write to, and that must not pass as "first use".
        if (is_file($dir . '/' . $signature)) {
            return false;
        }
        sync_fail(500, 'The server cannot record requests (uploads/temp is not writable).');
    }
    fclose($handle);
    return true;
}

/** The chapter a payload names, or null when it is not on this server yet. */
function sync_chapter(array $payload): ?array
{
    $name     = trim((string)($payload['chapter_name'] ?? ''));
    $category = trim((string)($payload['category'] ?? ''));

    if ($name === '' || $category === '') {
        sync_fail(400, 'Chapter name and category required.');
    }

    return Db::one(
        'SELECT id, name, category, is_visible FROM chapters WHERE name = ? AND category = ?',
        [$name, $category]
    );
}
