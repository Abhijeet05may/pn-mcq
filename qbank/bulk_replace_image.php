<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
Auth::require(AREA_QBANK);

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['error' => 'POST required']);
    exit;
}

if (!csrf_verify($_POST['csrf_token'] ?? '')) {
    echo json_encode(['error' => 'Invalid CSRF token']);
    exit;
}

$index = (int)($_POST['index'] ?? -1);
$type = $_POST['type'] ?? 'image'; // 'image' or 'solution_image'

if (!isset($_SESSION['bulk_import']['questions'][$index])) {
    echo json_encode(['error' => 'Question not found in session']);
    exit;
}

if (empty($_FILES['file']['name']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['error' => 'No valid file uploaded']);
    exit;
}

$stageToken = $_SESSION['bulk_import']['stageToken'];
$stageDir = UPLOAD_DIR . '/temp/' . $stageToken;

if (!is_dir($stageDir)) {
    @mkdir($stageDir, 0755, true);
}

$ext = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
if (!in_array($ext, ALLOWED_IMAGE_EXT, true)) {
    echo json_encode(['error' => 'Only ' . implode(', ', ALLOWED_IMAGE_EXT) . ' allowed']);
    exit;
}

// Verify it's a real image
$check = @getimagesize($_FILES['file']['tmp_name']);
if ($check === false) {
    echo json_encode(['error' => 'File is not a valid image']);
    exit;
}

$name = bin2hex(random_bytes(8)) . '.' . $ext;
$dest = $stageDir . '/' . $name;

if (!move_uploaded_file($_FILES['file']['tmp_name'], $dest)) {
    echo json_encode(['error' => 'Failed to save file']);
    exit;
}

$relPath = 'uploads/temp/' . $stageToken . '/' . $name;

// Update session
if ($type === 'solution_image') {
    $_SESSION['bulk_import']['questions'][$index]['solution_image'] = $relPath;
    // Clear issues related to solution figure
    $_SESSION['bulk_import']['questions'][$index]['issues'] = array_filter(
        $_SESSION['bulk_import']['questions'][$index]['issues'] ?? [],
        fn($i) => !str_contains($i, 'Solution figure:')
    );
} else {
    $_SESSION['bulk_import']['questions'][$index]['image'] = $relPath;
    // Clear issues related to question figure
    $_SESSION['bulk_import']['questions'][$index]['issues'] = array_filter(
        $_SESSION['bulk_import']['questions'][$index]['issues'] ?? [],
        fn($i) => !str_contains($i, 'figure') && !str_contains($i, 'picture')
    );
}

echo json_encode([
    'success' => true,
    'url' => url($relPath) . '?t=' . time()
]);
