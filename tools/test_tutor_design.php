<?php
// Teacher users, 1.80.0: Paper design apart from My profile. The design page
// saves the institute, a line under the name, a footer line, columns, text
// size and the instructions and marks setting new papers start with; the
// print and the preview follow it; My profile saves the person and never
// wipes the institute; long lines are refused; the data download carries
// it; staff papers keep the one look. Removes everything it made.
//
//     php tools/test_tutor_design.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/captcha_helper.php';

const BASE = 'http://localhost/pn-mcq/';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
function http(string $jar, string $p, $post = null): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post)) {
        $post = http_build_query(captcha_add($jar, $p, $post));
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($r, 0, $hs), $m);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs), 'loc' => $m[1] ?? ''];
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
    if (!$f) return '';
    $raw = (string)file_get_contents($f);
    if (preg_match('/text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $m)) {
        $raw = base64_decode(preg_replace('/\s+/', '', $m[1]));
    }
    return preg_match('/\b(\d{6})\b/', $raw, $m) ? $m[1] : '';
}

if (MAIL_CRED !== null || APP_ENV !== 'development') {
    echo "This test needs a development machine with no mail in the credentials file.\n";
    exit(1);
}
check('migration 093 has run here', Tutor::designReady());

$tag = strtolower(bin2hex(random_bytes(3)));
$email = "zz.dz.$tag@example.com";
$chapter = 0;
$qids = [];
$suId = 0;
$jars = [];
$saved = [];
foreach (['tutors_enabled', 'mail_driver', 'mail_host'] as $k) {
    $saved[$k] = get_setting($k);
}
set_setting('tutors_enabled', '1');
set_setting('mail_driver', 'smtp');
set_setting('mail_host', '');
settings_cache(true);
$openBefore = array_map('intval', array_column(Db::all('SELECT id FROM chapters WHERE tutor_open = 1'), 'id'));

try {
    $suId = Db::insert('admin_users', ['username' => "zz_dz_su_$tag", 'password_hash' => password_hash('x' . $tag, PASSWORD_DEFAULT), 'display_name' => 'ZZ dz su', 'role' => ROLE_SUPER]);
    $su = (array)Db::one('SELECT * FROM admin_users WHERE id = ?', [$suId]);
    $course = Course::names()[0] ?? 'IIT-JEE Mains';
    $chapter = Db::insert('chapters', ['name' => "ZZ DZ chapter $tag", 'category' => $course, 'is_visible' => 1, 'tutor_open' => 1]);
    for ($i = 1; $i <= 3; $i++) {
        $qids[] = Db::insert('questions', ['chapter_id' => $chapter, 'category' => $course, 'question_type' => 'single', 'question' => "ZZ DZ q$i $tag",
            'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correct_options' => '2', 'difficulty' => 'medium', 'is_active' => 1, 'source' => 'manual']);
    }
    $tid = Tutor::create($email, ['name' => 'Neha Gupta', 'institute_name' => "ZZ Neha Classes $tag", 'consent' => 1]);
    Tutor::setAccess($su, $tid, date('Y-m-d', strtotime('+20 days')), '', '');
    check('a new account has the old look', Tutor::design(Tutor::find($tid)['paper_design'] ?? null) === Tutor::DESIGN_DEFAULTS);

    $t = (string)tempnam(sys_get_temp_dir(), 'dz');
    $jars[] = $t;
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'email', 'email' => $email]);
    $lg = http($t, 'tutor/login.php');
    http($t, 'tutor/login.php', ['_csrf' => csrf($lg['body']), 'step' => 'code', 'code' => lastCode($email)]);

    // ---- the pages ---------------------------------------------------------------------------------
    $home = http($t, 'tutor/index.php');
    check('Paper design is in the menu, apart from My profile', str_contains($home['body'], 'tutor/design.php') && str_contains($home['body'], '>Paper design<'));
    $pr = http($t, 'tutor/profile.php');
    check('My profile has the person only: no institute and no logo', !str_contains($pr['body'], 'name="institute_name"') && !str_contains($pr['body'], 'name="logo"')
        && str_contains($pr['body'], 'name="about"'));
    http($t, 'tutor/profile.php', ['_csrf' => csrf($pr['body']), 'name' => 'Neha G', 'phone' => '', 'about' => 'Chemistry']);
    check('saving the profile keeps the institute', Tutor::find($tid)['name'] === 'Neha G' && Tutor::find($tid)['institute_name'] === "ZZ Neha Classes $tag");

    $dz = http($t, 'tutor/design.php');
    check('the design page has the top, layout and new-paper settings with a preview', str_contains($dz['body'], 'name="institute_name"') && str_contains($dz['body'], 'name="tagline"')
        && str_contains($dz['body'], 'name="footer"') && str_contains($dz['body'], 'name="columns"') && str_contains($dz['body'], 'name="font"')
        && str_contains($dz['body'], 'name="instructions"') && str_contains($dz['body'], 'id="td-sheet"'));
    $r = http($t, 'tutor/design.php', ['_csrf' => csrf($dz['body']), 'institute_name' => "ZZ Neha Academy $tag", 'tagline' => str_repeat('x', 161), 'footer' => '', 'columns' => '2', 'font' => 'normal', 'instructions' => '']);
    check('a line over 160 characters is refused, and nothing is saved', $r['code'] === 200 && str_contains($r['body'], 'up to 160 characters') && Tutor::find($tid)['institute_name'] === "ZZ Neha Classes $tag");
    $r = http($t, 'tutor/design.php', ['_csrf' => csrf($dz['body']), 'institute_name' => "ZZ Neha Academy $tag", 'tagline' => 'Boring Road, Patna · 9876500000', 'footer' => 'All the best',
        'columns' => '1', 'font' => 'large', 'instructions' => "Each question carries 4 marks.\nNo calculators."]);
    $d = Tutor::design(Tutor::find($tid)['paper_design']);
    check('the design is saved: institute, line, footer, one column, large text, instructions, marks off', str_contains($r['loc'], 'tutor/design.php')
        && Tutor::find($tid)['institute_name'] === "ZZ Neha Academy $tag" && $d['tagline'] === 'Boring Road, Patna · 9876500000' && $d['footer'] === 'All the best'
        && $d['columns'] === 1 && $d['font'] === 'large' && $d['instructions'] === "Each question carries 4 marks.\nNo calculators." && $d['show_marks'] === 0, json_encode($d));
    $dz = http($t, 'tutor/design.php');
    check('the sample page shows it: one column, large text, no marks, the line, the instructions and the footer', str_contains($dz['body'], 'td-sheet one large nomarks') && str_contains($dz['body'], 'Boring Road, Patna') && str_contains($dz['body'], '>All the best</div>') && str_contains($dz['body'], '<li>No calculators.</li>'));

    // ---- new papers and the print follow it ----------------------------------------------------------
    $who = Tutor::who(Tutor::find($tid));
    $made = PrintPaper::quick($who, 'dpp', [$chapter], 2, 'mix', "ZZ DZ paper $tag");
    $paper = PrintPaper::find($made['id']);
    check('a new paper starts with the design\'s instructions and marks setting', $paper['instructions'] === "Each question carries 4 marks.\nNo calculators." && (int)$paper['show_marks'] === 0);
    $out = http($t, 'tutor/paper_out.php?id=' . $made['id']);
    check('the print carries the line under the name, the footer line, one column and large text', str_contains($out['body'], '<div class="tag">Boring Road, Patna · 9876500000</div>')
        && str_contains($out['body'], '<div class="pfoot">All the best</div>') && str_contains($out['body'], 'class="pd-one pd-large"')
        && str_contains($out['body'], "ZZ Neha Academy $tag"));
    $staffPaper = PrintPaper::create(['id' => $suId, 'role' => ROLE_SUPER], ['kind' => 'dpp', 'title' => "ZZ DZ staff $tag", 'header_name' => 'Staff']);
    $staffFind = PrintPaper::find($staffPaper);
    check('a staff paper keeps the one look', !isset($staffFind['owner_design']) || $staffFind['owner_design'] === null);
    Db::run('DELETE FROM print_papers WHERE id = ?', [$staffPaper]);
    $ex = Tutor::export($tid);
    check('the data download carries the design', ($ex['paper_design']['footer'] ?? '') === 'All the best');
} finally {
    Db::run('UPDATE chapters SET tutor_open = 0');
    if ($openBefore) {
        Db::run('UPDATE chapters SET tutor_open = 1 WHERE id IN (' . implode(',', $openBefore) . ')');
    }
    foreach (Db::all('SELECT id FROM tutors WHERE email = ?', [$email]) as $row) {
        Db::run("DELETE i FROM print_paper_items i JOIN print_papers p ON p.id = i.paper_id WHERE p.owner_kind = 'tutor' AND p.owner_id = ?", [$row['id']]);
        Db::run("DELETE FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ?", [$row['id']]);
        Db::run('DELETE FROM tutor_purchases WHERE tutor_id = ?', [$row['id']]);
        Db::run('DELETE FROM tutors WHERE id = ?', [$row['id']]);
    }
    Db::run('DELETE FROM consents WHERE email = ?', [$email]);
    Db::run('DELETE FROM otp_codes WHERE target = ?', [$email]);
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', [$email]);
    foreach (glob(Mailer::outboxDir() . '/*_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $email) . '.eml') ?: [] as $fl) {
        @unlink($fl);
    }
    if ($qids) {
        Db::run('DELETE FROM questions WHERE id IN (' . implode(',', array_map('intval', $qids)) . ')');
    }
    if ($chapter) {
        Db::run('DELETE FROM chapters WHERE id = ?', [$chapter]);
    }
    if ($suId) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$suId]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$suId]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
