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

if ($chapterName === '' || $category === '') {
    http_response_code(400);
    exit(json_encode(['error' => 'Chapter name and category required.']));
}

$chapterId = Db::value('SELECT id FROM chapters WHERE name = ? AND category = ?', [$chapterName, $category]);

$count = 0;
$fingerprints = [];

if ($chapterId) {
    $count = (int)Db::value('SELECT count(*) FROM questions WHERE chapter_id = ?', [$chapterId]);
    $rows = Db::all('SELECT fingerprint FROM questions WHERE chapter_id = ?', [$chapterId]);
    foreach ($rows as $r) {
        $fingerprints[] = $r['fingerprint'];
    }
}

echo json_encode([
    'count' => $count,
    'fingerprints' => $fingerprints,
]);
