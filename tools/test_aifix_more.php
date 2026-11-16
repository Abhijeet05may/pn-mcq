<?php
// The AI fixer's additions of migration 038, against tools/ai_mock.php:
// wrong solutions and options as proposals, the key used on a person's
// press, figures drawn only on a press, added and removed as parts, the
// quick check that spends a full look only where it is needed, and runs
// over ticked questions. Run through tools/scratch/run_with_mock.php,
// with its output written to a file (never piped into head: the cleanup
// below must run). Cleans up after itself.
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
function fix(int $id): array { return Db::one('SELECT * FROM ai_fixes WHERE id = ?', [$id]); }
function q(int $id): array { return Question::find($id); }
function throws(callable $f): ?string { try { $f(); return null; } catch (RuntimeException $e) { return $e->getMessage(); } }

$_SESSION = [];
$settingsBackup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usageBackup = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$chapterId = Db::insert('chapters', ['name' => 'ZZ AI fixer more ' . bin2hex(random_bytes(3)), 'category' => $cat, 'is_visible' => 0]);
$staffId = (int)Db::value("SELECT id FROM admin_users WHERE role IN ('admin','superadmin') ORDER BY id LIMIT 1");
@mkdir(UPLOAD_DIR . '/questions', 0755, true);
$svgOld = 'uploads/questions/zz_fixmore_' . bin2hex(random_bytes(4)) . '.svg';
file_put_contents(APP_ROOT . '/' . $svgOld, '<svg viewBox="0 0 100 50" width="100" height="50"><line x1="0" y1="40" x2="100" y2="40" stroke="#000"/><text x="10" y="20">60&#176;</text></svg>');
$made = [$svgOld];

$ids = [];
$mk = function (string $question, array $more = []) use ($cat, $chapterId, &$ids): int {
    $id = Question::save($more + ['question_type' => 'single', 'question' => $question, 'category' => $cat, 'chapter_id' => $chapterId,
        'option1' => '$2\,N$', 'option2' => '$4\,N$', 'option3' => '$6\,N$', 'option4' => '$8\,N$', 'correct_options' => '2',
        'solution' => 'Use $F = ma$ to get the answer.', 'difficulty' => 'easy', 'is_active' => 0]);
    $ids[] = $id;
    return $id;
};
$check1 = function (int $qid, string $note = ''): int {
    $q = Question::find($qid);
    $r = AiFixer::analyse($q, AiFixer::localIssues($q), 'aifix', $note);
    if (!$r['ok']) throw new RuntimeException('analyse failed: ' . $r['error']);
    return AiFixer::record($q, $r, null);
};

try {
    setting('ai_key_gemini', Ai::encrypt('test-key-gemini'));
    setting('aifix_enabled', '1');
    setting('aifix_provider', 'gemini');
    setting('aifix_model', 'gemini-3.8-flash');
    setting('aifix_auto_apply_safe', '0');
    setting('aifix_daily_limit', '1000');
    setting('aigen_provider', 'gemini');
    setting('aigen_model', 'gemini-3.8-flash');
    setting('katex_scan_failures', '');

    // ---- judging, without the model --------------------------------------------
    $base = ['question_type' => 'single', 'question' => 'Find the force.', 'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd',
             'option5' => '', 'solution' => 'F = 2 N.', 'correct_options' => '2'];
    $r = AiFixer::judge($base, ['proposal' => ['option3' => 'e', 'option5' => 'f', 'solution' => 'F = 4 N.', 'reason' => 'x'], 'my_answer' => [2]]);
    check('a proposal may rewrite an option and the solution', ($r['proposal']['option3'] ?? null) === 'e' && ($r['proposal']['solution'] ?? null) === 'F = 4 N.');
    check('a proposal never adds a fifth option', !isset($r['proposal']['option5']), json_encode($r['proposal']));
    $figMap = [1 => ['path' => 'uploads/questions/a.png', 'field' => 'question', 'marker' => '[[img:uploads/questions/a.png]]'],
               2 => ['path' => 'uploads/questions/b.png', 'field' => 'option1', 'column' => 'option1_image']];
    $r = AiFixer::judge($base, ['figure' => ['problem' => 'wrong', 'for' => 'question', 'number' => 1, 'detail' => 'angle']], [], $figMap);
    check('a wrong figure is tied to the figure it names', ($r['figure']['old'] ?? null) === 'uploads/questions/a.png' && $r['figure']['for'] === 'question');
    check('a wrong figure adds a figure issue', (bool)array_filter($r['issues'], static fn($i) => $i['type'] === 'figure'));
    $r = AiFixer::judge($base, ['figure' => ['problem' => 'wrong', 'number' => 2]], [], $figMap);
    check('an option\'s picture is reported, never redrawn', $r['figure'] === null && str_contains(implode(' ', $r['guard_notes']), 'option'));
    $r = AiFixer::judge($base, ['figure' => ['problem' => 'missing', 'for' => 'question']], [], $figMap);
    check('"missing" from a question that has a figure is ignored', $r['figure'] === null);
    $r = AiFixer::judge($base, ['figure' => ['problem' => 'missing', 'for' => 'solution', 'detail' => 'x']], [], $figMap);
    check('a missing solution figure is kept', ($r['figure']['problem'] ?? '') === 'missing' && $r['figure']['for'] === 'solution');
    $local = AiFixer::localIssues(['question_type' => 'single', 'question' => 'The current in the circuit shown is', 'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'solution' => 's']);
    $r = AiFixer::judge($base, ['my_answer' => [2]], $local);
    check('the free check\'s "mentions a figure" is a missing figure', ($r['figure']['problem'] ?? '') === 'missing');
    check('answer check: options', AiFixer::answerAgainstKey($base, [2]) === ['2', true] && AiFixer::answerAgainstKey($base, [3, 1]) === ['1,3', false]);
    check('answer check: a number within 1%', AiFixer::answerAgainstKey(['question_type' => 'numerical', 'numerical_answer' => '100'], [100.5]) === ['100.5', true]
        && AiFixer::answerAgainstKey(['question_type' => 'numerical', 'numerical_answer' => '100'], [102])[1] === false);

    // ---- an SVG figure is sent as its source ------------------------------------
    $svgQ = $mk("A ball on an incline of 30 degrees.\n[[img:$svgOld]]\nFind the force. MOCKFIX:figwrong");
    $pf = new ReflectionMethod(AiFixer::class, 'promptFields');
    $pf->setAccessible(true);
    $n = 0; $images = []; $map = [];
    $args = [q($svgQ), &$n, &$images, &$map, 6000];
    [$fieldText, $figText] = $pf->invokeArgs(null, $args);
    check('an SVG figure goes as its source, not an image', str_contains($figText, 'SVG source of Figure 1') && $images === [] && str_contains($figText, '60&#176;'), $figText);

    // ---- wrong content and the key ----------------------------------------------
    $wrongSol = $mk('A 2 kg body accelerates at 2 m/s^2. Find the force. MOCKFIX:wrongsol');
    $f = fix($check1($wrongSol));
    $p = json_decode((string)$f['proposal'], true);
    check('a wrong solution comes as a proposal', str_contains((string)($p['solution'] ?? ''), 'MOCK corrected') && str_contains((string)$f['fix_types'], 'wrong'));
    AiFixer::apply((int)$f['id'], $staffId, 'edited', AiFixer::proposalFields($f));
    check('accepting the proposal writes the solution', str_contains(q($wrongSol)['solution'], 'MOCK corrected'));

    $wrongOpt = $mk('Which force is right? MOCKFIX:wrongopt');
    $f = fix($check1($wrongOpt));
    $p = json_decode((string)$f['proposal'], true);
    check('a wrong option comes as a proposal, never a fifth option', ($p['option3'] ?? '') === '$5\,N$' && !isset($p['option5']));
    check('a proposal cannot be ticked for bulk accept', !AiFixer::bulkAcceptable($f));

    $wk = $mk('A force of 4 N acts on a 2 kg mass. Find the acceleration. MOCKFIX:wrongkey');
    $f = fix($check1($wk));
    check('a doubted key is never applied on its own', !AiFixer::autoApplicable($f + ['fixed' => '{"question":"x"}', 'confidence' => 'high']));
    check('the key part is open', AiFixer::openParts($f) === ['key'], json_encode(AiFixer::openParts($f)));
    $revsBefore = (int)Db::value('SELECT COUNT(*) FROM question_revisions WHERE question_id = ?', [$wk]);
    AiFixer::applyKey((int)$f['id'], $staffId);
    $f = fix((int)$f['id']);
    check('"Use the AI\'s answer" changes the key', q($wk)['correct_options'] === '3', q($wk)['correct_options']);
    check('and keeps a revision first', (int)Db::value('SELECT COUNT(*) FROM question_revisions WHERE question_id = ?', [$wk]) === $revsBefore + 1);
    check('a fix with nothing else open is done', $f['status'] === 'accepted' && AiFixer::partsDone($f) === ['key']);
    check('the key is not used twice', throws(fn() => AiFixer::applyKey((int)$f['id'], $staffId)) !== null);
    AiFixer::revert((int)$f['id'], $staffId);
    check('Revert puts the key back', q($wk)['correct_options'] === '2');

    $multi = $mk('Pick the right one. MOCKFIX:wrongkey');
    $fid = $check1($multi);
    Db::run("UPDATE ai_fixes SET ai_answer = '1,3' WHERE id = ?", [$fid]);
    check('a single-correct question refuses two answers', str_contains((string)throws(fn() => AiFixer::applyKey($fid, $staffId)), 'exactly one'));
    sleep(1); // updated_at has whole seconds
    Db::run("UPDATE questions SET question = CONCAT(question, ' edited') WHERE id = ?", [$multi]);
    check('a question edited since is out of date', str_contains((string)throws(fn() => AiFixer::applyKey($fid, $staffId)), 'out of date')
        && fix($fid)['status'] === 'stale');

    // ---- a missing figure: drawn only on a press, added as a part -----------------
    $fm = $mk('A block rests on teh incline. MOCKFIX:figmissing Find the friction.');
    $f = fix($check1($fm));
    check('a missing figure is recorded, not drawn', $f['figure_problem'] === 'missing' && $f['figure_for'] === 'question' && $f['figure_new'] === null);
    check('the AI\'s answer agrees, so only the figure is open', AiFixer::openParts($f) === ['figure'], json_encode(AiFixer::openParts($f)));
    check('a figure cannot be ticked for bulk accept', !AiFixer::bulkAcceptable($f));
    check('"Use new figure" needs a drawing first', str_contains((string)throws(fn() => AiFixer::useFigure((int)$f['id'], $staffId)), 'Draw'));
    $usage = AiFixer::usedToday();
    $p1 = AiFixer::drawFigure((int)$f['id']);
    $made[] = $p1;
    check('Draw new figure stores a cleaned SVG with the fix', is_file(APP_ROOT . '/' . $p1) && fix((int)$f['id'])['figure_new'] === $p1
        && str_contains((string)file_get_contents(APP_ROOT . '/' . $p1), '<svg'));
    check('a drawing counts against the daily limit', AiFixer::usedToday() === $usage + 1);
    $p2 = AiFixer::drawFigure((int)$f['id']);
    $made[] = $p2;
    check('drawing again replaces the unused drawing', !is_file(APP_ROOT . '/' . $p1) && is_file(APP_ROOT . '/' . $p2));
    check('the question is untouched until "Use new figure"', !str_contains(q($fm)['question'], '[[img:'));
    $fixedBefore = json_decode((string)fix((int)$f['id'])['fixed'], true);
    AiFixer::useFigure((int)$f['id'], $staffId);
    $f = fix((int)$f['id']);
    $qt = q($fm)['question'];
    check('"Use new figure" puts it at the end of the question', str_ends_with($qt, "\n[[img:$p2]]"), $qt);
    $fixedAfter = json_decode((string)$f['fixed'], true);
    check('the waiting text fix gets the figure too', isset($fixedBefore['question']) && str_contains((string)$fixedAfter['question'], "[[img:$p2]]"));
    check('the fix stays open for its text fix', $f['status'] === 'pending' && AiFixer::openParts($f) === []);
    AiFixer::apply((int)$f['id'], $staffId, 'accepted');
    check('accepting the text fix keeps the figure', str_contains(q($fm)['question'], "[[img:$p2]]") && str_contains(q($fm)['question'], 'the incline'));

    // ---- a wrong figure: the old one is removed only on a press -------------------
    $f = fix($check1($svgQ));
    check('a wrong SVG figure is tied to its path', $f['figure_problem'] === 'wrong' && $f['figure_old'] === $svgOld);
    check('both figure parts are open', AiFixer::openParts($f) === ['figure', 'old_figure'], json_encode(AiFixer::openParts($f)));
    $p3 = AiFixer::drawFigure((int)$f['id']);
    $made[] = $p3;
    AiFixer::useFigure((int)$f['id'], $staffId);
    $qt = q($svgQ)['question'];
    check('the new figure goes on the line after the old one', str_contains($qt, "[[img:$svgOld]]\n[[img:$p3]]"), $qt);
    $f = fix((int)$f['id']);
    check('with the new figure in, the fix is done; removing the old stays offered', $f['status'] === 'accepted' && AiFixer::openParts($f) === ['old_figure']);
    AiFixer::removeOldFigure((int)$f['id'], $staffId);
    $qt = q($svgQ)['question'];
    check('"Remove old figure" takes it out of the text', !str_contains($qt, $svgOld) && str_contains($qt, "[[img:$p3]]") && str_contains($qt, 'Find the force.'), $qt);
    check('the old file stays for the History', is_file(APP_ROOT . '/' . $svgOld));
    AiFixer::revert((int)$f['id'], $staffId);
    $qt = q($svgQ)['question'];
    check('Revert undoes every part at once', str_contains($qt, "[[img:$svgOld]]") && !str_contains($qt, $p3), $qt);

    $fx = $mk('A crate on teh ramp. MOCKFIX:figmissing');
    $f = fix($check1($fx));
    $p4 = AiFixer::drawFigure((int)$f['id']);
    $made[] = $p4;
    Db::run("UPDATE ai_fixes SET fixed = NULL, proposal = NULL WHERE id = ?", [(int)$f['id']]);
    AiFixer::reject((int)$f['id'], $staffId);
    check('rejecting a fix deletes its unused drawing', !is_file(APP_ROOT . '/' . $p4) && fix((int)$f['id'])['figure_new'] === null && fix((int)$f['id'])['status'] === 'rejected');

    // ---- the quick check ----------------------------------------------------------
    $ch2 = Db::insert('chapters', ['name' => 'ZZ AI fixer smart ' . bin2hex(random_bytes(3)), 'category' => $cat, 'is_visible' => 0]);
    $smart = [];
    for ($i = 0; $i < 10; $i++) {
        $smart[] = $mk('A force of ' . ($i + 2) . " N acts on a 1 kg mass. Find the acceleration, case $i.", ['chapter_id' => $ch2]);
    }
    $smartWrong = [$mk('A force of 4 N acts on a 2 kg mass, find a. MOCKFIX:wrongkey', ['chapter_id' => $ch2]),
                   $mk('A force of 9 N acts on a 3 kg mass, find a. MOCKSCREEN:bad', ['chapter_id' => $ch2])];
    $smartLatex = $mk('A body has $\frac{1}{2$ of its mass. Find the force.', ['chapter_id' => $ch2]);
    $smartSkip = $mk('A force of 8 N acts on a 4 kg mass, find a. MOCKSCREEN:skip', ['chapter_id' => $ch2]);
    $est = AiFixer::estimate(14, 'smart');
    check('the quick check is estimated well below a full check', $est < AiFixer::estimate(14, 'full') * 0.6, $est . ' vs ' . AiFixer::estimate(14, 'full'));
    $run = AiFixer::startRun([$ch2], 'smart', $staffId);
    check('a quick-check run takes every question of the chapter', (int)Db::value('SELECT total FROM ai_fix_runs WHERE id = ?', [$run]) === 14);
    $calls = 0; $steps = 0;
    do {
        $p = AiFixer::step($run);
        $steps++;
    } while (empty($p['done']) && $steps < 40);
    $r = Db::one('SELECT * FROM ai_fix_runs WHERE id = ?', [$run]);
    check('the run finishes', $r['status'] === 'done' && (int)$r['processed'] === 14, json_encode($p));
    check('13 questions read in 2 quick calls (8 a call)', (int)$r['screen_calls'] === 2 && (int)$r['screened'] === 13, $r['screen_calls'] . ' / ' . $r['screened']);
    $screenRows = (int)Db::value("SELECT COUNT(*) FROM ai_fixes WHERE run_id = ? AND depth = 'screen'", [$run]);
    $fullRows = array_map('intval', array_column(Db::all("SELECT question_id FROM ai_fixes WHERE run_id = ? AND depth = 'full' ORDER BY question_id", [$run]), 'question_id'));
    check('the 10 that look right are recorded by the quick check alone', $screenRows === 10, (string)$screenRows);
    $expect = array_merge($smartWrong, [$smartLatex, $smartSkip]);
    sort($expect);
    check('only the doubted, flagged and unanswered get the full look', $fullRows === $expect, json_encode($fullRows) . ' vs ' . json_encode($expect));
    // 2 quick calls (8, then 5 with the LaTeX one sent straight on), then 4 full looks, one a step.
    check('one model call per step: 2 quick + 4 full', $steps === 6, (string)$steps);
    check('a full check still counts the quick-checked as due', count(AiFixer::candidates([$ch2], 'full')) === 10);
    check('another quick check finds nothing due', AiFixer::candidates([$ch2], 'smart') === []);
    $wf = Db::one('SELECT * FROM ai_fixes WHERE run_id = ? AND question_id = ?', [$run, $smartWrong[0]]);
    check('the doubted key reaches the review with the AI\'s answer', (int)$wf['answer_agrees'] === 0 && $wf['ai_answer'] === '3');

    // ---- ticked questions ------------------------------------------------------------
    $runsBefore = (int)Db::value('SELECT COUNT(*) FROM ai_fix_runs');
    $many = array_map('intval', array_column(Db::all('SELECT id FROM questions ORDER BY id LIMIT ' . (AiFixer::SELECT_MAX + 1)), 'id'));
    check('more than the limit is refused, and no run is made', count($many) <= AiFixer::SELECT_MAX
        || (str_contains((string)throws(fn() => AiFixer::startRun([], 'selected', $staffId, $many)), 'At most') && (int)Db::value('SELECT COUNT(*) FROM ai_fix_runs') === $runsBefore));
    check('nothing ticked is refused', throws(fn() => AiFixer::startRun([], 'selected', $staffId, [])) !== null);
    $run2 = AiFixer::startRun([], 'selected', $staffId, [$smart[0], $smart[1], 999999999], 'check the solutions please');
    check('a ticked run takes only questions that exist', (int)Db::value('SELECT total FROM ai_fix_runs WHERE id = ?', [$run2]) === 2);
    $steps = 0;
    do { $p = AiFixer::step($run2); } while (empty($p['done']) && ++$steps < 10);
    $rows = Db::all('SELECT * FROM ai_fixes WHERE run_id = ?', [$run2]);
    check('ticked questions are checked again, fully, though checked before', count($rows) === 2 && !array_filter($rows, static fn($x) => $x['depth'] !== 'full'));
    check('the teacher\'s note is kept with each', !array_filter($rows, static fn($x) => !str_contains((string)$x['issues'], 'check the solutions please')));
    unset($_SESSION['aifix_queue'][$run2], $_SESSION['aifix_deep'][$run2]);
    Db::run("UPDATE ai_fix_runs SET status = 'running' WHERE id = ?", [$run2]);
    $p = AiFixer::step($run2);
    check('a resumed ticked run knows what it has done', !empty($p['done']) && (int)Db::value('SELECT COUNT(*) FROM ai_fixes WHERE run_id = ?', [$run2]) === 2);
} catch (Throwable $ex) {
    check('no exception', false, get_class($ex) . ': ' . $ex->getMessage() . ' @ ' . $ex->getFile() . ':' . $ex->getLine());
} finally {
    $chs = array_map('intval', array_column(Db::all("SELECT id FROM chapters WHERE name LIKE 'ZZ AI fixer more %' OR name LIKE 'ZZ AI fixer smart %'"), 'id'));
    foreach ($chs as $c) {
        $paths = [];
        foreach (Db::all('SELECT figure_new FROM ai_fixes WHERE figure_new IS NOT NULL AND question_id IN (SELECT id FROM questions WHERE chapter_id = ?)', [$c]) as $x) {
            $paths[] = $x['figure_new'];
        }
        foreach ($paths as $pth) { $made[] = $pth; }
        Db::run('DELETE FROM ai_fix_runs WHERE id IN (SELECT run_id FROM ai_fixes WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?))', [$c]);
        Db::run('DELETE FROM question_revisions WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?)', [$c]);
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$c]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$c]);
    }
    foreach (array_unique($made) as $pth) {
        if (preg_match('#^uploads/questions/[\w.-]+\.svg$#', (string)$pth)) @unlink(APP_ROOT . '/' . $pth);
    }
    Db::run('DELETE FROM app_settings');
    foreach ($settingsBackup as $s0) { Db::run('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', [$s0['setting_key'], $s0['setting_value']]); }
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usageBackup as $u) { Db::insert('ai_usage', $u); }
    echo "\ncleaned up\n";
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
