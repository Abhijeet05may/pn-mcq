<?php

/**
 * What the test screen is sent: the questions, grouped into sections,
 * field by field. Used by student/quiz.php and by the staff demo test
 * (qbank/demo_test.php), which show the same screen.
 *
 * What is deliberately not sent to the browser: correct_options,
 * numerical_answer, solution, solution_image. The payload is built field
 * by field for that reason — handing the query rows straight to
 * json_encode is how View Source became the answer key in the old app,
 * and it stays that way silently the day someone adds a column.
 */

declare(strict_types=1);

final class QuizScreen
{
    /**
     * @param array $questions rows carrying section_id, section_name and the
     *        section's marking (marks_correct, marks_wrong, ...) for Scorer::describe()
     * @param array<int,array> $passages passage id => row
     */
    public static function sections(array $questions, array $passages): array
    {
        $sections = [];
        foreach ($questions as $q) {
            $secId = (int)($q['section_id'] ?? 0);

            if (!isset($sections[$secId])) {
                $sections[$secId] = [
                    'id'        => $secId,
                    'name'      => $q['section_name'] ?? 'Questions',
                    'marks'     => Scorer::describe($q),
                    // The section's own marking, for the Exam Center section
                    // box. Section settings only; nothing about any answer.
                    'rules'     => [
                        'no'      => (int)($q['section_no'] ?? 0),
                        'correct' => (float)($q['marks_correct'] ?? 0),
                        'wrong'   => (float)($q['marks_wrong'] ?? 0),
                        'blank'   => (float)($q['marks_unattempted'] ?? 0),
                        'partial' => ($q['partial_scheme'] ?? 'none') === 'jee_adv_partial',
                        'ladder'  => Scorer::ladder($q),
                    ],
                    'questions' => [],
                ];
            }

            $inFigure = !empty($q['options_in_figure']);

            // Options five and six are usually empty; only what exists is
            // sent, so a four-option question and a six-option one differ by
            // the length of this array and nothing else.
            $options = [];
            for ($i = 1; $i <= MAX_OPTIONS; $i++) {
                $text = trim((string)($q["option$i"] ?? ''));
                $img  = $q["option{$i}_image"] ?? null;

                // With the choices inside the question's own figure, the text
                // columns hold bare labels and any per-option picture is a
                // leftover that Phase 2 deliberately does not delete. Checking
                // the flag first is what keeps a stale picture off the screen.
                if ($inFigure) {
                    $img = null;
                }

                if ($text === '' && $img === null) {
                    continue;
                }
                $options[] = [
                    'n'     => $i,
                    'text'  => $text,
                    'html'  => rich($text),
                    'image' => $inFigure ? null : image_url($img),
                ];
            }

            $passage = null;
            if (!empty($q['passage_id']) && isset($passages[(int)$q['passage_id']])) {
                $p = $passages[(int)$q['passage_id']];
                $passage = [
                    'text'  => $p['content'],
                    'html'  => rich($p['content']),
                    'image' => image_url($p['image'] ?? null),
                ];
            }

            $sections[$secId]['questions'][] = [
                'id'              => (int)$q['id'],
                'question_type'   => $q['question_type'],
                'question'        => $q['question'],
                // Built here by the same renderer as every other page, so a
                // picture or table sits where it does in the Word file.
                'question_html'   => rich($q['question']),
                'image'           => image_url($q['image'] ?? null),
                'options_in_figure' => $inFigure ? 1 : 0,
                'options'         => $options,
                'passage'         => $passage,
                'marks'           => Scorer::describe($q),
            ];
        }
        return array_values($sections); // index 0, 1, 2...
    }
}
