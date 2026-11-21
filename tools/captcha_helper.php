<?php
// For the HTTP tests: the CAPTCHA answer a page just drew, read from the
// session file of the test's own cookie jar (this machine only). The app
// has no test bypass; a test answers the picture the way a person does,
// by knowing what it says.
//
//     $post = captcha_add($jar, 'student/info.php', $post);

declare(strict_types=1);

/** The answer in this jar's session for one form, or ''. */
function captcha_code(string $jar, string $form): string
{
    $sid = '';
    foreach (@file($jar) ?: [] as $line) {
        // curl writes HttpOnly cookies with a "#HttpOnly_" prefix on the domain.
        $line = preg_replace('/^#HttpOnly_/', '', rtrim($line, "\r\n"));
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $f = explode("\t", $line);
        if (count($f) >= 7 && str_starts_with($f[5], 'pnq_')) {
            $sid = $f[6];
        }
    }
    if ($sid === '' || !preg_match('/^[A-Za-z0-9,-]+$/', $sid)) {
        return '';
    }
    $dir = rtrim((string)(ini_get('session.save_path') ?: sys_get_temp_dir()), '/\\');
    $raw = (string)@file_get_contents($dir . '/sess_' . $sid);
    return preg_match('/"' . preg_quote($form, '/') . '";a:2:\{s:4:"code";s:5:"([A-Z0-9]{5})"/', $raw, $m) ? $m[1] : '';
}

/**
 * What a person adds to a student entry form beyond the test's own
 * fields: the CAPTCHA answer, and on the forms that ask for agreement
 * (guest form, sign-up, consent page) the tick and "18 or older". A test
 * that sets any of these itself keeps its own.
 */
function captcha_add(string $jar, string $path, array $post): array
{
    $path = (string)parse_url($path, PHP_URL_PATH);
    if (preg_match('#student/(info|signup|consent)\.php$#', $path)) {
        $post += ['agree' => '1', 'age' => 'adult'];
    }
    if (array_key_exists('captcha', $post)) {
        return $post;
    }
    $form = match (true) {
        str_ends_with($path, 'student/info.php')   => 'guest',
        str_ends_with($path, 'student/signup.php') => 'signup',
        str_ends_with($path, 'student/forgot.php') => 'forgot',
        str_ends_with($path, '/contact') || str_ends_with($path, 'contact.php') || $path === 'contact' => 'contact',
        str_ends_with($path, 'r.php') && ($post['action'] ?? '') !== 'forget' => 'result',
        str_ends_with($path, 'student/login.php')  => ($post['action'] ?? '') === 'code' ? 'login_code' : 'login',
        str_ends_with($path, 'parent/login.php') && ($post['step'] ?? '') === 'email' => 'parent',
        str_ends_with($path, 'tutor/login.php') && ($post['step'] ?? '') === 'email' => 'tutor',
        default => null,
    };
    if ($form !== null) {
        $post['captcha'] = captcha_code($jar, $form);
    }
    return $post;
}

/**
 * For a test that is not about limits: guests and free users may take any
 * number of tests of any kind for the run (lib/Access.php). Whatever the
 * admin had saved is put back when the run ends, however it ends.
 */
function access_open(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $keep = Db::all("SELECT * FROM feature_access WHERE audience IN ('guest', 'user')");
    $open = ['tests' => '', 'first_chapter_only' => '0', 'multi_chapter' => '1', 'max_questions' => '', 'mock_papers' => '1',
             'retry_practice' => '1', 'solutions' => '1', 'leaderboard' => '1', 'exam_center' => '1',
             'ai_per_day' => '', 'doubts_per_day' => '', 'progress' => '1', 'devices' => ''];
    Access::save('guest', $open, 'test run');
    Access::save('user', $open, 'test run');
    register_shutdown_function(static function () use ($keep): void {
        Db::run("DELETE FROM feature_access WHERE audience IN ('guest', 'user')");
        foreach ($keep as $r) {
            unset($r['id']);
            Db::insert('feature_access', $r);
        }
    });
}

/** A test account that has agreed to the current notice, so its pages open (as for a student who ticked the box). */
function consent_ok(int $studentId): void
{
    Db::update('students', ['consent_version' => Privacy::VERSION, 'consent_at' => date('Y-m-d H:i:s')], 'id = ?', [$studentId]);
}
