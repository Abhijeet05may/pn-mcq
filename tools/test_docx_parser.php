<?php
// The Word importer against tools/fixtures/*.docx (make them first with
// tools/fixtures/make_fixtures.php).   php tools/test_docx_parser.php [-v]
require __DIR__ . '/../config/config.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}

$token = bin2hex(random_bytes(8));
try {
    $p = new DocxParser($token);
    $qs = $p->parseQuestions(__DIR__ . '/fixtures/paper.docx', 'easy');
    $ans = $p->parseAnswers(__DIR__ . '/fixtures/key.docx');
    $qs = DocxParser::mergeAnswers($qs, $ans, 0.01);
    if (in_array('-v', $argv, true)) {
        foreach ($qs as $q) {
            echo "---- #{$q['position']} [{$q['question_type']}] key={$q['correct_options']}\n" . $q['question'] . "\nOPTS: "
                . implode(' | ', array_filter([$q['option1'], $q['option2'], $q['option3'], $q['option4']])) . "\nSOL: " . $q['solution']
                . "\nISSUES: " . implode('; ', $q['issues']) . "\n";
        }
    }
    check('11 questions read', count($qs) === 11, (string)count($qs));

    // (a) text - picture - text - picture - text in a solution
    $s = $qs[0]['solution'];
    check('solution keeps two pictures between its lines, in order',
        preg_match('/First.*\n\[\[img:uploads\/temp\/' . $token . '\/[a-f0-9]+\.png\]\]\nThen the graph.*\n\[\[img:[^\]]+\]\]\nSo the answer/s', $s) === 1, $s);
    check('no solution_image column used', $qs[0]['solution_image'] === null);
    check('q1 options and key', $qs[0]['option2'] === '4 m/s²' && $qs[0]['correct_options'] === '2', $qs[0]['option2'] . ' / ' . $qs[0]['correct_options']);
    $html = RichText::html($s, ['staff' => true]);
    check('solution renders text, figure, text, figure, text', preg_match('#First.*<figure.*Then the graph.*<figure.*So the answer#s', $html) === 1);

    // (b) table with merged cells and an equation
    $q2 = $qs[1]['question'];
    $t = RichText::tables($q2);
    check('q2 has one table, before the options', count($t) === 1 && $t[0] !== null && str_starts_with($q2, 'Use the data'), json_encode($t));
    check('header row as th', str_contains($q2, '<th>Quantity</th>'), $q2);
    check('merged down => rowspan="2", the merged cell dropped', str_contains($q2, 'rowspan="2"') && count($t[0][2]) === 2, json_encode($t[0]));
    check('merged right => colspan="3"', str_contains($q2, 'colspan="3"'));
    check('equation inside a cell as $...$', str_contains($q2, '\frac{1}{2}') && str_contains($q2, '$'), $q2);
    check('q2 options still read', $qs[1]['option3'] === '3 : 2' && $qs[1]['correct_options'] === '2');

    // (c) tables in both the question and the solution
    check('q3 table in the question', count(RichText::tables($qs[2]['question'])) === 1);
    check('q3 table in the solution, text after it', count(RichText::tables($qs[2]['solution'])) === 1 && str_ends_with($qs[2]['solution'], 'least resistivity.'), $qs[2]['solution']);
    check('q3 key', $qs[2]['correct_options'] === '1');

    // (d) the 2 × 2 options table is options, not a table
    check('2x2 options table read as options', $qs[3]['option1'] === '5 m' && $qs[3]['option4'] === '20 m' && !str_contains($qs[3]['question'], '[[table]]'),
        json_encode([$qs[3]['option1'], $qs[3]['option4'], $qs[3]['question']]));
    check('2x2 options question has no issues', $qs[3]['issues'] === [], implode('; ', $qs[3]['issues']));

    // (e) a picture inside a table cell
    check('picture inside a table cell kept as a marker', preg_match('/<td>\[\[img:uploads\/temp\/[^\]]+\]\]<\/td>/', $qs[4]['question']) === 1, $qs[4]['question']);
    check('q5 options read', $qs[4]['option4'] === 'Diode');

    // 1 × 4 numbered options table
    check('1x4 table numbered 1. to 4. read as options', $qs[5]['option2'] === 'Velocity' && $qs[5]['correct_options'] === '2', json_encode([$qs[5]['option2'], $qs[5]['issues']]));

    // nested table
    check('nested table flattened and flagged', str_contains($qs[6]['question'], 'inner one') && str_contains(implode(' ', $qs[6]['issues']), 'table inside a table'), implode('; ', $qs[6]['issues']));

    // text, picture, text, picture, text in the question
    $q8 = $qs[7]['question'];
    check('question keeps text-picture-text-picture-text', preg_match('/first figure\.\n\[\[img:[^\]]+\]\]\nNow compare.*\n\[\[img:[^\]]+\]\]\nWhich shows/s', $q8) === 1, $q8);
    check('q8 options read, no image column, no "more than one picture" issue', $qs[7]['option2'] === 'Second' && $qs[7]['image'] === null
        && !str_contains(implode(' ', $qs[7]['issues']), 'More than one'), implode('; ', $qs[7]['issues']));

    // (i) the question has its own figure AND every option is its own picture.
    $q9 = $qs[8];
    check('q9 keeps the question figure inline, not the single-figure column',
        preg_match('/output waveform Y is\n\[\[img:[^\]]+\]\]/', $q9['question']) === 1 && $q9['image'] === null, $q9['question']);
    check('q9 all four options are their own picture, no issues', $q9['option1'] === '' && $q9['option1_image'] !== null
        && $q9['option4_image'] !== null && $q9['issues'] === [], implode('; ', $q9['issues']));
    check('q9 key', $q9['correct_options'] === '1');

    // (j) each option is its own table.
    $q10 = $qs[9];
    check('q10 every option holds its own table, no issues', count(RichText::tables($q10['option1'])) === 1
        && count(RichText::tables($q10['option4'])) === 1 && $q10['issues'] === [], implode('; ', $q10['issues']));
    check('q10 options are not confused with each other', $q10['option1'] !== $q10['option2'], $q10['option1']);
    check('q10 key', $q10['correct_options'] === '2');

    // (k) three options are pictures, the fourth is plain text.
    $q11 = $qs[10];
    check('q11 three picture options and one text option, no issues',
        $q11['option1_image'] !== null && $q11['option3_image'] !== null
        && $q11['option4'] === 'None of these' && ($q11['option4_image'] ?? null) === null && $q11['issues'] === [],
        implode('; ', $q11['issues']));
    check('q11 key', $q11['correct_options'] === '4');

    // Every marker points at a staged file that exists.
    $all = [];
    foreach ($qs as $q) {
        $all = array_merge($all, RichText::images($q['question']), RichText::images($q['solution']));
    }
    check('every marker is a staged file that exists (' . count($all) . ')', count($all) === 6 && !array_filter($all, static fn($m) => !RichText::pathOk($m['path'])));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    ImageExtractor::discard($token);
}

// ---- DPP table layout: the paper as one table, the key as tables ------------
$token = bin2hex(random_bytes(8));
try {
    $p = new DocxParser($token);
    $dq = $p->parseQuestions(__DIR__ . '/fixtures/dpp_paper.docx', 'easy');
    $da = $p->parseAnswers(__DIR__ . '/fixtures/dpp_key.docx');
    $dm = DocxParser::mergeAnswers($dq, $da, 0.01);

    check('dpp: 5 questions read, numbered as printed', count($dq) === 5 && array_column($dq, 'position') === [1, 2, 3, 4, 5], json_encode(array_column($dq, 'position')));
    $allText = implode(' ', array_map(static fn($q) => $q['question'] . ' ' . $q['option1'], $dq));
    check('dpp: header tables left out', !str_contains($allText, 'CLASS') && !str_contains($allText, 'Topic'), $allText);
    check('dpp: two options to a row, fraction as LaTeX', $dq[0]['option2'] === '2g/7' && $dq[0]['option4'] === '7g' && str_contains($dq[0]['question'], '\frac{1}{7}')
        && $dq[0]['issues'] === [], json_encode([$dq[0]['question'], $dq[0]['option2'], $dq[0]['issues']]));
    check('dpp: picture under the question kept in it, four options to a row', preg_match('/in the figure\.\n\[\[img:[^\]]+\]\]/', $dq[1]['question']) === 1
        && $dq[1]['option3'] === '3 km/s' && $dq[1]['issues'] === [], json_encode([$dq[1]['question'], $dq[1]['issues']]));
    check('dpp: four picture options', ($dq[2]['option1_image'] ?? null) !== null && ($dq[2]['option4_image'] ?? null) !== null
        && $dq[2]['option1'] === '' && $dq[2]['issues'] === [], json_encode($dq[2]['issues']));
    check('dpp: one option to a row', $dq[3]['option1'] === 'Zero at that place' && $dq[3]['option4'] === 'Cancelled by the design of the satellite', $dq[3]['option4']);

    check('dpp: keys come from the answer-key table', array_column($dm, 'correct_options') === ['2', '3', '1', '3', '3'], json_encode(array_column($dm, 'correct_options')));
    check('dpp: solution keeps text, picture, text in order', preg_match('/^First find the neutral point\.\n\[\[img:[^\]]+\]\]\nThen use energy/', $dm[1]['solution']) === 1, $dm[1]['solution']);
    check('dpp: solution letter on the same line is taken off', $dm[2]['solution'] === 'Inside the sphere F grows with r.', $dm[2]['solution']);
    check('dpp: no solution row for 4 — the key still answers it, nothing shifted', $dm[3]['correct_options'] === '3' && $dm[3]['solution'] === ''
        && !str_contains(implode(' ', $dm[3]['issues']), 'No answer') && $dm[4]['solution'] === 'Escape speed is 11.2 km/s.', json_encode([$dm[3]['issues'], $dm[4]['solution']]));
    check('dpp: key table and solution disagree — flagged, table used', $dm[4]['correct_options'] === '3'
        && str_contains(implode(' ', $dm[4]['issues']), 'gives (c)') && str_contains(implode(' ', $dm[4]['issues']), 'starts with (d)'), implode(' | ', $dm[4]['issues']));
    check('dpp: questions that agree have no issues', $dm[0]['issues'] === [] && $dm[1]['issues'] === [] && $dm[2]['issues'] === [],
        json_encode([$dm[0]['issues'], $dm[1]['issues'], $dm[2]['issues']]));

    // The key alone, read by a fresh parser, is keyed by printed number.
    $aloneToken = bin2hex(random_bytes(8));
    $alone = (new DocxParser($aloneToken))->parseAnswers(__DIR__ . '/fixtures/dpp_key.docx');
    ImageExtractor::discard($aloneToken);
    check('dpp: key read on its own is keyed by question number', array_keys($alone) === [1, 2, 3, 4, 5] && $alone[4]['options'] === [3], json_encode(array_keys($alone)));

    // The old layout never reaches the DPP reader.
    $oldToken = bin2hex(random_bytes(8));
    $old = (new DocxParser($oldToken))->parseQuestions(__DIR__ . '/fixtures/paper.docx', 'easy');
    ImageExtractor::discard($oldToken);
    check('dpp: an ordinary Word-numbered paper still reads as before', count($old) === 11 && $old[0]['position'] === 1, (string)count($old));
} catch (Throwable $e) {
    check('dpp: no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    ImageExtractor::discard($token);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
