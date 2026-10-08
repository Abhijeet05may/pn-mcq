<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
Auth::require(AREA_QBANK);

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['error' => 'POST required']);
    exit;
}

if (!hash_equals(csrf_token(), (string)($_POST['csrf_token'] ?? ''))) {
    echo json_encode(['error' => 'Invalid CSRF token']);
    exit;
}

$index = (int)($_POST['index'] ?? -1);
$type = $_POST['type'] ?? 'image'; // 'image' or 'solution_image'

// Checked before anything is read or written with it: $type picks the
// session field whose old file gets deleted, and decides where the
// upload is recorded. Checking afterwards left the file staged and
// orphaned whenever the name was wrong.
$validTypes = ['image', 'solution_image', 'option1_image', 'option2_image', 'option3_image', 'option4_image', 'option5_image', 'option6_image'];
if (!in_array($type, $validTypes, true)) {
    echo json_encode(['error' => 'Invalid image type']);
    exit;
}

if (!isset($_SESSION['bulk_import']['questions'][$index])) {
    echo json_encode(['error' => 'Question not found in session']);
    exit;
}

if (empty($_FILES['file']['name']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['error' => 'No valid file uploaded']);
    exit;
}

require_once __DIR__ . '/../lib/ImageExtractor.php';

$stageToken = $_SESSION['bulk_import']['stageToken'];
$oldPath = $_SESSION['bulk_import']['questions'][$index][$type] ?? null;

try {
    $relPath = ImageExtractor::replaceStaged($stageToken, $_FILES['file'], $oldPath);
    if ($relPath === null) {
        echo json_encode(['error' => 'Failed to save file']);
        exit;
    }
} catch (Exception $e) {
    echo json_encode(['error' => $e->getMessage()]);
    exit;
}

// Update session
$_SESSION['bulk_import']['questions'][$index][$type] = $relPath;

if ($type === 'solution_image') {
    $_SESSION['bulk_import']['questions'][$index]['issues'] = array_filter(
        $_SESSION['bulk_import']['questions'][$index]['issues'] ?? [],
        fn($i) => !str_contains($i, 'Solution figure') && !str_contains($i, 'answer key has more than one picture')
    );
    $_SESSION['bulk_import']['questions'][$index]['notes'] = array_filter(
        $_SESSION['bulk_import']['questions'][$index]['notes'] ?? [],
        fn($i) => !str_contains($i, 'Solution figure') && !str_contains($i, 'answer key has more than one picture')
    );
} elseif ($type === 'image') {
    $_SESSION['bulk_import']['questions'][$index]['issues'] = array_filter(
        $_SESSION['bulk_import']['questions'][$index]['issues'] ?? [],
        fn($i) => !str_contains($i, 'Question figure') && !str_contains($i, 'More than one picture on the question')
    );
    $_SESSION['bulk_import']['questions'][$index]['notes'] = array_filter(
        $_SESSION['bulk_import']['questions'][$index]['notes'] ?? [],
        fn($i) => !str_contains($i, 'Question figure') && !str_contains($i, 'More than one picture on the question')
    );
}

echo json_encode([
    'success' => true,
    'url' => url($relPath) . '?t=' . time()
]);
