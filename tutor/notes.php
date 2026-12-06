<?php
/**
 * Study notes for a teacher user whose product carries them (lib/TutorShop.php,
 * lib/Notes.php; migration 083, decision F83): the classes their products
 * give, class > subject > chapter (090). Only files open to everyone: never
 * a batch's, nor a class kept for batches. A worksheet shows its answer key.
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
$subjectId = (int)($_GET['subject'] ?? 0);
$open = null;
foreach ($library as $s) {
    foreach ($s['subjects'] as $c) {
        if ($chapterId && isset($c['chapters'][$chapterId])) {
            $open = ['name' => $c['chapters'][$chapterId]['name'], 'where' => $s['name'] . ' › ' . $c['name']];
        } elseif (!$chapterId && $subjectId === (int)$c['id'] && $c['loose']) {
            $open = ['name' => $c['name'], 'where' => $s['name'] . ' · the whole subject'];
        }
    }
}
$notes = !$open ? [] : ($chapterId ? Notes::tutorChapter($chapterId, $sections) : Notes::tutorLoose($subjectId, $sections));

tutor_open($open ? (string)$open['name'] : 'Notes', $tutor, 'notes', '<link rel="stylesheet" href="' . e(asset_url('assets/css/notes.css')) . '">');
?>
<?php if ($open): ?>
    <div>
        <a class="s-small" href="<?= e(url('tutor/notes.php')) ?>">‹ All notes</a>
        <h1 style="margin: 4px 0 0;"><?= e((string)$open['name']) ?></h1>
        <p class="s-small s-muted" style="margin: 4px 0 0;"><?= e((string)$open['where']) ?></p>
    </div>
    <div class="nt-grid">
        <?php foreach ($notes as $n): ?>
            <div class="nt-card-wrap">
                <a class="nt-card" href="<?= e(url('tutor/note.php?id=' . (int)$n['id'])) ?>">
                    <?= note_thumb($n, 's-nt-thumb') ?>
                    <span class="nt-card-body"><b><?= e((string)$n['title']) ?></b>
                        <small><?= e((Notes::KINDS[$n['kind']] ?? 'Notes') . ' · ' . Notes::typeLabel((string)$n['file_ext']) . ' · ' . Notes::size((float)$n['file_bytes'])) ?></small>
                        <span class="go"><?= in_array($n['file_ext'], ['pdf', 'jpg', 'png', 'webp'], true) ? 'Read' : 'Open' ?> →</span></span>
                </a>
                <?php if (Notes::hasKey($n)): ?><a class="nt-key-link" href="<?= e(url('tutor/note.php?id=' . (int)$n['id'] . '&key=1')) ?>">Answer key →</a><?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <div>
        <h1 style="margin: 0;">Notes</h1>
        <p class="s-small s-muted" style="margin: 4px 0 0;">The study material your access includes, to read on the site. Your name is shown across each page.</p>
    </div>
    <?php if (!$library): ?>
        <section class="s-card"><p class="s-muted" style="margin: 0;">No notes here yet.</p></section>
    <?php endif; ?>
    <?php foreach ($library as $s): ?>
        <section class="s-card">
            <div class="s-label"><?= e((string)$s['name']) ?> · <?= (int)$s['notes'] ?> file<?= (int)$s['notes'] === 1 ? '' : 's' ?></div>
            <?php foreach ($s['subjects'] as $c): ?>
                <p class="s-small" style="margin: 10px 0 4px;"><b><?= e((string)$c['name']) ?></b></p>
                <ul class="t-list">
                    <?php if ($c['loose']): ?>
                        <li><a href="<?= e(url('tutor/notes.php?subject=' . (int)$c['id'])) ?>">Syllabus and references</a><span class="s-small s-muted"><?= (int)$c['loose'] ?></span></li>
                    <?php endif; ?>
                    <?php foreach ($c['chapters'] as $h): ?>
                        <li><a href="<?= e(url('tutor/notes.php?chapter=' . (int)$h['id'])) ?>"><?= e((string)$h['name']) ?></a><span class="s-small s-muted"><?= (int)$h['notes'] ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
<?php tutor_close(); ?>
