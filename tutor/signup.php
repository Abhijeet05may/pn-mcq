<?php
/**
 * Making a teacher user's account (lib/Tutor.php, migration 063), after the
 * code sent to the email was right (tutor/login.php leaves the proven email
 * in $_SESSION['tutor_new'], never in the form). Name, the institute printed
 * on their papers, and agreeing to the Privacy Policy and the Terms.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/entry_shell.php';

if (!Tutor::on()) {
    http_response_code(404);
    exit('Not available.');
}
$new = $_SESSION['tutor_new'] ?? null;
if (!$new || time() - (int)$new['at'] > 1800) {
    unset($_SESSION['tutor_new']);
    redirect('tutor/login.php');
}
$email = (string)$new['email'];
$form = ['name' => (string)($new['name'] ?? ''), 'institute_name' => '', 'phone' => '', 'about' => ''];
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form = array_merge($form, array_intersect_key($_POST, $form));
    try {
        $id = Tutor::create($email, $form + ['consent' => !empty($_POST['consent']), 'google_sub' => (string)($new['google_sub'] ?? '')]);
        unset($_SESSION['tutor_new']);
        Tutor::signIn($id, 'signup');
        // The free trial, while the super admin has one set (TutorShop::startTrial()).
        $trial = TutorShop::startTrial($id);
        flash($trial ? 'Your teacher account is ready. Your free trial runs until ' . date('j M Y', (int)strtotime((string)$trial['ends_on'])) . '.' : 'Your teacher account is ready.');
        redirect('tutor/index.php');
    } catch (RuntimeException | InvalidArgumentException $e) {
        $error = error_text($e);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Teacher account - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-entry.css')) ?>">
    <?= entry_head() ?>
</head>
<body class="s-themed">
    <?= entry_top() ?>
    <?= entry_open('teacher') ?>
    <div class="card">
        <div class="header-logo">
            <h1>Your teacher account</h1>
            <p>For <b><?= e($email) ?></b>. You sign in with a code sent to this email each time<?= !empty($new['google_sub']) ? ', or with Google' : '' ?>.</p>
        </div>
        <?php if ($error !== null): ?>
            <div class="notice notice-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>
        <form method="post" action="">
            <?= csrf_field() ?>
            <div class="form-group">
                <input type="text" name="name" id="t-name" class="form-control" required maxlength="80" placeholder=" " data-rule="name" value="<?= e((string)$form['name']) ?>">
                <label for="t-name" class="form-label">Your name</label>
            </div>
            <div class="form-group">
                <input type="text" name="institute_name" id="t-inst" class="form-control" maxlength="160" placeholder=" " value="<?= e((string)$form['institute_name']) ?>">
                <label for="t-inst" class="form-label">Your institute or school (printed on your papers)</label>
            </div>
            <div class="form-group">
                <input type="tel" name="phone" id="t-phone" class="form-control" maxlength="10" inputmode="numeric" placeholder=" " data-rule="mobile" value="<?= e((string)$form['phone']) ?>">
                <label for="t-phone" class="form-label">Mobile (optional)</label>
            </div>
            <div class="form-group">
                <input type="text" name="about" id="t-about" class="form-control" maxlength="500" placeholder=" " value="<?= e((string)$form['about']) ?>">
                <label for="t-about" class="form-label">What you teach (optional), e.g. Physics, Class 11 and 12</label>
            </div>
            <label class="check-row" style="display: flex; gap: 8px; align-items: flex-start; margin: 8px 0 14px;">
                <input type="checkbox" name="consent" value="1" required>
                <span>I have read the <a href="<?= e(url('privacy.php')) ?>" target="_blank" rel="noopener">Privacy Policy</a> and the <a href="<?= e(url('terms.php')) ?>" target="_blank" rel="noopener">Terms</a>, and I agree to them. I am 18 or over.</span>
            </label>
            <button type="submit" class="btn">Make my account</button>
        </form>
    </div>
    <?= entry_close() ?>
    <?= entry_foot() ?>
</body>
</html>
