<?php
/**
 * Study material: every uploaded file (notes, DPPs, worksheets with their
 * answer keys, syllabus, references), with its picture, where it is filed
 * (class > subject > chapter), its file and its views (lib/Notes.php). A
 * tab per student page. Editors and admins upload, edit, switch off and
 * delete here; the eye opens a PDF or picture in a window and downloads
 * anything else. The folders are on qbank/note_folders.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('notes');
require_once __DIR__ . '/../includes/note_thumb.php';
require_once __DIR__ . '/../includes/note_place.php';

$errors = [];
$failed = false;
$me = (string)(Auth::user()['name'] ?? Auth::user()['username'] ?? 'Staff');
$back = static fn(): string => 'qbank/notes.php' . (($q = (string)($_POST['back'] ?? '')) !== '' && preg_match('/^[\w=&%.+-]*$/', $q) ? '?' . $q : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // A file larger than post_max_size arrives as an empty form, token included.
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $errors[] = 'The file is larger than this server takes (' . Notes::size(Notes::maxBytes()) . '). Nothing was saved.';
    } else {
        csrf_check();
        $action = (string)($_POST['action'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        try {
            if ($action === 'save') {
                Notes::save($id, $_POST, $_FILES, $me);
                flash($id ? 'Saved.' : 'Uploaded.', 'success');
            } elseif ($action === 'toggle') {
                Notes::setActive($id, !empty($_POST['on']), $me);
                flash(!empty($_POST['on']) ? 'Shown to students.' : 'Hidden from students.');
            } elseif ($action === 'delete') {
                Notes::delete($id);
                flash('Deleted, with its file.');
            } else {
                throw new RuntimeException('Unknown request.');
            }
            redirect($back());
        } catch (RuntimeException $e) {
            $errors[] = error_text($e);
            $failed = $action === 'save';
        }
    }
}

$f = [
    'q'        => trim((string)($_GET['q'] ?? '')),
    'page'     => isset(Notes::PAGES[$_GET['page'] ?? '']) ? (string)$_GET['page'] : '',
    'class'    => (int)($_GET['class'] ?? 0),
    'subject'  => (int)($_GET['subject'] ?? 0),
    'chapter'  => (int)($_GET['chapter'] ?? 0),
    'status'   => in_array($_GET['status'] ?? '', ['on', 'off', 'pending', 'rejected'], true) ? (string)$_GET['status'] : '',
];
$perPage = 25;
$page = max(1, (int)($_GET['p'] ?? 1));
$res = Notes::search($f, $page, $perPage);
$pages = max(1, (int)ceil($res['total'] / $perPage));
if ($page > $pages) {
    $page = $pages;
    $res = Notes::search($f, $page, $perPage);
}
$totals = Notes::totals();
$tree = Notes::tree();
$tabCounts = Notes::staffPageCounts();
$chapterCount = 0;
$subjectCount = 0;
foreach ($tree as $s) {
    $subjectCount += count($s['subjects']);
    foreach ($s['subjects'] as $c) {
        $chapterCount += count($c['chapters']);
    }
}
$query = static function (array $change) use ($f, $page): string {
    $q = array_filter($f + ['p' => $page > 1 ? $page : 0], static fn($v) => $v !== '' && $v !== 0);
    foreach ($change as $k => $v) {
        if ($v === null) {
            unset($q[$k]);
        } else {
            $q[$k] = $v;
        }
    }
    return http_build_query($q);
};

// The upload window: refused (what was typed), asked for by a link
// (?open=note&id= to edit, &place= or &chapter= to add into one), or empty.
$open = $failed || (($_GET['open'] ?? '') === 'note');
$editing = (!$failed && ($_GET['open'] ?? '') === 'note' && (int)($_GET['id'] ?? 0)) ? Notes::find((int)$_GET['id']) : null;
$startKind = $f['page'] !== '' ? Notes::PAGES[$f['page']][1][0] : 'note';
$startPlace = preg_match('/^[hs]:\d+$/', (string)($_GET['place'] ?? '')) ? (string)$_GET['place'] : ($f['chapter'] ? 'h:' . $f['chapter'] : '');
$form = $failed ? $_POST + ['id' => 0] : ($editing ? $editing + ['place' => Notes::placeOf($editing)] : [
    'id' => 0, 'place' => $startPlace, 'title' => '', 'description' => '',
    'allow_download' => 0, 'is_active' => 1, 'sort_order' => 0, 'kind' => $startKind, 'opens_at' => '',
]);
// A file uploaded for one batch (a teacher's) says so; the staff form sets none since 090.
$batchNames = array_column(Db::all('SELECT id, name FROM batches'), 'name', 'id');
$whenInput = static fn(?string $t): string => $t ? date('Y-m-d\TH:i', (int)strtotime($t)) : '';
$formId = (int)($form['id'] ?? 0);
$current = $formId ? Notes::find($formId) : null;

$needCovers = Notes::pdfsWithoutCover();
$aiOn = Ai::enabled();
$viewable = static fn(array $n): bool => in_array($n['file_ext'], ['pdf', 'jpg', 'png', 'webp'], true);
$fileUrl = static fn(array $n, bool $dl = false, bool $key = false): string => url('qbank/note_file.php?id=' . (int)$n['id'] . ($key ? '&key=1' : '') . ($dl ? '&dl=1' : ''));

$pageTitle = 'Study material';
$area      = AREA_QBANK;
$navKey    = 'notes';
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
        <h2>Study material</h2>
        <p>Notes, DPPs, worksheets with their answer keys, syllabus and references, filed by class, subject and chapter. Each kind has its own page for students, shown only once it holds a file. PDFs open on the site, other files download.</p>
    </div>
    <div class="ps-actions">
        <a class="btn" href="<?= e(url('qbank/note_folders.php')) ?>">Classes &amp; subjects</a>
        <?php if ($needCovers): ?>
            <button type="button" class="btn" id="nt-make-covers" hidden data-ids="<?= e(json_encode($needCovers)) ?>">Covers from PDFs (<?= count($needCovers) ?>)</button>
        <?php endif; ?>
        <?php if ($subjectCount): ?>
            <a class="btn btn-primary" href="?<?= e($query(['open' => 'note'])) ?>#pp-note" data-pp="pp-note" data-title="Upload a file"
               data-fill='<?= e(json_encode(['id' => '', 'kind' => $startKind, 'place' => $startPlace, 'title' => '', 'description' => '', 'allow_download' => '0', 'is_active' => '1', 'sort_order' => '0', 'remove_thumb' => '0', 'remove_key' => '0', 'opens_at' => '', 'has_key' => '0', 'key_label' => ''])) ?>'>+ Upload</a>
        <?php endif; ?>
    </div>
</div>

<?php if (!Notes::enabled()): ?>
    <div class="notice notice-warn">Students do not see study material yet. The super admin switches it on in App details, Features. You can upload everything first.</div>
<?php endif; ?>
<?php if (!$subjectCount): ?>
    <div class="notice notice-info">Files are filed by class, subject and chapter. Make them first on <a href="<?= e(url('qbank/note_folders.php')) ?>">Classes &amp; subjects</a>.</div>
<?php endif; ?>

<p class="hint" id="nt-cover-progress" hidden aria-live="polite"></p>

<div class="ps-figs">
    <div class="ps-fig"><b><?= number_format($totals['notes']) ?></b><span>Files · <?= number_format($totals['on']) ?> shown</span></div>
    <div class="ps-fig"><b><?= number_format($chapterCount) ?></b><span>Chapters to file them in</span></div>
    <div class="ps-fig"><b><?= e(Notes::size($totals['bytes'])) ?></b><span>Space used on the server</span></div>
    <div class="ps-fig"><b><?= number_format($totals['views']) ?></b><span>Times opened by students</span></div>
</div>

<nav class="nt-tabs-staff" aria-label="Kinds of file">
    <a href="?<?= e($query(['page' => null, 'p' => null])) ?>"<?= $f['page'] === '' ? ' aria-current="page"' : '' ?>>All <small><?= array_sum($tabCounts) ?></small></a>
    <?php foreach (Notes::PAGES as $pk => $pg): ?>
        <a href="?<?= e($query(['page' => $pk, 'p' => null])) ?>"<?= $f['page'] === $pk ? ' aria-current="page"' : '' ?>><?= e($pk === 'worksheets' ? 'Worksheets + answer keys' : $pg[0]) ?> <small><?= (int)$tabCounts[$pk] ?></small></a>
    <?php endforeach; ?>
</nav>

<div class="panel">
    <form method="get" class="nt-filters">
        <?php if ($f['page'] !== ''): ?><input type="hidden" name="page" value="<?= e($f['page']) ?>"><?php endif; ?>
        <input type="search" name="q" class="form-control nt-q" placeholder="Find a title or file name" value="<?= e($f['q']) ?>" aria-label="Find">
        <select name="class" class="form-control" aria-label="Class or exam">
            <option value="">Every class</option>
            <?php foreach ($tree as $s): ?><option value="<?= (int)$s['id'] ?>"<?= $f['class'] === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
        </select>
        <select name="subject" class="form-control" aria-label="Subject">
            <option value="">Every subject</option>
            <?php foreach ($tree as $s): ?>
                <optgroup label="<?= e($s['name']) ?>">
                    <?php foreach ($s['subjects'] as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $f['subject'] === (int)$c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
                </optgroup>
            <?php endforeach; ?>
        </select>
        <select name="chapter" class="form-control" aria-label="Chapter">
            <option value="">Every chapter</option>
            <?php foreach ($tree as $s): foreach ($s['subjects'] as $c): ?>
                <optgroup label="<?= e($s['name'] . ' › ' . $c['name']) ?>">
                    <?php foreach ($c['chapters'] as $h): ?><option value="<?= (int)$h['id'] ?>"<?= $f['chapter'] === (int)$h['id'] ? ' selected' : '' ?>><?= e($h['name']) ?></option><?php endforeach; ?>
                </optgroup>
            <?php endforeach; endforeach; ?>
        </select>
        <select name="status" class="form-control" aria-label="Status">
            <option value="">Shown and hidden</option>
            <option value="on"<?= $f['status'] === 'on' ? ' selected' : '' ?>>Shown</option>
            <option value="off"<?= $f['status'] === 'off' ? ' selected' : '' ?>>Hidden</option>
            <option value="pending"<?= $f['status'] === 'pending' ? ' selected' : '' ?>>Waiting for review</option>
            <option value="rejected"<?= $f['status'] === 'rejected' ? ' selected' : '' ?>>Sent back</option>
        </select>
        <button type="submit" class="btn">Show</button>
        <?php if ($f['q'] !== '' || $f['class'] || $f['subject'] || $f['chapter'] || $f['status'] !== ''): ?><a class="btn btn-ghost" href="?<?= e($f['page'] !== '' ? 'page=' . $f['page'] : '') ?>">Clear</a><?php endif; ?>
    </form>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Title</th><th>Filed under</th><th>Kind and file</th><th class="num">Opened</th><th>Status</th><th class="actions"></th></tr></thead>
            <tbody>
            <?php if (!$res['rows']): ?>
                <tr><td colspan="6"><div class="empty-state"><strong><?= $totals['notes'] ? 'No file matches' : 'No files yet' ?></strong><?= $totals['notes'] ? 'Change the filters above.' : 'Upload a PDF, a Word, PowerPoint or Excel file, or a picture.' ?></div></td></tr>
            <?php endif; ?>
            <?php foreach ($res['rows'] as $n): $nid = (int)$n['id']; ?>
                <tr>
                    <td>
                        <div class="nt-title">
                            <?= note_thumb($n) ?>
                            <div>
                                <span class="cell-main"><?= e($n['title']) ?></span>
                                <?php if ($n['description'] !== ''): ?><span class="cell-sub"><?= e(mb_strimwidth((string)$n['description'], 0, 90, '…')) ?></span><?php endif; ?>
                            </div>
                        </div>
                    </td>
                    <td class="nt-where"><?= e($n['class_name']) ?> › <?= e($n['subject_name']) ?><div class="cell-sub"><?= e($n['chapter_name'] ?? 'Whole subject') ?></div></td>
                    <td><span class="nt-type"><?= e(Notes::KINDS[$n['kind']] ?? 'Notes') ?></span><span class="cell-sub"><?= e(Notes::typeLabel((string)$n['file_ext']) . ', ' . Notes::size((float)$n['file_bytes'])) ?><?= $viewable($n) ? ($n['allow_download'] ? ' · can download' : ' · view only') : '' ?></span>
                        <?php if (Notes::hasKey($n)): ?><span class="cell-sub"><a href="<?= e($fileUrl($n, false, true)) ?>" target="_blank" rel="noopener">Answer key</a> · <?= e(Notes::typeLabel((string)$n['key_file_ext']) . ', ' . Notes::size((float)$n['key_file_bytes'])) ?></span><?php elseif ($n['kind'] === 'worksheet'): ?><span class="cell-sub">No answer key</span><?php endif; ?></td>
                    <td class="num"><?= number_format((int)$n['views']) ?></td>
                    <td>
                        <span class="pill <?= $n['is_active'] ? 'pill-ok' : 'pill-warn' ?>"><?= $n['is_active'] ? 'Shown' : 'Hidden' ?></span>
                        <?php if (($n['status'] ?? 'published') === 'pending'): ?><span class="pill pill-warn">Waiting for review</span><?php elseif (($n['status'] ?? '') === 'rejected'): ?><span class="pill">Sent back</span><?php endif; ?>
                        <?php if (!empty($n['batch_id'])): ?><span class="cell-sub">For <?= e($batchNames[(int)$n['batch_id']] ?? 'one batch') ?> only</span><?php endif; ?>
                        <?php if (!empty($n['opens_at']) && strtotime((string)$n['opens_at']) > time()): ?><span class="cell-sub">From <?= e(fmt_datetime((string)$n['opens_at'])) ?></span><?php endif; ?>
                    </td>
                    <td class="actions">
                        <div class="actions-wrap">
                            <?php if ($viewable($n)): ?>
                                <a class="btn btn-sm js-nt-view" href="<?= e($fileUrl($n)) ?>" target="_blank" rel="noopener" title="Open" aria-label="Open <?= e($n['title']) ?>"
                                   data-src="<?= e($fileUrl($n)) ?>" data-kind="<?= $n['file_ext'] === 'pdf' ? 'pdf' : 'pic' ?>" data-name="<?= e($n['title']) ?>" data-dl="<?= e($fileUrl($n, true)) ?>">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                </a>
                            <?php else: ?>
                                <a class="btn btn-sm" href="<?= e($fileUrl($n, true)) ?>" title="Download" aria-label="Download <?= e($n['title']) ?>">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/></svg>
                                </a>
                            <?php endif; ?>
                            <a class="btn btn-sm" href="?<?= e($query(['open' => 'note', 'id' => $nid])) ?>#pp-note" data-pp="pp-note" data-title="Edit note"
                               data-fill='<?= e(json_encode(['id' => $nid, 'kind' => (string)($n['kind'] ?? 'note'), 'place' => Notes::placeOf($n), 'title' => $n['title'], 'description' => $n['description'], 'allow_download' => (string)(int)$n['allow_download'], 'is_active' => (string)(int)$n['is_active'], 'sort_order' => (int)$n['sort_order'], 'remove_thumb' => '0', 'file_label' => Notes::typeLabel((string)$n['file_ext']) . ', ' . Notes::size((float)$n['file_bytes']) . ': ' . $n['file_name'], 'has_thumb' => $n['thumb_path'] ? '1' : '0', 'opens_at' => $whenInput($n['opens_at'] ?? null), 'remove_key' => '0', 'has_key' => Notes::hasKey($n) ? '1' : '0', 'key_label' => Notes::hasKey($n) ? Notes::typeLabel((string)$n['key_file_ext']) . ', ' . Notes::size((float)$n['key_file_bytes']) . ': ' . $n['key_file_name'] : ''])) ?>'>Edit</a>
                            <?php if ($aiOn): ?>
                                <button type="button" class="btn btn-sm js-nt-ai" hidden data-id="<?= $nid ?>" data-name="<?= e($n['title']) ?>"><?= $n['thumb_source'] === 'ai' ? 'New AI cover' : 'AI cover' ?></button>
                            <?php endif; ?>
                            <form method="post" class="inline-form">
                                <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $nid ?>"><input type="hidden" name="on" value="<?= $n['is_active'] ? '0' : '1' ?>"><input type="hidden" name="back" value="<?= e($query([])) ?>">
                                <button type="submit" class="btn btn-sm"><?= $n['is_active'] ? 'Hide' : 'Show' ?></button>
                            </form>
                            <form method="post" class="inline-form" data-confirm="Delete &quot;<?= e($n['title']) ?>&quot; and its file? This cannot be undone.">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $nid ?>"><input type="hidden" name="back" value="<?= e($query([])) ?>">
                                <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($res['total'] > 0): ?>
        <div class="pager">
            <?php if ($pages > 1): $prev = null; foreach (page_window($page, $pages) as $p):
                if ($prev !== null && $p > $prev + 1): ?><span class="pager-gap">…</span><?php endif; ?>
                <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="?<?= e($query(['p' => $p])) ?>"><?= $p ?></a>
            <?php $prev = $p; endforeach; endif; ?>
            <span class="pager-count">Page <?= $page ?> of <?= $pages ?> · <?= number_format($res['total']) ?> <?= $res['total'] === 1 ? 'file' : 'files' ?></span>
        </div>
    <?php endif; ?>
</div>

<?= pp_open('note', $formId ? 'Edit file' : 'Upload a file', 'PDF, Word, PowerPoint, Excel or a picture, up to ' . Notes::size(Notes::maxBytes()) . '.', $open, 'note') ?>
<form method="post" action="notes.php" enctype="multipart/form-data" id="note-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= $formId ?: '' ?>">
    <input type="hidden" name="back" value="<?= e($query(['open' => null, 'id' => null])) ?>">
    <div class="pp-body nt-up">
      <div class="nt-up-col">
        <div class="pp-grid">
            <div class="form-group">
                <label class="form-label" for="nn-kind">Kind</label>
                <?= note_kind_select('nn-kind', (string)($form['kind'] ?? 'note')) ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="nn-opens">Show from <span class="cell-sub" style="display: inline;">(optional)</span></label>
                <input type="datetime-local" id="nn-opens" name="opens_at" class="form-control" value="<?= e($whenInput($form['opens_at'] ?? null)) ?>">
            </div>
        </div>
        <div class="form-group">
            <label class="form-label" for="nn-place">Where</label>
            <?= note_place_select($tree, 'nn-place', (string)($form['place'] ?? '')) ?>
            <span class="pp-sub">Class › subject › chapter. A syllabus or reference may go on the whole subject. Every batch ticked for the class sees it.</span>
        </div>
        <div class="form-group">
            <label class="form-label" for="nn-title">Title</label>
            <input type="text" id="nn-title" name="title" class="form-control" maxlength="160" required placeholder="Gravitation: formula sheet" value="<?= e((string)($form['title'] ?? '')) ?>">
        </div>
        <div class="form-group">
            <label class="form-label" for="nn-desc">About it <span class="cell-sub" style="display: inline;">(optional)</span></label>
            <textarea id="nn-desc" name="description" class="form-control" rows="2" maxlength="500" placeholder="What is in it, in a line or two"><?= e((string)($form['description'] ?? '')) ?></textarea>
        </div>
      </div>
      <div class="nt-up-col">
        <div class="nt-drop">
            <label class="form-label" for="nn-file" data-when-new<?= $formId ? ' hidden' : '' ?>>File</label>
            <label class="form-label" for="nn-file" data-when-edit<?= $formId ? '' : ' hidden' ?>>Replace the file <span class="cell-sub" style="display: inline;">(optional)</span></label>
            <input type="file" id="nn-file" name="file" class="form-control" accept=".pdf,.docx,.pptx,.xlsx,.jpg,.jpeg,.png,.webp"<?= $formId ? '' : ' required' ?>>
            <p class="hint" data-when-edit id="nn-current"<?= $formId ? '' : ' hidden' ?>><?= $current ? e('Now: ' . Notes::typeLabel((string)$current['file_ext']) . ', ' . Notes::size((float)$current['file_bytes']) . ': ' . $current['file_name']) : '' ?></p>
            <p class="hint">The type is read from the file itself. An old .doc or .ppt: save it again as .docx or .pptx.</p>
        </div>
        <div class="nt-key" data-note-key<?= ($form['kind'] ?? 'note') === 'worksheet' ? '' : ' hidden' ?>>
            <label class="form-label" for="nn-key" style="margin: 0;">Answer key <span class="cell-sub" style="display: inline;">(optional; students see it with the worksheet)</span></label>
            <input type="file" id="nn-key" name="key_file" class="form-control" accept=".pdf,.docx,.pptx,.xlsx,.jpg,.jpeg,.png,.webp">
            <p class="hint" id="nn-key-now" style="margin: 0;"<?= ($current && Notes::hasKey($current)) ? '' : ' hidden' ?>><?= ($current && Notes::hasKey($current)) ? e('Now: ' . Notes::typeLabel((string)$current['key_file_ext']) . ', ' . Notes::size((float)$current['key_file_bytes']) . ': ' . $current['key_file_name']) : '' ?></p>
            <label class="check-inline" id="nn-key-remove"<?= ($current && Notes::hasKey($current)) ? '' : ' hidden' ?>><input type="checkbox" name="remove_key" value="1"> <span>Remove the answer key</span></label>
        </div>
        <div class="pp-grid">
            <div class="form-group">
                <label class="form-label" for="nn-thumb">Picture <span class="cell-sub" style="display: inline;">(optional)</span></label>
                <input type="file" id="nn-thumb" name="thumb" class="form-control" accept=".jpg,.jpeg,.png,.webp">
                <span class="pp-sub">JPG, PNG or WEBP. Without one, a PDF gets its first page as the cover, and anything else a cover in the subject's colour.</span>
                <input type="file" name="pdf_thumb" id="nn-pdf-thumb" hidden tabindex="-1" aria-hidden="true">
                <span class="nt-auto" id="nn-auto" hidden><img alt="" id="nn-auto-img"><span>Cover: the PDF's first page</span></span>
                <label class="check-inline" data-when-edit id="nn-remove-wrap"<?= ($current && $current['thumb_path']) ? '' : ' hidden' ?>><input type="checkbox" name="remove_thumb" value="1"> <span>Remove the picture</span></label>
            </div>
            <div class="form-group">
                <label class="form-label" for="nn-sort">Order</label>
                <input type="number" id="nn-sort" name="sort_order" class="form-control" value="<?= (int)($form['sort_order'] ?? 0) ?>">
            </div>
        </div>
        <label class="check-inline"><input type="checkbox" name="allow_download" value="1"<?= !empty($form['allow_download']) ? ' checked' : '' ?>> <span>Students may download a PDF or picture (off: they can only read it on the site). Word, PowerPoint and Excel files always download.</span></label>
        <label class="check-inline"><input type="checkbox" name="is_active" value="1"<?= !empty($form['is_active']) ? ' checked' : '' ?>> <span>Shown to students</span></label>
      </div>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary" id="nn-save"><?= $formId ? 'Save' : 'Upload' ?></button></div>
</form>
<?= pp_close() ?>

<dialog class="pp nt-view" id="pp-view" aria-labelledby="pp-view-title">
    <div class="pp-head">
        <div><h2 id="pp-view-title">Note</h2></div>
        <div class="actions-wrap"><a class="btn btn-sm" id="nt-view-dl" href="#">Download</a><button type="button" class="pp-x pp-close" aria-label="Close">&times;</button></div>
    </div>
    <div id="nt-view-body"></div>
</dialog>

<dialog class="pp pp-small" id="pp-cover" aria-labelledby="pp-cover-title">
    <div class="pp-head"><div><h2 id="pp-cover-title">AI cover</h2><p id="nt-ai-for"></p></div><button type="button" class="pp-x pp-close" aria-label="Close">&times;</button></div>
    <div class="pp-body">
        <div class="nt-ai-box"><img id="nt-ai-img" alt="The cover the AI drew" hidden><p class="hint" id="nt-ai-status" aria-live="polite"></p></div>
        <p class="hint" style="margin: 0;">Look at it before keeping it: the title must be spelled right. Nothing is saved until you press Use this cover.</p>
    </div>
    <div class="pp-foot"><button type="button" class="btn" id="nt-ai-again">Make another</button><button type="button" class="btn btn-primary" id="nt-ai-use" disabled>Use this cover</button></div>
</dialog>

<div id="nt-covers" hidden data-csrf="<?= e(csrf_token()) ?>" data-post="<?= e(url('qbank/note_cover.php')) ?>"
     data-file="<?= e(url('qbank/note_file.php?id=')) ?>" data-worker="<?= e(asset_url('assets/vendor/pdfjs/pdf.worker.min.js')) ?>"></div>
<script src="<?= e(asset_url('assets/js/notes-staff.js')) ?>" defer></script>
<script src="<?= e(asset_url('assets/js/note-form.js')) ?>" defer></script>
<script src="<?= e(asset_url('assets/vendor/pdfjs/pdf.min.js')) ?>" defer></script>
<script src="<?= e(asset_url('assets/js/note-covers.js')) ?>" defer></script>
<script>
(function () {
    // The upload window: Upload or Save, the current file, and a title from the file's name.
    var d = document.getElementById('pp-note');
    var save = document.getElementById('nn-save');
    var file = document.getElementById('nn-file');
    var title = document.getElementById('nn-title');
    d.addEventListener('nt-filled', function (e) {
        var x = e.detail;
        save.textContent = x.id ? 'Save' : 'Upload';
        file.required = !x.id;
        document.getElementById('nn-current').textContent = x.file_label ? 'Now: ' + x.file_label : '';
        document.getElementById('nn-remove-wrap').hidden = x.has_thumb !== '1';
        var keyNow = document.getElementById('nn-key-now');
        keyNow.textContent = x.key_label ? 'Now: ' + x.key_label : '';
        keyNow.hidden = !x.key_label;
        document.getElementById('nn-key-remove').hidden = x.has_key !== '1';
    });
    file.addEventListener('change', function () {
        if (title.value.trim() !== '' || !file.files.length) return;
        title.value = file.files[0].name.replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' ').trim();
    });

    // The eye: a PDF or picture in a window; with a modifier key, a new tab as without script.
    var view = document.getElementById('pp-view');
    var body = document.getElementById('nt-view-body');
    if (typeof view.showModal !== 'function') return;
    document.querySelectorAll('.js-nt-view').forEach(function (a) {
        a.addEventListener('click', function (e) {
            if (e.ctrlKey || e.metaKey || e.shiftKey) return;
            e.preventDefault();
            body.textContent = '';
            var el;
            if (a.dataset.kind === 'pdf') {
                el = document.createElement('iframe');
                el.className = 'nt-frame';
                el.title = a.dataset.name;
            } else {
                el = document.createElement('img');
                el.className = 'nt-pic';
                el.alt = a.dataset.name;
            }
            el.src = a.dataset.src;
            body.appendChild(el);
            document.getElementById('pp-view-title').textContent = a.dataset.name;
            document.getElementById('nt-view-dl').href = a.dataset.dl;
            view.showModal();
        });
    });
    view.addEventListener('close', function () { body.textContent = ''; });
    view.querySelector('.pp-close').addEventListener('click', function () { view.close(); });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
