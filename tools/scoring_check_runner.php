<?php
require_once __DIR__ . '/../config/config.php';

// 1. Setup Practice Pattern Sections
Db::run('DELETE FROM exam_sections WHERE pattern_id = 1');
Db::run("INSERT INTO exam_sections (pattern_id, section_no, name, question_type, question_count, marks_correct, marks_wrong, marks_unattempted, partial_scheme, sort_order) VALUES
  (1, 1, 'Single', 'single', 3, 4.00, -1.00, 0.00, 'none', 1),
  (1, 2, 'Multiple', 'multiple', 3, 4.00, -2.00, 0.00, 'jee_adv_partial', 2),
  (1, 3, 'Numerical', 'numerical', 3, 4.00, 0.00, 0.00, 'none', 3)");

// 2. Setup Chapter and Questions
$chapterId = Db::insert('chapters', [
    'name' => 'Scoring Test Chapter ' . time(),
    'category' => 'NEET',
    'is_visible' => 1,
    'sort_order' => 99
]);

// Single (Q1, Q2, Q3)
for ($i=1; $i<=3; $i++) {
    Db::insert('questions', [
        'chapter_id' => $chapterId,
        'category' => 'NEET',
        'question_type' => 'single',
        'question' => "Single Q$i",
        'option1' => 'Opt1', 'option2' => 'Opt2', 'option3' => 'Opt3', 'option4' => 'Opt4',
        'correct_options' => '1',
        'is_active' => 1
    ]);
}

// Multiple (Q4, Q5, Q6)
for ($i=1; $i<=3; $i++) {
    Db::insert('questions', [
        'chapter_id' => $chapterId,
        'category' => 'NEET',
        'question_type' => 'multiple',
        'question' => "Multiple Q$i",
        'option1' => 'Opt1', 'option2' => 'Opt2', 'option3' => 'Opt3', 'option4' => 'Opt4',
        'correct_options' => '1,3', // Exactly two correct options
        'is_active' => 1
    ]);
}

// Numerical (Q7, Q8, Q9)
for ($i=1; $i<=3; $i++) {
    Db::insert('questions', [
        'chapter_id' => $chapterId,
        'category' => 'NEET',
        'question_type' => 'numerical',
        'question' => "Numerical Q$i",
        'numerical_answer' => 10.5,
        'numerical_tolerance' => 0.5,
        'is_active' => 1
    ]);
}

// Q10: Any (Single)
Db::insert('questions', [
    'chapter_id' => $chapterId,
    'category' => 'NEET',
    'question_type' => 'single',
    'question' => "Single Q10",
    'option1' => 'Opt1', 'option2' => 'Opt2', 'option3' => 'Opt3', 'option4' => 'Opt4',
    'correct_options' => '2',
    'is_active' => 1
]);

echo "Data setup complete.\n";

// 3. Start Attempt
$_SESSION['student'] = ['name' => 'Test', 'phone' => '123', 'email' => 'test@test.com'];
$attemptId = Attempt::start($_SESSION['student'], 'practice', 1, $chapterId, 'NEET');
echo "Attempt ID: $attemptId\n";

$questions = Attempt::questions($attemptId, false);
echo "Fetched " . count($questions) . " questions for attempt.\n";

// Part 1 checks
$hasAnswerKeys = false;
foreach ($questions as $q) {
    if (isset($q['correct_options']) || isset($q['numerical_answer']) || isset($q['solution'])) {
        $hasAnswerKeys = true;
    }
}
echo "Part 1 - Payload Check: " . ($hasAnswerKeys ? "FAILED" : "PASSED") . "\n";

// Map questions by type and setup expected answers
$singles = [];
$multiples = [];
$numericals = [];
foreach ($questions as $q) {
    if ($q['question_type'] == 'single') $singles[] = $q;
    if ($q['question_type'] == 'multiple') $multiples[] = $q;
    if ($q['question_type'] == 'numerical') $numericals[] = $q;
}

echo count($singles) . " singles, " . count($multiples) . " multiples, " . count($numericals) . " numericals\n";

// Row 1: single, correct (Opt 1) -> +4
Attempt::saveAnswer($attemptId, $singles[0]['id'], '1', false, true);

// Row 2: single, wrong (Opt 2) -> -1
Attempt::saveAnswer($attemptId, $singles[1]['id'], '2', false, true);

// Row 3: single, blank -> 0
Attempt::saveAnswer($attemptId, $singles[2]['id'], null, false, true);

// Row 4: multiple, both correct (1,3) -> +4
Attempt::saveAnswer($attemptId, $multiples[0]['id'], '1,3', false, true);

// Row 5: multiple, one correct (1) -> +1
Attempt::saveAnswer($attemptId, $multiples[1]['id'], '1', false, true);

// Row 6: multiple, one correct, one wrong (1,2) -> -2 (wrong)
Attempt::saveAnswer($attemptId, $multiples[2]['id'], '1,2', false, true);

// Row 7: numerical, exact (10.5) -> +4
Attempt::saveAnswer($attemptId, $numericals[0]['id'], '10.5', false, true);

// Row 8: numerical, inside tolerance (10.9) -> +4
Attempt::saveAnswer($attemptId, $numericals[1]['id'], '10.9', false, true);

// Row 9: numerical, outside tolerance (11.1) -> 0 (marks_wrong is 0 for this section)
Attempt::saveAnswer($attemptId, $numericals[2]['id'], '11.1', false, true);

// Row 10: any, mark for review, correct -> counts as answered.
// I will overwrite Row 1 (single) answer with marked=true
Attempt::saveAnswer($attemptId, $singles[0]['id'], '1', true, true);

echo "Answers saved. Submitting attempt...\n";
Attempt::submit($attemptId);

// Check results
$attempt = Attempt::find($attemptId);
$answers = Attempt::answers($attemptId, true);
$questions_with_answers = Attempt::questions($attemptId, true);

echo "\n--- RESULTS ---\n";
foreach ($questions_with_answers as $idx => $q) {
    $ans = $answers[$q['id']] ?? null;
    echo "Q" . ($idx+1) . " (Type: {$q['question_type']}): Expected ?, Awarded: {$ans['marks_awarded']} (Result: {$ans['result']})\n";
}

echo "Total Score: {$attempt['score']}\n";
echo "Correct: {$attempt['correct_count']}, Partial: {$attempt['partial_count']}, Wrong: {$attempt['wrong_count']}, Attempted: {$attempt['attempted_count']}\n";
