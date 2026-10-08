<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$allowedKeys = [
    'institute_name',
    'show_result_to_student',
    'show_solutions_after',
];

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
                <label class="form-label" for="institute_name">Institute Name</label>
                <input type="text" id="institute_name" name="institute_name" value="<?= e($settings['institute_name'] ?? 'Physics Navigator') ?>" class="form-control" required>
                <p class="hint">Shown on the printable score sheet.</p>
            </div>
            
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
