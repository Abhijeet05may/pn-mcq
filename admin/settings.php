<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

// The institute's name is not here: it belongs to the super admin,
// with the logo and the rest of what every visitor sees.
$allowedKeys = [
    'show_result_to_student',
    'show_solutions_after',
    'leaderboard_enabled',
];
// "Required" turns every guest away at once, so how students get in is
// the super admin's to change. An admin's form does not show it, and a
// posted value from one is ignored here.
if (Auth::isSuper()) {
    $allowedKeys[] = 'student_login';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    try {
        Db::pdo()->beginTransaction();
        
        foreach ($allowedKeys as $key) {
            if (isset($_POST[$key])) {
                $val = trim((string)$_POST[$key]);
                Db::run(
                    'INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
                    [$key, $val]
                );
            }
        }

        Db::pdo()->commit();
        flash('Settings saved successfully.', 'success');
        redirect('admin/settings.php');
    } catch (Exception $e) {
        Db::pdo()->rollBack();
        flash('Error saving settings.', 'error');
    }
}

// Read current settings
$rows = Db::all("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('" . implode("','", $allowedKeys) . "')");
$settings = [];
foreach ($rows as $r) {
    $settings[$r['setting_key']] = $r['setting_value'];
}

$pageTitle = 'Settings';
$area = AREA_ADMIN;
$navKey = 'settings';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
    <div class="panel-head">Application Settings</div>
    <div class="panel-body">
        <form method="post" action="settings.php">
            <?= csrf_field() ?>
            
            <div class="form-group">
                <label class="form-label" for="show_result_to_student">Show Result to Student</label>
                <select id="show_result_to_student" name="show_result_to_student" class="form-control">
                    <option value="1" <?= ($settings['show_result_to_student'] ?? '1') === '1' ? 'selected' : '' ?>>Yes, show results</option>
                    <option value="0" <?= ($settings['show_result_to_student'] ?? '1') === '0' ? 'selected' : '' ?>>No, hide results</option>
                </select>
                <p class="hint">Whether a student sees their score at all immediately after submitting.</p>
            </div>
            
            <div class="form-group">
                <label class="form-label" for="show_solutions_after">Show Solutions After Test</label>
                <select id="show_solutions_after" name="show_solutions_after" class="form-control">
                    <option value="1" <?= ($settings['show_solutions_after'] ?? '1') === '1' ? 'selected' : '' ?>>Yes, show solutions</option>
                    <option value="0" <?= ($settings['show_solutions_after'] ?? '1') === '0' ? 'selected' : '' ?>>No, hide solutions</option>
                </select>
                <p class="hint">Whether the detailed review shows the written solutions and figures.</p>
            </div>
            
            <?php if (Auth::isSuper()): ?>
            <div class="form-group">
                <label class="form-label" for="student_login">Student sign-in <span class="pill pill-warn">Super admin</span></label>
                <?php $sl = $settings['student_login'] ?? 'optional'; ?>
                <select id="student_login" name="student_login" class="form-control">
                    <option value="off" <?= $sl === 'off' ? 'selected' : '' ?>>Off — students type their name and phone, as before</option>
                    <option value="optional" <?= $sl === 'optional' ? 'selected' : '' ?>>Optional — sign in with a roll number, or continue as a guest</option>
                    <option value="required" <?= $sl === 'required' ? 'selected' : '' ?>>Required — only students with an account can take tests</option>
                </select>
                <p class="hint">Accounts are added under Students. Before choosing Required, make sure every student has one: anyone without an account is turned away, and a guest part-way through a test loses it.</p>
            </div>
            <?php endif; ?>

            <div class="form-group">
                <label class="form-label" for="leaderboard_enabled">Leaderboard on mock results</label>
                <select id="leaderboard_enabled" name="leaderboard_enabled" class="form-control">
                    <option value="1" <?= ($settings['leaderboard_enabled'] ?? '1') === '1' ? 'selected' : '' ?>>Show the top 10 of the student's batch</option>
                    <option value="0" <?= ($settings['leaderboard_enabled'] ?? '1') === '0' ? 'selected' : '' ?>>Hide it</option>
                </select>
                <p class="hint">Signed-in students only, names only, best score per student. Rank and percentile on the result page stay either way.</p>
            </div>

            <?php /* Practice length and duration are not here on purpose:
                     they belong to the practice pattern, under Marking.
                     Two boxes on this page used to offer them and were
                     read by nothing. */ ?>
            <div class="row">
                <button type="submit" class="btn btn-primary">Save Settings</button>
            </div>
        </form>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
