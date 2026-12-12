<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/chapter_options.php';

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
    'verified_only',
];
// The test-screen settings are read by the student's screen as they
// stand, so only a listed value is stored.
$choices = [
    'exam_ui_default'         => ExamUi::MODES,
    'exam_ui_strict_save'     => ['0', '1'],
    'exam_ui_keypad_only'     => ['0', '1'],
    'exam_ui_show_confidence' => ['0', '1'],
    'verified_only'           => ['0', '1'],
];
// "Required" turns every guest away at once, so how students get in is
// the super admin's to change. An admin's form does not show it, and a
// posted value from one is ignored here.
if (Auth::isSuper()) {
    $allowedKeys[] = 'student_login';
}

// The start of admission numbers (lib/StudentRecord.php, migration 068): letters and digits only.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'admission_prefix') {
    csrf_check();
    $prefix = strtoupper(substr((string)preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['admission_prefix'] ?? '')), 0, 12));
    set_setting('admission_prefix', $prefix !== '' ? $prefix : 'ADM');
    StaffAudit::log('settings.admission', 'Admission numbers start ' . ($prefix !== '' ? $prefix : 'ADM'));
    flash('Saved. The next admission number is ' . StudentRecord::nextAdmissionNo() . '.', 'success');
    redirect('admin/settings.php#admission');
}

// The admin's own words in the welcome a new account sees once on its dashboard (lib/Welcome.php, migration 087).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'welcome_note') {
    csrf_check();
    Welcome::saveNotes((array)($_POST['welcome'] ?? []));
    StaffAudit::log('settings.welcome', 'Changed the welcome message for new accounts');
    flash('Saved. New accounts see it on their first visit to the dashboard.', 'success');
    redirect('admin/settings.php#welcome');
}

// The questions of the demo a visitor sits without an account (lib/StudentDemo.php, 2.12.0).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'demo') {
    csrf_check();
    try {
        if (($_POST['do'] ?? '') === 'clear') {
            StudentDemo::clear();
            StaffAudit::log('settings.demo', 'Took the demo questions away');
            flash('The demo questions are taken away; the demo is not offered until new ones are picked.', 'success');
        } else {
            $n = StudentDemo::pick((int)($_POST['demo_chapter'] ?? 0), (int)($_POST['demo_size'] ?? 0));
            $ch = StudentDemo::chapter();
            StaffAudit::log('settings.demo', 'Picked ' . $n . ' demo questions from ' . (string)($ch['name'] ?? 'a chapter'));
            flash('Picked ' . $n . ' questions for the demo.', 'success');
        }
    } catch (InvalidArgumentException $e) {
        flash(error_text($e), 'error');
    }
    redirect('admin/settings.php#demo');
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

$val = static fn(string $k, string $default): string => (string)($settings[$k] ?? $default);
$isSuper = Auth::isSuper();

/** A setting that is on or off: a switch, with a hidden 0 so "off" is sent too. */
$switch = static function (string $key, string $title, string $text, string $default = '1', string $extra = '') use ($val): string {
    $on = $val($key, $default) === '1';
    return '<div class="st-row' . $extra . '" data-key="' . e($key) . '">'
        . '<div class="st-text"><label class="st-title" for="s-' . e($key) . '">' . e($title) . '</label><p>' . e($text) . '</p><p class="st-dep" hidden></p></div>'
        . '<div class="st-ctl"><input type="hidden" name="' . e($key) . '" value="0">'
        . '<label class="st-switch"><input type="checkbox" id="s-' . e($key) . '" name="' . e($key) . '" value="1"' . ($on ? ' checked' : '') . '>'
        . '<span class="track" aria-hidden="true"></span><span class="st-state">' . ($on ? 'On' : 'Off') . '</span></label></div>'
        . '</div>';
};

/** A setting with a few named choices: cards. */
$cards = static function (string $key, string $default, array $opts) use ($val): string {
    $cur = $val($key, $default);
    $html = '<div class="st-cards" role="radiogroup">';
    foreach ($opts as $v => [$title, $text]) {
        $html .= '<label class="st-card"><input type="radio" name="' . e($key) . '" value="' . e((string)$v) . '"' . ($cur === (string)$v ? ' checked' : '') . '>'
            . '<span><b>' . e($title) . '</b><small>' . e($text) . '</small></span></label>';
    }
    return $html . '</div>';
};

$bankMap = ExamBank::map();
$bankSizes = [];
foreach (Db::all('SELECT c.category, COUNT(DISTINCT c.id) AS ch, COUNT(q.id) AS q FROM chapters c
                    LEFT JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1 WHERE c.is_visible = 1 GROUP BY c.category') as $r) {
    $bankSizes[$r['category']] = $r;
}
$courseNames = Course::names();

require __DIR__ . '/../includes/header.php';
?>
<style>
    .st-layout { display: grid; grid-template-columns: 220px minmax(0, 1fr); gap: var(--space-5); align-items: start; }
    @media (max-width: 900px) { .st-layout { grid-template-columns: minmax(0, 1fr); } .st-nav { position: static !important; } }
    .st-nav { position: sticky; top: var(--space-4); display: grid; gap: 2px; }
    .st-nav a { display: block; padding: 8px 12px; border-radius: var(--radius); color: var(--text-secondary); text-decoration: none; font-size: 14px; border-left: 2px solid transparent; }
    .st-nav a:hover { background: var(--surface-sunken); color: var(--text-primary); }
    .st-nav a.is-on { background: var(--accent-soft); color: var(--accent); border-left-color: var(--accent); font-weight: 600; }
    .st-nav .st-nav-head { font-size: 11px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--text-muted); padding: 4px 12px 6px; }
    .st-nav .st-related { margin-top: var(--space-4); }
    .st-main { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--space-4); min-width: 0; }
    .st-main > .panel, .st-main form > .panel { margin: 0; }
    .st-main form { display: grid; gap: var(--space-4); }

    .st-now { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; padding: var(--space-3) var(--space-4); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); font-size: 13px; color: var(--text-secondary); }
    .st-now b { color: var(--text-primary); font-weight: 600; margin-right: 4px; }
    .st-chip { padding: 3px 10px; border-radius: var(--radius-pill); border: 1px solid var(--border); background: var(--surface-sunken); }
    .st-chip.is-off { color: var(--text-muted); text-decoration: line-through; text-decoration-color: var(--text-faint); }

    .st-head { display: flex; align-items: center; gap: var(--space-3); padding: var(--space-4) var(--space-5); border-bottom: 1px solid var(--border); }
    .st-icon { flex: 0 0 auto; display: grid; place-items: center; width: 36px; height: 36px; border-radius: 10px; background: var(--accent-soft); color: var(--accent); }
    .st-icon svg { width: 18px; height: 18px; }
    .st-head h2 { margin: 0; font-size: 16px; }
    .st-head p { margin: 2px 0 0; font-size: 13px; color: var(--text-muted); }
    .st-head .pill { margin-left: auto; }

    .st-row { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: var(--space-4); align-items: center; padding: var(--space-4) var(--space-5); border-top: 1px solid var(--border); }
    .st-row:first-child { border-top: 0; }
    .st-row.is-block { grid-template-columns: minmax(0, 1fr); }
    .st-row.is-moot .st-text > :not(.st-dep), .st-row.is-moot .st-ctl { opacity: .5; }
    .st-title { display: block; font-weight: 600; color: var(--text-primary); margin: 0 0 2px; font-size: 14px; }
    .st-text p { margin: 0; font-size: 13px; color: var(--text-muted); line-height: 1.45; max-width: 640px; }
    .st-text .st-dep { margin-top: 6px; color: var(--state-warning); }
    .st-dep[hidden] { display: none; }

    .st-switch { display: inline-flex; align-items: center; gap: 10px; cursor: pointer; margin: 0; font-weight: 400; }
    .st-switch input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .st-switch .track { width: 44px; height: 24px; border-radius: 12px; background: var(--text-faint); position: relative; transition: background .15s; }
    .st-switch .track::after { content: ''; position: absolute; left: 3px; top: 3px; width: 18px; height: 18px; border-radius: 50%; background: var(--surface-raised); box-shadow: var(--shadow-sm); transition: transform .18s ease; }
    .st-switch input:checked + .track { background: var(--state-success); }
    .st-switch input:checked + .track::after { transform: translateX(20px); }
    .st-switch input:focus-visible + .track { outline: 2px solid var(--accent); outline-offset: 2px; }
    .st-state { font-size: 13px; color: var(--text-secondary); min-width: 24px; }

    .st-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: var(--space-3); margin-top: var(--space-3); }
    .st-card { position: relative; display: block; margin: 0; cursor: pointer; font-weight: 400; }
    .st-card input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .st-card > span { display: block; height: 100%; padding: var(--space-3) var(--space-4); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); }
    .st-card b { display: block; color: var(--text-primary); font-size: 14px; margin-bottom: 2px; }
    .st-card small { display: block; color: var(--text-muted); font-size: 13px; line-height: 1.4; }
    .st-card:hover > span { border-color: var(--border-strong); }
    .st-card input:checked + span { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); background: var(--accent-soft); }
    .st-card input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: 2px; }
    .st-warn { margin: var(--space-3) 0 0; padding: var(--space-2) var(--space-3); border-radius: var(--radius); background: var(--state-warning-soft); color: var(--state-warning); font-size: 13px; }
    .st-warn[hidden] { display: none; }

    .st-bar { position: sticky; bottom: var(--space-3); z-index: 5; display: flex; align-items: center; gap: var(--space-3); padding: var(--space-3) var(--space-4); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); box-shadow: var(--shadow-md, var(--shadow-sm)); }
    .st-bar .grow { flex: 1; font-size: 13px; color: var(--text-muted); }
    .st-bar.is-dirty { border-color: var(--accent); }
    .st-bar.is-dirty .grow { color: var(--text-primary); }

    .st-banks { display: grid; gap: var(--space-3); padding: var(--space-4) var(--space-5); }
    .st-bank { display: grid; grid-template-columns: minmax(160px, 220px) minmax(0, 1fr); gap: var(--space-4); align-items: start; padding: var(--space-3) var(--space-4); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); }
    @media (max-width: 640px) { .st-bank { grid-template-columns: minmax(0, 1fr); } }
    .st-bank-name { display: flex; gap: var(--space-2); align-items: center; font-weight: 600; color: var(--text-primary); }
    .st-bank-own { font-size: 12px; color: var(--text-muted); margin-top: 2px; }
    .st-badge { display: inline-grid; place-items: center; min-width: 32px; height: 22px; padding: 0 6px; border-radius: 6px; font-size: 11px; font-weight: 800; }
    .st-offers { display: flex; flex-wrap: wrap; gap: var(--space-2); }
    .st-offers label { margin: 0; cursor: pointer; font-weight: 400; }
    .st-offers input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .st-offers span { display: inline-block; padding: 5px 12px; border-radius: var(--radius-pill); border: 1px solid var(--border); background: var(--surface-raised); color: var(--text-secondary); font-size: 13px; }
    .st-offers input:checked + span { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); font-weight: 600; }
    .st-offers input:checked + span::before { content: '+ '; }
    .st-offers input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: 2px; }
    .st-sees { margin: var(--space-2) 0 0; font-size: 12px; color: var(--text-muted); }
    .st-sees b { color: var(--text-secondary); font-weight: 600; }
</style>

<div class="st-layout">
    <nav class="st-nav" aria-label="Settings sections">
        <span class="st-nav-head">On this page</span>
        <a href="#results">After a test</a>
        <?php if ($isSuper): ?><a href="#sign-in">Student sign-in</a><?php endif; ?>
        <a href="#test-screen">Test screen</a>
        <?php if (Welcome::ready()): ?><a href="#welcome">Welcome message</a><?php endif; ?>
        <a href="#exam-banks">Questions under each exam</a>
        <a href="#demo">Demo for visitors</a>
        <div class="st-related">
            <span class="st-nav-head">Elsewhere</span>
            <a href="<?= e(url('admin/patterns.php')) ?>">Marking and papers</a>
            <a href="<?= e(url('admin/access.php')) ?>">Feature access</a>
            <?php if ($isSuper): ?>
                <a href="<?= e(url('super/app.php')) ?>">App details and logo</a>
                <a href="<?= e(url('super/signin.php')) ?>">Sign-in and email</a>
            <?php endif; ?>
        </div>
    </nav>

    <div class="st-main">
        <div class="st-now" id="st-now" aria-live="polite"><b>What students get now</b></div>

        <form method="post" action="settings.php" id="st-form">
            <?= csrf_field() ?>

            <div class="panel" id="results">
                <div class="st-head">
                    <span class="st-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3 8-8"/><path d="M20 12v6a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h9"/></svg></span>
                    <div><h2>After a test</h2><p>What a student sees once they hand in a paper.</p></div>
                </div>
                <?= $switch('show_result_to_student', 'Show the result', 'The score, the answers and the review straight after submitting. Off: the student sees only that the test was submitted, and their own page shows no scores or Retry.') ?>
                <?= $switch('show_solutions_after', 'Show worked solutions', 'The written solutions and their figures in the review. Off: right and wrong are still shown.') ?>
                <?php if (Question::verifyReady()): $vc = Question::verifyCounts(); ?>
                    <?= $switch('verified_only', 'Only checked questions in papers', 'Practice, mock, daily, group and class test papers, and papers to print, draw only questions verified under Check questions (' . $vc['verified'] . ' of ' . ($vc['verified'] + $vc['waiting'] + $vc['back']) . ' now). Turn it on once enough are checked, or papers come out short.', '0') ?>
                <?php endif; ?>
                <?= $switch('leaderboard_enabled', 'Leaderboard on mock results', 'The top 10 of the student\'s batch: signed-in students only, names only, best score each. Rank and percentile stay either way.') ?>
            </div>

            <?php if ($isSuper): $sl = $val('student_login', 'optional'); ?>
                <div class="panel" id="sign-in">
                    <div class="st-head">
                        <span class="st-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg></span>
                        <div><h2>Student sign-in</h2><p>How students get in to take a test.</p></div>
                        <span class="pill pill-warn">Super admin</span>
                    </div>
                    <div class="st-row is-block">
                        <div class="st-text">
                            <?= $cards('student_login', 'optional', [
                                'off'      => ['Off', 'Students type their name and phone, as before.'],
                                'optional' => ['Optional', 'Sign in with a roll number, or continue as a guest.'],
                                'required' => ['Required', 'No guests. Students sign in, or make a free account while sign-up is on.'],
                            ]) ?>
                            <p class="st-warn" id="st-required-warn"<?= $sl === 'required' ? '' : ' hidden' ?>>Before choosing Required, make sure every student has an account under Students: anyone without one is turned away, and a guest part-way through a test loses it. Old guests' results and result links stay. Visitors can still look round with the demo (Demo for visitors below) and make their own free account while sign-up is on under Sign-in and email.</p>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="panel" id="test-screen">
                <div class="st-head">
                    <span class="st-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></svg></span>
                    <div><h2>Test screen</h2><p>The screen a paper opens on. Each test can allow one screen or both under Marking; marking is the same on both.</p></div>
                </div>
                <div class="st-row is-block">
                    <div class="st-text">
                        <span class="st-title">Picked first</span>
                        <p>When neither the student nor the test says otherwise. Students can pick their own on the instructions page.</p>
                        <?= $cards('exam_ui_default', 'modern', [
                            'modern'      => ['Modern', 'Phone-friendly; every answer is saved at once.'],
                            'exam_center' => ['Exam Center', 'The computer-based exam\'s own screen, for computers.'],
                        ]) ?>
                    </div>
                </div>
                <div class="st-row is-block">
                    <div class="st-text">
                        <span class="st-title">Saving on the Exam Center screen</span>
                        <p>With the exam's rule, a choice the student never saved is not counted, even when time runs out. The instructions page tells students so.</p>
                        <?= $cards('exam_ui_strict_save', '1', [
                            '1' => ['As in the real exam', 'Only Save & Next and Mark for Review & Next save.'],
                            '0' => ['Every choice at once', 'As on the Modern screen.'],
                        ]) ?>
                    </div>
                </div>
                <?= $switch('exam_ui_keypad_only', 'On-screen keypad only', 'Numerical answers on the Exam Center screen are typed on its keypad, as in the real exam. Off: the keyboard works too.', '0') ?>
                <?= $switch('exam_ui_show_confidence', '"How sure?" tags', 'Sure / 50-50 / Guess under each question on the Exam Center screen. The real exam has none.', '0') ?>
            </div>

            <?php /* Practice length and duration are not here on purpose:
                     they belong to the practice pattern, under Marking.
                     Two boxes on this page used to offer them and were
                     read by nothing. */ ?>
            <div class="st-bar" id="st-bar">
                <span class="grow" id="st-bar-text">All changes saved.</span>
                <button type="button" class="btn" id="st-undo" hidden>Undo changes</button>
                <button type="submit" class="btn btn-primary">Save settings</button>
            </div>
        </form>

        <?php if (StudentRecord::ready()): ?>
        <div class="panel" id="admission">
            <div class="st-head">
                <span class="st-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M7 10h4M7 14h6M15 10h2"/></svg></span>
                <div><h2>Admission numbers</h2><p>Made for a student admitted from an enquiry, or given an admission date with no number: the start below, the year and a running number. You may still type one by hand on the student's page.</p></div>
            </div>
            <form method="post" action="settings.php" class="field-row" style="align-items: flex-end; padding: 0 var(--space-5) var(--space-4);">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="admission_prefix">
                <div class="form-group"><label class="form-label" for="adm-prefix">Start</label>
                    <input type="text" id="adm-prefix" name="admission_prefix" class="form-control" maxlength="12" value="<?= e((string)(get_setting('admission_prefix') ?: 'ADM')) ?>"></div>
                <div class="form-group"><span class="cell-sub">Next: <?= e(StudentRecord::nextAdmissionNo()) ?></span></div>
                <div class="form-group"><button type="submit" class="btn">Save</button></div>
            </form>
        </div>
        <?php endif; ?>

        <?php if (Welcome::ready()): ?>
        <div class="panel" id="welcome">
            <div class="st-head">
                <span class="st-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.4A8 8 0 1 1 21 12z"/><path d="M8.5 11h7M8.5 14h4"/></svg></span>
                <div><h2>Welcome message</h2><p>A new account sees a welcome window once, on its first visit to the dashboard: their name, roll number and batch for an institute student, and the parts of the site open to them. Your message, if you write one, is shown at the top of it. Leave a box empty to show the window without it.</p></div>
            </div>
            <form method="post" action="settings.php" style="display: grid; gap: var(--space-3); padding: var(--space-4) var(--space-5);">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="welcome_note">
                <div class="form-group"><label class="form-label" for="welcome-student">For institute students</label>
                    <textarea id="welcome-student" name="welcome[student]" class="form-control" rows="4" maxlength="<?= Welcome::NOTE_MAX ?>" placeholder="For example: Classes start on Monday at 8 am. Bring your ID card."><?= e(Welcome::note(Student::TYPE_STUDENT)) ?></textarea></div>
                <div class="form-group"><label class="form-label" for="welcome-user">For users (who made their own account)</label>
                    <textarea id="welcome-user" name="welcome[user]" class="form-control" rows="4" maxlength="<?= Welcome::NOTE_MAX ?>" placeholder="For example: Start with a practice test in your first chapter."><?= e(Welcome::note(Student::TYPE_USER)) ?></textarea></div>
                <p class="cell-sub" style="margin: 0;">Plain text, up to <?= Welcome::NOTE_MAX ?> characters each; line breaks are kept. Accounts already in use before this was added are not shown the window.</p>
                <div><button type="submit" class="btn">Save message</button></div>
            </form>
        </div>
        <?php endif; ?>

        <div class="panel" id="exam-banks">
            <div class="st-head">
                <span class="st-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg></span>
                <div><h2>Questions offered under each exam</h2><p>An exam can also offer the chapters of other exams, with nothing copied: what is added or corrected there shows under every exam that offers them. A paper is still marked with the exam the student chose.</p></div>
            </div>
            <form method="post" action="settings.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="exam_banks">
                <div class="st-banks">
                    <?php foreach ($courseNames as $exam): $own = $bankSizes[$exam] ?? null; $colour = Course::colour($exam); ?>
                        <div class="st-bank" data-exam="<?= e($exam) ?>" data-own="<?= (int)($own['ch'] ?? 0) ?>">
                            <div>
                                <div class="st-bank-name"><span class="st-badge" style="background: var(--s-x-<?= e($colour) ?>-soft); color: var(--s-x-<?= e($colour) ?>);"><?= e(Course::badge($exam)) ?></span><?= e($exam) ?></div>
                                <div class="st-bank-own"><?= $own ? (int)$own['ch'] . ' chapters, ' . number_format((int)$own['q']) . ' questions of its own' : 'No chapters of its own yet' ?></div>
                            </div>
                            <div>
                                <?php if (count($courseNames) > 1): ?>
                                    <div class="st-offers" aria-label="<?= e($exam) ?> also offers">
                                        <?php foreach ($courseNames as $other): if ($other === $exam) continue; ?>
                                            <label><input type="checkbox" name="exam_banks[<?= e($exam) ?>][]" value="<?= e($other) ?>" <?= in_array($other, $bankMap[$exam] ?? [], true) ? 'checked' : '' ?> data-ch="<?= (int)($bankSizes[$other]['ch'] ?? 0) ?>"><span><?= e($other) ?></span></label>
                                        <?php endforeach; ?>
                                    </div>
                                    <p class="st-sees js-sees"></p>
                                <?php else: ?>
                                    <p class="st-sees">With one exam there is nothing to share.</p>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div style="padding: 0 var(--space-5) var(--space-4);">
                    <button type="submit" class="btn btn-primary">Save what each exam offers</button>
                </div>
            </form>
        </div>

        <?php $demoIds = StudentDemo::ids(); $demoCh = StudentDemo::chapter(); $demoChapters = StudentDemo::chapters(); ?>
        <div class="panel" id="demo">
            <div class="st-head">
                <span class="st-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 3l14 9-14 9z"/></svg></span>
                <div><h2>Demo for visitors</h2><p>"Try the app" on the website lets anyone look round the student side and sit a short test with no sign-up, no code and nothing typed. Nothing about them is kept. Pick the questions it uses here: a fixed few, so the demo never shows the rest of the bank.</p></div>
            </div>
            <div style="padding: 0 var(--space-5) var(--space-4); display: grid; gap: var(--space-3);">
                <?php if (!Features::on('demo')): ?>
                    <div class="notice notice-warn">The demo is switched off in the Control Panel, so visitors do not see it.</div>
                <?php endif; ?>
                <?php if (count($demoIds) >= StudentDemo::SIZE_MIN): ?>
                    <p style="margin: 0;"><b><?= count($demoIds) ?> questions</b><?= $demoCh ? ' from ' . e((string)$demoCh['name']) . (Subject::many() || count(Course::names()) > 1 ? ' (' . e((string)$demoCh['category']) . ')' : '') : '' ?> · <?= StudentDemo::minutes() ?> minutes · demo tests taken so far: <?= number_format(StudentDemo::started()) ?></p>
                    <ol class="cell-sub" style="margin: 0; padding-left: 20px; display: grid; gap: 4px;">
                        <?php foreach (StudentDemo::questions($demoIds) as $dq): ?>
                            <li><?= e(mb_strimwidth(RichText::plain((string)$dq['question']), 0, 110, '…')) ?> <span class="pill"><?= e((string)$dq['difficulty']) ?></span></li>
                        <?php endforeach; ?>
                    </ol>
                <?php else: ?>
                    <p style="margin: 0;">No questions are picked yet, so the demo is not offered. Pick them below.</p>
                <?php endif; ?>
                <?php if ($demoChapters): ?>
                    <form method="post" action="settings.php" class="field-row" style="align-items: flex-end; margin: 0;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="demo">
                        <div class="form-group"><label class="form-label" for="demo-chapter">Chapter</label>
                            <select id="demo-chapter" name="demo_chapter" class="form-control" required>
                                <?= chapter_options($demoChapters, (int)($demoCh['id'] ?? 0)) ?>
                            </select></div>
                        <div class="form-group"><label class="form-label" for="demo-size">Questions</label>
                            <select id="demo-size" name="demo_size" class="form-control">
                                <?php foreach (StudentDemo::SIZES as $sz): ?><option value="<?= $sz ?>"<?= $sz === (count($demoIds) ?: 10) ? ' selected' : '' ?>><?= $sz ?></option><?php endforeach; ?>
                            </select></div>
                        <div class="form-group"><button type="submit" class="btn btn-primary"><?= $demoIds ? 'Pick again' : 'Pick the demo questions' ?></button></div>
                    </form>
                    <p class="cell-sub" style="margin: 0;">Picked at random from the chapter's questions shown to students (one correct option, more than one, or a number; never a passage), the easier ones first.</p>
                <?php else: ?>
                    <p class="cell-sub" style="margin: 0;">No chapter has <?= StudentDemo::SIZE_MIN ?> questions the demo can use yet.</p>
                <?php endif; ?>
                <?php if ($demoIds): ?>
                    <form method="post" action="settings.php" style="margin: 0;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="demo">
                        <input type="hidden" name="do" value="clear">
                        <button type="submit" class="btn btn-ghost btn-sm">Take the demo questions away</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';
    var form = document.getElementById('st-form');
    if (!form) return;
    var q = function (s, r) { return (r || document).querySelector(s); };
    var qa = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
    function on(key) { var el = q('input[type=checkbox][name="' + key + '"]', form); return el ? el.checked : null; }
    function pick(key) { var el = q('input[type=radio][name="' + key + '"]:checked', form); return el ? el.value : null; }

    // What students get, in one line.
    function summary() {
        var box = document.getElementById('st-now');
        qa('.st-chip', box).forEach(function (c) { c.remove(); });
        var chips = [
            ['Results', on('show_result_to_student')],
            ['Solutions', on('show_result_to_student') && on('show_solutions_after')],
            ['Leaderboard', on('show_result_to_student') && on('leaderboard_enabled')]
        ];
        chips.forEach(function (c) {
            var s = document.createElement('span');
            s.className = 'st-chip' + (c[1] ? '' : ' is-off');
            s.textContent = c[0] + (c[1] ? ' shown' : ' hidden');
            box.appendChild(s);
        });
        var sl = pick('student_login');
        if (sl) { var a = document.createElement('span'); a.className = 'st-chip'; a.textContent = 'Sign-in ' + sl; box.appendChild(a); }
        var ui = document.createElement('span');
        ui.className = 'st-chip';
        ui.textContent = (pick('exam_ui_default') === 'exam_center' ? 'Exam Center' : 'Modern') + ' screen first';
        box.appendChild(ui);
    }

    // A setting that cannot matter while results are hidden says so.
    function moot() {
        var shown = on('show_result_to_student');
        ['show_solutions_after', 'leaderboard_enabled'].forEach(function (k) {
            var row = q('.st-row[data-key="' + k + '"]', form);
            row.classList.toggle('is-moot', !shown);
            var dep = q('.st-dep', row);
            dep.hidden = shown;
            dep.textContent = 'Has no effect while the result is hidden.';
        });
        var warn = document.getElementById('st-required-warn');
        if (warn) warn.hidden = pick('student_login') !== 'required';
        qa('.st-switch', form).forEach(function (sw) { q('.st-state', sw).textContent = q('input', sw).checked ? 'On' : 'Off'; });
    }

    // Changes not saved yet.
    var start = new FormData(form), bar = document.getElementById('st-bar'), text = document.getElementById('st-bar-text'), undo = document.getElementById('st-undo');
    var snapshot = qa('input', form).map(function (el) { return [el, el.checked]; });
    function changed() {
        var now = new FormData(form), n = 0;
        var keys = {};
        now.forEach(function (v, k) { keys[k] = true; });
        start.forEach(function (v, k) { keys[k] = true; });
        Object.keys(keys).forEach(function (k) { if (k !== '_csrf' && now.getAll(k).join() !== start.getAll(k).join()) n++; });
        return n;
    }
    function dirty() {
        var n = changed();
        bar.classList.toggle('is-dirty', n > 0);
        undo.hidden = n === 0;
        text.textContent = n === 0 ? 'All changes saved.' : (n === 1 ? 'One setting changed, not saved yet.' : n + ' settings changed, not saved yet.');
    }
    undo.addEventListener('click', function () {
        snapshot.forEach(function (p) { if (p[0].type === 'checkbox' || p[0].type === 'radio') p[0].checked = p[1]; });
        refresh();
    });
    var submitting = false;
    form.addEventListener('submit', function () { submitting = true; });
    window.addEventListener('beforeunload', function (e) { if (!submitting && changed() > 0) { e.preventDefault(); e.returnValue = ''; } });

    function refresh() { summary(); moot(); dirty(); }
    form.addEventListener('change', refresh);
    refresh();

    // Each exam: what its students see.
    qa('.st-bank').forEach(function (bank) {
        var sees = q('.js-sees', bank);
        if (!sees) return;
        function draw() {
            var own = parseInt(bank.getAttribute('data-own'), 10), names = [], total = own;
            qa('input:checked', bank).forEach(function (i) { names.push(i.value); total += parseInt(i.getAttribute('data-ch'), 10) || 0; });
            sees.textContent = '';
            var b = document.createElement('b');
            b.textContent = bank.getAttribute('data-exam') + ' students see ' + total + ' chapters';
            sees.appendChild(b);
            sees.appendChild(document.createTextNode(names.length ? ': its own and those of ' + names.join(', ') + '.' : ': its own only.'));
        }
        bank.addEventListener('change', draw);
        draw();
    });

    // The section in view is marked in the side list.
    var links = qa('.st-nav a[href^="#"]');
    if ('IntersectionObserver' in window && links.length) {
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (!en.isIntersecting) return;
                links.forEach(function (a) { a.classList.toggle('is-on', a.getAttribute('href') === '#' + en.target.id); });
            });
        }, { rootMargin: '-20% 0px -70% 0px' });
        links.forEach(function (a) { var t = document.querySelector(a.getAttribute('href')); if (t) io.observe(t); });
    }
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
