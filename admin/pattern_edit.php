<?php

/**
 * Exam patterns and their marking rules.
 *
 * The reason this screen exists: when JEE changes its scheme, the fix
 * should be a number typed in here, not a code change and a deploy.
 *
 * Editing a pattern never re-marks a submitted attempt. Old attempts
 * keep the marks they were given, and the section they were given them
 * under has to survive too, or the record of *why* a mark was awarded
 * disappears with it.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$id = (int)($_GET['id'] ?? 0);

const PARTIAL_SCHEMES = ['none', 'jee_adv_partial'];

// How many active questions each type actually has, per category. A
// section asking for 25 numerical questions when eleven exist deals
// eleven, silently, and the first anyone knows is a short paper.
$available = [];
foreach (
    Db::all(
        'SELECT c.category, q.question_type, COUNT(*) AS n
       FROM questions q
       JOIN chapters c ON c.id = q.chapter_id
      WHERE q.is_active = 1 AND c.is_visible = 1
      GROUP BY c.category, q.question_type'
    ) as $row
) {
    // Keyed type first, then category: that is the order the section
    // rows below read it in.
    $available[$row['question_type']][$row['category']] = (int)$row['n'];
}

$ruleAvailable = [];
foreach (
    Db::all(
        'SELECT q.chapter_id, q.question_type, q.difficulty, COUNT(*) AS n
       FROM questions q
      WHERE q.is_active = 1
      GROUP BY q.chapter_id, q.question_type, q.difficulty'
    ) as $row
) {
    $ch = $row['chapter_id'];
    $t = $row['question_type'];
    $d = $row['difficulty'];
    $n = (int)$row['n'];
    if (!isset($ruleAvailable[$ch])) $ruleAvailable[$ch] = [];
    if (!isset($ruleAvailable[$ch][$t])) $ruleAvailable[$ch][$t] = ['any' => 0];
    $ruleAvailable[$ch][$t][$d] = $n;
    $ruleAvailable[$ch][$t]['any'] += $n;
}

// Offered per section once there is more than one subject. With only
// one the field is not shown, and a section's subject is left alone.
$subjectOptions = Subject::options();
$showSubjects   = count($subjectOptions) > 1;

$chaptersByCategory = [];
foreach (Db::all('SELECT id, name, category FROM chapters WHERE is_visible = 1 ORDER BY category, sort_order, name') as $ch) {
    $chaptersByCategory[$ch['category']][] = $ch;
}
// The exams students can choose: those with chapters of their own or
// offered from another exam's bank (ExamBank). A mock is listed under one.
$offeredExams = array_values(array_filter(Course::names(true),
    static fn(string $x): bool => (bool)array_intersect(ExamBank::sources($x), array_keys($chaptersByCategory))));

$pattern = [
    'id'           => 0,
    'name'         => '',
    'code'         => '',
    'mode'         => 'practice',
    'category'     => null,
    'duration_min' => 60,
    'description'  => '',
    'instructions' => '',
    'is_active'    => 1,
    'opens_at'     => null,
    'closes_at'    => null,
    'max_attempts' => 0,
    'ui_allowed'   => 'both',
    'ui_default'   => ExamUi::MODERN,
    'section_early_next' => 0,
];
$sections     = [];

/** "2026-10-12T17:00" from the form to a DATETIME, or null when left blank or unreadable. */
function schedule_time(mixed $value): ?string
{
    $value = trim((string)$value);
    if ($value === '') {
        return null;
    }
    $ts = strtotime($value);
    return $ts ? date('Y-m-d H:i:s', $ts) : null;
}
$attemptCount = 0;
$lockedIds    = [];
$errors       = [];

if ($id > 0) {
    $row = Db::one('SELECT * FROM exam_patterns WHERE id = ?', [$id]);
    if (!$row) {
        flash('That pattern no longer exists.', 'error');
        redirect('admin/patterns.php');
    }
    $pattern  = $row;
    $sections = Db::all(
        'SELECT * FROM exam_sections WHERE pattern_id = ? ORDER BY sort_order, section_no',
        [$id]
    );
    foreach ($sections as &$sec) {
        $sec['rules'] = Db::all(
            'SELECT * FROM pattern_chapter_rules WHERE section_id = ? ORDER BY sort_order',
            [$sec['id']]
        );
    }
    unset($sec);
    $attemptCount = (int)Db::value(
        'SELECT COUNT(*) FROM quiz_attempts WHERE pattern_id = ?',
        [$id]
    );
    $lockedIds = array_map('intval', array_column(Db::all(
        'SELECT DISTINCT s.id
           FROM exam_sections s
           JOIN attempt_questions aq ON aq.section_id = s.id
          WHERE s.pattern_id = ?',
        [$id]
    ), 'id'));
} elseif (($_GET['mode'] ?? '') === 'mock') {
    // "New mock paper" on the patterns list opens the form already set to Mock.
    $pattern['mode'] = 'mock';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $pData = [
        'name'         => trim($_POST['name'] ?? ''),
        'code'         => trim($_POST['code'] ?? ''),
        'mode'         => ($_POST['mode'] ?? '') === 'mock' ? 'mock' : 'practice',
        // Only an exam type that exists (or the one already saved, whose
        // chapters may be hidden for now) is kept; anything else, or the
        // blank choice, means "every exam type".
        'category'     => (in_array((string)($_POST['category'] ?? ''), $offeredExams, true)
                || (($_POST['category'] ?? '') !== '' && ($_POST['category'] ?? '') === ($pattern['category'] ?? null)))
            ? (string)$_POST['category'] : null,
        'duration_min' => max(1, (int)($_POST['duration_min'] ?? 60)),
        'description'  => trim($_POST['description'] ?? ''),
        'instructions' => trim($_POST['instructions'] ?? ''),
        'is_active'    => !empty($_POST['is_active']) ? 1 : 0,
        'opens_at'     => schedule_time($_POST['opens_at'] ?? ''),
        'closes_at'    => schedule_time($_POST['closes_at'] ?? ''),
        'max_attempts' => max(0, (int)($_POST['max_attempts'] ?? 0)),
        'ui_allowed'   => in_array($_POST['ui_allowed'] ?? '', ExamUi::MODES, true) ? $_POST['ui_allowed'] : 'both',
        'ui_default'   => in_array($_POST['ui_default'] ?? '', ExamUi::MODES, true) ? $_POST['ui_default'] : ExamUi::MODERN,
        'section_early_next' => !empty($_POST['section_early_next']) ? 1 : 0,
    ];

    if ($pData['opens_at'] !== null && $pData['closes_at'] !== null
        && strtotime($pData['closes_at']) <= strtotime($pData['opens_at'])) {
        $errors[] = 'The closing time has to be after the opening time.';
    }

    $sNames = (array)($_POST['s_name'] ?? []);

    if ($pData['name'] === '' || $pData['code'] === '') {
        $errors[] = 'A pattern needs a name and a code.';
    }
    if (!array_filter($sNames, static fn($n): bool => trim((string)$n) !== '')) {
        $errors[] = 'A pattern needs at least one section.';
    }

    // Time for each section (migration 035): minutes on every section, or
    // on none. With every section timed, the paper's length is their total.
    $sMinutes = (array)($_POST['s_minutes'] ?? []);
    $named = array_keys(array_filter($sNames, static fn($n): bool => trim((string)$n) !== ''));
    $timedCount = count(array_filter($named, static fn($i): bool => (int)($sMinutes[$i] ?? 0) > 0));
    if ($timedCount > 0 && $timedCount < count($named)) {
        $errors[] = 'Give every section its minutes, or leave them all empty for one clock for the whole paper.';
    } elseif ($timedCount > 0) {
        $pData['duration_min'] = array_sum(array_map(static fn($i): int => min(600, (int)$sMinutes[$i]), $named));
    }

    if ($errors === []) {
        try {
            Db::begin();

            if ($id > 0) {
                Db::update('exam_patterns', $pData, 'id = ?', [$id]);
            } else {
                $id = Db::insert('exam_patterns', $pData);
            }

            $sIds     = (array)($_POST['s_id'] ?? []);
            $sTypes   = (array)($_POST['s_type'] ?? []);
            $sCounts  = (array)($_POST['s_count'] ?? []);
            $sMarksC  = (array)($_POST['s_marks_c'] ?? []);
            $sMarksW  = (array)($_POST['s_marks_w'] ?? []);
            $sMarksU  = (array)($_POST['s_marks_u'] ?? []);
            $sPartial = (array)($_POST['s_partial'] ?? []);
            $sP3      = (array)($_POST['s_p3'] ?? []);
            $sP2      = (array)($_POST['s_p2'] ?? []);
            $sP1      = (array)($_POST['s_p1'] ?? []);
            $sPassage = (array)($_POST['s_passage'] ?? []);
            $sSubject = (array)($_POST['s_subject'] ?? []);
            // Each section's rules are named by its key on the screen, which
            // stops matching its position once a section is added or removed.
            $sKeys    = (array)($_POST['s_key'] ?? []);

            $keepIds = [];
            $secNo   = 1;

            foreach ($sNames as $i => $sName) {
                if (trim((string)$sName) === '') {
                    continue;
                }

                // Both enum columns come straight from a select, and a
                // select is only a suggestion. An unlisted value would
                // reach MySQL and come back as a raw driver error rather
                // than anything anyone can act on.
                $type    = isset(QUESTION_TYPES[$sTypes[$i] ?? '']) ? $sTypes[$i] : 'single';
                $partial = in_array($sPartial[$i] ?? '', PARTIAL_SCHEMES, true)
                    ? $sPartial[$i] : 'none';

                $sData = [
                    'pattern_id'            => $id,
                    'section_no'            => $secNo,
                    'name'                  => trim((string)$sName),
                    'question_type'         => $type,
                    'question_count'        => max(1, (int)($sCounts[$i] ?? 1)),
                    'marks_correct'         => (float)($sMarksC[$i] ?? 0),
                    'marks_wrong'           => (float)($sMarksW[$i] ?? 0),
                    'marks_unattempted'     => (float)($sMarksU[$i] ?? 0),
                    'partial_scheme'        => $partial,
                    // Part marks are never negative: a wrong pick is the Wrong mark.
                    'partial_marks_3'       => max(0, (float)($sP3[$i] ?? Scorer::PARTIAL_LADDER['three_of_four'])),
                    'partial_marks_2'       => max(0, (float)($sP2[$i] ?? Scorer::PARTIAL_LADDER['two'])),
                    'partial_marks_1'       => max(0, (float)($sP1[$i] ?? Scorer::PARTIAL_LADDER['one'])),
                    'questions_per_passage' => max(0, (int)($sPassage[$i] ?? 0)),
                    'time_limit_min'        => (int)($sMinutes[$i] ?? 0) > 0 ? min(600, (int)$sMinutes[$i]) : null,
                    'sort_order'            => $secNo,
                ];
                // Written only when the form carried the field. 0 is
                // "any subject", stored as NULL.
                if (array_key_exists($i, $sSubject)) {
                    $sub = (int)$sSubject[$i];
                    $sData['subject_id'] = isset($subjectOptions[$sub]) ? $sub : null;
                }
                $secNo++;

                $sid = (int)($sIds[$i] ?? 0);
                if ($sid > 0) {
                    Db::update('exam_sections', $sData, 'id = ? AND pattern_id = ?', [$sid, $id]);
                    $keepIds[] = $sid;
                } else {
                    $sid = Db::insert('exam_sections', $sData);
                    $keepIds[] = $sid;
                }

                if ($pData['mode'] === 'mock') {
                    Db::run('DELETE FROM pattern_chapter_rules WHERE section_id = ?', [$sid]);
                    
                    $rKey = isset($sKeys[$i]) ? (int)$sKeys[$i] : (int)$i;
                    $rChaps = (array)($_POST["rule_chapter_$rKey"] ?? []);
                    $rDiffs = (array)($_POST["rule_difficulty_$rKey"] ?? []);
                    $rCounts = (array)($_POST["rule_count_$rKey"] ?? []);
                    
                    $ruleSum = 0;
                    $rSort = 1;
                    foreach ($rChaps as $rIdx => $rChap) {
                        $rChap = (int)$rChap;
                        if ($rChap <= 0) {
                            continue;
                        }
                        
                        $rDiff = in_array($rDiffs[$rIdx] ?? '', ['easy', 'medium', 'hard'], true) ? $rDiffs[$rIdx] : null;
                        $rCount = max(1, (int)($rCounts[$rIdx] ?? 1));
                        
                        Db::insert('pattern_chapter_rules', [
                            'section_id'     => $sid,
                            'chapter_id'     => $rChap,
                            'difficulty'     => $rDiff,
                            'question_count' => $rCount,
                            'sort_order'     => $rSort++
                        ]);
                        $ruleSum += $rCount;
                    }
                    
                    if ($ruleSum > 0) {
                        Db::update('exam_sections', ['question_count' => $ruleSum], 'id = ?', [$sid]);
                    }
                }
            }

            // Sections dropped from the form.
            $doomed = Db::all(
                $keepIds === []
                    ? 'SELECT id, name FROM exam_sections WHERE pattern_id = ?'
                    : 'SELECT id, name FROM exam_sections WHERE pattern_id = ? AND id NOT IN ('
                    . implode(',', array_fill(0, count($keepIds), '?')) . ')',
                array_merge([$id], $keepIds)
            );

            // attempt_questions.section_id is ON DELETE SET NULL, so
            // deleting one of these would quietly strip the section name
            // and the marking rule off every paper it ever appeared in.
            // The marks themselves survive — they are stored per answer
            // — but the record of which rule produced them does not, and
            // that record is the entire point of the review screen.
            $blocked = [];
            foreach ($doomed as $d) {
                $used = (int)Db::value(
                    'SELECT COUNT(*) FROM attempt_questions WHERE section_id = ?',
                    [$d['id']]
                );
                if ($used > 0) {
                    $blocked[] = $d['name'];
                } else {
                    Db::run('DELETE FROM exam_sections WHERE id = ?', [$d['id']]);
                }
            }

            if ($blocked !== []) {
                Db::rollback();
                $errors[] = 'These sections have been used in a paper and cannot be '
                    . 'removed: ' . implode(', ', $blocked) . '. Changing their '
                    . 'marks is fine, and affects future papers only — but '
                    . 'deleting one would erase the marking rule from every '
                    . 'attempt that used it. Nothing was saved.';
            } else {
                // Batches this test is set for. None ticked: open to all,
                // as every test was before batches existed.
                $due = schedule_time($_POST['batch_due'] ?? '');
                Db::run('DELETE FROM pattern_batches WHERE pattern_id = ?', [$id]);
                foreach (array_unique(array_map('intval', (array)($_POST['batches'] ?? []))) as $bid) {
                    if ($bid > 0 && Db::value('SELECT 1 FROM batches WHERE id = ?', [$bid])) {
                        Db::insert('pattern_batches', ['pattern_id' => $id, 'batch_id' => $bid, 'due_at' => $due]);
                    }
                }
                Db::commit();
                flash('Pattern saved.', 'success');
                redirect('admin/patterns.php');
            }
        } catch (Throwable $e) {
            Db::rollback();
            error_log('Pattern save failed: ' . $e->getMessage());
            $errors[] = 'Saving failed: ' . error_text($e);
        }
    }

    // Show back what was typed rather than throwing it away.
    $pattern = array_merge($pattern, $pData, ['id' => $id]);
    if ($id > 0) {
        $sections = Db::all(
            'SELECT * FROM exam_sections WHERE pattern_id = ? ORDER BY sort_order, section_no',
            [$id]
        );
        foreach ($sections as &$sec) {
            $sec['rules'] = Db::all(
                'SELECT * FROM pattern_chapter_rules WHERE section_id = ? ORDER BY sort_order',
                [$sec['id']]
            );
        }
        unset($sec);
    }
}

$pageTitle = $id > 0 ? 'Edit pattern' : 'New pattern';
$area      = AREA_ADMIN;
$navKey    = 'patterns';
require __DIR__ . '/../includes/header.php';
?>
<style>
    /* The JEE Advanced part marks under a section. */
    .ladder-row[hidden] { display: none; }
    .ladder-box { display: grid; gap: var(--space-2); padding: var(--space-3) var(--space-4); background: var(--surface-sunken); border-radius: var(--radius); }
    .ladder-box .hint { margin: 0; }
    .ladder-line { display: flex; align-items: center; gap: var(--space-2); font-weight: 400; margin: 0; }
    .ladder-plus { font-weight: 700; color: var(--text-secondary); }
    .ladder-num { width: 80px; flex: none; }
</style>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if ($attemptCount > 0): ?>
    <div class="notice notice-warn">
        This pattern has been used in <?= $attemptCount ?> attempt<?= $attemptCount === 1 ? '' : 's' ?>.
        Changing a section's marks affects future papers only — attempts already
        submitted keep the marks they were given and are never re-marked. A
        section that has appeared in a paper can be edited but not removed.
    </div>
<?php endif; ?>

<form method="post" action="">
    <?= csrf_field() ?>

    <div class="panel">
        <div class="panel-head">Pattern</div>
        <div class="panel-body">
            <div class="field-row">
                <div class="form-group grow-2">
                    <label class="form-label" for="p-name">Name</label>
                    <input type="text" id="p-name" name="name" class="form-control"
                        value="<?= e($pattern['name']) ?>" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-code">Code</label>
                    <input type="text" id="p-code" name="code" class="form-control"
                        value="<?= e($pattern['code']) ?>" required>
                </div>
            </div>

            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="p-mode">Mode</label>
                    <select id="p-mode" name="mode" class="form-control">
                        <option value="practice" <?= $pattern['mode'] === 'practice' ? 'selected' : '' ?>>Practice</option>
                        <option value="mock" <?= $pattern['mode'] === 'mock'     ? 'selected' : '' ?>>Mock</option>
                    </select>
                </div>
                <?php if (count($offeredExams) > 1 || !empty($pattern['category'])): ?>
                <div class="form-group">
                    <label class="form-label" for="p-cat">Listed under (mock)</label>
                    <select id="p-cat" name="category" class="form-control">
                        <option value="">Every exam type</option>
                        <?php foreach ($offeredExams as $cat): ?>
                            <option value="<?= e($cat) ?>" <?= ($pattern['category'] ?? null) === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="form-group">
                    <label class="form-label" for="p-dur">Duration (minutes)</label>
                    <input type="number" id="p-dur" name="duration_min" class="form-control"
                        value="<?= (int)$pattern['duration_min'] ?>" min="1" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-active">Shown to students</label>
                    <select id="p-active" name="is_active" class="form-control">
                        <option value="1" <?= $pattern['is_active'] ? 'selected' : '' ?>>Yes</option>
                        <option value="0" <?= $pattern['is_active'] ? '' : 'selected' ?>>No</option>
                    </select>
                </div>
            </div>

            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="p-ui-allowed">Test screen allowed</label>
                    <?php $ua = $pattern['ui_allowed'] ?? 'both'; ?>
                    <select id="p-ui-allowed" name="ui_allowed" class="form-control">
                        <option value="both" <?= $ua === 'both' ? 'selected' : '' ?>>Both — the student chooses</option>
                        <option value="modern" <?= $ua === 'modern' ? 'selected' : '' ?>>Modern only</option>
                        <option value="exam_center" <?= $ua === 'exam_center' ? 'selected' : '' ?>>Exam Center only</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-ui-default">Default test screen</label>
                    <?php $udf = $pattern['ui_default'] ?? 'modern'; ?>
                    <select id="p-ui-default" name="ui_default" class="form-control">
                        <option value="modern" <?= $udf === 'modern' ? 'selected' : '' ?>>Modern</option>
                        <option value="exam_center" <?= $udf === 'exam_center' ? 'selected' : '' ?>>Exam Center</option>
                    </select>
                </div>
            </div>
            <p class="hint" style="margin-top: 0;">
                Modern is phone-friendly and saves every choice at once. Exam Center is the computer-based exam's own
                screen, with its saving rules; it suits a mock paper, so students practise on what they will see on the day.
                The default is preselected unless the student has saved their own choice.
            </p>

            <div class="form-group">
                <label class="form-label" for="p-desc">Description</label>
                <input type="text" id="p-desc" name="description" class="form-control"
                    value="<?= e($pattern['description']) ?>">
                <p class="hint">For staff. Students never see this.</p>
            </div>

            <?php
            $asInput = static fn(?string $dt): string => $dt ? date('Y-m-d\TH:i', (int)strtotime($dt)) : '';
            ?>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="p-opens">Opens</label>
                    <input type="datetime-local" id="p-opens" name="opens_at" class="form-control"
                        value="<?= e($asInput($pattern['opens_at'] ?? null)) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-closes">Closes</label>
                    <input type="datetime-local" id="p-closes" name="closes_at" class="form-control"
                        value="<?= e($asInput($pattern['closes_at'] ?? null)) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-max">Attempts per student</label>
                    <input type="number" id="p-max" name="max_attempts" class="form-control" min="0"
                        value="<?= (int)($pattern['max_attempts'] ?? 0) ?>">
                </div>
            </div>
            <p class="hint" style="margin-top: 0;">
                All three are optional. Leave the times blank for a test that is always open. A paper ends for
                everyone at the closing time. Attempts are counted by phone number, so a limit other than 0
                makes the phone number compulsory for this test.
            </p>

            <div class="form-group">
                <label class="form-label" for="p-inst">Instructions</label>
                <textarea id="p-inst" name="instructions" class="form-control" rows="4"><?= e($pattern['instructions']) ?></textarea>
                <p class="hint">Shown on the page before the clock starts.</p>
            </div>

            <?php
            $allBatches = Student::batchOptions();
            $assigned = [];
            foreach ($id > 0 ? Db::all('SELECT batch_id, due_at FROM pattern_batches WHERE pattern_id = ?', [$id]) : [] as $r) {
                $assigned[(int)$r['batch_id']] = $r['due_at'];
            }
            if ($allBatches): ?>
                <div class="form-group">
                    <span class="form-label">Set for batches (optional)</span>
                    <div style="display: flex; flex-wrap: wrap; gap: 6px 18px;">
                        <?php foreach ($allBatches as $bid => $bname): ?>
                            <label class="check-inline">
                                <input type="checkbox" name="batches[]" value="<?= (int)$bid ?>" <?= array_key_exists($bid, $assigned) ? 'checked' : '' ?>>
                                <span><?= e($bname) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="form-group" style="max-width: 280px;">
                    <label class="form-label" for="p-due">Due by (optional)</label>
                    <input type="datetime-local" id="p-due" name="batch_due" class="form-control"
                        value="<?= e($asInput($assigned ? reset($assigned) : null)) ?>">
                </div>
                <p class="hint" style="margin-top: 0;">
                    Tick batches and only their students can take this test; it appears on their dashboard under
                    "Set for you" with the due date. Leave all unticked and the test is open to everyone, guests included.
                </p>
            <?php endif; ?>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head panel-head-split">
            <span>Sections</span>
            <button type="button" class="btn btn-sm" id="add-section">Add section</button>
        </div>
        <div class="panel-body" style="padding-bottom: 0;">
            <p class="hint" style="margin-top: 0;">Minutes: give every section its own time and the paper is sat section by section, in this order; when a section's time is up the next opens and the last cannot be opened again. With minutes on every section, the duration above becomes their total. Leave Minutes empty on every section for one clock for the whole paper.</p>
            <label class="check-inline">
                <input type="checkbox" name="section_early_next" value="1" <?= !empty($pattern['section_early_next']) ? 'checked' : '' ?>>
                <span>With minutes on every section, a student may end a section early and go to the next</span>
            </label>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Type</th>
                        <th>Count</th>
                        <th>Minutes</th>
                        <th>Correct</th>
                        <th>Wrong</th>
                        <th>Blank</th>
                        <th>Partial</th>
                        <th>Q/passage</th>
                        <th class="actions"></th>
                    </tr>
                </thead>
                <tbody id="sections-body">
                    <?php
                    if ($sections === []) {
                        $sections = [[
                            'id' => 0,
                            'name' => '',
                            'question_type' => 'single',
                            'question_count' => 10,
                            'marks_correct' => 4,
                            'marks_wrong' => -1,
                            'marks_unattempted' => 0,
                            'partial_scheme' => 'none',
                            'questions_per_passage' => 0,
                        ]];
                    }

                    /** The part-marks row under a section, shown while its Partial is JEE Advanced. */
                    $ladderRow = static function (int $sidx, array $s): string {
                        $l = Scorer::ladder($s);
                        $on = ($s['partial_scheme'] ?? 'none') === 'jee_adv_partial';
                        $num = static fn(string $name, float $v): string =>
                            '<input type="number" name="' . $name . '[]" class="form-control ladder-num" step="0.25" min="0" value="' . e((string)$v) . '" required>';
                        $line = static fn(string $input, string $text): string =>
                            '<label class="ladder-line"><span class="ladder-plus">+</span>' . $input . '<span>' . $text . '</span></label>';
                        return '<tr class="ladder-row" data-sidx="' . $sidx . '"' . ($on ? '' : ' hidden') . '>'
                            . '<td colspan="10"><div class="ladder-box">'
                            . '<strong>JEE Advanced part marks</strong>'
                            . '<p class="hint">When the student picks only right options but not all of them. All right gets the Correct mark; any wrong pick gets the Wrong mark.</p>'
                            . $line($num('s_p3', $l['three_of_four']), 'Four options are right; the student picked three of them')
                            . $line($num('s_p2', $l['two']), 'Three or four are right; the student picked two, both right')
                            . $line($num('s_p1', $l['one']), 'Two or more are right; the student picked one, and it is right')
                            . '</div></td></tr>';
                    };

                    foreach ($sections as $i => $s):
                        $sid    = (int)$s['id'];
                        $locked = in_array($sid, $lockedIds, true);
                        $counts = $available[$s['question_type']] ?? [];
                        $rules  = $s['rules'] ?? [];
                    ?>
                        <tr class="section-row" data-sidx="<?= $i ?>">
                            <td>
                                <input type="hidden" name="s_id[]" value="<?= $sid ?>">
                                <input type="hidden" name="s_key[]" value="<?= $i ?>">
                                <input type="text" name="s_name[]" class="form-control"
                                    value="<?= e($s['name']) ?>" required>
                                <?php if ($locked): ?>
                                    <p class="hint">Used in a paper — editable, not removable.</p>
                                <?php endif; ?>
                            </td>
                            <td>
                                <select name="s_type[]" class="form-control js-sec-type">
                                    <?php foreach (QUESTION_TYPES as $k => $label): ?>
                                        <option value="<?= e($k) ?>" <?= $s['question_type'] === $k ? 'selected' : '' ?>>
                                            <?= e($label) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if ($showSubjects): ?>
                                    <select name="s_subject[]" class="form-control" style="margin-top: var(--space-2);" aria-label="Subject for this section">
                                        <option value="0">Any subject</option>
                                        <?php foreach ($subjectOptions as $subId => $subName): ?>
                                            <option value="<?= (int)$subId ?>" <?= (int)($s['subject_id'] ?? 0) === (int)$subId ? 'selected' : '' ?>><?= e($subName) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php endif; ?>
                            </td>
                            <td>
                                <input type="number" name="s_count[]" class="form-control js-sec-count"
                                    value="<?= (int)$s['question_count'] ?>" min="1" required <?= $rules ? 'readonly' : '' ?>>
                                <p class="hint js-sec-hint">
                                    <?php if ($counts === []): ?>
                                        None available
                                    <?php else:
                                        $bits = [];
                                        foreach ($counts as $cat => $n) {
                                            $bits[] = $cat . ' ' . $n;
                                        }
                                        echo 'Available: ' . e(implode(' · ', $bits));
                                    endif; ?>
                                </p>
                            </td>
                            <td><input type="number" name="s_minutes[]" class="form-control" min="0" max="600" value="<?= (int)($s['time_limit_min'] ?? 0) ?: '' ?>" placeholder="—" aria-label="Minutes for this section" style="width: 80px;"></td>
                            <td><input type="number" name="s_marks_c[]" class="form-control" step="0.01" value="<?= (float)$s['marks_correct'] ?>" required></td>
                            <td><input type="number" name="s_marks_w[]" class="form-control" step="0.01" value="<?= (float)$s['marks_wrong'] ?>" required></td>
                            <td><input type="number" name="s_marks_u[]" class="form-control" step="0.01" value="<?= (float)$s['marks_unattempted'] ?>" required></td>
                            <td>
                                <select name="s_partial[]" class="form-control js-sec-partial">
                                    <option value="none" <?= $s['partial_scheme'] === 'none' ? 'selected' : '' ?>>None</option>
                                    <option value="jee_adv_partial" <?= $s['partial_scheme'] === 'jee_adv_partial' ? 'selected' : '' ?>>JEE Advanced</option>
                                </select>
                            </td>
                            <td><input type="number" name="s_passage[]" class="form-control" min="0" value="<?= (int)$s['questions_per_passage'] ?>"></td>
                            <td class="actions">
                                <?php if ($locked): ?>
                                    <span class="hint">Locked</span>
                                <?php else: ?>
                                    <button type="button" class="btn btn-sm btn-danger js-remove-section">Remove</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?= $ladderRow($i, $s) ?>
                        <?php if ($pattern['mode'] === 'mock'): ?>
                        <tr class="rules-row" data-sidx="<?= $i ?>">
                            <td colspan="10" style="padding: 15px; background: var(--s-line-soft);">
                                <div style="display: flex; gap: 15px; align-items: center; margin-bottom: 8px;">
                                    <strong>Rules</strong>
                                    <span class="hint">Total from rules: <span class="js-rule-total">0</span></span>
                                </div>
                                <table class="table table-sm" style="margin-bottom: 10px; background: var(--s-card);">
                                    <thead>
                                        <tr>
                                            <th>Chapter</th>
                                            <th>Difficulty</th>
                                            <th>Count</th>
                                            <th style="width: 150px;"></th>
                                            <th style="width: 80px;"></th>
                                        </tr>
                                    </thead>
                                    <tbody class="rules-body">
                                        <?php foreach ($rules as $r): ?>
                                            <tr class="rule-row">
                                                <td>
                                                    <select name="rule_chapter_<?= $i ?>[]" class="form-control js-rule-chap" required>
                                                        <option value="">-- Select Chapter --</option>
                                                        <?php foreach ($chaptersByCategory as $cat => $chaps): ?>
                                                            <optgroup label="<?= e($cat) ?>">
                                                                <?php foreach ($chaps as $ch): ?>
                                                                    <option value="<?= $ch['id'] ?>" <?= $r['chapter_id'] == $ch['id'] ? 'selected' : '' ?>><?= e($ch['name']) ?></option>
                                                                <?php endforeach; ?>
                                                            </optgroup>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </td>
                                                <td>
                                                    <select name="rule_difficulty_<?= $i ?>[]" class="form-control js-rule-diff">
                                                        <option value="" <?= $r['difficulty'] === null ? 'selected' : '' ?>>Any</option>
                                                        <option value="easy" <?= $r['difficulty'] === 'easy' ? 'selected' : '' ?>>Easy</option>
                                                        <option value="medium" <?= $r['difficulty'] === 'medium' ? 'selected' : '' ?>>Medium</option>
                                                        <option value="hard" <?= $r['difficulty'] === 'hard' ? 'selected' : '' ?>>Hard</option>
                                                    </select>
                                                </td>
                                                <td>
                                                    <input type="number" name="rule_count_<?= $i ?>[]" class="form-control js-rule-cnt" value="<?= (int)$r['question_count'] ?>" min="1" required style="width: 80px;">
                                                </td>
                                                <td style="vertical-align: middle;">
                                                    <span class="hint js-rule-warn" style="color: var(--s-error); font-size: 13px;"></span>
                                                </td>
                                                <td class="actions" style="vertical-align: middle;">
                                                    <button type="button" class="btn btn-sm btn-danger js-remove-rule">Remove</button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                                <button type="button" class="btn btn-sm js-add-rule" data-sidx="<?= $i ?>">+ Add chapter</button>
                            </td>
                        </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="row">
        <button type="submit" class="btn btn-primary">Save pattern</button>
        <a href="<?= e(url('admin/patterns.php')) ?>" class="btn">Cancel</a>
    </div>
</form>

<template id="section-template">
    <tr class="section-row" data-sidx="0">
        <td>
            <input type="hidden" name="s_id[]" value="0">
            <input type="hidden" name="s_key[]" value="0" class="js-sec-key">
            <input type="text" name="s_name[]" class="form-control" required>
        </td>
        <td>
            <select name="s_type[]" class="form-control js-sec-type">
                <?php foreach (QUESTION_TYPES as $k => $label): ?>
                    <option value="<?= e($k) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($showSubjects): ?>
                <select name="s_subject[]" class="form-control" style="margin-top: var(--space-2);" aria-label="Subject for this section">
                    <option value="0">Any subject</option>
                    <?php foreach ($subjectOptions as $subId => $subName): ?>
                        <option value="<?= (int)$subId ?>"><?= e($subName) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
        </td>
        <td>
            <input type="number" name="s_count[]" class="form-control js-sec-count" value="10" min="1" required>
            <p class="hint js-sec-hint"></p>
        </td>
        <td><input type="number" name="s_minutes[]" class="form-control" min="0" max="600" value="" placeholder="—" aria-label="Minutes for this section" style="width: 80px;"></td>
        <td><input type="number" name="s_marks_c[]" class="form-control" step="0.01" value="4" required></td>
        <td><input type="number" name="s_marks_w[]" class="form-control" step="0.01" value="-1" required></td>
        <td><input type="number" name="s_marks_u[]" class="form-control" step="0.01" value="0" required></td>
        <td>
            <select name="s_partial[]" class="form-control js-sec-partial">
                <option value="none">None</option>
                <option value="jee_adv_partial">JEE Advanced</option>
            </select>
        </td>
        <td><input type="number" name="s_passage[]" class="form-control" min="0" value="0"></td>
        <td class="actions">
            <button type="button" class="btn btn-sm btn-danger js-remove-section">Remove</button>
        </td>
    </tr>
    <?= $ladderRow(0, ['partial_scheme' => 'none']) ?>
    <?php if ($pattern['mode'] === 'mock'): ?>
    <tr class="rules-row" data-sidx="0">
        <td colspan="10" style="padding: 15px; background: var(--s-line-soft);">
            <div style="display: flex; gap: 15px; align-items: center; margin-bottom: 8px;">
                <strong>Rules</strong>
                <span class="hint">Total from rules: <span class="js-rule-total">0</span></span>
            </div>
            <table class="table table-sm" style="margin-bottom: 10px; background: var(--s-card);">
                <thead>
                    <tr>
                        <th>Chapter</th>
                        <th>Difficulty</th>
                        <th>Count</th>
                        <th style="width: 150px;"></th>
                        <th style="width: 80px;"></th>
                    </tr>
                </thead>
                <tbody class="rules-body">
                </tbody>
            </table>
            <button type="button" class="btn btn-sm js-add-rule" data-sidx="0">+ Add chapter</button>
        </td>
    </tr>
    <?php endif; ?>
</template>

<template id="rule-template">
    <tr class="rule-row">
        <td>
            <select name="rule_chapter_0[]" class="form-control js-rule-chap" required>
                <option value="">-- Select Chapter --</option>
                <?php foreach ($chaptersByCategory as $cat => $chaps): ?>
                    <optgroup label="<?= e($cat) ?>">
                        <?php foreach ($chaps as $ch): ?>
                            <option value="<?= $ch['id'] ?>"><?= e($ch['name']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
        </td>
        <td>
            <select name="rule_difficulty_0[]" class="form-control js-rule-diff">
                <option value="">Any</option>
                <option value="easy">Easy</option>
                <option value="medium">Medium</option>
                <option value="hard">Hard</option>
            </select>
        </td>
        <td>
            <input type="number" name="rule_count_0[]" class="form-control js-rule-cnt" value="1" min="1" required style="width: 80px;">
        </td>
        <td style="vertical-align: middle;">
            <span class="hint js-rule-warn" style="color: var(--s-error); font-size: 13px;"></span>
        </td>
        <td class="actions" style="vertical-align: middle;">
            <button type="button" class="btn btn-sm btn-danger js-remove-rule">Remove</button>
        </td>
    </tr>
</template>

<script>
    const ruleAvailable = <?= json_encode($ruleAvailable) ?>;
    let nextSidx = <?= count($sections) + 1 ?>;

    function updateSectionRuleTotal(rulesRow) {
        let total = 0;
        const counts = rulesRow.querySelectorAll('.js-rule-cnt');
        counts.forEach(c => total += parseInt(c.value || 0, 10));
        
        rulesRow.querySelector('.js-rule-total').textContent = total;
        
        const sidx = rulesRow.getAttribute('data-sidx');
        const secRow = document.querySelector(`.section-row[data-sidx="${sidx}"]`);
        if (secRow) {
            const countInput = secRow.querySelector('.js-sec-count');
            if (counts.length > 0) {
                countInput.value = total;
                countInput.readOnly = true;
            } else {
                countInput.readOnly = false;
            }
        }
    }

    function checkRuleAvailability(ruleRow) {
        const rulesRow = ruleRow.closest('.rules-row');
        const sidx = rulesRow.getAttribute('data-sidx');
        const secRow = document.querySelector(`.section-row[data-sidx="${sidx}"]`);
        
        if (!secRow) return;
        
        const secType = secRow.querySelector('.js-sec-type').value;
        const chapId = ruleRow.querySelector('.js-rule-chap').value;
        const diff = ruleRow.querySelector('.js-rule-diff').value || 'any';
        const count = parseInt(ruleRow.querySelector('.js-rule-cnt').value || 0, 10);
        
        const warnEl = ruleRow.querySelector('.js-rule-warn');
        warnEl.innerHTML = '';
        
        if (!chapId) return;
        
        const available = (((ruleAvailable[chapId] || {})[secType] || {})[diff]) || 0;
        if (count > available) {
            warnEl.innerHTML = `&#9888; only ${available} available`;
        }
    }

    document.getElementById('add-section').addEventListener('click', function() {
        var tpl = document.getElementById('section-template');
        var clone = tpl.content.cloneNode(true);
        var sidx = nextSidx++;
        
        clone.querySelectorAll('[data-sidx="0"]').forEach(el => el.setAttribute('data-sidx', sidx));
        clone.querySelector('.js-sec-key').value = sidx;
        
        document.getElementById('sections-body').appendChild(clone);
    });

    document.getElementById('sections-body').addEventListener('click', function(ev) {
        var btnRemoveSec = ev.target.closest('.js-remove-section');
        if (btnRemoveSec) {
            if (document.querySelectorAll('.section-row').length === 1) {
                alert('A pattern needs at least one section.');
                return;
            }
            const sidx = btnRemoveSec.closest('tr').getAttribute('data-sidx');
            btnRemoveSec.closest('tr').remove();
            const rulesRow = document.querySelector(`.rules-row[data-sidx="${sidx}"]`);
            if (rulesRow) rulesRow.remove();
            const ladderRow = document.querySelector(`.ladder-row[data-sidx="${sidx}"]`);
            if (ladderRow) ladderRow.remove();
            return;
        }

        var btnAddRule = ev.target.closest('.js-add-rule');
        if (btnAddRule) {
            var sidx = btnAddRule.getAttribute('data-sidx');
            var tpl = document.getElementById('rule-template');
            var clone = tpl.content.cloneNode(true);
            
            // Fix names
            clone.querySelectorAll('[name^="rule_"]').forEach(el => {
                el.setAttribute('name', el.getAttribute('name').replace('_0[]', `_${sidx}[]`));
            });
            
            var rulesBody = btnAddRule.closest('.rules-row').querySelector('.rules-body');
            rulesBody.appendChild(clone);
            updateSectionRuleTotal(btnAddRule.closest('.rules-row'));
            return;
        }

        var btnRemoveRule = ev.target.closest('.js-remove-rule');
        if (btnRemoveRule) {
            var rulesRow = btnRemoveRule.closest('.rules-row');
            btnRemoveRule.closest('tr').remove();
            updateSectionRuleTotal(rulesRow);
            return;
        }
    });

    document.getElementById('sections-body').addEventListener('input', function(ev) {
        if (ev.target.matches('.js-rule-cnt')) {
            updateSectionRuleTotal(ev.target.closest('.rules-row'));
            checkRuleAvailability(ev.target.closest('.rule-row'));
        }
        if (ev.target.matches('.js-rule-chap, .js-rule-diff')) {
            checkRuleAvailability(ev.target.closest('.rule-row'));
        }
        // The part marks show only for a JEE Advanced section.
        if (ev.target.matches('.js-sec-partial')) {
            const sidx = ev.target.closest('.section-row').getAttribute('data-sidx');
            const ladderRow = document.querySelector(`.ladder-row[data-sidx="${sidx}"]`);
            if (ladderRow) ladderRow.hidden = ev.target.value !== 'jee_adv_partial';
        }
        if (ev.target.matches('.js-sec-type')) {
            const secRow = ev.target.closest('.section-row');
            const sidx = secRow.getAttribute('data-sidx');
            const rulesRow = document.querySelector(`.rules-row[data-sidx="${sidx}"]`);
            if (rulesRow) {
                rulesRow.querySelectorAll('.rule-row').forEach(checkRuleAvailability);
            }
        }
    });

    // Initial calculation
    document.querySelectorAll('.rules-row').forEach(row => {
        updateSectionRuleTotal(row);
        row.querySelectorAll('.rule-row').forEach(checkRuleAvailability);
    });
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>