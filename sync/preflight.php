<?php

/**
 * Before a publish: which of these questions does this server already
 * have, which have changed, which would be hidden, and how much can one
 * request carry? Reads only; nothing is written until receive.php.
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

// Each question by its origin: new, changed, same or a duplicate of one
// already here (PublishSync::match()), and how many this chapter would hide.
$status = [];
$present = [];
foreach ((array)($payload['items'] ?? []) as $item) {
    if (!is_array($item) || empty($item['id'])) {
        continue;
    }
    $present[] = (int)$item['id'];
    $status[(int)$item['id']] = PublishSync::match($chapter ? (int)$chapter['id'] : 0, $item)[0];
}

echo json_encode([
    'protocol'       => PublishSync::PROTOCOL,
    'existing'       => $existing,
    'status'         => (object)$status,
    'to_hide'        => $chapter && isset($payload['items']) ? PublishSync::hideMissing((int)$chapter['id'], $present, true) : 0,
    'chapter_exists' => (bool)$chapter,
    'post_max_size'  => return_bytes(ini_get('post_max_size') ?: '8M'),
    // How many files one request here can carry. A batch built only by
    // question count can carry far more pictures than this without
    // anyone noticing; PHP drops the rest past it with no error at all,
    // and a marker whose file never arrived fails with a flat "A
    // picture inside the text did not arrive."
    'max_file_uploads' => (int)(ini_get('max_file_uploads') ?: 20),
]);
