<?php
// Stand-in for the Claude, OpenAI and Gemini APIs, for local tests only.
// Works out which one is being called from the request's shape and
// answers in that provider's format. Never deployed (tools/).
//
// The question generator's mock is steered by words in the teacher's
// instruction: MOCK:malformed, MOCK:baditem, MOCK:dupes, MOCK:figure,
// MOCK:disagree, MOCK:changenum, MOCK:cosmetic, MOCK:busy, MOCK:slow,
// MOCK:notable, MOCK:nopassage, MOCK:offtopic. The type it writes is read
// from the request, as the real models must.
header('Content-Type: application/json');

// Model lists: the provider is told apart by its auth header.
if (($_GET['list'] ?? '') === 'models') {
    $h = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
    $key = $h['x-goog-api-key'] ?? (isset($h['authorization']) ? preg_replace('/^Bearer\s+/', '', $h['authorization']) : ($h['x-api-key'] ?? ''));
    if ($key === '' || $key === 'bad-key-0000') {
        http_response_code(401);
        echo json_encode(['error' => ['message' => 'invalid key']]);
        exit;
    }
    if (isset($h['x-goog-api-key'])) {
        echo json_encode(['models' => [
            ['name' => 'models/gemini-3.8-flash', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/gemini-2.5-pro', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/gemini-2.5-flash', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/text-embedding-004', 'supportedGenerationMethods' => ['embedContent']],
            ['name' => 'models/gemini-2.5-flash-image', 'supportedGenerationMethods' => ['generateContent']],
        ]]);
    } elseif (isset($h['authorization'])) {
        echo json_encode(['data' => [['id' => 'gpt-5'], ['id' => 'gpt-5-mini'], ['id' => 'whisper-1'], ['id' => 'text-embedding-3-small'], ['id' => 'gpt-4o-realtime-preview'], ['id' => 'dall-e-3']]]);
    } else {
        echo json_encode(['data' => [['id' => 'claude-opus-5-5'], ['id' => 'claude-sonnet-5-5'], ['id' => 'claude-haiku-5-5'], ['id' => 'claude-haiku-4-5']]]);
    }
    exit;
}

$req = json_decode(file_get_contents('php://input'), true) ?: [];

/** Text of a message content that may be a string or a list of blocks/parts. */
function mock_text($content): string
{
    if (is_string($content)) return $content;
    $out = '';
    foreach ((array)$content as $b) {
        if (isset($b['text']) && is_string($b['text'])) $out .= $b['text'] . "\n";
    }
    return $out;
}
function mock_images($content): int
{
    $n = 0;
    foreach ((array)$content as $b) {
        if (isset($b['inline_data']) || ($b['type'] ?? '') === 'image' || ($b['type'] ?? '') === 'image_url') $n++;
    }
    return $n;
}

$images = 0;
if (isset($req['contents'])) {
    $fmt = 'gemini';
    $key = $_SERVER['HTTP_X_GOOG_API_KEY'] ?? '';
    $system = mock_text($req['systemInstruction']['parts'] ?? []);
    $user = mock_text($req['contents'][0]['parts'] ?? []);
    $images = mock_images($req['contents'][0]['parts'] ?? []);
} elseif (($req['messages'][0]['role'] ?? '') === 'system') {
    $fmt = 'openai';
    // Apache under XAMPP does not pass Authorization into $_SERVER.
    $hdrs = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
    $key = preg_replace('/^Bearer\s+/', '', $hdrs['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    $system = mock_text($req['messages'][0]['content']);
    $user = mock_text($req['messages'][1]['content'] ?? '');
    $images = mock_images($req['messages'][1]['content'] ?? []);
} else {
    $fmt = 'claude';
    $key = ($_SERVER['HTTP_ANTHROPIC_VERSION'] ?? '') !== '' ? ($_SERVER['HTTP_X_API_KEY'] ?? '') : '';
    $system = mock_text($req['system'] ?? '');
    $user = mock_text($req['messages'][0]['content'] ?? '');
    $images = mock_images($req['messages'][0]['content'] ?? []);
}

if ($key === '' || $key === 'bad-key-0000') {
    if ($fmt === 'gemini') {
        // As Google does: a bad key is a 400, told apart only by its reason.
        http_response_code(400);
        echo json_encode(['error' => ['code' => 400, 'message' => 'API key not valid. Please pass a valid API key.', 'status' => 'INVALID_ARGUMENT',
            'details' => [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'API_KEY_INVALID']]]]);
        exit;
    }
    http_response_code(401);
    echo json_encode(['error' => ['message' => 'invalid key']]);
    exit;
}
$modelName = (string)($req['model'] ?? ($_GET['model'] ?? ''));
if (str_contains($modelName, 'nosuchmodel')) {
    http_response_code(404);
    echo json_encode(['error' => ['message' => 'model not found']]);
    exit;
}
// Limits, the way Gemini reports them.
if (str_contains($modelName, 'quota-day')) {
    http_response_code(429);
    echo json_encode(['error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'You exceeded your current quota.',
        'details' => [['@type' => 'type.googleapis.com/google.rpc.QuotaFailure', 'violations' => [['quotaId' => 'GenerateRequestsPerDayPerProjectPerModel-FreeTier']]]]]]);
    exit;
}
if (str_contains($modelName, 'quota-min')) {
    http_response_code(429);
    echo json_encode(['error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Quota exceeded.',
        'details' => [['@type' => 'type.googleapis.com/google.rpc.QuotaFailure', 'violations' => [['quotaId' => 'GenerateRequestsPerMinutePerProjectPerModel-FreeTier']]],
                      ['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '30s']]]]);
    exit;
}
if (str_contains($modelName, 'overloaded')) {
    http_response_code(503);
    echo json_encode(['error' => ['code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'The model is overloaded.']]);
    exit;
}
// Which model answered, for tests that switch models.
header('X-Mock-Model: ' . $modelName);
if (str_contains($user, 'MOCK:busy')) {
    http_response_code(503);
    echo json_encode(['error' => ['message' => 'overloaded']]);
    exit;
}
if (str_contains($user, 'MOCK:slow')) {
    sleep(8);
}
if (str_contains($modelName, 'slowmodel')) {
    sleep(20);
}

/** A question the mock can also solve: the answer is carried in a [ref:...] tag. */
function mock_question(int $i, string $flag): array
{
    $words = ['amber', 'basalt', 'cedar', 'delta', 'ember', 'fjord', 'garnet', 'harbor', 'indigo', 'jasper', 'kestrel', 'lagoon',
        'meadow', 'nectar', 'onyx', 'pebble', 'quartz', 'russet', 'saffron', 'tundra', 'umber', 'violet', 'willow', 'xenon',
        'yarrow', 'zephyr', 'aspen', 'bramble', 'cobalt', 'dune', 'elm', 'fern', 'glacier', 'heather', 'iris', 'juniper',
        'kelp', 'lichen', 'maple', 'nimbus', 'oak', 'pine', 'quill', 'reed', 'sorrel', 'thistle', 'umbra', 'vale', 'wren', 'yew'];
    shuffle($words);
    $setting = implode(' ', array_slice($words, 0, 9));
    $kinds = [
        ['A body moves at $%d\,\text{m/s}$ for $%d\,\text{s}$. How far does it go?', 'm', fn($a, $b) => $a * $b],
        ['A force of $%d\,\text{N}$ acts on a mass of $%d\,\text{kg}$. Find the acceleration in $\text{m/s}^2$ times the mass squared.', '', fn($a, $b) => $a * $b],
        ['Current $%d\,\text{A}$ flows through $%d\,\Omega$. Find the voltage.', 'V', fn($a, $b) => $a * $b],
        ['A spring of constant $%d\,\text{N/m}$ is stretched by $%d\,\text{m}$. Find the force.', 'N', fn($a, $b) => $a * $b],
    ];
    [$tpl, $unit, $f] = $kinds[$i % count($kinds)];
    $a = random_int(2, 9);
    $b = random_int(2, 9);
    $ans = $f($a, $b);
    $vals = [$ans, $ans + 1, $ans * 2, $ans + 3];
    shuffle($vals);
    $correct = array_search($ans, $vals, true) + 1;
    return [
        'question'     => sprintf($tpl, $a, $b) . " Setting: $setting. [ref:a{$correct}{$flag}]",
        'options'      => array_map(fn($v) => '$' . $v . ($unit ? '\,\text{' . $unit . '}' : '') . '$', $vals),
        'correct'      => [$correct],
        'solution'     => 'Multiply: $' . $a . ' \times ' . $b . ' = ' . $ans . '$.',
        'question_svg' => null,
        'solution_svg' => null,
        'subtopic'     => 'mock',
    ];
}

if (str_contains($system, 'You read one page of a printed question paper')) {
    // The PDF reader (lib/PdfImport.php). Page 1: a question with a figure (and
    // a marker the reader must not keep) and a numerical one with its answer
    // printed; page 2 starts with the end of a question; a key page gives
    // answers; page 9 is not JSON; a request without the page's picture is refused.
    preg_match('/^PAGE (\d+)/m', $user, $pm);
    $pg = (int)($pm[1] ?? 1);
    if ($images === 0) {
        $text = 'No picture of the page was sent.';
    } elseif ($pg === 9) {
        $text = 'Sorry, I cannot read this page.';
    } elseif (str_contains($user, 'PAGE KIND: answer key')) {
        $text = json_encode(['continued' => '', 'questions' => [], 'key' => [['no' => '1', 'answer' => '(c)'], ['no' => '4', 'answer' => 'b']]]);
    } elseif ($pg === 2) {
        $text = json_encode(['continued' => 'and the speed is measured at the bottom.', 'questions' => [
            ['no' => '3', 'type' => 'multiple', 'question' => 'Which of these are vectors?', 'options' => ['Force', 'Mass', 'Velocity', 'Time'], 'options_in_figure' => false, 'answer' => null, 'solution' => null, 'figure' => null],
            ['no' => '4', 'type' => 'single', 'question' => 'The graphs are shown. Which is right?', 'options' => [], 'options_in_figure' => true, 'answer' => 'a', 'solution' => null, 'figure' => ['x' => 0.1, 'y' => 0.5, 'w' => 0.8, 'h' => 0.3]],
        ], 'key' => []]);
    } else {
        $text = json_encode(['continued' => '', 'questions' => [
            ['no' => '1', 'type' => 'single', 'question' => 'A block of $2\,\text{kg}$ is pulled as shown in the figure [[img:uploads/x.png]]. Find the friction.', 'options' => ['1 N', '2 N', '3 N', '4 N'], 'options_in_figure' => false, 'answer' => null, 'solution' => null, 'figure' => ['x' => 0.1, 'y' => 0.2, 'w' => 0.5, 'h' => 0.25]],
            ['no' => '2', 'type' => 'numerical', 'question' => 'A ball rolls down a slope', 'options' => [], 'answer' => '4.5', 'solution' => '$v = 4.5$', 'figure' => null],
        ], 'key' => []]);
    }
} elseif (str_contains($system, 'You divide one multiple-choice question')) {
    // The option splitter. Splits honestly on (a)-(d); MOCKSPLIT: words in
    // the text make it misbehave: changenum alters a number, drop leaves an
    // option out, none finds no options, keeplabel leaves the labels on.
    $text = preg_replace('/^TEXT:\n/', '', trim($user));
    $parts = preg_split('/\(([a-f])\)/', $text);
    $stem = trim((string)array_shift($parts));
    $opts = array_map('trim', $parts);
    if (str_contains($text, 'MOCKSPLIT:keeplabel')) {
        foreach ($opts as $i => $o) { $opts[$i] = '(' . chr(97 + $i) . ') ' . $o; }
    }
    if (str_contains($text, 'MOCKSPLIT:changenum') && $opts) { $opts[0] = preg_replace('/\d/', '7', $opts[0], 1); }
    if (str_contains($text, 'MOCKSPLIT:drop')) { array_pop($opts); $opts[] = 'something new'; }
    $text = json_encode(str_contains($text, 'MOCKSPLIT:none')
        ? ['stem' => null, 'options' => [], 'reason' => 'No labelled options.']
        : ['stem' => $stem, 'options' => $opts, 'reason' => '']);
} elseif (str_contains($system, 'You sort questions into the topics of a')) {
    // Topic sorting (Topic::sortQuestions()). A question naming a topic goes on
    // it; MOCKTOPIC:none gives null, MOCKTOPIC:bogus a topic that is not listed,
    // anything else the first topic. An extra row for a question not asked is added.
    preg_match_all('/^T(\d+): (.+)$/m', $user, $tm, PREG_SET_ORDER);
    preg_match_all('/^Q(\d+): (.*)$/m', $user, $qm, PREG_SET_ORDER);
    $rows = [];
    foreach ($qm as [, $qid, $qtext]) {
        $pick = $tm ? (int)$tm[0][1] : null;
        foreach ($tm as [, $tid, $tname]) {
            if (stripos($qtext, trim($tname)) !== false) {
                $pick = (int)$tid;
            }
        }
        if (str_contains($qtext, 'MOCKTOPIC:none')) $pick = null;
        if (str_contains($qtext, 'MOCKTOPIC:bogus')) $pick = 987654;
        $rows[] = ['id' => (int)$qid, 'topic' => $pick];
    }
    $rows[] = ['id' => 999999999, 'topic' => $tm ? (int)$tm[0][1] : null];
    $text = json_encode(['q' => $rows]);
} elseif (str_contains($system, 'several at a time, to decide which ones need a closer look')) {
    // The fixer's quick check. A question passes unless it carries a
    // MOCKFIX: or MOCKSCREEN:bad word; MOCKFIX:wrongkey answers another
    // option; MOCKSCREEN:skip is left out of the reply. Seen images are
    // counted, so a test can tell they were sent.
    $results = [];
    preg_match_all('/=== QUESTION id=(\d+) ===\n(.*?)(?=\n=== QUESTION id=|\z)/s', $user, $blocks, PREG_SET_ORDER);
    foreach ($blocks as $b) {
        [$all, $id, $body] = $b;
        preg_match('/ANSWER KEY: ([\d.]+)/', $body, $km);
        $key = $km[1] ?? '1';
        if (str_contains($body, 'MOCKSCREEN:skip')) continue;
        $numeric = str_contains($body, 'Type: numerical');
        if (str_contains($body, 'MOCKFIX:wrongkey')) {
            $results[] = ['id' => (int)$id, 'ok' => false, 'answer' => [((int)$key % 4) + 1], 'problems' => ['answer'], 'note' => 'MOCK key looks wrong'];
        } elseif (str_contains($body, 'MOCKFIX:') || str_contains($body, 'MOCKSCREEN:bad')) {
            $results[] = ['id' => (int)$id, 'ok' => false, 'answer' => [$numeric ? (float)$key : (int)$key], 'problems' => ['solution'], 'note' => 'MOCK doubt'];
        } else {
            $results[] = ['id' => (int)$id, 'ok' => true, 'answer' => [$numeric ? (float)$key : (int)$key]];
        }
    }
    $text = json_encode(['results' => $results, 'images_seen' => $images]);
} elseif (str_contains($system, 'multiple-choice questions for') && str_contains($system, 'You proofread ')) {
    // The fixer. Fields arrive as "QUESTION:\n…\n\nOPTION1:\n…"; seeded
    // mistakes and MOCKFIX: words in the question decide the answer.
    $fields = [];
    if (preg_match_all('/^(QUESTION|OPTION[1-6]|SOLUTION):\n(.*?)(?=\n\n(?:QUESTION|OPTION[1-6]|SOLUTION|ANSWER KEY):|\n\nANSWER KEY:)/sm', $user, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $x) { $fields[strtolower($x[1])] = $x[2] === '(empty)' ? '' : $x[2]; }
    }
    preg_match('/ANSWER KEY: (\d+)/', $user, $km);
    $key = (int)($km[1] ?? 1);
    $q = $fields['question'] ?? '';
    $fixed = array_fill_keys(['question', 'option1', 'option2', 'option3', 'option4', 'option5', 'option6', 'solution'], null);
    $issues = [];
    foreach ($fields as $f => $t) {
        $new = str_replace(['teh ', '\frac{1}{2$'], ['the ', '\frac{1}{2}$'], $t);
        if ($new !== $t) {
            $fixed[$f] = $new;
            $issues[] = ['field' => $f, 'type' => str_contains($t, 'teh ') ? 'grammar' : 'latex', 'detail' => 'MOCK fix'];
        }
    }
    if (str_contains($q, 'MOCKFIX:changenum')) { $fixed['question'] = preg_replace('/\d+/', '99', $q, 1); $issues[] = ['field' => 'question', 'type' => 'format', 'detail' => 'MOCK units']; }
    if (str_contains($q, 'MOCKFIX:dropimg'))   { $fixed['question'] = str_replace('[Figure 1]', '', $q) . ' '; $issues[] = ['field' => 'question', 'type' => 'format', 'detail' => 'MOCK tidy']; }
    if (str_contains($q, 'MOCKFIX:keepimg'))   { $fixed['question'] = str_replace('Lok at', 'Look at', $q); $issues[] = ['field' => 'question', 'type' => 'grammar', 'detail' => 'MOCK spelling']; }
    if (str_contains($q, 'MOCKFIX:swap'))      { $fixed['option1'] = $fields['option2'] ?? ''; $fixed['option2'] = $fields['option1'] ?? ''; $issues[] = ['field' => 'option1', 'type' => 'format', 'detail' => 'MOCK order']; }
    if (str_contains($q, 'MOCKFIX:droprow'))   { $fixed['solution'] = preg_replace('#<tr>.*?</tr>#', '', $fields['solution'] ?? '', 1); $issues[] = ['field' => 'solution', 'type' => 'format', 'detail' => 'MOCK table']; }
    if (str_contains($q, 'MOCKFIX:badlatex'))  { $fixed['question'] = str_replace('$v$', '$\frac{v}{$', $q); $issues[] = ['field' => 'question', 'type' => 'latex', 'detail' => 'MOCK latex']; }
    $proposal = ['question' => null, 'solution' => null, 'reason' => ''];
    if (str_contains($q, 'MOCKFIX:missing')) {
        $proposal = ['question' => $q . ' Its speed is 20 m/s.', 'solution' => null, 'reason' => 'The solution uses v = 20 m/s, which the question never gives.'];
        $issues[] = ['field' => 'question', 'type' => 'incomplete', 'detail' => 'MOCK missing value'];
    }
    if (str_contains($q, 'MOCKFIX:wrongsol')) {
        $proposal['solution'] = 'MOCK corrected working: $F = ma = 4\,N$.';
        $proposal['reason'] = 'The solution multiplies wrongly.';
        $issues[] = ['field' => 'solution', 'type' => 'wrong', 'detail' => 'MOCK wrong result'];
    }
    if (str_contains($q, 'MOCKFIX:wrongopt')) {
        $proposal['option3'] = '$5\,N$';
        $proposal['option5'] = 'an option the question does not have';
        $issues[] = ['field' => 'option3', 'type' => 'wrong', 'detail' => 'MOCK repeated option'];
    }
    $figure = ['problem' => null, 'for' => 'question', 'number' => null, 'detail' => ''];
    if (str_contains($q, 'MOCKFIX:figmissing')) {
        $figure = ['problem' => 'missing', 'for' => 'question', 'number' => null, 'detail' => 'MOCK: draw the block on the incline.'];
    }
    if (str_contains($q, 'MOCKFIX:figwrong')) {
        $figure = ['problem' => 'wrong', 'for' => 'question', 'number' => 1, 'detail' => 'MOCK: the angle shown is 60, the text says 30.'];
    }
    $mine = str_contains($q, 'MOCKFIX:wrongkey') ? ($key % 4) + 1 : $key;
    $text = json_encode(['issues' => $issues, 'fixed' => $fixed, 'proposal' => $proposal, 'figure' => $figure, 'svg_seen' => str_contains($user, 'SVG source of Figure'), 'my_answer' => [$mine],
        'confidence' => str_contains($q, 'MOCKFIX:lowconf') ? 'medium' : 'high']);
    if (str_contains($q, 'MOCKFIX:garbled')) {
        $text = '{"issues": [ {"field": "question", "detail": "cut';
    } elseif (str_contains($q, 'MOCKFIX:latex')) {
        // LaTeX with single backslashes, as models often write it.
        $text = '{"issues":[{"field":"question","type":"latex","detail":"\alpha and \frac look fine"}],"fixed":{},"proposal":null,"my_answer":[' . $mine . '],"confidence":"high"}';
    }
} elseif (str_contains($system, 'You draw figures for science')) {
    // The rules and the subject must reach the model; without them the drawing is unusable.
    $circuitRule = 'Circuits: never draw a circuit in SVG';
    if (str_contains($user, 'MOCKFIG:circuit')) {
        // A circuit is described, not drawn, labelled with the question's own
        // first two numbers. MOCKFIG:dangling leaves a wire hanging;
        // MOCKFIG:wrongvalue labels a value the question does not give,
        // until it is sent back.
        preg_match('/Question:\n(.*)/', $user, $qm);
        preg_match_all('/\d+/', $qm[1] ?? '', $nums);
        [$v1, $v2] = [$nums[0][0] ?? '1', $nums[0][1] ?? ($nums[0][0] ?? '1')];
        $resent = str_contains($user, 'could not be used');
        $text = json_encode(['circuit' => [
            ['kind' => 'resistor', 'from' => [0, 0], 'to' => [2, 0], 'label' => (str_contains($user, 'MOCKFIG:wrongvalue') && !$resent ? '99' : $v1) . ' \Omega'],
            ['kind' => 'wire', 'from' => [2, 0], 'to' => [2, 1]],
            ['kind' => 'cell', 'from' => [2, 1], 'to' => [0, 1], 'label' => $v2 . ' V'],
            str_contains($user, 'MOCKFIG:dangling') ? ['kind' => 'wire', 'from' => [0, 1], 'to' => [0, 2]] : ['kind' => 'wire', 'from' => [0, 1], 'to' => [0, 0]],
        ]]);
    } else {
        // A model that answers the same broken drawing when sent back (the
        // generator's MOCK:badfig figure) stays broken.
        $stubborn = str_contains($user, 'BADFIG') || (str_contains($user, 'could not be used') && str_contains($user, 'not closed'));
        $text = $stubborn || str_contains($user, 'MOCKFIG:broken') || !str_contains($system, $circuitRule) || !str_contains($user, 'Subject: ')
            ? json_encode(['svg' => '<svg><text>not closed'])
            : json_encode(['svg' => '<svg viewBox="0 0 240 120" width="240" height="120"><defs><marker id="arrow" markerWidth="6" markerHeight="6" refX="5" refY="3" orient="auto"><path d="M0,0 L6,3 L0,6 z" fill="#000"/></marker></defs>'
                . '<line x1="20" y1="100" x2="200" y2="100" stroke="#000" stroke-width="2" marker-end="url(#arrow)"/><text x="120" y="40" font-family="sans-serif" font-size="13">'
                . (str_contains($user, 'Draw the figure for the solution') ? 'solution' : 'question') . ' 45&deg;</text></svg>']);
    }
} elseif (str_contains($system, 'You design cover pictures for study notes')) {
    // A note's cover: the title on a flat drawing. MOCKCOVER:script carries
    // a script and an event handler the cleaner must strip; MOCKCOVER:none
    // answers words only, never a picture.
    preg_match('/^Title: (.*)$/m', $user, $tm);
    $title = htmlspecialchars($tm[1] ?? 'Notes', ENT_XML1);
    $text = str_contains($user, 'MOCKCOVER:none')
        ? 'Here is a cover idea: a blue background with the title.'
        : "```svg\n<svg viewBox=\"0 0 800 600\" width=\"800\" height=\"600\"" . (str_contains($user, 'MOCKCOVER:script') ? ' onload="alert(1)"' : '') . '>'
            . '<rect width="800" height="600" fill="#e4f1f6"/><circle cx="620" cy="300" r="120" fill="#0f6e8c"/>'
            . (str_contains($user, 'MOCKCOVER:script') ? '<script>alert(1)</script>' : '')
            . '<text x="48" y="120" font-family="Arial, sans-serif" font-size="20">LABEL</text>'
            . '<text x="48" y="200" font-family="Arial, sans-serif" font-size="48" font-weight="bold">' . $title . "</text></svg>\n```";
} elseif (str_contains($system, 'You list the topics a ')) {
    $text = json_encode(['topics' => ['Mock topic one', 'Mock topic two', '2. Mock topic three.']]);
} elseif (str_contains($system, "You read a teacher's class notes")) {
    // The DPP notes reader (lib/Dpp.php): says how many pictures came.
    $text = $images === 0
        ? 'No pictures came.'
        : json_encode(['notes' => 'MOCK notes from ' . $images . ' page' . ($images === 1 ? '' : 's') . ': $v = u + at$ and $s = ut + \frac{1}{2}at^2$. [[img:uploads/x.png]]']);
} elseif (str_contains($system, 'You write a DPP (daily practice problems)')) {
    // The DPP writer (lib/Dpp.php): one question per numbered line of kind and
    // level, each solvable by the reviewer mock through its [ref:...] tag.
    // MOCK:disagree in the notes makes the first one disagree; MOCK:malformed
    // answers with no JSON.
    preg_match_all('/^\d+\. (single|multiple|numerical), (easy|medium|hard)$/m', $user, $slots, PREG_SET_ORDER);
    if (str_contains($user, 'MOCK:malformed')) {
        $text = 'Here are your questions: not json at all';
    } else {
        $items = [];
        $firstEver = !str_contains($user, 'Already written');
        foreach ($slots as $i => [, $kind, $level]) {
            $flag = $i === 0 && $firstEver && str_contains($user, 'MOCK:disagree') ? ':x' : '';
            $it = mock_question(random_int(0, 1000), $flag);
            $it += ['kind' => $kind, 'level' => $level, 'answer' => null];
            if ($kind === 'numerical') {
                preg_match('/= (\d+)\$\.$/', $it['solution'], $am);
                $it['answer'] = (int)$am[1];
                $it['question'] = preg_replace('/\[ref:a\d(:\w)?\]/', '[ref:n' . $am[1] . '$1]', $it['question']);
                $it['options'] = [];
                $it['correct'] = [];
            } elseif ($kind === 'multiple') {
                $pair = [$it['correct'][0], $it['correct'][0] % 4 + 1];
                sort($pair);
                $it['correct'] = $pair;
                $it['question'] = preg_replace('/\[ref:a\d(:\w)?\]/', '[ref:m' . implode('', $pair) . '$1]', $it['question']);
            }
            unset($it['question_svg'], $it['solution_svg'], $it['subtopic']);
            $items[] = $it;
        }
        $text = json_encode(['questions' => $items]);
    }
} elseif (str_contains($system, 'who writes original multiple-choice questions')) {
    preg_match('/exactly (\d+)/', $user, $m);
    $n = (int)($m[1] ?? 1);
    $kind = match (true) {
        str_contains($user, 'Write one new passage')  => 'passage',
        str_contains($user, '"numerical" question')   => 'numerical',
        str_contains($user, '"multiple correct"')     => 'multiple',
        str_contains($user, '"with a table" question') => 'table',
        default                                       => 'single',
    };
    preg_match('/^Topic: (.*)$/m', $user, $tm);
    $topicWord = isset($tm[1]) && !str_starts_with($tm[1], 'any topic') ? ' On ' . $tm[1] . '.' : '';
    if (str_contains($user, 'MOCK:malformed')) {
        $text = 'Here are your questions: not json at all';
    } else {
        $items = [];
        for ($i = 0; $i < $n; $i++) {
            $flag = '';
            if ($i === 0 && str_contains($user, 'MOCK:disagree')) $flag = ':x';
            if ($i === 0 && str_contains($user, 'MOCK:changenum')) $flag = ':n';
            if ($i === 0 && str_contains($user, 'MOCK:cosmetic')) $flag = ':c';
            // A figure test needs a question that is not about a circuit (the
            // third template, current through a resistance, is one), or its
            // drawn figure is rightly refused.
            $wantsFigure = (str_contains($user, 'MOCK:figure') || str_contains($user, 'Every question must have a figure')) && !str_contains($user, 'MOCK:circuitfig');
            $it = mock_question($wantsFigure ? [0, 1, 3][random_int(0, 2)] + 4 * random_int(0, 200) : random_int(0, 1000), $flag);
            // Only from the instruction: the "already written" list may hold an earlier one.
            $offTopic = preg_match('/^Teacher\'s instruction: .*MOCK:offtopic/m', $user) === 1;
            $it['question'] = str_replace(' Setting:', $topicWord . ($offTopic ? ' MOCK:offtopic' : '') . ' Setting:', $it['question']);
            $it['answer'] = null;
            if ($kind === 'numerical') {
                // The answer travels in the tag, so the reviewer mock can agree.
                preg_match('/= (\d+)\$\.$/', $it['solution'], $am);
                $it['answer'] = (int)$am[1];
                $it['question'] = preg_replace('/\[ref:a\d(:\w)?\]/', '[ref:n' . $am[1] . '$1]', $it['question']);
                $it['options'] = [];
                $it['correct'] = [];
            } elseif ($kind === 'multiple') {
                $second = $it['correct'][0] % 4 + 1;
                $pair = [$it['correct'][0], $second];
                sort($pair);
                $it['correct'] = $pair;
                $it['question'] = preg_replace('/\[ref:a\d(:\w)?\]/', '[ref:m' . implode('', $pair) . '$1]', $it['question']);
            } elseif ($kind === 'table') {
                $it['question'] = str_replace(' Setting:', "\n[[table]]\n<table><tr><th>Quantity</th><th>Value</th></tr><tr><td>first</td><td>2</td></tr></table>\n[[/table]]\nSetting:", $it['question']);
                if (str_contains($user, 'MOCK:notable')) {
                    $it['question'] = preg_replace('/\n\[\[table\]\].*\[\[\/table\]\]\n/s', ' ', $it['question']);
                }
            }
            if (str_contains($user, 'Every question must have a figure')) {
                // HTML entities on purpose: models write them, and the sanitizer must cope.
                // Without the figure rules (and the subject) the drawing comes back unusable.
                $rulesSent = str_contains($system, 'Circuits: never draw a circuit in SVG') && str_contains($system . $user, 'Subject: ');
                preg_match('/\d+/', $it['question'], $qn);
                $it['question_svg'] = str_contains($user, 'MOCK:circuitfig') && $rulesSent
                    ? json_encode(['circuit' => [
                        ['kind' => 'resistor', 'from' => [0, 0], 'to' => [2, 0], 'label' => 'R₁'],
                        ['kind' => 'wire', 'from' => [2, 0], 'to' => [2, 1]],
                        // The question's own number: a figure's values must be the question's.
                        ['kind' => 'battery', 'from' => [2, 1], 'to' => [0, 1], 'label' => ($qn[0] ?? '1') . ' V'],
                        ['kind' => 'wire', 'from' => [0, 1], 'to' => [0, 0]],
                    ]], JSON_UNESCAPED_UNICODE)
                    : (str_contains($user, 'MOCK:badfig') || !$rulesSent
                    ? '<svg viewBox="0 0 100 50"><text x="5" y="20">BADFIG x < y</text>'
                    : '<svg viewBox="0 0 200 100"><line x1="10" y1="90" x2="190" y2="90" stroke="#000"/><text x="100" y="40" font-family="sans-serif" font-size="12">&theta; = 30&deg; &amp; F</text></svg>');
            }
            $items[] = $it;
        }
        if (str_contains($user, 'MOCK:dupes') && $n > 1) {
            $items[1] = $items[0];
        }
        if (str_contains($user, 'MOCK:baditem')) {
            $items[0]['options'] = array_slice($items[0]['options'], 0, 3);
        }
        if (str_contains($user, 'MOCK:figure')) {
            $items[0]['question_svg'] = '<svg viewBox="0 0 120 60" onload="alert(1)"><script>bad()</script><line x1="10" y1="50" x2="110" y2="50" stroke="#000"/><text x="60" y="30" font-family="sans-serif" font-size="10" text-anchor="middle">5 kg</text></svg>';
        }
        $passage = $kind === 'passage'
            ? 'MOCK passage: a cart rolls along a level track while a student records its position every second with a stopwatch and a metre rule. '
              . 'The readings show the cart covers equal distances in equal times for the first part of the run, and then slows down near the end of the track.'
            : null;
        if ($kind === 'passage' && str_contains($user, 'MOCK:nopassage')) {
            $passage = '';
        }
        $text = json_encode(['passage' => $passage, 'questions' => $items]);
    }
} elseif (str_contains($system, 'You are not told the answer key')) {
    $hasFigure = str_contains($user, '<svg') || $images > 0;
    $topicIssue = str_contains($user, 'MOCK:offtopic') && str_contains($user, 'Topic it must be on:')
        ? [['type' => 'topic', 'detail' => 'MOCK: not on the topic']] : [];
    if (preg_match('/\[ref:n(\d+)(?::(\w))?\]/', $user, $m)) {
        // A numerical draft: the mock solves it by reading the tag.
        $text = json_encode(['my_answer' => [($m[2] ?? '') === 'x' ? (int)$m[1] + 5 : (int)$m[1]], 'solvable' => true, 'issues' => $topicIssue,
            'cosmetic_fixes' => ['question' => null, 'options' => null, 'solution' => null], 'suggested_difficulty' => 'easy', 'figure_matches_text' => null]);
    } elseif (preg_match('/\[ref:m(\d)(\d)(?::(\w))?\]/', $user, $m)) {
        $text = json_encode(['my_answer' => [(int)$m[1], (int)$m[2]], 'solvable' => true, 'issues' => $topicIssue,
            'cosmetic_fixes' => ['question' => null, 'options' => null, 'solution' => null], 'suggested_difficulty' => 'easy', 'figure_matches_text' => null]);
    } elseif (preg_match('/\[ref:a(\d)(?::(\w))?\]/', $user, $m)) {
        $ans = (int)$m[1];
        $flag = $m[2] ?? '';
        $q = '';
        preg_match('/Question: (.*)\n/', $user, $qm);
        $q = $qm[1] ?? '';
        $fixes = ['question' => null, 'options' => null, 'solution' => null];
        if ($flag === 'n') {
            // 99 is never one of the mock's own numbers (2 to 9), so this always changes one.
            $fixes['question'] = preg_replace('/\d+/', '99', $q, 1);
        } elseif ($flag === 'c') {
            $fixes['question'] = str_replace('How far', 'how far', $q) ?: $q . ' ';
            $fixes['question'] = str_replace('Setting:', 'Setting :', $fixes['question']);
        }
        $text = json_encode([
            'my_answer' => [$flag === 'x' ? ($ans % 4) + 1 : $ans],
            'solvable' => true,
            'issues' => $flag === 'x' ? [['type' => 'answer', 'detail' => 'MOCK: I get a different option.']] : $topicIssue,
            'cosmetic_fixes' => $fixes,
            'suggested_difficulty' => 'easy',
            'figure_matches_text' => $hasFigure ? true : null,
        ]);
    } else {
        // A bank question: no tag, so the mock says (1) and nothing else.
        $text = json_encode(['my_answer' => [1], 'solvable' => true, 'issues' => [], 'cosmetic_fixes' => null,
            'suggested_difficulty' => 'medium', 'figure_matches_text' => $hasFigure ? true : null]);
    }
} elseif (str_contains($system, 'public page for one course')) {
    preg_match('/^Short name: (.+)$/m', $user, $m);
    $short = trim($m[1] ?? 'the course');
    $text = "```json\n" . json_encode([
        'headline' => 'MOCK ' . $short . ' mock tests and chapter practice',
        'summary' => 'MOCK: practise ' . $short . ' online.',
        'body' => "MOCK first paragraph about $short.\n\n## What the exam asks\n\n" . str_repeat('MOCK sentence about the pattern. ', 12) . "\n\n- MOCK point",
        'facts' => [['Questions', '100'], ['Time', '60 minutes'], ['bad'], ['', 'empty label']],
        'faq' => [['MOCK question?', 'MOCK answer.']],
    ]) . "\n```";
} elseif (str_contains($system, 'multiple-choice') && str_contains($system, 'JSON')) {
    $text = json_encode(['question' => 'MOCK: A body moves at $2\,m/s$ for $3\,s$. Distance?', 'options' => ['5 m', '6 m', '7 m', '8 m'], 'correct' => 2, 'explanation' => 'MOCK: $d = vt = 6\,m$.']);
} elseif (str_contains($system, 'classify')) {
    preg_match('/^(\d+):/m', substr($user, (int)strpos($user, 'Chapters:')), $m);
    $text = json_encode(['difficulty' => 'medium', 'chapter_id' => (int)($m[1] ?? 0), 'reason' => 'MOCK reason']);
} elseif (str_contains($system, 'MCQs for a question bank')) {
    $text = '- MOCK: option (c) repeats option (a).';
} elseif (str_contains($system, 'single word OK')) {
    $text = 'OK from ' . $fmt;
} else {
    // Which language the helper asked for, so a test can tell.
    $lang = str_contains($system, 'Reply in simple English') ? 'english'
        : (str_contains($system, 'Devanagari') ? 'hindi' : (str_contains($system, 'Hinglish') ? 'hinglish' : 'none'));
    $text = 'MOCK (' . $fmt . ') reply for: ' . substr(preg_replace('/\s+/', ' ', $user), 0, 80) . "\n" . 'Step 1: $F = ma$.' . "\n[lang: $lang]" . ($images > 0 ? "\n[images: $images]" : '');
}

echo json_encode(match ($fmt) {
    'openai' => ['choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50]],
    'gemini' => ['candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 50]],
    default  => ['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1000, 'cache_read_input_tokens' => 4000, 'output_tokens' => 500]],
});
