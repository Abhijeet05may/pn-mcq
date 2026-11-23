<?php

/**
 * Every word the Exam Center screens show, in one place, so a second
 * language is one more array rather than a hunt through templates. The
 * PHP pages read t(); the test screen gets the 'js.' entries as JSON.
 *
 * Our own wording throughout. The layout copies the computer-based
 * exam; its text, names and logos are not ours to copy.
 */

declare(strict_types=1);

final class ExamCenterText
{
    /** Languages a student may pick. Only those with question content. */
    public const LANGUAGES = ['en' => 'English'];

    private const EN = [
        'title.instructions'   => 'Instructions',
        'title.other'          => 'Other Important Instructions',
        'view_in'              => 'View in',
        'heading'              => 'INSTRUCTIONS TO CANDIDATES',
        'general'              => 'GENERAL INSTRUCTIONS',
        'navigating'           => 'NAVIGATING TO A QUESTION',
        'answering'            => 'ANSWERING A QUESTION',
        'sections'             => 'SECTIONS IN THIS TEST',

        'g.duration'           => 'Total duration of this test is {minutes} minutes.',
        'g.clock'              => 'The clock is set by the server. The countdown timer at the top right of the screen shows the time left. When it reaches zero the test ends by itself; you do not have to submit it.',
        'g.clock.strict'       => 'Please note that only the answers you have <b>saved</b> are counted.',
        'g.clock.open'         => 'Every answer you choose is saved at once and counted.',
        'g.palette'            => 'The question palette on the right of the screen shows the status of each question with one of these symbols. The counts above the palette are for the section you are in.',
        'g.collapse'           => 'Click the arrow on the left edge of the palette to fold it away and widen the question area. Click it again to bring the palette back.',
        'g.scroll'             => 'Use the round arrow buttons to jump to the top or the bottom of a long question without scrolling.',

        'sym.symbol'           => 'Symbol',
        'sym.meaning'          => 'Meaning',
        'sym.not_visited'      => 'You have not visited this question yet.',
        'sym.not_answered'     => 'You have not answered this question.',
        'sym.answered'         => 'You have answered this question.',
        'sym.marked'           => 'You have not answered this question, but have marked it for review.',
        'sym.marked_answered'  => 'You have answered this question and marked it for review. It will be considered for evaluation.',

        'n.palette'            => 'Click a question number in the palette to go straight to that question.',
        'n.palette.strict'     => 'This does <b>not</b> save the answer to the question you are leaving.',
        'n.save'               => 'Click <b>Save &amp; Next</b> to save your answer and go to the next question.',
        'n.mark'               => 'Click <b>Mark for Review &amp; Next</b> to save your answer, mark the question for review and go to the next question.',
        'n.tabs'               => 'Click a section name in the row of tabs to open that section. Hold the pointer over a tab to see how many questions in it are answered.',

        'a.mcq'                => '<b>Single correct (MCQ):</b> choose one option. Choosing another option replaces it. <b>Clear Response</b> removes your choice.',
        'a.msq'                => '<b>One or more correct (MSQ):</b> tick every option you think is correct. Click a ticked option again to untick it.',
        'a.sa'                 => '<b>Numerical (SA):</b> enter the value with the on-screen keypad.',
        'a.sa.keypad_only'     => 'The keyboard does not work in the answer box.',
        'a.sa.keyboard'        => 'You may also type digits on the keyboard.',
        'a.save.strict'        => 'To save an answer you <b>must</b> click <b>Save &amp; Next</b> or <b>Mark for Review &amp; Next</b>. To change a saved answer, open the question, choose again and save it again.',
        'a.save.open'          => 'Your answer is saved the moment you choose it, and Clear Response removes it at once.',
        'a.time.strict'        => 'When time runs out, a choice on the screen that you have not saved is <b>not</b> counted.',
        'a.marked'             => 'A question that is marked for review and has an answer is counted in the marking.',

        'other.none'           => 'There are no other instructions for this test.',
        'other.strict'         => '<b>Strict mode:</b> this test is sat in full screen. Leaving full screen covers the paper until you go back, and is counted for your teacher to see; the clock keeps running. Copying the paper is off.',
        'lang.choose'          => 'Choose your default language',
        'lang.select'          => '-- Select --',
        'lang.note'            => 'Questions appear in this language. English is the only language available for now.',
        'declare'              => 'I have read and understood the instructions. I will take this test on my own, without books, notes, another person\'s help or any other device, and I understand how my answers are saved and counted.',
        'btn.next'             => 'Next',
        'btn.previous'         => 'Previous',
        'btn.ready'            => 'I am ready to begin',

        // Shown instead of the screen below 900px: Exam Center is for a computer.
        'phone.title'          => 'Exam Center opens on a computer only',
        'phone.text'           => 'This screen copies the computer-based exam and needs a computer screen. To take this test on your phone, switch to the Modern view.',
        'phone.text_test'      => 'This screen copies the computer-based exam and needs a computer screen. To continue on your phone, switch to the Modern view. Your saved answers are kept and the clock keeps running.',
        'phone.switch'         => 'Open this test in Modern view',
        'phone.no_switch'      => 'This test is set for the Exam Center screen only. Please open it on a computer.',

        // The test screen. Sent to the browser as QUIZ_TEXT.
        'js.instructions'      => 'Instructions',
        'js.paper'             => 'Question Paper',
        'js.sections'          => 'Sections',
        'js.time_left'         => 'Time Left',
        'js.question_type'     => 'Question Type',
        'js.marks'             => 'Marks for correct answer',
        'js.negative'          => 'Negative Marks',
        'js.question_no'       => 'Question No.',
        'js.choose'            => 'Choose a Question',
        'js.answered'          => 'Answered',
        'js.not_answered'      => 'Not Answered',
        'js.not_visited'       => 'Not Visited',
        'js.marked'            => 'Marked for Review',
        'js.marked_answered'   => 'Answered & Marked for Review (will also be evaluated)',
        'js.save_next'         => 'Save & Next',
        'js.mark_next'         => 'Mark for Review & Next',
        'js.clear'             => 'Clear Response',
        'js.submit'            => 'Submit',
        'js.palette'           => 'Palette',
        'js.last'              => 'This is the last question. Use Submit to finish.',
        'js.backspace'         => 'Backspace',
        'js.clear_all'         => 'Clear All',
        'js.left'              => 'Move left',
        'js.right'             => 'Move right',
        'js.minus'             => 'Minus',
        'js.point'             => 'Decimal point',
        'js.answer_box'        => 'Your answer',
        'js.top'               => 'Go to the top',
        'js.bottom'            => 'Go to the bottom',
        'js.collapse'          => 'Fold the question palette',
        'js.expand'            => 'Show the question palette',
        'js.close'             => 'Close',
        'js.paper_note'        => 'All questions of this section, for reading. Answer them on the main screen.',
        'js.passage'           => 'Read the passage and answer the question that follows.',
        'js.summary_title'     => 'Submit the test?',
        'js.summary_section'   => 'Section',
        'js.summary_total'     => 'No. of Questions',
        'js.summary_yes'       => 'Yes, submit',
        'js.summary_no'        => 'No, go back',
        'js.submitting'        => 'Submitting...',
        // A paper timed by section (migration 035).
        'js.section_time'      => 'Section Time Left',
        'js.next_section'      => 'Next Section',
        'js.next_section_ask'  => 'Leave this section now? You cannot come back to it.',
        'js.next_section_fail' => 'Could not move to the next section. Check the connection and try again.',
        'js.section_over_title' => 'Section over',
        'js.section_over'      => '{from} is over. {to} has started.',
        'js.last_in_section'   => 'This is the last question of this section.',
        'js.sure'              => 'Sure',
        'js.unsure'            => '50-50',
        'js.guess'             => 'Guess',
        'js.how_sure'          => 'How sure?',

        // The section box above each question, built from the section's marking.
        'box.title'            => 'SECTION {n} (Maximum Marks: {max})',
        'box.count'            => 'This section contains <b>{words} ({count})</b> question{s}.',
        'box.mcq'              => 'Each question has <b>{options}</b> options. <b>ONLY ONE</b> of these options is the correct answer.',
        'box.mcq.do'           => 'For each question, choose the option corresponding to the correct answer.',
        'box.msq'              => 'Each question has <b>{options}</b> options. <b>ONE OR MORE THAN ONE</b> of these options is(are) correct answer(s).',
        'box.msq.do'           => 'For each question, choose the option(s) corresponding to (all) the correct answer(s).',
        'box.sa'               => 'The answer to each question is a <b>NUMERICAL VALUE</b>.',
        'box.sa.do'            => 'For each question, enter the correct numerical value using the on-screen virtual numeric keypad in the place given for the answer.',
        'box.sa.round'         => 'If the value has more than two decimal places, <b>truncate or round off</b> the value to <b>TWO</b> decimal places.',
        'box.passage'          => 'Questions are based on a passage. Read the passage shown with each question.',
        'box.scheme'           => 'Answer to each question will be evaluated <b>according to the following marking scheme</b>:',
        'box.full'             => 'Full Marks',
        'box.partial'          => 'Partial Marks',
        'box.zero'             => 'Zero Marks',
        'box.negative'         => 'Negative Marks',
        'box.full.one'         => 'If <b>ONLY</b> the correct option is chosen;',
        'box.full.msq'         => '<b>ONLY</b> if (all) the correct option(s) is(are) chosen;',
        'box.full.sa'          => 'If <b>ONLY</b> the correct numerical value is entered;',
        'box.p3'               => 'If all the four options are correct but <b>ONLY</b> three options are chosen;',
        'box.p2'               => 'If three or more options are correct but <b>ONLY</b> two options are chosen, both of which are correct;',
        'box.p1'               => 'If two or more options are correct but <b>ONLY</b> one option is chosen and it is a correct option;',
        'box.zero.blank'       => 'If none of the options is chosen (i.e. the question is unanswered);',
        'box.zero.sa'          => 'In all other cases.',
        'box.zero.blank_sa'    => 'If no answer is entered;',
        'box.other'            => 'In all other cases.',
        'box.example'          => 'For example, in a question, if (A), (B) and (D) are the ONLY three options corresponding to correct answers, then',
        'box.ex.all'           => 'choosing ONLY (A), (B) and (D) will get {full} marks;',
        'box.ex.two'           => 'choosing ONLY ({a}) and ({b}) will get {m} marks;',
        'box.ex.one'           => 'choosing ONLY ({a}) will get {m} mark{s};',
        'box.ex.none'          => 'choosing no option (i.e. the question is unanswered) will get 0 marks; and',
        'box.ex.other'         => 'choosing any other combination of options will get {neg} marks.',
    ];

    /** One string, with {placeholders} filled. Placeholders are not escaped. */
    public static function t(string $key, array $vars = []): string
    {
        $s = self::EN[$key] ?? $key;
        foreach ($vars as $k => $v) {
            $s = str_replace('{' . $k . '}', (string)$v, $s);
        }
        return $s;
    }

    /** The test screen's strings, keyed without the "js." prefix. */
    public static function forScreen(): array
    {
        $out = [];
        foreach (self::EN as $k => $v) {
            if (str_starts_with($k, 'js.') || str_starts_with($k, 'box.')) {
                $out[str_starts_with($k, 'js.') ? substr($k, 3) : $k] = $v;
            }
        }
        return $out;
    }
}
