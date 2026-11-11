<?php
// The free LaTeX check (AiFixer::latexProblems / latexIssue) reads maths
// the way KaTeX's auto-render does on the student's screen, so it marks
// what students really see broken and nothing else.
//
//     php tools/test_latex_check.php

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
function issue(string $text): ?string
{
    return AiFixer::latexIssue(['id' => 0, 'question' => $text]);
}

// Drawn correctly by KaTeX, so not marked.
check('two pieces of maths side by side', issue('$C=\frac{1}{\sqrt{μ_{0}ε_{0}}}$$μ_{0}ε_{0}=(\frac{1}{C^{2}})$') === null, (string)issue('$C=\frac{1}{2}$$x=\frac{3}{4}$'));
check('display maths', issue('Then $$v=\frac{d}{t}$$ follows.') === null);
check('\text{ } is a space', issue('$2\text{ }\mu\text{F}$') === null);
check('Å inside maths', issue('$1Å=10^{-10}m$') === null);
check('< and > inside maths', issue('$a<b$ and $c>d$') === null);
check('maths in table cells', issue("[[table]]<table><tr><td>\$\\frac{1}{2}\$</td><td>\$x\$</td></tr></table>[[/table]]") === null);
check('maths on separate lines', issue("\$a=\\frac{1}{2}\$\n\$b=\\sqrt{2}\$") === null);
check('a picture marker is not maths', issue("See [[img:uploads/questions/a\$b.png|w=60]]\n\$x\$") === null);

// Broken on screen, so marked.
check('a $ never closed', str_contains((string)issue('If speed $(V)$, acceleration $'), 'never closed'));
check('maths cannot run across a line break', str_contains((string)issue("\$a=\\frac{1}{2}\nb\$"), 'never closed'));
check('a command outside the maths', str_contains((string)issue('Then \frac{1}{2} is half.'), 'outside'));
check('unbalanced braces', str_contains((string)issue('$\frac{a}{b}}$'), 'Unbalanced'));
check('a truly empty \mathrm{}', str_contains((string)issue('$5\mathrm{}$'), 'empty'));
check('a bare % inside maths', str_contains((string)issue('$13.8±1.4%$'), '\%'));
check('\% and a % outside maths are fine', issue('$1.4\%$ and 5% more') === null);
check('a KaTeX failure from the browser scan', str_contains((string)AiFixer::latexIssue(['id' => 7, 'solution' => '$x$'], [7 => ['solution' => 'Undefined control sequence']]), 'KaTeX'));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
