<?php
// The student test screen in a real browser (headless Edge), driven through
// its own buttons. A guest starts a mock, the page is saved with fetch and
// the hand-in form stubbed, and a probe clicks through it.
//     php tools/test_quiz_ui.php [modern|exam_center|exam_center_open] [fingerprint-file] [paper-file] [--3x3] [--timed]
// The fingerprint file gets every question's rendered HTML, so a refactor
// can be shown to change nothing on screen (diff two runs).
require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';
// Not a test of the free limits: guests and users may take any test here.
access_open();
const BASE = 'http://localhost/pn-mcq/';
const EDGE = 'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe';

$ui = $argv[1] ?? 'modern';
$printTo = $argv[2] ?? null;

final class Browser
{
    private string $jar;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }
    public function get(string $p): string { return $this->go($p, null); }
    public function post(string $p, array $f): string { return $this->go($p, $f); }
    private function go(string $p, ?array $f): string
    {
        if ($f !== null) { $f = captcha_add($this->jar, $p, $f); }
        $c = curl_init(BASE . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => true]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $raw = (string)curl_exec($c);
        curl_close($c);
        return $raw;
    }
    public static function csrf(string $h): string { preg_match('/name="_csrf" value="([^"]+)"/', $h, $m); return $m[1] ?? ''; }
}

// The guest here starts from the plain form, with no email code; the
// setting is put back however the run ends.
$guestVerifyBefore = get_setting('guest_verify');
set_setting('guest_verify', 'off');
register_shutdown_function(static function () use ($guestVerifyBefore): void {
    set_setting('guest_verify', $guestVerifyBefore ?? 'off');
});

// Letters only: a name may not hold digits (Validate::name()).
$name = 'zz quiz ui ' . substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 6);
$b = new Browser();
$h = $b->get('student/info.php');
$b->post('student/info.php', ['_csrf' => Browser::csrf($h), 'name' => $name, 'phone' => '9000000' . random_int(100, 999), 'email' => '']);
$cat = (string)Db::value('SELECT category FROM chapters WHERE is_visible = 1 ORDER BY id LIMIT 1');
$patternId = (int)Db::value("SELECT id FROM exam_patterns WHERE code = 'jee_adv_p2_phy'");
// A paper tied to an exam opens under that exam only (migration 007).
$cat = (string)(Db::value('SELECT category FROM exam_patterns WHERE id = ?', [$patternId]) ?: $cat);

// --3x3: a JEE Advanced style paper, three subjects of three sections
// (MCQ +3/-1, MSQ with partial marking, numerical +4/0), built for this
// run with nine numerical questions of its own, and removed afterwards.
$fixture = null;
if (in_array('--3x3', $argv, true)) {
    $argv = array_values(array_diff($argv, ['--3x3']));
    $ui = $argv[1] ?? 'modern';
    $printTo = $argv[2] ?? null;
    $ch = Db::insert('chapters', ['name' => 'ZZ 3x3 numericals', 'category' => $cat, 'is_visible' => 1]);
    for ($i = 1; $i <= 9; $i++) {
        Question::save(['question_type' => 'numerical', 'question' => "ZZ numerical $i: a mass of $i kg moves at 2 m/s. Its momentum in kg m/s is",
            'numerical_answer' => (string)(2 * $i), 'numerical_tolerance' => '0', 'solution' => 'p = mv.', 'category' => $cat,
            'chapter_id' => $ch, 'difficulty' => 'easy', 'is_active' => 1]);
    }
    $patternId = Db::insert('exam_patterns', ['name' => 'Mock Paper 2 (3x3)', 'code' => 'zz_3x3_' . bin2hex(random_bytes(2)), 'mode' => 'mock',
        'category' => $cat, 'duration_min' => 180, 'description' => '', 'instructions' => '', 'is_active' => 1]);
    $no = 1;
    foreach (['Math', 'Phy', 'Chem'] as $subject) {
        foreach ([['single', 4, 3, -1, 'none'], ['multiple', 4, 4, -2, 'jee_adv_partial'], ['numerical', 3, 4, 0, 'none']] as $k => [$type, $n, $c, $w, $p]) {
            Db::insert('exam_sections', ['pattern_id' => $patternId, 'section_no' => $k + 1, 'name' => "$subject Sec " . ($k + 1),
                'question_type' => $type, 'question_count' => $n, 'marks_correct' => $c, 'marks_wrong' => $w, 'marks_unattempted' => 0,
                'partial_scheme' => $p, 'sort_order' => $no++]);
        }
    }
    $fixture = ['chapter' => $ch, 'pattern' => $patternId];
    register_shutdown_function(static function () use ($fixture): void {
        Db::run('DELETE FROM quiz_attempts WHERE pattern_id = ?', [$fixture['pattern']]);
        Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$fixture['pattern']]);
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$fixture['pattern']]);
        Db::run('DELETE FROM question_revisions WHERE question_id IN (SELECT id FROM questions WHERE chapter_id = ?)', [$fixture['chapter']]);
        Db::run('DELETE FROM questions WHERE chapter_id = ?', [$fixture['chapter']]);
        Db::run('DELETE FROM chapters WHERE id = ?', [$fixture['chapter']]);
    });
}
// --timed: a paper of three sections on their own clocks (migration 035),
// a minute each, ending a section early allowed; built for this run and
// removed afterwards. Driven by quiz_ui_probe_timed.js on either screen.
$timed = in_array('--timed', $argv, true);
if ($timed) {
    $argv = array_values(array_diff($argv, ['--timed']));
    $ui = $argv[1] ?? 'modern';
    $printTo = $argv[2] ?? null;
    $cat = (string)Db::value("SELECT c.category FROM chapters c JOIN questions q ON q.chapter_id = c.id AND q.question_type = 'single' AND q.is_active = 1 WHERE c.is_visible = 1 GROUP BY c.category ORDER BY COUNT(*) DESC LIMIT 1");
    $patternId = Db::insert('exam_patterns', ['name' => 'ZZ Timed sections', 'code' => 'zz_timed_ui_' . bin2hex(random_bytes(2)), 'mode' => 'mock',
        'category' => $cat, 'duration_min' => 3, 'description' => '', 'instructions' => '', 'is_active' => 1, 'section_early_next' => 1]);
    foreach (['ZZ Part A', 'ZZ Part B', 'ZZ Part C'] as $k => $secName) {
        Db::insert('exam_sections', ['pattern_id' => $patternId, 'section_no' => $k + 1, 'name' => $secName, 'question_type' => 'single',
            'question_count' => 2, 'time_limit_min' => 1, 'marks_correct' => 4, 'marks_wrong' => -1, 'marks_unattempted' => 0, 'sort_order' => $k + 1]);
    }
    register_shutdown_function(static function () use ($patternId): void {
        Db::run('DELETE FROM quiz_attempts WHERE pattern_id = ?', [$patternId]);
        Db::run('DELETE FROM exam_sections WHERE pattern_id = ?', [$patternId]);
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$patternId]);
    });
}
$h = $b->get('student/instructions.php?mode=mock&pattern_id=' . $patternId . '&category=' . urlencode($cat));
$post = ['_csrf' => Browser::csrf($h), 'mode' => 'mock', 'pattern_id' => $patternId, 'category' => $cat];
// exam_center_open: the Exam Center screen with strict save off and the
// keypad as the only way to type a number.
$settingsBefore = ['exam_ui_strict_save' => get_setting('exam_ui_strict_save'), 'exam_ui_keypad_only' => get_setting('exam_ui_keypad_only')];
if ($ui === 'exam_center_open') {
    set_setting('exam_ui_strict_save', '0');
    set_setting('exam_ui_keypad_only', '1');
}
if ($ui !== 'modern') {
    $post += ['ui_mode' => 'exam_center', 'ec_ready' => '1'];
}
try {
    $html = $b->post('student/start.php', $post);
} finally {
    foreach ($settingsBefore as $k => $v) { set_setting($k, (string)$v); }
}
$attemptId = (int)Db::value('SELECT id FROM quiz_attempts WHERE student_name = ? ORDER BY id DESC LIMIT 1', [$name]);
if (!$attemptId || !str_contains($html, 'QUIZ_DATA')) {
    exit("Could not open the test screen.\n" . substr(strip_tags($html), 0, 400) . "\n");
}
// Rule 1: nothing of the key on the page while the paper is open.
$leaks = array_filter(['correct_options', 'numerical_answer', 'numerical_tolerance', '"solution', 'solution_image'], static fn($k) => str_contains($html, $k));
$keyCheck = $leaks ? 'FAIL the page carries ' . implode(', ', $leaks) : 'PASS no answer key on the page';
$screenCheck = ($ui === 'modern') === str_contains($html, 'ui_modern.js') ? 'PASS the ' . $ui . ' screen was served' : 'FAIL wrong screen served for ' . $ui;

// The same paper on both sides of a refactor: the first run keeps the
// page's QUIZ_DATA in this file, later runs put it back.
$paperFile = $argv[3] ?? null;
if ($paperFile) {
    $from = strpos($html, 'const QUIZ_DATA');
    $to = strpos($html, '</script>', $from);
    if (is_file($paperFile)) {
        $html = substr($html, 0, $from) . file_get_contents($paperFile) . substr($html, $to);
    } else {
        file_put_contents($paperFile, substr($html, $from, $to - $from));
    }
}

$html = str_replace(['href="/pn-mcq/', 'src="/pn-mcq/'], ['href="http://localhost/pn-mcq/', 'src="http://localhost/pn-mcq/'], $html);
$mock = <<<'JS'
<script>
window.__log = [];
window.__net = 'ok';
window.__serverLeft = 600;
window.__fetch = window.fetch;
window.fetch = function (url, opts) {
    if (/next_section/.test(url)) {
        window.__log.push({url: url, items: [], sectionId: opts.body.get('section_id'), net: window.__net});
        return Promise.resolve({json: function () { return Promise.resolve({success: true, moved: true, section: {id: window.__nextId, left: 60}, seconds_left: window.__serverLeft}); }});
    }
    var items = JSON.parse(opts.body.get('items'));
    window.__log.push({url: url, items: items, net: window.__net});
    if (window.__net === 'down') return Promise.reject(new TypeError('Failed to fetch'));
    return Promise.resolve({json: function () { return Promise.resolve({success: true, saved: items.map(function (i) { return i.q; }), seconds_left: window.__serverLeft}); }});
};
window.__submitted = null;
HTMLFormElement.prototype.submit = function () { window.__submitted = this.querySelector('#submit-items').value; };
try { localStorage.clear(); } catch (e) {}
</script>
JS;
$html = preg_replace('/<script>\s*const QUIZ_DATA/', $mock . "\n<script>\nconst QUIZ_DATA", $html, 1);
$probe = file_get_contents(__DIR__ . '/fixtures/quiz_ui_probe_' . ($timed ? 'timed' : $ui) . '.js');
$html = str_replace('</body>', "<script>\n$probe\n</script>\n</body>", $html);
@mkdir(__DIR__ . '/scratch');
$file = __DIR__ . '/scratch/quiz_ui_harness.html';
file_put_contents($file, $html);

$profile = sys_get_temp_dir() . '\pn_edge_quiz_ui';
$cmd = [EDGE, '--headless=new', '--disable-gpu', '--no-first-run', '--user-data-dir=' . $profile,
    '--window-size=1440,1000', '--virtual-time-budget=60000', '--dump-dom', 'file:///' . str_replace('\\', '/', $file)];
$p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$dom = stream_get_contents($pipes[1]);
stream_get_contents($pipes[2]);
proc_close($p);

Db::run('DELETE FROM result_links WHERE attempt_id = ?', [$attemptId]);
Db::run('DELETE FROM quiz_attempts WHERE id = ?', [$attemptId]);

if (!preg_match('/<pre id="probe-out">(.*?)<\/pre>/s', $dom, $m)) {
    exit("The probe did not finish.\n");
}
$out = $keyCheck . "\n" . $screenCheck . "\n" . html_entity_decode($m[1], ENT_QUOTES);
if (preg_match('/<pre id="probe-print">(.*?)<\/pre>/s', $dom, $pm) && $printTo) {
    file_put_contents($printTo, html_entity_decode($pm[1], ENT_QUOTES));
}
echo $out, "\n";
$fails = preg_match_all('/^(FAIL|ERROR)/m', $out);
$passes = preg_match_all('/^PASS/m', $out);
echo "\n$passes passed, $fails failed\n";
exit($fails ? 1 : 0);
