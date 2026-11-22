<?php
// The import preview's duplicate check: a sign, a decimal or a symbol makes
// another question; spacing, dollar signs and prose punctuation do not
// (nor the ways the bank's own repeats differ: a last dash, a lost bracket).
//     php tools/test_duplicate_match.php
require __DIR__ . '/../config/config.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}

$different = [
    'plus or minus' => ['If |A + B| = 5, find the angle.', 'If |A - B| = 5, find the angle.'],
    'true minus sign' => ['v = −6î − 6ĵ − 7k̂', 'v = 6î − 6ĵ + 7k̂'],
    'a sign moved' => ['The point is (-1, 2) m.', 'The point is (1, -2) m.'],
    'decimal point' => ['A mass of 2.5 kg falls.', 'A mass of 25 kg falls.'],
    'leading decimal' => ['The coefficient is .5 here.', 'The coefficient is 5 here.'],
    'fraction' => ['The value of $\frac{1}{2}$ is', 'The value of $12$ is'],
    'another command' => ['Find $\sin\theta$ now.', 'Find $\cos\theta$ now.'],
    'less or greater' => ['Given x < 3, find x.', 'Given x > 3, find x.'],
    'power of ten' => ['A side of 1.2 × 10^{2} m.', 'A side of 1.2 × 10^{-2} m.'],
    'ratio' => ['Masses are 1:2 here.', 'Masses are 12 here.'],
    'coordinates' => ['The point (1,2) lies here.', 'The point (12) lies here.'],
    'brackets' => ['Differentiate sin(x)+1.', 'Differentiate sin(x+1).'],
    'per cent' => ['An error of 5% is seen.', 'An error of 5 is seen.'],
];
foreach ($different as $name => [$a, $b]) {
    check("$name: the fingerprint cannot tell them apart", question_fingerprint(normalize_latex($a)) === question_fingerprint(normalize_latex($b)));
    check("$name: two questions", !QuestionMatch::sameQuestion($a, $b), QuestionMatch::signature($a));
}

$same = [
    'typed twice' => ['If |A + B| = 5, find the angle.', 'If |A + B| = 5, find the angle.'],
    'spacing and case' => ['If |A+B| = 5, find the angle.', 'if |a + b|=5,  find the angle.'],
    'dollars' => ['Take $g = 9.8$ now.', 'Take g = 9.8 now.'],
    'other delimiters' => ['Take \(g = 9.8\) now.', 'Take $g=9.8$ now.'],
    'prose punctuation' => ['The speed, in m/s, is:', 'The speed in m/s is'],
    'a raised figure lost' => ['Find $x^{2}$ here.', 'Find x2 here.'],
    'a dash at the end' => ['The dimensions of calorie are', 'The dimensions of calorie are -'],
    'brackets round a word' => ['A circuit of resistance (R) is', 'A circuit of resistance R is'],
    'an equals sign' => ['[Speed of light = 3 × 10^8 m/s]', '[Speed of light 3 × 10^8 m/s]'],
    'a fraction with subscripts' => ['The ratio $\frac{C_{p}}{C_{v}}$ is', 'The ratio C${}_{p}$/C${}_{v}$ is'],
    'thousands' => ['A force of 1,000 N acts.', 'A force of 1000 N acts.'],
    'hyphenated word' => ['Find the self-inductance.', 'Find the self inductance'],
    'a blank' => ['The force is ______.', 'The force is'],
    'formatting commands' => ['Find $\vec{A}\,+\,\vec{B}$', 'Find $A + B$'],
    'left and right' => ['Find $\left(x+1\right)$', 'Find $(x+1)$'],
    'minus as Word types it' => ['Find x − 1.', 'Find x - 1.'],
    'two ways of one fraction' => ['Find $\frac{1}{2}$ of it', 'Find 1/2 of it'],
    'spaces in a point' => ['At (1, 2) it stops.', 'At (1,2) it stops.'],
    'picture names' => ["Find x.\n[[img:uploads/questions/a1.png]]", "Find x.\n[[img:uploads/temp/0123456789abcdef/b2.png]]"],
];
foreach ($same as $name => [$a, $b]) {
    check("$name: one question", QuestionMatch::sameQuestion($a, $b), QuestionMatch::signature($a) . ' / ' . QuestionMatch::signature($b));
}

// Publishing matches live rows by the fingerprint, so it must stay as it was.
check('the fingerprint itself is unchanged', question_fingerprint('A + B = 2.5, then?') === sha1('a b 25 then'));

echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
