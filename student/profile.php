<?php
/**
 * The signed-in student's own details, their daily goal, and a new
 * password. Name, roll number and batch are set by staff and only
 * shown here.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/form_fields.php';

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
        redirect('student/profile.php#study');
    }

    if ($action === 'ui') {
        ExamUi::setPreferred($studentId, (string)($_POST['preferred_ui'] ?? ''));
        flash('Default test screen saved.');
        redirect('student/profile.php#study');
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

    // ---- my data (DPDP Act: summary, correction, erasure) --------------
    if ($action === 'details') {
        try {
            MyData::update($studentId, (string)($_POST['name'] ?? ''), (string)($_POST['phone'] ?? ''));
            Student::refresh();
            flash('Your details are saved.');
            redirect('student/profile.php#details');
        } catch (RuntimeException $e) {
            $errors[] = error_text($e);
        }
    }

    // Address, school and class: the student corrects them (lib/StudentRecord.php, migration 068).
    if ($action === 'record') {
        try {
            StudentRecord::selfUpdate($studentId, $_POST);
            flash('Your details are saved.');
            redirect('student/profile.php#details');
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    }

    if ($action === 'download') {
        $data = MyData::export($studentId);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="my-data-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)$data['account']['roll_no']) . '.json"');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($action === 'erase') {
        if (trim((string)($_POST['confirm'] ?? '')) !== 'DELETE' || empty($_POST['understood'])) {
            $errors[] = 'To delete your account, tick the box and type DELETE in capitals.';
        } else {
            MyData::erase($studentId);
            Student::logout();
            flash('Your account is deleted. Your name, email and mobile are gone; your marks stay without a name.');
            redirect(Student::loginMode() === Student::LOGIN_OFF ? 'student/info.php' : 'student/login.php');
        }
    }

    if ($action === 'unlink_google') {
        Db::update('students', ['google_sub' => null], 'id = ?', [$studentId]);
        flash('Google is no longer joined to your account. Sign in with your password or an email code.');
        redirect('student/profile.php#details');
    }

    // The optional emails, switched by the same stop list the email's own link uses.
    if ($action === 'emails') {
        $email = (string)Db::value('SELECT email FROM students WHERE id = ?', [$studentId]);
        if ($email !== '') {
            $on = (array)($_POST['mail'] ?? []);
            Notify::resume($email, Notify::ALL);
            foreach (Notify::KINDS as $kind => $k) {
                if ($k['student']) {
                    in_array($kind, $on, true) ? Notify::resume($email, $kind) : Notify::stop($email, $kind);
                }
            }
            flash('Email choices saved.');
        }
        redirect('student/profile.php#emails');
    }

    if ($action === 'ai_language') {
        $lang = (string)($_POST['ai_language'] ?? '');
        Ai::setStudentLanguage($studentId, $lang === '' ? null : $lang);
        flash('AI teacher\'s language saved.');
        redirect('student/profile.php#study');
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
            Access::regenerate();
            // A new password is often a sign the old one leaked: every other device signs in again.
            $out = Access::revokeAll($studentId, true);
            flash('Password changed. Use the new one next time you sign in.' . ($out ? ' Your other ' . ($out === 1 ? 'device was' : $out . ' devices were') . ' signed out.' : ''));
            redirect('student/profile.php#password');
        }
    }

    // A parent who may follow this student (lib/Guardian.php, migration 084): added or taken off by them.
    if ($action === 'parent_add' && Guardian::on()) {
        try {
            Guardian::studentAdd($studentId, $_POST);
            flash('Parent added. We have emailed them how to sign in; they see nothing until they confirm.');
            redirect('student/profile.php#parent');
        } catch (RuntimeException $e) {
            $errors[] = error_text($e);
        }
    }
    if ($action === 'parent_remove' && Guardian::on()) {
        try {
            Guardian::studentRemove($studentId, (int)($_POST['parent_id'] ?? 0));
            flash('That parent is taken off. They no longer see your tests and results.');
            redirect('student/profile.php#parent');
        } catch (RuntimeException $e) {
            $errors[] = error_text($e);
        }
    }

    // Devices: only this account's, and never the browser asking (it has Sign out).
    if ($action === 'device_out') {
        $dev = (int)($_POST['device'] ?? 0);
        $mine = array_column(array_filter(Access::devices($studentId), static fn($d) => !$d['this']), 'id');
        flash(in_array($dev, array_map('intval', $mine), true) && Access::revoke($studentId, $dev)
            ? 'That device is signed out. It finds out on its next page.'
            : 'That device was already signed out.');
        redirect('student/profile.php#devices');
    }
    if ($action === 'devices_others') {
        $out = Access::revokeAll($studentId, true);
        flash($out ? 'Signed out of ' . $out . ' other ' . ($out === 1 ? 'device' : 'devices') . '.' : 'No other device was signed in.');
        redirect('student/profile.php#devices');
    }
}

// The tab to open when a form came back with an error; otherwise the address's #tab, else My details.
$openTab = match ($_POST['action'] ?? '') { 'password' => 'password', 'erase' => 'data', 'parent_add', 'parent_remove' => 'parent', default => 'details' };
$parentTab = Guardian::on() && Guardian::confirmReady();

$me   = Db::one('SELECT s.*, b.name AS batch_name FROM students s LEFT JOIN batches b ON b.id = s.batch_id WHERE s.id = ?', [$studentId]);
$open = (int)Db::value("SELECT COUNT(*) FROM doubts WHERE student_id = ? AND status = 'answered' AND replied_at >= NOW() - INTERVAL 14 DAY", [$studentId]);

student_shell_start('Profile', 'profile');
?>
<main class="s-main">
    <div class="s-head">
        <h1>Profile</h1>
        <p>Your details, your settings, and your data: change, download or delete it here.</p>
    </div>

    <?php foreach ($errors as $err): ?>
        <div class="s-note bad"><?= e($err) ?></div>
    <?php endforeach; ?>

<?php $isUser = Student::type($me) === Student::TYPE_USER; ?>
    <nav class="s-tabs pf-tabs" role="tablist" aria-label="Profile sections" id="pf-tabs">
        <a role="tab" href="#details" data-tab="details">My details</a>
        <?php if ($isUser): ?><a role="tab" href="#plan" data-tab="plan">My plan</a><?php endif; ?>
        <a role="tab" href="#study" data-tab="study">Study</a>
        <?php if ($me['email']): ?><a role="tab" href="#emails" data-tab="emails">Emails</a><?php endif; ?>
        <a role="tab" href="#password" data-tab="password">Password</a>
        <a role="tab" href="#devices" data-tab="devices">Devices</a>
        <?php if ($parentTab): ?><a role="tab" href="#parent" data-tab="parent">Parent</a><?php endif; ?>
        <a role="tab" href="#data" data-tab="data">My data</a>
    </nav>

    <section class="pf-panel pf-two" id="pf-details" role="tabpanel" aria-label="My details">
        <section class="s-card">
            <h2>My details</h2>
            <ul class="s-list">
                <li><span class="s-small">Name</span><b><?= e($me['name']) ?></b></li>
                <?php if (Student::showsRoll($me)): ?>
                    <li><span class="s-small">Roll number</span><b><?= e($me['roll_no']) ?></b></li>
                <?php else: ?>
                    <li><span class="s-small">Sign in with</span><b>Email<?= !empty($me['google_sub']) ? ' or Google' : '' ?></b></li>
                <?php endif; ?>
                <li><span class="s-small">Account</span><b><?= e(Student::type($me) === Student::TYPE_STUDENT ? 'Institute student' : 'Personal account') ?></b></li>
                <li><span class="s-small">Batch</span><b><?= e(Batch::namesOf($studentId) ?: '—') ?></b></li>
                <li><span class="s-small">Phone</span><b><?= e($me['phone'] ?: '—') ?></b></li>
                <li><span class="s-small">Email</span><b style="overflow-wrap: anywhere;"><?= e($me['email'] ?: '—') ?><?php if ($me['email']): ?>
                    <span class="s-small" style="font-weight: 400;"> · <?= !empty($me['email_verified_at']) ? 'confirmed' : 'not confirmed' ?></span><?php endif; ?></b></li>
                <?php $rec = StudentRecord::of($studentId);
                if ($rec['admission_no']): ?><li><span class="s-small">Admission</span><b><?= e((string)$rec['admission_no']) ?><?= $rec['admitted_on'] ? ', ' . e(date('j M Y', (int)strtotime((string)$rec['admitted_on']))) : '' ?></b></li><?php endif; ?>
                <?php if ($rec['dob']): ?><li><span class="s-small">Date of birth</span><b><?= e(date('j M Y', (int)strtotime((string)$rec['dob']))) ?></b></li><?php endif; ?>
                <?php if ($rec['emergency_phone']): ?><li><span class="s-small">Emergency contact</span><b><?= e(implode(' · ', array_filter([(string)$rec['emergency_name'], (string)$rec['emergency_relation'], (string)$rec['emergency_phone']]))) ?></b></li><?php endif; ?>
                <?php if ($rec['photo']): ?><li><span class="s-small">Photo</span><img src="<?= e(url('student/photo.php')) ?>" alt="Your photo" style="width: 64px; height: 80px; object-fit: cover; border-radius: 8px;"></li><?php endif; ?>
                <?php foreach (StudentDocs::of($studentId) as $doc): ?>
                    <li><span class="s-small"><?= e(StudentDocs::KINDS[$doc['kind']] ?? 'Document') ?></span><b><a href="<?= e(url('student/document.php?id=' . (int)$doc['id'])) ?>" target="_blank" rel="noopener"><?= e((string)$doc['title']) ?></a><?= $doc['verified_at'] ? ' <span class="s-small" style="font-weight: 400;">· checked</span>' : '' ?></b></li>
                <?php endforeach; ?>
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
                <?php if (Features::on('progress')): ?><a class="s-btn quiet sm" href="<?= e(url('student/progress.php')) ?>">My progress</a><?php endif; ?>
                <?php if (Features::on('doubts')): ?><a class="s-btn quiet sm" href="<?= e(url('student/doubts.php')) ?>">My doubts<?= $open ? ' (' . $open . ' answered)' : '' ?></a><?php endif; ?>
            </div>
        </section>
            <form method="post" class="s-card" style="display: flex; flex-direction: column; gap: 12px;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="details">
                <h2 style="margin: 0;">Correct my details</h2>
                <div class="s-field">
                    <label for="my-name">Name</label>
                    <input type="text" id="my-name" name="name" class="s-input" required maxlength="<?= Validate::NAME_MAX ?>"
                           autocomplete="name" data-rule="name" value="<?= e($me['name']) ?>">
                </div>
                <div class="s-field">
                    <label for="my-phone">Mobile number (optional)</label>
                    <input type="tel" id="my-phone" name="phone" class="s-input" maxlength="10" inputmode="numeric" pattern="[6-9][0-9]{9}"
                           autocomplete="tel-national" data-rule="phone" value="<?= e(preg_match('/^\d{10}$/', (string)$me['phone']) ? $me['phone'] : '') ?>">
                </div>
                <p class="s-small" style="margin: 0;"><?= Student::showsRoll($me) ? 'Roll number and batch are set by your institute. To change your email, write to them.' : 'To change your email, write to the institute.' ?></p>
                <button type="submit" class="s-btn">Save</button>
            </form>
            <?php if (StudentRecord::ready() && Student::type($me) === Student::TYPE_STUDENT): ?>
                <form method="post" class="s-card" style="display: flex; flex-direction: column; gap: 12px;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="record">
                    <h2 style="margin: 0;">Address and school</h2>
                    <div class="s-field">
                        <label for="my-addr">Address</label>
                        <input type="text" id="my-addr" name="address" class="s-input" maxlength="300" autocomplete="street-address" value="<?= e((string)($rec['address'] ?? '')) ?>">
                    </div>
                    <div class="s-field">
                        <label for="my-school">School</label>
                        <input type="text" id="my-school" name="school" class="s-input" maxlength="160" value="<?= e((string)($rec['school'] ?? '')) ?>">
                    </div>
                    <div class="s-field">
                        <label for="my-class">Class</label>
                        <input type="text" id="my-class" name="class_level" class="s-input" maxlength="40" value="<?= e((string)($rec['class_level'] ?? '')) ?>" placeholder="Class 11">
                    </div>
                    <p class="s-small" style="margin: 0;">Date of birth, admission number, emergency contact and photo are kept by your institute; ask them to change these.</p>
                    <button type="submit" class="s-btn">Save</button>
                </form>
            <?php endif; ?>
    </section>

    <?php if ($isUser): ?>
    <section class="pf-panel pf-one" id="pf-plan" role="tabpanel" aria-label="My plan">
            <?php if (Student::type($me) === Student::TYPE_USER):
                $myPlan = Plans::active($studentId);
                $myHistory = Plans::history($studentId); ?>
                <section class="s-card" id="my-plan" style="display: flex; flex-direction: column; gap: 10px;">
                    <h2 style="margin: 0;">My plan</h2>
                    <p style="margin: 0;"><?= $myPlan
                        ? '<strong>' . e($myPlan['plan_name']) . '</strong> until ' . e(fmt_datetime($myPlan['ends_at'])) . '.'
                        : 'Free account: ' . e(Access::value('tests') === null ? 'unlimited tests' : Access::value('tests') . ' test' . (Access::value('tests') === 1 ? '' : 's') . ' a day') . '.' ?></p>
                    <?php if (Plans::all(true)): ?>
                        <a class="s-btn<?= $myPlan ? ' quiet' : '' ?>" href="<?= e(url('student/plans.php')) ?>"><?= $myPlan ? 'See plans' : 'See plans and prices' ?></a>
                    <?php endif; ?>
                    <?php if ($myHistory): ?>
                        <details>
                            <summary class="s-small" style="cursor: pointer;">Plans I have had</summary>
                            <ul class="s-small" style="margin: 8px 0 0; padding-left: 18px; display: grid; gap: 4px;">
                                <?php foreach ($myHistory as $h): ?>
                                    <li><?= e($h['plan_name']) ?>: <?= e(date('j M Y', strtotime((string)$h['starts_at']))) ?> to <?= e(date('j M Y', strtotime((string)$h['ends_at']))) ?><?= (int)$h['amount_paise'] ? ' · ' . e(Plans::money((int)$h['amount_paise'])) : '' ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="pf-panel pf-two" id="pf-study" role="tabpanel" aria-label="Study">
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
            <?php if (Ai::forStudent($studentId)):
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
    </section>

    <?php if ($me['email']): ?>
    <section class="pf-panel pf-one" id="pf-emails" role="tabpanel" aria-label="Emails">
            <?php if ($me['email']): ?>
                <form method="post" class="s-card" style="display: flex; flex-direction: column; gap: 12px;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="emails">
                    <h2 style="margin: 0;">Emails</h2>
                    <p class="s-small" style="margin: 0;">Send me an email when:</p>
                    <div class="s-switches">
                    <?php foreach (Notify::KINDS as $kind => $k): if (!$k['student']) continue; ?>
                        <label class="s-switch">
                            <input type="checkbox" role="switch" name="mail[]" value="<?= e($kind) ?>" <?= Notify::stopped((string)$me['email'], $kind) ? '' : 'checked' ?>>
                            <span><?= e($k['label']) ?></span>
                            <span class="s-switch-track" aria-hidden="true"></span>
                        </label>
                    <?php endforeach; ?>
                    </div>
                    <p class="s-small" style="margin: 0;">Sign-in codes and answers to your own requests are always sent.</p>
                    <button type="submit" class="s-btn">Save</button>
                </form>
            <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="pf-panel pf-one" id="pf-password" role="tabpanel" aria-label="Password">
            <form method="post" class="s-card" style="display: flex; flex-direction: column; gap: 12px;" autocomplete="off">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="password">
                <h2 style="margin: 0;">Change password</h2>
                <div class="s-field">
                    <label for="pw-cur">Current password</label>
                    <div class="s-pw"><input type="password" id="pw-cur" name="current" class="s-input" required autocomplete="current-password"><?= ff_eye('pw-cur') ?></div>
                </div>
                <div class="s-field">
                    <label for="pw-new">New password (at least <?= Validate::PASSWORD_MIN ?> characters)</label>
                    <div class="s-pw"><input type="password" id="pw-new" name="new" class="s-input" required minlength="<?= Validate::PASSWORD_MIN ?>" maxlength="<?= Validate::PASSWORD_MAX ?>" autocomplete="new-password" data-rule="password"><?= ff_eye('pw-new') ?></div>
                </div>
                <div class="s-field">
                    <label for="pw-again">Confirm new password</label>
                    <div class="s-pw"><input type="password" id="pw-again" name="again" class="s-input" required minlength="<?= Validate::PASSWORD_MIN ?>" maxlength="<?= Validate::PASSWORD_MAX ?>" autocomplete="new-password" data-rule="confirm"><?= ff_eye('pw-again') ?></div>
                </div>
                <button type="submit" class="s-btn">Change password</button>
            </form>
    </section>

<?php require __DIR__ . '/../includes/profile_devices.php'; ?>
<?php if ($parentTab) { require __DIR__ . '/../includes/profile_parent.php'; } ?>

    <section class="pf-panel pf-one" id="pf-data" role="tabpanel" aria-label="My data">
            <section class="s-card" id="my-data" style="display: flex; flex-direction: column; gap: 12px;">
                <h2 style="margin: 0;">My data</h2>
                <p class="s-small" style="margin: 0;">Your rights under the Digital Personal Data Protection Act. See the
                    <a href="<?= e(url('privacy.php')) ?>">Privacy Policy</a>.</p>
                <form method="post" style="margin: 0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="download">
                    <button type="submit" class="s-btn quiet">Download my data</button>
                    <p class="s-small" style="margin: 6px 0 0;">Your account, agreements, sign-ins, tests with your answers, doubts and notebook, as one file.</p>
                </form>
                <details>
                    <summary style="cursor: pointer; font-weight: 600; color: var(--s-danger);">Delete my account</summary>
                    <form method="post" style="display: flex; flex-direction: column; gap: 10px; margin-top: 10px;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="erase">
                        <p class="s-small" style="margin: 0;">This cannot be undone. Your name, roll number, email and mobile, your doubts, notebook and sign-in records are deleted, and your agreement is withdrawn. Your marks stay without a name, so other students' ranks do not change. Download your data first if you want a copy.</p>
                        <label style="display: flex; gap: 8px; align-items: flex-start; font-size: 14px;">
                            <input type="checkbox" name="understood" value="1" required style="margin-top: 3px;"> I understand that this cannot be undone.
                        </label>
                        <div class="s-field">
                            <label for="erase-confirm">Type DELETE to confirm</label>
                            <input type="text" id="erase-confirm" name="confirm" class="s-input" required autocomplete="off" autocapitalize="characters" spellcheck="false">
                        </div>
                        <button type="submit" class="s-btn danger">Delete my account</button>
                    </form>
                </details>
            </section>
    </section>

    <script>
        // One section at a time; the address's #name picks it, so a save comes back to its own tab.
        // Without script every section shows, one under the other, and the tabs jump to them.
        (function () {
            var tabs = Array.prototype.slice.call(document.querySelectorAll('#pf-tabs [data-tab]'));
            var names = tabs.map(function (t) { return t.getAttribute('data-tab'); });
            var fallback = <?= json_encode($errors ? $openTab : 'details') ?>;
            function show(name, focus) {
                if (names.indexOf(name) === -1) name = names.indexOf(fallback) !== -1 ? fallback : names[0];
                tabs.forEach(function (t) {
                    var on = t.getAttribute('data-tab') === name;
                    t.setAttribute('aria-selected', String(on));
                    document.getElementById('pf-' + t.getAttribute('data-tab')).classList.toggle('is-on', on);
                    if (on && focus) t.focus();
                    // On a phone the chosen tab may sit beyond the edge of the row.
                    if (on && t.parentNode.scrollWidth > t.parentNode.clientWidth) {
                        t.parentNode.scrollLeft = t.offsetLeft - t.parentNode.offsetLeft - 16;
                    }
                });
                document.documentElement.classList.add('pf-tabbed');
            }
            tabs.forEach(function (t) {
                t.addEventListener('click', function (ev) {
                    ev.preventDefault();
                    history.replaceState(null, '', '#' + t.getAttribute('data-tab'));
                    show(t.getAttribute('data-tab'));
                });
            });
            window.addEventListener('hashchange', function () { show(location.hash.slice(1)); });
            show(location.hash.slice(1) || <?= json_encode($errors ? $openTab : '') ?>);
        })();
    </script>
</main>
<?php student_shell_end(); ?>
