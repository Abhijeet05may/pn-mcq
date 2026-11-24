<?php
/**
 * Study notes for a teacher user whose product carries them (lib/TutorShop.php,
 * lib/Notes.php; migration 083, decision F83): the sections their products
 * give, chapter by chapter. Only notes open to everyone, never a batch's.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';
require_once __DIR__ . '/../includes/note_thumb.php';

$tutor = Tutor::requireTutor();
$sections = TutorShop::notesAccess((int)$tutor['id']);
if ($sections === null) {
    flash('Study notes come with a product that includes them. See Buy access.', 'error');
    redirect('tutor/index.php');
}
$library = Notes::tutorLibrary($sections);
$chapterId = (int)($_GET['chapter'] ?? 0);
$chapter = null;
foreach ($library as $s) {
    foreach ($s['categories'] as $c) {
        if (isset($c['chapters'][$chapterId])) {
            $chapter = $c['chapters'][$chapterId] + ['section' => $s['name'], 'category' => $c['name']];
        }
    }
}
$notes = $chapter ? Notes::tutorChapter($chapterId, $sections) : [];

tutor_open($chapter ? (string)$chapter['name'] : 'Notes', $tutor, 'notes', '<link rel="stylesheet" href="' . e(asset_url('assets/css/notes.css')) . '">');
?>
<?php if ($chapter): ?>
    <div>
        <a class="s-small" href="<?= e(url('tutor/notes.php')) ?>">‹ All notes</a>
        <h1 style="margin: 4px 0 0;"><?= e((string)$chapter['name']) ?></h1>
        <p class="s-small s-muted" style="margin: 4px 0 0;"><?= e($chapter['section'] . ' › ' . $chapter['category']) ?></p>
    </div>
    <div class="nt-grid">
        <?php foreach ($notes as $n): ?>
            <a class="nt-card" href="<?= e(url('tutor/note.php?id=' . (int)$n['id'])) ?>">
                <?= note_thumb($n, 's-nt-thumb') ?>
                <span class="nt-card-body"><b><?= e((string)$n['title']) ?></b>
                    <small><?= e((!empty($n['kind']) && $n['kind'] !== 'note' ? (Notes::KINDS[$n['kind']] ?? '') . ' · ' : '') . Notes::typeLabel((string)$n['file_ext']) . ' · ' . Notes::size((float)$n['file_bytes'])) ?></small>
                    <span class="go"><?= in_array($n['file_ext'], ['pdf', 'jpg', 'png', 'webp'], true) ? 'Read' : 'Open' ?> →</span></span>
            </a>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <div>
        <h1 style="margin: 0;">Notes</h1>
        <p class="s-small s-muted" style="margin: 4px 0 0;">The study notes your access includes, to read on the site. Your name is shown across each page.</p>
    </div>
    <?php if (!$library): ?>
        <section class="s-card"><p class="s-muted" style="margin: 0;">No notes here yet.</p></section>
    <?php endif; ?>
    <?php foreach ($library as $s): ?>
        <section class="s-card">
            <div class="s-label"><?= e((string)$s['name']) ?> · <?= (int)$s['notes'] ?> note<?= (int)$s['notes'] === 1 ? '' : 's' ?></div>
            <?php foreach ($s['categories'] as $c): ?>
                <p class="s-small" style="margin: 10px 0 4px;"><b><?= e((string)$c['name']) ?></b></p>
                <ul class="t-list">
                    <?php foreach ($c['chapters'] as $h): ?>
                        <li><a href="<?= e(url('tutor/notes.php?chapter=' . (int)$h['id'])) ?>"><?= e((string)$h['name']) ?></a><span class="s-small s-muted"><?= (int)$h['notes'] ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
<?php tutor_close(); ?>
