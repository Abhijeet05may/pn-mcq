<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';
Auth::require(AREA_QBANK);

// Two lists: the same question typed twice, and questions that are only
// alike (other numbers, a sign, the same words reworded), which are often
// real variants and are never offered for deleting in bulk.
$view = ($_GET['view'] ?? '') === 'near' ? 'near' : 'same';
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['action'])) {
    csrf_check();
    $ids = $_POST['action'] === 'delete' ? [(int)($_POST['id'] ?? 0)]
        : ($_POST['action'] === 'delete_multiple' && is_array($_POST['ids'] ?? null) ? array_map('intval', $_POST['ids']) : []);
    $moved = $failed = 0;
    foreach (array_unique(array_filter($ids, static fn(int $i): bool => $i > 0)) as $delId) {
        // Only the bank's own questions: a class test's copy is never listed here.
        if (!Db::value('SELECT 1 FROM questions WHERE id = ? AND ' . Question::bankSql(), [$delId])) {
            $failed++;
            continue;
        }
        try {
            Question::delete($delId, Auth::user()['name'] ?? null);
            $moved++;
        } catch (Exception $e) {
            $failed++;
        }
    }
    $msg = "Moved $moved question" . ($moved === 1 ? '' : 's') . ' to the recycle bin.'
        . ($failed ? " $failed could not be moved." : '');
}

$pageTitle = 'Duplicate Questions';
$area      = AREA_QBANK;
$navKey    = 'duplicates';
require __DIR__ . '/../includes/header.php';

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$search = trim((string)($_GET['search'] ?? ''));
$sort = in_array($_GET['sort'] ?? '', ['chapter_desc', 'count_desc', 'count_asc'], true) ? $_GET['sort'] : 'chapter_asc';
$chapterFilter = (int)($_GET['chapter'] ?? 0);

$groups = $view === 'near' ? Question::nearGroups($chapterFilter) : Question::duplicateGroups($chapterFilter);

// A group is shown when any of its questions matches the search, so
// searching for one id shows the copies beside it.
if ($search !== '') {
    $needle = mb_strtolower($search);
    $groups = array_values(array_filter($groups, static function (array $g) use ($needle, $search): bool {
        if (str_contains(mb_strtolower($g['chapter']), $needle)) {
            return true;
        }
        foreach ($g['rows'] as $r) {
            if ((string)$r['id'] === ltrim($search, '#') || str_contains(mb_strtolower(RichText::plain($r['question'])), $needle)) {
                return true;
            }
        }
        return false;
    }));
}
// The last tie-break keeps the order the same on every page, so a group
// never shows on two pages and another on none.
usort($groups, static function (array $a, array $b) use ($sort): int {
    $byCount = count($b['rows']) <=> count($a['rows']);
    $byName = strcasecmp($a['chapter'], $b['chapter']);
    $first = match ($sort) {
        'chapter_desc' => -$byName,
        'count_desc'   => $byCount ?: $byName,
        'count_asc'    => -$byCount ?: $byName,
        default        => $byName,
    };
    return $first ?: ($a['chapter_id'] <=> $b['chapter_id']) ?: ($a['rows'][0]['id'] <=> $b['rows'][0]['id']) ?: ($a['rows'][1]['id'] <=> $b['rows'][1]['id']);
});

$totalGroups = count($groups);
$totalPages = max(1, (int)ceil($totalGroups / $perPage));
$page = min($page, $totalPages);
$shown = array_slice($groups, ($page - 1) * $perPage, $perPage);

$allChapters = Db::all("SELECT id, name, category FROM chapters ORDER BY name ASC");

$query = array_filter(['view' => $view === 'near' ? 'near' : null, 'search' => $search, 'chapter' => $chapterFilter ?: null,
    'sort' => $sort !== 'chapter_asc' ? $sort : null, 'page' => $page > 1 ? $page : null]);
$selfUrl = 'duplicate_question.php' . ($query ? '?' . http_build_query($query) : '');
$viewLink = static function (string $v) use ($search, $chapterFilter): string {
    $q = array_filter(['view' => $v === 'near' ? 'near' : null, 'search' => $search, 'chapter' => $chapterFilter ?: null]);
    return 'duplicate_question.php' . ($q ? '?' . http_build_query($q) : '');
};
$kindLabel = static fn(array $g): string => match ($g['kind'] ?? '') {
    'sign'    => 'Worded the same; a sign, decimal or symbol differs',
    'numbers' => 'The same words with other numbers',
    'similar' => (int)floor((float)$g['score']) . '% the same words',
    default   => 'The same question',
};
$snippet = static function (string $text, int $len): string {
    $plain = preg_replace('/\s+/u', ' ', RichText::plain($text)) ?? '';
    return mb_strlen($plain) > $len ? mb_substr($plain, 0, $len) . '…' : $plain;
};
?>

<div class="panel">
    <div class="panel-body">
        <nav class="tab-row" aria-label="Which list">
            <a class="btn<?= $view === 'same' ? ' btn-primary' : '' ?>" href="<?= e($viewLink('same')) ?>"<?= $view === 'same' ? ' aria-current="page"' : '' ?>>The same question twice</a>
            <a class="btn<?= $view === 'near' ? ' btn-primary' : '' ?>" href="<?= e($viewLink('near')) ?>"<?= $view === 'near' ? ' aria-current="page"' : '' ?>>Alike</a>
        </nav>

        <p class="hint" style="margin-bottom: var(--space-4);">
            <?php if ($view === 'near'): ?>
                Questions in one chapter that are alike without being the same: the same words with other numbers, the same wording with a different sign or decimal, or<?= $chapterFilter ? '' : ' (with a chapter chosen)' ?> most of the words in the same order. Many are real variants. Read both before moving one to the recycle bin.
            <?php else: ?>
                Questions typed more than once in the same chapter. Capitals, punctuation and maths formatting are ignored; a different sign, decimal or symbol makes another question, listed under Alike.
            <?php endif; ?>
        </p>

        <form method="get" action="duplicate_question.php" class="filter-form" style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: flex-end; margin-bottom: var(--space-4);">
            <?php if ($view === 'near'): ?><input type="hidden" name="view" value="near"><?php endif; ?>
            <div class="form-group" style="margin-bottom: 0;">
                <label for="f-search" class="form-label">Search</label>
                <input type="text" name="search" id="f-search" class="form-control" value="<?= e($search) ?>" placeholder="Question text, ID...">
            </div>

            <div class="form-group" style="margin-bottom: 0;">
                <label for="f-chapter" class="form-label">Chapter</label>
                <select name="chapter" id="f-chapter" class="form-control">
                    <option value="0">Any Chapter</option>
                    <?php foreach ($allChapters as $ch): ?>
                        <option value="<?= (int)$ch['id'] ?>" <?= $chapterFilter === (int)$ch['id'] ? 'selected' : '' ?>>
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
                    <option value="count_desc" <?= $sort === 'count_desc' ? 'selected' : '' ?>>Largest groups first</option>
                    <option value="count_asc" <?= $sort === 'count_asc' ? 'selected' : '' ?>>Smallest groups first</option>
                </select>
            </div>

            <div style="padding-bottom: 2px;">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a href="<?= e($viewLink($view)) ?>" class="btn">Clear</a>
            </div>
        </form>

        <?php if ($msg): ?>
            <div class="notice notice-info" style="margin-bottom: var(--space-4);"><?= e($msg) ?></div>
        <?php endif; ?>

        <?php if (!$shown): ?>
            <p><?= $view === 'near' ? 'No questions alike here.' : 'No duplicate questions found.' ?></p>
        <?php else: ?>
            <form method="post" action="<?= e($selfUrl) ?>" id="bulk-delete-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete_multiple">

                <?php if ($view === 'same'): ?>
                    <div style="margin-bottom: var(--space-3);">
                        <button type="submit" class="btn btn-danger" onclick="return confirm('Move the ticked questions to the recycle bin?');">Move ticked to the recycle bin</button>
                    </div>
                <?php endif; ?>

                <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <?php if ($view === 'same'): ?>
                                <th style="width: 40px; text-align: center;"><input type="checkbox" id="selectAll" aria-label="Tick all" onclick="document.querySelectorAll('.bulk-cb').forEach(cb => cb.checked = this.checked);"></th>
                            <?php endif; ?>
                            <th>Chapter</th>
                            <th>Question ID</th>
                            <th>Text</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($shown as $group):
                            $rowCount = count($group['rows']);
                            foreach ($group['rows'] as $i => $row): ?>
                            <tr>
                                <?php if ($view === 'same'): ?>
                                    <td style="text-align: center; vertical-align: middle;">
                                        <input type="checkbox" name="ids[]" value="<?= (int)$row['id'] ?>" class="bulk-cb" aria-label="Tick question #<?= (int)$row['id'] ?>">
                                    </td>
                                <?php endif; ?>
                                <?php if ($i === 0): ?>
                                    <td rowspan="<?= $rowCount ?>" style="vertical-align: middle; border-right: 1px solid var(--border); width: 20%;">
                                        <strong><?= e($group['chapter']) ?></strong><br>
                                        <span class="hint"><?= e($kindLabel($group)) ?></span>
                                    </td>
                                <?php endif; ?>
                                <td style="width: 10%;">#<?= (int)$row['id'] ?></td>
                                <td><?= e($snippet($row['question'], $view === 'near' ? 220 : 80)) ?></td>
                                <td style="width: 15%;">
                                    <button type="button" class="btn btn-sm btn-danger" onclick="if (confirm('Move question #<?= (int)$row['id'] ?> to the recycle bin?')) { document.getElementById('single-del-id').value = <?= (int)$row['id'] ?>; document.getElementById('single-delete-form').submit(); }">Delete</button>
                                    <a href="<?= e(url('qbank/question_edit.php?id=' . (int)$row['id'])) ?>" class="btn btn-sm" target="_blank" style="margin-left: 4px;">Edit</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <tr><td colspan="<?= $view === 'same' ? 5 : 4 ?>" style="padding: 0; border-bottom: 2px solid var(--border);"></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </form>

            <form id="single-delete-form" method="post" action="<?= e($selfUrl) ?>" style="display:none;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" id="single-del-id" value="">
            </form>
        <?php endif; ?>
    </div>
    <?php if ($totalPages > 1 || $totalGroups > 0): ?>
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
            foreach ($totalPages > 1 ? page_window($page, $totalPages) : [] as $p):
                if ($prev !== null && $p > $prev + 1): ?>
                    <span class="pager-gap">…</span>
                <?php endif; ?>
                <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="<?= e($link($p)) ?>"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
            <?php $prev = $p;
            endforeach;
            if ($page < $totalPages): ?>
                <a class="btn btn-sm" href="<?= e($link($page + 1)) ?>" aria-label="Next page">Next &rsaquo;</a>
            <?php endif; ?>
            <span class="pager-count">Page <?= $page ?> of <?= $totalPages ?> · <?= number_format($totalGroups) ?> group<?= $totalGroups === 1 ? '' : 's' ?></span>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
