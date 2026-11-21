<?php

/**
 * Students' doubts about questions, and the teacher's replies.
 *
 * In admin/ because each doubt names the student who asked it.
 *
 * Since 1.39.0 a doubt may have no test question, and files on the doubt
 * and the reply, and a video link (lib/Doubts.php, migration 067).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('doubts');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id     = (int)($_POST['id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'reply') {
        try {
            // Kept by account (lib/Doubts.php); an email too, when the student has one.
            $mailed = Doubts::answer($id, (string)($_POST['reply'] ?? ''), Auth::user(), Homework::uploads($_FILES['files'] ?? null),
                isset($_POST['reply_link']) ? (string)$_POST['reply_link'] : null);
            flash('Reply sent. The student sees it on their Doubts page' . ($mailed ? ' and gets an email' : '') . '.');
        } catch (InvalidArgumentException $e) {
            flash($e->getMessage(), 'error');
        } catch (RuntimeException $e) {
            flash(error_text($e), 'error');
        }
    } elseif ($action === 'close') {
        Db::update('doubts', ['status' => 'closed'], 'id = ?', [$id]);
        flash('Doubt closed.');
    } elseif ($action === 'reopen') {
        Db::update('doubts', ['status' => 'open'], 'id = ?', [$id]);
    }
    redirect('admin/doubts.php?status=' . urlencode((string)($_POST['status_filter'] ?? 'open')));
}

$status = in_array($_GET['status'] ?? 'open', ['open', 'answered', 'closed', 'all'], true) ? ($_GET['status'] ?? 'open') : 'open';
$where  = $status === 'all' ? '1=1' : 'd.status = ?';
$params = $status === 'all' ? [] : [$status];

$doubts = Db::all(
    "SELECT d.*, s.name AS student_name, s.roll_no, b.name AS batch_name,
            q.id AS qid, q.question, c.name AS chapter_name" . Doubts::aboutCols() . "
       FROM doubts d
       JOIN students s ON s.id = d.student_id
       LEFT JOIN batches b ON b.id = s.batch_id
       LEFT JOIN questions q ON q.id = d.question_id
       LEFT JOIN chapters c ON c.id = q.chapter_id
      WHERE $where" . Branch::andStudentIn('d.student_id') . "
      ORDER BY d.created_at DESC
      LIMIT 100",
    $params
);
$counts = [];
foreach (Db::all('SELECT status, COUNT(*) AS n FROM doubts GROUP BY status') as $r) {
    $counts[$r['status']] = (int)$r['n'];
}
// Who answers, and how fast: for the admin only, never shown to students.
$answerers = Doubts::byAnswerer(30);

$pageTitle = 'Doubts';
$area      = AREA_ADMIN;
$navKey    = 'doubts';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
    <div class="panel-body" style="display: flex; gap: 8px; flex-wrap: wrap;">
        <?php foreach (['open' => 'Waiting', 'answered' => 'Answered', 'closed' => 'Closed', 'all' => 'All'] as $k => $l): ?>
            <a class="btn btn-sm <?= $status === $k ? 'btn-primary' : '' ?>" href="?status=<?= $k ?>">
                <?= e($l) ?><?= $k !== 'all' ? ' (' . (int)($counts[$k] ?? 0) . ')' : '' ?>
            </a>
        <?php endforeach; ?>
    </div>
</div>

<?php if ($answerers): ?>
    <div class="panel">
        <div class="panel-head">Who answered, last 30 days <span class="cell-sub">staff only; students see "Teacher"</span></div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Staff</th><th class="num">Answered</th><th class="num">Average time to answer</th></tr></thead>
                <tbody>
                <?php foreach ($answerers as $a):
                    $h = (float)$a['avg_hours']; ?>
                    <tr>
                        <td><?= e((string)$a['name']) ?> <span class="cell-sub"><?= e(StaffLogin::roleLabel((string)$a['role'])) ?></span></td>
                        <td class="num"><?= (int)$a['answered'] ?></td>
                        <td class="num"><?= $h < 1 ? max(1, (int)round($h * 60)) . ' min' : ($h < 48 ? round($h, 1) . ' hours' : round($h / 24, 1) . ' days') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php if (!$doubts): ?>
    <div class="panel"><div class="panel-body"><div class="empty-state"><strong>No doubts here</strong>Students ask from a result page or their notebook.</div></div></div>
<?php endif; ?>

<?php foreach ($doubts as $d): ?>
    <div class="panel">
        <div class="panel-head panel-head-split">
            <span>
                <?= e($d['student_name']) ?> <span class="cell-sub">Roll <?= e($d['roll_no']) ?><?= $d['batch_name'] ? ' · ' . e($d['batch_name']) : '' ?></span>
            </span>
            <span class="cell-sub"><?= e(fmt_datetime($d['created_at'])) ?></span>
        </div>
        <div class="panel-body">
            <?php if ($d['qid'] !== null): ?>
                <p class="hint" style="margin-top: 0;">
                    <?= e($d['chapter_name'] ?? '') ?> ·
                    <a href="<?= e(url('qbank/question_edit.php?id=' . (int)$d['qid'])) ?>">Question #<?= (int)$d['qid'] ?></a>
                </p>
                <div class="tex" style="margin-bottom: var(--space-3);"><?= rich($d['question'], true) ?></div>
            <?php else: ?>
                <p class="hint" style="margin-top: 0;"><?= e(Doubts::about($d)) ?> · not about a test question</p>
            <?php endif; ?>
            <div class="notice notice-info" style="white-space: pre-wrap;"><strong>Doubt:</strong> <?= e($d['body']) ?></div>            <?php $links = [];
            foreach (['ask' => 'The student\'s file', 'reply' => 'Reply file'] as $w => $label) {
                foreach (Doubts::files((string)($w === 'reply' ? ($d['reply_files'] ?? '') : ($d['files'] ?? ''))) as $i => $f) {
                    $links[] = '<a href="' . e(url('admin/doubt_file.php?d=' . (int)$d['id'] . '&w=' . $w . '&i=' . $i)) . '" target="_blank" rel="noopener">' . e($label . ': ' . $f['name']) . '</a>';
                }
            }
            if (!empty($d['reply_link'])) {
                $links[] = '<a href="' . e((string)$d['reply_link']) . '" target="_blank" rel="noopener noreferrer">Video link</a>';
            } ?>
            <?php if ($links): ?><p class="hint" style="display: flex; gap: 12px; flex-wrap: wrap;"><?= implode('', $links) ?></p><?php endif; ?>

            <?php if ($d['ai_reply']): ?>
                <details style="margin: var(--space-3) 0;">
                    <summary class="hint" style="cursor: pointer;">The AI's first reply, which the student has seen</summary>
                    <div class="tex" style="white-space: pre-wrap; margin-top: var(--space-2);"><?= e($d['ai_reply']) ?></div>
                </details>
            <?php endif; ?>

            <?php if ($d['reply']): ?>
                <div class="notice notice-success" style="white-space: pre-wrap;"><strong><?= e(Doubts::answererName($d)) ?>:</strong> <?= e($d['reply']) ?></div>
            <?php endif; ?>

            <?php if ($d['status'] !== 'closed'): ?>
                <form method="post" action="doubts.php" style="margin-top: var(--space-3);" enctype="multipart/form-data">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                    <input type="hidden" name="status_filter" value="<?= e($status) ?>">
                    <div class="form-group">
                        <label class="form-label" for="r-<?= (int)$d['id'] ?>"><?= $d['reply'] ? 'Change the reply' : 'Reply' ?></label>
                        <textarea id="r-<?= (int)$d['id'] ?>" name="reply" class="form-control" rows="3" maxlength="4000"><?= e((string)$d['reply']) ?></textarea>
                    </div>
                    <?php if (Doubts::filesReady()): ?>
                        <div class="field-row">
                            <div class="form-group">
                                <label class="form-label" for="rf-<?= (int)$d['id'] ?>">Photo or PDF <span class="cell-sub">optional, up to <?= Doubts::MAX_FILES ?>; new ones replace the reply's</span></label>
                                <input type="file" id="rf-<?= (int)$d['id'] ?>" name="files[]" class="form-control" multiple accept=".jpg,.jpeg,.png,.webp,.pdf">
                            </div>
                            <div class="form-group grow-2">
                                <label class="form-label" for="rl-<?= (int)$d['id'] ?>">Video link <span class="cell-sub">optional: an unlisted YouTube video or any https page</span></label>
                                <input type="url" id="rl-<?= (int)$d['id'] ?>" name="reply_link" class="form-control" maxlength="500" placeholder="https://" value="<?= e((string)($d['reply_link'] ?? '')) ?>">
                            </div>
                        </div>
                    <?php endif; ?>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                        <button type="submit" name="action" value="reply" class="btn btn-primary btn-sm">Send reply</button>
                        <button type="submit" name="action" value="close" class="btn btn-sm">Close without reply</button>
                    </div>
                </form>
            <?php else: ?>
                <form method="post" action="doubts.php" style="margin-top: var(--space-3);">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                    <input type="hidden" name="status_filter" value="<?= e($status) ?>">
                    <button type="submit" name="action" value="reopen" class="btn btn-sm">Reopen</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
    document.querySelectorAll('.tex').forEach(function (el) {
        try { renderMathInElement(el, { delimiters: [{ left: '$', right: '$', display: false }], throwOnError: false }); } catch (e) {}
    });
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
