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
    'exam_ui_default',
    'exam_ui_strict_save',
    'exam_ui_keypad_only',
    'exam_ui_show_confidence',
];
// The test-screen settings are read by the student's screen as they
// stand, so only a listed value is stored.
$choices = [
    'exam_ui_default'         => ExamUi::MODES,
    'exam_ui_strict_save'     => ['0', '1'],
    'exam_ui_keypad_only'     => ['0', '1'],
    'exam_ui_show_confidence' => ['0', '1'],
];
// "Required" turns every guest away at once, so how students get in is
// the super admin's to change. An admin's form does not show it, and a
// posted value from one is ignored here.
if (Auth::isSuper()) {
    $allowedKeys[] = 'student_login';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'exam_banks') {
    csrf_check();
    ExamBank::save((array)($_POST['exam_banks'] ?? []));
    flash('Saved. Students now see these chapters under each exam.', 'success');
    redirect('admin/settings.php#exam-banks');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    try {
        Db::pdo()->beginTransaction();
        
        foreach ($allowedKeys as $key) {
            if (isset($_POST[$key])) {
                $val = trim((string)$_POST[$key]);
                if (isset($choices[$key]) && !in_array($val, $choices[$key], true)) {
                    continue;
                }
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

            <div class="section-head"><h3>Test screen</h3></div>
            <div class="form-group">
                <label class="form-label" for="exam_ui_default">Default test screen</label>
                <?php $ud = $settings['exam_ui_default'] ?? 'modern'; ?>
                <select id="exam_ui_default" name="exam_ui_default" class="form-control">
                    <option value="modern" <?= $ud === 'modern' ? 'selected' : '' ?>>Modern — phone-friendly, every answer saved at once</option>
                    <option value="exam_center" <?= $ud === 'exam_center' ? 'selected' : '' ?>>Exam Center — the computer-based exam's own screen</option>
                </select>
                <p class="hint">Preselected when neither the student nor the test says otherwise. Each test can allow one screen or both under Marking, and students can pick their own on the instructions page.</p>
            </div>

            <div class="form-group">
                <label class="form-label" for="exam_ui_strict_save">Saving on the Exam Center screen</label>
                <?php $ss = $settings['exam_ui_strict_save'] ?? '1'; ?>
                <select id="exam_ui_strict_save" name="exam_ui_strict_save" class="form-control">
                    <option value="1" <?= $ss === '1' ? 'selected' : '' ?>>As in the real exam — only Save &amp; Next and Mark for Review &amp; Next save</option>
                    <option value="0" <?= $ss === '0' ? 'selected' : '' ?>>Save every choice at once, as on the Modern screen</option>
                </select>
                <p class="hint">With the exam's rule, a choice the student never saved is not counted, even when time runs out. The instructions page tells students so.</p>
            </div>

            <div class="form-group">
                <label class="form-label" for="exam_ui_keypad_only">Numerical answers on the Exam Center screen</label>
                <?php $kp = $settings['exam_ui_keypad_only'] ?? '0'; ?>
                <select id="exam_ui_keypad_only" name="exam_ui_keypad_only" class="form-control">
                    <option value="0" <?= $kp === '0' ? 'selected' : '' ?>>On-screen keypad or the keyboard</option>
                    <option value="1" <?= $kp === '1' ? 'selected' : '' ?>>On-screen keypad only, as in the real exam</option>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label" for="exam_ui_show_confidence">"How sure?" tags on the Exam Center screen</label>
                <?php $sc = $settings['exam_ui_show_confidence'] ?? '0'; ?>
                <select id="exam_ui_show_confidence" name="exam_ui_show_confidence" class="form-control">
                    <option value="0" <?= $sc === '0' ? 'selected' : '' ?>>Hide them, as the real exam has none</option>
                    <option value="1" <?= $sc === '1' ? 'selected' : '' ?>>Show Sure / 50-50 / Guess under each question</option>
                </select>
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

<?php
$bankMap = ExamBank::map();
$bankSizes = [];
foreach (Db::all('SELECT c.category, COUNT(DISTINCT c.id) AS ch, COUNT(q.id) AS q FROM chapters c
                    LEFT JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1 WHERE c.is_visible = 1 GROUP BY c.category') as $r) {
    $bankSizes[$r['category']] = $r;
}
?>
<div class="panel" id="exam-banks">
    <div class="panel-head">Questions offered under each exam</div>
    <div class="panel-body">
        <p>Each chapter belongs to one exam in the question bank. Here an exam can also offer the chapters of other exams, without copying anything: what is added to or corrected in those chapters shows under every exam that offers them. A paper is still marked with the exam the student chose.</p>
        <form method="post" action="settings.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="exam_banks">
            <table class="table">
                <thead><tr><th>Exam</th><th>Its own chapters</th><th>Also offers the chapters of</th></tr></thead>
                <tbody>
                <?php foreach (Course::names() as $exam): $own = $bankSizes[$exam] ?? null; ?>
                    <tr>
                        <td><strong><?= e($exam) ?></strong></td>
                        <td class="hint"><?= $own ? (int)$own['ch'] . ' chapters, ' . number_format((int)$own['q']) . ' questions' : 'none yet' ?></td>
                        <td>
                            <?php foreach (Course::names() as $other): if ($other === $exam) continue; ?>
                                <label style="display: inline-flex; gap: 6px; align-items: center; margin: 0 14px 4px 0; font-weight: 400;">
                                    <input type="checkbox" name="exam_banks[<?= e($exam) ?>][]" value="<?= e($other) ?>" <?= in_array($other, $bankMap[$exam] ?? [], true) ? 'checked' : '' ?>>
                                    <?= e($other) ?>
                                </label>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <div class="row">
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
