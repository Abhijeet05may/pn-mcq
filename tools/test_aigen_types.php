<?php
// Topics, and every question type the generator writes (numerical,
// multiple, table, passage, mix), against tools/ai_mock.php on Gemini.
// Works in chapters of its own, then deletes everything it made.
//     php tools/test_aigen_types.php   (with the mock address set)
require __DIR__ . '/../config/config.php';
if (AI_API_URL === null || !str_contains(AI_API_URL, 'ai_mock.php')) {
    exit("Point 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php first.\n");
}
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
function drive(int $runId): array
{
    for ($i = 0; $i < 300; $i++) {
        $p = AiGenerator::step($runId);
        if (!empty($p['done']) || isset($p['message'])) return $p;
    }
    return $p;
}
function start(array $in): int
{
    return AiGenerator::startRun($in + ['type' => 'single', 'level' => 'easy', 'count' => 1, 'extra' => '', 'figures' => false], 1);
}
function drafts(int $run): array
{
    return Db::all('SELECT * FROM ai_gen_questions WHERE run_id = ? ORDER BY id', [$run]);
}

$settings = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usage = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$a = Db::insert('chapters', ['name' => 'ZZ types A', 'category' => $cat, 'is_visible' => 0]);
$b = Db::insert('chapters', ['name' => 'ZZ types B', 'category' => $cat, 'is_visible' => 0]);
try {
    foreach (['ai_key_gemini' => Ai::encrypt('k-gemini'), 'aigen_enabled' => '1', 'aigen_auto_approve' => '0', 'aigen_daily_limit' => '10000',
              'aigen_provider' => 'gemini', 'aigen_model' => 'gemini-3.8-flash', 'aireview_provider' => 'gemini', 'aireview_model' => 'gemini-3.8-flash'] as $k => $v) {
        set_setting($k, $v);
    }
    settings_cache(true);

    // ---- topics ------------------------------------------------------------
    check('topics: tidied, repeats and blanks skipped', Topic::addMany($a, ['  Projectile motion ', 'projectile motion', '', '- Relative velocity', '3) Circular motion.']) === 3);
    $names = array_column(Topic::forChapter($a), 'name');
    check('topics: stored in order, numbering and bullets gone', $names === ['Projectile motion', 'Relative velocity', 'Circular motion'], json_encode($names));
    $ids = array_column(Topic::forChapter($a), 'id', 'name');
    $sugg = Topic::suggest($a);
    check('suggest: names cleaned, nothing saved', $sugg === ['Mock topic one', 'Mock topic two', 'Mock topic three'] && count(Topic::forChapter($a)) === 3, json_encode($sugg));
    try { Topic::rename((int)$ids['Circular motion'], 'projectile motion'); check('rename onto an existing name refused', false); }
    catch (RuntimeException $e) { check('rename onto an existing name refused', true); }
    Topic::delete((int)$ids['Circular motion']);
    check('delete', count(Topic::forChapter($a)) === 2);
    $t1 = (int)$ids['Projectile motion'];
    $t2 = (int)$ids['Relative velocity'];

    // ---- starting ----------------------------------------------------------
    try { start(['chapter_ids' => []]); check('no chapter refused', false); }
    catch (RuntimeException $e) { check('no chapter refused', str_contains($e->getMessage(), 'chapter')); }
    try { start(['chapter_ids' => [$a], 'type' => 'essay']); check('unknown type refused', false); }
    catch (RuntimeException $e) { check('unknown type refused', true); }
    $r = AiGenerator::run(start(['topic_ids' => [$t1]]));
    check('a ticked topic brings its chapter', $r['chapter_ids'] === (string)$a && $r['topic_ids'] === (string)$t1, json_encode([$r['chapter_ids'], $r['topic_ids']]));
    check('next step names the topic', str_contains(AiGenerator::nextAction((int)$r['id'])['text'], 'Projectile motion'), json_encode(AiGenerator::nextAction((int)$r['id'])));
    AiGenerator::cancel((int)$r['id']);

    // ---- topic kept to --------------------------------------------------------
    $run = start(['topic_ids' => [$t1], 'count' => 2]);
    $p = drive($run);
    $d = drafts($run);
    check('topic run: 2 saved, each with the topic', $p['saved'] === 2 && count(array_filter($d, fn($g) => (int)$g['topic_id'] === $t1)) === 2, json_encode($p));
    check('topic reached the writer', str_contains($d[0]['question'], 'On Projectile motion'), $d[0]['question']);
    check('one question per call', (int)AiGenerator::run($run)['gen_calls'] === 2);
    if (Question::topicReady()) {
        $tq = Question::find(AiGenerator::approve((int)$d[0]['id'], 1));
        check('an approved draft keeps its topic on the question (migration 061)', (int)$tq['topic_id'] === $t1, (string)$tq['topic_id']);
    }
    $run = start(['topic_ids' => [$t1], 'extra' => 'MOCK:offtopic']);
    drive($run);
    $g = drafts($run)[0];
    check('off-topic question flagged by the reviewer', $g['review_status'] === 'problem' && str_contains((string)$g['review_issues'], '"topic"') && $g['status'] === 'needs_attention',
        json_encode([$g['review_status'], $g['review_issues']]));

    // ---- numerical -------------------------------------------------------------
    $run = start(['chapter_ids' => [$a], 'type' => 'numerical', 'count' => 2]);
    $p = drive($run);
    $d = drafts($run);
    check('numerical: saved with an answer and no options', $p['saved'] === 2 && $d[0]['question_type'] === 'numerical' && $d[0]['numerical_answer'] !== null
        && $d[0]['option1'] === '' && $d[0]['correct_options'] === null, json_encode([$p, $d[0]['numerical_answer'], $d[0]['option1']]));
    check('numerical: reviewer agrees', $d[0]['review_status'] === 'pass' && (int)$d[0]['review_agrees'] === 1, $d[0]['review_status'] . ' ' . $d[0]['review_issues']);
    $qid = AiGenerator::approve((int)$d[0]['id'], 1);
    $q = Question::find($qid);
    check('numerical approved into the bank', $q['question_type'] === 'numerical' && (float)$q['numerical_answer'] === (float)$d[0]['numerical_answer'] && $q['correct_options'] === '');
    AiGenerator::saveEdit((int)$d[1]['id'], ['question' => $d[1]['question'], 'solution' => $d[1]['solution'], 'numerical_answer' => '12.5', 'numerical_tolerance' => '0.1', 'difficulty' => 'easy']);
    $e = Db::one('SELECT * FROM ai_gen_questions WHERE id = ?', [$d[1]['id']]);
    check('numerical edit keeps the type, stores answer and tolerance', $e['question_type'] === 'numerical' && (float)$e['numerical_answer'] === 12.5 && (float)$e['numerical_tolerance'] === 0.1);
    $run = start(['chapter_ids' => [$a], 'type' => 'numerical', 'count' => 1, 'extra' => 'MOCK:disagree']);
    drive($run);
    $g = drafts($run)[0];
    check('numerical disagreement is caught', $g['review_status'] === 'problem' && (int)$g['review_agrees'] === 0);

    // ---- multiple, table ----------------------------------------------------------
    $run = start(['chapter_ids' => [$a], 'type' => 'multiple']);
    drive($run);
    $g = drafts($run)[0];
    check('multiple: two keys, reviewer agrees', $g['question_type'] === 'multiple' && count(parse_options($g['correct_options'])) === 2 && $g['review_status'] === 'pass', json_encode([$g['correct_options'], $g['review_status']]));
    $run = start(['chapter_ids' => [$a], 'type' => 'table']);
    drive($run);
    $g = drafts($run)[0];
    check('table: stored as single correct with a clean table', $g['question_type'] === 'single' && str_contains($g['question'], "[[table]]\n<table>") && RichText::tables($g['question'])[0] !== null, $g['question']);
    $p = drive(start(['chapter_ids' => [$a], 'type' => 'table', 'extra' => 'MOCK:notable']));
    check('table asked for, none given: dropped', $p['saved'] === 0 && $p['failed'] >= 1 && $p['status'] === 'done', json_encode($p));

    // ---- passage ----------------------------------------------------------------------
    $run = start(['chapter_ids' => [$a], 'type' => 'passage', 'count' => 3]);
    $p = drive($run);
    $d = drafts($run);
    $group = (int)$d[0]['id'];
    check('passage: three questions in one call, one group', $p['saved'] === 3 && (int)AiGenerator::run($run)['gen_calls'] === 1
        && count(array_filter($d, fn($g) => (int)$g['passage_group'] === $group && $g['question_type'] === 'passage' && $g['passage'] !== null)) === 3, json_encode($p));
    $q1 = Question::find(AiGenerator::approve((int)$d[0]['id'], 1));
    $q3 = Question::find(AiGenerator::approve((int)$d[2]['id'], 1));
    check('passage approved once, questions join it in order', $q1['passage_id'] && $q1['passage_id'] === $q3['passage_id']
        && (int)$q1['passage_order'] === 1 && (int)$q3['passage_order'] === 3 && $q1['question_type'] === 'passage',
        json_encode([$q1['passage_id'], $q3['passage_id'], $q1['passage_order'], $q3['passage_order']]));
    check('the bank passage holds the text', str_contains((string)Db::value('SELECT content FROM passages WHERE id = ?', [$q1['passage_id']]), 'MOCK passage'));
    $newText = $d[1]['passage'] . ' The track is 2 m long.';
    AiGenerator::saveEdit((int)$d[1]['id'], ['question' => $d[1]['question'], 'option1' => $d[1]['option1'], 'option2' => $d[1]['option2'], 'option3' => $d[1]['option3'],
        'option4' => $d[1]['option4'], 'correct' => parse_options($d[1]['correct_options']), 'solution' => $d[1]['solution'], 'passage' => $newText, 'difficulty' => 'easy']);
    check('passage edit saved on the open draft', Db::value('SELECT passage FROM ai_gen_questions WHERE id = ?', [$d[1]['id']]) === $newText);
    $p = drive(start(['chapter_ids' => [$a], 'type' => 'passage', 'count' => 3, 'extra' => 'MOCK:nopassage']));
    check('passage missing: nothing saved, run ends', $p['saved'] === 0 && $p['status'] === 'done', json_encode($p));

    // ---- mix ---------------------------------------------------------------------------
    $run = start(['chapter_ids' => [$a, $b], 'type' => 'mix', 'level' => 'mix', 'count' => 14]);
    $p = drive($run);
    $d = drafts($run);
    $levels = array_unique(array_column($d, 'difficulty'));
    $types = array_unique(array_column($d, 'question_type'));
    $tables = count(array_filter($d, fn($g) => str_contains($g['question'], '[[table]]')));
    $chs = array_unique(array_map('intval', array_column($d, 'chapter_id')));
    $tps = array_unique(array_map(fn($g) => $g['topic_id'] === null ? 0 : (int)$g['topic_id'], $d));
    sort($levels); sort($types); sort($chs); sort($tps);
    check('mix: run finishes with what was asked', $p['status'] === 'done' && $p['saved'] === 14, json_encode($p));
    check('mix: every level', $levels === ['easy', 'hard', 'medium'], json_encode($levels));
    check('mix: every type, a table among them', $types === ['multiple', 'numerical', 'passage', 'single'] && $tables >= 1, json_encode([$types, $tables]));
    check('mix: both chapters; A by its topics, B whole', $chs === [$a, $b] && $tps === [0, $t1, $t2], json_encode([$chs, $tps]));
    check('run label names both chapters', str_contains(AiGenerator::runLabel(AiGenerator::run($run)), 'ZZ types A') && str_contains(AiGenerator::runLabel(AiGenerator::run($run)), 'ZZ types B'));

    // ---- figures ---------------------------------------------------------------------
    check('sanitizer: HTML entities become characters, a stray & is escaped',
        SvgSanitizer::xmlEntities('&theta; &deg; A & B &amp; &#952; &nosuch;') === 'θ ° A &amp; B &amp; &#952; ');
    $c = SvgSanitizer::clean('<svg viewBox="0 0 10 10"><text>&theta; = 30&deg;</text></svg>');
    check('sanitizer: a figure with &theta; is kept', $c !== null && str_contains($c, 'θ = 30°'), (string)$c);
    $run = start(['chapter_ids' => [$a], 'count' => 2, 'figures' => 'always']);
    $p = drive($run);
    $d = drafts($run);
    check('"every question has a figure": both drafts carry one, cleaned', $p['saved'] === 2 && count(array_filter($d, fn($g) => str_contains((string)$g['question_svg'], 'θ = 30°'))) === 2, json_encode($p));
    check('a figure run is stored as such', (int)AiGenerator::run($run)['allow_figures'] === AiGenerator::FIGURES_ALWAYS);
    $p = drive(start(['chapter_ids' => [$a], 'count' => 1, 'figures' => 'always', 'extra' => 'MOCK:badfig']));
    check('"every question has a figure": an unusable figure drops the question', $p['saved'] === 0 && $p['failed'] >= 1, json_encode($p));
    check('a figure the reviewer passed can be ticked to approve', $d[0]['review_status'] === 'pass' && AiGenerator::bulkApprovable($d[0]), json_encode([$d[0]['review_status'], AiGenerator::bulkBlockers($d[0])]));
    $why = static fn(array $over) => implode('; ', AiGenerator::bulkBlockers($over + $d[0]));
    check('blockers: not checked yet', $why(['review_status' => 'pending']) === 'the reviewer has not checked it yet');
    check('blockers: reviewer did not answer', str_contains($why(['review_status' => 'error']), 'Check again'));
    check('blockers: a different answer', $why(['review_status' => 'problem', 'review_agrees' => 0]) === 'the reviewer got a different answer');
    check('blockers: another problem', $why(['review_status' => 'problem', 'review_agrees' => 1]) === 'the reviewer raised a problem');
    check('blockers: similar to a bank question', $why(['similar_question_id' => 42, 'similar_source' => 'questions']) === 'it looks like question #42');
    check('blockers: already decided', $why(['status' => 'approved']) === 'already approved');
    $g = $d[0];
    $svg = AiGenerator::drawFigure((int)$g['id'], 'question');
    check('draw figure again: a clean SVG comes back', str_contains($svg, 'question 45°') && str_contains($svg, 'marker-end="url(#arrow)"'), $svg);
    check('draw figure again: nothing is stored', Db::value('SELECT question_svg FROM ai_gen_questions WHERE id = ?', [$g['id']]) === $g['question_svg']);
    check('draw figure for the solution reads the solution', str_contains(AiGenerator::drawFigure((int)$g['id'], 'solution'), 'solution 45°'));
    try { AiGenerator::drawFigure((int)$g['id'], 'question', ['question' => $g['question'] . ' MOCKFIG:broken']); check('an unusable drawing is refused with a reason', false); }
    catch (RuntimeException $e) { check('an unusable drawing is refused with a reason', str_contains($e->getMessage(), 'could not be read')); }
    $c = AiGenerator::drawFigure((int)$g['id'], 'question', ['question' => $g['question'] . ' MOCKFIG:circuit']);
    check('draw again: a described circuit is drawn here, with zigzags', str_contains($c, 'l3,-6 l6,12') && str_contains($c, ' Ω'), $c);
    $c = AiGenerator::drawFigure((int)$g['id'], 'question', ['question' => $g['question'] . ' MOCKFIG:circuit MOCKFIG:wrongvalue']);
    check('draw again: a label with a value the question does not give is sent back and comes right', str_contains($c, 'l3,-6 l6,12') && !str_contains($c, '99 Ω'), $c);
    check('label check: a value not in the text is caught, subscripts are not values',
        AiGenerator::labelsNotInText([['label' => 'R₃ = 4 Ω'], ['label' => 'R₁ = 2 Ω'], ['label' => 'E']], 'Given $R_1 = 2\,\Omega$, $R_3 = 6\,\Omega$.') === ['R₃ = 4 Ω']);
    try { AiGenerator::drawFigure((int)$g['id'], 'question', ['question' => $g['question'] . ' MOCKFIG:circuit MOCKFIG:dangling']); check('a circuit that cannot be drawn is refused with the reason', false); }
    catch (RuntimeException $e) { check('a circuit that cannot be drawn is refused with the reason', str_contains($e->getMessage(), 'joined to nothing'), $e->getMessage()); }
    $p = drive($runC = start(['chapter_ids' => [$a], 'count' => 1, 'figures' => 'always', 'extra' => 'MOCK:circuitfig']));
    $gc = drafts($runC)[0] ?? [];
    check('generator: a circuit described in question_svg is stored drawn', $p['saved'] === 1 && str_contains((string)($gc['question_svg'] ?? ''), 'l3,-6 l6,12')
        && str_starts_with((string)$gc['question_svg'], '<svg'), json_encode($p));
    AiGenerator::reject((int)$g['id'], 1);
    try { AiGenerator::drawFigure((int)$g['id'], 'question'); check('a decided draft is not redrawn', false); }
    catch (RuntimeException $e) { check('a decided draft is not redrawn', true); }

    // ---- a writer that runs out of time ---------------------------------------------
    set_setting('aigen_timeout', '15');
    set_setting('aigen_model', 'gemini-slowmodel');
    set_setting('ai_backups_gemini', 'gemini-3.8-flash');
    set_setting('ai_model_pauses', '');
    settings_cache(true);
    $run = start(['chapter_ids' => [$a]]);
    $p = AiGenerator::step($run);
    check('slow writer: no pause, the step says the next model takes over', !isset($p['message']) && $p['status'] === 'running'
        && str_contains($p['log'][0]['result'] ?? '', 'next model takes over'), json_encode($p));
    check('slow writer is rested', isset(AiClient::paused()['gemini|gemini-slowmodel']));
    $p = drive($run);
    check('the backup writes the question', $p['status'] === 'done' && $p['saved'] === 1, json_encode($p));
    set_setting('ai_backups_gemini', '');
    set_setting('ai_model_pauses', '');
    settings_cache(true);
    $p = AiGenerator::step(start(['chapter_ids' => [$a]]));
    check('slow writer with no backup: paused with the reason', str_contains((string)($p['message'] ?? ''), 'took too long'), json_encode($p));
    set_setting('aigen_model', 'gemini-3.8-flash');
    settings_cache(true);

    // ---- a bad Gemini key ---------------------------------------------------------
    set_setting('ai_key_gemini', Ai::encrypt('bad-key-0000'));
    settings_cache(true);
    $p = drive(start(['chapter_ids' => [$a]]));
    check('a bad Gemini key (its 400) is reported as a refused key', str_contains((string)($p['message'] ?? ''), 'refused the API key') && $p['saved'] === 0, json_encode($p));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ([$a, $b] as $ch) {
        Db::run('DELETE FROM ai_gen_questions WHERE chapter_id = ?', [$ch]);
        Db::run('DELETE FROM ai_generation_runs WHERE chapter_id = ?', [$ch]);
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$ch]);
        Db::run('DELETE FROM passages WHERE chapter_id = ?', [$ch]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$ch]);
    }
    Db::run('DELETE FROM app_settings');
    foreach ($settings as $s) { Db::run('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', [$s['setting_key'], $s['setting_value']]); }
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usage as $u) { Db::insert('ai_usage', $u); }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
