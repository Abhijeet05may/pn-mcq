<?php
// Unit checks for the AI fixer's guards and free checks.
//     php tools/test_aifix_units.php
require __DIR__ . '/../config/config.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}
@mkdir(UPLOAD_DIR . '/questions', 0755, true);
$img = 'uploads/questions/zz_fix_' . bin2hex(random_bytes(4)) . '.png';
file_put_contents(APP_ROOT . '/' . $img, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));

$q = [
    'question_type' => 'single', 'difficulty' => 'easy', 'correct_options' => '2', 'options_in_figure' => 0,
    'question' => "A block of mass 5 kg is pulled with teh force shown.\n[[img:$img]]\nFind its acceleration.",
    'option1' => '$1\,m/s^2$', 'option2' => '$2\,m/s^2$', 'option3' => 'Zero', 'option4' => 'Cannot be found',
    'option5' => '', 'option6' => '',
    'solution' => "Use the table:\n[[table]]\n<table><tr><td>F</td><td>10 N</td></tr><tr><td>m</td><td>5 kg</td></tr></table>\n[[/table]]\nSo a = 2.",
];
$fix = static fn(array $fixed, array $extra = []) => AiFixer::judge($q, $extra + ['issues' => [], 'fixed' => $fixed, 'proposal' => null, 'my_answer' => [2], 'confidence' => 'high']);

try {
    $good = $fix(['question' => "A block of mass 5 kg is pulled with the force shown.\n[[img:$img]]\nFind its acceleration."]);
    check('spelling fix kept', isset($good['fixed']['question']) && $good['guard_notes'] === [], json_encode($good['guard_notes']));

    $r = $fix(['question' => "A block of mass 3 kg is pulled with the force shown.\n[[img:$img]]\nFind its acceleration."]);
    check('5 kg -> 3 kg rejected', !isset($r['fixed']['question']) && str_contains(implode(' ', $r['guard_notes']), 'number'), json_encode($r['guard_notes']));
    check('...and offered only as a proposal to read', str_contains((string)($r['proposal']['question'] ?? ''), '3 kg')
        && str_contains((string)($r['proposal']['reason'] ?? ''), 'a number changed'), json_encode($r['proposal']));

    $r = $fix(['question' => "A block of mass 5 kg is pulled with the force shown.\nFind its acceleration."]);
    check('dropping a picture marker rejected', !isset($r['fixed']['question']) && str_contains(implode(' ', $r['guard_notes']), 'picture'), json_encode($r['guard_notes']));

    $r = $fix(['option3' => 'Cannot be found', 'option4' => 'Zero']);
    check('swapping options rejected', !isset($r['fixed']['option3']) && !isset($r['fixed']['option4']), json_encode($r['fixed']));
    $r = $fix(['option1' => '$2\,m/s^2$', 'option2' => '$1\,m/s^2$']);
    check('swapping numeric options rejected', !isset($r['fixed']['option1']) && !isset($r['fixed']['option2']));

    $r = $fix(['solution' => "Use the table:\n[[table]]\n<table><tr><td>F</td><td>10 N</td></tr></table>\n[[/table]]\nSo a = 2."]);
    check('removing a table row rejected', !isset($r['fixed']['solution']), json_encode($r['guard_notes']));
    $r = $fix(['solution' => "Use the table:\n[[table]]\n<table><tr><td>F</td><td>12 N</td></tr><tr><td>m</td><td>5 kg</td></tr></table>\n[[/table]]\nSo a = 2."]);
    check('changing a number in a table rejected', !isset($r['fixed']['solution']));
    $r = $fix(['solution' => "Use the table:\n[[table]]\n<table><tr><td>Force</td><td>10 N</td></tr><tr><td>mass</td><td>5 kg</td></tr></table>\n[[/table]]\nSo \$a = 2\$."]);
    check('fixing words inside a table kept', isset($r['fixed']['solution']), json_encode($r['guard_notes']));

    $r = $fix(['question' => "A block of mass 5 kg, resting on a smooth horizontal floor in a laboratory, is pulled with the force shown in the figure below by a student.\n[[img:$img]]\nFind its acceleration."]);
    check('a long change becomes a proposal, not a fix', !isset($r['fixed']['question']) && $r['proposal'] !== null && $r['proposal']['question'] !== null, json_encode([$r['guard_notes'], $r['proposal']]));

    $r = $fix(['correct_options' => '3', 'question_type' => 'multiple', 'chapter_id' => 9, 'difficulty' => 'hard']);
    check('key, type, chapter and level can never be in a fix', $r['fixed'] === []);
    $r = $fix(['option5' => 'An extra option']);
    check('filling an empty option is not a fix', $r['fixed'] === [] && $r['guard_notes'] !== []);

    $r = $fix([], ['my_answer' => [3]]);
    check('disagreeing answer flagged answer_suspect', $r['agrees'] === false && (bool)array_filter($r['issues'], static fn($i) => $i['type'] === 'answer_suspect'));

    $r = AiFixer::judge($q, ['proposal' => ['question' => 'Totally new question without the figure.', 'solution' => null, 'reason' => 'x'], 'my_answer' => [2]]);
    check('a proposal that drops a picture is discarded', $r['proposal'] === null, json_encode($r['guard_notes']));

    // ---- free checks ------------------------------------------------------------
    $codes = static fn(array $iss) => implode(' | ', array_map(static fn($i) => $i['field'] . ':' . $i['type'] . ':' . $i['detail'], $iss));
    $l = AiFixer::localIssues(['question_type' => 'single', 'question' => 'Find $\frac{1}{2$ of the value', 'option1' => 'a', 'option2' => '', 'option3' => 'c', 'option4' => 'd', 'solution' => '']);
    $s = $codes($l);
    check('free checks: odd $ / braces', str_contains($s, 'question:latex'), $s);
    check('free checks: empty option', str_contains($s, 'option2:incomplete'), $s);
    check('free checks: no solution', str_contains($s, 'solution:incomplete'), $s);
    $l = $codes(AiFixer::localIssues(['question_type' => 'single', 'question' => 'The current in the circuit shown is', 'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'solution' => 's']));
    check('free checks: figure mentioned, no picture; a stem running into its options is fine', str_contains($l, 'figure') && !str_contains($l, 'mid-sentence'), $l);
    $l = $codes(AiFixer::localIssues(['question_type' => 'single', 'question' => 'A block of mass 2 kg rests on a rough plane, and', 'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'solution' => 's']));
    check('free checks: a stem ending in "and" stops mid-sentence', str_contains($l, 'mid-sentence'), $l);
    $l = $codes(AiFixer::localIssues(['question_type' => 'single', 'question' => 'A block of mass 2 kg rests on a rough plane,', 'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'solution' => 's']));
    check('free checks: a stem ending in a comma stops mid-sentence', str_contains($l, 'mid-sentence'), $l);
    $l = AiFixer::localIssues(['question_type' => 'single', 'question' => "Find the force on the block.\n[[img:$img]]", 'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'solution' => 'F = ma.']);
    check('free checks: a clean question has none', $l === [], $codes($l));
    $l = $codes(AiFixer::localIssues(['question_type' => 'single', 'question' => "See [[img:uploads/questions/none.png]] here.", 'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'solution' => 'x.']));
    check('free checks: picture missing', str_contains($l, 'Picture missing'), $l);

    // ---- ticking several to accept ----------------------------------------------
    $f = static fn(string $types, array $more = []) => $more + ['status' => 'pending', 'fixed' => '{"question":"x"}', 'proposal' => null, 'fix_types' => $types];
    check('bulk: safe fixes can be ticked', AiFixer::bulkAcceptable($f('latex,grammar')));
    check('bulk: a missing-solution note does not stop it', AiFixer::bulkAcceptable($f('latex,format,incomplete')));
    check('bulk: a doubted answer stops it', !AiFixer::bulkAcceptable($f('latex,answer_suspect')));
    check('bulk: an ambiguous flag stops it', !AiFixer::bulkAcceptable($f('grammar,ambiguous')));
    check('bulk: a proposal stops it', !AiFixer::bulkAcceptable($f('latex,incomplete', ['proposal' => '{"question":"y"}'])));
    check('bulk: nothing to write, nothing to tick', !AiFixer::bulkAcceptable($f('incomplete', ['fixed' => null])));
    check('bulk: already decided', !AiFixer::bulkAcceptable($f('latex', ['status' => 'accepted'])));
} finally {
    @unlink(APP_ROOT . '/' . $img);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
