<?php
// Outside services (migration 057), against tools/integrations_mock.php
// (run through tools/scratch/run_with_mock.php): the three switches are off
// until switched on and their pages answer 404; the super admin saves keys,
// stored only encrypted and shown as their last four; lectures: a YouTube
// link (a bad one refused), a host only once its keys are saved, a Bunny
// link signed, a VdoCipher code asked for with the student's name; only a
// student of the batch watches, with their name over the player; Zoom: a
// teacher makes a meeting for their class (once), its link on the class;
// the webhook refuses a bad or stale signature, answers Zoom's address
// check, and turns a recording into one lecture of the class's batch, once;
// an absent mark texts the parent through MSG91, and WhatsApp sends.
// Removes everything it made, and puts settings back.
//
//     php tools/scratch/run_with_mock.php tools/test_integrations.php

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
function http(string $jar, string $p, $post = null, array $headers = []): array
{
    $c = curl_init(BASE . $p);
    if (is_array($post)) {
        $post = http_build_query(captcha_add($jar, $p, $post));
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => 1,
        CURLOPT_HTTPHEADER => $headers ?: ['Accept: text/html', 'Sec-Fetch-Dest: document']]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, $post);
    }
    $r = (string)curl_exec($c);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($r, $hs)];
}
function csrf(string $h): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $h, $m);
    return $m[1] ?? '';
}
function mockLog(): array
{
    $f = sys_get_temp_dir() . '/pn_integ_mock.log';
    return is_file($f) ? array_map(static fn($l) => json_decode($l, true), array_filter(explode("\n", (string)file_get_contents($f)))) : [];
}

if (INTEG_CRED === null) {
    echo "Run through tools/scratch/run_with_mock.php.\n";
    exit(1);
}
check('migration 057 has run here', Lectures::ready());
@unlink(sys_get_temp_dir() . '/pn_integ_mock.log');

$tag = strtolower(bin2hex(random_bytes(3)));
$TAG = strtoupper($tag);
$pw = 'Zz#' . bin2hex(random_bytes(4));
$staff = [];
$batches = [];
$students = [];
$jars = [];
$keys = ['videos_enabled', 'zoom_enabled', 'messaging_enabled', 'bunny_library_id', 'bunny_api_key', 'bunny_token_key', 'vdocipher_api_secret', 'zoom_account_id',
    'zoom_client_id', 'zoom_client_secret', 'zoom_webhook_secret', 'messaging_provider', 'msg91_authkey', 'msg91_absent_template', 'whatsapp_token', 'whatsapp_phone_id',
    'whatsapp_absent_template', 'whatsapp_lang', 'staff_2step', 'staff_alert_email', 'student_login', 'feature_attendance', 'feature_timetable', 'feature_parents'];
$saved = [];
foreach ($keys as $k) {
    $saved[$k] = get_setting($k);
}
foreach (array_slice($keys, 0, 18) as $k) {
    Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]);
}
set_setting('staff_2step', '0');
set_setting('staff_alert_email', '');
set_setting('student_login', 'optional');
set_setting('feature_attendance', '1');
set_setting('feature_timetable', '1');
set_setting('feature_parents', '1');
settings_cache(true);

try {
    foreach (['sa' => ROLE_SUPER, 'ad' => ROLE_ADMIN, 't' => ROLE_TEACHER] as $k => $role) {
        $staff[$k] = Db::insert('admin_users', ['username' => "zz_in_{$k}_$tag", 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'display_name' => "ZZ in $k", 'role' => $role]);
    }
    $b1 = Batch::save(['name' => "ZZ IN1 $tag", 'is_active' => 1]);
    $b2 = Batch::save(['name' => "ZZ IN2 $tag", 'is_active' => 1]);
    $batches = [$b1, $b2];
    Batch::addTeacher($b1, $staff['t'], 0);
    foreach (['A' => $b1, 'B' => $b2] as $x => $b) {
        $students[$x] = Student::save(0, ['roll_no' => "ZZIN{$TAG}$x", 'name' => "ZZ In $x", 'batch_id' => $b, 'is_active' => 1], 'secret123');
        consent_ok($students[$x]);
    }
    $sign = static function (string $k, string $page = 'login.php') use ($pw, $tag, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'in');
        $jars[] = $jar;
        $h = http($jar, $page)['body'];
        http($jar, $page, ['_csrf' => csrf($h), 'username' => "zz_in_{$k}_$tag", 'password' => $pw]);
        return $jar;
    };
    $student = static function (string $x) use ($TAG, &$jars): string {
        $jar = (string)tempnam(sys_get_temp_dir(), 'in');
        $jars[] = $jar;
        $l = http($jar, 'student/login.php')['body'];
        http($jar, 'student/login.php', ['_csrf' => csrf($l), 'roll_no' => "ZZIN$TAG$x", 'password' => 'secret123']);
        return $jar;
    };
    $me = ['id' => $staff['ad'], 'role' => ROLE_ADMIN, 'name' => 'ZZ in ad'];

    // ---- off until switched on ------------------------------------------------------------------------
    check('the three services are off until switched on', !Features::on('videos') && !Features::on('zoom') && !Features::on('messaging'));
    $ad = $sign('ad');
    check('their pages answer 404 while off', http($ad, 'admin/lectures.php')['code'] === 404);

    // ---- keys -----------------------------------------------------------------------------------------------
    $sa = $sign('sa', 'super/login.php');
    $ip = http($sa, 'superadmin/integrations.php');
    check('the integrations page opens for the super admin', $ip['code'] === 200 && str_contains($ip['body'], 'What each service needs from you') && str_contains($ip['body'], 'hooks/zoom.php'));
    check('an admin never opens it', http($ad, 'super/integrations.php')['code'] !== 200);
    http($sa, 'superadmin/integrations.php', ['_csrf' => csrf($ip['body']), 'action' => 'save', 'bunny_library_id' => '99887', 'bunny_api_key' => 'bunny-key-AAAA', 'bunny_token_key' => 'tok-key-BBBB',
        'vdocipher_api_secret' => 'vdo-secret-CCCC', 'zoom_account_id' => 'acc123', 'zoom_client_id' => 'cli456', 'zoom_client_secret' => 'zoom-sec-DDDD', 'zoom_webhook_secret' => 'hook-sec-EEEE',
        'messaging_provider' => 'msg91', 'msg91_authkey' => 'msg-key-FFFF', 'msg91_absent_template' => 'flow-absent-1', 'whatsapp_token' => 'wa-token-GGGG', 'whatsapp_phone_id' => '1234567',
        'whatsapp_absent_template' => 'absent_alert', 'whatsapp_lang' => 'en']);
    settings_cache(true);
    $raw = (string)Db::value("SELECT setting_value FROM app_settings WHERE setting_key = 'zoom_client_secret'");
    check('keys are stored only encrypted', str_starts_with($raw, 'v1:') && !str_contains($raw, 'zoom-sec') && Secret::setting('zoom_client_secret') === 'zoom-sec-DDDD');
    $ip = http($sa, 'superadmin/integrations.php');
    check('and shown as their last four', str_contains($ip['body'], 'saved …DDDD') && !str_contains($ip['body'], 'zoom-sec-DDDD'));
    http($sa, 'superadmin/integrations.php', ['_csrf' => csrf($ip['body']), 'action' => 'zoom_check']);
    check('the Zoom check asks for a token', (bool)array_filter(mockLog(), static fn($l) => str_starts_with((string)$l['svc'], 'zoom_oauth') && $l['auth'] === 'basic'));

    // ---- lectures ---------------------------------------------------------------------------------------------
    set_setting('videos_enabled', '1');
    settings_cache(true);
    $lp = http($ad, 'admin/lectures.php');
    check('the lectures page opens once switched on, with every host set up', $lp['code'] === 200 && str_contains($lp['body'], 'value="bunny"') && str_contains($lp['body'], 'value="vdocipher"'));
    $add = static fn(array $f) => http($ad, 'admin/lectures.php', ['_csrf' => csrf($lp['body']), 'action' => 'add', 'batch_id' => $b1] + $f);
    $add(['title' => "ZZ lec bad $tag", 'provider' => 'youtube', 'video' => 'https://example.com/watch']);
    check('a link that is not YouTube is refused', !Db::value('SELECT 1 FROM lectures WHERE title = ?', ["ZZ lec bad $tag"]));
    $add(['title' => "ZZ lec yt $tag", 'provider' => 'youtube', 'video' => 'https://youtu.be/dQw4w9WgXcQ?t=5']);
    $add(['title' => "ZZ lec bunny $tag", 'provider' => 'bunny', 'video' => 'https://iframe.mediadelivery.net/embed/99887/0b6a8c2e-1234-4abc-9def-0123456789ab']);
    $add(['title' => "ZZ lec vdo $tag", 'provider' => 'vdocipher', 'video' => '0123456789abcdef0123456789abcdef']);
    $yt = (int)Db::value('SELECT id FROM lectures WHERE title = ?', ["ZZ lec yt $tag"]);
    $bn = (int)Db::value('SELECT id FROM lectures WHERE title = ?', ["ZZ lec bunny $tag"]);
    $vd = (int)Db::value('SELECT id FROM lectures WHERE title = ?', ["ZZ lec vdo $tag"]);
    check('three lectures added, ids read from what was pasted', $yt && $bn && $vd && Lectures::find($yt)['video_ref'] === 'dQw4w9WgXcQ'
        && Lectures::find($bn)['video_ref'] === '0b6a8c2e-1234-4abc-9def-0123456789ab');
    $sA = $student('A');
    $sl = http($sA, 'student/lectures.php');
    check('the student of the batch sees them', $sl['code'] === 200 && str_contains($sl['body'], "ZZ lec yt $tag") && str_contains($sl['body'], "ZZ lec vdo $tag"));
    $one = http($sA, "student/lecture.php?id=$yt");
    check('a YouTube lecture plays without cookies, the name over it', str_contains($one['body'], 'youtube-nocookie.com/embed/dQw4w9WgXcQ') && str_contains($one['body'], 'ZZ In A · ZZIN' . $TAG . 'A'));
    $bp = http($sA, "student/lecture.php?id=$bn");
    preg_match('~embed/99887/0b6a8c2e-1234-4abc-9def-0123456789ab\?token=([0-9a-f]{64})&amp;expires=(\d+)~', $bp['body'], $m);
    check('a Bunny link is signed and runs out', !empty($m) && hash_equals(hash('sha256', 'tok-key-BBBB0b6a8c2e-1234-4abc-9def-0123456789ab' . $m[2]), $m[1]) && (int)$m[2] > time());
    $vp = http($sA, "student/lecture.php?id=$vd");
    $vlog = array_values(array_filter(mockLog(), static fn($l) => str_starts_with((string)$l['svc'], 'vdocipher/')));
    check('a VdoCipher lecture gets a one-time code with the name on the video', str_contains($vp['body'], 'otp=mockotp123') && $vlog && $vlog[0]['auth'] === 'apisecret'
        && str_contains((string)($vlog[0]['body']['annotate'] ?? ''), 'ZZ In A'));
    $sB = $student('B');
    check('a student of another batch cannot watch', !str_contains(http($sB, 'student/lectures.php')['body'], "ZZ lec yt $tag") && http($sB, "student/lecture.php?id=$yt")['code'] !== 200);

    // ---- Zoom ----------------------------------------------------------------------------------------------------
    set_setting('zoom_enabled', '1');
    settings_cache(true);
    $slot = Timetable::saveSlot($staff['ad'], 0, ['batch_id' => $b1, 'weekday' => (int)date('N'), 'starts_at' => '23:00', 'ends_at' => '23:45', 'teacher_id' => $staff['t'], 'is_active' => 1]);
    $key = 'slot-' . $slot . '-' . date('Y-m-d');
    $t = $sign('t');
    $cp = http($t, 'teacher/classes.php');
    check('the teacher is offered a Zoom meeting for the class', str_contains($cp['body'], 'Make a Zoom meeting'));
    http($t, 'teacher/classes.php', ['_csrf' => csrf($cp['body']), 'action' => 'zoom', 'key' => $key]);
    $sess = Db::one('SELECT * FROM class_sessions WHERE slot_id = ? AND class_date = ?', [$slot, date('Y-m-d')]);
    check('a meeting is made, its link on the class', $sess && (string)$sess['zoom_meeting_id'] !== '' && str_starts_with((string)$sess['live_link'], 'https://zoom.us/j/' . $sess['zoom_meeting_id']));
    $mlog = array_values(array_filter(mockLog(), static fn($l) => $l['svc'] === 'zoom/users/me/meetings'));
    check('recorded to the cloud', $mlog && ($mlog[0]['body']['settings']['auto_recording'] ?? '') === 'cloud' && (int)$mlog[0]['body']['duration'] === 45);
    check('once', !str_contains(http($t, 'teacher/classes.php')['body'], 'Make a Zoom meeting'));

    $hook = static function (array $event, ?string $secret = 'hook-sec-EEEE', ?int $ts = null): array {
        $body = json_encode($event);
        $ts ??= time();
        $sig = 'v0=' . hash_hmac('sha256', 'v0:' . $ts . ':' . $body, (string)$secret);
        $c = curl_init(BASE . 'hooks/zoom.php');
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-zm-request-timestamp: ' . $ts, 'x-zm-signature: ' . $sig]]);
        $r = (string)curl_exec($c);
        return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'json' => json_decode($r, true)];
    };
    check('the webhook refuses a wrong signature', $hook(['event' => 'endpoint.url_validation', 'payload' => ['plainToken' => 'abc']], 'wrong')['code'] === 401);
    check('and a stale one', $hook(['event' => 'endpoint.url_validation', 'payload' => ['plainToken' => 'abc']], 'hook-sec-EEEE', time() - 3600)['code'] === 401);
    $v = $hook(['event' => 'endpoint.url_validation', 'payload' => ['plainToken' => 'plain-xyz']]);
    check('it answers Zoom\'s address check', ($v['json']['encryptedToken'] ?? '') === hash_hmac('sha256', 'plain-xyz', 'hook-sec-EEEE'));
    $rec = ['event' => 'recording.completed', 'download_token' => 'dl-token-1', 'payload' => ['object' => ['id' => (int)$sess['zoom_meeting_id'], 'uuid' => "uuid-$tag==",
        'recording_files' => [['file_type' => 'M4A', 'download_url' => 'https://zoom.us/rec/audio'], ['file_type' => 'MP4', 'status' => 'completed', 'download_url' => 'https://zoom.us/rec/download/abc']]]]];
    $r1 = $hook($rec);
    $lec = Db::one('SELECT * FROM lectures WHERE source_ref = ?', ["zoom:uuid-$tag=="]);
    $flog = array_values(array_filter(mockLog(), static fn($l) => str_contains((string)$l['svc'], '/videos/fetch')));
    check('a recording becomes a lecture of the class\'s batch', ($r1['json']['result'] ?? '') === 'lecture' && $lec && (int)$lec['batch_id'] === $b1 && $lec['provider'] === 'bunny'
        && $lec['video_ref'] === '1a2b3c4d-1111-2222-3333-444455556666' && (int)$lec['session_id'] === (int)$sess['id'], json_encode($r1));
    check('the host fetches the MP4 itself, with Zoom\'s download token', $flog && $flog[0]['auth'] === 'accesskey'
        && ($flog[0]['body']['url'] ?? '') === 'https://zoom.us/rec/download/abc?access_token=dl-token-1');
    check('the same recording twice makes one lecture', ($hook($rec)['json']['result'] ?? '') === 'already' && (int)Db::value('SELECT COUNT(*) FROM lectures WHERE source_ref = ?', ["zoom:uuid-$tag=="]) === 1);

    // ---- SMS and WhatsApp ---------------------------------------------------------------------------------------------
    Guardian::link($me, $students['A'], ['name' => 'ZZ In Parent', 'email' => "zz.inp.$tag@example.com", 'phone' => '9876501111', 'relation' => 'mother']);
    Attendance::mark(['id' => $staff['t']], $key, [$students['A'] => 'absent']);
    check('switched off, no text goes', !array_filter(mockLog(), static fn($l) => $l['svc'] === 'msg91/flow/'));
    set_setting('messaging_enabled', '1');
    settings_cache(true);
    Attendance::mark(['id' => $staff['t']], $key, [$students['A'] => 'present']);
    Attendance::mark(['id' => $staff['t']], $key, [$students['A'] => 'absent']);
    $slog = array_values(array_filter(mockLog(), static fn($l) => $l['svc'] === 'msg91/flow/'));
    check('an absent mark texts the parent through MSG91', $slog && $slog[0]['auth'] === 'authkey' && ($slog[0]['body']['template_id'] ?? '') === 'flow-absent-1'
        && ($slog[0]['body']['recipients'][0]['mobiles'] ?? '') === '919876501111' && ($slog[0]['body']['recipients'][0]['child'] ?? '') === 'ZZ In A');
    set_setting('messaging_provider', 'whatsapp');
    settings_cache(true);
    $sent = Messaging::send('9876501111', 'absent_alert', ['child' => 'ZZ In A', 'class' => 'a class']);
    $wlog = array_values(array_filter(mockLog(), static fn($l) => str_starts_with((string)$l['svc'], 'whatsapp/')));
    check('WhatsApp sends a template', $sent && $wlog && $wlog[0]['svc'] === 'whatsapp/1234567/messages' && ($wlog[0]['body']['template']['name'] ?? '') === 'absent_alert'
        && ($wlog[0]['body']['to'] ?? '') === '919876501111');

    set_setting('zoom_enabled', '0');
    settings_cache(true);
    check('Zoom switched off, the webhook answers 404', $hook(['event' => 'endpoint.url_validation', 'payload' => ['plainToken' => 'x']])['code'] === 404);
} finally {
    foreach ($batches as $id) {
        Db::run('DELETE FROM lectures WHERE batch_id = ?', [$id]);
        foreach (Db::all('SELECT id FROM class_sessions WHERE batch_id = ?', [$id]) as $s) {
            Db::run('DELETE FROM student_attendance WHERE session_id = ?', [$s['id']]);
        }
        Db::run('DELETE FROM class_sessions WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM class_slots WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batch_teachers WHERE batch_id = ?', [$id]);
        Db::run('DELETE FROM batches WHERE id = ?', [$id]);
    }
    foreach ($students as $id) {
        Db::run('DELETE FROM parent_students WHERE student_id = ?', [$id]);
        foreach (['consents', 'student_logins', 'student_sessions', 'student_batches'] as $tb) {
            Db::run("DELETE FROM $tb WHERE student_id = ?", [$id]);
        }
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    Db::run('DELETE FROM parents WHERE email = ?', ["zz.inp.$tag@example.com"]);
    Db::run('DELETE FROM mail_queue WHERE to_email = ?', ["zz.inp.$tag@example.com"]);
    foreach ($staff as $k => $id) {
        Db::run('DELETE FROM staff_audit WHERE staff_id = ?', [$id]);
        Db::run('DELETE FROM staff_logins WHERE admin_user_id = ?', [$id]);
        Db::run('DELETE FROM login_attempts WHERE username = ?', ["zz_in_{$k}_$tag"]);
        Db::run('DELETE FROM admin_users WHERE id = ?', [$id]);
    }
    foreach ($saved as $k => $v) {
        $v === null ? Db::run('DELETE FROM app_settings WHERE setting_key = ?', [$k]) : set_setting($k, $v);
    }
    foreach ($jars as $j) {
        @unlink($j);
    }
    @unlink(sys_get_temp_dir() . '/pn_integ_mock.log');
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
