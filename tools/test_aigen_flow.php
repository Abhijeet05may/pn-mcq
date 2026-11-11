<?php
// End-to-end check of the AI generator against tools/ai_mock.php.
// Needs 'ai' => ['api_url' => 'http://localhost/pn-mcq/tools/ai_mock.php']
// in config/credentials.local.php while it runs. Works in a chapter of its
// own, then deletes everything it made and puts every setting back.
//     php tools/test_aigen_flow.php
require __DIR__ . '/../config/config.php';

if (AI_API_URL === null || !str_contains(AI_API_URL, 'ai_mock.php')) {
    exit("Point 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php first.\n");
}

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}
function setting(string $k, string $v): void { set_setting($k, $v); settings_cache(true); }

$settingsBackup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usageBackup = Db::all("SELECT * FROM ai_usage WHERE day = CURDATE()");
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$chapterId = Db::insert('chapters', ['name' => 'ZZ AI generator test', 'category' => $cat, 'is_visible' => 0]);
$files = [];

/** Step a run until it stops; returns [progress, steps, slowest step seconds]. */
function drive(int $runId, int $max = 400): array
{
    $steps = 0; $slow = 0.0; $p = [];
    while ($steps < $max) {
        $t = microtime(true);
        $p = AiGenerator::step($runId);
        $slow = max($slow, microtime(true) - $t);
        $steps++;
        if (!empty($p['done']) || isset($p['message'])) break;
    }
    return [$p, $steps, round($slow, 2)];
}
function start_run(int $chapterId, int $n, string $extra = '', string $type = 'single', string $level = 'easy'): int
{
    return AiGenerator::startRun(['chapter_ids' => [$chapterId], 'type' => $type, 'level' => $level, 'count' => $n, 'extra' => $extra, 'figures' => true], 1);
}

try {
    setting('ai_key_claude', Ai::encrypt('test-key-claude'));
    setting('ai_key_gemini', Ai::encrypt('test-key-gemini'));
    setting('aigen_enabled', '1');
    setting('aigen_auto_approve', '0');
    setting('aigen_approved_active', '0');
    setting('aigen_daily_limit', '10000');
    setting('aigen_provider', 'claude'); setting('aigen_model', 'claude-haiku-4-5');
    setting('aireview_provider', 'gemini'); setting('aireview_model', 'gemini-3.8-flash');

    // A question already in the bank: the generator must not repeat it.
    $bankId = Question::save(['question_type' => 'single', 'question' => 'A body moves at $3\,\text{m/s}$ for $4\,\text{s}$. How far does it go? Setting: amber basalt cedar delta ember fjord garnet harbor indigo. [ref:a2]',
        'category' => $cat, 'chapter_id' => $chapterId, 'option1' => '10 m', 'option2' => '12 m', 'option3' => '24 m', 'option4' => '15 m',
        'correct_options' => '2', 'difficulty' => 'easy', 'is_active' => 1]);

    // ---- a full run of 50 -------------------------------------------------
    $run = start_run($chapterId, 50);
    [$p, $steps, $slow] = drive($run);
    check('50-question run finishes', $p['status'] === 'done' && $p['pending'] === 0, json_encode($p));
    check('50 saved', $p['saved'] === 50, json_encode($p));
    check("no step slower than 25 s (slowest $slow s, $steps steps)", $slow < 25);
    $states = Db::all('SELECT review_status, status, COUNT(*) n FROM ai_gen_questions WHERE run_id = ? GROUP BY review_status, status', [$run]);
    check('all reviewed as pass and left as drafts', count($states) === 1 && $states[0]['review_status'] === 'pass' && $states[0]['status'] === 'draft', json_encode($states));
    $r = AiGenerator::run($run);
    check('tokens recorded for both models', $r['input_tokens'] > 0 && $r['review_input_tokens'] > 0);
    check('nothing went into questions yet', (int)Db::value("SELECT COUNT(*) FROM questions WHERE chapter_id = ? AND source = 'ai'", [$chapterId]) === 0);

    // ---- duplicates, a malformed item, a malformed answer ---------------
    // Only a passage writes several questions in one call.
    $run = start_run($chapterId, 3, 'MOCK:dupes', 'passage');
    [$p] = drive($run);
    check('duplicate inside one answer is skipped', $p['duplicates'] >= 1 && $p['saved'] === 3, json_encode($p));
    $run = start_run($chapterId, 3, 'MOCK:baditem');
    [$p] = drive($run);
    // The mock spoils every item, so no slot ever fills: the run must stop
    // at three tries per question (9), not loop.
    check('item with 3 options is dropped; run stops at 3 tries a slot', $p['failed'] >= 1 && $p['status'] === 'done'
        && $p['saved'] + $p['duplicates'] + $p['failed'] === 9, json_encode($p));

    $run = start_run($chapterId, 2, 'MOCK:malformed');
    [$p] = drive($run);
    check('malformed answer: run ends with failures, nothing saved', $p['status'] === 'done' && $p['saved'] === 0 && $p['failed'] === 6, json_encode($p));

    // An exact copy of the bank question, fed through the same path.
    $runRow = AiGenerator::run(start_run($chapterId, 1));
    $slot = AiGenerator::slot($runRow);
    $group = null;
    $ref = new ReflectionMethod(AiGenerator::class, 'chapterPool'); $ref->setAccessible(true);
    $pool = $ref->invoke(null, $chapterId);
    $save = new ReflectionMethod(AiGenerator::class, 'saveItem'); $save->setAccessible(true);
    $bank = Question::find($bankId);
    $copy = ['question' => str_replace(['3', '4'], ['5', '6'], $bank['question']), 'options' => ['30 m', '20 m', '11 m', '9 m'], 'correct' => [1], 'solution' => 'x', 'question_svg' => null, 'solution_svg' => null];
    check('numbers-only change of a bank question is a duplicate', $save->invokeArgs(null, [$runRow, $slot, $copy, &$pool, null, &$group]) === 'duplicate');
    // One word changed. (Rewording a whole phrase of a short question
    // drops word 3-gram similarity to about 45%, under the 60% warning.)
    $reworded = $copy; $reworded['question'] = 'A body moves at $3\,\text{m/s}$ for $4\,\text{s}$. How far does it travel? Setting: amber basalt cedar delta ember fjord garnet harbor indigo. [ref:a2]';
    $out = $save->invokeArgs(null, [$runRow, $slot, $reworded, &$pool, null, &$group]);
    $last = Db::one('SELECT * FROM ai_gen_questions WHERE chapter_id = ? ORDER BY id DESC LIMIT 1', [$chapterId]);
    check('reworded copy is held back or flagged as similar', $out === 'duplicate' || ($out === 'saved' && $last['similarity'] !== null && $last['status'] === 'needs_attention'), $out . ' ' . json_encode([$last['similarity'] ?? null, $last['status'] ?? null]));
    AiGenerator::cancel((int)$runRow['id']);

    // ---- reviewer disagrees / changes a number / fixes formatting --------
    $run = start_run($chapterId, 1, 'MOCK:disagree');
    drive($run);
    $g = Db::one('SELECT * FROM ai_gen_questions WHERE run_id = ?', [$run]);
    check('disagreement => problem, needs attention', $g['review_status'] === 'problem' && $g['review_agrees'] === 0 && $g['status'] === 'needs_attention', json_encode([$g['review_status'], $g['review_agrees'], $g['status']]));

    $run = start_run($chapterId, 1, 'MOCK:changenum');
    drive($run);
    $g = Db::one('SELECT * FROM ai_gen_questions WHERE run_id = ?', [$run]);
    $raw = json_decode($g['raw_json'], true);
    check('reviewer changing a number: fix discarded, text unchanged', $g['question'] === normalize_latex($raw['question']) && $g['review_fixes'] === null && str_contains($g['review_issues'], 'tried to change content') && $g['status'] === 'needs_attention');
    check('answer key never touched by reviewer', $g['correct_options'] === implode(',', $raw['correct']));

    $run = start_run($chapterId, 1, 'MOCK:cosmetic');
    drive($run);
    $g = Db::one('SELECT * FROM ai_gen_questions WHERE run_id = ?', [$run]);
    $raw = json_decode($g['raw_json'], true);
    check('cosmetic fix applied => fixed', $g['review_status'] === 'fixed' && $g['question'] !== normalize_latex($raw['question']) && $g['review_fixes'] !== null, json_encode([$g['review_status'], $g['review_issues']]));
    check('cosmetic fix kept the numbers', QuestionMatch::numbers($g['question']) === QuestionMatch::numbers($raw['question']));

    // ---- figure: cleaned, approve writes an .svg ---------------------------
    $run = start_run($chapterId, 1, 'MOCK:figure');
    drive($run);
    $g = Db::one('SELECT * FROM ai_gen_questions WHERE run_id = ?', [$run]);
    check('figure stored cleaned', $g['question_svg'] !== null && !preg_match('/onload|script/i', $g['question_svg']), (string)$g['question_svg']);
    check('figure item reviewed with the SVG text', $g['review_status'] === 'pass', $g['review_status'] . ' ' . $g['review_issues']);
    $qid = AiGenerator::approve((int)$g['id'], 1);
    $q = Question::find($qid);
    $files[] = APP_ROOT . '/' . $q['image'];
    check('approve with figure => .svg file in uploads/questions', str_ends_with($q['image'], '.svg') && str_starts_with($q['image'], 'uploads/questions/') && is_file(APP_ROOT . '/' . $q['image']));
    check('approved question: source ai, hidden, fingerprints set', $q['source'] === 'ai' && (int)$q['is_active'] === 0 && $q['skeleton_fingerprint'] && $q['fingerprint'] === question_fingerprint($g['question']));
    check('approved row linked', Db::value('SELECT approved_question_id FROM ai_gen_questions WHERE id = ?', [$g['id']]) == $qid);
    $none = Db::one("SELECT id FROM ai_gen_questions WHERE status = 'draft' AND chapter_id = ? AND question_svg IS NULL ORDER BY id LIMIT 1", [$chapterId]);
    $qid2 = AiGenerator::approve((int)$none['id'], 1);
    check('approve without figure', (int)Question::find($qid2)['chapter_id'] === $chapterId && Question::find($qid2)['image'] === null);
    try {
        AiGenerator::approve((int)$none['id'], 1);
        check('second approve refused', false);
    } catch (RuntimeException $e) {
        check('second approve refused', true);
    }

    // Two drafts that are the same question once approved: the second is refused.
    $d = Db::one("SELECT * FROM ai_gen_questions WHERE status = 'draft' AND chapter_id = ? AND question_svg IS NULL ORDER BY id LIMIT 1", [$chapterId]);
    Db::update('ai_gen_questions', ['status' => 'draft'], 'id = ?', [$d['id']]);
    $twin = $d; unset($twin['id']); $twin['run_id'] = null; $twin['question'] = str_replace(['2', '3'], ['8', '9'], $d['question']);
    $twinId = Db::insert('ai_gen_questions', array_intersect_key($twin, array_flip(['chapter_id', 'category', 'question_type', 'question', 'option1', 'option2', 'option3', 'option4', 'correct_options', 'difficulty', 'solution', 'status', 'review_status'])));
    AiGenerator::approve((int)$d['id'], 1);
    try {
        AiGenerator::approve($twinId, 1);
        check('approve-time duplicate check (numbers changed) refuses', false);
    } catch (RuntimeException $e) {
        check('approve-time duplicate check (numbers changed) refuses', str_contains($e->getMessage(), 'already'));
    }

    AiGenerator::reject($twinId, 1);
    check('reject keeps the row', Db::value('SELECT status FROM ai_gen_questions WHERE id = ?', [$twinId]) === 'rejected');

    // ---- auto-approve on --------------------------------------------------
    setting('aigen_auto_approve', '1');
    // One question per call, so MOCK:figure gives every question a figure.
    $figRun = start_run($chapterId, 2, 'MOCK:figure');
    drive($figRun);
    $plainRun = start_run($chapterId, 3);
    drive($plainRun);
    $rows = Db::all('SELECT status, auto_approved, question_svg IS NOT NULL AS fig FROM ai_gen_questions WHERE run_id IN (?, ?)', [$figRun, $plainRun]);
    $autoOk = true;
    foreach ($rows as $row) {
        if ($row['fig'] && $row['status'] === 'approved') $autoOk = false;
        if (!$row['fig'] && !($row['status'] === 'approved' && $row['auto_approved'])) $autoOk = false;
    }
    $figs = count(array_filter($rows, static fn($r) => $r['fig']));
    check('auto-approve: passes approved, figure waits for a person', $autoOk && $figs === 2 && count($rows) === 5, json_encode($rows));
    setting('aigen_auto_approve', '0');
    $run = start_run($chapterId, 2);
    drive($run);
    check('auto-approve off: nothing approved', (int)Db::value("SELECT COUNT(*) FROM ai_gen_questions WHERE run_id = ? AND status = 'approved'", [$run]) === 0);

    // ---- audit -----------------------------------------------------------
    $sample = array_values(array_filter(AiGenerator::auditSample(), fn($s) => (int)$s['chapter_id'] === $chapterId));
    check('audit sample has auto-approved questions', count($sample) >= 1);
    AiGenerator::audit((int)$sample[0]['id'], false, 1);
    check('audit "wrong" hides the question', (int)Db::value('SELECT is_active FROM questions WHERE id = ?', [$sample[0]['approved_question_id']]) === 0
        && Db::value('SELECT audit_result FROM ai_gen_questions WHERE id = ?', [$sample[0]['id']]) === 'wrong');
    $rate = AiGenerator::auditRate();
    check('audit rate counted', $rate['audited'] >= 1 && $rate['wrong'] >= 1);

    // ---- cancel and resume -------------------------------------------------
    $run = start_run($chapterId, 6);
    AiGenerator::step($run);
    AiGenerator::cancel($run);
    $before = AiGenerator::progress($run);
    $after = AiGenerator::step($run);
    check('cancelled run does no more work', $after['status'] === 'cancelled' && $after['saved'] === $before['saved']);
    AiGenerator::resume($run);
    [$p] = drive($run);
    check('resumed run (as after a closed tab) finishes', $p['status'] === 'done' && $p['saved'] === 6, json_encode($p));

    // ---- provider busy, timeout ---------------------------------------------
    $run = start_run($chapterId, 2, 'MOCK:busy');
    $t = microtime(true);
    $p = AiGenerator::step($run);
    check('busy provider: message, run still running, nothing counted', isset($p['message']) && $p['status'] === 'running' && $p['failed'] === 0, json_encode($p));
    check('busy provider was retried once (took > 1 s)', microtime(true) - $t > 1);
    AiGenerator::cancel($run);
    $t = microtime(true);
    $res = AiClient::call('claude', 'claude-haiku-4-5', 'x', 'MOCK:slow', ['timeout' => 5]);
    $took = microtime(true) - $t;
    check('timeout reported and not retried', !$res['ok'] && str_contains((string)$res['error'], 'too long') && $took < 7, round($took, 2) . ' s ' . $res['error']);

    // ---- bank review ---------------------------------------------------------
    // The mock answers from the [ref:aN] tag; make it disagree with the key (2).
    Db::run("UPDATE questions SET question = REPLACE(question, '[ref:a2]', '[ref:a3]') WHERE id = ?", [$bankId]);
    $count = AiGenerator::bankQueueCount([$chapterId]);
    check('bank queue counts the chapter', $count >= 1);
    $st = AiGenerator::reviewBankQuestion($bankId);
    $rev = Db::one('SELECT * FROM ai_bank_reviews WHERE question_id = ?', [$bankId]);
    check('bank review stored, question untouched', $rev !== null && $st === 'problem' && Question::find($bankId)['correct_options'] === '2', $st);
    check('flagged question listed', in_array($bankId, AiGenerator::flaggedQuestionIds(), true));
    check('reviewed question leaves the queue', !in_array($bankId, AiGenerator::bankQueue([$chapterId], 100), true));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    // Everything made here goes; every setting goes back.
    foreach (Db::all('SELECT image, solution_image FROM questions WHERE chapter_id = ?', [$chapterId]) as $r) {
        foreach ([$r['image'], $r['solution_image']] as $f) {
            if ($f && is_file(APP_ROOT . '/' . $f)) @unlink(APP_ROOT . '/' . $f);
        }
    }
    foreach ($files as $f) { if (is_file($f)) @unlink($f); }
    Db::run('DELETE FROM ai_bank_reviews WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?)', [$chapterId]);
    Db::run('DELETE FROM ai_gen_questions WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM ai_generation_runs WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    Db::run('DELETE FROM app_settings');
    foreach ($settingsBackup as $s) {
        Db::run('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', [$s['setting_key'], $s['setting_value']]);
    }
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usageBackup as $u) {
        Db::insert('ai_usage', $u);
    }
    echo "\ncleaned up\n";
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
