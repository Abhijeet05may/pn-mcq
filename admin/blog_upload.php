<?php
/**
 * "Insert a picture" in the blog editor: stores one picture under
 * uploads/blog/ with our own name (Blog::uploadImage, rule 8) and returns
 * its path as JSON for the editor to place in the article.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['ok' => false, 'error' => 'Use the button in the editor.']));
}
csrf_check();

try {
    if (empty($_FILES['picture'])) {
        throw new RuntimeException('Choose a picture first.');
    }
    echo json_encode(['ok' => true, 'path' => Blog::uploadImage($_FILES['picture'])]);
} catch (RuntimeException $e) {
    echo json_encode(['ok' => false, 'error' => error_text($e)]);
}
