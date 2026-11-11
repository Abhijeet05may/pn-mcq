<?php
// The AI fixer end to end against tools/ai_mock.php, over 30 questions
// with seeded mistakes. Needs 'ai' => ['api_url' => ...ai_mock.php] in
// credentials.local.php while it runs. Cleans up after itself.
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
$usageBackup = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$chapterId = Db::insert('chapters', ['name' => 'ZZ AI fixer test', 'category' => $cat, 'is_visible' => 0]);
@mkdir(UPLOAD_DIR . '/questions', 0755, true);
$img = 'uploads/questions/zz_fixflow_' . bin2hex(random_bytes(4)) . '.png';
file_put_contents(APP_ROOT . '/' . $img, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));

$ids = [];
$mk = function (string $question, string $solution = 'Use $F = ma$ to get the answer.', array $opts = ['$2\,N$', '$4\,N$', '$6\,N$', '$8\,N$'], string $key = '2') use ($cat, $chapterId, &$ids): int {
    $id = Question::save(['question_type' => 'single', 'question' => $question, 'category' => $cat, 'chapter_id' => $chapterId,
        'option1' => $opts[0], 'option2' => $opts[1], 'option3' => $opts[2], 'option4' => $opts[3], 'correct_options' => $key,
        'solution' => $solution, 'difficulty' => 'easy', 'is_active' => 0]);
    $ids[] = $id;
    return $id;
};

try {
    setting('ai_key_gemini', Ai::encrypt('test-key-gemini'));
    setting('aifix_enabled', '1');
    setting('aifix_provider', 'gemini');
    setting('aifix_model', 'gemini-3.8-flash');
    setting('aifix_auto_apply_safe', '0');
    setting('aifix_daily_limit', '1000');
    setting('katex_scan_failures', '');

    // Seeded mistakes.
    $spell   = $mk('A force acts on teh block of mass 2 kg. Find the force needed for 2 m/s² acceleration.');
    $latex   = $mk('A body has $\frac{1}{2$ of its mass removed. Find the new force for 2 m/s².');
    $num     = $mk('A force acts on teh body of mass 5 kg. MOCKFIX:changenum Find it.');
    $dropimg = $mk("Lok at the figure. MOCKFIX:dropimg\n[[img:$img]]\nFind the force.");
    $keepimg = $mk("Lok at the figure. MOCKFIX:keepimg\n[[img:$img]]\nFind the force.");
    $swap    = $mk('Which force is right? MOCKFIX:swap teh answer.', 'Use $F = ma$.', ['Pull', 'Push', 'Neither', 'Both']);
    $droprow = $mk('Use teh table in the solution. MOCKFIX:droprow', "[[table]]\n<table><tr><td>F</td><td>4 N</td></tr><tr><td>m</td><td>2 kg</td></tr></table>\n[[/table]]\nSo F = 4 N.");
    $missing = $mk('A car stops in 4 s. Find its deceleration. MOCKFIX:missing');
    $wrong   = $mk('A force of 4 N acts on a 2 kg mass. Find the acceleration. MOCKFIX:wrongkey');
    $lowconf = $mk('A force acts on teh cart of mass 3 kg. MOCKFIX:lowconf Find it.');
    $badtex  = $mk('A force acts on teh trolley with speed $v$ and mass 2 kg. MOCKFIX:badlatex Find it.');
    $empty   = $mk('A force of 6 N acts on a 3 kg mass. Find the acceleration.', '');
    // Clean ones, to make 30.
    for ($i = 0; $i < 18; $i++) {
        $mk("A force of " . ($i + 2) . " N acts on a 1 kg mass. Find the acceleration in case $i.");
    }
    check('30 questions seeded', count($ids) === 30);

    $errorsOnly = AiFixer::candidates([$chapterId], 'errors_only');
    check('errors-only picks only flagged questions', in_array($latex, $errorsOnly, true) && in_array($empty, $errorsOnly, true) && count($errorsOnly) < 30,
        count($errorsOnly) . ' picked');

    // ---- full run, auto-apply off ------------------------------------------------
    $run = AiFixer::startRun([$chapterId], 'full', 1);
    $steps = 0;
    do { $p = AiFixer::step($run); } while (empty($p['done']) && !isset($p['message']) && ++$steps < 50);
    check('full run of 30 finishes', $p['done'] && $p['processed'] === 30 && $p['total'] === 30, json_encode($p));
    $fix = static fn(int $qid) => Db::one('SELECT * FROM ai_fixes WHERE question_id = ? ORDER BY id DESC LIMIT 1', [$qid]);
    $fixed = static fn(int $qid) => json_decode((string)($fix($qid)['fixed'] ?? ''), true) ?: [];

    check('spelling fix offered, pending', ($fixed($spell)['question'] ?? '') !== '' && str_contains($fixed($spell)['question'], 'the block') && $fix($spell)['status'] === 'pending');
    check('LaTeX brace fixed', str_contains($fixed($latex)['question'] ?? '', '\frac{1}{2}$'));
    // A number moved in the question or solution is never a safe fix; it is
    // offered as a proposal for a person to read (a garbled solution needs it).
    $numProp = json_decode((string)$fix($num)['proposal'], true) ?: [];
    check('number change is not a safe fix, it becomes a proposal', !isset($fixed($num)['question']) && !empty($numProp['question'])
        && str_contains((string)$numProp['reason'], 'a number changed') && $fix($num)['status'] === 'pending', json_encode($fix($num)));
    check('dropped picture rejected', !isset($fixed($dropimg)['question']));
    check('fix of a question with a picture keeps the marker', str_contains($fixed($keepimg)['question'] ?? '', "[[img:$img]]") && str_contains($fixed($keepimg)['question'], 'Look at'), json_encode($fixed($keepimg)));
    check('option swap rejected', !isset($fixed($swap)['option1']) && !isset($fixed($swap)['option2']));
    check('table row removal rejected', !isset($fixed($droprow)['solution']));
    $prop = json_decode((string)$fix($missing)['proposal'], true);
    check('missing value => proposal with a reason, nothing applied', $prop && str_contains($prop['question'], '20 m/s') && $prop['reason'] !== ''
        && Question::find($missing)['question'] === 'A car stops in 4 s. Find its deceleration. MOCKFIX:missing');
    check('wrong key flagged, key untouched', str_contains((string)$fix($wrong)['fix_types'], 'answer_suspect') && $fix($wrong)['answer_agrees'] === 0
        && Question::find($wrong)['correct_options'] === '2');
    check('empty solution found by the free checks', str_contains((string)$fix($empty)['issues'], 'no solution'));
    check('clean questions recorded as checked and hidden', Db::value("SELECT status FROM ai_fixes WHERE question_id = ? ORDER BY id DESC LIMIT 1", [end($ids)]) === 'accepted');
    check('a second run skips questions already checked as they stand', count(AiFixer::candidates([$chapterId], 'full')) === 0);
    check('"AI fix pending" and "AI flagged" lists', in_array($spell, AiFixer::pendingQuestionIds(), true) && in_array($wrong, AiFixer::flaggedQuestionIds(), true));

    // ---- accept, edit, reject, revert, stale ------------------------------------------
    $f = $fix($spell);
    AiFixer::apply((int)$f['id'], 1, 'accepted');
    $q = Question::find($spell);
    $f = Db::one('SELECT * FROM ai_fixes WHERE id = ?', [$f['id']]);
    check('accept writes the fix, keeps a revision, refreshes the fingerprint', str_contains($q['question'], 'the block') && $f['status'] === 'accepted' && $f['revision_id']
        && $q['fingerprint'] === question_fingerprint($q['question']) && $q['correct_options'] === '2');
    AiFixer::revert((int)$f['id'], 1);
    check('revert brings the original back', str_contains(Question::find($spell)['question'], 'teh block') && Db::value('SELECT status FROM ai_fixes WHERE id = ?', [$f['id']]) === 'reverted');

    $f = $fix($latex);
    AiFixer::apply((int)$f['id'], 1, 'edited', ['question' => 'A body has $\tfrac{1}{2}$ of its mass removed. Find the new force for 2 m/s².']);
    check('edit then accept writes the edited text', str_contains(Question::find($latex)['question'], '\tfrac') && Db::value('SELECT status FROM ai_fixes WHERE id = ?', [$f['id']]) === 'edited');

    $f = $fix($lowconf);
    AiFixer::reject((int)$f['id'], 1);
    check('reject leaves the question alone', str_contains(Question::find($lowconf)['question'], 'teh cart') && Db::value('SELECT status FROM ai_fixes WHERE id = ?', [$f['id']]) === 'rejected');

    $f = $fix($keepimg);
    sleep(1);
    Db::run("UPDATE questions SET question = CONCAT(question, ' ') WHERE id = ?", [$keepimg]);
    AiFixer::markStale();
    check('a question edited since the check makes its fix stale', Db::value('SELECT status FROM ai_fixes WHERE id = ?', [$f['id']]) === 'stale');
    try {
        AiFixer::apply((int)$f['id'], 1, 'accepted');
        check('a stale fix cannot be applied', false);
    } catch (RuntimeException $e) {
        check('a stale fix cannot be applied', true);
    }

    // ---- the daily limit never cuts a started run short --------------------------------
    // Five new questions at every level; the limit leaves room for two checks.
    $levelIds = [];
    foreach (['easy', 'medium', 'hard', 'medium', 'hard'] as $i => $level) {
        $levelIds[] = Question::save(['question_type' => 'single', 'question' => "A force of " . ($i + 30) . " N acts on a 1 kg mass. Find the acceleration, level $level.",
            'category' => $cat, 'chapter_id' => $chapterId, 'option1' => '1', 'option2' => '2', 'option3' => '3', 'option4' => '4',
            'correct_options' => '1', 'solution' => 'Use $F = ma$.', 'difficulty' => $level, 'is_active' => 0]);
    }
    setting('aifix_daily_limit', (string)(AiFixer::usedToday() + 2));
    $run = AiFixer::startRun([$chapterId], 'full', 1);
    $steps = 0;
    do { $p = AiFixer::step($run); } while (empty($p['done']) && !isset($p['message']) && ++$steps < 50);
    // Questions edited above are due again too, so the run holds more than the five.
    $inRun = array_map('intval', array_column(Db::all('SELECT DISTINCT question_id FROM ai_fixes WHERE run_id = ?', [$run]), 'question_id'));
    check('a started run checks the whole chapter, every level, past the daily limit', $p['done'] && $p['processed'] === $p['total'] && $p['total'] >= 5
        && !isset($p['message']) && !array_diff($levelIds, $inRun) && count($inRun) === $p['total'], json_encode($p));
    check('…all three levels were in it', count(array_unique(array_column(Db::all('SELECT q.difficulty FROM ai_fixes f JOIN questions q ON q.id = f.question_id WHERE f.run_id = ?', [$run]), 'difficulty'))) === 3);
    try {
        AiFixer::startRun([$chapterId], 'full', 1);
        check('with the limit used up, a new run does not start', false);
    } catch (RuntimeException $e) {
        check('with the limit used up, a new run does not start', str_contains($e->getMessage(), 'limit'));
    }
    setting('aifix_daily_limit', '1000');

    // ---- auto-apply on ----------------------------------------------------------------
    setting('aifix_auto_apply_safe', '1');
    Db::run("DELETE FROM ai_fixes WHERE question_id IN (?, ?, ?, ?)", [$lowconf, $badtex, $swap, $num]);
    Db::run("UPDATE questions SET question = REPLACE(question, 'MOCKFIX:lowconf', 'MOCKFIX:lowconf') WHERE id = ?", [$lowconf]);
    $run = AiFixer::startRun([$chapterId], 'full', 1);
    $verify = [];
    do { $p = AiFixer::step($run); $verify = array_merge($verify, $p['verify'] ?? []); } while (empty($p['done']) && ++$steps < 100);
    $vids = array_column($verify, 'id');
    $badId = (int)$fix($badtex)['id'];
    check('only high-confidence safe fixes are offered for auto-apply', in_array($badId, $vids, true) && !in_array((int)$fix($lowconf)['id'], $vids, true), json_encode($vids));
    // The browser draws them; the broken-LaTeX one fails to draw.
    $okIds = array_values(array_diff($vids, [$badId]));
    $n = AiFixer::autoApply($okIds, [$badId => 'Expected group after \frac']);
    check('fixes that draw are auto-applied with a revision', $n === count($okIds) && $n > 0
        && Db::value("SELECT COUNT(*) FROM ai_fixes WHERE id IN (" . implode(',', array_map('intval', $okIds ?: [0])) . ") AND status = 'auto_applied' AND verified = 0 AND revision_id IS NOT NULL") == $n);
    check('a fix KaTeX cannot draw stays pending with the reason', Db::value('SELECT status FROM ai_fixes WHERE id = ?', [$badId]) === 'pending'
        && str_contains((string)Db::value('SELECT guard_notes FROM ai_fixes WHERE id = ?', [$badId]), 'KaTeX'));
    check('auto-apply never touches incomplete or answer flags', $fix($missing)['status'] === 'pending' && $fix($wrong)['status'] === 'pending');
    AiFixer::verify((int)$okIds[0], 1);
    check('verify marks an auto-fix as checked', (int)Db::value('SELECT verified FROM ai_fixes WHERE id = ?', [$okIds[0]]) === 1);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    @unlink(APP_ROOT . '/' . $img);
    Db::run('DELETE FROM ai_fix_runs WHERE id IN (SELECT run_id FROM ai_fixes WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?))', [$chapterId]);
    Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    Db::run('DELETE FROM app_settings');
    foreach ($settingsBackup as $s) {
        Db::run('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', [$s['setting_key'], $s['setting_value']]);
    }
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usageBackup as $u) { Db::insert('ai_usage', $u); }
    echo "\ncleaned up\n";
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
