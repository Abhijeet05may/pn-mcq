<?php
/**
 * The signed-in student's own details, their daily goal, and a new
 * password. Name, roll number and batch are set by staff and only
 * shown here.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
$studentId = Student::id();
if ($studentId === null) {
    redirect('student/select.php');
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'goal') {
        $goal = max(5, min(200, (int)($_POST['daily_goal'] ?? 20)));
        Db::update('students', ['daily_goal' => $goal], 'id = ?', [$studentId]);
        flash('Daily goal saved.');
        redirect('student/profile.php');
    }

    if ($action === 'ui') {
        ExamUi::setPreferred($studentId, (string)($_POST['preferred_ui'] ?? ''));
        flash('Default test screen saved.');
        redirect('student/profile.php');
    }

    if ($action === 'verify_email') {
        $email = (string)Db::value('SELECT email FROM students WHERE id = ?', [$studentId]);
        try {
            Otp::send('email', $email, 'verify');
            $_SESSION['otp_flow'] = ['purpose' => 'verify', 'channel' => 'email', 'target' => mb_strtolower(trim($email)),
                                     'data' => ['student_id' => $studentId]];
            redirect('student/verify.php');
        } catch (RuntimeException $e) {
            $errors[] = error_text($e);
        }
    }

    if ($action === 'unlink_google') {
        Db::update('students', ['google_sub' => null], 'id = ?', [$studentId]);
        flash('Google is no longer joined to your account. Sign in with your password or an email code.');
        redirect('student/profile.php');
    }

    if ($action === 'ai_language') {
        $lang = (string)($_POST['ai_language'] ?? '');
        Ai::setStudentLanguage($studentId, $lang === '' ? null : $lang);
        flash('AI teacher\'s language saved.');
        redirect('student/profile.php');
    }

    if ($action === 'password') {
        $current = (string)($_POST['current'] ?? '');
        $new     = (string)($_POST['new'] ?? '');
        $again   = (string)($_POST['again'] ?? '');
        $hash    = (string)Db::value('SELECT password_hash FROM students WHERE id = ?', [$studentId]);
        $pwError = null;
        try {
            Validate::password($new, $again);
        } catch (RuntimeException $e) {
            $pwError = $e->getMessage();
        }
        if (!password_verify($current, $hash)) {
            $errors[] = 'Your current password is not right.';
        } elseif ($pwError !== null) {
            $errors[] = $pwError;
        } else {
            Db::update('students', ['password_hash' => password_hash($new, PASSWORD_DEFAULT)], 'id = ?', [$studentId]);
            session_regenerate_id(true);
            flash('Password changed. Use the new one next time you sign in.');
            redirect('student/profile.php');
        }
    }
}

$me   = Db::one('SELECT s.*, b.name AS batch_name FROM students s LEFT JOIN batches b ON b.id = s.batch_id WHERE s.id = ?', [$studentId]);
$open = (int)Db::value("SELECT COUNT(*) FROM doubts WHERE student_id = ? AND status = 'answered' AND replied_at >= NOW() - INTERVAL 14 DAY", [$studentId]);

student_shell_start('Profile', '');
?>
<main class="s-main">
    <div class="s-head">
        <h1>Profile</h1>
        <p>Your details are kept by your institute. Ask them to correct anything that is wrong.</p>
    </div>

    <?php foreach ($errors as $err): ?>
        <div class="s-note bad"><?= e($err) ?></div>
    <?php endforeach; ?>

    <div class="s-cols even" style="display: grid; gap: 14px;">
        <section class="s-card">
            <h2>My details</h2>
            <ul class="s-list">
                <li><span class="s-small">Name</span><b><?= e($me['name']) ?></b></li>
                <li><span class="s-small">Roll number</span><b><?= e($me['roll_no']) ?></b></li>
                <li><span class="s-small">Batch</span><b><?= e($me['batch_name'] ?? '—') ?></b></li>
                <li><span class="s-small">Phone</span><b><?= e($me['phone'] ?: '—') ?></b></li>
                <li><span class="s-small">Email</span><b style="overflow-wrap: anywhere;"><?= e($me['email'] ?: '—') ?><?php if ($me['email']): ?>
                    <span class="s-small" style="font-weight: 400;"> · <?= !empty($me['email_verified_at']) ? 'confirmed' : 'not confirmed' ?></span><?php endif; ?></b></li>
            </ul>
            <?php if ($me['email'] && empty($me['email_verified_at']) && Mailer::configured()): ?>
                <form method="post" style="margin-top: 10px;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="verify_email">
                    <button type="submit" class="s-btn quiet sm">Confirm my email</button>
                    <p class="s-small" style="margin: 6px 0 0;">We send a code to it, to make sure it reaches you. Sign-in codes and password resets go to this address.</p>
                </form>
            <?php endif; ?>
            <?php if (Google::enabled()): ?>
                <div style="margin-top: 12px; display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                    <?php if (!empty($me['google_sub'])): ?>
                        <span class="s-small">Google is joined: you can sign in with it.</span>
                        <form method="post" style="margin: 0;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="unlink_google">
                            <button type="submit" class="s-btn quiet sm">Remove Google</button>
                        </form>
                    <?php else: ?>
                        <a class="s-btn quiet sm" href="<?= e(url('student/google.php?link=1')) ?>">Join my Google account</a>
                        <span class="s-small">Then sign in with one tap.</span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-top: 12px;">
                <a class="s-btn quiet sm" href="<?= e(url('student/progress.php')) ?>">My progress</a>
                <a class="s-btn quiet sm" href="<?= e(url('student/doubts.php')) ?>">My doubts<?= $open ? ' (' . $open . ' answered)' : '' ?></a>
            </div>
        </section>

        <div style="display: flex; flex-direction: column; gap: 14px;">
            <form method="post" class="s-card" style="display: flex; flex-direction: column; gap: 12px;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="goal">
                <h2 style="margin: 0;">Daily goal</h2>
                <div class="s-field">
                    <label for="goal">Questions a day</label>
                    <input type="number" id="goal" name="daily_goal" class="s-input" min="5" max="200" value="<?= (int)$me['daily_goal'] ?>">
                </div>
                <button type="submit" class="s-btn">Save goal</button>
            </form>

            <form method="post" class="s-card" style="display: flex; flex-direction: column; gap: 12px;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="ui">
                <h2 style="margin: 0;">Default test screen</h2>
                <?php $myUi = $me['preferred_ui'] ?? ExamUi::globalDefault(); ?>
                <div class="s-field">
                    <label for="preferred_ui">Open my tests in</label>
                    <select id="preferred_ui" name="preferred_ui" class="s-select">
                        <option value="modern" <?= $myUi === 'modern' ? 'selected' : '' ?>>Modern — phone-friendly, every answer saved at once</option>
                        <option value="exam_center" <?= $myUi === 'exam_center' ? 'selected' : '' ?>>Exam Center — the same screen as the real computer-based exam</option>
                    </select>
                </div>
                <p class="s-small" style="margin: 0;">You can still change it on a test's instructions page. Some tests allow only one screen.</p>
                <button type="submit" class="s-btn">Save</button>
            </form>

            <?php if (Ai::enabled()):
                $myLang = Ai::studentLanguage($studentId);
                $siteLang = Ai::LANGUAGE_NAMES[Ai::siteLanguage()]; ?>
                <form method="post" class="s-card" style="display: flex; flex-direction: column; gap: 12px;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="ai_language">
                    <h2 style="margin: 0;">AI teacher's language</h2>
                    <div class="s-field">
                        <label for="ai_language">Explain my answers and plan my week in</label>
                        <select id="ai_language" name="ai_language" class="s-select">
                            <option value="">The institute's choice (<?= e($siteLang) ?>)</option>
                            <?php foreach (Ai::studentLanguages() as $code => $name): ?>
                                <option value="<?= e($code) ?>" <?= $myLang === $code ? 'selected' : '' ?>><?= e($name) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <p class="s-small" style="margin: 0;">An answer the AI teacher has already written in your language opens at once and does not count against today's limit.</p>
                    <button type="submit" class="s-btn">Save</button>
                </form>
            <?php endif; ?>

            <form method="post" class="s-card" style="display: flex; flex-direction: column; gap: 12px;" autocomplete="off">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="password">
                <h2 style="margin: 0;">Change password</h2>
                <div class="s-field">
                    <label for="pw-cur">Current password</label>
                    <input type="password" id="pw-cur" name="current" class="s-input" required autocomplete="current-password">
                </div>
                <div class="s-field">
                    <label for="pw-new">New password (at least <?= Validate::PASSWORD_MIN ?> characters)</label>
                    <input type="password" id="pw-new" name="new" class="s-input" required minlength="<?= Validate::PASSWORD_MIN ?>" maxlength="<?= Validate::PASSWORD_MAX ?>" autocomplete="new-password" data-rule="password">
                </div>
                <div class="s-field">
                    <label for="pw-again">Confirm new password</label>
                    <input type="password" id="pw-again" name="again" class="s-input" required minlength="<?= Validate::PASSWORD_MIN ?>" maxlength="<?= Validate::PASSWORD_MAX ?>" autocomplete="new-password" data-rule="confirm">
                </div>
                <button type="submit" class="s-btn">Change password</button>
            </form>
        </div>
    </div>
</main>
<?php student_shell_end(); ?>
