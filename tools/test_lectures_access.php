<?php
// Lectures for every student follow Feature access (1.67.0, owner's choice of
// 4 Dec 2026): on for institute students, off for free users and for every
// plan until the admin ticks it; a batch's lectures stay for its students;
// the Recorded lectures switch off takes it from everyone and from the card.
//     php tools/test_lectures_access.php
// Removes every row it made and puts settings back.
require __DIR__ . '/../config/config.php';

$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }

check('migration 057 has run here', Lectures::ready());
$tag = strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5));
$savedVideos = get_setting('videos_enabled');
$savedStudentRow = Db::one("SELECT value, expires_at FROM feature_access WHERE audience = 'student' AND feature = 'lectures'");
$user = $inst = $plan = $lec = $batchLec = $batch = 0;

$sees = static function (int $sid, int $lid): bool {
    Access::forget();
    $l = Lectures::find($lid);
    return Lectures::canWatch($l, $sid) && in_array($lid, array_map('intval', array_column(Lectures::forStudent($sid), 'id')), true);
};
$tick = static function (string $aud, int $v): void {
    Db::run("INSERT INTO feature_access (audience, feature, value, updated_by) VALUES (?, 'lectures', ?, 'test')
             ON DUPLICATE KEY UPDATE value = VALUES(value)", [$aud, $v]);
    Access::forget();
};

try {
    set_setting('videos_enabled', '1');
    settings_cache(true);
    Db::run("DELETE FROM feature_access WHERE audience = 'student' AND feature = 'lectures'");

    check('lectures is a Feature access switch, for accounts', (Access::FEATURES['lectures'][1] ?? '') === 'bool' && (Access::FEATURES['lectures'][2] ?? false) === true);
    check('defaults: institute students on, free users and guests off', Access::DEFAULTS['student']['lectures'] === 1 && Access::DEFAULTS['user']['lectures'] === 0 && Access::DEFAULTS['guest']['lectures'] === 0);

    $user = Student::createSelf('ZZ Lec User', "zz.lecacc.$tag@example.com", null, 'secret12');
    $inst = Student::save(0, ['roll_no' => 'ZZLA' . $tag, 'name' => 'ZZ Lec Inst', 'is_active' => 1], 'secret1');
    $lec = Db::insert('lectures', ['title' => "ZZ for all $tag", 'provider' => 'youtube', 'video_ref' => 'aqz-KE-bpKQ', 'batch_id' => null, 'status' => 'published']);

    check('an institute student sees a lecture for every student', $sees($inst, $lec));
    check('a free user does not', !$sees($user, $lec));

    $plan = Plans::save(0, ['name' => "ZZ Lec Plan $tag", 'price' => '100', 'days' => 28], 'test');
    check('a new plan starts with lectures off', (string)Db::value("SELECT value FROM feature_access WHERE audience = ? AND feature = 'lectures'", ["plan:$plan"]) === '0'
        && Access::audienceValue("plan:$plan", 'mock_papers') === 1);
    Plans::grant($user, $plan, 'staff', 0, null, 'test', 'test');
    check('a user on that plan still does not see it', !$sees($user, $lec));
    check('the plan\'s card does not promise lectures', !in_array('Recorded lectures', Plans::features($plan, false), true));

    // A plan saved before 1.67.0 has no lectures row: it reads as off, and
    // what the table shows is what its holder gets, whatever free users have.
    Db::run("DELETE FROM feature_access WHERE audience = ? AND feature = 'lectures'", ["plan:$plan"]);
    $tick('user', 1);
    check('an older plan with no value shows off in the admin\'s table', Access::audienceValue("plan:$plan", 'lectures') === 0);
    check('and its holder gets off too, not the free account\'s value', !$sees($user, $lec));
    Db::run("DELETE FROM feature_access WHERE audience = 'user' AND feature = 'lectures'");

    $tick("plan:$plan", 1);
    check('the admin ticks the plan: its holder sees the lecture', $sees($user, $lec));
    check('the card now says so', in_array('Recorded lectures', Plans::features($plan, false), true));

    // A batch's lecture is the batch's, whatever the switch says.
    $batch = Db::insert('batches', ['name' => "ZZ LA $tag", 'is_active' => 1]);
    Batch::add($batch, [$inst]);
    $batchLec = Db::insert('lectures', ['title' => "ZZ batch $tag", 'provider' => 'youtube', 'video_ref' => 'aqz-KE-bpKQ', 'batch_id' => $batch, 'status' => 'published']);
    $tick('student', 0);
    check('institute students switched off: no lecture for every student', !$sees($inst, $lec));
    check('but their own batch\'s lecture stays', $sees($inst, $batchLec));
    Db::run("DELETE FROM feature_access WHERE audience = 'student' AND feature = 'lectures'");
    check('a user not in the batch never sees the batch\'s lecture', !$sees($user, $batchLec));

    set_setting('videos_enabled', '0');
    settings_cache(true);
    Access::forget();
    check('Recorded lectures off: the value reads none', Access::value('lectures', ['id' => $user]) === 0 && !Access::allows('lectures', ['id' => $inst]));
    check('nobody sees a lecture', !Lectures::canWatch(Lectures::find($lec), $user) && !Lectures::canWatch(Lectures::find($lec), $inst));
    check('and no card promises it', !in_array('Recorded lectures', Plans::features($plan, false), true));
    check('the pricing table leaves it out', str_contains((string)file_get_contents(__DIR__ . '/../pricing.php'), 'Features::accessOff($f)'));
} finally {
    foreach ([$lec, $batchLec] as $id) {
        if ($id) Db::run('DELETE FROM lectures WHERE id = ?', [$id]);
    }
    if ($batch) { Db::run('DELETE FROM student_batches WHERE batch_id = ?', [$batch]); Db::run('UPDATE students SET batch_id = NULL WHERE batch_id = ?', [$batch]); Db::run('DELETE FROM batches WHERE id = ?', [$batch]); }
    foreach ([$user, $inst] as $id) {
        if (!$id) continue;
        Db::run('DELETE FROM plan_purchases WHERE student_id = ?', [$id]);
        foreach (['student_sessions', 'student_logins', 'consents', 'student_batches'] as $t) Db::run("DELETE FROM $t WHERE student_id = ?", [$id]);
        Db::run('DELETE FROM mail_queue WHERE to_email = ?', ["zz.lecacc.$tag@example.com"]);
        Db::run('DELETE FROM students WHERE id = ?', [$id]);
    }
    if ($plan) { Db::run('DELETE FROM feature_access WHERE audience = ?', ["plan:$plan"]); Db::run('DELETE FROM plan_courses WHERE plan_id = ?', [$plan]); Db::run('DELETE FROM plans WHERE id = ?', [$plan]); }
    Db::run("DELETE FROM feature_access WHERE audience IN ('student','user') AND feature = 'lectures'");
    if ($savedStudentRow) {
        Db::run("INSERT INTO feature_access (audience, feature, value, expires_at, updated_by) VALUES ('student', 'lectures', ?, ?, 'restored')", [$savedStudentRow['value'], $savedStudentRow['expires_at']]);
    }
    $savedVideos === null ? Db::run("DELETE FROM app_settings WHERE setting_key = 'videos_enabled'") : set_setting('videos_enabled', $savedVideos);
    settings_cache(true);
    echo "\ncleaned up\n$pass passed, $fail failed\n";
}
