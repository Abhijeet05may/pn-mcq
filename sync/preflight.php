<?php

declare(strict_types=1);

require_once __DIR__ . '/lib_sync.php';

header('Content-Type: application/json');

$rawPayload = file_get_contents('php://input');
sync_verify_signature($rawPayload);

$payload = json_decode($rawPayload, true);
if (!$payload) {
    http_response_code(400);
    exit(json_encode(['error' => 'Invalid JSON payload.']));
}

$chapterName = (string)($payload['chapter_name'] ?? '');
$category    = (string)($payload['category'] ?? '');
$fingerprints = $payload['fingerprints'] ?? [];

if ($chapterName === '' || $category === '') {
    http_response_code(400);
    exit(json_encode(['error' => 'Chapter name and category required.']));
}

$chapterId = Db::value('SELECT id FROM chapters WHERE name = ? AND category = ?', [$chapterName, $category]);

$existing = [];
if ($chapterId) {
    if ($fingerprints !== []) {
        $inClause = implode(',', array_fill(0, count($fingerprints), '?'));
        $params = array_merge([$chapterId], $fingerprints);
        $rows = Db::all("SELECT fingerprint FROM questions WHERE chapter_id = ? AND fingerprint IN ($inClause)", $params);
        foreach ($rows as $r) {
            $existing[] = $r['fingerprint'];
        }
    }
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

$postMaxSize = return_bytes(ini_get('post_max_size') ?: '8M');

echo json_encode([
    'existing' => $existing,
    'chapter_exists' => (bool)$chapterId,
    'post_max_size' => $postMaxSize,
]);
