<?php
/**
 * Upload a picture for a [[img:...]] marker from an editor. JSON out.
 *
 * From the question editor the picture goes straight into uploads/
 * (questions or solutions). From the import preview it goes into that
 * import's own staging folder, and moves into the bank with the rest of
 * the batch when it is committed. Either way the file name and type are
 * ours, never the browser's.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
header('Content-Type: application/json');

function rich_reply(array $body): never
{
    echo json_encode($body);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
    rich_reply(['ok' => false, 'error' => 'Please reload the page and try again.']);
}
if (empty($_FILES['file']['name']) || ($_FILES['file']['error'] ?? 1) !== UPLOAD_ERR_OK) {
    rich_reply(['ok' => false, 'error' => 'Choose a picture first.']);
}

try {
    if (($_POST['target'] ?? '') === 'import') {
        $token = $_SESSION['bulk_import']['stageToken'] ?? null;
        if (!$token) {
            rich_reply(['ok' => false, 'error' => 'The import is no longer open. Reload the page.']);
        }
        $path = ImageExtractor::replaceStaged($token, $_FILES['file']);
        if ($path === null) {
            rich_reply(['ok' => false, 'error' => 'Saving the picture failed.']);
        }
    } else {
        $path = Question::storeImage($_FILES['file'], ($_POST['kind'] ?? '') === 'solution' ? 'solutions' : 'questions');
    }
    rich_reply(['ok' => true, 'path' => $path, 'url' => image_url($path)]);
} catch (RuntimeException $e) {
    rich_reply(['ok' => false, 'error' => $e->getMessage()]);
}
