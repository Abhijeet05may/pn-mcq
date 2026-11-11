<?php
// Unit checks for the AI generator's pure parts. Run from the command line:
//     php tools/test_aigen_units.php
// Not deployed (tools/).
require __DIR__ . '/../config/config.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}

// ---- skeleton fingerprint ------------------------------------------
$a = 'A block of mass $5\,kg$ slides down a $30^\circ$ incline of length 2 m. Find its speed at the bottom.';
$b = 'A block of mass $2 kg$ slides down a $45^{\circ}$ incline of length 3.5 m. Find its speed at the bottom.';
$c = 'A ball of mass $5\,kg$ is thrown up with speed 20 m/s. Find the maximum height.';
check('numbers changed => same skeleton', QuestionMatch::skeletonFingerprint($a) === QuestionMatch::skeletonFingerprint($b),
    QuestionMatch::skeletonText($a) . ' | ' . QuestionMatch::skeletonText($b));
check('different setup => different skeleton', QuestionMatch::skeletonFingerprint($a) !== QuestionMatch::skeletonFingerprint($c));
$d = 'Light travels at $3\times10^{8}\,m/s$. How far in 2 s?';
$e = 'Light travels at $3 \times 10^8 m s^{-1}$. How far in 5 s?';
check('scientific notation and units collapse', QuestionMatch::skeletonFingerprint($d) === QuestionMatch::skeletonFingerprint($e),
    QuestionMatch::skeletonText($d) . ' | ' . QuestionMatch::skeletonText($e));
check('fractions are numbers', QuestionMatch::skeletonText('Speed is $\frac{1}{2}$ of c') === QuestionMatch::skeletonText('Speed is $\frac{3}{4}$ of c'));
check('a word "a" not after a number is kept', str_contains(QuestionMatch::skeletonText('Find a value'), ' a '));

// ---- similarity -----------------------------------------------------
$g = static fn(string $t) => QuestionMatch::grams(QuestionMatch::skeletonText($t));
$s1 = QuestionMatch::similarity($g($a), $g($b));
check('same skeleton => 100% similar', $s1 === 100.0, (string)$s1);
$s2 = QuestionMatch::similarity($g($a), $g('A block of mass 5 kg slides down a 30 degree incline of length 2 m. What is its speed when it reaches the bottom?'));
check('reworded tail => between warn and reject', $s2 >= 40 && $s2 < 100, (string)$s2);
$s3 = QuestionMatch::similarity($g($a), $g($c));
check('different question => low', $s3 < 30, (string)$s3);

// ---- numbers guard ---------------------------------------------------
check('numbers in order', QuestionMatch::numbers('A $5\,kg$ block at $2.50 m/s$ for $\frac{1}{2}$ s') === ['5', '2.5', '1', '2'],
    json_encode(QuestionMatch::numbers('A $5\,kg$ block at $2.50 m/s$ for $\frac{1}{2}$ s')));
check('5 kg -> 3 kg is caught', QuestionMatch::numbers('mass 5 kg') !== QuestionMatch::numbers('mass $3\,\text{kg}$'));
check('formatting only keeps numbers', QuestionMatch::numbers('mass 5 kg, g=10') === QuestionMatch::numbers('mass $5\,\mathrm{kg}$, $g = 10$'));

// ---- SVG sanitizer -----------------------------------------------------
$good = '<svg viewBox="0 0 100 50" xmlns="http://www.w3.org/2000/svg"><defs><marker id="arr" markerWidth="6" markerHeight="6" refX="3" refY="3" orient="auto"><path d="M0,0 L6,3 L0,6 z" fill="#000"/></marker></defs>'
      . '<line x1="10" y1="40" x2="90" y2="40" stroke="#000" marker-end="url(#arr)"/><text x="50" y="20" font-family="sans-serif" font-size="8">5 kg</text></svg>';
$clean = SvgSanitizer::clean($good);
check('good svg survives', $clean !== null && str_contains($clean, 'marker-end="url(#arr)"') && str_contains($clean, '5 kg'), (string)$clean);

$evil = [
    'script element'      => '<svg viewBox="0 0 10 10"><script>alert(1)</script><rect width="5" height="5"/></svg>',
    'onload attribute'    => '<svg viewBox="0 0 10 10" onload="alert(1)"><rect width="5" height="5"/></svg>',
    'onclick on child'    => '<svg viewBox="0 0 10 10"><rect width="5" height="5" onclick="alert(1)"/></svg>',
    'xlink href'          => '<svg viewBox="0 0 10 10" xmlns:xlink="http://www.w3.org/1999/xlink"><a xlink:href="javascript:alert(1)"><rect width="5" height="5"/></a></svg>',
    'image element'       => '<svg viewBox="0 0 10 10"><image href="http://evil/x.png" width="5" height="5"/></svg>',
    'use element'         => '<svg viewBox="0 0 10 10"><use href="#a"/></svg>',
    'foreignObject'       => '<svg viewBox="0 0 10 10"><foreignObject><div xmlns="http://www.w3.org/1999/xhtml">hi</div></foreignObject></svg>',
    'style element'       => '<svg viewBox="0 0 10 10"><style>rect{fill:url(http://evil)}</style><rect width="5" height="5"/></svg>',
    'style attribute'     => '<svg viewBox="0 0 10 10"><rect width="5" height="5" style="fill:red"/></svg>',
    'external url fill'   => '<svg viewBox="0 0 10 10"><rect width="5" height="5" fill="url(http://evil/x)"/></svg>',
    'cdata script'        => '<svg viewBox="0 0 10 10"><![CDATA[<script>alert(1)</script>]]><rect width="5" height="5"/></svg>',
];
foreach ($evil as $name => $svg) {
    $out = SvgSanitizer::clean($svg);
    $body = $out === null ? '' : str_replace('xmlns="http://www.w3.org/2000/svg"', '', $out);
    $bad = preg_match('/script|onload|onclick|href|xlink|<image|<use|foreignObject|<style|style=|http:|alert/i', $body);
    check("evil svg: $name is neutralised", !$bad, (string)$out);
}
check('doctype / entity refused', SvgSanitizer::clean('<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg viewBox="0 0 1 1"><text>&x;</text></svg>') === null);
check('not svg refused', SvgSanitizer::clean('<html><body>hi</body></html>') === null);
check('too large refused', SvgSanitizer::clean('<svg viewBox="0 0 1 1">' . str_repeat('<rect width="1" height="1"/>', 2000) . '</svg>') === null);
check('no size and no viewBox refused', SvgSanitizer::clean('<svg><rect width="1" height="1"/></svg>') === null);

// LaTeX in a figure's labels becomes plain text (SVG text is never run through KaTeX).
$latex = [
    '\vec{v}'              => "v\u{20D7}",
    '$\vec{u}$'            => "u\u{20D7}",
    '\vec w'               => "w\u{20D7}",
    '30^\circ'             => '30°',
    '30^{\circ}'           => '30°',
    '\theta = 45°'         => 'θ = 45°',
    'm_1'                  => 'm₁',
    'v_{12}'               => 'v₁₂',
    'x^2'                  => 'x²',
    'F_{net}'              => 'Fₙₑₜ',
    'F_{AB}'               => 'FAB',
    '\frac{1}{2} m v^2'    => '1/2 m v²',
    '10\,\text{m/s}'       => '10 m/s',
    '\hat{i}'              => "i\u{0302}",
    '\mu_k'                => 'μₖ',
    '\Delta x \to 0'       => 'Δ x → 0',
    'plain label'          => 'plain label',
];
foreach ($latex as $in => $want) {
    $got = SvgSanitizer::latexToText($in);
    check('label "' . $in . '" -> "' . $want . '"', $got === $want, $got);
}
$fig = SvgSanitizer::clean('<svg viewBox="0 0 100 50"><text x="5" y="20">\vec{v}</text><text x="40" y="20">30^\circ</text><text x="5" y="40">$\vec{w}$ <tspan>m_1</tspan></text></svg>');
check('a figure\'s labels come out without LaTeX', $fig !== null && !str_contains($fig, '\\') && !str_contains($fig, '$')
    && str_contains($fig, '30°') && str_contains($fig, 'm₁'), (string)$fig);
// The combining arrow is an empty box in many fonts: a vector is drawn as
// the letter with a small raised arrow instead.
check('a vector label is the letter with a raised arrow', str_contains((string)$fig, '<tspan>v</tspan><tspan dx="-0.65em" dy="-0.85em" font-size="70%">→</tspan>')
    && !str_contains((string)$fig, "\u{20D7}"), (string)$fig);
check('text after a vector, even in the next tspan, comes back to the baseline', str_contains((string)$fig, '<tspan dy="0.6em" dx="0.05em"> </tspan><tspan>m₁</tspan>'), (string)$fig);
$mid = (string)SvgSanitizer::clean('<svg viewBox="0 0 9 9"><text>\vec{a} + b</text></svg>');
check('text right after a vector in the same label comes back down', str_contains($mid, '<tspan dy="0.6em" dx="0.05em"> + b</tspan>'), $mid);
check('a vector inside the generator\'s own SVG survives a second clean', SvgSanitizer::clean((string)$fig) === $fig);

// ---- circuits, described and drawn here (CircuitDrawer) --------------------------
// The example the figure rules give the model must draw.
$example = '{"circuit":[{"kind":"resistor","from":[1,0],"to":[3,0],"label":"R₁"},{"kind":"wire","from":[1,0],"to":[1,1]},{"kind":"resistor","from":[1,1],"to":[3,1],"label":"R₂","label_side":"below"},{"kind":"wire","from":[3,1],"to":[3,0]},{"kind":"resistor","from":[3,0],"to":[5,0],"label":"R₃"},{"kind":"wire","from":[5,0],"to":[5,2]},{"kind":"wire","from":[5,2],"to":[3,2]},{"kind":"cell","from":[3,2],"to":[2,2],"label":"E = 12 V","label_side":"below"},{"kind":"wire","from":[2,2],"to":[0,2]},{"kind":"wire","from":[0,2],"to":[0,0]},{"kind":"wire","from":[0,0],"to":[1,0]}]}';
$err = null;
$svg = CircuitDrawer::render($example, $err);
check('circuit: the rules\' own example draws', $svg !== null, (string)$err);
check('circuit: three zigzag resistors, no boxes', substr_count((string)$svg, 'l3,-6 l6,12') === 3 && !str_contains((string)$svg, '<rect'));
check('circuit: a dot at each of the two junctions', substr_count((string)$svg, 'r="3.5"') === 2, (string)substr_count((string)$svg, 'r="3.5"'));
check('circuit: the cell is two plates in the wire', str_contains((string)$svg, 'stroke-width="4"') && str_contains((string)$svg, 'E = 12 V'));
check('circuit: it survives the sanitizer unchanged', SvgSanitizer::clean((string)$svg) === $svg);
$bad = [
    'a wire left hanging'          => [['kind' => 'resistor', 'from' => [0, 0], 'to' => [2, 0]], ['kind' => 'wire', 'from' => [2, 0], 'to' => [2, 1]]],
    'a wire into a resistor\'s middle' => [['kind' => 'resistor', 'from' => [0, 0], 'to' => [2, 0]], ['kind' => 'wire', 'from' => [1, 0], 'to' => [1, 1]],
                                       ['kind' => 'wire', 'from' => [1, 1], 'to' => [0, 1]], ['kind' => 'wire', 'from' => [0, 1], 'to' => [0, 0]], ['kind' => 'wire', 'from' => [2, 0], 'to' => [2, 1]], ['kind' => 'wire', 'from' => [2, 1], 'to' => [1, 1]]],
    'two components on one stretch' => [['kind' => 'resistor', 'from' => [0, 0], 'to' => [2, 0]], ['kind' => 'resistor', 'from' => [1, 0], 'to' => [3, 0]],
                                        ['kind' => 'wire', 'from' => [3, 0], 'to' => [3, 1]], ['kind' => 'wire', 'from' => [3, 1], 'to' => [0, 1]], ['kind' => 'wire', 'from' => [0, 1], 'to' => [0, 0]]],
    'a resistor too short for its symbol' => [['kind' => 'resistor', 'from' => [0, 0], 'to' => [0.5, 0]]],
    'a point that is not a half step' => [['kind' => 'wire', 'from' => [0, 0], 'to' => [1.3, 0]]],
    'two pieces crossing'          => [['kind' => 'wire', 'from' => [0, 0], 'to' => [2, 2]], ['kind' => 'wire', 'from' => [0, 2], 'to' => [2, 0]],
                                       ['kind' => 'wire', 'from' => [2, 2], 'to' => [2, 0]], ['kind' => 'wire', 'from' => [0, 2], 'to' => [0, 0]]],
    'a point off the grid'         => [['kind' => 'wire', 'from' => [0, 0], 'to' => [12, 0]]],
    'an unknown part'              => [['kind' => 'transistor', 'from' => [0, 0], 'to' => [1, 0]]],
    'a terminal joined to nothing' => [['kind' => 'wire', 'from' => [0, 0], 'to' => [1, 0]], ['kind' => 'wire', 'from' => [1, 0], 'to' => [1, 1]], ['kind' => 'wire', 'from' => [1, 1], 'to' => [0, 1]], ['kind' => 'wire', 'from' => [0, 1], 'to' => [0, 0]], ['kind' => 'terminal', 'at' => [5, 5], 'label' => 'A']],
    'not a circuit at all'         => 'hello',
];
foreach ($bad as $name => $spec) {
    $err = null;
    check('circuit refused: ' . $name, CircuitDrawer::render($spec, $err) === null && $err !== null, (string)$err);
}
// What a model gets wrong in the writing but not the meaning is mended.
$loop = static fn(array $extra) => array_merge([
    ['kind' => 'resistor', 'from' => [0, 0], 'to' => [2, 0], 'label' => 'R'],
    ['kind' => 'wire', 'from' => [2, 0], 'to' => [2, 2]],
    ['kind' => 'cell', 'from' => [2, 2], 'to' => [0, 2], 'label' => '6 V'],
    ['kind' => 'wire', 'from' => [0, 2], 'to' => [0, 0]],
], $extra);
$plain = CircuitDrawer::render($loop([]));
$err = null;
check('mended: a wire laid along a component\'s stretch', CircuitDrawer::render($loop([['kind' => 'wire', 'from' => [0, 0], 'to' => [2, 0]]]), $err) === $plain, (string)$err);
$err = null;
check('mended: a wire drawn twice', CircuitDrawer::render($loop([['kind' => 'wire', 'from' => [2, 2], 'to' => [2, 0]]]), $err) === $plain, (string)$err);
$err = null;
$shifted = array_map(static function ($p) { foreach (['from', 'to'] as $k) { $p[$k][1] -= 2; } return $p; }, $loop([]));
check('mended: rows above the top (negative) are moved down', CircuitDrawer::render($shifted, $err) === $plain, (string)$err);
$err = null;
$halves = CircuitDrawer::render([['kind' => 'resistor', 'from' => [0, 0], 'to' => [1.5, 0]], ['kind' => 'wire', 'from' => [1.5, 0], 'to' => [1.5, 1.5]],
    ['kind' => 'cell', 'from' => [1.5, 1.5], 'to' => [0, 1.5]], ['kind' => 'wire', 'from' => [0, 1.5], 'to' => [0, 0]]], $err);
check('half-step points are points', $halves !== null, (string)$err);

// Physics, not only drawing: a part joined across by wire alone is shorted.
$err = null;
check('refused: a bulb shorted by a wire (a voltmeter\'s return dropped beside it)', CircuitDrawer::render($loop([
    ['kind' => 'wire', 'from' => [2, 0], 'to' => [3, 0]], ['kind' => 'bulb', 'from' => [3, 0], 'to' => [5, 0], 'label' => 'L'],
    ['kind' => 'wire', 'from' => [5, 0], 'to' => [5, 2]], ['kind' => 'wire', 'from' => [5, 2], 'to' => [2, 2]],
]), $err) === null && str_contains((string)$err, 'bulb "L" is shorted'), (string)$err);
$err = null;
$v = CircuitDrawer::render($loop([['kind' => 'wire', 'from' => [0, 0], 'to' => [0, -1]], ['kind' => 'voltmeter', 'from' => [0, -1], 'to' => [2, -1]],
    ['kind' => 'wire', 'from' => [2, -1], 'to' => [2, 0]]]), $err);
check('a voltmeter in its own branch across the resistor is fine', $v !== null, (string)$err);
// The unit in a label decides the kind.
$err = null;
$cap = (string)CircuitDrawer::render([['kind' => 'resistor', 'from' => [0, 0], 'to' => [2, 0], 'label' => '3 μF'], ['kind' => 'wire', 'from' => [2, 0], 'to' => [2, 1]],
    ['kind' => 'battery', 'from' => [2, 1], 'to' => [0, 1], 'label' => '12 V'], ['kind' => 'wire', 'from' => [0, 1], 'to' => [0, 0]]], $err);
check('a "resistor" labelled 3 μF is drawn as a capacitor', $cap !== '' && !str_contains($cap, 'l3,-6 l6,12') && str_contains($cap, '3 μF'), $cap ?: (string)$err);
// A potentiometer: a thick resistance wire, a driver cell, a jockey touching part-way.
$err = null;
$pot = CircuitDrawer::render([
    ['kind' => 'terminal', 'at' => [0, 2], 'label' => 'A'], ['kind' => 'terminal', 'at' => [6, 2], 'label' => 'B'],
    ['kind' => 'resistance_wire', 'from' => [0, 2], 'to' => [6, 2], 'label_side' => 'below'],
    ['kind' => 'wire', 'from' => [0, 2], 'to' => [0, 0]], ['kind' => 'cell', 'from' => [0, 0], 'to' => [3, 0], 'label' => '4 V'],
    ['kind' => 'rheostat', 'from' => [3, 0], 'to' => [6, 0], 'label' => 'Rh'], ['kind' => 'wire', 'from' => [6, 0], 'to' => [6, 2]],
    ['kind' => 'wire', 'from' => [0, 2], 'to' => [0, 4]], ['kind' => 'cell', 'from' => [0, 4], 'to' => [2, 4], 'label' => 'E', 'label_side' => 'below'],
    ['kind' => 'galvanometer', 'from' => [2, 4], 'to' => [4, 4]], ['kind' => 'wire', 'from' => [4, 4], 'to' => [4, 3]],
    ['kind' => 'jockey', 'from' => [4, 3], 'to' => [4, 2]],
], $err);
check('a potentiometer with a jockey on its wire draws', $pot !== null && str_contains((string)$pot, 'stroke-width="3.5"') && substr_count((string)$pot, 'marker-end="url(#arrow)"') >= 2, (string)$err);
$err = null;
check('refused: a plain wire ending part-way along a resistance wire', CircuitDrawer::render([
    ['kind' => 'resistance_wire', 'from' => [0, 2], 'to' => [4, 2]], ['kind' => 'wire', 'from' => [2, 0], 'to' => [2, 2]],
    ['kind' => 'cell', 'from' => [0, 0], 'to' => [2, 0]], ['kind' => 'wire', 'from' => [0, 0], 'to' => [0, 2]], ['kind' => 'wire', 'from' => [4, 2], 'to' => [4, 0]],
    ['kind' => 'wire', 'from' => [4, 0], 'to' => [2, 0]],
], $err) === null && str_contains((string)$err, 'only a jockey'), (string)$err);
$err = null;
$m = (string)CircuitDrawer::render([['kind' => 'ammeter', 'from' => [0, 0], 'to' => [2, 0], 'label' => 'A'], ['kind' => 'wire', 'from' => [2, 0], 'to' => [2, 1]],
    ['kind' => 'cell', 'from' => [2, 1], 'to' => [0, 1]], ['kind' => 'wire', 'from' => [0, 1], 'to' => [0, 0]]], $err);
check('a meter label that repeats its letter is dropped', substr_count($m, '>A</text>') === 1, $m);
$err = null;
$edge = (string)CircuitDrawer::render([['kind' => 'cell', 'from' => [0, 0], 'to' => [0, 2], 'label' => 'E = 12 V', 'label_side' => 'left'],
    ['kind' => 'wire', 'from' => [0, 2], 'to' => [2, 2]], ['kind' => 'resistor', 'from' => [2, 2], 'to' => [2, 0], 'label' => 'R'], ['kind' => 'wire', 'from' => [2, 0], 'to' => [0, 0]]], $err);
preg_match('/viewBox="(-?[\d.]+) /', $edge, $vb);
check('a label at the left edge is inside the frame, not cut off', isset($vb[1]) && (float)$vb[1] < 0 && str_contains($edge, 'E = 12 V'), $edge);

// A Wheatstone bridge as textbooks draw it: a diamond, the cell routed round below.
$bridge = [
    ['kind' => 'resistor', 'from' => [0, 2], 'to' => [2, 0], 'label' => 'P'],
    ['kind' => 'resistor', 'from' => [2, 0], 'to' => [4, 2], 'label' => 'Q'],
    ['kind' => 'resistor', 'from' => [0, 2], 'to' => [2, 4], 'label' => 'R', 'label_side' => 'below'],
    ['kind' => 'resistor', 'from' => [2, 4], 'to' => [4, 2], 'label' => 'S', 'label_side' => 'below'],
    ['kind' => 'galvanometer', 'from' => [2, 0], 'to' => [2, 4], 'label' => 'G'],
    ['kind' => 'wire', 'from' => [0, 2], 'to' => [0, 5]],
    ['kind' => 'cell', 'from' => [0, 5], 'to' => [4, 5], 'label' => '2 V', 'label_side' => 'below'],
    ['kind' => 'wire', 'from' => [4, 5], 'to' => [4, 2]],
];
$err = null;
$b = CircuitDrawer::render($bridge, $err);
check('circuit: a Wheatstone bridge drawn as a diamond', $b !== null && substr_count((string)$b, 'l3,-6 l6,12') === 4 && substr_count((string)$b, 'r="3.5"') === 4, (string)$err);
$err = null;
$t = CircuitDrawer::render([['kind' => 'terminal', 'at' => [0, 0], 'label' => 'A'], ['kind' => 'resistor', 'from' => [0, 0], 'to' => [2, 0], 'label' => '6 \Omega'], ['kind' => 'terminal', 'at' => [2, 0], 'label' => 'B']], $err);
check('circuit: terminals may end a wire; LaTeX in labels becomes text', $t !== null && str_contains($t, '6 Ω') && substr_count($t, 'r="4"') === 2, (string)$err);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
