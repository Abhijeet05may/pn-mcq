<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$allowedKeys = [
    'institute_name',
    'show_result_to_student',
    'show_solutions_after',
    'practice_default_count',
    'practice_default_min'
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

<div class="panel" style="max-width: 600px;">
    <div class="panel-head">Application Settings</div>
    <div class="panel-body">
        <form method="post" action="settings.php">
            <?= csrf_field() ?>
            
            <div class="form-group">
                <label class="form-label">Institute Name</label>
                <div style="font-size: 13px; color: var(--text-muted); margin-bottom: 4px;">Shown on the printable score sheet.</div>
                <input type="text" name="institute_name" value="<?= e($settings['institute_name'] ?? 'Physics Navigator') ?>" class="form-control" required>
            </div>
            
            <div class="form-group">
                <label class="form-label">Show Result to Student</label>
                <div style="font-size: 13px; color: var(--text-muted); margin-bottom: 4px;">Whether a student sees their score at all immediately after submitting.</div>
                <select name="show_result_to_student" class="form-control">
                    <option value="1" <?= ($settings['show_result_to_student'] ?? '1') === '1' ? 'selected' : '' ?>>Yes, show results</option>
                    <option value="0" <?= ($settings['show_result_to_student'] ?? '1') === '0' ? 'selected' : '' ?>>No, hide results</option>
                </select>
            </div>
            
            <div class="form-group">
                <label class="form-label">Show Solutions After Test</label>
                <div style="font-size: 13px; color: var(--text-muted); margin-bottom: 4px;">Whether the detailed review shows the written solutions and figures.</div>
                <select name="show_solutions_after" class="form-control">
                    <option value="1" <?= ($settings['show_solutions_after'] ?? '1') === '1' ? 'selected' : '' ?>>Yes, show solutions</option>
                    <option value="0" <?= ($settings['show_solutions_after'] ?? '1') === '0' ? 'selected' : '' ?>>No, hide solutions</option>
                </select>
            </div>
            
            <div class="form-group">
                <label class="form-label">Default Practice Questions</label>
                <div style="font-size: 13px; color: var(--text-muted); margin-bottom: 4px;">Default number of questions in an auto-generated Chapter Practice paper.</div>
                <input type="number" name="practice_default_count" value="<?= (int)($settings['practice_default_count'] ?? 25) ?>" class="form-control" min="1" required>
            </div>
            
            <div class="form-group">
                <label class="form-label">Default Practice Duration (mins)</label>
                <div style="font-size: 13px; color: var(--text-muted); margin-bottom: 4px;">Default time limit for Chapter Practice papers.</div>
                <input type="number" name="practice_default_min" value="<?= (int)($settings['practice_default_min'] ?? 60) ?>" class="form-control" min="1" required>
            </div>
            
            <div style="margin-top: var(--space-5);">
                <button type="submit" class="btn btn-primary">Save Settings</button>
            </div>
        </form>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
