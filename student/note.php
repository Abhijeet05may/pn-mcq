<?php
/**
 * Reading one note. A PDF is drawn page by page by PDF.js (self-hosted,
 * assets/vendor/pdfjs), so it reads on a phone too, where the browser
 * would only download it; a picture is shown; Word, PowerPoint and Excel
 * files download. The student's name lies faintly across each page.
 * A read-only note offers no download (Notes::canDownload()). A
 * worksheet's answer key (&key=1) is read here the same way, with a
 * switch between the two.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/note_thumb.php';

Student::requireStudent();
if (!Notes::enabled() || !Notes::canRead()) {
    redirect(Student::id() ? 'student/home.php' : 'student/select.php');
}
$id = (int)($_GET['id'] ?? 0);
$note = Notes::find($id);
if (!$note || !Notes::isOpen($note)) {
    flash('That note is no longer available.', 'error');
    redirect(Student::id() ? 'student/home.php' : 'student/select.php');
}
Notes::recordView($id, Student::id());
$showKey = !empty($_GET['key']) && Notes::hasKey($note);
$file = $showKey ? Notes::keyFile($note) : $note;
$pageKey = Notes::pageOf((string)$note['kind']);
$back = $note['note_chapter_id'] && Notes::PAGES[$pageKey][3]
    ? [Notes::pageUrl($pageKey, 'chapter=' . (int)$note['note_chapter_id']), (string)$note['chapter_name']]
    : [Notes::pageUrl($pageKey, 'class=' . (int)$note['class_id'] . '&subject=' . (int)$note['category_id']), (string)$note['subject_name']];

$ext = (string)$file['file_ext'];
$kind = $ext === 'pdf' ? 'pdf' : (in_array($ext, ['jpg', 'png', 'webp'], true) ? 'pic' : 'file');
$canDl = Notes::canDownload($file);
$keyQ = $showKey ? '&key=1' : '';
$fileUrl = url('student/note_file.php?id=' . $id . $keyQ);
$dlUrl = url('student/note_file.php?id=' . $id . $keyQ . '&dl=1');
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
student_shell_start(($showKey ? 'Answer key: ' : '') . $note['title'], $pageKey, ['head' => ob_get_clean()]);
?>
<main class="s-main">
    <div class="nv-head">
        <div>
            <a class="nv-back" href="<?= e($back[0]) ?>">‹ <?= e($back[1]) ?></a>
            <h1><?= $showKey ? 'Answer key: ' : '' ?><?= e($note['title']) ?></h1>
            <p><?= e($note['class_name'] . ' › ' . $note['subject_name'] . ' · ' . Notes::typeLabel($ext) . ', ' . Notes::size((float)$file['file_bytes'])) ?></p>
            <?php if (Notes::hasKey($note)): ?>
                <nav class="nv-switch" aria-label="Worksheet or answer key" style="margin-top: 8px;">
                    <a href="<?= e(url('student/note.php?id=' . $id)) ?>"<?= $showKey ? '' : ' aria-current="page"' ?>>Worksheet</a>
                    <a href="<?= e(url('student/note.php?id=' . $id . '&key=1')) ?>"<?= $showKey ? ' aria-current="page"' : '' ?>>Answer key</a>
                </nav>
            <?php endif; ?>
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
        <?= note_thumb($showKey ? ['title' => 'Answer key: ' . $note['title']] + $file + $note : $note, 's-nt-thumb') ?>
        <div>
            <h2 style="margin: 0 0 4px;">A <?= e(Notes::typeLabel($ext)) ?> file</h2>
            <p class="s-muted" style="margin: 0 0 12px;">Download it and open it with <?= e(Notes::typeLabel($ext)) ?> or a free app that reads it.</p>
            <a class="s-btn" href="<?= e($dlUrl) ?>">Download <?= e(Notes::size((float)$file['file_bytes'])) ?></a>
        </div>
    </section>
<?php endif; ?>
</main>
<?php student_shell_end(); ?>
