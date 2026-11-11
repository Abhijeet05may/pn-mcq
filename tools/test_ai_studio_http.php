<?php
// The AI question studio through real HTTP, against tools/ai_mock.php:
// start a run, step it, edit cards, add to the bank, reject. Makes a
// throwaway editor and chapter and removes them afterwards.
//     run with the AI address pointed at the mock (see test_aigen_flow.php)
require __DIR__ . '/../config/config.php';
if (AI_API_URL === null || !str_contains(AI_API_URL, 'ai_mock.php')) {
    exit("Point 'ai' => ['api_url' => ...ai_mock.php] in credentials.local.php first.\n");
}
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public int $status = 0;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 120]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $r = (string)curl_exec($c);
        $this->status = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        curl_close($c);
        return $r;
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }
function field(string $html, string $name): string
{
    preg_match('/<textarea[^>]*name="' . preg_quote($name, '/') . '"[^>]*>(.*?)<\/textarea>/s', $html, $m);
    return html_entity_decode($m[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

$settings = Db::all('SELECT setting_key, setting_value FROM app_settings');
$usage = Db::all('SELECT * FROM ai_usage WHERE day = CURDATE()');
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$ch = Db::insert('chapters', ['name' => 'ZZ studio', 'category' => $cat, 'is_visible' => 0]);
$pw = 'Studio#' . bin2hex(random_bytes(3));
$uid = Db::insert('admin_users', ['username' => 'zz_studio', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'editor']);
try {
    foreach (['ai_key_gemini' => Ai::encrypt('k-gemini'), 'aigen_enabled' => '1', 'aigen_auto_approve' => '0', 'aigen_daily_limit' => '1000',
              'aigen_provider' => 'gemini', 'aigen_model' => 'gemini-3.8-flash', 'aireview_provider' => 'gemini', 'aireview_model' => 'gemini-3.8-flash'] as $k => $v) {
        set_setting($k, $v);
    }
    $b = new Browser();
    $h = $b->get('login.php');
    $b->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_studio', 'password' => $pw]);

    $html = $b->get('qbank/ai_studio.php');
    check('studio opens with the form and the help box', $b->status === 200 && str_contains($html, 'id="gen-form"') && str_contains($html, 'How this page works') && clean($html));
    // Taken out of the sidebar at the owner's request; the page itself stays.
    check('studio is not in the sidebar', !str_contains($html, '>AI studio<'));
    $csrf = Browser::csrf($html);

    $r = json_decode($b->post('qbank/ai_studio.php', ['_csrf' => $csrf, 'action' => 'start', 'chapter_ids' => [], 'question_type' => 'single', 'difficulty' => 'easy', 'count' => 2]), true);
    check('start with no chapter refused with a reason', ($r['ok'] ?? true) === false && str_contains((string)$r['error'], 'chapter'), json_encode($r));
    $r = json_decode($b->post('qbank/ai_studio.php', ['_csrf' => $csrf, 'action' => 'start', 'chapter_ids' => [$ch], 'question_type' => 'single', 'difficulty' => 'easy', 'count' => 3, 'allow_figures' => '1']), true);
    $run = (int)($r['run'] ?? 0);
    check('start answers with the run and what comes next', ($r['ok'] ?? false) && $run > 0 && ($r['next']['verb'] ?? '') === 'Writing', json_encode($r));
    $p = [];
    for ($i = 0; $i < 30; $i++) {
        $p = json_decode($b->post('qbank/ai_generate_step.php', ['_csrf' => $csrf, 'run' => $run, 'action' => 'step']), true);
        if (!empty($p['done']) || isset($p['message'])) break;
    }
    check('the run finishes through the step endpoint', ($p['status'] ?? '') === 'done' && $p['saved'] === 3, json_encode($p));

    $l = json_decode($b->post('qbank/ai_studio.php', ['_csrf' => $csrf, 'action' => 'list', 'run' => $run]), true);
    check('list gives each draft with its state', count($l['drafts'] ?? []) === 3 && $l['drafts'][0]['review_status'] === 'pass', json_encode($l));
    [$d1, $d2, $d3] = array_map(fn($d) => (int)$d['id'], $l['drafts']);

    $c = json_decode($b->post('qbank/ai_studio.php', ['_csrf' => $csrf, 'action' => 'card', 'id' => $d1]), true);
    $card = (string)($c['html'] ?? '');
    check('card is editable, with the key ticked', str_contains($card, 'name="question"') && str_contains($card, 'name="option4"') && preg_match('/name="correct\[\]" value="\d" class="studio-field" checked/', $card)
        && str_contains($card, 'Add to bank') && str_contains($card, 'data-bulk="1"') && clean($card));
    check('card shows no student data', !preg_match('/phone|roll_no|student_name/i', $card));

    // Edit and add in one go: stored as typed, not sent to the reviewer.
    $g = Db::one('SELECT * FROM ai_gen_questions WHERE id = ?', [$d1]);
    $calls = (int)Db::value("SELECT COALESCE(SUM(calls), 0) FROM ai_usage WHERE day = CURDATE() AND who LIKE 'aireview%'");
    $fields = ['_csrf' => $csrf, 'action' => 'approve', 'id' => $d1, 'edited' => '1', 'question' => $g['question'] . ' (edited)',
        'option1' => $g['option1'], 'option2' => $g['option2'], 'option3' => $g['option3'], 'option4' => 'Changed option',
        'correct' => parse_options($g['correct_options']), 'solution' => $g['solution'], 'difficulty' => 'medium'];
    $a = json_decode($b->post('qbank/ai_studio.php', $fields), true);
    $q = isset($a['question']) ? Question::find((int)$a['question']) : null;
    check('edited card added to the bank as typed', ($a['ok'] ?? false) && $q && str_ends_with($q['question'], '(edited)') && $q['option4'] === 'Changed option' && $q['difficulty'] === 'medium' && $q['source'] === 'ai', json_encode($a));
    check('no second review for an edit added at once', (int)Db::value("SELECT COALESCE(SUM(calls), 0) FROM ai_usage WHERE day = CURDATE() AND who LIKE 'aireview%'") === $calls);
    check('the card now says it is in the bank', str_contains((string)$a['html'], 'Added to the bank as') && !str_contains((string)$a['html'], 'data-act="approve"'));
    $again = json_decode($b->post('qbank/ai_studio.php', ['_csrf' => $csrf, 'action' => 'approve', 'id' => $d1]), true);
    check('adding twice is refused with a reason', ($again['ok'] ?? true) === false && str_contains((string)$again['error'], 'already'), json_encode($again));

    // Save and check again: the reviewer runs on the new text.
    $g = Db::one('SELECT * FROM ai_gen_questions WHERE id = ?', [$d2]);
    $s = json_decode($b->post('qbank/ai_studio.php', ['_csrf' => $csrf, 'action' => 'save', 'id' => $d2, 'question' => $g['question'] . ' Take it slowly.',
        'option1' => $g['option1'], 'option2' => $g['option2'], 'option3' => $g['option3'], 'option4' => $g['option4'],
        'correct' => parse_options($g['correct_options']), 'solution' => $g['solution'], 'difficulty' => 'easy']), true);
    $g2 = Db::one('SELECT * FROM ai_gen_questions WHERE id = ?', [$d2]);
    check('save stores the edit and the reviewer checks it again', ($s['ok'] ?? false) && str_ends_with($g2['question'], 'Take it slowly.') && $g2['review_status'] === 'pass' && $g2['status'] === 'draft', json_encode([$s['ok'] ?? null, $g2['review_status']]));
    $bad = json_decode($b->post('qbank/ai_studio.php', ['_csrf' => $csrf, 'action' => 'save', 'id' => $d2, 'question' => 'x', 'option1' => 'a', 'option2' => 'a',
        'option3' => 'b', 'option4' => 'c', 'correct' => [1, 2], 'solution' => 's']), true);
    check('a broken edit is refused and says why', ($bad['ok'] ?? true) === false && str_contains((string)$bad['error'], 'Not saved'), json_encode($bad));

    // A figure drawn by the AI, carried in the card, stored when added.
    $c = json_decode($b->post('qbank/ai_studio.php', ['_csrf' => $csrf, 'action' => 'card', 'id' => $d2]), true);
    check('card offers to draw a figure, for the question and the solution', str_contains((string)$c['html'], 'data-figure="question"') && str_contains((string)$c['html'], 'data-figure="solution"'));
    $g = Db::one('SELECT * FROM ai_gen_questions WHERE id = ?', [$d2]);
    // Not a circuit: a circuit's figure must come as a description, which this mock answer is not.
    $figText = 'A block of mass 2 kg rests on a smooth incline of angle 30 degrees. Find its acceleration.';
    $fig = json_decode($b->post('qbank/ai_figure.php', ['_csrf' => $csrf, 'id' => $d2, 'which' => 'question', 'question' => $figText]), true);
    check('ai_figure.php answers with a clean SVG and stores nothing', ($fig['ok'] ?? false) && str_contains((string)$fig['svg'], '<svg') && Db::value('SELECT question_svg FROM ai_gen_questions WHERE id = ?', [$d2]) === null, json_encode($fig));
    $nofig = json_decode($b->post('qbank/ai_figure.php', ['_csrf' => 'wrong', 'id' => $d2, 'which' => 'question']), true);
    check('ai_figure.php refuses a wrong CSRF token', ($nofig['ok'] ?? false) !== true);
    $html = $b->get('qbank/ai_draft_edit.php?id=' . $d2);
    check('draft editor offers to draw both figures', substr_count($html, 'class="btn btn-sm js-draw"') === 2 && clean($html));
    $a2 = json_decode($b->post('qbank/ai_studio.php', ['_csrf' => $csrf, 'action' => 'approve', 'id' => $d2, 'edited' => '1', 'question' => $figText,
        'option1' => $g['option1'], 'option2' => $g['option2'], 'option3' => $g['option3'], 'option4' => $g['option4'], 'correct' => parse_options($g['correct_options']),
        'solution' => $g['solution'], 'difficulty' => 'easy', 'question_svg' => (string)($fig['svg'] ?? ''), 'solution_svg' => '']), true);
    $qf = isset($a2['question']) ? Question::find((int)$a2['question']) : null;
    check('the drawn figure goes into the bank as an .svg file', $qf && str_ends_with((string)$qf['image'], '.svg') && is_file(APP_ROOT . '/' . $qf['image']), json_encode($a2));
    if ($qf && $qf['image']) @unlink(APP_ROOT . '/' . $qf['image']);

    $j = json_decode($b->post('qbank/ai_studio.php', ['_csrf' => $csrf, 'action' => 'reject', 'id' => $d3]), true);
    check('reject', ($j['ok'] ?? false) && Db::value('SELECT status FROM ai_gen_questions WHERE id = ?', [$d3]) === 'rejected' && str_contains((string)$j['html'], 'Rejected.'));
    $b->post('qbank/ai_studio.php', ['_csrf' => 'wrong', 'action' => 'reject', 'id' => $d1]);
    check('a wrong CSRF token changes nothing', Db::value('SELECT status FROM ai_gen_questions WHERE id = ?', [$d1]) === 'approved');

    // Other types render their own fields.
    $r = json_decode($b->post('qbank/ai_studio.php', ['_csrf' => $csrf, 'action' => 'start', 'chapter_ids' => [$ch], 'question_type' => 'mix', 'difficulty' => 'mix', 'count' => 8]), true);
    $run2 = (int)$r['run'];
    // 8 leaves room for the passage (its three questions) when its turn comes.
    for ($i = 0; $i < 60; $i++) {
        $p = json_decode($b->post('qbank/ai_generate_step.php', ['_csrf' => $csrf, 'run' => $run2]), true);
        if (!empty($p['done'])) break;
    }
    $html = $b->get('qbank/ai_studio.php?run=' . $run2);
    check('reopening the run shows its cards', $b->status === 200 && substr_count($html, 'class="panel studio-card"') === (int)Db::value('SELECT COUNT(*) FROM ai_gen_questions WHERE run_id = ?', [$run2]) && clean($html));
    check('numerical card has the answer box, passage card the passage', str_contains($html, 'name="numerical_answer"') && str_contains($html, 'name="passage"'));
    $html = $b->get('qbank/ai_generate.php');
    check('the generator page still works with the shared form', $b->status === 200 && str_contains($html, 'name="chapter_ids[]"') && clean($html));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run('DELETE FROM ai_gen_questions WHERE chapter_id = ?', [$ch]);
    Db::run('DELETE FROM ai_generation_runs WHERE chapter_id = ?', [$ch]);
    Db::run('DELETE FROM questions WHERE chapter_id = ?', [$ch]);
    Db::run('DELETE FROM passages WHERE chapter_id = ?', [$ch]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$ch]);
    Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
    Db::run("DELETE FROM login_attempts WHERE username = 'zz_studio'");
    Db::run('DELETE FROM app_settings');
    foreach ($settings as $s) { Db::run('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', [$s['setting_key'], $s['setting_value']]); }
    Db::run('DELETE FROM ai_usage WHERE day = CURDATE()');
    foreach ($usage as $u) { Db::insert('ai_usage', $u); }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
