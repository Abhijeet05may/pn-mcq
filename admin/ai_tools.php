<?php
/**
 * AI help on the results side: a plain summary of how a batch is
 * doing. Only numbers go to the AI, never names.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
header('Content-Type: application/json');

function aai_reply(array $body): never
{
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
    aai_reply(['ok' => false, 'error' => 'Please reload the page and try again.']);
}
if (!Ai::enabled()) {
    aai_reply(['ok' => false, 'error' => 'The AI assistant is switched off.']);
}

try {
    if (($_POST['action'] ?? '') !== 'batch_summary') {
        aai_reply(['ok' => false, 'error' => 'Unknown request.']);
    }
    $bid  = (int)($_POST['batch_id'] ?? 0);
    // An admin kept to some branches asks about their own batches only (lib/Branch.php).
    $name = Db::value('SELECT b.name FROM batches b WHERE b.id = ?' . Branch::andIn('b'), [$bid]);
    if (!$name) {
        aai_reply(['ok' => false, 'error' => 'That batch has gone.']);
    }
    $totals = Db::one(
        "SELECT COUNT(DISTINCT a.student_id) AS students, COUNT(*) AS tests,
                AVG(CASE WHEN a.max_score > 0 THEN 100 * a.score / a.max_score END) AS avg_pct
           FROM quiz_attempts a JOIN students s ON s.id = a.student_id
          WHERE " . Batch::memberSql('s') . " AND a.status <> 'in_progress' AND a.started_at >= NOW() - INTERVAL 60 DAY",
        [$bid]
    );
    if ((int)$totals['tests'] === 0) {
        aai_reply(['ok' => false, 'error' => 'Nobody in this batch has finished a test in the last 60 days.']);
    }
    $chapters = Db::all(
        "SELECT c.name, COUNT(*) AS attempted, SUM(aa.result = 'correct') AS correct
           FROM attempt_answers aa
           JOIN quiz_attempts a ON a.id = aa.attempt_id
           JOIN students s ON s.id = a.student_id
           JOIN questions q ON q.id = aa.question_id
           JOIN chapters c ON c.id = q.chapter_id
          WHERE " . Batch::memberSql('s') . " AND a.status <> 'in_progress' AND aa.result <> 'unattempted'
            AND a.started_at >= NOW() - INTERVAL 60 DAY
          GROUP BY c.id, c.name
          ORDER BY SUM(aa.result = 'correct') / COUNT(*) ASC
          LIMIT 20",
        [$bid]
    );
    aai_reply(['ok' => true, 'text' => Ai::batchSummary((int)(Auth::user()['id'] ?? 0), (string)$name, $chapters, $totals)]);
} catch (RuntimeException $e) {
    aai_reply(['ok' => false, 'error' => error_text($e)]);
} catch (Throwable $e) {
    error_log('admin AI error: ' . $e->getMessage());
    aai_reply(['ok' => false, 'error' => 'The AI assistant could not answer just now.']);
}
