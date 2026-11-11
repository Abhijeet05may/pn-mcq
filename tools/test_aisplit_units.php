<?php
// The option splitter's guard (AiFixer::splitGuard / splitFromAnswer),
// without a model: a split is accepted only when it is the same text,
// spaces aside, with nothing but the labels taken out.
//
//     php tools/test_aisplit_units.php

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

$text = 'A ball is thrown up at $20\,m/s$. Find the height. (a) $10\,m$ (b) $20\,m$ (c) $30 m$ (d) $40\,m$';
$stem = 'A ball is thrown up at $20\,m/s$. Find the height.';
$opts = ['$10\,m$', '$20\,m$', '$30 m$', '$40\,m$'];

check('an honest split passes', AiFixer::splitGuard($text, $stem, $opts) === null);
check('spaces may differ', AiFixer::splitGuard($text, $stem . '  ', ['$10\,m$ ', ' $20\,m$', '$30  m$', '$40\,m$']) === null);
check('labels written a), A. and (1) pass too',
    AiFixer::splitGuard('Pick one. a) 1 b) 2 c) 3 d) 4', 'Pick one.', ['1', '2', '3', '4']) === null
    && AiFixer::splitGuard('Pick one. A. 1 B. 2 C. 3 D. 4', 'Pick one.', ['1', '2', '3', '4']) === null
    && AiFixer::splitGuard('Pick one. (1) x (2) y (3) z (4) w', 'Pick one.', ['x', 'y', 'z', 'w']) === null);

check('a changed number is refused', AiFixer::splitGuard($text, $stem, ['$10\,m$', '$20\,m$', '$35 m$', '$40\,m$']) !== null);
check('a corrected unit is refused', AiFixer::splitGuard($text, $stem, ['$10\,m$', '$20\,m$', '$30\,m$', '$40\,m$']) !== null);
check('a changed stem is refused', AiFixer::splitGuard($text, 'A ball is thrown upward at $20\,m/s$. Find the height.', $opts) !== null);
check('swapped options are refused', AiFixer::splitGuard($text, $stem, ['$20\,m$', '$10\,m$', '$30 m$', '$40\,m$']) !== null);
check('a dropped option is refused', AiFixer::splitGuard($text, $stem, ['$10\,m$', '$20\,m$', '$30 m$']) !== null);
check('text left out at the end is refused', AiFixer::splitGuard($text . ' (e) $50\,m$', $stem, $opts) !== null);
check('text added inside an option is refused', AiFixer::splitGuard($text, $stem, ['$10\,m$ only', '$20\,m$', '$30 m$', '$40\,m$']) !== null);
check('something other than a label between options is refused',
    AiFixer::splitGuard('Q. (a) 1 and also (b) 2 (c) 3 (d) 4', 'Q.', ['1', '2', '3', '4']) !== null);
check('an empty stem is refused', AiFixer::splitGuard($text, '', $opts) !== null);

// splitFromAnswer: the parts around the guard.
$r = AiFixer::splitFromAnswer($text, ['stem' => $stem, 'options' => $opts]);
check('an answer that passes comes back as stem and options', $r['ok'] && $r['stem'] === $stem && $r['options'] === $opts, json_encode($r));
$r = AiFixer::splitFromAnswer($text, ['stem' => $stem, 'options' => ['(a) $10\,m$', '(b) $20\,m$', '(c) $30 m$', '(d) $40\,m$']]);
check('labels left on the options are taken off', $r['ok'] && $r['options'] === $opts, json_encode($r));
$r = AiFixer::splitFromAnswer($text, ['stem' => null, 'options' => [], 'reason' => 'No labels.']);
check('"no options found" is reported with its reason', !$r['ok'] && str_contains((string)$r['error'], 'No labels.'));
$r = AiFixer::splitFromAnswer('Q. (a) 1 (b) 2 (c) 3', ['stem' => 'Q.', 'options' => ['1', '2', '3']]);
check('fewer than four options is refused', !$r['ok']);
$r = AiFixer::splitFromAnswer($text, ['stem' => $stem, 'options' => ['$10\,m$', 5, '$30 m$', '$40\,m$']]);
check('a non-text option is refused', !$r['ok']);

// Figures: the model sees "[Figure n]"; the split carries the marker back.
$withFig = "Look at the graph.\n[Figure 1]\n(a) 1 (b) 2 (c) 3 (d) 4";
$r = AiFixer::splitFromAnswer($withFig, ['stem' => "Look at the graph.\n[Figure 1]", 'options' => ['1', '2', '3', '4']],
    [1 => '[[img:uploads/questions/x.png|w=60]]']);
check('a figure marker is put back in the stem', $r['ok'] && str_contains((string)$r['stem'], '[[img:uploads/questions/x.png|w=60]]') && !str_contains((string)$r['stem'], '[Figure'), json_encode($r));
$r = AiFixer::splitFromAnswer($withFig, ['stem' => 'Look at the graph.', 'options' => ['1', '2', '3', '4']]);
check('dropping the figure is refused', !$r['ok']);

echo "\n$pass passed, $fail failed\n";
