<?php
/**
 * Back from Google. Who it is was checked in Google::finish(); here we
 * decide what that person gets:
 *
 *   1. the account Google was joined to before (students.google_sub);
 *   2. else the one account with this email: it is joined to Google and
 *      signed in, since Google has proved the email;
 *   3. else, with sign-up open, a new account (signup_source 'google');
 *   4. else, where guests may sit tests, a guest with a confirmed email;
 *   5. else a message: no account, ask the institute.
 *
 * From the profile (?link=1) it only joins Google to the signed-in
 * account. Errors go back to the page the student came from, once.
 * A teacher user's sign-in (intent 'tutor') is handed to
 * Tutor::googleLanding() first and never reaches a student's account.
 */
require_once __DIR__ . '/../config/config.php';

$mode = Student::loginMode();
$fail = static function (string $message, string $to = '') use ($mode): never {
    $_SESSION['entry_error'] = $message;
    redirect($to !== '' ? $to : ($mode === Student::LOGIN_OFF ? 'student/info.php' : 'student/login.php'));
};

// A teacher user's sign-in (migration 083, decision F84): their own accounts
// only, never a student's; errors go back to their sign-in page.
$intent = (string)($_SESSION['google_oauth']['intent'] ?? '');
if ($intent === 'tutor') {
    try {
        $g = Google::finish($_GET);
        redirect(Tutor::googleLanding($g));
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
        redirect('tutor/login.php');
    }
}

try {
    $g = Google::finish($_GET);
} catch (RuntimeException $e) {
    $fail(error_text($e), Student::id() !== null ? 'student/profile.php' : '');
}

// From the profile: join Google to this account, nothing more.
if ($g['intent'] === 'link') {
    $me = Student::id();
    if ($me === null) {
        $fail('Please sign in first.');
    }
    $owner = Db::value('SELECT id FROM students WHERE google_sub = ?', [$g['sub']]);
    if ($owner !== null && (int)$owner !== $me) {
        $fail('That Google account is already joined to another account here.', 'student/profile.php');
    }
    Db::update('students', ['google_sub' => $g['sub']], 'id = ?', [$me]);
    flash('Google is joined to your account. Next time, use "Continue with Google" to sign in.');
    redirect('student/profile.php');
}

if ($mode !== Student::LOGIN_OFF) {
    // 1. Joined before.
    $row = Db::one('SELECT id FROM students WHERE google_sub = ? AND is_active = 1', [$g['sub']]);
    if ($row) {
        Student::signIn(Student::accountRow((int)$row['id']), 'google');
        redirect('student/home.php');
    }
    // 2. The one account with this email.
    $rows = Student::accountsByEmail($g['email']);
    if (count($rows) > 1) {
        $fail('More than one account uses ' . $g['email'] . ', so Google cannot choose between them. Please sign in with your roll number.');
    }
    if (count($rows) === 1) {
        $id = (int)$rows[0]['id'];
        // Never take over an account already joined to a different Google login.
        if ($rows[0]['google_sub'] !== null && $rows[0]['google_sub'] !== $g['sub']) {
            $fail('Your account is joined to a different Google account. Use that one, or sign in with your password.');
        }
        Db::run('UPDATE students SET google_sub = ?, email_verified_at = COALESCE(email_verified_at, NOW()) WHERE id = ?', [$g['sub'], $id]);
        Student::signIn(Student::accountRow($id), 'google');
        redirect('student/home.php');
    }
    // 3. A new account: made on student/consent.php once they agree.
    if (Student::signupOpen()) {
        if (Guest::isBlocked('', $g['email'])) {
            $fail(Guest::BLOCKED_MESSAGE);
        }
        $_SESSION['google_pending'] = $g + ['as' => 'account', 'at' => time()];
        redirect('student/consent.php');
    }
}

// 4. A guest whose email Google has confirmed: likewise, after agreeing.
if ($mode !== Student::LOGIN_REQUIRED) {
    if (Guest::isBlocked('', $g['email'])) {
        $fail(Guest::BLOCKED_MESSAGE, 'student/info.php');
    }
    $_SESSION['google_pending'] = $g + ['as' => 'guest', 'at' => time()];
    redirect('student/consent.php');
}

// 5.
$fail('No account here uses ' . $g['email'] . '. Please ask the institute for your roll number.');
