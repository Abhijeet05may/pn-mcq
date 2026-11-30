<?php
/**
 * Agree to the Privacy Policy and Terms before going on (DPDP Act).
 *
 * Two people land here:
 *   - someone back from Google with no account yet ($_SESSION['google_pending']):
 *     the account, or the guest visit, is made only once they agree, and
 *     they may correct the name Google gave (names hold letters only here);
 *   - a signed-in account that has not agreed to the current version of
 *     the notice (a staff-made account at its first visit, or anyone after
 *     the notice changes): Student::requireStudent() sends them here and
 *     nothing else opens until they agree. They can sign out instead.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/entry_shell.php';

$pending = $_SESSION['google_pending'] ?? null;
if (is_array($pending) && time() - (int)($pending['at'] ?? 0) > 900) {
    unset($_SESSION['google_pending']);
    $pending = null;
}
$account = null;
if (!$pending) {
    if (Student::id() === null || !Student::refresh() || Student::id() === null) {
        redirect(Student::loginMode() === Student::LOGIN_OFF ? 'student/info.php' : 'student/login.php');
    }
    if (Consent::accountCurrent($_SESSION['student']['consent_version'] ?? null)) {
        redirect('student/home.php');
    }
    $account = Student::find((int)Student::id());
}

// A name from Google may hold digits or symbols; offer it cleaned, to correct.
$name = $pending
    ? trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[^\p{L}\p{M} ]/u', ' ', (string)$pending['name'])))
    : (string)$account['name'];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $given = Consent::fromPost($_POST, $errors);
    if ($pending) {
        $name = (string)($_POST['name'] ?? $name);
        $clean = Validate::collect($errors, 'name', fn() => Validate::name($name));
        if (!$errors && $given !== null) {
            unset($_SESSION['google_pending']);
            try {
                if ($pending['as'] === 'account') {
                    if (!Student::signupOpen()) {
                        throw new RuntimeException('New accounts are not being made just now. Please ask the institute.');
                    }
                    $id = Student::createSelf((string)$clean, (string)$pending['email'], null, null, 'google', (string)$pending['sub']);
                    Consent::record(['student_id' => $id, 'name' => $clean, 'email' => $pending['email']], 'google', $given);
                    Student::signIn(Student::accountRow($id), 'google');
                    Notify::welcome($id);
                    redirect('student/home.php');
                }
                session_regenerate_id(true);
                unset($_SESSION['attempt_id'], $_SESSION['otp_flow']);
                $_SESSION['student'] = [
                    'name' => (string)$clean, 'phone' => '', 'email' => (string)$pending['email'], 'email_verified' => true,
                    'consent_id' => Consent::record(['name' => $clean, 'email' => $pending['email']], 'google', $given),
                ];
                redirect('student/select.php');
            } catch (RuntimeException $e) {
                $_SESSION['entry_error'] = error_text($e);
                redirect(Student::loginMode() === Student::LOGIN_OFF ? 'student/info.php' : 'student/login.php');
            }
        }
    } elseif ($given !== null) {
        Consent::record(['student_id' => (int)$account['id'], 'name' => $account['name'], 'email' => $account['email'], 'phone' => $account['phone']],
            'account', $given);
        Student::refresh();
        redirect('student/home.php');
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Your agreement - <?= e(brand_name()) ?></title>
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
            <h1><?= $pending ? 'One more step' : 'Please agree to continue' ?></h1>
            <p><?= $pending
                ? 'Signed in with Google as ' . e((string)$pending['email']) . '.'
                : 'Before you go on, please read and agree to how we use your data. ' . (empty($account['consent_version']) ? '' : 'We have updated it since you last agreed.') ?></p>
        </div>
        <form method="post" action="">
            <?= csrf_field() ?>
            <?php if ($pending): ?>
                <?= ff_name($name, $errors['name'] ?? null, 'Your name') ?>
            <?php endif; ?>
            <?= consent_field($errors, $_POST, !$pending || ($pending['as'] ?? '') === 'account') ?>
            <button type="submit" class="btn">Agree and continue</button>
        </form>
        <?php if ($account): ?>
            <form method="post" action="<?= e(url('student/logout.php')) ?>" style="margin-top: 12px; text-align: center;">
                <?= csrf_field() ?>
                <button type="submit" class="link-btn">I do not agree: sign me out</button>
            </form>
        <?php endif; ?>
    </div>
    <?= entry_close() ?>
    <?= entry_foot() ?>
</body>
</html>
