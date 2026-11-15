<?php

/**
 * Super admin: what kind of institute this copy is for. Choose a kind,
 * tick its subjects and courses, name the institute, read what will
 * change, then apply. The rules are in lib/SiteProfile.php.
 *
 * The form is checked and planned on "Review changes"; the checked
 * input waits in the session, so "Apply" applies exactly what was shown.
 * It can be run again at any time: it only adds, switches off, and
 * removes what nobody has used.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

$errors = [];
$plan = null;
$type = (string)($_GET['type'] ?? '');
if (!isset(SiteProfile::TYPES[$type])) {
    $type = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'apply') {
            $pending = $_SESSION['site_profile_plan'] ?? null;
            if (!is_array($pending)) {
                throw new InvalidArgumentException('Nothing is waiting to be applied. Review the changes again.');
            }
            unset($_SESSION['site_profile_plan']);
            $done = SiteProfile::apply($pending);
            flash('Site profile applied: ' . count($done) . ' change' . (count($done) === 1 ? '' : 's') . '. Check the result on Courses and Subjects.', 'success');
            redirect('super/setup.php');
        }
        if ($action === 'review') {
            $type = (string)($_POST['type'] ?? '');
            $plan = SiteProfile::plan($_POST);
            $_SESSION['site_profile_plan'] = $plan['input'];
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
        $type = isset(SiteProfile::TYPES[(string)($_POST['type'] ?? '')]) ? (string)$_POST['type'] : $type;
    } catch (Exception $e) {
        $errors[] = error_text($e);
    }
}

$current = SiteProfile::type();
$setUp = SiteProfile::isSetUp();

if ($type !== '') {
    $choices = SiteProfile::choices($type);
    $posted = $_SERVER['REQUEST_METHOD'] === 'POST';
    $defaults = SiteProfile::defaults($type);
    $form = [
        'subjects' => $posted ? array_map('strval', (array)($_POST['subjects'] ?? [])) : $defaults['subjects'],
        'courses' => $posted ? array_map('strval', (array)($_POST['courses'] ?? [])) : $defaults['courses'],
        'subjects_extra' => $posted ? (string)($_POST['subjects_extra'] ?? '') : '',
        'courses_extra' => $posted ? (string)($_POST['courses_extra'] ?? '') : '',
        'institute_name' => $posted ? (string)($_POST['institute_name'] ?? '') : (string)get_setting('institute_name'),
        'brand_short' => $posted ? (string)($_POST['brand_short'] ?? '') : (string)get_setting('brand_short'),
        'city' => $posted ? (string)($_POST['city'] ?? '') : SiteProfile::city(),
        'about' => $posted ? (string)($_POST['about'] ?? '') : (string)get_setting('site_about'),
    ];
}

/** Whether $name is ticked, ignoring case and spacing as the plan does. */
$ticked = static function (string $name, array $list): bool {
    $key = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $name)));
    foreach ($list as $x) {
        if (mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', (string)$x))) === $key) {
            return true;
        }
    }
    return false;
};

/** "SSC · +2, −0.5 practice" under a preset course. */
$courseNote = static function (string $name): string {
    $c = Course::find($name);
    if ($c) {
        return trim(((string)$c['group_label'] !== '' ? $c['group_label'] . ' · ' : '') . ((int)$c['is_active'] === 1 ? 'here now' : 'here, switched off'));
    }
    $p = SiteProfile::COURSES[$name] ?? null;
    if (!$p) {
        return '';
    }
    $marks = $p[5] ? '+' . rtrim(rtrim(number_format((float)$p[5][0], 2), '0'), '.') . ', ' . str_replace('-', '−', rtrim(rtrim(number_format((float)$p[5][1], 2), '0'), '.')) . ' practice' : 'general practice';
    return $p[3] . ' · ' . $marks;
};

$pageTitle = 'Site profile';
$area      = AREA_SUPER;
$navKey    = 'super-setup';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';
?>
<?= pp_assets() ?>
<style>
    .profile-types { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: var(--space-3); }
    .profile-type { display: block; padding: var(--space-3) var(--space-4); border: 1px solid var(--border); border-radius: var(--radius);
                    background: var(--surface-raised); color: var(--text-primary); text-decoration: none; }
    .profile-type:hover, .profile-type:focus-visible { border-color: var(--accent); }
    .profile-type.is-on { border-color: var(--accent); background: var(--accent-soft); }
    .profile-type strong { display: block; margin-bottom: 4px; }
    .profile-type span { color: var(--text-muted); font-size: 13px; }
    .profile-boxes { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 2px var(--space-4); }
    .profile-boxes label { font-weight: 400; display: flex; gap: 8px; align-items: flex-start; padding: 4px 0; }
    .profile-boxes .cell-sub { display: block; }
    .profile-plan li { margin: 4px 0; }
    .profile-boxes + .form-label, details + .form-label { margin-top: var(--space-3); }
</style>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php
$activeSubjects = count(array_filter(Subject::all(), static fn($s) => (int)$s['is_active'] === 1));
$activeCourses = count(Course::names(true));
?>
<div class="ps-head">
    <div class="grow">
        <h2>Site profile</h2>
        <p>What kind of institute this copy is for. Choose a kind, tick its subjects and courses, name the institute, read what will change, then apply. Safe to run again.</p>
    </div>
    <div class="ps-actions">
        <a class="btn" href="<?= e(url('super/subjects.php')) ?>">Subjects</a>
        <a class="btn" href="<?= e(url('super/courses.php')) ?>">Courses</a>
    </div>
</div>

<div class="ps-figs">
    <div class="ps-fig"><b><?= e($setUp ? SiteProfile::label() : 'Not set up') ?></b><span><?= $setUp ? 'Applied ' . e(fmt_datetime((string)get_setting('site_setup_at'))) : 'A copy that never ran this page counts as JEE/NEET' ?></span></div>
    <div class="ps-fig"><b><?= $activeSubjects ?></b><span>Subjects in use</span></div>
    <div class="ps-fig"><b><?= $activeCourses ?></b><span>Courses open to students</span></div>
</div>

<?php if ($plan): ?>
    <div class="panel">
        <div class="panel-head">What will change</div>
        <div class="panel-body">
            <ul class="profile-plan">
                <?php foreach ($plan['lines'] as $line): ?>
                    <li><?= e($line) ?></li>
                <?php endforeach; ?>
            </ul>
            <p class="hint">Nothing a student has used is deleted: a course or subject in use is only switched off, and can be switched on again on Courses or Subjects.</p>
            <form method="post" action="setup.php" class="row">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="apply">
                <button type="submit" class="btn btn-primary">Apply these changes</button>
                <span class="hint">Or change the form below and review again.</span>
            </form>
        </div>
    </div>
<?php endif; ?>

<div class="panel">
    <div class="panel-head">1. What kind of institute is this?</div>
    <div class="panel-body">
        <div class="profile-types">
            <?php foreach (SiteProfile::TYPES as $key => $t): ?>
                <a class="profile-type <?= $key === ($type ?: ($setUp ? $current : '')) ? 'is-on' : '' ?>" href="?type=<?= e($key) ?>#profile-form">
                    <strong><?= e($t['label']) ?><?= $setUp && $key === $current ? ' (now)' : '' ?></strong>
                    <span><?= e($t['hint']) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
        <?php if ($setUp): ?>
            <p class="hint">Applied on <?= e(fmt_datetime((string)get_setting('site_setup_at'))) ?> as <?= e(SiteProfile::label()) ?>. Running it again only adds what you tick and switches off what you untick.</p>
        <?php else: ?>
            <p class="hint">Choose one to see its subjects and courses. Nothing changes until you review and apply.</p>
        <?php endif; ?>
    </div>
</div>

<?php if ($type !== ''): ?>
<form method="post" action="setup.php?type=<?= e($type) ?>" id="profile-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="review">
    <input type="hidden" name="type" value="<?= e($type) ?>">

    <div class="panel">
        <div class="panel-head">2. Subjects and courses · <?= e(SiteProfile::label($type)) ?></div>
        <div class="panel-body">
            <div class="form-group">
                <span class="form-label">Subjects taught</span>
                <div class="profile-boxes">
                    <?php foreach ($choices['subjects'] as $s): ?>
                        <label><input type="checkbox" name="subjects[]" value="<?= e($s) ?>" <?= $ticked($s, $form['subjects']) ? 'checked' : '' ?>> <?= e($s) ?></label>
                    <?php endforeach; ?>
                </div>
                <label class="form-label" for="p-subjects-extra">More subjects</label>
                <textarea id="p-subjects-extra" name="subjects_extra" class="form-control" rows="2" placeholder="One per line, such as Accountancy"><?= e($form['subjects_extra']) ?></textarea>
            </div>

            <div class="form-group">
                <span class="form-label">Courses: the exams or classes students prepare for</span>
                <div class="profile-boxes">
                    <?php foreach ($choices['courses'] as $c): ?>
                        <label>
                            <input type="checkbox" name="courses[]" value="<?= e($c) ?>" <?= $ticked($c, $form['courses']) ? 'checked' : '' ?>>
                            <span><?= e($c) ?><span class="cell-sub"><?= e($courseNote($c)) ?></span></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <?php if ($choices['more']): ?>
                    <details <?= array_filter($choices['more'], static fn($c) => $ticked($c, $form['courses'])) ? 'open' : '' ?>>
                        <summary class="hint">Courses from the other kinds</summary>
                        <div class="profile-boxes">
                            <?php foreach ($choices['more'] as $c): ?>
                                <label>
                                    <input type="checkbox" name="courses[]" value="<?= e($c) ?>" <?= $ticked($c, $form['courses']) ? 'checked' : '' ?>>
                                    <span><?= e($c) ?><span class="cell-sub"><?= e($courseNote($c)) ?></span></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endif; ?>
                <label class="form-label" for="p-courses-extra">More courses</label>
                <textarea id="p-courses-extra" name="courses_extra" class="form-control" rows="2" placeholder="One per line, such as CUET or Class 10 Hindi medium"><?= e($form['courses_extra']) ?></textarea>
                <?php $pr = SiteProfile::TYPES[$type]['practice']; ?>
                <p class="hint">A course you type gets a practice pattern of <?= (int)$pr[2] ?> questions at +<?= e((string)$pr[0]) ?> and <?= e(str_replace('-', '−', (string)$pr[1])) ?>. Change its marking afterwards on Marking.</p>
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">3. The institute</div>
        <div class="panel-body">
            <div class="field-row">
                <div class="form-group grow-2">
                    <label class="form-label" for="p-name">Name</label>
                    <input type="text" id="p-name" name="institute_name" class="form-control" maxlength="120" required value="<?= e($form['institute_name']) ?>">
                    <p class="hint">On every page, the browser tab and printed reports.</p>
                </div>
                <div class="form-group col-narrow">
                    <label class="form-label" for="p-short">Short name</label>
                    <input type="text" id="p-short" name="brand_short" class="form-control" maxlength="3" value="<?= e($form['brand_short']) ?>">
                    <p class="hint">2–3 letters.</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-city">City</label>
                    <input type="text" id="p-city" name="city" class="form-control" maxlength="60" value="<?= e($form['city']) ?>">
                    <p class="hint">Optional.</p>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="p-about">What the institute teaches, in one line</label>
                <input type="text" id="p-about" name="about" class="form-control" maxlength="160" value="<?= e($form['about']) ?>"
                       placeholder="<?= e(SiteProfile::describe()) ?>">
                <p class="hint">Told to the AI helpers so they write for your students. Empty: made from the subjects and courses, as shown.</p>
            </div>
            <button type="submit" class="btn btn-primary">Review changes</button>
        </div>
    </div>
</form>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
