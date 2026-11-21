<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed');
}

csrf_check();

$id = (int)($_POST['id'] ?? 0);

if ($id > 0) {
    // Photos of written answers (migration 053): their rows go with the paper, the files here.
    TeacherTest::eraseAttempt($id);
    Db::run('DELETE FROM attempt_answers WHERE attempt_id = ?', [$id]);
    Db::run('DELETE FROM attempt_questions WHERE attempt_id = ?', [$id]);
    // A guest's link to this paper has nothing left to open.
    Db::run('DELETE FROM result_links WHERE attempt_id = ?', [$id]);
    Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$id]);
    flash('Attempt deleted successfully.', 'success');
}

redirect('admin/attempts.php');
