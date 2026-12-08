<?php
/**
 * The student's AI helpers, called from the result, progress and
 * notebook pages. JSON in, JSON out.
 *
 * Signed-in students only (the daily limit is per account), never for
 * a paper still open, and only where the institute shows results:
 * every helper here talks about the correct answer.
 */
require_once __DIR__ . '/../config/config.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function ai_reply(array $body): never
{
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string)($_POST['csrf_token'] ?? ''))) {
    ai_reply(['ok' => false, 'error' => 'Please reload the page and try again.']);
}
if (empty($_SESSION['student']) || !Student::refresh() || Student::id() === null) {
    ai_reply(['ok' => false, 'error' => 'Sign in to use the AI helper.']);
}
if (!Ai::enabled()) {
    ai_reply(['ok' => false, 'error' => 'The AI helper is switched off.']);
}
if (!Ai::forStudent(Student::id())) {
    ai_reply(['ok' => false, 'error' => Access::why('The AI teacher is')]);
}
if (get_setting('show_result_to_student') !== '1') {
    ai_reply(['ok' => false, 'error' => 'Not available while results are hidden.']);
}

$studentId = Student::id();
$action    = (string)($_POST['action'] ?? '');

/**
 * The attempt, if it is this student's, finished, and its result shown. A
 * class test's result waits for its teacher (Attempt::resultShown()); until
 * then no helper may talk about its answers, or a student who handed in
 * early could pass them to those still sitting it.
 */
function own_closed_attempt(int $studentId, int $attemptId): array
{
    $a = Attempt::find($attemptId);
    if (!$a || (int)$a['student_id'] !== $studentId || $a['status'] === 'in_progress' || !Attempt::resultShown($a)) {
        ai_reply(['ok' => false, 'error' => 'That test is not available.']);
    }
    return $a;
}

try {
    switch ($action) {
        case 'explain':
            $a   = own_closed_attempt($studentId, (int)($_POST['attempt_id'] ?? 0));
            $qid = (int)($_POST['question_id'] ?? 0);
            if (!Db::value('SELECT 1 FROM attempt_questions WHERE attempt_id = ? AND question_id = ?', [(int)$a['id'], $qid])) {
                ai_reply(['ok' => false, 'error' => 'That question is not in this test.']);
            }
            $given = Db::value('SELECT answer_value FROM attempt_answers WHERE attempt_id = ? AND question_id = ?', [(int)$a['id'], $qid]);
            ai_reply(['ok' => true, 'text' => Ai::explain($studentId, $qid, $given === false ? null : $given)]);

        case 'explain_flag':
            // The explanation is found from the student's own answer on their
            // own paper, never from an id the browser sends.
            $a   = own_closed_attempt($studentId, (int)($_POST['attempt_id'] ?? 0));
            $qid = (int)($_POST['question_id'] ?? 0);
            if (!Db::value('SELECT 1 FROM attempt_questions WHERE attempt_id = ? AND question_id = ?', [(int)$a['id'], $qid])) {
                ai_reply(['ok' => false, 'error' => 'That question is not in this test.']);
            }
            $given = Db::value('SELECT answer_value FROM attempt_answers WHERE attempt_id = ? AND question_id = ?', [(int)$a['id'], $qid]);
            ai_reply(['ok' => true, 'text' => Ai::flagExplain($studentId, $qid, $given === false ? null : $given)]);

        case 'summary':
            $a = own_closed_attempt($studentId, (int)($_POST['attempt_id'] ?? 0));
            $qs = Attempt::questions((int)$a['id'], true);
            $report = Attempt::report($a, $qs, Attempt::answers((int)$a['id'], true));
            ai_reply(['ok' => true, 'text' => Ai::testSummary($studentId, $a, $report)]);

        case 'plan':
            ai_reply(['ok' => true, 'text' => Ai::studyPlan($studentId)]);

        case 'similar':
            $qid = (int)($_POST['question_id'] ?? 0);
            if (!Notebook::hasMet($studentId, $qid)) {
                ai_reply(['ok' => false, 'error' => 'That question is not available.']);
            }
            $id = Ai::similarQuestion($studentId, $qid);
            $p  = json_decode((string)Db::value('SELECT payload FROM ai_questions WHERE id = ?', [$id]), true);
            // The answer stays on the server until the student picks.
            ai_reply(['ok' => true, 'id' => $id, 'question' => $p['question'], 'options' => $p['options']]);

        case 'similar_check':
            $row = Db::one('SELECT * FROM ai_questions WHERE id = ? AND student_id = ?', [(int)($_POST['id'] ?? 0), $studentId]);
            if (!$row) {
                ai_reply(['ok' => false, 'error' => 'That practice question has gone.']);
            }
            $p = json_decode((string)$row['payload'], true);
            $chosen = (int)($_POST['chosen'] ?? 0);
            Db::update('ai_questions', ['chosen' => $chosen], 'id = ?', [(int)$row['id']]);
            ai_reply(['ok' => true, 'correct' => (int)$p['correct'], 'right' => $chosen === (int)$p['correct'], 'explanation' => $p['explanation']]);
    }
    ai_reply(['ok' => false, 'error' => 'Unknown request.']);
} catch (RuntimeException $e) {
    ai_reply(['ok' => false, 'error' => error_text($e)]);
} catch (Throwable $e) {
    error_log('AI helper error: ' . $e->getMessage());
    ai_reply(['ok' => false, 'error' => 'The AI helper could not answer just now.']);
}
