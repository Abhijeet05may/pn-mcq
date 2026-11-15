<?php
// The subject and exams AI prompts are told (Ai::context, Ai::exams,
// Ai::fill): a question's own subject and course, with the courses that
// share its chapters; clauses dropping out when either is unknown; and no
// prompt in the AI classes still saying physics or JEE/NEET outright.
// Reads pn_quiz only.
//
//     php tools/test_ai_context.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}

$line = 'You are a patient {subject} tutor for students preparing for {exam}.';
check('both known', Ai::fill($line, 'Physics', 'JEE Mains') === 'You are a patient Physics tutor for students preparing for JEE Mains.');
check('no exam: the clause drops out', Ai::fill($line, 'Physics', '') === 'You are a patient Physics tutor for students.');
check('no subject: the word drops out', Ai::fill($line, '', 'SSC CGL') === 'You are a patient tutor for students preparing for SSC CGL.');
check('" for {exam}" drops out too', Ai::fill('You review {subject} MCQs for a question bank for {exam}.', '', '') === 'You review MCQs for a question bank.');

$shared = ExamBank::sharedWith('IIT-JEE Mains');
check('exams name the course and those sharing its chapters',
    Ai::exams('IIT-JEE Mains') === SiteProfile::listWords(array_map([Course::class, 'label'], array_merge(['IIT-JEE Mains'], $shared))), Ai::exams('IIT-JEE Mains'));
check('a course nobody shares is named alone', Ai::exams('Nowhere course') === 'Nowhere course');

$ch = Db::one("SELECT c.id, c.category, s.name AS subject FROM chapters c JOIN subjects s ON s.id = c.subject_id ORDER BY c.id LIMIT 1");
if ($ch) {
    [$s, $e] = Ai::context(['chapter_id' => (int)$ch['id']]);
    check('a question\'s subject comes from its chapter', $s === $ch['subject'], $s);
    check('and its exams from the chapter\'s course', $e === Ai::exams((string)$ch['category']), $e);
    [, $e2] = Ai::context(['chapter_id' => (int)$ch['id'], 'category' => 'Nowhere course']);
    check('the question\'s own course wins over the chapter\'s', $e2 === 'Nowhere course');
}
[$s0] = Ai::context([]);
$opts = Subject::options();
check('nothing known: the only subject, or none', $s0 === (count($opts) === 1 ? (string)reset($opts) : ''));

foreach (['Ai', 'AiGenerator', 'AiFixer', 'Topic'] as $class) {
    $src = (string)file_get_contents(APP_ROOT . '/lib/' . $class . '.php');
    preg_match_all("/'You [^']*'|You [a-z][^\n]*\n/", $src, $m);
    $bad = array_filter($m[0], static fn($p) => preg_match('/physics (tutor|teacher|student|MCQ|multiple|chapter|questions)|JEE\/NEET|JEE and NEET|JEE Main and NEET/i', $p));
    check($class . ': no prompt names physics or JEE/NEET outright', !$bad, implode(' | ', array_map(static fn($b) => mb_substr($b, 0, 60), $bad)));
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
