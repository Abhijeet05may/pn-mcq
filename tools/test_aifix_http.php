<?php
// The AI fixer's pages over HTTP against tools/ai_mock.php: a throwaway
// editor and super admin, a few seeded questions, then every page and
// action. Cleans up after itself.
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
function http(string $jar, string $path, ?array $post = null, bool $multipart = false): array
{
    $c = curl_init(BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120]);
    if ($post !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post)); }
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
    return ['code' => $code, 'loc' => trim($m[1] ?? ''), 'body' => substr($raw, $hs)];
}
function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught /i', $h); }

$settingsBackup = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usageBackup = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$chapterId = Db::insert('chapters', ['name' => 'ZZ AI fixer http', 'category' => $cat, 'is_visible' => 0]);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$editorId = Db::insert('admin_users', ['username' => 'zz_fix_ed', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'editor']);
$superId = Db::insert('admin_users', ['username' => 'zz_fix_su', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'superadmin']);
$ids = [];
$mk = function (string $question, string $solution = 'Use $F = ma$.') use ($cat, $chapterId, &$ids): int {
    $ids[] = $id = Question::save(['question_type' => 'single', 'question' => $question, 'category' => $cat, 'chapter_id' => $chapterId,
        'option1' => '$2\,N$', 'option2' => '$4\,N$', 'option3' => '$6\,N$', 'option4' => '$8\,N$', 'correct_options' => '2',
        'solution' => $solution, 'difficulty' => 'easy', 'is_active' => 0]);
    return $id;
};

try {
    foreach (['ai_key_gemini' => Ai::encrypt('test-key-gemini'), 'aifix_enabled' => '1', 'aifix_provider' => 'gemini', 'aifix_auto_apply_safe' => '0',
              'aifix_daily_limit' => '1000', 'katex_scan_failures' => ''] as $k => $v) { set_setting($k, $v); }
    $a = $mk('A force acts on teh block of mass 2 kg. Find the force for 2 m/s².');
    $b = $mk('A force acts on teh cart of mass 2 kg. Find the force for 2 m/s².');
    $c = $mk('A force of 4 N acts on a 2 kg mass. Find the acceleration. MOCKFIX:wrongkey');
    $d = $mk('A car stops in 4 s. Find its deceleration. MOCKFIX:missing');
    $e = $mk('A body has $\frac{1}{2$ mass. Find the force for 2 m/s².');

    $su = tempnam(sys_get_temp_dir(), 's');
    $h = http($su, 'super/login.php')['body'];
    http($su, 'super/login.php', ['_csrf' => csrf($h), 'username' => 'zz_fix_su', 'password' => $pw]);
    $h = http($su, 'super/ai_fix_run.php');
    check('super admin opens the fixer run page', $h['code'] === 200 && clean($h['body']) && str_contains($h['body'], 'Scan LaTeX'));
    $t = csrf($h['body']);
    $est = json_decode(http($su, 'super/ai_fix_run.php', ['_csrf' => $t, 'action' => 'estimate', 'chapters' => [$chapterId], 'mode' => 'errors_only'])['body'], true);
    check('estimate counts the flagged questions', ($est['ok'] ?? false) && $est['count'] >= 1 && isset($est['cost']), json_encode($est));

    // KaTeX scan: the server hands out texts and keeps what the browser says fails.
    $sc = json_decode(http($su, 'super/ai_fix_run.php', ['_csrf' => $t, 'action' => 'scan_texts', 'after' => 0, 'chapters' => [$chapterId]])['body'], true);
    check('scan hands out texts in chunks', ($sc['ok'] ?? false) && count($sc['rows']) === 5);
    $st = json_decode(http($su, 'super/ai_fix_run.php', ['_csrf' => $t, 'action' => 'scan_results', 'reset' => '1',
        'failures' => json_encode([$a => ['question' => 'KaTeX parse error'], 99999999 => ['nonsense' => 'x']])])['body'], true);
    check('scan results stored, unknown fields dropped', ($st['ok'] ?? false) && isset(AiFixer::katexFailures()[$a]['question']) && !isset(AiFixer::katexFailures()[99999999]['nonsense']));

    $s = json_decode(http($su, 'super/ai_fix_run.php', ['_csrf' => $t, 'action' => 'start', 'chapters' => [$chapterId], 'mode' => 'full'])['body'], true);
    check('run starts', ($s['ok'] ?? false) && $s['run'] > 0, json_encode($s));
    $n = 0;
    do { $p = json_decode(http($su, 'super/ai_fix_run.php', ['_csrf' => $t, 'action' => 'step', 'run' => $s['run']])['body'], true); } while (empty($p['done']) && ++$n < 20);
    check('run finishes over HTTP', ($p['done'] ?? false) && $p['processed'] === 5, json_encode($p));
    $bad = http($su, 'super/ai_fix_run.php', ['_csrf' => 'nope', 'action' => 'step', 'run' => $s['run']]);
    // csrf_check() sends 419; Apache here passes it on as 500. Either way: refused.
    check('run step refuses a wrong CSRF token', in_array($bad['code'], [419, 500], true) && str_contains($bad['body'], 'expired'), $bad['code'] . ' ' . substr($bad['body'], 0, 200));

    // ---- the review page, as an editor ------------------------------------------------
    $ed = tempnam(sys_get_temp_dir(), 'e');
    $h = http($ed, 'login.php')['body'];
    http($ed, 'login.php', ['_csrf' => csrf($h), 'username' => 'zz_fix_ed', 'password' => $pw]);
    $page = http($ed, 'qbank/ai_fixed.php?tab=pending');
    check('editor opens AI fixes', $page['code'] === 200 && clean($page['body']) && str_contains($page['body'], 'AI fixes'));
    check('counter shown', preg_match('/<strong>\d+<\/strong> pending/', $page['body']) === 1);
    check('before and after rendered, diff source embedded', str_contains($page['body'], 'fix-before') && str_contains($page['body'], 'fix-after') && str_contains($page['body'], 'class="fix-sources"'));
    check('no student data on the page', !preg_match('/phone|roll_no|student_name/i', $page['body']));
    $flag = http($ed, 'qbank/ai_fixed.php?tab=flagged')['body'];
    check('answer flag tab says what the AI got', str_contains($flag, 'please check') && clean($flag));
    $prop = http($ed, 'qbank/ai_fixed.php?tab=proposal')['body'];
    check('proposal tab shows the reason', str_contains($prop, 'never gives') && clean($prop));

    $fixId = static fn(int $qid) => (int)Db::value('SELECT id FROM ai_fixes WHERE question_id = ? ORDER BY id DESC LIMIT 1', [$qid]);
    $tok = csrf($page['body']);
    http($ed, 'qbank/ai_fix_action.php', ['_csrf' => $tok, 'action' => 'accept', 'id' => $fixId($a), 'return' => 'tab=pending']);
    check('accept over HTTP', str_contains(Question::find($a)['question'], 'the block'));
    http($ed, 'qbank/ai_fix_action.php', ['_csrf' => $tok, 'action' => 'revert', 'id' => $fixId($a), 'return' => '']);
    check('revert over HTTP', str_contains(Question::find($a)['question'], 'teh block'));
    $r = http($ed, 'qbank/ai_fix_action.php', ['_csrf' => $tok, 'action' => 'bulk_accept', 'ids' => [$fixId($b), $fixId($c)], 'return' => '']);
    check('bulk accept takes safe fixes only', str_contains(Question::find($b)['question'], 'the cart') && Db::value('SELECT status FROM ai_fixes WHERE id = ?', [$fixId($c)]) === 'pending');
    $edit = http($ed, 'qbank/ai_fix_edit.php?id=' . $fixId($e));
    check('edit page opens with the AI version', $edit['code'] === 200 && clean($edit['body']) && str_contains($edit['body'], '\frac{1}{2}$'));
    http($ed, 'qbank/ai_fix_edit.php', ['_csrf' => csrf($edit['body']), 'id' => $fixId($e), 'question' => 'A body has $\tfrac{1}{2}$ mass. Find the force for 2 m/s².']);
    check('edit then accept over HTTP', str_contains(Question::find($e)['question'], '\tfrac'));
    http($ed, 'qbank/ai_fix_action.php', ['_csrf' => $tok, 'action' => 'reject', 'id' => $fixId($d), 'return' => '']);
    check('reject over HTTP', Db::value('SELECT status FROM ai_fixes WHERE id = ?', [$fixId($d)]) === 'rejected');
    http($ed, 'qbank/ai_fix_action.php?action=accept&id=' . $fixId($c));
    check('accept by GET does nothing', Db::value('SELECT status FROM ai_fixes WHERE id = ?', [$fixId($c)]) === 'pending');
    foreach (['auto', 'accepted', 'closed'] as $tab) {
        $x = http($ed, 'qbank/ai_fixed.php?tab=' . $tab);
        check("tab $tab renders", $x['code'] === 200 && clean($x['body']), $x['code'] . ' ' . (preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>.{0,300}/s', $x['body'], $mm) ? strip_tags($mm[0]) : ''));
    }

    // ---- the editor's "Check with AI", History, and the problem filters --------------------
    $eh = http($ed, 'qbank/question_edit.php?id=' . $a)['body'];
    check('editor shows Check with AI and History', str_contains($eh, 'Check with AI') && str_contains($eh, 'question_history.php?id=' . $a));
    Db::run('DELETE FROM ai_fixes WHERE question_id = ?', [$a]);
    $one = json_decode(http($ed, 'qbank/ai_fix_one.php', ['_csrf' => csrf($eh), 'question_id' => $a])['body'], true);
    check('Check with AI records a fix and links to it', ($one['ok'] ?? false) && $one['fixes'] === 1 && str_contains($one['review'], 'ai_fixed.php?fix='), json_encode($one));
    $hist = http($ed, 'qbank/question_history.php?id=' . $a);
    check('history page lists versions', $hist['code'] === 200 && clean($hist['body']) && str_contains($hist['body'], 'Restore this version'));
    // The version kept just before the revert holds the accepted fix.
    $rev = (int)Db::value("SELECT id FROM question_revisions WHERE question_id = ? AND reason = 'before restore' ORDER BY id DESC LIMIT 1", [$a]);
    http($ed, 'qbank/question_history.php', ['_csrf' => csrf($hist['body']), 'id' => $a, 'revision_id' => $rev]);
    check('restore from history over HTTP', $rev > 0 && str_contains(Question::find($a)['question'], 'the block'), (string)$rev);
    foreach (['1', 'aifix', 'aiflag', 'latex'] as $pv) {
        $x = http($ed, 'qbank/questions.php?chapter_id=' . $chapterId . '&problem=' . $pv);
        check("questions filter problem=$pv works", $x['code'] === 200 && clean($x['body']));
    }
    $x = http($ed, 'qbank/questions.php?chapter_id=' . $chapterId . '&problem=aiflag')['body'];
    check('"AI flagged" lists the wrong-key question', str_contains($x, '>#' . $c . '<'));

    // ---- "LaTeX error" under Has problem: those questions and no others ---------------------
    $bad = Question::save(['question_type' => 'single', 'question' => 'A mass $m = \frac{1}{2$ kg moves.', 'category' => $cat, 'chapter_id' => $chapterId,
        'option1' => '1', 'option2' => '2', 'option3' => '3', 'option4' => '4', 'correct_options' => '1', 'solution' => 'Easy.', 'difficulty' => 'easy', 'is_active' => 0]);
    $ok = Question::save(['question_type' => 'single', 'question' => 'A mass $m = \frac{1}{2}$ kg moves.', 'category' => $cat, 'chapter_id' => $chapterId,
        'option1' => '1', 'option2' => '2', 'option3' => '3', 'option4' => '4', 'correct_options' => '1', 'solution' => 'Easy.', 'difficulty' => 'easy', 'is_active' => 0]);
    array_push($ids, $bad, $ok);
    $x = http($ed, 'qbank/questions.php?chapter_id=' . $chapterId . '&problem=latex')['body'];
    check('"LaTeX error" filter lists the broken one, not the good one', str_contains($x, '>#' . $bad . '<') && !str_contains($x, '>#' . $ok . '<')
        && str_contains($x, 'value="latex" selected'));
    check('"Any problem" includes it too', str_contains(http($ed, 'qbank/questions.php?chapter_id=' . $chapterId . '&problem=1')['body'], '>#' . $bad . '<'));

    // ---- "Fix with AI" in the list's preview window ---------------------------------------
    $pq = Question::save(['question_type' => 'single', 'question' => 'A force acts on teh wagon of mass 2 kg. Find it.', 'category' => $cat, 'chapter_id' => $chapterId,
        'option1' => '1 N', 'option2' => '2 N', 'option3' => '3 N', 'option4' => '4 N', 'correct_options' => '2', 'solution' => 'Use $F = ma$.', 'difficulty' => 'medium', 'is_active' => 0]);
    $ids[] = $pq;
    $lh = http($ed, 'qbank/questions.php?chapter_id=' . $chapterId)['body'];
    check('preview window offers Fix with AI', str_contains($lh, 'id="q-fix"') && str_contains($lh, 'id="q-fix-note"') && clean($lh));
    $one = json_decode(http($ed, 'qbank/ai_fix_one.php', ['_csrf' => csrf($lh), 'question_id' => $pq, 'note' => 'I think there is a spelling mistake'])['body'], true);
    check('Fix with AI: the note is kept and the change comes back with before and after', ($one['ok'] ?? false)
        && str_contains(implode(' | ', $one['issues']), "Teacher's note: I think there is a spelling mistake")
        && ($one['changes'][0]['kind'] ?? '') === 'fix' && str_contains($one['changes'][0]['after'] ?? '', 'the wagon') && str_contains($one['changes'][0]['before'] ?? '', 'teh wagon')
        && $one['key'] === 'b', json_encode($one));
    check('the note is stored with the fix for the reviewer',str_contains((string)Db::value("SELECT issues FROM ai_fixes WHERE id = ?", [$one['fix_id']]), "Teacher's note")
        && Db::value('SELECT fix_types FROM ai_fixes WHERE id = ?', [$one['fix_id']]) !== null);
    http($ed, 'qbank/ai_fix_one.php?action=accept&fix_id=' . $one['fix_id']);
    check('accept by GET does nothing', str_contains(Question::find($pq)['question'], 'teh wagon'));
    $acc = json_decode(http($ed, 'qbank/ai_fix_one.php', ['_csrf' => csrf($lh), 'action' => 'accept', 'fix_id' => $one['fix_id']])['body'], true);
    check('Accept fixes from the window writes it with a revision', ($acc['ok'] ?? false) && str_contains(Question::find($pq)['question'], 'the wagon')
        && (int)Db::value('SELECT COUNT(*) FROM question_revisions WHERE question_id = ?', [$pq]) > 0);
    $again = json_decode(http($ed, 'qbank/ai_fix_one.php', ['_csrf' => csrf($lh), 'action' => 'accept', 'fix_id' => $one['fix_id']])['body'], true);
    check('a fix cannot be accepted twice', ($again['ok'] ?? true) === false);
    Db::run("UPDATE questions SET question = 'A force acts on teh wagon of mass 2 kg. Find it.' WHERE id = ?", [$pq]);
    $one = json_decode(http($ed, 'qbank/ai_fix_one.php', ['_csrf' => csrf($lh), 'question_id' => $pq])['body'], true);
    $rej = json_decode(http($ed, 'qbank/ai_fix_one.php', ['_csrf' => csrf($lh), 'action' => 'reject', 'fix_id' => $one['fix_id']])['body'], true);
    check('Reject from the window leaves the question alone', ($rej['ok'] ?? false) && str_contains(Question::find($pq)['question'], 'teh wagon')
        && Db::value('SELECT status FROM ai_fixes WHERE id = ?', [$one['fix_id']]) === 'rejected');

    // ---- import preview: AI check this batch ---------------------------------------------
    $h = http($ed, 'qbank/bulk_upload.php')['body'];
    http($ed, 'qbank/bulk_upload.php', ['_csrf' => csrf($h), 'chapter_id' => $chapterId, 'difficulty' => 'easy', 'numerical_tolerance' => '0.01',
        'paper' => new CURLFile(__DIR__ . '/fixtures/paper.docx', 'application/octet-stream', 'paper.docx'),
        'key' => new CURLFile(__DIR__ . '/fixtures/key.docx', 'application/octet-stream', 'key.docx')], true);
    $pv = http($ed, 'qbank/bulk_preview.php')['body'];
    check('preview offers AI check this batch', str_contains($pv, 'AI check this batch'));
    $res = json_decode(http($ed, 'qbank/ai_fix_preview.php', ['_csrf' => csrf($pv), 'index' => 0, 'question' => 'A car accelerates from rest to 20 m/s in 5 s. Find teh acceleration.',
        'option1' => '2', 'option2' => '4', 'option3' => '5', 'option4' => '10', 'solution' => 'x.', 'question_type' => 'single', 'correct_options' => '2'])['body'], true);
    check('preview check suggests a fix without saving anything', ($res['ok'] ?? false) && str_contains($res['fixed']['question'] ?? '', 'the acceleration')
        && (int)Db::value('SELECT COUNT(*) FROM ai_fixes WHERE question_id NOT IN (' . implode(',', $ids) . ') AND created_at > NOW() - INTERVAL 1 MINUTE') === 0, json_encode($res));
    $h = http($ed, 'qbank/bulk_preview.php')['body'];
    http($ed, 'qbank/bulk_upload_cancel.php', ['_csrf' => csrf($h)]);

    // ---- doors -------------------------------------------------------------------------
    $x = http($ed, 'super/ai_fix_run.php');
    check('an editor cannot open the fixer run page', $x['code'] === 302 && !str_contains($x['loc'], 'ai_fix_run'));
    $sa = http($su, 'super/ai.php')['body'];
    check('super/ai.php has the fixer settings', str_contains($sa, 'AI fixer switched on') && clean($sa));
} catch (Throwable $ex) {
    check('no exception', false, get_class($ex) . ': ' . $ex->getMessage() . ' @ ' . $ex->getFile() . ':' . $ex->getLine());
} finally {
    Db::run('DELETE FROM ai_fix_runs WHERE id IN (SELECT run_id FROM ai_fixes WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?))', [$chapterId]);
    Db::run('DELETE FROM questions WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM import_batches WHERE chapter_id = ?', [$chapterId]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$chapterId]);
    Db::run('DELETE FROM admin_users WHERE id IN (?, ?)', [$editorId, $superId]);
    Db::run("DELETE FROM login_attempts WHERE username LIKE 'zz_fix_%'");
    Db::run('DELETE FROM app_settings');
    foreach ($settingsBackup as $s0) { Db::run('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', [$s0['setting_key'], $s0['setting_value']]); }
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usageBackup as $u) { Db::insert('ai_usage', $u); }
    echo "\ncleaned up\n";
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
