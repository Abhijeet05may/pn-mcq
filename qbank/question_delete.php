<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Question.php';

Auth::require(AREA_QBANK);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('POST required');
}

csrf_check();

$id = (int)($_POST['id'] ?? 0);
$listUrl = ($_POST['list'] ?? '') === 'ai' ? 'qbank/ai_questions.php' : 'qbank/questions.php';
if ($id <= 0) {
    flash('Invalid question ID.', 'error');
    redirect($listUrl);
}

try {
    Question::delete($id, Auth::user()['name'] ?? null);
    flash('Question moved to the recycle bin.', 'success');
} catch (RuntimeException $e) {
    flash($e->getMessage(), 'error');
} catch (Exception $e) {
    flash('Could not delete question: ' . $e->getMessage(), 'error');
}

redirect($listUrl);
