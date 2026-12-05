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
// An uploaded mock paper's sections are its file's; it is changed on its own page.
if ($id > 0 && ($upload = MockPaper::forPattern($id))) {
    redirect('qbank/mock_paper.php?id=' . (int)$upload['id']);
}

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
    'challenge_hours' => 0,
    'ui_allowed'   => 'both',
    'ui_default'   => ExamUi::MODERN,
    'section_early_next' => 0,
    'strict_mode'  => 0,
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
        // Keys open to challenge after it closes (migration 079); a scheduled paper only.
        'challenge_hours' => min(KeyChallenge::MAX_HOURS, max(0, (int)($_POST['challenge_hours'] ?? 0))),
        'ui_allowed'   => in_array($_POST['ui_allowed'] ?? '', ExamUi::MODES, true) ? $_POST['ui_allowed'] : 'both',
        'ui_default'   => in_array($_POST['ui_default'] ?? '', ExamUi::MODES, true) ? $_POST['ui_default'] : ExamUi::MODERN,
        'section_early_next' => !empty($_POST['section_early_next']) ? 1 : 0,
        // Full screen, leaving it counted (migration 080, decision F60).
        'strict_mode'  => !empty($_POST['strict_mode']) ? 1 : 0,
    ];
    if (!Attempt::strictReady()) {
        unset($pData['strict_mode']);
    }

    if ($pData['opens_at'] !== null && $pData['closes_at'] !== null
        && strtotime($pData['closes_at']) <= strtotime($pData['opens_at'])) {
        $errors[] = 'The closing time has to be after the opening time.';
    }
    if ($pData['challenge_hours'] > 0 && ($pData['mode'] !== 'mock' || $pData['closes_at'] === null)) {
        $errors[] = 'Keys can be challenged only on a mock paper with a closing time: the hours count from its close.';
    }
    if (!KeyChallenge::ready()) {
        unset($pData['challenge_hours']);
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

$isMock  = $pattern['mode'] === 'mock';
$asInput = static fn(?string $dt): string => $dt ? date('Y-m-d\TH:i', (int)strtotime($dt)) : '';
$allBatches = Student::batchOptions();
$assigned = [];
foreach ($id > 0 ? Db::all('SELECT batch_id, due_at FROM pattern_batches WHERE pattern_id = ?', [$id]) : [] as $r) {
    $assigned[(int)$r['batch_id']] = $r['due_at'];
}
if ($sections === []) {
    $sections = [[
        'id' => 0, 'name' => '', 'question_type' => 'single', 'question_count' => 10,
        'marks_correct' => 4, 'marks_wrong' => -1, 'marks_unattempted' => 0,
        'partial_scheme' => 'none', 'questions_per_passage' => 0,
    ]];
}
$banks = [];
foreach ($offeredExams as $ex) {
    $banks[$ex] = ExamBank::sources($ex);
}
$ua  = $pattern['ui_allowed'] ?? 'both';
$udf = $pattern['ui_default'] ?? 'modern';

/** The chapters as options, grouped by course, with one chosen. */
$chapterOptions = static function (int $chosen = 0) use ($chaptersByCategory): string {
    $html = '<option value="">Choose a chapter</option>';
    foreach ($chaptersByCategory as $cat => $chaps) {
        $html .= '<optgroup label="' . e((string)$cat) . '">';
        foreach ($chaps as $ch) {
            $html .= '<option value="' . (int)$ch['id'] . '"' . ((int)$ch['id'] === $chosen ? ' selected' : '') . '>' . e((string)$ch['name']) . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
};

/** One chapter rule under a section; $key names it after its section. */
$ruleRow = static function (string $key, array $r) use ($chapterOptions): string {
    $d = $r['difficulty'] ?? null;
    $opt = static fn(string $v, string $label): string => '<option value="' . $v . '"' . (($d ?? '') === $v ? ' selected' : '') . '>' . $label . '</option>';
    return '<div class="pe-rule rule-row">'
        . '<select name="rule_chapter_' . e($key) . '[]" class="form-control js-rule-chap" required aria-label="Chapter">' . $chapterOptions((int)($r['chapter_id'] ?? 0)) . '</select>'
        . '<select name="rule_difficulty_' . e($key) . '[]" class="form-control js-rule-diff" aria-label="Level">' . $opt('', 'Any level') . $opt('easy', 'Easy') . $opt('medium', 'Medium') . $opt('hard', 'Hard') . '</select>'
        . '<input type="number" name="rule_count_' . e($key) . '[]" class="form-control js-rule-cnt" value="' . (int)($r['question_count'] ?? 1) . '" min="1" required aria-label="Questions">'
        . '<span class="pe-rule-warn js-rule-warn" role="status"></span>'
        . '<button type="button" class="pe-icon-btn js-remove-rule" title="Remove this chapter" aria-label="Remove this chapter">&times;</button>'
        . '</div>';
};

/** One section as a card. The same markup serves the page and the template for a new one. */
$sectionCard = static function (string $key, array $s, bool $locked) use ($showSubjects, $subjectOptions, $ruleRow, $isMock): string {
    $type = (string)($s['question_type'] ?? 'single');
    $partialOn = ($s['partial_scheme'] ?? 'none') === 'jee_adv_partial';
    $rules = $s['rules'] ?? [];
    $l = Scorer::ladder($s);
    $num = static fn(string $name, float $v): string =>
        '<input type="number" name="' . $name . '[]" class="form-control ladder-num" step="0.25" min="0" value="' . e((string)$v) . '" required>';
    $line = static fn(string $input, string $text): string =>
        '<label class="ladder-line"><span class="ladder-plus">+</span>' . $input . '<span>' . $text . '</span></label>';
    ob_start(); ?>
    <section class="pe-sec section-row" data-sidx="<?= e($key) ?>">
        <input type="hidden" name="s_id[]" value="<?= (int)($s['id'] ?? 0) ?>">
        <input type="hidden" name="s_key[]" value="<?= e($key) ?>" class="js-sec-key">
        <div class="pe-sec-head">
            <span class="pe-sec-no js-sec-no" aria-hidden="true"></span>
            <label class="visually-hidden" for="s-name-<?= e($key) ?>">Section name</label>
            <input type="text" id="s-name-<?= e($key) ?>" name="s_name[]" class="pe-sec-name" value="<?= e((string)($s['name'] ?? '')) ?>" required placeholder="Section name, for example Physics: single correct">
            <?php if ($locked): ?><span class="pill" title="Used in a paper: it can be edited, not removed">Used in a paper</span><?php endif; ?>
            <span class="pe-sec-tools">
                <button type="button" class="pe-icon-btn js-move-up" title="Move up" aria-label="Move this section up">&uarr;</button>
                <button type="button" class="pe-icon-btn js-move-down" title="Move down" aria-label="Move this section down">&darr;</button>
                <?php if (!$locked): ?><button type="button" class="pe-icon-btn is-danger js-remove-section" title="Remove this section" aria-label="Remove this section">&times;</button><?php endif; ?>
            </span>
        </div>
        <div class="pe-sec-grid">
            <div class="pe-f pe-f-type">
                <label class="pe-l">Question type</label>
                <select name="s_type[]" class="form-control js-sec-type" aria-label="Question type">
                    <?php foreach (QUESTION_TYPES as $k => $label): ?>
                        <option value="<?= e($k) ?>"<?= $type === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($showSubjects): ?>
                    <select name="s_subject[]" class="form-control" style="margin-top: 6px;" aria-label="Subject for this section">
                        <option value="0">Any subject</option>
                        <?php foreach ($subjectOptions as $subId => $subName): ?>
                            <option value="<?= (int)$subId ?>"<?= (int)($s['subject_id'] ?? 0) === (int)$subId ? ' selected' : '' ?>><?= e($subName) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>
            <div class="pe-f">
                <label class="pe-l">Questions</label>
                <input type="number" name="s_count[]" class="form-control js-sec-count" value="<?= (int)($s['question_count'] ?? 10) ?>" min="1" required aria-label="Questions"<?= $isMock && $rules ? ' readonly' : '' ?>>
                <span class="pe-sub js-sec-hint"></span>
            </div>
            <div class="pe-f">
                <label class="pe-l">Minutes</label>
                <input type="number" name="s_minutes[]" class="form-control" min="0" max="600" value="<?= (int)($s['time_limit_min'] ?? 0) ?: '' ?>" placeholder="—" aria-label="Minutes for this section">
                <span class="pe-sub">Optional</span>
            </div>
            <div class="pe-f pe-f-marks">
                <span class="pe-l">Marks: right / wrong / blank</span>
                <div class="pe-marks">
                    <input type="number" name="s_marks_c[]" class="form-control is-right" step="0.01" value="<?= (float)($s['marks_correct'] ?? 4) ?>" required aria-label="Marks for a right answer" title="Right answer">
                    <input type="number" name="s_marks_w[]" class="form-control is-wrong" step="0.01" value="<?= (float)($s['marks_wrong'] ?? -1) ?>" required aria-label="Marks for a wrong answer" title="Wrong answer">
                    <input type="number" name="s_marks_u[]" class="form-control" step="0.01" value="<?= (float)($s['marks_unattempted'] ?? 0) ?>" required aria-label="Marks for a question left blank" title="Left blank">
                </div>
            </div>
            <div class="pe-f pe-f-part">
                <label class="pe-l">Part marks</label>
                <select name="s_partial[]" class="form-control js-sec-partial" aria-label="Part marks">
                    <option value="none"<?= !$partialOn ? ' selected' : '' ?>>None</option>
                    <option value="jee_adv_partial"<?= $partialOn ? ' selected' : '' ?>>JEE Advanced</option>
                </select>
            </div>
            <div class="pe-f js-passage-field"<?= $type === 'passage' ? '' : ' hidden' ?>>
                <label class="pe-l">Per passage</label>
                <input type="number" name="s_passage[]" class="form-control" min="0" value="<?= (int)($s['questions_per_passage'] ?? 0) ?>" aria-label="Questions per passage">
                <span class="pe-sub">0 = as written</span>
            </div>
        </div>
        <div class="ladder-row" data-sidx="<?= e($key) ?>"<?= $partialOn ? '' : ' hidden' ?>>
            <div class="ladder-box">
                <strong>JEE Advanced part marks</strong>
                <p class="hint">When the student picks only right options but not all of them. All right gets the right-answer mark; any wrong pick gets the wrong-answer mark.</p>
                <?= $line($num('s_p3', $l['three_of_four']), 'Four options are right; the student picked three of them') ?>
                <?= $line($num('s_p2', $l['two']), 'Three or four are right; the student picked two, both right') ?>
                <?= $line($num('s_p1', $l['one']), 'Two or more are right; the student picked one, and it is right') ?>
            </div>
        </div>
        <div class="pe-rules rules-row js-mock-only" data-sidx="<?= e($key) ?>"<?= $isMock ? '' : ' hidden' ?>>
            <div class="pe-rules-head">
                <strong>Chapters to draw from</strong>
                <span class="pe-sub">Total from chapters: <b class="js-rule-total">0</b></span>
            </div>
            <p class="pe-rules-empty js-rules-empty">No chapters chosen: questions come from every chapter of the course.</p>
            <div class="rules-body">
                <?php foreach ($rules as $r): ?><?= $ruleRow($key, $r) ?><?php endforeach; ?>
            </div>
            <button type="button" class="btn btn-sm js-add-rule" data-sidx="<?= e($key) ?>">Add a chapter</button>
        </div>
        <div class="pe-sec-sum js-sec-sum" aria-live="polite"></div>
    </section>
    <?php return (string)ob_get_clean();
};

require __DIR__ . '/../includes/header.php';
?>
<style>
    .pe-top { display: flex; align-items: center; gap: var(--space-3); flex-wrap: wrap; margin-bottom: var(--space-4); }
    .pe-back { color: var(--text-secondary); text-decoration: none; font-size: 14px; }
    .pe-back:hover { color: var(--accent); }
    .pe-layout { display: grid; grid-template-columns: minmax(0, 1fr) 320px; gap: var(--space-5); align-items: start; }
    @media (max-width: 1150px) { .pe-layout { grid-template-columns: minmax(0, 1fr); } }
    .pe-main { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--space-4); min-width: 0; }
    .pe-main > .panel, .pe-aside > .panel { margin: 0; }
    .pe-aside { position: sticky; top: var(--space-4); display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--space-4); min-width: 0; }
    @media (max-width: 1150px) { .pe-aside { position: static; } }
    .pe-step { display: inline-grid; place-items: center; width: 24px; height: 24px; border-radius: 50%; background: var(--accent-soft); color: var(--accent); font-size: 12px; font-weight: 700; margin-right: 8px; }
    .pe-l { display: block; font-size: 12px; font-weight: 600; color: var(--text-secondary); margin-bottom: 4px; }
    .pe-sub { display: block; font-size: 12px; color: var(--text-muted); margin-top: 4px; line-height: 1.35; }
    .pe-sub.is-warn { color: var(--state-warning); }
    .pe-grid2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: var(--space-3) var(--space-4); }
    .pe-name { font-size: 20px; font-weight: 600; }
    .pe-code { font-family: var(--font-mono); font-size: 13px; }

    /* Choice cards: kind of pattern, test screen */
    .pe-choices { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: var(--space-3); }
    .pe-choice { position: relative; display: block; margin: 0; cursor: pointer; }
    .pe-choice input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .pe-choice > span { display: block; height: 100%; padding: var(--space-3) var(--space-4); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); }
    .pe-choice b { display: block; color: var(--text-primary); font-size: 15px; margin-bottom: 2px; }
    .pe-choice small { display: block; color: var(--text-muted); font-size: 13px; line-height: 1.4; font-weight: 400; }
    .pe-choice:hover > span { border-color: var(--border-strong); }
    .pe-choice input:checked + span { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); background: var(--accent-soft); }
    .pe-choice input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: 2px; }

    /* Sections */
    .pe-timing { display: flex; flex-wrap: wrap; gap: var(--space-2) var(--space-4); align-items: center; justify-content: space-between; padding: var(--space-3) var(--space-4); border-bottom: 1px solid var(--border); background: var(--surface-sunken); font-size: 14px; }
    .pe-timing-text { color: var(--text-secondary); }
    .pe-timing-text.is-warn { color: var(--state-warning); }
    .pe-timing [hidden] { display: none; }
    .pe-secs { display: grid; gap: var(--space-3); padding: var(--space-4); }
    .pe-sec { border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); overflow: hidden; }
    .pe-sec:focus-within { border-color: var(--border-strong); }
    .pe-sec-head { display: flex; align-items: center; gap: var(--space-2); padding: var(--space-3) var(--space-4); border-bottom: 1px solid var(--border); background: var(--surface-sunken); }
    .pe-sec-no { flex: 0 0 auto; display: inline-grid; place-items: center; min-width: 28px; height: 28px; border-radius: 8px; background: var(--accent); color: var(--text-on-accent); font-weight: 700; font-size: 13px; }
    .pe-sec-name { flex: 1; min-width: 0; border: 1px solid transparent; border-radius: var(--radius); background: transparent; color: var(--text-primary); font: inherit; font-size: 15px; font-weight: 600; padding: 6px 8px; }
    .pe-sec-name:hover { border-color: var(--border); }
    .pe-sec-name:focus { outline: none; border-color: var(--accent); background: var(--surface-raised); box-shadow: 0 0 0 3px var(--accent-soft); }
    .pe-sec-tools { display: inline-flex; gap: 2px; flex: 0 0 auto; }
    .pe-icon-btn { display: inline-grid; place-items: center; width: 30px; height: 30px; border: 1px solid transparent; border-radius: var(--radius); background: transparent; color: var(--text-secondary); font: inherit; font-size: 16px; line-height: 1; cursor: pointer; }
    .pe-icon-btn:hover, .pe-icon-btn:focus-visible { background: var(--surface-raised); border-color: var(--border); color: var(--text-primary); }
    .pe-icon-btn.is-danger:hover { color: var(--state-danger); }
    .pe-icon-btn[disabled] { opacity: .35; cursor: default; }
    .pe-sec-grid { display: flex; flex-wrap: wrap; gap: var(--space-3) var(--space-4); padding: var(--space-4); align-items: flex-start; }
    .pe-sec-grid > .pe-f { flex: 1 1 85px; min-width: 0; max-width: 240px; }
    .pe-sec-grid > .pe-f-type { flex: 2 1 170px; max-width: none; }
    .pe-sec-grid > .pe-f-marks { flex: 2 1 200px; max-width: none; }
    .pe-sec-grid > .pe-f-part { flex: 1 1 130px; }
    .pe-sec-grid > [hidden] { display: none; }
    .pe-marks { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; }
    .pe-marks .is-right { border-left: 3px solid var(--state-success); }
    .pe-marks .is-wrong { border-left: 3px solid var(--state-danger); }
    .pe-sec .ladder-row { padding: 0 var(--space-4) var(--space-4); }
    .pe-sec .ladder-row[hidden], .pe-rules[hidden] { display: none; }
    .ladder-box { display: grid; gap: var(--space-2); padding: var(--space-3) var(--space-4); background: var(--surface-sunken); border-radius: var(--radius); }
    .ladder-box .hint { margin: 0; }
    .ladder-line { display: flex; align-items: center; gap: var(--space-2); font-weight: 400; margin: 0; font-size: 14px; }
    .ladder-plus { font-weight: 700; color: var(--text-secondary); }
    .ladder-num { width: 80px; flex: none; }
    .pe-rules { margin: 0 var(--space-4) var(--space-4); padding: var(--space-3) var(--space-4); border: 1px dashed var(--border-strong); border-radius: var(--radius); display: grid; gap: var(--space-2); }
    .pe-rules-head { display: flex; justify-content: space-between; align-items: baseline; gap: var(--space-2); flex-wrap: wrap; }
    .pe-rules-head .pe-sub { margin: 0; }
    .pe-rules-empty { margin: 0; font-size: 13px; color: var(--text-muted); }
    .pe-rules-empty[hidden] { display: none; }
    .rules-body { display: grid; gap: 6px; }
    .rules-body:empty { display: none; }
    .pe-rule { display: grid; grid-template-columns: minmax(0, 2.4fr) minmax(110px, 1fr) 80px minmax(0, 1fr) 30px; gap: 6px; align-items: center; }
    @media (max-width: 700px) { .pe-rule { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 70px 30px; } .pe-rule .js-rule-chap { grid-column: 1 / -1; } .pe-rule-warn { grid-column: 1 / -1; order: 5; } }
    .pe-rule-warn { font-size: 12px; color: var(--state-warning); }
    .pe-rules .btn { justify-self: start; }
    .pe-sec-sum { padding: var(--space-2) var(--space-4); border-top: 1px solid var(--border); font-size: 13px; color: var(--text-muted); font-variant-numeric: tabular-nums; }
    .pe-add { display: block; width: calc(100% - 2 * var(--space-4)); margin: 0 var(--space-4) var(--space-4); padding: var(--space-3); border: 2px dashed var(--border-strong); border-radius: var(--radius-lg); background: transparent; color: var(--accent); font: inherit; font-weight: 600; cursor: pointer; }
    .pe-add:hover { border-color: var(--accent); background: var(--accent-soft); }

    /* Who and when */
    .pe-switch { display: flex; align-items: flex-start; gap: var(--space-3); margin: 0 0 var(--space-4); cursor: pointer; font-weight: 400; }
    .pe-switch input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .pe-switch .track { flex: 0 0 auto; width: 42px; height: 24px; border-radius: 12px; background: var(--border-strong); position: relative; transition: background .15s; margin-top: 1px; }
    .pe-switch .track::after { content: ''; position: absolute; left: 3px; top: 3px; width: 18px; height: 18px; border-radius: 50%; background: var(--surface-raised); transition: transform .15s; box-shadow: var(--shadow-sm); }
    .pe-switch input:checked + .track { background: var(--state-success); }
    .pe-switch input:checked + .track::after { transform: translateX(18px); }
    .pe-switch input:focus-visible + .track { outline: 2px solid var(--accent); outline-offset: 2px; }
    .pe-switch b { display: block; color: var(--text-primary); }
    .pe-switch small { display: block; color: var(--text-muted); font-size: 13px; }
    .pe-note { margin: var(--space-3) 0 0; padding: var(--space-2) var(--space-3); border-radius: var(--radius); background: var(--surface-sunken); font-size: 13px; color: var(--text-secondary); }
    .pe-note.is-warn { background: var(--state-warning-soft); color: var(--state-warning); }
    .pe-batches { display: flex; flex-wrap: wrap; gap: var(--space-2); }
    .pe-batches label { margin: 0; cursor: pointer; }
    .pe-batches input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .pe-batches span { display: inline-block; padding: 5px 12px; border-radius: var(--radius-pill); border: 1px solid var(--border); background: var(--surface-raised); color: var(--text-secondary); font-size: 13px; }
    .pe-batches input:checked + span { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); font-weight: 600; }
    .pe-batches input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: 2px; }

    /* Summary */
    .pe-figs { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-2); }
    .pe-figs div { padding: var(--space-3); border: 1px solid var(--border); border-radius: var(--radius); text-align: center; }
    .pe-figs b { display: block; font-size: 22px; font-variant-numeric: tabular-nums; color: var(--text-primary); }
    .pe-figs span { font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted); }
    .pe-break { list-style: none; margin: var(--space-3) 0 0; padding: 0; display: grid; gap: 4px; }
    .pe-break li { display: flex; justify-content: space-between; gap: var(--space-2); font-size: 13px; color: var(--text-secondary); }
    .pe-break li span:first-child { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .pe-break li span:last-child { font-variant-numeric: tabular-nums; white-space: nowrap; color: var(--text-primary); }
    .pe-warns { list-style: none; margin: var(--space-3) 0 0; padding: 0; display: grid; gap: 6px; }
    .pe-warns:empty { display: none; }
    .pe-warns li { font-size: 13px; line-height: 1.4; padding: 6px 10px; border-radius: var(--radius); background: var(--state-warning-soft); color: var(--state-warning); }
    .pe-ok { margin: var(--space-3) 0 0; font-size: 13px; color: var(--state-success); }
    .pe-save { display: grid; gap: var(--space-2); margin-top: var(--space-4); }
    .pe-save .btn { width: 100%; justify-content: center; }
    .pe-save small { text-align: center; color: var(--text-faint); font-size: 12px; }
</style>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="pe-top">
    <a class="pe-back" href="<?= e(url('admin/patterns.php')) ?>">&larr; All patterns</a>
    <span class="pill <?= $pattern['is_active'] ? 'pill-ok' : 'pill-warn' ?>"><?= $pattern['is_active'] ? 'On for students' : 'Hidden from students' ?></span>
    <?php if ($attemptCount > 0): ?><span class="hint" style="margin: 0;">Used in <?= $attemptCount ?> paper<?= $attemptCount === 1 ? '' : 's' ?></span><?php endif; ?>
</div>

<?php if ($attemptCount > 0): ?>
    <div class="notice notice-warn">
        This pattern has been used in <?= $attemptCount ?> attempt<?= $attemptCount === 1 ? '' : 's' ?>.
        Changing a section's marks affects future papers only — attempts already
        submitted keep the marks they were given and are never re-marked. A
        section that has appeared in a paper can be edited but not removed.
    </div>
<?php endif; ?>

<form method="post" action="" id="pe-form">
    <?= csrf_field() ?>
    <div class="pe-layout">
        <div class="pe-main">

            <div class="panel">
                <div class="panel-head"><span class="pe-step">1</span>The paper</div>
                <div class="panel-body" style="display: grid; gap: var(--space-4);">
                    <div class="pe-grid2" style="grid-template-columns: minmax(0, 2fr) minmax(160px, 1fr);">
                        <div class="form-group" style="margin: 0;">
                            <label class="form-label" for="p-name">Name</label>
                            <input type="text" id="p-name" name="name" class="form-control pe-name" value="<?= e($pattern['name']) ?>" required placeholder="For example JEE Main full paper">
                        </div>
                        <div class="form-group" style="margin: 0;">
                            <label class="form-label" for="p-code">Code</label>
                            <input type="text" id="p-code" name="code" class="form-control pe-code" value="<?= e($pattern['code']) ?>" required data-new="<?= $id > 0 ? '0' : '1' ?>">
                            <span class="pe-sub">A short name for staff; made from the name.</span>
                        </div>
                    </div>
                    <div>
                        <span class="form-label">Kind</span>
                        <div class="pe-choices" role="radiogroup" aria-label="Kind">
                            <label class="pe-choice"><input type="radio" name="mode" value="practice"<?= !$isMock ? ' checked' : '' ?>><span><b>Practice pattern</b><small>The marking and length of chapter practice. The student picks the chapters.</small></span></label>
                            <label class="pe-choice"><input type="radio" name="mode" value="mock"<?= $isMock ? ' checked' : '' ?>><span><b>Mock paper</b><small>A full paper on the list of mock tests, with chapters you choose for each section.</small></span></label>
                        </div>
                    </div>
                    <div class="pe-grid2">
                        <?php if (count($offeredExams) > 1 || !empty($pattern['category'])): ?>
                            <div class="form-group" style="margin: 0;">
                                <label class="form-label" for="p-cat">Listed under</label>
                                <select id="p-cat" name="category" class="form-control">
                                    <option value="">Every course</option>
                                    <?php foreach ($offeredExams as $cat): ?>
                                        <option value="<?= e($cat) ?>" <?= ($pattern['category'] ?? null) === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="pe-sub js-cat-hint"></span>
                            </div>
                        <?php endif; ?>
                        <div class="form-group" style="margin: 0;">
                            <label class="form-label" for="p-dur">Minutes for the whole paper</label>
                            <input type="number" id="p-dur" name="duration_min" class="form-control" value="<?= (int)$pattern['duration_min'] ?>" min="1" required>
                            <span class="pe-sub js-dur-hint"></span>
                        </div>
                    </div>
                    <div class="form-group" style="margin: 0;">
                        <label class="form-label" for="p-desc">Description <span class="cell-sub">for staff only</span></label>
                        <input type="text" id="p-desc" name="description" class="form-control" value="<?= e($pattern['description']) ?>" placeholder="One line that tells staff what this is">
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head panel-head-split"><span><span class="pe-step">2</span>Sections and marks</span><span class="cell-sub">In the order students see them</span></div>
                <div class="pe-timing">
                    <span class="pe-timing-text js-timing" aria-live="polite"></span>
                    <label class="check-inline js-early" style="margin: 0;">
                        <input type="checkbox" name="section_early_next" value="1" <?= !empty($pattern['section_early_next']) ? 'checked' : '' ?>>
                        <span>A student may end a section early and go to the next</span>
                    </label>
                </div>
                <div class="pe-secs" id="sections-body">
                    <?php foreach ($sections as $i => $s): ?>
                        <?= $sectionCard((string)$i, $s, in_array((int)$s['id'], $lockedIds, true)) ?>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="pe-add" id="add-section">+ Add a section</button>
            </div>

            <div class="panel">
                <div class="panel-head"><span class="pe-step">3</span>Test screen</div>
                <div class="panel-body">
                    <div class="pe-choices" role="radiogroup" aria-label="Test screen allowed">
                        <label class="pe-choice"><input type="radio" name="ui_allowed" value="both"<?= $ua === 'both' ? ' checked' : '' ?>><span><b>Both</b><small>The student chooses Modern or Exam Center.</small></span></label>
                        <label class="pe-choice"><input type="radio" name="ui_allowed" value="modern"<?= $ua === 'modern' ? ' checked' : '' ?>><span><b>Modern only</b><small>Phone-friendly; every choice is saved at once.</small></span></label>
                        <label class="pe-choice"><input type="radio" name="ui_allowed" value="exam_center"<?= $ua === 'exam_center' ? ' checked' : '' ?>><span><b>Exam Center only</b><small>The computer-based exam's own screen and saving rules. For computers.</small></span></label>
                    </div>
                    <div class="form-group js-ui-default" style="margin: var(--space-4) 0 0; max-width: 320px;">
                        <label class="form-label" for="p-ui-default">Picked first</label>
                        <select id="p-ui-default" name="ui_default" class="form-control">
                            <option value="modern" <?= $udf === 'modern' ? 'selected' : '' ?>>Modern</option>
                            <option value="exam_center" <?= $udf === 'exam_center' ? 'selected' : '' ?>>Exam Center</option>
                        </select>
                        <span class="pe-sub">Unless the student has saved a choice of their own.</span>
                    </div>
                    <?php if (Attempt::strictReady()): ?>
                        <label class="check-inline" style="margin-top: var(--space-4);">
                            <input type="checkbox" name="strict_mode" value="1" <?= !empty($pattern['strict_mode']) ? 'checked' : '' ?>>
                            <span><b>Strict mode</b>: sat in full screen; leaving it covers the paper and is counted for you to see, and copying is off. Nothing is handed in for it, and an iPhone cannot go full screen.</span>
                        </label>
                    <?php endif; ?>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head"><span class="pe-step">4</span>Who can sit it, and when</div>
                <div class="panel-body">
                    <label class="pe-switch">
                        <input type="checkbox" name="is_active" value="1"<?= $pattern['is_active'] ? ' checked' : '' ?>>
                        <span class="track" aria-hidden="true"></span>
                        <span><b>Shown to students</b><small>Off keeps it as a draft that no student can start.</small></span>
                    </label>
                    <div class="pe-grid2">
                        <div class="form-group" style="margin: 0;">
                            <label class="form-label" for="p-opens">Opens</label>
                            <input type="datetime-local" id="p-opens" name="opens_at" class="form-control" value="<?= e($asInput($pattern['opens_at'] ?? null)) ?>">
                        </div>
                        <div class="form-group" style="margin: 0;">
                            <label class="form-label" for="p-closes">Closes</label>
                            <input type="datetime-local" id="p-closes" name="closes_at" class="form-control" value="<?= e($asInput($pattern['closes_at'] ?? null)) ?>">
                        </div>
                        <div class="form-group" style="margin: 0;">
                            <label class="form-label" for="p-max">Attempts per student</label>
                            <input type="number" id="p-max" name="max_attempts" class="form-control" min="0" value="<?= (int)($pattern['max_attempts'] ?? 0) ?>">
                            <span class="pe-sub">0 = no limit. A limit asks a guest for a phone number.</span>
                        </div>
                        <?php if (KeyChallenge::ready()): ?>
                        <div class="form-group" style="margin: 0;">
                            <label class="form-label" for="p-chal">Keys open to challenge</label>
                            <input type="number" id="p-chal" name="challenge_hours" class="form-control" min="0" max="<?= KeyChallenge::MAX_HOURS ?>" value="<?= (int)($pattern['challenge_hours'] ?? 0) ?>">
                            <span class="pe-sub">Hours after it closes in which students may challenge a key; results say Provisional until then. 0 = none.</span>
                        </div>
                        <?php endif; ?>
                    </div>
                    <p class="pe-note js-when" aria-live="polite"></p>

                    <?php if ($allBatches): ?>
                        <div style="margin-top: var(--space-4);">
                            <span class="form-label">Set for batches <span class="cell-sub">optional</span></span>
                            <div class="pe-batches">
                                <?php foreach ($allBatches as $bid => $bname): ?>
                                    <label><input type="checkbox" name="batches[]" value="<?= (int)$bid ?>" <?= array_key_exists($bid, $assigned) ? 'checked' : '' ?>><span><?= e($bname) ?></span></label>
                                <?php endforeach; ?>
                            </div>
                            <div class="form-group" style="margin: var(--space-3) 0 0; max-width: 280px;">
                                <label class="form-label" for="p-due">Due by <span class="cell-sub">optional</span></label>
                                <input type="datetime-local" id="p-due" name="batch_due" class="form-control" value="<?= e($asInput($assigned ? reset($assigned) : null)) ?>">
                            </div>
                            <p class="pe-sub js-batch-note"></p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head"><span class="pe-step">5</span>Instructions</div>
                <div class="panel-body">
                    <label class="visually-hidden" for="p-inst">Instructions</label>
                    <textarea id="p-inst" name="instructions" class="form-control" rows="5" placeholder="Shown on the page before the clock starts, for example what to bring or how the paper is marked."><?= e($pattern['instructions']) ?></textarea>
                    <span class="pe-sub">Shown to the student before the clock starts. The marks of each section are shown with it anyway.</span>
                </div>
            </div>
        </div>

        <aside class="pe-aside">
            <div class="panel">
                <div class="panel-head">This paper</div>
                <div class="panel-body">
                    <div class="pe-figs">
                        <div><b id="pe-q">0</b><span>Questions</span></div>
                        <div><b id="pe-m">0</b><span>Full marks</span></div>
                        <div><b id="pe-t">0</b><span>Minutes</span></div>
                        <div><b id="pe-s">0</b><span>Sections</span></div>
                    </div>
                    <ul class="pe-break" id="pe-break"></ul>
                    <ul class="pe-warns" id="pe-warns"></ul>
                    <p class="pe-ok" id="pe-ok" hidden>Nothing to check.</p>
                    <div class="pe-save">
                        <button type="submit" class="btn btn-primary">Save pattern</button>
                        <a href="<?= e(url('admin/patterns.php')) ?>" class="btn">Cancel</a>
                        <small>Ctrl + S saves</small>
                    </div>
                </div>
            </div>
        </aside>
    </div>
</form>

<template id="section-template"><?= $sectionCard('__KEY__', ['partial_scheme' => 'none', 'question_type' => 'single', 'question_count' => 10, 'marks_correct' => 4, 'marks_wrong' => -1, 'marks_unattempted' => 0], false) ?></template>
<template id="rule-template"><?= $ruleRow('__KEY__', ['question_count' => 1]) ?></template>

<script type="application/json" id="pe-data"><?= json_encode([
    'available'     => $available,
    'ruleAvailable' => $ruleAvailable,
    'banks'         => $banks,
    'types'         => QUESTION_TYPES,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= e(asset_url('assets/js/pattern-editor.js')) ?>"></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
