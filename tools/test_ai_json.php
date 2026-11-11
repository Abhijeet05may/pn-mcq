<?php
// AiClient::parseJson reads answers whose LaTeX was written with single
// backslashes, and leaves well-formed JSON exactly as it was.
require __DIR__ . '/../config/config.php';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }

$cases = [
    // [name, raw answer, expected value of "t"]
    ['proper JSON untouched', '{"t":"$\\\\frac{1}{2}$ and \\\\alpha"}', '$\frac{1}{2}$ and \alpha'],
    ['single \\alpha (invalid escape)', '{"t":"$\alpha + \sqrt{2}$"}', '$\alpha + \sqrt{2}$'],
    ['single \\frac is not a form feed', '{"t":"$\frac{a}{b}$"}', '$\frac{a}{b}$'],
    ['single \\theta, \\times, \\nu, \\rho, \\beta, \\text', '{"t":"\theta \times \nu \rho \beta \text{m}"}', '\theta \times \nu \rho \beta \text{m}'],
    ['real newline and tab kept', '{"t":"line one\nThe next\tend"}', "line one\nThe next\tend"],
    ['raw line break inside a string', "{\"t\":\"a\nb\"}", "a\nb"],
    ['escaped quote and unicode kept', '{"t":"say \"hi\" é"}', 'say "hi" é'],
    ['\\( \\) delimiters', '{"t":"\(x^2\) and \[y\]"}', '\(x^2\) and \[y\]'],
    ['mixed: sentence around, fence', "Here:\n```json\n{\"t\":\"\\omega t\"}\n```", '\omega t'],
    ['backslash outside strings left alone', '{"t": "\\\\Delta"}', '\Delta'],
];
foreach ($cases as [$name, $raw, $want]) {
    $j = AiClient::parseJson($raw);
    check($name, is_array($j) && ($j['t'] ?? null) === $want, var_export($j, true));
}
$nested = AiClient::parseJson('{"fixed":{"question":"A \vec{F} = 2\hat{i}"},"issues":[{"detail":"\mu missing"}],"confidence":0.9}');
check('nested object with LaTeX', ($nested['fixed']['question'] ?? '') === 'A \vec{F} = 2\hat{i}' && ($nested['issues'][0]['detail'] ?? '') === '\mu missing' && $nested['confidence'] === 0.9, var_export($nested, true));
check('not JSON still null', AiClient::parseJson('sorry, I cannot') === null);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
