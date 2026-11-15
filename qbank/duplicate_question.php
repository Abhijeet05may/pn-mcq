<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';
Auth::require(AREA_QBANK);

$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['action'])) {
    csrf_check();
    if ($_POST['action'] === 'delete' && !empty($_POST['id'])) {
        $delId = (int)$_POST['id'];
        try {
            Question::delete($delId, Auth::user()['name'] ?? null);
            $msg = "Question #$delId moved to the recycle bin.";
        } catch (Exception $e) {
            $msg = "Failed to delete Question #$delId: " . error_text($e);
        }
    } elseif ($_POST['action'] === 'delete_multiple' && !empty($_POST['ids']) && is_array($_POST['ids'])) {
        $deletedCount = 0;
        $failedCount = 0;
        foreach ($_POST['ids'] as $idRaw) {
            $delId = (int)$idRaw;
            if ($delId > 0) {
                try {
                    Question::delete($delId, Auth::user()['name'] ?? null);
                    $deletedCount++;
                } catch (Exception $e) {
                    $failedCount++;
                }
            }
        }
        $msg = "Moved $deletedCount question(s) to the recycle bin.";
        if ($failedCount > 0) {
            $msg .= " Failed to delete $failedCount question(s).";
        }
    }
}

$pageTitle = 'Duplicate Questions';
$area      = AREA_QBANK;
$navKey    = 'duplicates';
require __DIR__ . '/../includes/header.php';

// Pagination, Search, and Sort setup
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;

$search = trim($_GET['search'] ?? '');
$sort = $_GET['sort'] ?? 'chapter_asc';
$chapterFilter = (int)($_GET['chapter'] ?? 0);

$where = "1=1";
$params = [];
if ($search !== '') {
    $where = "(c.name LIKE ? OR q.question LIKE ? OR q.id = ?)";
    $lk = '%' . $search . '%';
    $params = [$lk, $lk, (int)$search];
}

if ($chapterFilter > 0) {
    $where .= " AND q.chapter_id = ?";
    $params[] = $chapterFilter;
}

$orderBy = "c.name ASC";
if ($sort === 'chapter_desc') {
    $orderBy = "c.name DESC";
} elseif ($sort === 'count_desc') {
    $orderBy = "c DESC, c.name ASC";
} elseif ($sort === 'count_asc') {
    $orderBy = "c ASC, c.name ASC";
}
// Many groups share a chapter name or a count. Without a last tie-break
// the database may order them differently for each page, so a group
// shows on two pages and another on none.
$orderBy .= ", q.chapter_id ASC, q.fingerprint ASC";

$countSql = "
    SELECT COUNT(*) FROM (
        SELECT q.chapter_id, q.fingerprint
        FROM questions q
        JOIN chapters c ON q.chapter_id = c.id
        WHERE $where
        GROUP BY q.chapter_id, q.fingerprint
        HAVING COUNT(*) > 1
    ) as sub
";
$totalGroups = (int)Db::value($countSql, $params);

$totalPages = max(1, (int)ceil($totalGroups / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

// Fetch duplicate fingerprints (intra-chapter) with pagination
$sql = "
    SELECT q.chapter_id, q.fingerprint, COUNT(*) as c, c.name as chapter_name
    FROM questions q
    JOIN chapters c ON q.chapter_id = c.id
    WHERE $where
    GROUP BY q.chapter_id, q.fingerprint
    HAVING c > 1
    ORDER BY $orderBy
    LIMIT $perPage OFFSET $offset
";
$duplicateGroups = Db::all($sql, $params);

$duplicates = [];
foreach ($duplicateGroups as $group) {
    $rows = Db::all("
        SELECT q.id, q.question, c.name as chapter_name
        FROM questions q
        JOIN chapters c ON q.chapter_id = c.id
        WHERE q.chapter_id = ? AND q.fingerprint = ?
        ORDER BY q.id ASC
    ", [$group['chapter_id'], $group['fingerprint']]);
    
    if (count($rows) > 1) {
        $duplicates[] = [
            'chapter' => $rows[0]['chapter_name'],
            'fingerprint' => $group['fingerprint'],
            'rows' => $rows
        ];
    }
}

$allChapters = Db::all("SELECT id, name, category FROM chapters ORDER BY name ASC");

// This page with its filters and page number, for the delete forms and the pager.
$query = array_filter(['search' => $search, 'chapter' => $chapterFilter ?: null, 'sort' => $sort !== 'chapter_asc' ? $sort : null, 'page' => $page > 1 ? $page : null]);
$selfUrl = 'duplicate_question.php' . ($query ? '?' . http_build_query($query) : '');
?>

<div class="panel">
    <div class="panel-body">
        <h2>Duplicate Questions (Intra-Chapter)</h2>
        <p class="hint" style="margin-bottom: var(--space-4);">
            This page lists questions that have the exact same text and exist in the same chapter. 
            The fingerprint algorithm ignores punctuation and LaTeX tags when checking for duplicates.
        </p>
        
        <form method="get" action="duplicate_question.php" class="filter-form" style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: flex-end; margin-bottom: var(--space-4);">
            <div class="form-group" style="margin-bottom: 0;">
                <label for="f-search" class="form-label">Search</label>
                <input type="text" name="search" id="f-search" class="form-control" value="<?= e($search) ?>" placeholder="Question text, ID...">
            </div>
            
            <div class="form-group" style="margin-bottom: 0;">
                <label for="f-chapter" class="form-label">Chapter</label>
                <select name="chapter" id="f-chapter" class="form-control">
                    <option value="0">Any Chapter</option>
                    <?php foreach ($allChapters as $ch): ?>
                        <option value="<?= $ch['id'] ?>" <?= $chapterFilter === (int)$ch['id'] ? 'selected' : '' ?>>
                            <?= e($ch['name']) ?> (<?= e($ch['category']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div class="form-group" style="margin-bottom: 0;">
                <label for="f-sort" class="form-label">Sort By</label>
                <select name="sort" id="f-sort" class="form-control">
                    <option value="chapter_asc" <?= $sort === 'chapter_asc' ? 'selected' : '' ?>>Chapter (A-Z)</option>
                    <option value="chapter_desc" <?= $sort === 'chapter_desc' ? 'selected' : '' ?>>Chapter (Z-A)</option>
                    <option value="count_desc" <?= $sort === 'count_desc' ? 'selected' : '' ?>>Most Duplicates First</option>
                    <option value="count_asc" <?= $sort === 'count_asc' ? 'selected' : '' ?>>Fewest Duplicates First</option>
                </select>
            </div>
            
            <div style="padding-bottom: 2px;">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a href="duplicate_question.php" class="btn">Clear</a>
            </div>
        </form>

        <?php if ($msg): ?>
            <div class="notice notice-info" style="margin-bottom: var(--space-4);">
                <?= e($msg) ?>
            </div>
        <?php endif; ?>

        <?php if (empty($duplicates)): ?>
            <p>No duplicate questions found.</p>
        <?php else: ?>
            <form method="post" action="<?= e($selfUrl) ?>" id="bulk-delete-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete_multiple">
                
                <div style="margin-bottom: var(--space-3);">
                    <button type="submit" class="btn btn-danger" onclick="return confirm('Delete all selected questions? This action cannot be undone.');">Delete Selected</button>
                </div>

                <table class="table">
                    <thead>
                        <tr>
                            <th style="width: 40px; text-align: center;"><input type="checkbox" id="selectAll" onclick="document.querySelectorAll('.bulk-cb').forEach(cb => cb.checked = this.checked);"></th>
                            <th>Chapter</th>
                            <th>Question ID</th>
                            <th>Text Preview</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($duplicates as $group): ?>
                        <?php 
                        $rowCount = count($group['rows']);
                        foreach ($group['rows'] as $i => $row): 
                            // Try to show a short snippet of the question text
                            $snippet = mb_substr(RichText::plain($row['question']), 0, 80);
                            if (mb_strlen(RichText::plain($row['question'])) > 80) {
                                $snippet .= '...';
                            }
                        ?>
                            <tr>
                                <td style="text-align: center; vertical-align: middle;">
                                    <input type="checkbox" name="ids[]" value="<?= $row['id'] ?>" class="bulk-cb">
                                </td>
                                <?php if ($i === 0): ?>
                                    <td rowspan="<?= $rowCount ?>" style="vertical-align: middle; border-right: 1px solid var(--border-color); width: 20%;">
                                        <strong><?= e($group['chapter']) ?></strong><br>
                                        <span class="hint" style="font-size: 0.85em; word-break: break-all;" title="<?= e($group['fingerprint']) ?>">
                                            FP: <?= substr($group['fingerprint'], 0, 8) ?>...
                                        </span>
                                    </td>
                                <?php endif; ?>
                                <td style="width: 10%;">#<?= $row['id'] ?></td>
                                <td><?= e($snippet) ?></td>
                                <td style="width: 15%;">
                                    <button type="button" class="btn btn-sm btn-danger" onclick="if(confirm('Delete question #<?= $row['id'] ?>? This action cannot be undone.')) { document.getElementById('single-del-id').value = <?= $row['id'] ?>; document.getElementById('single-delete-form').submit(); }">Delete</button>
                                    <a href="<?= e(url('qbank/question_edit.php?id=' . $row['id'])) ?>" class="btn btn-sm" target="_blank" style="margin-left: 4px;">Edit</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <!-- Group separator -->
                        <tr><td colspan="5" style="padding: 0; border-bottom: 2px solid var(--border-color);"></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </form>
            
            <form id="single-delete-form" method="post" action="<?= e($selfUrl) ?>" style="display:none;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" id="single-del-id" value="">
            </form>
        <?php endif; ?>
    </div>
    <?php if ($totalPages > 1): ?>
        <div class="pager">
            <?php
            $link = static function (int $p) use ($query): string {
                $qs = $query;
                $qs['page'] = $p;
                return '?' . http_build_query($qs);
            };
            if ($page > 1): ?>
                <a class="btn btn-sm" href="<?= e($link($page - 1)) ?>" aria-label="Previous page">&lsaquo; Previous</a>
            <?php endif;
            $prev = null;
            foreach (page_window($page, $totalPages) as $p):
                if ($prev !== null && $p > $prev + 1): ?>
                    <span class="pager-gap">…</span>
                <?php endif; ?>
                <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="<?= e($link($p)) ?>"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
            <?php $prev = $p;
            endforeach;
            if ($page < $totalPages): ?>
                <a class="btn btn-sm" href="<?= e($link($page + 1)) ?>" aria-label="Next page">Next &rsaquo;</a>
            <?php endif; ?>
            <span class="pager-count">Page <?= $page ?> of <?= $totalPages ?> · <?= number_format($totalGroups) ?> duplicate group<?= $totalGroups === 1 ? '' : 's' ?></span>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
