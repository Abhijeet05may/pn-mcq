<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$id = (int)($_GET['id'] ?? 0);
$attempt = Attempt::find($id);

if (!$attempt) {
    flash('Attempt not found.', 'error');
    redirect('admin/attempts.php');
}

$questions = Attempt::questions($id, true);
$answers = Attempt::answers($id, true);

// Calculate section-wise breakdown
$sections = [];
foreach ($questions as $q) {
    $secId = $q['section_id'] ?? 0;
    $secName = $q['section_name'] ?: 'Paper';
    
    if (!isset($sections[$secId])) {
        $sections[$secId] = [
            'name' => $secName,
            'total' => 0,
            'attempted' => 0,
            'correct' => 0,
            'wrong' => 0,
            'partial' => 0,
            'marks' => 0.0,
            'max_marks' => 0.0
        ];
    }
    
    $sections[$secId]['total']++;
    $sections[$secId]['max_marks'] += (float)$q['marks_correct'];
    
    $ans = $answers[$q['id']] ?? null;
    if ($ans && $ans['result'] !== 'unattempted') {
        $sections[$secId]['attempted']++;
        if ($ans['result'] === 'correct') {
            $sections[$secId]['correct']++;
        } elseif ($ans['result'] === 'wrong') {
            $sections[$secId]['wrong']++;
        } elseif ($ans['result'] === 'partial') {
            $sections[$secId]['partial']++;
        }
        $sections[$secId]['marks'] += (float)$ans['marks_awarded'];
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
        .sidebar, .topbar, .btn, .no-print {
            display: none !important;
        }
        .main-content {
            margin-left: 0 !important;
            padding: 0 !important;
        }
        .report-sheet {
            border: none;
            box-shadow: none;
            padding: 0;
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
                <th class="text-left">Section</th>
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
    
    <div style="margin-top: 40px; text-align: center; font-size: 12px; color: var(--text-muted);">
        Generated by <?= e($instituteName) ?> Testing Portal
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
