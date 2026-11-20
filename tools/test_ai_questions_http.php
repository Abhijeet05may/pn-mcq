<?php
// The AI questions page (qbank/ai_questions.php) and the Preview and
// "Came from" filter it shares with the Questions page, through HTTP.
// Makes a throwaway editor, chapter and questions, and removes them.
//     php tools/test_ai_questions_http.php
require __DIR__ . '/../config/config.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
final class Browser
{
    private string $jar;
    public int $status = 0;
    public string $location = '';
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HEADER => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $raw = (string)curl_exec($c);
        $this->status = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
        curl_close($c);
        preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
        $this->location = trim($m[1] ?? '');
        return substr($raw, $hs);
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }

$settings = Db::all('SELECT setting_key, setting_value FROM app_settings');
$cat = (string)Db::value('SELECT category FROM chapters ORDER BY id LIMIT 1');
$ch = Db::insert('chapters', ['name' => 'ZZ AI list', 'category' => $cat, 'is_visible' => 0]);
$pw = 'List#' . bin2hex(random_bytes(3));
$uid = Db::insert('admin_users', ['username' => 'zz_ailist', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ', 'role' => 'editor']);
try {
    set_setting('aigen_enabled', '1');
    $base = ['category' => $cat, 'chapter_id' => $ch, 'difficulty' => 'easy', 'is_active' => 1];
    $aiSingle = Question::save($base + ['question_type' => 'single', 'question' => 'ZZAI single: find $v = u + at$ when u = 2.', 'option1' => '2 m/s', 'option2' => '4 m/s',
        'option3' => '6 m/s', 'option4' => '8 m/s', 'correct_options' => '3', 'solution' => 'Use $v = u + at$.', 'source' => 'ai']);
    $aiNum = Question::save($base + ['question_type' => 'numerical', 'question' => 'ZZAI numerical: find the speed.', 'numerical_answer' => '12.5', 'numerical_tolerance' => '0.1',
        'solution' => 'It is 12.5.', 'source' => 'ai']);
    $typed = Question::save($base + ['question_type' => 'single', 'question' => 'ZZTYPED question here.', 'option1' => 'a', 'option2' => 'b', 'option3' => 'c',
        'option4' => 'd', 'correct_options' => '1', 'solution' => 's', 'source' => 'manual']);

    $b = new Browser();
    $h = $b->get('login.php');
    $b->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_ailist', 'password' => $pw]);

    $html = $b->get('qbank/ai_questions.php?chapter_id=' . $ch);
    check('AI questions page opens with its own title and help', $b->status === 200 && str_contains($html, 'AI questions') && str_contains($html, 'Every question the AI wrote') && clean($html));
    check('only the AI questions are listed', str_contains($html, 'ZZAI single') && str_contains($html, 'ZZAI numerical') && !str_contains($html, 'ZZTYPED'));
    check('sidebar marks the page', preg_match('#ai_questions\.php"\s+aria-current="page"#', $html) === 1);
    check('preview shows options with the key and the solution', str_contains($html, 'class="q-preview-tpl"') && str_contains($html, 'id="q-preview-dialog"') && str_contains($html, 'tag tag-ok">Key') && str_contains($html, 'Use $v = u + at$.'));
    check('preview of a numerical shows its answer and tolerance', str_contains($html, '12.5 ± 0.1'));
    check('filters and the add button point at this page', str_contains($html, 'action="ai_questions.php"') && str_contains($html, 'Write more with AI') && !str_contains($html, 'name="source"'));

    $html = $b->get('qbank/questions.php?chapter_id=' . $ch);
    check('Questions page lists all three with the AI mark and the source filter', str_contains($html, 'ZZTYPED') && str_contains($html, 'ZZAI single') && str_contains($html, '>AI</span>') && str_contains($html, 'name="source"') && clean($html));
    $html = $b->get('qbank/questions.php?source=manual&chapter_id=' . $ch);
    check('"Came from: Typed in" narrows the list', str_contains($html, 'ZZTYPED') && !str_contains($html, 'ZZAI single'));

    $html = $b->get('qbank/ai_questions.php?chapter_id=' . $ch);
    $csrf = Browser::csrf($html);
    $b->post('qbank/questions_bulk.php', ['_csrf' => $csrf, 'action' => 'hide', 'ids' => [$aiSingle], 'list' => 'ai', 'return' => 'chapter_id=' . $ch]);
    check('bulk hide from the AI page returns to it', $b->status === 302 && str_contains($b->location, 'ai_questions.php?chapter_id=' . $ch) && (int)Question::find($aiSingle)['is_active'] === 0, $b->location);
    $b->post('qbank/questions_bulk.php', ['_csrf' => $csrf, 'action' => 'hide', 'ids' => [$typed], 'return' => '']);
    // At the role's own address since 1.14.0 (lib/RoleUrl.php): editor/questions.php for an editor.
    check('bulk from the Questions page still returns there', preg_match('#/(qbank|editor|admin/qbank|superadmin/qbank)/questions\.php#', $b->location) === 1, $b->location);

    $html = $b->get('qbank/question_edit.php?id=' . $aiNum);
    check('editing an AI question cancels back to the AI page', $b->status === 200 && str_contains($html, 'href="ai_questions.php?chapter_id=' . $ch . '"') && clean($html));

    $b->post('qbank/question_delete.php', ['_csrf' => $csrf, 'id' => $aiNum, 'list' => 'ai']);
    check('delete from the AI page goes to the recycle bin and back to the page', str_contains($b->location, 'ai_questions.php') && Question::find($aiNum) === null
        && (int)Db::value('SELECT COUNT(*) FROM questions_trash WHERE id = ?', [$aiNum]) === 1, $b->location);
    $b->get('qbank/question_delete.php?id=' . $aiSingle . '&list=ai');
    check('delete by GET does nothing', Question::find($aiSingle) !== null);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Db::run('DELETE FROM app_settings');
    foreach ($settings as $s) { Db::run('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', [$s['setting_key'], $s['setting_value']]); }
    Db::run('DELETE FROM questions_trash WHERE chapter_id = ?', [$ch]);
    Db::run('DELETE FROM question_revisions WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?)', [$ch]);
    Db::run('DELETE FROM questions WHERE chapter_id = ?', [$ch]);
    Db::run('DELETE FROM chapters WHERE id = ?', [$ch]);
    Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
    Db::run("DELETE FROM login_attempts WHERE username = 'zz_ailist'");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
