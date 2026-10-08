<?php

declare(strict_types=1);

require_once __DIR__ . '/lib_sync.php';

header('Content-Type: application/json');

$payloadRaw = (string)($_POST['payload'] ?? '');

sync_verify_signature($payloadRaw);

if ($payloadRaw === '') {
    http_response_code(400);
    exit(json_encode(['error' => 'Missing payload.']));
}

$payload = json_decode($payloadRaw, true);
if (!$payload) {
    http_response_code(400);
    exit(json_encode(['error' => 'Invalid JSON payload.']));
}

$chapterName = (string)($payload['chapter_name'] ?? '');
$category    = (string)($payload['category'] ?? '');
$questions   = $payload['questions'] ?? [];

if ($chapterName === '' || $category === '') {
    http_response_code(400);
    exit(json_encode(['error' => 'Chapter name and category required.']));
}

try {
    Db::pdo()->beginTransaction();

    $chapterId = Db::value('SELECT id FROM chapters WHERE name = ? AND category = ?', [$chapterName, $category]);
    if (!$chapterId) {
        $chapterId = Db::insert('chapters', [
            'name' => $chapterName,
            'category' => $category,
            'is_visible' => 0, // Safe default for new chapter published remotely
        ]);
    }

    $successCount = 0;
    $skippedCount = 0;
    $errors = [];

    foreach ($questions as $idx => $q) {
        $fingerprint = (string)($q['fingerprint'] ?? '');
        if ($fingerprint === '') {
            $errors[$idx] = "Missing fingerprint.";
            continue;
        }

        // Check duplicate
        $exists = Db::value('SELECT 1 FROM questions WHERE chapter_id = ? AND fingerprint = ?', [$chapterId, $fingerprint]);
        if ($exists) {
            $skippedCount++;
            continue;
        }

        $q['chapter_id'] = $chapterId;
        $q['category'] = $category;

        // Map files specifically for this question based on its payload metadata
        // Sender needs to name files uniquely like 'q_0_image', 'q_0_option1_image' etc.
        $mappedFiles = [];
        $imgFields = ['image', 'solution_image', 'option1_image', 'option2_image', 'option3_image', 'option4_image', 'option5_image', 'option6_image'];
        foreach ($imgFields as $f) {
            $fileKey = "q_{$idx}_{$f}";
            if (isset($_FILES[$fileKey])) {
                $mappedFiles[$f] = $_FILES[$fileKey];
            }
        }

        $valErrors = Question::validate($q, $mappedFiles);
        if ($valErrors !== []) {
            $errors[$idx] = implode(" ", $valErrors);
            continue;
        }

        Question::save($q, $mappedFiles);
        $successCount++;
    }

    Db::pdo()->commit();
    echo json_encode([
        'success_count' => $successCount,
        'skipped_count' => $skippedCount,
        'errors' => $errors,
    ]);

} catch (Throwable $e) {
    if (Db::pdo()->inTransaction()) {
        Db::pdo()->rollBack();
    }
    error_log((string)$e);
    http_response_code(500);
    echo json_encode(['error' => 'Server error: ' . $e->getMessage()]);
}
