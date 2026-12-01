<?php
// Every page, as every kind of person, looking for PHP errors (a warning,
// a fatal error, "Something went wrong", a 500) and for a signed-in page
// that throws its person back to a sign-in page.
//
// Makes its own accounts (super admin, admin, editor, teacher, an
// institute student in a batch with a closed paper, a user, the student's
// parent, a teacher user), switches every Control Panel feature on for the
// run, opens every .php page of each person's folders, then follows the
// links found on them (a few of each address, with their ids). GET only.
// Afterwards every setting is put back and everything it made is deleted.
//
//     php tools/test_all_pages_http.php > out.txt   (never pipe into head)

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';

const BASE = 'http://localhost/pn-mcq/';
const PER_ADDRESS = 4;      // variants of one address followed
const PER_PERSON = 900;     // requests per person at most

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
function http(string $jar, string $p, ?array $post = null): array
{
    $c = curl_init(str_starts_with($p, 'http') ? $p : BASE . $p);
    if ($post !== null) {
        $post = captcha_add($jar, $p, $post);
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => 1, CURLOPT_MAXREDIRS => 6, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string)curl_exec($c);
    $r = ['code' => (int)curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => $body, 'url' => (string)curl_getinfo($c, CURLINFO_EFFECTIVE_URL),
        'type' => (string)curl_getinfo($c, CURLINFO_CONTENT_TYPE)];
    curl_close($c);
    return $r;
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function lastCode(string $to): string
{
    $files = glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $to) . '.eml') ?: [];
    sort($files);
    $f = end($files);
    if (!$f) {
        return '';
    }
    $raw = (string)file_get_contents($f);
    if (preg_match('/text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $m)) {
        $raw = base64_decode(preg_replace('/\s+/', '', $m[1]));
    }
    return preg_match('/\b(\d{6})\b/', $raw, $m) ? $m[1] : '';
}
/** What is wrong with a page, or ''. The log viewer prints the log's own lines, errors included. */
function problem(array $r, string $page = ''): string
{
    if (preg_match('#(^|/)logs\.php#', $page)) {
        return $r['code'] >= 500 ? 'HTTP ' . $r['code'] : '';
    }
    if ($r['code'] >= 500) {
        return 'HTTP ' . $r['code'];
    }
    if (!str_contains($r['type'], 'html') && $r['type'] !== '') {
        return '';
    }
    if (preg_match('/<b>(Warning|Notice|Deprecated|Fatal error|Parse error)<\/b>:?\s*(.{0,220})/s', $r['body'], $m)) {
        return $m[1] . ': ' . trim(strip_tags($m[2]));
    }
    if (preg_match('/Uncaught [A-Za-z\\\\]+(Error|Exception)/', $r['body'], $m)) {
        return $m[0];
    }
    if (str_contains($r['body'], 'Something went wrong')) {
        return 'Something went wrong';
    }
    return '';
}

// Links a page offers, within the given address prefixes, as app paths.
function links(string $body, string $from, array $prefixes): array
{
    $basePath = (string)parse_url(BASE, PHP_URL_PATH);
    $fromPath = (string)parse_url($from, PHP_URL_PATH);
    $dir = substr($fromPath, 0, (int)strrpos($fromPath, '/') + 1);
    preg_match_all('/\shref="([^"#]+)/', $body, $m);
    $out = [];
    foreach ($m[1] as $h) {
        $h = html_entity_decode($h, ENT_QUOTES);
        if (preg_match('#^(https?:)?//#', $h)) {
            if (!str_starts_with($h, BASE)) {
                continue;
            }
            $h = (string)parse_url($h, PHP_URL_PATH) . (($q = parse_url($h, PHP_URL_QUERY)) ? '?' . $q : '');
        }
        if (preg_match('#^(mailto|tel|javascript|data):#i', $h)) {
            continue;
        }
        $abs = str_starts_with($h, '/') ? $h : $dir . $h;
        // Resolve ./ and ../
        $parts = [];
        [$pathOnly, $query] = array_pad(explode('?', $abs, 2), 2, null);
        foreach (explode('/', $pathOnly) as $seg) {
            if ($seg === '..') {
                array_pop($parts);
            } elseif ($seg !== '.') {
                $parts[] = $seg;
            }
        }
        $abs = implode('/', $parts);
        if (!str_starts_with($abs, $basePath)) {
            continue;
        }
        $app = substr($abs, strlen($basePath)) . ($query !== null && $query !== '' ? '?' . $query : '');
        if (skip($app)) {
            continue;
        }
        foreach ($prefixes as $p) {
            if (str_starts_with($app, $p)) {
                $out[] = $app;
                break;
            }
        }
    }
    return array_values(array_unique($out));
}
/** Addresses never opened: they act, sign out, call an AI model, or are files. */
function skip(string $app): bool
{
    return (bool)preg_match('#logout|delete|remove|sign_?out|erase|forget|unsubscribe|purge|switch_ui|next_section|devices_choose|google|'
        . '(^|[/_-])ai([_.-]|/|$)|\.(css|js|png|jpe?g|gif|svg|webp|pdf|ico|zip|docx|xlsx|pptx|csv|txt|xml)(\?|$)|^uploads/|^assets/|^tools/|^cron/|^sync/|^hooks/|^pay/#i', $app);
}

// ---- what the run changes, kept to put back -------------------------------------------------
$featureKeys = [];
$own = (new ReflectionClass('Features'))->getConstant('OWN_SETTING');
foreach (array_keys(Features::LIST) as $k) {
    $featureKeys[$k] = $own[$k] ?? 'feature_' . $k;
}
$settingKeys = array_values($featureKeys);
$settingKeys[] = 'student_login';
$settingKeys[] = 'student_signup';
$saved = [];
foreach ($settingKeys as $k) {
    $saved[$k] = Db::value('SELECT setting_value FROM app_settings WHERE setting_key = ?', [$k]);
}
$logFile = APP_LOG;
$logStart = is_file($logFile) ? filesize($logFile) : 0;

$tag = substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 6);
$pw = 'Crawl#' . $tag . '9x';
$made = ['staff' => [], 'students' => [], 'parent' => 0, 'tutor' => 0, 'batch' => 0];
$mails = ["zz.crawl.parent.$tag@example.com", "zz.crawl.tutor.$tag@example.com", "zz.crawl.user.$tag@example.com"];

$cleanup = static function () use (&$made, $mails): void {
    $sids = $made['students'];
    if ($sids) {
        $in = implode(',', array_map('intval', $sids));
        $aids = array_map('intval', array_column(Db::all("SELECT id FROM quiz_attempts WHERE student_id IN ($in)"), 'id'));
        Db::run('SET FOREIGN_KEY_CHECKS = 0');
        try {
            if ($aids) {
                $ain = implode(',', $aids);
                foreach (Db::all("SELECT DISTINCT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'attempt_id'") as $t) {
                    Db::run("DELETE FROM `{$t['t']}` WHERE attempt_id IN ($ain)");
                }
                Db::run("DELETE FROM quiz_attempts WHERE id IN ($ain)");
            }
            foreach (Db::all("SELECT DISTINCT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'student_id'") as $t) {
                Db::run("DELETE FROM `{$t['t']}` WHERE student_id IN ($in)");
            }
            Db::run("DELETE FROM students WHERE id IN ($in)");
        } finally {
            Db::run('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
    if ($made['parent']) {
        Db::run('DELETE FROM parent_students WHERE parent_id = ?', [$made['parent']]);
        Db::run('DELETE FROM parents WHERE id = ?', [$made['parent']]);
    }
    if ($made['tutor']) {
        Db::run('DELETE FROM print_papers WHERE owner_kind = ? AND owner_id = ?', ['tutor', $made['tutor']]);
        Db::run('DELETE FROM tutors WHERE id = ?', [$made['tutor']]);
    }
    if ($made['batch']) {
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$made['batch']]);
        Db::run('DELETE FROM student_batches WHERE batch_id = ?', [$made['batch']]);
        Db::run('DELETE FROM batches WHERE id = ?', [$made['batch']]);
    }
    foreach ($made['staff'] as $id) {
        foreach (['staff_logins' => 'admin_user_id', 'batch_teachers' => 'admin_user_id', 'staff_branches' => 'admin_user_id',
                  'staff_recovery_codes' => 'admin_user_id', 'staff_audit' => 'staff_id', 'staff_data_views' => 'staff_id',
                  'staff_punches' => 'staff_id', 'staff_leaves' => 'staff_id'] as $t => $col) {
            Db::run("DELETE FROM $t WHERE $col = ?", [$id]);
        }
        Db::run('DELETE FROM staff_permissions WHERE audience = ?', ['person:' . $id]);
        Db::run('DELETE FROM print_papers WHERE owner_kind = ? AND owner_id = ?', ['staff', $id]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($mails as $m) {
        Db::run('DELETE FROM otp_codes WHERE target = ?', [$m]);
        Db::run('DELETE FROM consents WHERE email = ?', [$m]);
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$m]);
        foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $m) . '.eml') ?: [] as $f) {
            @unlink($f);
        }
    }
    Db::run("DELETE FROM login_attempts WHERE username LIKE 'zz_crawl_%' OR username LIKE 'ZZCRAWL%'");
};

$jars = [];
try {
    // ---- every feature on, students may sign in -------------------------------------------------
    foreach ($featureKeys as $k => $s) {
        Features::set($k, true);
    }
    set_setting('student_login', 'optional');
    set_setting('student_signup', '1');
    settings_cache(true);
    access_open();

    // ---- accounts ---------------------------------------------------------------------------------
    $staff = [];
    foreach (['super' => 'superadmin', 'admin' => 'admin', 'editor' => 'editor', 'teacher' => 'teacher'] as $who => $role) {
        $id = Db::insert('admin_users', ['username' => "zz_crawl_{$who}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
            'display_name' => 'ZZ Crawl ' . ucfirst($who), 'role' => $role, 'is_active' => 1, 'email' => "zz.crawl.$who.$tag@example.com"]);
        $made['staff'][] = $staff[$who] = $id;
    }
    $chapter = Db::one("SELECT c.id, c.category FROM chapters c JOIN questions q ON q.chapter_id = c.id
                         WHERE q.is_active = 1 AND c.is_visible = 1 AND q.question_type IN ('single','multiple','numerical')
                         GROUP BY c.id HAVING COUNT(*) >= 12 ORDER BY c.id LIMIT 1");
    $cat = (string)($chapter['category'] ?? '');
    $made['batch'] = Batch::save(['name' => 'ZZ Crawl ' . $tag, 'category' => $cat, 'is_active' => 1]);
    $roll = 'ZZCRAWL' . strtoupper($tag);
    $sid = Student::save(0, ['roll_no' => $roll, 'name' => 'Crawl Student', 'email' => '', 'is_active' => 1, 'batch_id' => $made['batch']], $pw);
    $made['students'][] = $sid;
    consent_ok($sid);
    $uid = Student::save(0, ['roll_no' => 'ZZCRAWLU' . strtoupper($tag), 'name' => 'Crawl User', 'email' => $mails[2], 'is_active' => 1], $pw);
    Db::update('students', ['signup_source' => 'self'], 'id = ?', [$uid]);
    $made['students'][] = $uid;
    consent_ok($uid);
    Batch::addTeacher($made['batch'], $staff['teacher'], 0);
    $made['parent'] = Db::insert('parents', ['name' => 'Crawl Parent', 'email' => $mails[0], 'created_by' => $staff['admin']]);
    Db::insert('parent_students', ['parent_id' => $made['parent'], 'student_id' => $sid, 'relation' => 'mother', 'source' => 'staff', 'confirmed_at' => date('Y-m-d H:i:s')]);
    $made['tutor'] = Db::insert('tutors', ['name' => 'Crawl Tutor', 'email' => $mails[1], 'status' => 'active',
        'consent_version' => Privacy::VERSION, 'consent_at' => date('Y-m-d H:i:s')]);

    // A closed paper for the student, so result pages have something to show.
    if ($chapter && ($pat = Pattern::resolvePracticePattern($cat))) {
        try {
            $s = ['id' => $sid, 'type' => 'student', 'roll_no' => $roll, 'name' => 'Crawl Student', 'phone' => '', 'email' => ''];
            $aid = Attempt::start($s, 'practice', (int)$pat['id'], [(int)$chapter['id']], $cat, 'mixed', 10);
            Attempt::submit($aid);
        } catch (Throwable $e) {
            echo "note: no paper for the student: " . error_text($e) . "\n";
        }
    }

    // ---- signing in ---------------------------------------------------------------------------------
    $signIn = [];
    foreach (['admin', 'editor', 'teacher'] as $who) {
        $j = $jars[$who] = (string)tempnam(sys_get_temp_dir(), 'cr');
        $h = http($j, 'login.php')['body'];
        $r = http($j, 'login.php', ['_csrf' => csrf($h), 'username' => "zz_crawl_{$who}_$tag", 'password' => $pw]);
        $signIn[$who] = !str_contains($r['url'], 'login.php');
    }
    $j = $jars['super'] = (string)tempnam(sys_get_temp_dir(), 'cr');
    $h = http($j, 'super/login.php')['body'];
    $r = http($j, 'super/login.php', ['_csrf' => csrf($h), 'username' => "zz_crawl_super_$tag", 'password' => $pw]);
    $signIn['super'] = !str_contains($r['url'], 'login.php');
    foreach (['student' => $roll, 'user' => $mails[2]] as $who => $ident) {
        $j = $jars[$who] = (string)tempnam(sys_get_temp_dir(), 'cr');
        $h = http($j, 'student/login.php')['body'];
        $r = http($j, 'student/login.php', ['_csrf' => csrf($h), 'roll_no' => $ident, 'password' => $pw]);
        $signIn[$who] = !str_contains($r['url'], 'login.php');
    }
    $j = $jars['parent'] = (string)tempnam(sys_get_temp_dir(), 'cr');
    $h = http($j, 'parent/login.php')['body'];
    http($j, 'parent/login.php', ['_csrf' => csrf($h), 'step' => 'email', 'email' => $mails[0]]);
    $h = http($j, 'parent/login.php')['body'];
    $r = http($j, 'parent/login.php', ['_csrf' => csrf($h), 'step' => 'code', 'code' => lastCode($mails[0])]);
    $signIn['parent'] = !str_contains($r['url'], 'login.php');
    $j = $jars['tutor'] = (string)tempnam(sys_get_temp_dir(), 'cr');
    $h = http($j, 'tutor/login.php')['body'];
    http($j, 'tutor/login.php', ['_csrf' => csrf($h), 'step' => 'email', 'email' => $mails[1]]);
    $h = http($j, 'tutor/login.php')['body'];
    $r = http($j, 'tutor/login.php', ['_csrf' => csrf($h), 'step' => 'code', 'code' => lastCode($mails[1])]);
    $signIn['tutor'] = !str_contains($r['url'], 'login.php') && !str_contains($r['url'], 'consent');
    foreach ($signIn as $who => $ok) {
        check("$who signs in", $ok);
    }
    $jars['visitor'] = (string)tempnam(sys_get_temp_dir(), 'cr');

    // ---- whose pages, and the addresses their links may lead to -------------------------------------
    $files = static function (string ...$dirs) use ($root): array {
        $out = [];
        foreach ($dirs as $d) {
            foreach (glob($root . '/' . $d . '*.php') ?: [] as $f) {
                $out[] = $d . basename($f);
            }
        }
        return $out;
    };
    $rootPages = array_values(array_filter($files(''), static fn($p) => !preg_match('#^(pn_|install\.php|logout\.php|zz)#', $p)));
    $plan = [
        'visitor' => [array_merge($rootPages, $files('blog/', 'courses/'), ['student/info.php', 'student/login.php', 'student/signup.php',
            'student/forgot.php', 'parent/login.php', 'tutor/login.php', 'super/login.php']), ['blog/', 'courses/']],
        'student' => [$files('student/'), ['student/']],
        'user'    => [$files('student/'), ['user/', 'student/']],
        'parent'  => [$files('parent/'), ['parent/']],
        'tutor'   => [$files('tutor/'), ['tutor/']],
        'teacher' => [$files('teacher/'), ['teacher/']],
        'editor'  => [$files('qbank/'), ['editor/', 'qbank/']],
        'admin'   => [$files('admin/', 'qbank/'), ['admin/']],
        'super'   => [$files('super/', 'admin/', 'qbank/'), ['superadmin/', 'super/']],
    ];

    $problems = [];
    $bounced = [];
    $notOpen = [];
    $total = 0;
    foreach ($plan as $who => [$pages, $prefixes]) {
        if ($who !== 'visitor' && empty($signIn[$who])) {
            continue;
        }
        $jar = $jars[$who];
        $queue = array_values(array_filter($pages, static fn($p) => !skip($p)));
        $seen = [];
        $perAddress = [];
        $n = 0;
        while ($queue && $n < PER_PERSON) {
            $p = array_shift($queue);
            if (isset($seen[$p])) {
                continue;
            }
            $seen[$p] = true;
            $key = explode('?', $p)[0];
            $perAddress[$key] = ($perAddress[$key] ?? 0) + 1;
            if ($perAddress[$key] > PER_ADDRESS) {
                continue;
            }
            $n++;
            $r = http($jar, $p);
            if (($bad = problem($r, $p)) !== '') {
                $problems[] = "[$who] $p → $bad";
            }
            $final = substr($r['url'], strlen(BASE));
            // The root sign-in page, not super/signin.php (the super admin's sign-in settings).
            if ($who !== 'visitor' && preg_match('#(^|/)login\.php|^signin|consent\.php#', $final) && !preg_match('#login\.php#', $p)) {
                $bounced[] = "[$who] $p → $final";
            }
            if (!str_contains($p, '?') && in_array($r['code'], [403, 404], true)) {
                $notOpen[] = "[$who] $p → {$r['code']}";
            }
            if ($r['code'] === 200 && str_contains($r['type'], 'html')) {
                foreach (links($r['body'], $r['url'], $prefixes) as $l) {
                    if (!isset($seen[$l])) {
                        $queue[] = $l;
                    }
                }
            }
        }
        $total += $n;
        echo "$who: $n pages opened\n";
    }

    echo "\n== Pages with a PHP error (" . count($problems) . ")\n" . implode("\n", $problems) . "\n";
    echo "\n== Signed-in pages that went to a sign-in or consent page (" . count($bounced) . ")\n" . implode("\n", $bounced) . "\n";
    echo "\n== Pages (no address query) answering 403 or 404 (" . count($notOpen) . ")\n" . implode("\n", $notOpen) . "\n";

    // What the server logged during the run (the pages' own warnings land here too).
    clearstatcache();
    $new = '';
    if (is_file($logFile) && filesize($logFile) > $logStart) {
        $fh = fopen($logFile, 'rb');
        fseek($fh, $logStart);
        $new = (string)stream_get_contents($fh);
        fclose($fh);
    }
    $logged = [];
    foreach (preg_split('/\R/', $new) as $line) {
        if (preg_match('/PHP (Fatal|Warning|Notice|Deprecated|Parse)|Uncaught/', $line)) {
            $logged[preg_replace('/^\[[^\]]*\] /', '', $line)] = true;
        }
    }
    echo "\n== Logged by PHP during the run (" . count($logged) . ")\n" . implode("\n", array_keys($logged)) . "\n\n";

    check("$total pages opened without a PHP error", !$problems, count($problems) . ' pages');
    check('no PHP warning or error was logged', !$logged, count($logged) . ' lines');
    check('no signed-in page threw its person out', !$bounced, count($bounced) . ' pages');
} finally {
    foreach ($saved as $k => $v) {
        if ($v === null) {
            Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]);
        } else {
            set_setting($k, (string)$v);
        }
    }
    settings_cache(true);
    $cleanup();
    foreach ($jars as $j) {
        @unlink($j);
    }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
