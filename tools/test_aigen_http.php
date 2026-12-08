<?php
// The AI generator pages through real HTTP, as a browser would, against
// tools/ai_mock.php. Makes a throwaway editor and super admin, a test
// chapter, and removes all of it afterwards.
//     run with the AI address pointed at the mock (see test_aigen_flow.php)
require __DIR__ . '/../config/config.php';

if (AI_API_URL === null || !str_contains(AI_API_URL, 'ai_mock.php')) {
    exit("Point 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php first.\n");
}
const BASE = 'http://localhost/pn-mcq/';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}

final class Browser
{
    private string $jar;
    public int $status = 0;
    public string $location = '';
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $path): string { return $this->go($path, null); }
    public function post(string $path, array $fields): string { return $this->go($path, $fields); }
    private function go(string $path, ?array $fields): string
    {
        $c = curl_init(BASE . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 120]);
        if ($fields !== null) {
            curl_setopt($c, CURLOPT_POST, true);
            curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($fields));
        }
        $raw = (string)curl_exec($c);
        $this->status = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
        curl_close($c);
        preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
        $this->location = trim($m[1] ?? '');
        return substr($raw, $hs);
    }
    public static function csrf(string $html): string
    {
        preg_match('/name="_csrf" value="([^"]+)"/', $html, $m);
        return $m[1] ?? '';
    }
    public function login(string $page, string $user, string $pw): void
    {
        $html = $this->get($page);
        $this->post($page, ['_csrf' => self::csrf($html), 'username' => $user, 'password' => $pw]);
    }
}
function clean(string $html): bool
{
    return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $html);
}

$settingsBackup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usageBackup = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$chapterId = Db::insert('chapters', ['name' => 'ZZ AI http test', 'category' => $cat, 'is_visible' => 0]);
$pw = 'Test#Pass-' . bin2hex(random_bytes(3));
$hash = password_hash($pw, PASSWORD_DEFAULT);
$editorId = Db::insert('admin_users', ['username' => 'zz_ai_editor', 'password_hash' => $hash, 'display_name' => 'ZZ editor', 'role' => 'editor']);
$superId = Db::insert('admin_users', ['username' => 'zz_ai_super', 'password_hash' => $hash, 'display_name' => 'ZZ super', 'role' => 'superadmin']);

try {
    foreach ([['ai_key_claude', Ai::encrypt('test-key-claude')], ['ai_key_gemini', Ai::encrypt('test-key-gemini')],
              ['aigen_enabled', '1'], ['aigen_auto_approve', '0'], ['aigen_approved_active', '0'], ['aigen_daily_limit', '1000']] as [$k, $v]) {
        set_setting($k, $v);
    }

    $ed = new Browser();
    $ed->login('login.php', 'zz_ai_editor', $pw);
    $html = $ed->get('qbank/ai_generate.php');
    check('editor opens the generator', $ed->status === 200 && str_contains($html, 'Generate questions') && clean($html), (string)$ed->status);
    check('sidebar shows the AI pages', str_contains($html, 'AI generator') && str_contains($html, 'AI review'));
    check('help box is there', str_contains($html, 'How this page works') && str_contains($html, 'daily limit'));
    check('the key is never in the page', !str_contains($html, 'test-key-'));

    $ed->post('qbank/ai_generate.php', ['_csrf' => Browser::csrf($html), 'action' => 'start', 'chapter_ids' => [$chapterId],
        'question_type' => 'single', 'difficulty' => 'medium', 'count' => 7, 'extra' => '', 'allow_figures' => '1']);
    preg_match('/run=(\d+)/', $ed->location, $m);
    $runId = (int)($m[1] ?? 0);
    check('start redirects to the run', $ed->status === 302 && $runId > 0, $ed->location);
    // One question per call: MOCK:disagree would spoil every one, so it gets a run of its own.
    $ed->post('qbank/ai_generate.php', ['_csrf' => Browser::csrf($html), 'action' => 'start', 'chapter_ids' => [$chapterId],
        'question_type' => 'single', 'difficulty' => 'medium', 'count' => 1, 'extra' => 'MOCK:disagree', 'allow_figures' => '1']);
    preg_match('/run=(\d+)/', $ed->location, $m);
    $disRun = (int)($m[1] ?? 0);
    for ($i = 0; $i < 10 && empty(AiGenerator::step($disRun)['done']); $i++);
    $ed->post('qbank/ai_generate.php', ['_csrf' => Browser::csrf($html), 'action' => 'start', 'chapter_ids' => [],
        'question_type' => 'single', 'difficulty' => 'medium', 'count' => 1]);
    check('start with no chapter is refused with a message', $ed->status === 302 && !str_contains($ed->location, 'run='), $ed->location);
    $html = $ed->get('qbank/ai_generate.php?run=' . $runId);
    check('run page shows progress', str_contains($html, 'id="run-bar"') && clean($html));
    $csrf = Browser::csrf($html);
    $steps = 0;
    do {
        $p = json_decode($ed->post('qbank/ai_generate_step.php', ['_csrf' => $csrf, 'run' => $runId, 'action' => 'step']), true);
    } while (is_array($p) && empty($p['done']) && !isset($p['message']) && ++$steps < 60);
    check('stepping through HTTP finishes the run', is_array($p) && ($p['status'] ?? '') === 'done' && $p['saved'] === 7, json_encode($p));
    $bad = json_decode($ed->post('qbank/ai_generate_step.php', ['_csrf' => 'nope', 'run' => $runId]), true);
    check('step refuses a wrong CSRF token', ($bad['ok'] ?? true) === false);

    $html = $ed->get('qbank/ai_review.php?tab=attention');
    check('review: disagreements under Needs attention', str_contains($html, 'The two AIs disagree') && clean($html));
    check('review: a card that cannot be ticked says why, and the bar counts', str_contains($html, 'cannot be ticked: the reviewer got a different answer')
        && preg_match('/\d+ of \d+ on this page can be ticked/', $html) === 1);
    $html = $ed->get('qbank/ai_review.php?tab=drafts&run=' . $runId);
    check('review: drafts agree', substr_count($html, 'Both AIs got the same answer') >= 3 && clean($html));
    check('review: no student data on the page', !preg_match('/phone|roll_no|student_name/i', $html));
    preg_match_all('/name="ids\[\]" value="(\d+)"/', $html, $m);
    $ids = $m[1];
    check('drafts can be ticked for bulk approve', count($ids) >= 3);
    $csrf = Browser::csrf($html);

    $ed->post('qbank/ai_review_action.php', ['_csrf' => $csrf, 'action' => 'approve', 'id' => $ids[0], 'return' => 'tab=drafts']);
    check('approve redirects back to the tab', $ed->status === 302 && str_contains($ed->location, 'tab=drafts'), $ed->location);
    check('approved into the bank', (int)Db::value("SELECT COUNT(*) FROM questions WHERE chapter_id = ? AND source = 'ai'", [$chapterId]) === 1);

    $ed->post('qbank/ai_review_action.php', ['_csrf' => $csrf, 'action' => 'bulk_approve', 'ids' => [$ids[1], $ids[2]], 'return' => 'tab=drafts']);
    check('bulk approve', (int)Db::value("SELECT COUNT(*) FROM questions WHERE chapter_id = ? AND source = 'ai'", [$chapterId]) === 3);

    $ed->post('qbank/ai_review_action.php', ['_csrf' => $csrf, 'action' => 'reject', 'id' => $ids[3] ?? $ids[0], 'return' => '']);
    check('reject', Db::value('SELECT status FROM ai_gen_questions WHERE id = ?', [$ids[3] ?? 0]) === 'rejected');

    $ed->get('qbank/ai_review_action.php?action=approve&id=' . ($ids[4] ?? 0));
    check('approve by GET does nothing', Db::value('SELECT status FROM ai_gen_questions WHERE id = ?', [$ids[4] ?? 0]) !== 'approved');

    $att = (int)Db::value("SELECT id FROM ai_gen_questions WHERE run_id = ? AND status = 'needs_attention' LIMIT 1", [$disRun]);
    $html = $ed->get('qbank/ai_draft_edit.php?id=' . $att . '&return=' . rawurlencode('tab=attention'));
    file_put_contents(sys_get_temp_dir() . '/pn_edit_page.html', $html);
    check('edit page opens', $ed->status === 200 && str_contains($html, 'Save and check again') && clean($html), (string)$ed->status);
    $g = Db::one('SELECT * FROM ai_gen_questions WHERE id = ?', [$att]);
    // The teacher corrects the key to the reviewer's answer and drops the tag the mock disagrees on.
    $ed->post('qbank/ai_draft_edit.php', ['_csrf' => Browser::csrf($html), 'id' => $att, 'return' => 'tab=attention',
        'question_type' => 'single', 'difficulty' => 'medium', 'question' => str_replace(':x]', ']', $g['question']),
        'option1' => $g['option1'], 'option2' => $g['option2'], 'option3' => $g['option3'], 'option4' => $g['option4'],
        'correct' => parse_options($g['correct_options']), 'solution' => $g['solution'], 'question_svg' => '', 'solution_svg' => '']);
    $g2 = Db::one('SELECT * FROM ai_gen_questions WHERE id = ?', [$att]);
    check('edit saves and re-reviews', $ed->status === 302 && $g2['review_status'] === 'pass' && $g2['status'] === 'draft', json_encode([$ed->status, $g2['review_status'], $g2['status']]));
    $html = $ed->post('qbank/ai_draft_edit.php', ['_csrf' => Browser::csrf($ed->get('qbank/ai_draft_edit.php?id=' . $att)), 'id' => $att,
        'question_type' => 'single', 'difficulty' => 'medium', 'question' => 'x', 'option1' => 'a', 'option2' => 'a', 'option3' => 'b', 'option4' => 'c',
        'correct' => [1, 2], 'solution' => 's']);
    check('edit refuses a broken question and says why', $ed->status === 200 && str_contains($html, 'Not saved') && clean($html));

    // Rules 4 and 5: editors stay out of super admin pages.
    $ed->get('super/ai.php');
    check('editor cannot open super/ai.php (sent to their own home)', $ed->status === 302 && !str_contains($ed->location, 'super/ai'), $ed->status . ' ' . $ed->location);
    $ed->get('super/ai_bank_review.php');
    check('editor cannot open the bank review', $ed->status === 302, (string)$ed->status);

    // ---- super admin: settings, backfill, bank review ------------------
    $su = new Browser();
    $su->login('super/login.php', 'zz_ai_super', $pw);
    $html = $su->get('super/ai.php');
    check('super admin opens AI settings with the generator section', $su->status === 200 && str_contains($html, 'Question generator') && clean($html), (string)$su->status);
    check('settings page never shows a key', !str_contains($html, 'test-key-'));
    $csrf = Browser::csrf($html);
    $su->post('super/ai.php', ['_csrf' => $csrf, 'action' => 'save_gen', 'aigen_enabled' => '1', 'aigen_provider' => 'claude', 'aigen_model' => 'claude-haiku-4-5',
        'aireview_provider' => 'claude', 'aireview_model' => 'claude-haiku-4-5', 'aigen_daily_limit' => '300', 'aigen_max_per_run' => '40',
        'aigen_auto_approve' => '1', 'aigen_approved_active' => '1', 'aigen_audit_daily' => '5', 'aigen_similarity_reject' => '85',
        'aigen_similarity_warn' => '65', 'aibank_daily_limit' => '100', 'aibank_cost_per_question' => '0.003',
        'aiprice_claude_in' => '1', 'aiprice_claude_out' => '5', 'aiprice_gemini_in' => '0.75', 'aiprice_gemini_out' => '3.75', 'aiprice_openai_in' => '0', 'aiprice_openai_out' => '0']);
    settings_cache(true);
    check('generator settings saved', get_setting('aigen_max_per_run') === '40' && get_setting('aigen_auto_approve') === '1' && get_setting('aireview_provider') === 'claude', json_encode([get_setting('aigen_max_per_run'), get_setting('aigen_auto_approve')]));
    $html = $su->get('super/ai.php');
    check('same provider for both is warned, not blocked', str_contains($html, 'same provider'));

    // The real bank may hold thousands without one; a chunk fills 500
    // (the same work the button does) and the count left goes down.
    $before = (int)Db::value('SELECT COUNT(*) FROM questions WHERE skeleton_fingerprint IS NULL');
    $r = json_decode($su->post('super/ai.php', ['_csrf' => Browser::csrf($html), 'action' => 'backfill']), true);
    check('backfill chunk fills up to 500 skeleton fingerprints', is_array($r) && ($r['ok'] ?? false)
        && $r['done'] === min(500, $before) && $r['left'] === $before - $r['done'], json_encode([$before, $r]));
    $sample = Db::one('SELECT question, skeleton_fingerprint FROM questions WHERE skeleton_fingerprint IS NOT NULL ORDER BY RAND() LIMIT 1');
    check('backfilled value is the real skeleton', $sample && $sample['skeleton_fingerprint'] === QuestionMatch::skeletonFingerprint($sample['question']));
    // One bank question in the test chapter with a key the reviewer will dispute.
    Db::run("UPDATE questions SET correct_options = IF(correct_options = '1', '2', '1') WHERE chapter_id = ? ORDER BY id LIMIT 1", [$chapterId]);

    $html = $su->get('super/ai_bank_review.php');
    check('bank review page opens', $su->status === 200 && str_contains($html, 'Estimated cost') && clean($html), (string)$su->status);
    $csrf = Browser::csrf($html);
    $st = json_decode($su->post('super/ai_bank_review.php', ['_csrf' => $csrf, 'action' => 'start', 'chapters' => [$chapterId]]), true);
    check('bank review starts', ($st['ok'] ?? false) && $st['left'] >= 3, json_encode($st));
    $n = 0;
    do {
        $st = json_decode($su->post('super/ai_bank_review.php', ['_csrf' => $csrf, 'action' => 'step']), true);
    } while (($st['ok'] ?? false) && empty($st['done']) && ++$n < 30);
    check('bank review runs to the end', ($st['done'] ?? false) && (int)Db::value('SELECT COUNT(*) FROM ai_bank_reviews r JOIN questions q ON q.id = r.question_id WHERE q.chapter_id = ?', [$chapterId]) >= 3, json_encode($st));
    $html = $su->get('super/ai_bank_review.php');
    preg_match('/name="review_id" value="(\d+)"/', $html, $m);
    check('flagged questions listed with a link to the editor', isset($m[1]) && str_contains($html, 'question_edit.php?id='), '');
    if (isset($m[1])) {
        $su->post('super/ai_bank_review.php', ['_csrf' => Browser::csrf($html), 'action' => 'resolve', 'review_id' => $m[1]]);
        check('mark resolved', (int)Db::value('SELECT resolved FROM ai_bank_reviews WHERE id = ?', [$m[1]]) === 1);
    }
    $html = $ed->get('qbank/questions.php?problem=1&chapter_id=' . $chapterId);
    check('questions page "Has problem" still works', $ed->status === 200 && clean($html));

    // Auto-approve and the audit tab.
    $html = $ed->get('qbank/ai_generate.php');
    $ed->post('qbank/ai_generate.php', ['_csrf' => Browser::csrf($html), 'action' => 'start', 'chapter_ids' => [$chapterId],
        'question_type' => 'single', 'difficulty' => 'hard', 'count' => 3, 'extra' => '', 'allow_figures' => '1']);
    preg_match('/run=(\d+)/', $ed->location, $m);
    $run2 = (int)$m[1];
    $csrf = Browser::csrf($ed->get('qbank/ai_generate.php?run=' . $run2));
    $n = 0;
    do {
        $p = json_decode($ed->post('qbank/ai_generate_step.php', ['_csrf' => $csrf, 'run' => $run2]), true);
    } while (empty($p['done']) && ++$n < 30);
    check('auto-approved and live (setting on)', (int)Db::value("SELECT COUNT(*) FROM ai_gen_questions g JOIN questions q ON q.id = g.approved_question_id WHERE g.run_id = ? AND g.auto_approved = 1 AND q.is_active = 1", [$run2]) === 3);
    $html = $ed->get('qbank/ai_review.php?tab=audit');
    check('audit tab lists them', $ed->status === 200 && str_contains($html, 'name="result" value="wrong"') && clean($html));
    $html = $ed->get('qbank/ai_review.php?tab=runs');
    check('runs tab', str_contains($html, '<th>Progress</th>') && str_contains($html, ' saved') && str_contains($html, 'class="runs-tabs"') && clean($html));
    $html = $ed->get('qbank/ai_review.php?tab=approved');
    check('approved tab links to the bank question', str_contains($html, 'question_edit.php?id=') && clean($html));

    // ---- topics page ----------------------------------------------------
    $html = $ed->get('qbank/topics.php?chapter=' . $chapterId);
    check('editor opens a chapter\'s topics', $ed->status === 200 && str_contains($html, 'Add topics') && str_contains($html, 'Suggest with AI') && clean($html));
    $csrf = Browser::csrf($html);
    $ed->post('qbank/topics.php', ['_csrf' => $csrf, 'action' => 'add', 'chapter' => $chapterId, 'names' => "Work done\nPower\n\nWork done"]);
    check('topics added from the box, repeats skipped', $ed->status === 302 && count(Topic::forChapter($chapterId)) === 2);
    $s = json_decode($ed->post('qbank/topics.php', ['_csrf' => $csrf, 'action' => 'suggest', 'chapter' => $chapterId]), true);
    check('suggest answers with names and saves nothing', ($s['ok'] ?? false) && count($s['topics']) === 3 && count(Topic::forChapter($chapterId)) === 2, json_encode($s));
    $ed->get('qbank/topics.php?action=delete&chapter=' . $chapterId . '&id=' . Topic::forChapter($chapterId)[0]['id']);
    check('delete by GET does nothing', count(Topic::forChapter($chapterId)) === 2);
    $ed->post('qbank/topics.php', ['_csrf' => $csrf, 'action' => 'delete', 'chapter' => $chapterId, 'id' => Topic::forChapter($chapterId)[0]['id']]);
    check('delete by POST', count(Topic::forChapter($chapterId)) === 1);
    $html = $ed->get('qbank/ai_generate.php');
    check('generator page carries the chapter\'s topics', str_contains($html, '"name":"Power"') && str_contains($html, 'name="chapter_ids[]"') && clean($html));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach (Db::all('SELECT image, solution_image FROM questions WHERE chapter_id = ?', [$chapterId]) as $r) {
        foreach ([$r['image'], $r['solution_image']] as $f) {
            if ($f && is_file(APP_ROOT . '/' . $f)) @unlink(APP_ROOT . '/' . $f);
        }
    }
    Db::run('DELETE FROM ai_bank_reviews WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?)', [$chapterId]);
    Db::run('DELETE FROM ai_gen_questions WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM ai_generation_runs WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    Db::run('DELETE FROM admin_users WHERE id IN (?, ?)', [$editorId, $superId]);
    Db::run("DELETE FROM login_attempts WHERE username LIKE 'zz_ai_%'");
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
