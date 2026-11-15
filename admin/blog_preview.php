<?php
/**
 * The Preview tab in the blog editor: the article as readers will see it,
 * drawn by Blog::render() (the only way a body is ever printed), JSON.
 * Saves nothing.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['ok' => false, 'error' => 'Use the Preview tab in the editor.']));
}
csrf_check();

$body = str_replace("\r\n", "\n", mb_substr((string)($_POST['body'] ?? ''), 0, 200000));
echo json_encode([
    'ok'      => true,
    'html'    => Blog::render($body),
    'minutes' => Blog::minutes($body),
]);
