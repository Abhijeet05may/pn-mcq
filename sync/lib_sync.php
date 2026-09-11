<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

function sync_verify_signature(string $payload): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit(json_encode(['error' => 'Method Not Allowed']));
    }

    if (empty(SYNC_SECRET)) {
        http_response_code(500);
        exit(json_encode(['error' => 'SYNC_SECRET is not configured on the server.']));
    }

    $signature = $_SERVER['HTTP_X_SIGNATURE'] ?? '';
    $timestamp = $_SERVER['HTTP_X_TIMESTAMP'] ?? '';

    if (!$signature || !$timestamp) {
        http_response_code(401);
        exit(json_encode(['error' => 'Missing signature or timestamp.']));
    }

    $timeDiff = time() - (int)$timestamp;
    if ($timeDiff < 0 || $timeDiff > 300) {
        http_response_code(401);
        exit(json_encode(['error' => 'Request expired or timestamp invalid.']));
    }

    $expected = hash_hmac('sha256', $payload . $timestamp, SYNC_SECRET);

    if (!hash_equals($expected, $signature)) {
        http_response_code(401);
        exit(json_encode(['error' => 'Invalid signature.']));
    }
}
