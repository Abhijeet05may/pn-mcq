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

/**
 * Drop the warnings that were about the figure which has just been
 * replaced or removed. Left in, they keep the question marked "needs a
 * look" for a problem that is no longer there.
 *
 * The importer writes a question figure's note as it stands and
 * prefixes a solution figure's with "Solution figure:", which is what
 * tells the two apart here.
 */
function clear_figure_notes(int $index, string $type): void
{
    $aboutFigure = static function (string $line): bool {
        return str_contains($line, 'drawing, which browsers cannot display')
            || str_contains($line, 'Converted from')
            || str_contains($line, 'missing from disk');
    };
    $isSolutionLine = static fn(string $line): bool =>
        str_starts_with($line, 'Solution figure')
        || str_contains($line, 'answer key has more than one picture')
        || str_contains($line, 'More than one picture on the solution');

    $keep = match ($type) {
        'solution_image' => static fn($line): bool => !$isSolutionLine((string)$line),
        'image' => static fn($line): bool => $isSolutionLine((string)$line)
            || !(
                $aboutFigure((string)$line)
                || str_contains((string)$line, 'Question figure')
                || str_contains((string)$line, 'More than one picture on the question')
            ),
        default => static fn($line): bool => true,
    };

    foreach (['issues', 'notes'] as $list) {
        $_SESSION['bulk_import']['questions'][$index][$list] = array_values(array_filter(
            $_SESSION['bulk_import']['questions'][$index][$list] ?? [],
            $keep
        ));
    }
}

$oldPath = $_SESSION['bulk_import']['questions'][$index][$type] ?? null;

// ---- take the figure off ---------------------------------------------
//
// The path comes out of the session, never from the request, and only a
// file still in staging is deleted. Nothing has reached the question
// bank at this point, so there is nothing else to undo.
if (($_POST['action'] ?? '') === 'remove') {
    if (is_string($oldPath) && $oldPath !== '') {
        $rel = ltrim($oldPath, '/');
        if (str_starts_with($rel, 'uploads/temp/') && !str_contains($rel, '..')) {
            @unlink(APP_ROOT . '/' . $rel);
        }
    }

    $_SESSION['bulk_import']['questions'][$index][$type] = null;
    clear_figure_notes($index, $type);

    echo json_encode(['success' => true]);
    exit;
}

// ---- put a new one in its place ----------------------------------------

if (empty($_FILES['file']['name']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['error' => 'No valid file uploaded']);
    exit;
}

require_once __DIR__ . '/../lib/ImageExtractor.php';

$stageToken = $_SESSION['bulk_import']['stageToken'];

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
clear_figure_notes($index, $type);

echo json_encode([
    'success' => true,
    'url' => url($relPath) . '?t=' . time()
]);
