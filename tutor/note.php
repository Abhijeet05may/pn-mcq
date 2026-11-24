<?php
/**
 * Reading one note as a teacher user (migration 083, decision F83): a PDF
 * drawn by the self-hosted PDF.js with their name and email faintly across
 * each page, a picture with the same mark, other files to download. Read
 * only unless the note allows downloads (Notes::canDownload()).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';
require_once __DIR__ . '/../includes/note_thumb.php';

$tutor = Tutor::requireTutor();
$sections = TutorShop::notesAccess((int)$tutor['id']);
$id = (int)($_GET['id'] ?? 0);
$note = $sections !== null ? Notes::find($id) : null;
if (!$note || !Notes::tutorMayRead($note, $sections)) {
    flash('That note is not open to you.', 'error');
    redirect('tutor/notes.php');
}
$ext = (string)$note['file_ext'];
$kind = $ext === 'pdf' ? 'pdf' : (in_array($ext, ['jpg', 'png', 'webp'], true) ? 'pic' : 'file');
$canDl = Notes::canDownload($note);
$fileUrl = url('tutor/note_file.php?id=' . $id);
$dlUrl = url('tutor/note_file.php?id=' . $id . '&dl=1');
$mark = trim((string)$tutor['name'] . ' · ' . (string)$tutor['email'] . ' · ' . date('d M Y'));

$head = '<link rel="stylesheet" href="' . e(asset_url('assets/css/notes.css')) . '">';
if ($kind === 'pdf') {
    $head .= '<script defer src="' . e(asset_url('assets/vendor/pdfjs/pdf.min.js')) . '"></script><script defer src="' . e(asset_url('assets/js/note-viewer.js')) . '"></script>';
}
tutor_open((string)$note['title'], $tutor, 'notes', $head);
?>
<div class="nv-head">
    <div>
        <a class="nv-back" href="<?= e(url('tutor/notes.php?chapter=' . (int)$note['note_chapter_id'])) ?>">‹ <?= e((string)$note['chapter_name']) ?></a>
        <h1><?= e((string)$note['title']) ?></h1>
        <p><?= e($note['section_name'] . ' › ' . $note['category_name'] . ' · ' . Notes::typeLabel($ext) . ', ' . Notes::size((float)$note['file_bytes'])) ?></p>
        <?php if ((string)$note['description'] !== ''): ?><p style="margin-top: 6px;"><?= e((string)$note['description']) ?></p><?php endif; ?>
    </div>
    <div class="nv-actions">
        <?php if ($canDl): ?><a class="s-btn quiet sm" href="<?= e($dlUrl) ?>">Download</a><?php endif; ?>
    </div>
</div>
<?php if ($kind === 'pdf'): ?>
    <div class="nv-bar" role="toolbar" aria-label="Reader">
        <button type="button" data-zoom="-1" aria-label="Smaller">−</button>
        <button type="button" data-zoom="0" aria-label="Fit the width">Fit</button>
        <button type="button" data-zoom="1" aria-label="Larger">+</button>
        <span class="grow"></span>
        <span id="nv-count" aria-live="polite">Opening…</span>
    </div>
    <div class="nv-pages" id="nv-pages" data-src="<?= e($fileUrl) ?>" data-worker="<?= e(asset_url('assets/vendor/pdfjs/pdf.worker.min.js')) ?>" data-mark="<?= e($mark) ?>">
        <noscript><p class="nv-msg">Turn on JavaScript to read this note here.<?= $canDl ? ' Or use Download above.' : '' ?></p></noscript>
    </div>
    <p class="nv-print-note">This note is read on the site and is not printed.</p>
<?php elseif ($kind === 'pic'): ?>
    <div class="nv-pages">
        <div class="nv-pic" oncontextmenu="return false;">
            <img src="<?= e($fileUrl) ?>" alt="<?= e((string)$note['title']) ?>">
            <div class="nv-mark" aria-hidden="true"><?= str_repeat('<span>' . e($mark) . '</span>', 12) ?></div>
        </div>
    </div>
    <p class="nv-print-note">This note is read on the site and is not printed.</p>
<?php else: ?>
    <section class="s-card nv-file">
        <?= note_thumb($note, 's-nt-thumb') ?>
        <div>
            <h2 style="margin: 0 0 4px;">A <?= e(Notes::typeLabel($ext)) ?> file</h2>
            <p class="s-muted" style="margin: 0 0 12px;">Download it and open it with <?= e(Notes::typeLabel($ext)) ?> or a free app that reads it.</p>
            <a class="s-btn" href="<?= e($dlUrl) ?>">Download <?= e(Notes::size((float)$note['file_bytes'])) ?></a>
        </div>
    </section>
<?php endif; ?>
<?php tutor_close(); ?>
