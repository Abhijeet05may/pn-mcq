<?php
/**
 * Type the code we sent.
 *
 * One page for every use of a sign-in code. The page that sent the code
 * leaves $_SESSION['otp_flow'] (purpose, channel, address and what to
 * do with it); this page checks the code and finishes that purpose.
 * The address and the data come from the session, never from the form,
 * so a code proves only the address it was sent to.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/entry_shell.php';

$flow = $_SESSION['otp_flow'] ?? null;
if (!is_array($flow) || !in_array($flow['purpose'] ?? '', Otp::PURPOSES, true)) {
    redirect('student/info.php');
}
$purpose = (string)$flow['purpose'];
$channel = (string)$flow['channel'];
$target  = (string)$flow['target'];
// Accounts switched off since the code was sent: only a guest or an admission form goes on.
if (!in_array($purpose, ['guest', 'admission'], true) && Student::loginMode() === Student::LOGIN_OFF) {
    unset($_SESSION['otp_flow']);
    redirect('student/info.php');
}
$back    = match ($purpose) {
    'guest'  => 'student/info.php',
    'signup' => 'student/signup.php',
    'reset'  => 'student/forgot.php',
    'verify' => 'student/profile.php',
    'admission' => 'admission#form',
    default  => 'student/login.php?code=1',
};

/** The one account with this email, or a message saying why not. */
$oneAccount = static function (string $email): array {
    $rows = Student::accountsByEmail($email);
    if (count($rows) > 1) {
        throw new RuntimeException('More than one account uses this email, so it cannot be used to sign in. Please ask the institute.');
    }
    return $rows;
};
$markVerified = static function (int $id): void {
    Db::run('UPDATE students SET email_verified_at = COALESCE(email_verified_at, NOW()) WHERE id = ?', [$id]);
};

/** Finish what the code was for. Returns where to go next. */
$finish = static function (array $flow) use ($oneAccount, $markVerified): string {
    $d = (array)($flow['data'] ?? []);
    $email = (string)$flow['target'];
    switch ($flow['purpose']) {
        case 'signup':
            // The code proved the address. If an account already has it,
            // that account is theirs: sign in, and change nothing on it.
            $rows = $oneAccount($email);
            if ($rows) {
                $id = (int)$rows[0]['id'];
                $markVerified($id);
                // They ticked the box on the form; it holds for this account.
                if (isset($d['consent'])) {
                    Consent::record(['student_id' => $id, 'name' => $rows[0]['name'], 'email' => $email], 'account', (array)$d['consent']);
                }
                Student::signIn(Student::accountRow($id) ?? $rows[0], 'code');
                return 'student/home.php';
            }
            if (!Student::signupOpen()) {
                throw new RuntimeException('New accounts are not being made just now. Please ask the institute.');
            }
            $id = Student::createSelf((string)$d['name'], $email, (string)($d['phone'] ?? ''), null, 'self', null, (string)$d['password_hash']);
            Consent::record(['student_id' => $id, 'name' => (string)$d['name'], 'email' => $email, 'phone' => (string)($d['phone'] ?? '')],
                'signup', (array)$d['consent']);
            Student::signIn(Student::accountRow($id), 'code');
            Notify::welcome($id);
            return 'student/home.php';

        case 'login':
            $rows = $oneAccount($email);
            if (!$rows) {
                throw new RuntimeException('No account uses this email.' . (Student::signupOpen() ? ' You can create one from the sign-in page.' : ' Please ask the institute.'));
            }
            $markVerified((int)$rows[0]['id']);
            Student::signIn(Student::accountRow((int)$rows[0]['id']) ?? $rows[0], 'code');
            return 'student/home.php';

        case 'reset':
            $rows = $oneAccount($email);
            if (!$rows) {
                throw new RuntimeException('No account uses this email. If you have a roll number, ask your teacher to set a new password.');
            }
            $markVerified((int)$rows[0]['id']);
            $_SESSION['reset_student'] = ['id' => (int)$rows[0]['id'], 'until' => time() + 600];
            return 'student/reset.php';

        case 'verify':
            $id = Student::id();
            $acc = $id !== null ? Student::find($id) : null;
            if (!$acc || (int)($d['student_id'] ?? 0) !== $id || mb_strtolower(trim((string)$acc['email'])) !== $email) {
                throw new RuntimeException('Your email changed in the meantime. Please try again from your profile.');
            }
            $markVerified($id);
            Student::refresh();
            return 'student/profile.php';

        case 'admission':
            // The form and its files were kept by admission.php (lib/Admission.php).
            $_SESSION['admission_sent'] = Admission::submit($d, $email);
            return 'admission?sent=1#form';

        case 'guest':
            if (Guest::isBlocked((string)($d['phone'] ?? ''), (string)($d['email'] ?? ''))) {
                throw new RuntimeException(Guest::BLOCKED_MESSAGE);
            }
            session_regenerate_id(true);
            $_SESSION['student'] = [
                'name'  => (string)$d['name'],
                'phone' => (string)($d['phone'] ?? ''),
                'email' => (string)$d['email'],
                'email_verified' => true,
                'consent_id' => Consent::record(['name' => $d['name'], 'email' => $d['email'], 'phone' => $d['phone'] ?? ''],
                    'guest', (array)$d['consent']),
            ];
            return 'student/select.php';
    }
    throw new RuntimeException('Something went wrong. Please start again.');
};

$error = null;
$notice = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if (($_POST['action'] ?? '') === 'resend') {
            Otp::send($channel, $target, $purpose);
            $notice = 'A new code is on its way.';
        } else {
            $result = Otp::check($channel, $target, $purpose, (string)($_POST['code'] ?? ''));
            if ($result === 'ok') {
                unset($_SESSION['otp_flow']);
                redirect($finish($flow));
            }
            $error = Otp::message($result);
        }
    } catch (RuntimeException $e) {
        $error = error_text($e);
    }
}

$wait = Otp::waitSeconds($channel, $target, $purpose);
$title = match ($purpose) {
    'guest'  => 'Confirm your email',
    'signup' => 'Confirm your email',
    'login'  => 'Sign in with a code',
    'reset'  => 'Reset your password',
    'admission' => 'Confirm your email to send the form',
    default  => 'Confirm your email',
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-entry.css')) ?>">
    <?= entry_head() ?>
</head>
<body class="s-themed">
    <?= entry_top() ?>
    <?= entry_open() ?>
    <div class="card">
        <div class="header-logo">
            <h1><?= e($title) ?></h1>
            <p>We sent a six-digit code to <strong><?= e($target) ?></strong>. It works for <?= (int)(Otp::TTL / 60) ?> minutes.</p>
        </div>

        <?php if ($error !== null): ?>
            <div class="notice notice-error" role="alert"><?= e($error) ?></div>
        <?php elseif ($notice !== null): ?>
            <div class="notice notice-success" role="status"><?= e($notice) ?></div>
        <?php endif; ?>

        <form method="post" action="">
            <?= csrf_field() ?>
            <div class="form-group">
                <input type="text" name="code" id="code" class="form-control" required placeholder=" "
                       inputmode="numeric" autocomplete="one-time-code" pattern="\s*\d{6}\s*" maxlength="10" autofocus
                       style="font-size: 22px; letter-spacing: 6px; text-align: center;">
                <label for="code" class="form-label">Six-digit code</label>
            </div>
            <button type="submit" class="btn">Continue</button>
        </form>

        <form method="post" action="" style="margin-top: 14px; text-align: center;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="resend">
            <button type="submit" class="link-btn" id="resend" <?= $wait > 0 ? 'disabled' : '' ?>
                    data-wait="<?= (int)$wait ?>">Send a new code<?= $wait > 0 ? ' (' . (int)$wait . ' s)' : '' ?></button>
        </form>

        <p class="alt-link">Not in your inbox? Look in spam. Wrong address? <a href="<?= e(url($back)) ?>">Go back</a></p>
    </div>
    <?= entry_close() ?>
    <?= entry_foot() ?>
    <script>
    (function () {
        var b = document.getElementById('resend');
        var left = parseInt(b.getAttribute('data-wait'), 10) || 0;
        if (left <= 0) return;
        var t = setInterval(function () {
            left--;
            if (left <= 0) { clearInterval(t); b.disabled = false; b.textContent = 'Send a new code'; return; }
            b.textContent = 'Send a new code (' + left + ' s)';
        }, 1000);
    })();
    </script>
</body>
</html>
