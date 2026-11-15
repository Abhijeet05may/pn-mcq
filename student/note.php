<?php
/**
 * Reading one note. A PDF is drawn page by page by PDF.js (self-hosted,
 * assets/vendor/pdfjs), so it reads on a phone too, where the browser
 * would only download it; a picture is shown; Word, PowerPoint and Excel
 * files download. The student's name lies faintly across each page.
 * A read-only note offers no download (Notes::canDownload()).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/note_thumb.php';

Student::requireStudent();
if (!Notes::enabled() || !Notes::canRead()) {
    redirect('student/notes.php');
}
$id = (int)($_GET['id'] ?? 0);
$note = Notes::find($id);
if (!$note || !Notes::isOpen($note)) {
    flash('That note is no longer available.', 'error');
    redirect('student/notes.php');
}
Notes::recordView($id, Student::id());

$ext = (string)$note['file_ext'];
$kind = $ext === 'pdf' ? 'pdf' : (in_array($ext, ['jpg', 'png', 'webp'], true) ? 'pic' : 'file');
$canDl = Notes::canDownload($note);
$fileUrl = url('student/note_file.php?id=' . $id);
$dlUrl = url('student/note_file.php?id=' . $id . '&dl=1');
$bank = (int)$note['bank_chapter_id'];
$practice = $bank > 0 && Db::value('SELECT 1 FROM chapters WHERE id = ? AND is_visible = 1', [$bank]);

// Who is reading, for the mark across the page: a name, and the roll
// number or the end of the mobile, so a shared screenshot says whose it was.
$me = $_SESSION['student'] ?? [];
$row = Student::id() ? Db::one('SELECT name, roll_no, phone, email, signup_source, account_type FROM students WHERE id = ?', [(int)Student::id()]) : null;
$who = trim((string)($row['name'] ?? $me['name'] ?? ''));
$tagOf = '';
if ($row && Student::showsRoll($row) && (string)$row['roll_no'] !== '') {
    $tagOf = (string)$row['roll_no'];
} elseif (($p = preg_replace('/\D+/', '', (string)($row['phone'] ?? $me['phone'] ?? ''))) !== '') {
    $tagOf = '••' . substr($p, -4);
}
$mark = trim($who . ($tagOf !== '' ? ' · ' . $tagOf : '') . ' · ' . date('d M Y'));

ob_start(); ?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/notes.css')) ?>">
<?php if ($kind === 'pdf'): ?>
<script defer src="<?= e(asset_url('assets/vendor/pdfjs/pdf.min.js')) ?>"></script>
<script defer src="<?= e(asset_url('assets/js/note-viewer.js')) ?>"></script>
<?php endif; ?>
<?php
student_shell_start($note['title'], 'notes', ['head' => ob_get_clean()]);
?>
<main class="s-main">
    <div class="nv-head">
        <div>
            <a class="nv-back" href="<?= e(url('student/notes.php?chapter=' . (int)$note['note_chapter_id'])) ?>">‹ <?= e($note['chapter_name']) ?></a>
            <h1><?= e($note['title']) ?></h1>
            <p><?= e($note['section_name'] . ' › ' . $note['category_name'] . ' · ' . Notes::typeLabel($ext) . ', ' . Notes::size((float)$note['file_bytes'])) ?></p>
            <?php if ($note['description'] !== ''): ?><p style="margin-top: 6px;"><?= e($note['description']) ?></p><?php endif; ?>
        </div>
        <div class="nv-actions">
            <?php if ($canDl): ?><a class="s-btn quiet sm" href="<?= e($dlUrl) ?>">Download</a><?php endif; ?>
            <?php if ($practice): ?><a class="s-btn sm" href="<?= e(url('student/instructions.php?mode=practice&level=mixed&chapter_id=' . $bank)) ?>">Practise this chapter</a><?php endif; ?>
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
            <img src="<?= e($fileUrl) ?>" alt="<?= e($note['title']) ?>">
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
</main>
<?php student_shell_end(); ?>
