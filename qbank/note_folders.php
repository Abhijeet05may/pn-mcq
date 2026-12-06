<?php
/**
 * Study material: the tree it is filed in, class or exam > subject >
 * chapter (lib/Notes.php, migration 090). Editors and admins shape it;
 * every form is a window. A class names the batches it is for, so every
 * batch of Class 8 sees the same files; a class with none is for everyone
 * who may read notes. The tree is the library's own, apart from the
 * question bank.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('notes');

$errors = [];
$failed = '';
// Batches by name only (no student data here); an admin kept to branches sees theirs.
$batchOptions = Notes::treeReady() ? Batch::options(true) : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    try {
        switch ($action) {
            case 'class':
                Notes::saveClass($id, $_POST, array_keys($batchOptions));
                flash($id ? 'Class saved.' : 'Class added.');
                break;
            case 'subject':
                Notes::saveSubject($id, $_POST);
                flash($id ? 'Subject saved.' : 'Subject added.');
                break;
            case 'chapter':
                Notes::saveChapter($id, $_POST);
                flash($id ? 'Chapter saved.' : 'Chapter added.');
                break;
            case 'delete':
                Notes::deleteFolder((string)($_POST['kind'] ?? ''), $id);
                flash('Deleted.');
                break;
            default:
                throw new RuntimeException('Unknown request.');
        }
        redirect('qbank/note_folders.php');
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
        $failed = in_array($action, ['class', 'subject', 'chapter'], true) ? $action : '';
    }
}

$ready = Notes::treeReady();
$tree = $ready ? Notes::tree() : [];
$counts = ['subjects' => 0, 'chapters' => 0, 'notes' => 0];
foreach ($tree as $s) {
    $counts['subjects'] += count($s['subjects']);
    $counts['notes'] += (int)$s['note_count'];
    foreach ($s['subjects'] as $c) {
        $counts['chapters'] += count($c['chapters']);
    }
}
$allBatches = $ready ? array_column(Db::all('SELECT id, name FROM batches'), 'name', 'id') : [];

// A window asked for by a link (?open=chapter&id=5, Edit without script),
// or one whose save was refused: filled with that folder, or what was typed.
$asked = (string)($_GET['open'] ?? '');
$open = $failed ?: (in_array($asked, ['class', 'subject', 'chapter'], true) ? $asked : '');
$editId = (int)($_GET['id'] ?? 0);
$parent = (int)($_GET['parent'] ?? 0);
$find = static function (string $kind, int $id) use ($tree): ?array {
    foreach ($tree as $s) {
        if ($kind === 'class' && (int)$s['id'] === $id) {
            return $s;
        }
        foreach ($s['subjects'] as $c) {
            if ($kind === 'subject' && (int)$c['id'] === $id) {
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
    $blank = ['id' => 0, 'name' => '', 'colour' => 'blue', 'sort_order' => 0, 'is_active' => 1, 'batch_ids' => [],
              'section_id' => $kind === 'subject' ? $parent : 0, 'category_id' => $kind === 'chapter' ? $parent : 0];
    // A refused form shows what was sent; an unticked box is not sent at all.
    if ($failed === $kind) {
        return array_intersect_key($_POST, $blank) + ['is_active' => 0, 'batch_ids' => []] + $blank;
    }
    $row = ($open === $kind && $editId) ? $find($kind, $editId) : null;
    return $row ? $row + $blank : $blank;
};
$fs = $form('class');
$fc = $form('subject');
$fh = $form('chapter');
$fsBatches = array_map('intval', (array)$fs['batch_ids']);

$chip = static fn(string $colour, string $text): string =>
    '<span class="nt-chip" style="background: var(--s-x-' . e($colour) . '-soft); color: var(--s-x-' . e($colour) . ');">' . e($text) . '</span>';
$count = static fn(int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
$initials = static fn(string $name): string => mb_strtoupper(mb_substr(preg_replace('/[^\p{L}\p{N}]+/u', '', $name) ?: '?', 0, 2));
$forWhom = static function (array $ids) use ($allBatches): string {
    if (!$ids) {
        return 'For everyone who may read notes';
    }
    $names = array_values(array_filter(array_map(static fn($b) => $allBatches[$b] ?? null, $ids)));
    return 'For ' . (count($names) > 3 ? implode(', ', array_slice($names, 0, 3)) . ' and ' . (count($names) - 3) . ' more' : implode(', ', $names));
};

$pageTitle = 'Classes & subjects';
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
        <h2>Classes &amp; subjects</h2>
        <p>Where study material is filed: a class or exam (Class 8, NEET), its subjects (Physics), and their chapters. Tick the batches a class is for: every one of them sees the same notes, DPPs, worksheets, syllabus and references.</p>
    </div>
    <?php if ($ready): ?>
        <div class="ps-actions">
            <a class="btn btn-primary" href="?open=class#pp-class" data-pp="pp-class" data-title="Add a class or exam" data-fill='<?= e(json_encode(['id' => '', 'name' => '', 'sort_order' => count($tree) + 1, 'is_active' => '1', 'batch_ids[]' => []])) ?>'>+ Add a class or exam</a>
        </div>
    <?php endif; ?>
</div>

<?php if (!$ready): ?>
    <div class="notice notice-warn">The database needs its update for classes and subjects (migration 090). Run the database update first.</div>
<?php elseif (!Notes::enabled()): ?>
    <div class="notice notice-warn">Students do not see study material yet. The super admin switches it on in App details, Features. You can prepare everything first.</div>
<?php endif; ?>

<div class="ps-figs">
    <div class="ps-fig"><b><?= count($tree) ?></b><span>Classes and exams</span></div>
    <div class="ps-fig"><b><?= $counts['subjects'] ?></b><span>Subjects</span></div>
    <div class="ps-fig"><b><?= $counts['chapters'] ?></b><span>Chapters</span></div>
    <div class="ps-fig"><b><?= $counts['notes'] ?></b><span>Files filed in them</span></div>
</div>

<?php if ($ready && !$tree): ?>
    <div class="panel"><div class="empty-state"><strong>No classes yet</strong>Add a class such as Class 8, or an exam such as NEET, then its subjects and chapters.</div></div>
<?php endif; ?>

<?php foreach ($tree as $s): $sid = (int)$s['id']; ?>
    <section class="nt-sec<?= $s['is_active'] ? '' : ' is-off' ?>">
        <header class="nt-sec-head">
            <?= $chip('grey', $initials((string)$s['name'])) ?>
            <div class="grow">
                <h3><?= e($s['name']) ?> <?php if (!$s['is_active']): ?><span class="pill pill-warn">Off</span><?php endif; ?></h3>
                <p><?= e($count(count($s['subjects']), 'subject', 'subjects') . ' · ' . $count((int)$s['note_count'], 'file', 'files') . ' · ' . $forWhom($s['batch_ids'])) ?></p>
            </div>
            <div class="actions-wrap">
                <a class="btn btn-sm" href="?open=subject&amp;parent=<?= $sid ?>#pp-subject" data-pp="pp-subject" data-title="Add a subject"
                   data-fill='<?= e(json_encode(['id' => '', 'section_id' => $sid, 'name' => '', 'colour' => 'blue', 'sort_order' => count($s['subjects']) + 1, 'is_active' => '1'])) ?>'>+ Subject</a>
                <a class="btn btn-sm" href="?open=class&amp;id=<?= $sid ?>#pp-class" data-pp="pp-class" data-title="Edit class or exam"
                   data-fill='<?= e(json_encode(['id' => $sid, 'name' => $s['name'], 'sort_order' => (int)$s['sort_order'], 'is_active' => (string)(int)$s['is_active'], 'batch_ids[]' => array_map('strval', $s['batch_ids'])])) ?>'>Edit</a>
                <?php if (!$s['subjects']): ?>
                    <form method="post" class="inline-form" data-confirm="Delete <?= e($s['name']) ?>?">
                        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="kind" value="class"><input type="hidden" name="id" value="<?= $sid ?>">
                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                    </form>
                <?php endif; ?>
            </div>
        </header>

        <?php if (!$s['subjects']): ?>
            <p class="nt-empty">No subjects yet. Add one, such as Physics or Mathematics.</p>
        <?php endif; ?>

        <?php foreach ($s['subjects'] as $c): $cid = (int)$c['id']; ?>
            <div class="nt-cat<?= $c['is_active'] ? '' : ' is-off' ?>">
                <div class="nt-cat-head">
                    <div class="grow">
                        <?= $chip((string)$c['colour'], $initials((string)$c['name'])) ?>
                        <b><?= e($c['name']) ?></b> <?php if (!$c['is_active']): ?><span class="pill pill-warn">Off</span><?php endif; ?>
                        <span class="cell-sub"><?= e($count(count($c['chapters']), 'chapter', 'chapters') . ' · ' . $count((int)$c['note_count'], 'file', 'files')
                            . ((int)$c['loose_count'] ? ' (' . (int)$c['loose_count'] . ' on the whole subject)' : '')) ?></span>
                    </div>
                    <div class="actions-wrap">
                        <a class="btn btn-sm" href="?open=chapter&amp;parent=<?= $cid ?>#pp-chapter" data-pp="pp-chapter" data-title="Add a chapter"
                           data-fill='<?= e(json_encode(['id' => '', 'category_id' => $cid, 'name' => '', 'sort_order' => count($c['chapters']) + 1, 'is_active' => '1'])) ?>'>+ Chapter</a>
                        <a class="btn btn-sm" href="?open=subject&amp;id=<?= $cid ?>#pp-subject" data-pp="pp-subject" data-title="Edit subject"
                           data-fill='<?= e(json_encode(['id' => $cid, 'section_id' => $sid, 'name' => $c['name'], 'colour' => $c['colour'], 'sort_order' => (int)$c['sort_order'], 'is_active' => (string)(int)$c['is_active']])) ?>'>Edit</a>
                        <?php if (!$c['chapters'] && !(int)$c['note_count']): ?>
                            <form method="post" class="inline-form" data-confirm="Delete the subject <?= e($c['name']) ?>?">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="kind" value="subject"><input type="hidden" name="id" value="<?= $cid ?>">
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
                                </div>
                                <a class="nt-count" href="<?= e(url('qbank/notes.php?chapter=' . $hid)) ?>"><?= e($count((int)$h['note_count'], 'file', 'files')) ?></a>
                                <div class="actions-wrap">
                                    <a class="btn btn-sm" href="<?= e(url('qbank/notes.php?open=note&place=h:' . $hid)) ?>">+ File</a>
                                    <a class="btn btn-sm" href="?open=chapter&amp;id=<?= $hid ?>#pp-chapter" data-pp="pp-chapter" data-title="Edit chapter"
                                       data-fill='<?= e(json_encode(['id' => $hid, 'category_id' => $cid, 'name' => $h['name'], 'sort_order' => (int)$h['sort_order'], 'is_active' => (string)(int)$h['is_active']])) ?>'>Edit</a>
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
                    <p class="nt-empty">No chapters yet. A syllabus or reference can sit on the whole subject without one.</p>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </section>
<?php endforeach; ?>

<?php if ($ready): ?>
<?= pp_open('class', (int)$fs['id'] ? 'Edit class or exam' : 'Add a class or exam', 'Such as Class 8, Class 12 or NEET.', $open === 'class') ?>
<form method="post" action="note_folders.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="class">
    <input type="hidden" name="id" value="<?= (int)$fs['id'] ?: '' ?>">
    <div class="pp-body">
        <div class="pp-grid" style="grid-template-columns: minmax(0, 3fr) 100px;">
            <div class="form-group"><label class="form-label" for="ns-name">Name</label><input type="text" id="ns-name" name="name" class="form-control" maxlength="80" required placeholder="Class 8" value="<?= e((string)$fs['name']) ?>"></div>
            <div class="form-group"><label class="form-label" for="ns-sort">Order</label><input type="number" id="ns-sort" name="sort_order" class="form-control" value="<?= (int)$fs['sort_order'] ?>"></div>
        </div>
        <fieldset class="form-group nt-batches">
            <legend class="form-label">Batches that see it</legend>
            <?php if ($batchOptions): ?>
                <div class="nt-batch-list">
                    <?php foreach ($batchOptions as $bid => $bname): ?>
                        <label class="check-inline"><input type="checkbox" name="batch_ids[]" value="<?= (int)$bid ?>"<?= in_array((int)$bid, $fsBatches, true) ? ' checked' : '' ?>> <span><?= e($bname) ?></span></label>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="hint" style="margin: 0;">There are no batches yet.</p>
            <?php endif; ?>
            <span class="pp-sub">Every ticked batch sees the same files. Tick none and it is for everyone who may read notes, such as students with a plan and no batch.</span>
        </fieldset>
        <label class="check-inline"><input type="checkbox" name="is_active" value="1"<?= !empty($fs['is_active']) ? ' checked' : '' ?>> <span>Shown to students</span></label>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save</button></div>
</form>
<?= pp_close() ?>

<?= pp_open('subject', (int)$fc['id'] ? 'Edit subject' : 'Add a subject', 'A subject inside a class, such as Physics.', $open === 'subject', 'small') ?>
<form method="post" action="note_folders.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="subject">
    <input type="hidden" name="id" value="<?= (int)$fc['id'] ?: '' ?>">
    <div class="pp-body">
        <div class="form-group">
            <label class="form-label" for="nc-class">Class or exam</label>
            <select id="nc-class" name="section_id" class="form-control" required>
                <option value="">Choose</option>
                <?php foreach ($tree as $s): ?><option value="<?= (int)$s['id'] ?>"<?= (int)$fc['section_id'] === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="pp-grid" style="grid-template-columns: minmax(0, 3fr) 100px;">
            <div class="form-group"><label class="form-label" for="nc-name">Name</label><input type="text" id="nc-name" name="name" class="form-control" maxlength="80" required placeholder="Physics" value="<?= e((string)$fc['name']) ?>"></div>
            <div class="form-group"><label class="form-label" for="nc-sort">Order</label><input type="number" id="nc-sort" name="sort_order" class="form-control" value="<?= (int)$fc['sort_order'] ?>"></div>
        </div>
        <div>
            <span class="form-label">Colour</span>
            <div class="nt-colours" role="radiogroup" aria-label="Colour">
                <?php foreach (Course::COLOURS as $key => $label): ?>
                    <label><input type="radio" name="colour" value="<?= e($key) ?>"<?= ($fc['colour'] ?? 'blue') === $key ? ' checked' : '' ?>><span><i style="background: var(--s-x-<?= e($key) ?>);"></i><?= e($label) ?></span></label>
                <?php endforeach; ?>
            </div>
            <span class="pp-sub">Used on the subject's badge and on covers of files without a picture.</span>
        </div>
        <label class="check-inline"><input type="checkbox" name="is_active" value="1"<?= !empty($fc['is_active']) ? ' checked' : '' ?>> <span>Shown to students</span></label>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save</button></div>
</form>
<?= pp_close() ?>

<?= pp_open('chapter', (int)$fh['id'] ? 'Edit chapter' : 'Add a chapter', 'Notes, DPPs and worksheets are uploaded into a chapter.', $open === 'chapter', 'small') ?>
<form method="post" action="note_folders.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="chapter">
    <input type="hidden" name="id" value="<?= (int)$fh['id'] ?: '' ?>">
    <div class="pp-body">
        <div class="form-group">
            <label class="form-label" for="nh-subject">Subject</label>
            <select id="nh-subject" name="category_id" class="form-control" required>
                <option value="">Choose</option>
                <?php foreach ($tree as $s): ?>
                    <optgroup label="<?= e($s['name']) ?>">
                        <?php foreach ($s['subjects'] as $c): ?><option value="<?= (int)$c['id'] ?>"<?= (int)$fh['category_id'] === (int)$c['id'] ? ' selected' : '' ?>><?= e($s['name'] . ' › ' . $c['name']) ?></option><?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="pp-grid" style="grid-template-columns: minmax(0, 3fr) 100px;">
            <div class="form-group"><label class="form-label" for="nh-name">Name</label><input type="text" id="nh-name" name="name" class="form-control" maxlength="120" required placeholder="Force and pressure" value="<?= e((string)$fh['name']) ?>"></div>
            <div class="form-group"><label class="form-label" for="nh-sort">Order</label><input type="number" id="nh-sort" name="sort_order" class="form-control" value="<?= (int)$fh['sort_order'] ?>"></div>
        </div>
        <label class="check-inline"><input type="checkbox" name="is_active" value="1"<?= !empty($fh['is_active']) ? ' checked' : '' ?>> <span>Shown to students</span></label>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save</button></div>
</form>
<?= pp_close() ?>
<?php endif; ?>

<script src="<?= e(asset_url('assets/js/notes-staff.js')) ?>" defer></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
