<?php
/**
 * The study library, one page per kind of file (lib/Notes.php,
 * Notes::PAGES): Notes here, and student/dpp.php, worksheets.php,
 * syllabus.php and reference.php, which set $notesPage and include this
 * file. Class or exam > subject > chapter > files; a syllabus or
 * reference page lists a subject's files at once. A worksheet shows its
 * answer key beside it.
 *
 * A page is offered only while it holds a file the student may open
 * (Notes::pageCounts()); opened by its address with none, it goes home.
 * Without the Feature access value "notes" the student sees what there
 * is, locked, and how to get it; nothing opens.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/note_thumb.php';

Student::requireStudent();
$pageKey = isset($notesPage, Notes::PAGES[$notesPage]) ? (string)$notesPage : 'notes';
[$pageName, , , $byChapter] = Notes::PAGES[$pageKey];
$home = Student::id() ? 'student/home.php' : 'student/select.php';
if (!Notes::enabled()) {
    flash('Study material is not available.', 'error');
    redirect($home);
}
if ((Notes::pageCounts()[$pageKey] ?? 0) === 0) {
    flash('There is nothing on the ' . $pageName . ' page yet.', 'error');
    redirect($home);
}
$can = Notes::canRead();
$me = $_SESSION['student'] ?? [];
$library = Notes::library($pageKey);
// On student/dpp.php's Files tab every link keeps the tab.
$tabQuery = !empty($dppTabs) ? 'tab=files' : '';
$self = static fn(string $query = ''): string => Notes::pageUrl($pageKey, trim($tabQuery . '&' . $query, '&'));

$q = trim((string)($_GET['q'] ?? ''));
$chapterId = (int)($_GET['chapter'] ?? 0);
$chapter = $can && $byChapter && $chapterId ? Notes::openChapter($chapterId) : null;
// The class in view: asked for, the chapter's own, one kept for the student's batch, else the first.
$sid = $chapter ? (int)$chapter['class_id'] : (int)($_GET['class'] ?? 0);
if (!isset($library[$sid])) {
    $sid = 0;
    foreach (Notes::myClasses() as $mine) {
        if (isset($library[$mine])) {
            $sid = $mine;
            break;
        }
    }
    $sid = $sid ?: (int)(array_key_first($library) ?? 0);
}
$class = $library[$sid] ?? null;
$cid = $chapter ? (int)$chapter['subject_id'] : (int)($_GET['subject'] ?? 0);
if ($class && !isset($class['subjects'][$cid])) {
    $cid = (int)(array_key_first($class['subjects']) ?? 0);
}
$subject = $class['subjects'][$cid] ?? null;

$results = $can && $q !== '' ? Notes::openSearch($q, $pageKey) : [];
$files = $chapter ? Notes::inChapter((int)$chapter['id'], $pageKey) : [];
// A syllabus or reference page lists the subject's files at once; a chaptered page its subject-wide files above the chapters.
$subjectFiles = [];
if ($can && !$chapter && $q === '' && $subject && (!$byChapter || $subject['loose'] > 0)) {
    $subjectFiles = Notes::inSubject((int)$subject['id'], $pageKey);
    if ($byChapter) {
        $subjectFiles = array_values(array_filter($subjectFiles, static fn($n) => $n['note_chapter_id'] === null));
    }
}
$recent = $can && Student::id() && !$chapter && $q === '' ? Notes::recent((int)Student::id(), $pageKey) : [];
$total = array_sum(array_column($library, 'notes'));
$practice = $chapter && (int)$chapter['chapter_id'] > 0
    && Db::value('SELECT 1 FROM chapters WHERE id = ? AND is_visible = 1', [(int)$chapter['chapter_id']]);

$icon = static fn(string $p): string => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
$docIcon = $icon('<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/>');
$lockIcon = $icon('<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>');
$filesWord = static fn(int $n): string => $n . ' ' . ($n === 1 ? 'file' : 'files');
$intro = [
    'notes'      => 'Study notes from your teachers, chapter by chapter. PDFs open right here.',
    'dpp'        => 'Daily practice problems, chapter by chapter.',
    'worksheets' => 'Worksheets with their answer keys, chapter by chapter. Try the sheet first, then check the key.',
    'syllabus'   => 'The syllabus for each subject of your class.',
    'reference'  => 'Reference material for each subject: tables, formula lists and more.',
][$pageKey];

/** One file as a card; a worksheet with its answer key gets a second link. */
$card = static function (array $n, bool $where = false): string {
    $meta = ($n['kind'] === 'answer_key' ? 'Answer key · ' : '')
        . ($where && $n['chapter_name'] ? $n['chapter_name'] . ' · ' : '')
        . Notes::typeLabel((string)$n['file_ext']) . ' · ' . Notes::size((float)$n['file_bytes']);
    $go = in_array($n['file_ext'], ['pdf', 'jpg', 'png', 'webp'], true) ? 'Read' : 'Open';
    $out = '<div class="nt-card-wrap"><a class="nt-card" href="' . e(url('student/note.php?id=' . (int)$n['id'])) . '">'
        . note_thumb($n, 's-nt-thumb')
        . '<span class="nt-card-body"><b>' . e($n['title']) . '</b><small>' . e($meta) . '</small>'
        . '<span class="go">' . $go . ' →</span></span></a>';
    if (Notes::hasKey($n)) {
        $out .= '<a class="nt-key-link" href="' . e(url('student/note.php?id=' . (int)$n['id'] . '&key=1')) . '">Answer key →</a>';
    }
    return $out . '</div>';
};

ob_start(); ?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/notes.css')) ?>">
<?php
student_shell_start($pageName, $pageKey, ['head' => ob_get_clean()]);
?>
<main class="s-main">
<?= !empty($dppTabs) ? $dppTabs : '' /* student/dpp.php: the teacher's DPPs beside the files (migration 097) */ ?>
    <div class="s-head-row">
        <div class="s-head">
            <h1><?= $chapter ? e($chapter['name']) : e($pageName) ?></h1>
            <p><?= $chapter
                ? e($chapter['class_name'] . ' › ' . $chapter['subject_name'] . ' · ' . $filesWord(count($files)))
                : e($intro) ?></p>
        </div>
        <?php if ($chapter): ?>
            <div class="s-head-actions">
                <a class="s-btn quiet sm" href="<?= e($self('class=' . (int)$chapter['class_id'] . '&subject=' . (int)$chapter['subject_id'])) ?>">‹ All chapters</a>
                <?php if ($practice): ?><a class="s-btn sm" href="<?= e(url('student/instructions.php?mode=practice&level=mixed&chapter_id=' . (int)$chapter['chapter_id'])) ?>">Practise this chapter</a><?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

<?php if (!$can): ?>
    <section class="s-card nt-lock">
        <span class="ico"><?= $lockIcon ?></span>
        <div class="grow">
            <h2>Study material comes with <?= Student::id() ? 'a plan' : 'an account' ?></h2>
            <?php $isUser = Student::id() && ($me['type'] ?? '') === Student::TYPE_USER && Plans::all(true); ?>
            <p><?= e($isUser && $total
                ? 'Your free account does not include study material. With a plan you open all ' . $filesWord($total) . ' here.'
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

<?php if ($can && !$chapter): ?>
    <form class="nt-search" method="get" action="<?= e($self()) ?>" role="search">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search <?= e($filesWord($total)) ?> by title, chapter or subject" aria-label="Search <?= e($pageName) ?>">
        <button type="submit" class="s-btn">Search</button>
    </form>
<?php endif; ?>

<?php if ($q !== '' && $can): ?>
    <section class="s-card">
        <h2><?= $results ? count($results) . ' found for "' . e($q) . '"' : 'Nothing found for "' . e($q) . '"' ?></h2>
        <?php if ($results): ?>
            <div class="nt-grid"><?php foreach ($results as $n) echo $card($n, true); ?></div>
        <?php else: ?>
            <p class="s-muted" style="margin: 0;">Try a chapter's name, or fewer words. <a href="<?= e($self()) ?>">Show everything</a></p>
        <?php endif; ?>
    </section>

<?php elseif ($chapter): ?>
    <?php if ($files): ?>
        <div class="nt-grid"><?php foreach ($files as $n) echo $card($n); ?></div>
    <?php else: ?>
        <section class="s-card"><p class="s-muted" style="margin: 0;">Nothing in this chapter yet.</p></section>
    <?php endif; ?>

<?php else: ?>
    <?php if ($recent): ?>
        <section class="s-card">
            <h2>Opened lately</h2>
            <div class="nt-grid"><?php foreach ($recent as $n) echo $card($n, true); ?></div>
        </section>
    <?php endif; ?>

    <?php if (count($library) > 1): ?>
        <nav class="nt-tabs" aria-label="Classes and exams">
            <?php foreach ($library as $s): ?>
                <a class="nt-tab" href="<?= e($self('class=' . (int)$s['id'])) ?>"<?= (int)$s['id'] === $sid ? ' aria-current="page"' : '' ?>><?= e($s['name']) ?> <small><?= (int)$s['notes'] ?></small></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <?php if ($class && count($class['subjects']) > 1): ?>
        <nav class="nt-chips" aria-label="Subjects">
            <?php foreach ($class['subjects'] as $c): ?>
                <a class="nt-tab" href="<?= e($self('class=' . $sid . '&subject=' . (int)$c['id'])) ?>"<?= (int)$c['id'] === $cid ? ' aria-current="page"' : '' ?>>
                    <span class="dot" style="background: var(--s-x-<?= e($c['colour']) ?>);" aria-hidden="true"></span><?= e($c['name']) ?> <small><?= (int)$c['notes'] ?></small>
                </a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <?php if ($subject): $colour = (string)$subject['colour']; ?>
        <section class="s-card">
            <h2><?= e($class['name'] . ' · ' . $subject['name']) ?></h2>
            <?php if ($subjectFiles): ?>
                <?php if ($byChapter): ?><h3 class="nt-sub">For the whole subject</h3><?php endif; ?>
                <div class="nt-grid"><?php foreach ($subjectFiles as $n) echo $card($n, true); ?></div>
            <?php elseif (!$byChapter && !$can): ?>
                <p class="s-muted" style="margin: 0;"><?= e($filesWord((int)$subject['notes'])) ?> here, locked.</p>
            <?php endif; ?>
            <?php if ($byChapter && $subject['chapters']): ?>
                <?php if ($subjectFiles): ?><h3 class="nt-sub">Chapters</h3><?php endif; ?>
                <div class="nt-chapters">
                    <?php foreach ($subject['chapters'] as $h):
                        $inner = '<span class="ico" style="background: var(--s-x-' . e($colour) . '-soft); color: var(--s-x-' . e($colour) . ');">' . ($can ? $docIcon : $lockIcon) . '</span>'
                            . '<span><b>' . e($h['name']) . '</b><small>' . e($filesWord((int)$h['notes'])) . '</small></span>'; ?>
                        <?php if ($can): ?>
                            <a class="nt-chapter" href="<?= e($self('chapter=' . (int)$h['id'])) ?>"><?= $inner ?></a>
                        <?php else: ?>
                            <div class="nt-chapter is-locked"><?= $inner ?></div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
<?php endif; ?>
</main>
<?php student_shell_end(); ?>
