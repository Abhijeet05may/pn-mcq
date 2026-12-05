<?php
// The choice of test screen (Modern / Exam Center): who decides, where it is
// stored, and the staff and student pages that set it.
//     php tools/test_exam_ui_http.php
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
// Not a test of the free limits: guests and users may take any test here.
access_open();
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
        if ($f !== null) { $f = captcha_add($this->jar, $p, $f); }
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
/** Every field of the page's largest POST form, as the browser would send it. */
function form_fields(string $html): array
{
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $best = [];
    foreach ($doc->getElementsByTagName('form') as $form) {
        if (strtolower($form->getAttribute('method')) !== 'post') continue;
        $out = [];
        $xp = new DOMXPath($doc);
        foreach ($xp->query('.//input|.//select|.//textarea', $form) as $el) {
            $name = $el->getAttribute('name');
            if ($name === '' || $xp->query('ancestor::template', $el)->length) continue;
            $type = strtolower($el->getAttribute('type'));
            if ($el->nodeName === 'select') {
                $val = null;
                foreach ($xp->query('.//option', $el) as $o) { if ($val === null || $o->hasAttribute('selected')) { $val = $o->getAttribute('value'); if ($o->hasAttribute('selected')) break; } }
                $v = (string)$val;
            } elseif ($el->nodeName === 'textarea') {
                $v = $el->textContent;
            } elseif (in_array($type, ['checkbox', 'radio'], true)) {
                if (!$el->hasAttribute('checked')) continue;
                $v = $el->getAttribute('value') ?: 'on';
            } else {
                $v = $el->getAttribute('value');
            }
            $out[] = [$name, $v];
        }
        if (count($out) > count($best)) $best = $out;
    }
    return $best;
}
function build_query(array $pairs): array
{
    // Keeps repeated names (s_name[] ...) the way a browser sends them.
    $q = [];
    foreach ($pairs as [$n, $v]) {
        if (str_ends_with($n, '[]')) { $q[substr($n, 0, -2)][] = $v; } else { $q[$n] = $v; }
    }
    return $q;
}

$settingsBefore = [];
foreach (Db::all("SELECT setting_key, setting_value FROM app_settings WHERE setting_key LIKE 'exam_ui%' OR setting_key = 'guest_verify'") as $r) {
    $settingsBefore[$r['setting_key']] = $r['setting_value'];
}
// Guests here start tests from the plain form, with no email code.
$settingsBefore += ['guest_verify' => 'off'];
set_setting('guest_verify', 'off');
$pw = 'Ui#' . bin2hex(random_bytes(3));
$uid = Db::insert('admin_users', ['username' => 'zz_ui_admin', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => 'ZZ UI', 'role' => 'admin']);
$sid = Student::save(0, ['roll_no' => 'ZZUI1', 'name' => 'ZZ Ui Student', 'phone' => '9111111111', 'is_active' => 1], 'secret1');
consent_ok($sid);
$pid = Db::insert('exam_patterns', ['name' => 'ZZ UI pattern', 'code' => 'zz_ui_' . bin2hex(random_bytes(2)), 'mode' => 'practice', 'duration_min' => 30, 'description' => '', 'instructions' => '', 'is_active' => 0]);
Db::insert('exam_sections', ['pattern_id' => $pid, 'section_no' => 1, 'name' => 'ZZ sec', 'question_type' => 'single', 'question_count' => 2, 'marks_correct' => 4, 'marks_wrong' => -1, 'marks_unattempted' => 0, 'partial_scheme' => 'none', 'sort_order' => 1]);
try {
    // --- who decides -------------------------------------------------
    set_setting('exam_ui_default', 'modern');
    $p = ['ui_allowed' => 'both', 'ui_default' => 'modern'];
    check('nothing chosen: the pattern default', ExamUi::choose($p, null, null) === 'modern');
    check('the student\'s pick wins', ExamUi::choose($p, 'exam_center', null) === 'exam_center');
    check('an unknown pick is ignored', ExamUi::choose($p, 'nta', null) === 'modern');
    check('pattern default exam_center', ExamUi::choose(['ui_allowed' => 'both', 'ui_default' => 'exam_center'], null, null) === 'exam_center');
    check('only one screen allowed: the pick cannot override it', ExamUi::choose(['ui_allowed' => 'modern', 'ui_default' => 'exam_center'], 'exam_center', null) === 'modern');
    check('Exam Center only', ExamUi::choose(['ui_allowed' => 'exam_center', 'ui_default' => 'modern'], 'modern', null) === 'exam_center');
    ExamUi::setPreferred($sid, 'exam_center');
    check('a saved preference beats the pattern default', ExamUi::choose($p, null, $sid) === 'exam_center');
    check('the pick beats the saved preference', ExamUi::choose($p, 'modern', $sid) === 'modern');
    ExamUi::setPreferred($sid, 'bogus');
    check('a bad preference is not stored', ExamUi::preferred($sid) === 'exam_center');
    Db::update('students', ['preferred_ui' => null], 'id = ?', [$sid]);
    check('a pattern row from before 013 counts as both, Modern', ExamUi::choose([], null, null) === 'modern');

    // --- the attempt is stamped -------------------------------------
    $cat = (string)Db::value('SELECT category FROM chapters WHERE is_visible = 1 ORDER BY id LIMIT 1');
    $chap = (int)Db::value("SELECT c.id FROM chapters c JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1 AND q.question_type = 'single' WHERE c.is_visible = 1 GROUP BY c.id HAVING COUNT(*) > 5 LIMIT 1");
    $student = ['name' => 'zz ui stamp', 'phone' => '9222222222', 'email' => ''];
    $a1 = Attempt::start($student, 'practice', $pid, $chap, $cat, 'mixed', null, 'exam_center');
    $a2 = Attempt::start($student, 'practice', $pid, $chap, $cat, 'mixed', null, null);
    Db::update('exam_patterns', ['ui_allowed' => 'modern'], 'id = ?', [$pid]);
    $a3 = Attempt::start($student, 'practice', $pid, $chap, $cat, 'mixed', null, 'exam_center');
    Db::update('exam_patterns', ['ui_allowed' => 'both'], 'id = ?', [$pid]);
    $a4 = Attempt::start($student + ['id' => $sid], 'practice', $pid, $chap, $cat, 'mixed', null, null);
    $modes = Db::all('SELECT id, ui_mode FROM quiz_attempts WHERE id IN (?,?,?,?) ORDER BY id', [$a1, $a2, $a3, $a4]);
    check('attempt keeps the picked screen', $modes[0]['ui_mode'] === 'exam_center');
    check('attempt with no pick: default Modern', $modes[1]['ui_mode'] === 'modern');
    check('attempt on a Modern-only pattern stays Modern', $modes[2]['ui_mode'] === 'modern');
    Db::run('DELETE FROM quiz_attempts WHERE id IN (?,?,?,?)', [$a1, $a2, $a3, $a4]);

    // --- admin settings ---------------------------------------------
    $b = new Browser();
    $h = $b->get('login.php');
    $b->post('login.php', ['_csrf' => Browser::csrf($h), 'username' => 'zz_ui_admin', 'password' => $pw]);
    $h = $b->get('admin/settings.php');
    check('settings page shows the test-screen settings', str_contains($h, 'name="exam_ui_default"') && str_contains($h, 'name="exam_ui_strict_save"')
        && str_contains($h, 'name="exam_ui_keypad_only"') && str_contains($h, 'name="exam_ui_show_confidence"') && clean($h));
    $b->post('admin/settings.php', ['_csrf' => Browser::csrf($h), 'exam_ui_default' => 'exam_center', 'exam_ui_strict_save' => '0', 'exam_ui_keypad_only' => '1', 'exam_ui_show_confidence' => '7']);
    settings_cache(true);
    check('settings saved', get_setting('exam_ui_default') === 'exam_center' && get_setting('exam_ui_strict_save') === '0' && get_setting('exam_ui_keypad_only') === '1');
    check('a value not on the list is not stored', get_setting('exam_ui_show_confidence') === ($settingsBefore['exam_ui_show_confidence'] ?? '0'));
    check('strict save off is read as off', ExamUi::strictSave() === false && ExamUi::keypadOnly() === true);
    $h = $b->get('admin/settings.php');
    check('the page shows what was saved', (bool)preg_match('/value="exam_center" (selected|checked)/', $h));

    // --- pattern editor ---------------------------------------------
    $h = $b->get('admin/pattern_edit.php?id=' . $pid);
    check('pattern editor has both screen fields', str_contains($h, 'name="ui_allowed"') && str_contains($h, 'name="ui_default"') && clean($h));
    $fields = build_query(form_fields($h));
    $fields['ui_allowed'] = 'exam_center';
    $fields['ui_default'] = 'exam_center';
    $r = $b->post('admin/pattern_edit.php?id=' . $pid, $fields);
    $row = Db::one('SELECT ui_allowed, ui_default FROM exam_patterns WHERE id = ?', [$pid]);
    preg_match_all('/notice-error">([^<]+)/', $r, $em);
    check('pattern editor saves both', $b->status === 302 && $row['ui_allowed'] === 'exam_center' && $row['ui_default'] === 'exam_center',
        json_encode($row) . ' ' . $b->status . ' ' . implode(' | ', $em[1]) . ' fields: ' . implode(',', array_keys($fields)));
    $fields['ui_allowed'] = 'tcs';
    $b->post('admin/pattern_edit.php?id=' . $pid, $fields);
    check('an unknown value saves as both', Db::value('SELECT ui_allowed FROM exam_patterns WHERE id = ?', [$pid]) === 'both');
    check('the section survived the saves', (int)Db::value('SELECT COUNT(*) FROM exam_sections WHERE pattern_id = ?', [$pid]) === 1);

    // --- student profile --------------------------------------------
    $s = new Browser();
    $h = $s->get('student/login.php');
    $s->post('student/login.php', ['_csrf' => Browser::csrf($h), 'roll_no' => 'ZZUI1', 'password' => 'secret1']);
    $h = $s->get('student/profile.php');
    check('profile offers the default test screen', str_contains($h, 'name="preferred_ui"') && clean($h));
    check('with no preference the global default is shown', (bool)preg_match('/name="preferred_ui" value="exam_center" checked/', $h));
    $s->post('student/profile.php', ['_csrf' => Browser::csrf($h), 'action' => 'ui', 'preferred_ui' => 'modern']);
    check('profile saves the preference', ExamUi::preferred($sid) === 'modern');
    $s->post('student/profile.php', ['_csrf' => 'nope', 'action' => 'ui', 'preferred_ui' => 'exam_center']);
    check('no CSRF token, nothing saved', ExamUi::preferred($sid) === 'modern');

    // --- choosing on the instructions page --------------------------
    set_setting('exam_ui_strict_save', '1');
    set_setting('exam_ui_default', 'modern');
    Db::update('exam_patterns', ['mode' => 'mock', 'is_active' => 1, 'category' => $cat, 'ui_allowed' => 'both', 'ui_default' => 'modern',
        'instructions' => 'ZZ read every question twice.'], 'id = ?', [$pid]);
    $instr = 'student/instructions.php?mode=mock&pattern_id=' . $pid . '&category=' . urlencode($cat);
    $g = new Browser();
    $h = $g->get('student/info.php');
    $g->post('student/info.php', ['_csrf' => Browser::csrf($h), 'name' => 'zz ui guest', 'phone' => '9333333333', 'email' => '']);
    $h = $g->get($instr);
    check('both allowed: two cards, Modern preselected', str_contains($h, 'name="ui_mode" value="modern" checked') && str_contains($h, 'name="ui_mode" value="exam_center" >') && clean($h));
    check('remember-my-choice box offered', str_contains($h, 'name="remember_ui"'));
    $post = ['_csrf' => Browser::csrf($h), 'mode' => 'mock', 'pattern_id' => $pid, 'category' => $cat];
    $g->post('student/start.php', $post + ['ui_mode' => 'exam_center']);
    check('picking Exam Center goes to its own instructions first', $g->status === 302 && str_contains($g->location, 'ui=exam_center') && str_contains($g->location, 'pattern_id=' . $pid), $g->location);
    check('no paper started yet', !Db::value("SELECT 1 FROM quiz_attempts WHERE student_name = 'zz ui guest'"));
    $h = $g->get($instr . '&ui=exam_center');
    check('Exam Center instructions: both pages, declaration, ready button', str_contains($h, 'id="ec-page-1"') && str_contains($h, 'id="ec-page-2"')
        && str_contains($h, 'id="ec-agree"') && str_contains($h, 'I am ready to begin') && clean($h));
    check('real values: duration and the test\'s own instructions', str_contains($h, 'Total duration of this test is 30 minutes') && str_contains($h, 'ZZ read every question twice.'));
    check('strict save is explained', str_contains($h, 'only the answers you have <b>saved</b> are counted'));
    // The exam type is the institute's own data ("IIT-JEE Mains") and rides in a hidden field.
    $shown = preg_replace(['/<input type="hidden"[^>]*>/', '/href="[^"]*"/'], '', $h);
    check('our name, none of theirs', str_contains($shown, e(brand_name())) && !preg_match('/\bNTA\b|\bIIT\b|Joint Entrance|\bTCS\b|JEE/i', $shown),
        preg_match('/.{40}(\bNTA\b|\bIIT\b|Joint Entrance|\bTCS\b|JEE).{40}/i', $shown, $mm) ? $mm[0] : '');
    check('the ready form posts the Exam Center screen', str_contains($h, 'name="ui_mode" value="exam_center"') && str_contains($h, 'name="ec_ready" value="1"'));
    $g->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'mock', 'pattern_id' => $pid, 'category' => $cat, 'ui_mode' => 'exam_center', 'ec_ready' => '1']);
    $att = Db::one("SELECT id, ui_mode FROM quiz_attempts WHERE student_name = 'zz ui guest' ORDER BY id DESC LIMIT 1");
    check('ready: the paper starts on Exam Center', $g->status === 302 && str_ends_with($g->location, 'quiz.php') && ($att['ui_mode'] ?? '') === 'exam_center', json_encode($att));
    $q = $g->get('student/quiz.php');
    check('the test screen is Exam Center, with no key on it', str_contains($q, 'ui_exam_center.js') && !str_contains($q, 'ui_modern.js')
        && !preg_match('/correct_options|numerical_answer|solution_image/', $q) && clean($q));
    check('reopening resumes the same screen', str_contains($g->get('student/quiz.php'), 'ui_exam_center.js'));
    $g->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'mock', 'pattern_id' => $pid, 'category' => $cat, 'ui_mode' => 'modern']);
    check('a second start while one runs still asks first', $g->status === 200 && str_contains($g->get('student/quiz.php'), 'ui_exam_center.js'));

    // The same answers score the same on either screen: one paper, copied
    // into a Modern and an Exam Center attempt, saved and marked the same way.
    $qs = Db::all('SELECT question_id, section_id, q_order FROM attempt_questions WHERE attempt_id = ? ORDER BY q_order', [(int)$att['id']]);
    $pair = [];
    foreach (['modern', 'exam_center'] as $mode) {
        $id = Db::insert('quiz_attempts', ['student_name' => 'zz ui score', 'mode' => 'mock', 'pattern_id' => $pid, 'category' => $cat,
            'total_questions' => count($qs), 'deadline_at' => date('Y-m-d H:i:s', time() + 600), 'status' => 'in_progress', 'ui_mode' => $mode]);
        foreach ($qs as $row) { Db::insert('attempt_questions', ['attempt_id' => $id] + $row); }
        $pair[$mode] = $id;
    }
    $items = [];
    foreach ($qs as $i => $row) {
        $items[] = ['q' => (int)$row['question_id'], 'a' => (string)(($i % 4) + 1), 'm' => $i % 3 === 0 ? 1 : 0, 'v' => 1, 's' => $i + 1, 't' => 5, 'c' => ''];
    }
    $scores = [];
    foreach ($pair as $mode => $id) {
        foreach ($items as $it) { Attempt::saveAnswer($id, $it['q'], $it['a'], (bool)$it['m'], true, $it['s'], $it['t'], null); }
        Attempt::submit($id);
        $scores[$mode] = Db::one('SELECT score, correct_count, partial_count, wrong_count, attempted_count FROM quiz_attempts WHERE id = ?', [$id]);
    }
    check('identical answers, identical marks on both screens', $scores['modern'] == $scores['exam_center'] && (int)$scores['modern']['attempted_count'] > 0
        && (int)$scores['modern']['correct_count'] + (int)$scores['modern']['wrong_count'] > 0, json_encode($scores));

    // Where staff see which screen was used.
    $h = $b->get('admin/attempt_view.php?id=' . $pair['exam_center']);
    check('attempt view names the screen', str_contains($h, 'Test screen: Exam Center') && clean($h));
    check('attempt view, Modern', str_contains($b->get('admin/attempt_view.php?id=' . $pair['modern']), 'Test screen: Modern'));
    $h = $b->get('admin/attempts.php?q=' . urlencode('zz ui score') . '&ui=exam_center');
    check('attempts list filters by screen', str_contains($h, 'attempt_view.php?id=' . $pair['exam_center']) && !str_contains($h, 'attempt_view.php?id=' . $pair['modern']) && clean($h));
    $h = $b->get('admin/reports.php?ui=modern');
    check('reports offer the screen filter', str_contains($h, 'name="ui"') && str_contains($h, 'value="modern" selected') && clean($h));
    $csv = $b->get('admin/reports.php?ui=exam_center&export=attempts');
    check('CSV: Test screen column, filtered', str_contains($csv, 'Test screen') && str_contains($csv, 'zz ui score') && str_contains($csv, 'Exam Center')
        && !preg_match('/zz ui score[^\n]*Modern/', $csv));
    Db::run("DELETE FROM quiz_attempts WHERE student_name = 'zz ui score'");

    // The student's own result page.
    $q = $g->get('student/quiz.php');
    $g->post('student/submit.php', ['_csrf' => Browser::csrf($q), 'items' => '[]', 'tab_switches' => 0]);
    $h = $g->get('student/result.php');
    check('result page names the screen', str_contains($h, 'Test screen: Exam Center') && clean($h));
    Db::run("DELETE FROM quiz_attempts WHERE student_name = 'zz ui guest'");

    $h = $g->get($instr);
    $g->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'mock', 'pattern_id' => $pid, 'category' => $cat, 'ui_mode' => 'modern']);
    check('picking Modern starts at once, on Modern', ($g->status === 302) && Db::value("SELECT ui_mode FROM quiz_attempts WHERE student_name = 'zz ui guest'") === 'modern');
    Db::run("DELETE FROM quiz_attempts WHERE student_name = 'zz ui guest'");

    Db::update('exam_patterns', ['ui_allowed' => 'modern'], 'id = ?', [$pid]);
    $h = $g->get($instr);
    check('Modern only: no cards, the screen is named', !str_contains($h, 'type="radio" name="ui_mode"') &&str_contains($h, 'opens in the Modern screen'),
        preg_match('/s-note[^>]*>([^<]{0,160})/', $h, $mm) ? $mm[1] : substr(strip_tags($h), 0, 200));
    $h = $g->get($instr . '&ui=exam_center');
    check('Modern only: asking for Exam Center gets the Modern page', !str_contains($h, 'ec-page-1') && str_contains($h, 'start-form'));
    $g->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'mock', 'pattern_id' => $pid, 'category' => $cat, 'ui_mode' => 'exam_center']);
    check('Modern only: a posted Exam Center still starts Modern', $g->status === 302 && Db::value("SELECT ui_mode FROM quiz_attempts WHERE student_name = 'zz ui guest'") === 'modern');
    Db::run("DELETE FROM quiz_attempts WHERE student_name = 'zz ui guest'");

    Db::update('exam_patterns', ['ui_allowed' => 'exam_center'], 'id = ?', [$pid]);
    $h = $g->get($instr);
    check('Exam Center only: straight to its instructions', str_contains($h, 'id="ec-page-1"'));

    // A signed-in student's "Remember my choice".
    Db::update('exam_patterns', ['ui_allowed' => 'both'], 'id = ?', [$pid]);
    $h = $s->get($instr);
    check('signed in: their saved Modern is preselected', str_contains($h, 'name="ui_mode" value="modern" checked'));
    $s->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'mock', 'pattern_id' => $pid, 'category' => $cat, 'ui_mode' => 'exam_center', 'remember_ui' => '1']);
    check('remember: the account now prefers Exam Center', ExamUi::preferred($sid) === 'exam_center');
    $h = $s->get($instr);
    check('and it is preselected next time', str_contains($h, 'name="ui_mode" value="exam_center" checked'));
    check('cards say Modern is for both, Exam Center for a computer', str_contains($h, 'For phone and computer') && str_contains($h, 'Computer only.'));
    check('?ui=modern preselects Modern despite the preference', str_contains($s->get($instr . '&ui=modern'), 'name="ui_mode" value="modern" checked'));

    // On a phone: the Exam Center pages and screen carry the way back to Modern.
    $h = $s->get($instr . '&ui=exam_center');
    check('Exam Center pages: phone block with a link to the Modern instructions', str_contains($h, 'ec-phone-block')
        && (bool)preg_match('/href="[^"]*instructions\.php\?[^"]*pattern_id=' . $pid . '[^"]*ui=modern"/', $h));
    $s->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'mock', 'pattern_id' => $pid, 'category' => $cat, 'ui_mode' => 'exam_center', 'ec_ready' => '1']);
    $q = $s->get('student/quiz.php');
    $sa = Db::one("SELECT id, ui_mode FROM quiz_attempts WHERE student_id = ? AND status = 'in_progress' ORDER BY id DESC LIMIT 1", [$sid]);
    check('test screen carries the switch button', ($sa['ui_mode'] ?? '') === 'exam_center' && str_contains($q, 'action="switch_ui.php"'));
    Attempt::saveAnswer((int)$sa['id'], (int)Db::value('SELECT question_id FROM attempt_questions WHERE attempt_id = ? LIMIT 1', [(int)$sa['id']]), '2', false, true, 1, 3, null);
    $s->get('student/switch_ui.php');
    $s->post('student/switch_ui.php', ['_csrf' => 'nope']);
    check('no switch by GET or without a token', Db::value('SELECT ui_mode FROM quiz_attempts WHERE id = ?', [(int)$sa['id']]) === 'exam_center');
    $s->post('student/switch_ui.php', ['_csrf' => Browser::csrf($q)]);
    $q = $s->get('student/quiz.php');
    check('switch: the same paper opens in Modern, answers kept', Db::value('SELECT ui_mode FROM quiz_attempts WHERE id = ?', [(int)$sa['id']]) === 'modern'
        && str_contains($q, 'ui_modern.js') && str_contains($q, 'attemptId: ' . (int)$sa['id']) && str_contains($q, '"answer_value":"2"'));
    Db::run('DELETE FROM quiz_attempts WHERE id = ?', [(int)$sa['id']]);

    Db::update('exam_patterns', ['ui_allowed' => 'exam_center'], 'id = ?', [$pid]);
    $h = $s->get($instr);
    check('Exam Center only: phone block says use a computer, no link', str_contains($h, 'Please open it on a computer') && !preg_match('/ui=modern"/', $h));
    $s->post('student/start.php', ['_csrf' => Browser::csrf($h), 'mode' => 'mock', 'pattern_id' => $pid, 'category' => $cat, 'ui_mode' => 'exam_center', 'ec_ready' => '1']);
    $q = $s->get('student/quiz.php');
    $sa = Db::one("SELECT id FROM quiz_attempts WHERE student_id = ? AND status = 'in_progress' ORDER BY id DESC LIMIT 1", [$sid]);
    $s->post('student/switch_ui.php', ['_csrf' => Browser::csrf($q)]);
    check('Exam Center only: no switch button, a posted switch is refused', !str_contains($q, 'action="switch_ui.php"')
        && Db::value('SELECT ui_mode FROM quiz_attempts WHERE id = ?', [(int)$sa['id']]) === 'exam_center');
    Db::run('DELETE FROM quiz_attempts WHERE id = ?', [(int)$sa['id']]);
    Db::update('exam_patterns', ['ui_allowed' => 'both'], 'id = ?', [$pid]);
    $closed = 'not checked: closed';
} finally {
    foreach ($settingsBefore as $k => $v) { set_setting($k, $v); }
    Db::run("DELETE FROM quiz_attempts WHERE student_name = 'zz ui stamp' OR student_id = ?", [$sid]);
    Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$pid]);
    Db::run('DELETE FROM exam_patterns WHERE id = ?', [$pid]);
    Db::run('DELETE FROM students WHERE id = ?', [$sid]);
    Db::run('DELETE FROM admin_users WHERE id = ?', [$uid]);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
