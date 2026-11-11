<?php
// Each AI step says what it did and what comes next, one item at a
// time, for the "now working on" line. Against tools/ai_mock.php.
require __DIR__ . '/../config/config.php';
if (AI_API_URL === null || !str_contains(AI_API_URL, 'ai_mock.php')) {
    exit("Point 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php first.\n");
}
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
$backup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usage = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$ch = Db::insert('chapters', ['name' => 'ZZ activity', 'category' => $cat, 'is_visible' => 0]);
try {
    foreach (['ai_key_gemini' => Ai::encrypt('k-gemini'), 'ai_key_claude' => Ai::encrypt('k-claude'), 'aifix_enabled' => '1', 'aigen_enabled' => '1',
              'aifix_auto_apply_safe' => '0', 'aigen_auto_approve' => '0', 'aigen_daily_limit' => '1000', 'aifix_daily_limit' => '1000', 'aibank_daily_limit' => '1000'] as $k => $v) { set_setting($k, $v); }
    settings_cache(true);
    $ids = [];
    foreach (['A force acts on teh block of mass 2 kg. Find it.', 'A force of 4 N acts on a 2 kg mass. Find the acceleration.', 'A force acts on teh cart. Find it.'] as $t) {
        $ids[] = Question::save(['question_type' => 'single', 'question' => $t, 'category' => $cat, 'chapter_id' => $ch, 'option1' => 'a', 'option2' => 'b',
            'option3' => 'c', 'option4' => 'd', 'correct_options' => '2', 'solution' => 'x.', 'difficulty' => 'easy', 'is_active' => 0]);
    }

    // ---- fixer --------------------------------------------------------------
    $run = AiFixer::startRun([$ch], 'full', 1);
    $first = $_SESSION['aifix_queue'][$run][0] ?? null;
    $seen = [];
    $prevNext = $first;
    do {
        $p = AiFixer::step($run);
        foreach ($p['log'] as $item) { $seen[] = $item; }
        check('fixer step: one question, and it was the one announced', count($p['log']) === 1 && $p['log'][0]['id'] === $prevNext, json_encode([$prevNext, $p['log']]));
        $prevNext = $p['next']['id'] ?? null;
    } while (!$p['done']);
    check('fixer: every question listed once, with chapter, text, result and model', count($seen) === 3 && $seen[0]['chapter'] === 'ZZ activity'
        && $seen[0]['text'] !== '' && $seen[0]['result'] !== '' && !empty($seen[0]['model']) && !empty($seen[0]['fix']), json_encode($seen[0]));
    check('fixer: the last step has no next', $p['next'] === null);
    check('fixer: results say what was found', str_contains($seen[0]['result'], 'fix') && $seen[1]['result'] === 'nothing to fix', json_encode(array_column($seen, 'result')));

    // ---- fixer: an unreadable answer skips that question, the run goes on ---
    $bad = [];
    foreach (['MOCKFIX:garbled A force acts on a block.', 'MOCKFIX:latex A force of 6 N acts on a 3 kg mass.', 'A force of 8 N acts on a 4 kg mass.'] as $t) {
        $bad[] = Question::save(['question_type' => 'single', 'question' => $t, 'category' => $cat, 'chapter_id' => $ch, 'option1' => 'a', 'option2' => 'b',
            'option3' => 'c', 'option4' => 'd', 'correct_options' => '2', 'solution' => 'x.', 'difficulty' => 'easy', 'is_active' => 0]);
    }
    $run = AiFixer::startRun([$ch], 'full', 1);
    $results = [];
    do {
        $p = AiFixer::step($run);
        foreach ($p['log'] as $item) { $results[$item['id']] = $item['result']; }
    } while (!$p['done'] && empty($p['message']));
    check('unreadable answer: run did not stop on it', $p['done'] && empty($p['message']), json_encode($p));
    check('unreadable answer: that question is skipped and says why', str_starts_with($results[$bad[0]] ?? '', 'skipped: the AI answer was not valid JSON'), json_encode($results));
    check('unreadable answer: not recorded, so a later run offers it again', !Db::value('SELECT 1 FROM ai_fixes WHERE question_id = ?', [$bad[0]]));
    check('single-backslash LaTeX answer is read', ($results[$bad[1]] ?? '') !== '' && !str_starts_with($results[$bad[1]], 'skipped'), json_encode($results));
    check('the question after it was checked', isset($results[$bad[2]]) && !str_starts_with($results[$bad[2]], 'skipped'), json_encode($results));

    // ---- generator ------------------------------------------------------------
    $grun = AiGenerator::startRun(['chapter_ids' => [$ch], 'type' => 'single', 'level' => 'easy', 'count' => 3, 'figures' => true], 1);
    $next = AiGenerator::nextAction($grun);
    check('generator: first job is writing, with the chapter', $next['verb'] === 'Writing' && str_contains($next['text'], 'ZZ activity'), json_encode($next));
    $p = AiGenerator::step($grun);
    check('generator: a writing step says how many were written', count($p['log']) === 1 && str_contains($p['log'][0]['result'], 'written'), json_encode($p['log']));
    check('generator: next is reviewing a named draft', ($p['next']['verb'] ?? '') === 'Reviewing' && !empty($p['next']['draft']), json_encode($p['next']));
    $draft = $p['next']['draft'];
    $p = AiGenerator::step($grun);
    check('generator: a review step reviews exactly that draft', count($p['log']) === 1 && $p['log'][0]['draft'] === $draft && str_contains($p['log'][0]['result'], 'agree'), json_encode($p['log']));
} finally {
    Db::run('DELETE FROM ai_gen_questions WHERE chapter_id = ?', [$ch]);
    Db::run('DELETE FROM ai_generation_runs WHERE chapter_id = ?', [$ch]);
    Db::run('DELETE FROM ai_fix_runs WHERE id IN (SELECT run_id FROM ai_fixes WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?))', [$ch]);
    Db::run('DELETE FROM questions WHERE chapter_id = ?', [$ch]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$ch]);
    Db::run('DELETE FROM app_settings');
    foreach ($backup as $s) { Db::run('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', [$s['setting_key'], $s['setting_value']]); }
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usage as $u) { Db::insert('ai_usage', $u); }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
