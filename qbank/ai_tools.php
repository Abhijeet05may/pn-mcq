<?php
/**
 * AI help for whoever looks after the question bank: a solution draft,
 * a check of a question, suggested difficulty and chapter, and an
 * opinion on a student's report. JSON in, JSON out.
 *
 * Works on question text only. Nothing about students is sent or
 * returned, which is what lets it live in qbank/.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
header('Content-Type: application/json');

function qai_reply(array $body): never
{
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
    qai_reply(['ok' => false, 'error' => 'Please reload the page and try again.']);
}
if (!Ai::enabled()) {
    qai_reply(['ok' => false, 'error' => 'The AI assistant is switched off.']);
}

$staffId = (int)(Auth::user()['id'] ?? 0);
$action  = (string)($_POST['action'] ?? '');

/** The question as it stands in the editor form. */
function form_question(): array
{
    $type = in_array($_POST['question_type'] ?? '', ['single', 'multiple', 'numerical', 'passage'], true) ? $_POST['question_type'] : 'single';
    $q = [
        'question_type'       => $type,
        'question'            => normalize_latex(trim((string)($_POST['question'] ?? ''))),
        'passage_id'          => (int)($_POST['passage_id'] ?? 0) ?: null,
        'image'               => null,
        'correct_options'     => implode(',', array_map('intval', (array)($_POST['correct_options'] ?? []))),
        'numerical_answer'    => $_POST['numerical_answer'] ?? null,
        'numerical_tolerance' => $_POST['numerical_tolerance'] ?? 0,
        'solution'            => trim((string)($_POST['solution'] ?? '')),
    ];
    for ($i = 1; $i <= MAX_OPTIONS; $i++) {
        $q["option$i"] = trim((string)($_POST["option$i"] ?? ''));
        $q["option{$i}_image"] = null;
    }
    if ($q['question'] === '') {
        qai_reply(['ok' => false, 'error' => 'Type the question first.']);
    }
    return $q;
}

try {
    switch ($action) {
        case 'solution':
            $q = form_question();
            $q['solution'] = '';
            qai_reply(['ok' => true, 'text' => Ai::solutionDraft($staffId, $q)]);

        case 'check':
            qai_reply(['ok' => true, 'text' => Ai::checkQuestion($staffId, form_question())]);

        case 'tags':
            $chapters = [];
            // The subject first once there is more than one, so a Chemistry question is never filed under Physics.
            foreach (Subject::chapters() as $c) {
                $chapters[(int)$c['id']] = (Subject::many() && $c['subject_name'] ? $c['subject_name'] . ': ' : '') . $c['name'] . ' (' . $c['category'] . ')';
            }
            $t = Ai::suggestTags($staffId, form_question(), $chapters);
            qai_reply(['ok' => true] + $t + ['chapter_name' => $t['chapter_id'] ? $chapters[$t['chapter_id']] : null]);

        case 'report':
            $qid  = (int)($_POST['question_id'] ?? 0);
            $q    = Db::one('SELECT * FROM questions WHERE id = ?', [$qid]);
            $rows = Db::all('SELECT reason, note FROM question_reports WHERE question_id = ? ORDER BY created_at DESC LIMIT 10', [$qid]);
            if (!$q || !$rows) {
                qai_reply(['ok' => false, 'error' => 'Those reports have gone.']);
            }
            $words = ['answer' => 'the answer key is wrong', 'question' => 'the question is unclear', 'figure' => 'the figure is wrong or missing',
                      'options' => 'the options have a mistake', 'other' => 'something else'];
            $reasons = implode(', ', array_unique(array_map(static fn($r) => $words[$r['reason']] ?? $r['reason'], $rows)));
            $notes   = implode(' | ', array_filter(array_map(static fn($r) => trim((string)$r['note']), $rows)));
            qai_reply(['ok' => true, 'text' => Ai::reportOpinion($staffId, $q, $reasons, $notes ?: null)]);
    }
    qai_reply(['ok' => false, 'error' => 'Unknown request.']);
} catch (RuntimeException $e) {
    qai_reply(['ok' => false, 'error' => error_text($e)]);
} catch (Throwable $e) {
    error_log('qbank AI error: ' . $e->getMessage());
    qai_reply(['ok' => false, 'error' => 'The AI assistant could not answer just now.']);
}
