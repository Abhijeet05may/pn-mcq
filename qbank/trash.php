<?php

/**
 * Recycle bin: questions that were deleted, and can still come back.
 *
 * Anyone who can write questions can restore one. Destroying one for
 * good is for an admin: it removes the figures from disk as well, and
 * that is the one step in the question bank with no way back.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);

$mayPurge = Auth::isAdmin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $action = (string)($_POST['action'] ?? '');
    $ids = array_values(array_unique(array_filter(
        array_map('intval', (array)($_POST['ids'] ?? [])),
        static fn(int $id): bool => $id > 0
    )));
    $s = static fn(int $n): string => $n === 1 ? '' : 's';

    if ($action === 'restore' && $ids !== []) {
        $done = 0;
        $problems = [];
        foreach ($ids as $id) {
            try {
                if (Question::findTrashed($id)) {
                    Question::restore($id);
                    $done++;
                }
            } catch (PDOException $e) {
                error_log('Restore of question ' . $id . ' failed: ' . $e->getMessage());
                $problems[] = "#$id could not be restored.";
            } catch (RuntimeException $e) {
                $problems[] = "#$id: " . $e->getMessage();
            }
        }
        if ($done > 0) {
            flash("$done question{$s($done)} restored.");
        }
        foreach (array_slice($problems, 0, 5) as $p) {
            flash($p, 'error');
        }
    } elseif (($action === 'purge' || $action === 'empty') && !$mayPurge) {
        flash('Only an admin can delete a question for good.', 'error');
    } elseif ($action === 'purge' && $ids !== []) {
        foreach ($ids as $id) {
            Question::purge($id);
        }
        $n = count($ids);
        flash("$n question{$s($n)} deleted for good.");
    } elseif ($action === 'empty') {
        $all = array_map('intval', array_column(Db::all('SELECT id FROM questions_trash'), 'id'));
        foreach ($all as $id) {
            Question::purge($id);
        }
        $n = count($all);
        flash("The recycle bin is empty. $n question{$s($n)} deleted for good.");
    } else {
        flash('Tick at least one question first.', 'error');
    }

    redirect('qbank/trash.php');
}

$search = trim((string)($_GET['q'] ?? ''));
$page   = max(1, (int)($_GET['page'] ?? 1));
$limit  = 50;

$where  = '1=1';
$params = [];
if ($search !== '') {
    $where  = '(t.question LIKE ? OR t.id = ?)';
    $params = ['%' . $search . '%', (int)$search];
}

$total      = (int)Db::value("SELECT COUNT(*) FROM questions_trash t WHERE $where", $params);
$totalPages = max(1, (int)ceil($total / $limit));
$page       = min($page, $totalPages);

$rows = Db::all(
    "SELECT t.id, t.question, t.question_type, t.image, t.deleted_at, t.deleted_by,
            c.name AS chapter_name
       FROM questions_trash t
       LEFT JOIN chapters c ON c.id = t.chapter_id
      WHERE $where
      ORDER BY t.deleted_at DESC, t.id DESC
      LIMIT ? OFFSET ?",
    array_merge($params, [$limit, ($page - 1) * $limit])
);

$pageTitle = 'Recycle bin';
$area      = AREA_QBANK;
$navKey    = 'trash';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
    <div class="panel-body">
        <form method="get" action="trash.php" style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: flex-end;">
            <div class="form-group" style="margin-bottom: 0; flex: 1; min-width: 200px;">
                <label class="form-label" for="t-q">Find a deleted question</label>
                <input type="text" id="t-q" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Words from the question, or its ID">
            </div>
            <div>
                <button type="submit" class="btn btn-primary">Find</button>
                <a href="trash.php" class="btn">Clear</a>
                <a href="questions.php" class="btn" style="margin-left: var(--space-3);">Back to questions</a>
            </div>
        </form>
    </div>
</div>

<div class="panel">
    <?php if (!$rows): ?>
        <div class="panel-body">
            <p class="hint"><?= $search !== '' ? 'Nothing in the recycle bin matches that.' : 'The recycle bin is empty.' ?></p>
        </div>
    <?php else: ?>
        <form method="post" action="trash.php" id="trash-form">
            <?= csrf_field() ?>
            <div class="panel-body" style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: center; border-bottom: 1px solid var(--border);">
                <strong id="trash-count">0 selected</strong>
                <button type="submit" name="action" value="restore" class="btn btn-primary">Restore</button>
                <?php if ($mayPurge): ?>
                    <button type="submit" name="action" value="purge" class="btn btn-danger"
                        onclick="return confirm('Delete the selected questions for good? Their figures are removed too. This cannot be undone.');">Delete for good</button>
                <?php endif; ?>
                <span class="hint" style="margin-left: auto;">
                    Deleted questions stay here until somebody removes them. They are never shown to students.
                </span>
            </div>

            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th style="width: 36px; text-align: center;">
                                <input type="checkbox" id="trash-all" aria-label="Select every question on this page">
                            </th>
                            <th style="width: 70px;">ID</th>
                            <th style="width: 100px;">Type</th>
                            <th>Question</th>
                            <th style="width: 200px;">Chapter</th>
                            <th style="width: 200px;">Deleted</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td style="text-align: center;">
                                    <input type="checkbox" class="trash-cb" name="ids[]" value="<?= (int)$row['id'] ?>"
                                        aria-label="Select question <?= (int)$row['id'] ?>">
                                </td>
                                <td class="num">#<?= (int)$row['id'] ?></td>
                                <td><span class="pill pill-type-<?= e($row['question_type']) ?>"><?= e($row['question_type']) ?></span></td>
                                <td>
                                    <div style="max-height: 2.8em; overflow: hidden; line-height: 1.4;">
                                        <?= e(mb_substr(RichText::plain((string)$row['question']), 0, 220)) ?>
                                    </div>
                                    <?php if ($row['image']): ?>
                                        <span class="cell-sub">Has a figure</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($row['chapter_name'] !== null): ?>
                                        <?= e($row['chapter_name']) ?>
                                    <?php else: ?>
                                        <span class="pill pill-warn">Chapter deleted</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= e(fmt_datetime($row['deleted_at'])) ?>
                                    <?php if ($row['deleted_by']): ?>
                                        <span class="cell-sub">by <?= e($row['deleted_by']) ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </form>

        <?php if ($totalPages > 1):
            $pageLink = static function (int $p): string {
                $qs = $_GET;
                $qs['page'] = $p;
                return '?' . http_build_query($qs);
            };
        ?>
            <div class="pager">
                <?php
                $prev = null;
                foreach (page_window($page, $totalPages) as $p):
                    if ($prev !== null && $p > $prev + 1): ?>
                        <span class="pager-gap">…</span>
                    <?php endif; ?>
                    <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="<?= e($pageLink($p)) ?>"><?= $p ?></a>
                <?php $prev = $p;
                endforeach; ?>
                <span class="pager-count"><?= number_format($total) ?> in the bin</span>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php if ($mayPurge && $total > 0 && $search === ''): ?>
    <div class="panel">
        <div class="panel-body">
            <form method="post" action="trash.php"
                onsubmit="return confirm('Delete all <?= (int)$total ?> questions in the recycle bin for good? This cannot be undone.');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="empty">
                <button type="submit" class="btn btn-danger">Empty the recycle bin</button>
                <span class="hint" style="margin-left: var(--space-3);"><?= number_format($total) ?> question<?= $total === 1 ? '' : 's' ?>, with their figures.</span>
            </form>
        </div>
    </div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var all = document.getElementById('trash-all');
    var boxes = Array.prototype.slice.call(document.querySelectorAll('.trash-cb'));
    var count = document.getElementById('trash-count');
    if (!all) return;
    function refresh() {
        var n = boxes.filter(function (b) { return b.checked; }).length;
        count.textContent = n + ' selected';
        all.checked = n > 0 && n === boxes.length;
        all.indeterminate = n > 0 && n < boxes.length;
    }
    all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); refresh(); });
    boxes.forEach(function (b) { b.addEventListener('change', refresh); });
    refresh();
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
