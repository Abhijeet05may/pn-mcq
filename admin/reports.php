<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$id = (int)($_GET['id'] ?? 0);
if ($id === 0) {
    $pageTitle = 'Reports';
    $area = AREA_ADMIN;
    $navKey = 'reports';
    require __DIR__ . '/../includes/header.php';
    ?>
    <div class="panel">
        <div class="panel-head">Reports Overview</div>
        <div class="panel-body">
            <p style="color: var(--text-muted);">
                General performance reports are coming soon. To view a detailed, printable performance report for a specific student, please go to the <strong>Attempts</strong> tab, view an attempt, and click <strong>Printable Report</strong>.
            </p>
        </div>
    </div>
    <?php
    require __DIR__ . '/../includes/footer.php';
    exit;
}

$attempt = Attempt::find($id);

if (!$attempt) {
    flash('Attempt not found.', 'error');
    redirect('admin/attempts.php');
}

$attempt['chapter_name'] = $attempt['chapter_id']
    ? Db::value('SELECT name FROM chapters WHERE id = ?', [$attempt['chapter_id']])
    : null;
$attempt['pattern_name'] = $attempt['pattern_id']
    ? Db::value('SELECT name FROM exam_patterns WHERE id = ?', [$attempt['pattern_id']])
    : null;

$questions = Attempt::questions($id, true);
$answers = Attempt::answers($id, true);
$passages = Attempt::passages($questions);

$showSolutions = get_setting('show_solutions_after') !== '0';

// Calculate chapter-wise breakdown
$sections = [];
foreach ($questions as $q) {
    $chapId = $q['chapter_id'] ?? 0;
    $chapName = $q['chapter_name'] ?: 'Paper';
    
    if (!isset($sections[$chapId])) {
        $sections[$chapId] = [
            'name' => $chapName,
            'total' => 0,
            'attempted' => 0,
            'correct' => 0,
            'wrong' => 0,
            'partial' => 0,
            'marks' => 0.0,
            'max_marks' => 0.0
        ];
    }
    
    $sections[$chapId]['total']++;
    $sections[$chapId]['max_marks'] += (float)$q['marks_correct'];
    
    $ans = $answers[$q['id']] ?? null;
    if ($ans && $ans['result'] !== 'unattempted') {
        $sections[$chapId]['attempted']++;
        if ($ans['result'] === 'correct') {
            $sections[$chapId]['correct']++;
        } elseif ($ans['result'] === 'wrong') {
            $sections[$chapId]['wrong']++;
        } elseif ($ans['result'] === 'partial') {
            $sections[$chapId]['partial']++;
        }
        $sections[$chapId]['marks'] += (float)$ans['marks_awarded'];
    }
}

$instituteName = get_setting('institute_name') ?? 'Physics Navigator';

$pageTitle = 'Report: ' . $attempt['student_name'];
$area = AREA_ADMIN;
$navKey = 'attempts';
require __DIR__ . '/../includes/header.php';
?>

<style>
    .report-sheet {
        background: var(--surface-page);
        padding: var(--space-6);
        border: 1px solid var(--border);
        border-radius: var(--radius);
        box-shadow: var(--shadow-sm);
        color: var(--text-primary);
        font-family: var(--font-ui);
    }
    .report-header {
        text-align: center;
        border-bottom: 2px solid var(--text-primary);
        padding-bottom: var(--space-4);
        margin-bottom: var(--space-5);
    }
    .report-title {
        font-size: 28px;
        font-weight: 800;
        margin: 0;
        letter-spacing: -0.5px;
    }
    .report-subtitle {
        font-size: 14px;
        color: var(--text-secondary);
        margin-top: 4px;
        text-transform: uppercase;
        letter-spacing: 1px;
    }
    .report-meta {
        display: flex;
        justify-content: space-between;
        margin-bottom: var(--space-6);
    }
    .meta-box {
        flex: 1;
    }
    .meta-label {
        font-size: 11px;
        text-transform: uppercase;
        color: var(--text-secondary);
        margin-bottom: 2px;
        font-weight: 700;
    }
    .meta-value {
        font-size: 16px;
        font-weight: 600;
    }
    .report-table {
        width: 100%;
        border-collapse: collapse;
        margin-bottom: var(--space-6);
    }
    .report-table th, .report-table td {
        border: 1px solid var(--border);
        padding: 10px 14px;
        text-align: center;
    }
    .report-table th {
        background: var(--surface-sunken);
        font-weight: 700;
        font-size: 13px;
        text-transform: uppercase;
    }
    .report-table td {
        font-size: 15px;
    }
    .report-table th.text-left, .report-table td.text-left {
        text-align: left;
    }
    .report-summary {
        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: var(--space-6);
        padding: var(--space-4);
        background: var(--surface-sunken);
        border: 1px solid var(--border);
        border-radius: 4px;
    }
    .summary-item {
        text-align: center;
    }
    .summary-val {
        font-size: 24px;
        font-weight: 700;
    }
    .summary-lbl {
        font-size: 11px;
        text-transform: uppercase;
        color: var(--text-secondary);
        font-weight: 700;
    }

    @media print {
        body {
            background: var(--surface-page);
            padding: 0;
            margin: 0;
        }
        .sidebar, .header, .btn, .no-print {
            display: none !important;
        }
        .main-col {
            margin-left: 0 !important;
            padding: 0 !important;
        }
        .report-sheet {
            border: none;
            box-shadow: none;
            padding: 0;
        }
        .review-q {
            page-break-inside: avoid;
            margin-bottom: 20px;
        }
        .section-head {
            page-break-after: avoid;
        }
    }
</style>

<div class="no-print" style="margin-bottom: var(--space-4); display: flex; justify-content: space-between;">
    <a href="attempt_view.php?id=<?= $attempt['id'] ?>" class="btn">&larr; Back to Attempt</a>
    <button type="button" class="btn btn-primary" onclick="window.print()">Print Report</button>
</div>

<div class="report-sheet">
    <div class="report-header">
        <h1 class="report-title"><?= e($instituteName) ?></h1>
        <div class="report-subtitle">Detailed Performance Report</div>
    </div>

    <div class="report-meta">
        <div class="meta-box">
            <div class="meta-label">Student Name</div>
            <div class="meta-value"><?= e($attempt['student_name']) ?></div>
            <?php if ($attempt['phone']): ?>
                <div style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;">Ph: <?= e($attempt['phone']) ?></div>
            <?php endif; ?>
        </div>
        <div class="meta-box" style="text-align: center;">
            <div class="meta-label">Test Name</div>
            <div class="meta-value"><?= e($attempt['mode'] === 'practice' ? $attempt['chapter_name'] : $attempt['pattern_name']) ?></div>
            <div style="font-size: 13px; color: var(--text-secondary); margin-top: 2px; text-transform: capitalize;"><?= e($attempt['mode']) ?> Mode</div>
        </div>
        <div class="meta-box" style="text-align: right;">
            <div class="meta-label">Submitted On</div>
            <div class="meta-value"><?= date('d M Y, h:i A', strtotime((string)$attempt['submitted_at'] ?: (string)$attempt['started_at'])) ?></div>
            <div style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;">Attempt #<?= $attempt['id'] ?></div>
        </div>
    </div>

    <table class="report-table">
        <thead>
            <tr>
                <th class="text-left">Chapter</th>
                <th>Total Qs</th>
                <th>Attempted</th>
                <th>Correct</th>
                <th>Wrong</th>
                <th>Marks</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($sections as $sec): ?>
                <tr>
                    <td class="text-left" style="font-weight: 600;"><?= e($sec['name']) ?></td>
                    <td><?= $sec['total'] ?></td>
                    <td><?= $sec['attempted'] ?></td>
                    <td style="color: var(--state-success); font-weight: 600;"><?= $sec['correct'] ?></td>
                    <td style="color: var(--state-danger); font-weight: 600;"><?= $sec['wrong'] ?></td>
                    <td style="font-weight: 700;"><?= $sec['marks'] ?> <span style="font-size: 12px; color: var(--text-muted); font-weight: 400;">/ <?= $sec['max_marks'] ?></span></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div class="report-summary">
        <div class="summary-item">
            <div class="summary-val"><?= (int)$attempt['attempted_count'] ?> / <?= (int)$attempt['total_questions'] ?></div>
            <div class="summary-lbl">Attempted</div>
        </div>
        <div class="summary-item">
            <div class="summary-val" style="color: var(--state-success);"><?= (int)$attempt['correct_count'] ?></div>
            <div class="summary-lbl">Total Correct</div>
        </div>
        <div class="summary-item">
            <div class="summary-val" style="color: var(--state-danger);"><?= (int)$attempt['wrong_count'] ?></div>
            <div class="summary-lbl">Total Wrong</div>
        </div>
        <div class="summary-item" style="border-left: 2px solid var(--border); padding-left: var(--space-6);">
            <div class="summary-val" style="font-size: 32px;"><?= (float)$attempt['score'] ?> <span style="font-size: 16px; color: var(--text-muted);">/ <?= (float)$attempt['max_score'] ?></span></div>
            <div class="summary-lbl" style="font-size: 13px;">Final Score</div>
        </div>
    </div>
    
    <div style="margin-top: 40px; text-align: center; font-size: 12px; color: var(--text-muted);" class="no-print">
        Generated by <?= e($instituteName) ?> Testing Portal
    </div>

    <div style="margin-top: var(--space-6); border-top: 2px solid var(--text-primary); padding-top: var(--space-6);">
        <?php
        $currentSection = false;
        foreach ($questions as $idx => $q):
            $qid     = (int)$q['id'];
            $ans     = $answers[$qid] ?? null;
            $awarded = $ans !== null
                ? (float)$ans['marks_awarded']
                : (float)$q['marks_unattempted'];

            $given    = $ans['answer_value'] ?? null;
            $correct  = parse_options((string)($q['correct_options'] ?? ''));
            $chosen   = parse_options((string)($given ?? ''));
            $inFigure = !empty($q['options_in_figure']);

            if ($q['section_id'] !== $currentSection):
                $currentSection = $q['section_id'];
        ?>
                <div class="section-head" style="margin-top: var(--space-6);">
                    <h3 style="font-size: 20px; margin-bottom: 4px;"><?= e($q['section_name'] ?: 'Questions') ?></h3>
                    <p class="hint">
                        Correct +<?= (float)$q['marks_correct'] ?> ·
                        wrong <?= (float)$q['marks_wrong'] ?> ·
                        blank <?= (float)$q['marks_unattempted'] ?>
                        <?= ($q['partial_scheme'] ?? 'none') === 'jee_adv_partial' ? ' · JEE Advanced partial credit' : '' ?>
                    </p>
                </div>
            <?php endif; ?>

            <div class="panel review-q" style="margin-bottom: var(--space-5);">
                <div class="panel-head review-head">
                    <div>
                        <strong>Question <?= $idx + 1 ?></strong>
                        <span class="pill pill-type-<?= e($q['question_type']) ?>" style="margin-left: 8px;">
                            <?= e(QUESTION_TYPES[$q['question_type']] ?? $q['question_type']) ?>
                        </span>
                    </div>
                    <div class="review-marks">
                        <span class="<?= $awarded > 0 ? 'tally-correct' : ($awarded < 0 ? 'tally-wrong' : '') ?>">
                            <?= $awarded > 0 ? '+' : '' ?><?= $awarded ?> marks
                        </span>
                    </div>
                </div>

                <div class="panel-body">
                    <?php if (!empty($q['passage_id']) && isset($passages[(int)$q['passage_id']])):
                        $p = $passages[(int)$q['passage_id']]; ?>
                        <div class="passage-box">
                            <div class="cell-sub">Passage</div>
                            <div class="tex"><?= e($p['content']) ?></div>
                            <?php if (!empty($p['image'])): ?>
                                <img class="review-img" src="<?= e(image_url($p['image'])) ?>" alt="Passage figure">
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div class="tex review-text"><?= e($q['question']) ?></div>

                    <?php if (!empty($q['image'])): ?>
                        <img class="review-img" src="<?= e(image_url($q['image'])) ?>" alt="Question figure">
                    <?php endif; ?>

                    <?php if ($q['question_type'] === 'numerical'): ?>
                        <div class="numeric-compare">
                            <div class="numeric-box">
                                <div class="cell-sub">Student's answer</div>
                                <div class="numeric-val <?= $given === null ? '' : (($ans['result'] ?? '') === 'correct' ? 'tally-correct' : 'tally-wrong') ?>">
                                    <?= $given === null ? 'Not answered' : e($given) ?>
                                </div>
                            </div>
                            <div class="numeric-box">
                                <div class="cell-sub">Correct answer</div>
                                <div class="numeric-val tally-correct">
                                    <?= e(Question::answerLabel($q)) ?>
                                </div>
                            </div>
                        </div>
                    <?php else: ?>
                        <ol class="review-options">
                            <?php
                            $count = $inFigure ? MIN_OPTIONS : max(MIN_OPTIONS, count(question_options($q)));
                            for ($n = 1; $n <= $count; $n++):
                                $isCorrect = in_array($n, $correct, true);
                                $isChosen  = in_array($n, $chosen, true);
                                $class = 'review-option';
                                if ($isCorrect) $class .= ' is-correct';
                                if ($isChosen)  $class .= $isCorrect ? ' is-right' : ' is-wrong';
                                $text = trim((string)($q["option$n"] ?? ''));
                                $img  = $inFigure ? null : ($q["option{$n}_image"] ?? null);
                            ?>
                                <li class="<?= $class ?>">
                                    <span class="opt-letter"><?= e(strtoupper(option_letter($n))) ?></span>
                                    <span class="opt-body">
                                        <?php if ($text !== '' && !$inFigure): ?>
                                            <span class="tex"><?= e($text) ?></span>
                                        <?php endif; ?>
                                        <?php if ($img): ?>
                                            <img class="opt-img" src="<?= e(image_url($img)) ?>" alt="Option <?= e(strtoupper(option_letter($n))) ?>">
                                        <?php endif; ?>
                                    </span>
                                    <span class="opt-tags">
                                        <?php if ($isCorrect): ?><span class="tag tag-ok">Correct</span><?php endif; ?>
                                        <?php if ($isChosen): ?><span class="tag">Chosen</span><?php endif; ?>
                                    </span>
                                </li>
                            <?php endfor; ?>
                        </ol>
                        <?php if ($chosen === []): ?>
                            <p class="hint" style="margin-top: 12px;">Not answered.</p>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if ($showSolutions && (!empty($q['solution']) || !empty($q['solution_image']))): ?>
                        <div class="solution-box" style="margin-top: 16px;">
                            <div class="cell-sub">Solution</div>
                            <?php if (!empty($q['solution'])): ?>
                                <div class="tex"><?= e($q['solution']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($q['solution_image'])): ?>
                                <img class="review-img" src="<?= e(image_url($q['solution_image'])) ?>" alt="Solution figure">
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
    document.querySelectorAll('.tex').forEach(function(el) {
        try {
            renderMathInElement(el, {
                delimiters: [{
                    left: '$',
                    right: '$',
                    display: false
                }],
                ignoredTags: ["script", "noscript", "style", "textarea", "pre", "code", "option"],
                macros: {"\\cosec": "\\operatorname{cosec}"},
                throwOnError: false
            });
        } catch (e) {
            console.error('KaTeX error on element:', el, e);
        }
    });
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
