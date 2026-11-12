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

/** Add the answer to a POST to one of the student entry forms, unless the test set its own. */
function captcha_add(string $jar, string $path, array $post): array
{
    if (array_key_exists('captcha', $post)) {
        return $post;
    }
    $path = (string)parse_url($path, PHP_URL_PATH);
    $form = match (true) {
        str_ends_with($path, 'student/info.php')   => 'guest',
        str_ends_with($path, 'student/signup.php') => 'signup',
        str_ends_with($path, 'student/forgot.php') => 'forgot',
        str_ends_with($path, 'student/login.php')  => ($post['action'] ?? '') === 'code' ? 'login_code' : 'login',
        default => null,
    };
    if ($form !== null) {
        $post['captcha'] = captcha_code($jar, $form);
    }
    return $post;
}
