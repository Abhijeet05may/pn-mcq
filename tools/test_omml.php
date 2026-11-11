<?php
// Word equations to LaTeX (lib/OmmlToLatex.php): the spaces Word shows
// between words and units are kept, upright runs stay upright, and
// nothing else changes.
//
//     php tools/test_omml.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — got ' . $detail) . "\n";
}

/** An equation from runs: [text, plain?] or a raw OMML fragment string. */
function eq(array $parts): string
{
    $body = '';
    foreach ($parts as $p) {
        if (is_string($p)) {
            $body .= $p;
            continue;
        }
        [$text, $plain] = $p + [1 => false];
        $body .= '<m:r>' . ($plain ? '<m:rPr><m:sty m:val="p"/></m:rPr>' : '')
            . '<m:t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1) . '</m:t></m:r>';
    }
    $dom = new DOMDocument();
    $dom->loadXML('<m:oMath xmlns:m="' . OmmlToLatex::NS . '">' . $body . '</m:oMath>');
    return OmmlToLatex::convert($dom->documentElement);
}

check('"700 g wt" keeps its spaces', ($r = eq([['700 '], ['g'], [' '], ['wt']])) === '700\ g\ wt', $r);
check('a plain unit is set upright', ($r = eq([['11.2 '], ['kms', true]])) === '11.2\ \mathrm{kms}', $r);
check('a plain unit with a power', ($r = eq(['<m:sSup><m:e>' . '<m:r><m:rPr><m:sty m:val="p"/></m:rPr><m:t>m</m:t></m:r>' . '</m:e><m:sup><m:r><m:t>-3</m:t></m:r></m:sup></m:sSup>'])) === '\mathrm{m}^{-3}', $r);
check('spaces round an operator change nothing', ($r = eq([['F = ma']])) === 'F = ma', $r);
check('"F(r) versus r"', ($r = eq([['F(r) versus r']])) === 'F(r)\ versus\ r', $r);
check('never a forced space before an opening bracket', ($r = eq([['2 m (b) 4 m']])) === '2\ m (b)\ 4\ m', $r);
check('a plain run holding an operator is left alone', ($r = eq([['=', true]])) === '=', $r);
check('a plain Greek letter is left alone', ($r = eq([['θ', true]])) === 'θ', $r);
check('a plain word with a space', ($r = eq([['in mA', true]])) === '\mathrm{in\ mA}', $r);
check('a function name stays a function', ($r = eq(['<m:func><m:fName><m:r><m:rPr><m:sty m:val="p"/></m:rPr><m:t>sin</m:t></m:r></m:fName><m:e><m:r><m:t>θ</m:t></m:r></m:e></m:func>'])) === '\sin θ', $r);
check('an unknown function name too', ($r = eq(['<m:func><m:fName><m:r><m:rPr><m:sty m:val="p"/></m:rPr><m:t>sech</m:t></m:r></m:fName><m:e><m:r><m:t>x</m:t></m:r></m:e></m:func>'])) === '\operatorname{sech} x', $r);
check('a % is escaped, so it hides nothing', ($r = eq([['×100%=1.4%']])) === '×100\%=1.4\%', $r);
check('an & outside an equation array is the character', ($r = eq([['A&B']])) === 'A\&B', $r);
$arr = '<m:eqArr><m:e><m:r><m:t>&amp;λ=300nm</m:t></m:r></m:e><m:e><m:r><m:t>&amp;hc=1240</m:t></m:r></m:e></m:eqArr>';
check('an equation array becomes aligned rows', ($r = eq([['['], $arr, [']']])) === '[\begin{aligned}&λ=300nm \\\\ &hc=1240\end{aligned}]', $r);
check('one without alignment marks is gathered', ($r = eq(['<m:eqArr><m:e><m:r><m:t>a=1</m:t></m:r></m:e><m:e><m:r><m:t>b=2</m:t></m:r></m:e></m:eqArr>'])) === '\begin{gathered}a=1 \\\\ b=2\end{gathered}', $r);
check('an & after the array is the character again', ($r = eq([$arr, ['A&B']])) === '\begin{aligned}&λ=300nm \\\\ &hc=1240\end{aligned}A\&B', $r);
check('a fraction is untouched', ($r = eq(['<m:f><m:num><m:r><m:t>a</m:t></m:r></m:num><m:den><m:r><m:t>b</m:t></m:r></m:den></m:f>'])) === '\frac{a}{b}', $r);

echo "\n$pass passed, $fail failed\n";
