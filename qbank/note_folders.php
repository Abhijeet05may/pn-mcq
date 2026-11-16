<?php
/**
 * Notes: the tree the notes are filed in, section > category > chapter
 * (lib/Notes.php). Editors and admins shape it; every form is a window.
 * "Import from the question bank" fills it from the bank's subjects,
 * courses and chapters, adding only what is missing.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('notes');

$errors = [];
$failed = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    try {
        switch ($action) {
            case 'section':
                Notes::saveSection($id, $_POST);
                flash($id ? 'Section saved.' : 'Section added.');
                break;
            case 'category':
                Notes::saveCategory($id, $_POST);
                flash($id ? 'Category saved.' : 'Category added.');
                break;
            case 'chapter':
                Notes::saveChapter($id, $_POST);
                flash($id ? 'Chapter saved.' : 'Chapter added.');
                break;
            case 'delete':
                Notes::deleteFolder((string)($_POST['kind'] ?? ''), $id);
                flash('Deleted.');
                break;
            case 'import':
                $made = Notes::importFromBank();
                $sum = array_sum($made);
                flash($sum === 0
                    ? 'Nothing new: every subject, course and chapter of the bank is already here.'
                    : 'Added ' . $made['sections'] . ' sections, ' . $made['categories'] . ' categories and ' . $made['chapters'] . ' chapters from the question bank.', 'success');
                break;
            default:
                throw new RuntimeException('Unknown request.');
        }
        redirect('qbank/note_folders.php');
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
        $failed = in_array($action, ['section', 'category', 'chapter'], true) ? $action : '';
    }
}

$tree = Notes::tree();
$counts = ['categories' => 0, 'chapters' => 0, 'notes' => 0];
foreach ($tree as $s) {
    $counts['categories'] += count($s['categories']);
    $counts['notes'] += (int)$s['note_count'];
    foreach ($s['categories'] as $c) {
        $counts['chapters'] += count($c['chapters']);
    }
}
$bankChapters = Db::all('SELECT id, name, category FROM chapters ORDER BY category, sort_order, name');

// A window asked for by a link (?open=chapter&id=5, Edit without script),
// or one whose save was refused: filled with that folder, or what was typed.
$asked = (string)($_GET['open'] ?? '');
$open = $failed ?: (in_array($asked, ['section', 'category', 'chapter'], true) ? $asked : '');
$editId = (int)($_GET['id'] ?? 0);
$parent = (int)($_GET['parent'] ?? 0);
$find = static function (string $kind, int $id) use ($tree): ?array {
    foreach ($tree as $s) {
        if ($kind === 'section' && (int)$s['id'] === $id) {
            return $s;
        }
        foreach ($s['categories'] as $c) {
            if ($kind === 'category' && (int)$c['id'] === $id) {
                return $c;
            }
            foreach ($c['chapters'] as $h) {
                if ($kind === 'chapter' && (int)$h['id'] === $id) {
                    return $h;
                }
            }
        }
    }
    return null;
};
$form = static function (string $kind) use ($failed, $open, $editId, $parent, $find): array {
    $blank = ['id' => 0, 'name' => '', 'colour' => 'blue', 'sort_order' => 0, 'is_active' => 1,
              'section_id' => $kind === 'category' ? $parent : 0, 'category_id' => $kind === 'chapter' ? $parent : 0, 'chapter_id' => 0];
    // A refused form shows what was sent; an unticked box is not sent at all.
    if ($failed === $kind) {
        return array_intersect_key($_POST, $blank) + ['is_active' => 0] + $blank;
    }
    $row = ($open === $kind && $editId) ? $find($kind, $editId) : null;
    return $row ? $row + $blank : $blank;
};
$fs = $form('section');
$fc = $form('category');
$fh = $form('chapter');

$chip = static fn(string $colour, string $text): string =>
    '<span class="nt-chip" style="background: var(--s-x-' . e($colour) . '-soft); color: var(--s-x-' . e($colour) . ');">' . e($text) . '</span>';
$count = static fn(int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
$initials = static fn(string $name): string => mb_strtoupper(mb_substr(preg_replace('/[^\p{L}\p{N}]+/u', '', $name) ?: '?', 0, 2));

$pageTitle = 'Sections & chapters';
$area      = AREA_QBANK;
$navKey    = 'note-folders';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';
?>
<?= pp_assets() ?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/notes-staff.css')) ?>">

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="ps-head">
    <div class="grow">
        <h2>Sections &amp; chapters</h2>
        <p>Where notes are filed: a section (Physics), its categories (NEET, Class 11), and their chapters. Students browse notes in the same order.</p>
    </div>
    <div class="ps-actions">
        <?= pp_button('import', 'Import from the question bank', 'btn') ?>
        <a class="btn btn-primary" href="?open=section#pp-section" data-pp="pp-section" data-title="Add a section" data-fill='{"id":"","name":"","colour":"blue","sort_order":"<?= count($tree) + 1 ?>","is_active":"1"}'>+ Add a section</a>
    </div>
</div>

<?php if (!Notes::enabled()): ?>
    <div class="notice notice-warn">Students do not see notes yet. The super admin switches them on in App details, Features. You can prepare everything first.</div>
<?php endif; ?>

<div class="ps-figs">
    <div class="ps-fig"><b><?= count($tree) ?></b><span>Sections</span></div>
    <div class="ps-fig"><b><?= $counts['categories'] ?></b><span>Categories</span></div>
    <div class="ps-fig"><b><?= $counts['chapters'] ?></b><span>Chapters</span></div>
    <div class="ps-fig"><b><?= $counts['notes'] ?></b><span>Notes filed in them</span></div>
</div>

<?php if (!$tree): ?>
    <div class="panel"><div class="empty-state"><strong>No sections yet</strong>Add a section such as Physics, or import the subjects, courses and chapters the question bank already has.</div></div>
<?php endif; ?>

<?php foreach ($tree as $s): $sid = (int)$s['id']; ?>
    <section class="nt-sec<?= $s['is_active'] ? '' : ' is-off' ?>">
        <header class="nt-sec-head">
            <?= $chip((string)$s['colour'], $initials((string)$s['name'])) ?>
            <div class="grow">
                <h3><?= e($s['name']) ?> <?php if (!$s['is_active']): ?><span class="pill pill-warn">Off</span><?php endif; ?></h3>
                <p><?= e($count(count($s['categories']), 'category', 'categories') . ' · ' . $count((int)$s['note_count'], 'note', 'notes')) ?></p>
            </div>
            <div class="actions-wrap">
                <a class="btn btn-sm" href="?open=category&amp;parent=<?= $sid ?>#pp-category" data-pp="pp-category" data-title="Add a category"
                   data-fill='<?= e(json_encode(['id' => '', 'section_id' => $sid, 'name' => '', 'sort_order' => count($s['categories']) + 1, 'is_active' => '1'])) ?>'>+ Category</a>
                <a class="btn btn-sm" href="?open=section&amp;id=<?= $sid ?>#pp-section" data-pp="pp-section" data-title="Edit section"
                   data-fill='<?= e(json_encode(['id' => $sid, 'name' => $s['name'], 'colour' => $s['colour'], 'sort_order' => (int)$s['sort_order'], 'is_active' => (string)(int)$s['is_active']])) ?>'>Edit</a>
                <?php if (!$s['categories']): ?>
                    <form method="post" class="inline-form" data-confirm="Delete the section <?= e($s['name']) ?>?">
                        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="kind" value="section"><input type="hidden" name="id" value="<?= $sid ?>">
                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                    </form>
                <?php endif; ?>
            </div>
        </header>

        <?php if (!$s['categories']): ?>
            <p class="nt-empty">No categories yet. Add one, such as NEET or Class 11.</p>
        <?php endif; ?>

        <?php foreach ($s['categories'] as $c): $cid = (int)$c['id']; ?>
            <div class="nt-cat<?= $c['is_active'] ? '' : ' is-off' ?>">
                <div class="nt-cat-head">
                    <div class="grow">
                        <b><?= e($c['name']) ?></b> <?php if (!$c['is_active']): ?><span class="pill pill-warn">Off</span><?php endif; ?>
                        <span class="cell-sub"><?= e($count(count($c['chapters']), 'chapter', 'chapters') . ' · ' . $count((int)$c['note_count'], 'note', 'notes')) ?></span>
                    </div>
                    <div class="actions-wrap">
                        <a class="btn btn-sm" href="?open=chapter&amp;parent=<?= $cid ?>#pp-chapter" data-pp="pp-chapter" data-title="Add a chapter"
                           data-fill='<?= e(json_encode(['id' => '', 'category_id' => $cid, 'name' => '', 'chapter_id' => '', 'sort_order' => count($c['chapters']) + 1, 'is_active' => '1'])) ?>'>+ Chapter</a>
                        <a class="btn btn-sm" href="?open=category&amp;id=<?= $cid ?>#pp-category" data-pp="pp-category" data-title="Edit category"
                           data-fill='<?= e(json_encode(['id' => $cid, 'section_id' => $sid, 'name' => $c['name'], 'sort_order' => (int)$c['sort_order'], 'is_active' => (string)(int)$c['is_active']])) ?>'>Edit</a>
                        <?php if (!$c['chapters']): ?>
                            <form method="post" class="inline-form" data-confirm="Delete the category <?= e($c['name']) ?>?">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="kind" value="category"><input type="hidden" name="id" value="<?= $cid ?>">
                                <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($c['chapters']): ?>
                    <ul class="nt-chapters">
                        <?php foreach ($c['chapters'] as $h): $hid = (int)$h['id']; ?>
                            <li class="<?= $h['is_active'] ? '' : 'is-off' ?>">
                                <div class="grow">
                                    <span class="nt-ch-name"><?= e($h['name']) ?></span>
                                    <?php if (!$h['is_active']): ?><span class="pill pill-warn">Off</span><?php endif; ?>
                                    <?php if ($h['bank_name']): ?><span class="nt-link" title="Students can practise this chapter from its notes">Practice: <?= e($h['bank_name']) ?></span><?php endif; ?>
                                </div>
                                <a class="nt-count" href="<?= e(url('qbank/notes.php?chapter=' . $hid)) ?>"><?= (int)$h['note_count'] ?> <?= (int)$h['note_count'] === 1 ? 'note' : 'notes' ?></a>
                                <div class="actions-wrap">
                                    <a class="btn btn-sm" href="<?= e(url('qbank/notes.php?open=note&chapter=' . $hid)) ?>">+ Note</a>
                                    <a class="btn btn-sm" href="?open=chapter&amp;id=<?= $hid ?>#pp-chapter" data-pp="pp-chapter" data-title="Edit chapter"
                                       data-fill='<?= e(json_encode(['id' => $hid, 'category_id' => $cid, 'name' => $h['name'], 'chapter_id' => (string)(int)$h['chapter_id'], 'sort_order' => (int)$h['sort_order'], 'is_active' => (string)(int)$h['is_active']])) ?>'>Edit</a>
                                    <?php if ((int)$h['note_count'] === 0): ?>
                                        <form method="post" class="inline-form" data-confirm="Delete the chapter <?= e($h['name']) ?>?">
                                            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="kind" value="chapter"><input type="hidden" name="id" value="<?= $hid ?>">
                                            <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="nt-empty">No chapters yet.</p>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </section>
<?php endforeach; ?>

<?= pp_open('section', (int)$fs['id'] ? 'Edit section' : 'Add a section', 'A subject, such as Physics or Biology.', $open === 'section', 'small') ?>
<form method="post" action="note_folders.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="section">
    <input type="hidden" name="id" value="<?= (int)$fs['id'] ?: '' ?>">
    <div class="pp-body">
        <div class="pp-grid" style="grid-template-columns: minmax(0, 3fr) 100px;">
            <div class="form-group"><label class="form-label" for="ns-name">Name</label><input type="text" id="ns-name" name="name" class="form-control" maxlength="80" required placeholder="Physics" value="<?= e((string)$fs['name']) ?>"></div>
            <div class="form-group"><label class="form-label" for="ns-sort">Order</label><input type="number" id="ns-sort" name="sort_order" class="form-control" value="<?= (int)$fs['sort_order'] ?>"></div>
        </div>
        <div>
            <span class="form-label">Colour</span>
            <div class="nt-colours" role="radiogroup" aria-label="Colour">
                <?php foreach (Course::COLOURS as $key => $label): ?>
                    <label><input type="radio" name="colour" value="<?= e($key) ?>"<?= ($fs['colour'] ?? 'blue') === $key ? ' checked' : '' ?>><span><i style="background: var(--s-x-<?= e($key) ?>);"></i><?= e($label) ?></span></label>
                <?php endforeach; ?>
            </div>
            <span class="pp-sub">Used on the section's badge and on covers of notes without a picture.</span>
        </div>
        <label class="check-inline"><input type="checkbox" name="is_active" value="1"<?= !empty($fs['is_active']) ? ' checked' : '' ?>> <span>Shown to students</span></label>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save</button></div>
</form>
<?= pp_close() ?>

<?= pp_open('category', (int)$fc['id'] ? 'Edit category' : 'Add a category', 'An exam or a class inside a section, such as NEET or Class 11.', $open === 'category', 'small') ?>
<form method="post" action="note_folders.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="category">
    <input type="hidden" name="id" value="<?= (int)$fc['id'] ?: '' ?>">
    <div class="pp-body">
        <div class="form-group">
            <label class="form-label" for="nc-section">Section</label>
            <select id="nc-section" name="section_id" class="form-control" required>
                <option value="">Choose</option>
                <?php foreach ($tree as $s): ?><option value="<?= (int)$s['id'] ?>"<?= (int)$fc['section_id'] === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="pp-grid" style="grid-template-columns: minmax(0, 3fr) 100px;">
            <div class="form-group"><label class="form-label" for="nc-name">Name</label><input type="text" id="nc-name" name="name" class="form-control" maxlength="80" required placeholder="NEET" value="<?= e((string)$fc['name']) ?>"></div>
            <div class="form-group"><label class="form-label" for="nc-sort">Order</label><input type="number" id="nc-sort" name="sort_order" class="form-control" value="<?= (int)$fc['sort_order'] ?>"></div>
        </div>
        <label class="check-inline"><input type="checkbox" name="is_active" value="1"<?= !empty($fc['is_active']) ? ' checked' : '' ?>> <span>Shown to students</span></label>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save</button></div>
</form>
<?= pp_close() ?>

<?= pp_open('chapter', (int)$fh['id'] ? 'Edit chapter' : 'Add a chapter', 'Notes are uploaded into a chapter.', $open === 'chapter') ?>
<form method="post" action="note_folders.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="chapter">
    <input type="hidden" name="id" value="<?= (int)$fh['id'] ?: '' ?>">
    <div class="pp-body">
        <div class="form-group">
            <label class="form-label" for="nh-category">Category</label>
            <select id="nh-category" name="category_id" class="form-control" required>
                <option value="">Choose</option>
                <?php foreach ($tree as $s): ?>
                    <optgroup label="<?= e($s['name']) ?>">
                        <?php foreach ($s['categories'] as $c): ?><option value="<?= (int)$c['id'] ?>"<?= (int)$fh['category_id'] === (int)$c['id'] ? ' selected' : '' ?>><?= e($s['name'] . ' › ' . $c['name']) ?></option><?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="pp-grid" style="grid-template-columns: minmax(0, 3fr) 100px;">
            <div class="form-group"><label class="form-label" for="nh-name">Name</label><input type="text" id="nh-name" name="name" class="form-control" maxlength="120" required placeholder="Gravitation" value="<?= e((string)$fh['name']) ?>"></div>
            <div class="form-group"><label class="form-label" for="nh-sort">Order</label><input type="number" id="nh-sort" name="sort_order" class="form-control" value="<?= (int)$fh['sort_order'] ?>"></div>
        </div>
        <div class="form-group">
            <label class="form-label" for="nh-bank">Practice from the question bank</label>
            <select id="nh-bank" name="chapter_id" class="form-control">
                <option value="">None</option>
                <?php $grp = null; foreach ($bankChapters as $b):
                    if ($b['category'] !== $grp): if ($grp !== null): ?></optgroup><?php endif; $grp = $b['category']; ?><optgroup label="<?= e($grp) ?>"><?php endif; ?>
                    <option value="<?= (int)$b['id'] ?>"<?= (int)$fh['chapter_id'] === (int)$b['id'] ? ' selected' : '' ?>><?= e($b['name']) ?></option>
                <?php endforeach; if ($grp !== null): ?></optgroup><?php endif; ?>
            </select>
            <span class="pp-sub">The bank chapter with the same topic. Its notes then offer "Practise this chapter".</span>
        </div>
        <label class="check-inline"><input type="checkbox" name="is_active" value="1"<?= !empty($fh['is_active']) ? ' checked' : '' ?>> <span>Shown to students</span></label>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save</button></div>
</form>
<?= pp_close() ?>

<?= pp_open('import', 'Import from the question bank', 'A section per subject, a category per course, a chapter per bank chapter.', false, 'small') ?>
<form method="post" action="note_folders.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="import">
    <div class="pp-body">
        <p class="hint" style="margin: 0;">Only what is missing is added; nothing here is changed or removed, so it is safe to press again after new chapters are added to the bank. Hidden chapters and switched-off subjects are left out.</p>
        <p class="hint" style="margin: 0;">The question bank now has <?= count($bankChapters) ?> chapters.</p>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Import</button></div>
</form>
<?= pp_close() ?>

<script src="<?= e(asset_url('assets/js/notes-staff.js')) ?>" defer></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
