<?php

/**
 * Before a publish: which of these questions does this server already
 * have, and how much can one request carry?
 */

declare(strict_types=1);

require_once __DIR__ . '/lib_sync.php';

header('Content-Type: application/json');

$payload = sync_read_request();
$chapter = sync_chapter($payload);

$fingerprints = array_values(array_filter(
    (array)($payload['fingerprints'] ?? []),
    static fn($fp): bool => is_string($fp) && $fp !== ''
));

$existing = [];
if ($chapter && $fingerprints !== []) {
    $inClause = implode(',', array_fill(0, count($fingerprints), '?'));
    $rows = Db::all(
        "SELECT DISTINCT fingerprint FROM questions WHERE chapter_id = ? AND fingerprint IN ($inClause)",
        array_merge([(int)$chapter['id']], $fingerprints)
    );
    $existing = array_column($rows, 'fingerprint');
}

// Convert ini post_max_size (e.g. "8M") to bytes.
function return_bytes(string $val): int {
    $val = trim($val);
    if ($val === '') return 0;
    $last = strtolower($val[strlen($val) - 1]);
    $val = (int)$val;
    switch ($last) {
        case 'g': $val *= 1024;
        case 'm': $val *= 1024;
        case 'k': $val *= 1024;
    }
    return $val;
}

echo json_encode([
    'existing'       => $existing,
    'chapter_exists' => (bool)$chapter,
    'post_max_size'  => return_bytes(ini_get('post_max_size') ?: '8M'),
]);
