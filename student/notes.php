<?php
/**
 * Study notes: the library a student browses, section > category >
 * chapter > notes (lib/Notes.php). Shown while the super admin has notes
 * on. Without the Feature access value "notes" the student sees what
 * there is, locked, and how to get it; no note opens.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/note_thumb.php';

Student::requireStudent();
if (!Notes::enabled()) {
    flash('Notes are not available.', 'error');
    redirect(Student::id() ? 'student/home.php' : 'student/select.php');
}
$can = Notes::canRead();
$me = $_SESSION['student'] ?? [];
$library = Notes::library();

$q = trim((string)($_GET['q'] ?? ''));
$chapterId = (int)($_GET['chapter'] ?? 0);
$chapter = $can && $chapterId ? Notes::openChapter($chapterId) : null;
// The section and category in view: asked for, the chapter's own, else the first.
$sid = $chapter ? (int)$chapter['section_id'] : (int)($_GET['section'] ?? 0);
if (!isset($library[$sid])) {
    $sid = (int)(array_key_first($library) ?? 0);
}
$section = $library[$sid] ?? null;
$cid = $chapter ? (int)$chapter['category_id'] : (int)($_GET['category'] ?? 0);
if ($section && !isset($section['categories'][$cid])) {
    $cid = (int)(array_key_first($section['categories']) ?? 0);
}
$category = $section['categories'][$cid] ?? null;

$results = $can && $q !== '' ? Notes::openSearch($q) : [];
$notes = $chapter ? Notes::inChapter((int)$chapter['id']) : [];
$recent = $can && Student::id() && !$chapter && $q === '' ? Notes::recent((int)Student::id()) : [];
$total = array_sum(array_column($library, 'notes'));
$practice = $chapter && (int)$chapter['chapter_id'] > 0
    && Db::value('SELECT 1 FROM chapters WHERE id = ? AND is_visible = 1', [(int)$chapter['chapter_id']]);

$icon = static fn(string $p): string => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
$docIcon = $icon('<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/>');
$lockIcon = $icon('<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>');
$notesWord = static fn(int $n): string => $n . ' ' . ($n === 1 ? 'note' : 'notes');

/** One note as a card. */
$card = static function (array $n): string {
    // A DPP, worksheet, syllabus or answer key says so (migration 047).
    $meta = (!empty($n['kind']) && $n['kind'] !== 'note' ? (Notes::KINDS[$n['kind']] ?? '') . ' · ' : '')
        . Notes::typeLabel((string)$n['file_ext']) . ' · ' . Notes::size((float)$n['file_bytes']);
    $go = in_array($n['file_ext'], ['pdf', 'jpg', 'png', 'webp'], true) ? 'Read' : 'Open';
    return '<a class="nt-card" href="' . e(url('student/note.php?id=' . (int)$n['id'])) . '">'
        . note_thumb($n, 's-nt-thumb')
        . '<span class="nt-card-body"><b>' . e($n['title']) . '</b><small>' . e($meta) . '</small>'
        . '<span class="go">' . $go . ' →</span></span></a>';
};

ob_start(); ?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/notes.css')) ?>">
<?php
student_shell_start('Notes', 'notes', ['head' => ob_get_clean()]);
?>
<main class="s-main">
    <div class="s-head-row">
        <div class="s-head">
            <h1><?= $chapter ? e($chapter['name']) : 'Notes' ?></h1>
            <p><?= $chapter
                ? e($chapter['section_name'] . ' › ' . $chapter['category_name'] . ' · ' . $notesWord(count($notes)))
                : 'Study notes from your teachers, chapter by chapter. PDFs open right here.' ?></p>
        </div>
        <?php if ($chapter): ?>
            <div class="s-head-actions">
                <a class="s-btn quiet sm" href="<?= e(url('student/notes.php?section=' . (int)$chapter['section_id'] . '&category=' . (int)$chapter['category_id'])) ?>">‹ All chapters</a>
                <?php if ($practice): ?><a class="s-btn sm" href="<?= e(url('student/instructions.php?mode=practice&level=mixed&chapter_id=' . (int)$chapter['chapter_id'])) ?>">Practise this chapter</a><?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

<?php if (!$can): ?>
    <section class="s-card nt-lock">
        <span class="ico"><?= $lockIcon ?></span>
        <div class="grow">
            <h2>Notes come with <?= Student::id() ? 'a plan' : 'an account' ?></h2>
            <?php $isUser = Student::id() && ($me['type'] ?? '') === Student::TYPE_USER && Plans::all(true);
            $chapterCount = 0;
            foreach ($library as $s) foreach ($s['categories'] as $c) $chapterCount += count($c['chapters']); ?>
            <p><?= e($isUser && $total
                ? 'Your free account does not include study notes. With a plan you read all ' . $total . ' ' . ($total === 1 ? 'note' : 'notes') . ' in ' . $chapterCount . ' ' . ($chapterCount === 1 ? 'chapter' : 'chapters') . ' here.'
                : Access::why('Study notes are')) ?></p>
            <?php if (!Student::id()): ?>
                <a class="s-btn sm" href="<?= e(url('student/login.php')) ?>">Sign in</a>
                <?php if (Student::signupOpen()): ?><a class="s-btn quiet sm" href="<?= e(url('student/signup.php')) ?>">Create an account</a><?php endif; ?>
            <?php elseif (($me['type'] ?? '') === Student::TYPE_USER && Plans::all(true)): ?>
                <a class="s-btn sm" href="<?= e(url('student/plans.php')) ?>">See plans</a>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php if (!$library): ?>
    <section class="s-card"><p class="s-muted" style="margin: 0;">No notes yet. Your teachers are adding them; check back soon.</p></section>
<?php else: ?>

    <?php if ($can && !$chapter): ?>
        <form class="nt-search" method="get" role="search">
            <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search <?= e((string)$total) ?> notes by title or chapter" aria-label="Search notes">
            <button type="submit" class="s-btn">Search</button>
        </form>
    <?php endif; ?>

    <?php if ($q !== '' && $can): ?>
        <section class="s-card">
            <h2><?= $results ? count($results) . ' found for "' . e($q) . '"' : 'Nothing found for "' . e($q) . '"' ?></h2>
            <?php if ($results): ?>
                <div class="nt-grid"><?php foreach ($results as $n) echo $card($n); ?></div>
            <?php else: ?>
                <p class="s-muted" style="margin: 0;">Try a chapter's name, or fewer words. <a href="<?= e(url('student/notes.php')) ?>">Show all notes</a></p>
            <?php endif; ?>
        </section>

    <?php elseif ($chapter): ?>
        <?php if ($notes): ?>
            <div class="nt-grid"><?php foreach ($notes as $n) echo $card($n); ?></div>
        <?php else: ?>
            <section class="s-card"><p class="s-muted" style="margin: 0;">No notes in this chapter yet.</p></section>
        <?php endif; ?>

    <?php else: ?>
        <?php if ($recent): ?>
            <section class="s-card">
                <h2>Opened lately</h2>
                <div class="nt-grid"><?php foreach ($recent as $n) echo $card($n); ?></div>
            </section>
        <?php endif; ?>

        <?php if (count($library) > 1): ?>
            <nav class="nt-tabs" aria-label="Sections">
                <?php foreach ($library as $s): ?>
                    <a class="nt-tab" href="?section=<?= (int)$s['id'] ?>"<?= (int)$s['id'] === $sid ? ' aria-current="page"' : '' ?>>
                        <span class="dot" style="background: var(--s-x-<?= e($s['colour']) ?>);" aria-hidden="true"></span><?= e($s['name']) ?> <small><?= (int)$s['notes'] ?></small>
                    </a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
        <?php if ($section && count($section['categories']) > 1): ?>
            <nav class="nt-chips" aria-label="Categories">
                <?php foreach ($section['categories'] as $c): ?>
                    <a class="nt-tab" href="?section=<?= $sid ?>&amp;category=<?= (int)$c['id'] ?>"<?= (int)$c['id'] === $cid ? ' aria-current="page"' : '' ?>><?= e($c['name']) ?> <small><?= (int)$c['notes'] ?></small></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>

        <?php if ($category): $colour = (string)$section['colour']; ?>
            <section class="s-card">
                <h2><?= e($section['name'] . ' · ' . $category['name']) ?></h2>
                <div class="nt-chapters">
                    <?php foreach ($category['chapters'] as $h):
                        $inner = '<span class="ico" style="background: var(--s-x-' . e($colour) . '-soft); color: var(--s-x-' . e($colour) . ');">' . ($can ? $docIcon : $lockIcon) . '</span>'
                            . '<span><b>' . e($h['name']) . '</b><small>' . e($notesWord((int)$h['notes'])) . '</small></span>'; ?>
                        <?php if ($can): ?>
                            <a class="nt-chapter" href="?chapter=<?= (int)$h['id'] ?>"><?= $inner ?></a>
                        <?php else: ?>
                            <div class="nt-chapter is-locked"><?= $inner ?></div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
</main>
<?php student_shell_end(); ?>
