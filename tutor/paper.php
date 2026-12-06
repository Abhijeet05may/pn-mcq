<?php
/**
 * Building one of a teacher user's papers (lib/PrintPaper.php, migration
 * 064): bank questions only from the chapters the institute opened to
 * teachers, never one a coming group test has fixed, within their access and
 * the questions a paper may hold. The answers are shown here: they are the
 * teacher's to check.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$who = Tutor::who($tutor);
$id = (int)($_GET['id'] ?? 0);
$paper = PrintPaper::forStaff($who, $id);
if (!$paper) {
    flash('That paper is not one you can open.', 'error');
    redirect('tutor/papers.php');
}
$access = Tutor::paperAccess($tutor);
// Printing is the plan's too (1.77.0): closed once access ends; the trial's prints carry its mark.
$printWhy = Tutor::printBlock($tutor);
$asTrial = $printWhy === null && Tutor::printsAsTrial($tutor);
// The free plan (1.79.0): papers are seen inside the panel, never downloaded.
$viewOnly = $printWhy !== null && $access['free'];
$onSale = TutorShop::ready() && TutorShop::products(true);
$self = 'tutor/paper.php?id=' . $id;
$pick = ['chapter' => (int)($_GET['chapter'] ?? 0), 'type' => (string)($_GET['type'] ?? ''), 'level' => (string)($_GET['level'] ?? ''),
    'text' => (string)($_GET['text'] ?? ''), 'page' => max(1, (int)($_GET['page'] ?? 1))];
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $section = (string)($_POST['section'] ?? '');
    $marks = (string)($_POST['marks'] ?? '');
    try {
        if (in_array($action, ['random', 'bank'], true) && !$access['edit']) {
            throw new InvalidArgumentException($access['why']);
        }
        if ($action === 'items') {
            $op = (string)($_POST['op'] ?? '');
            if (preg_match('/^(up|down|remove)-(\d+)$/', $op, $m)) {
                $m[1] === 'remove' ? PrintPaper::remove($who, $id, (int)$m[2]) : PrintPaper::move($who, $id, (int)$m[2], $m[1] === 'up' ? -1 : 1);
                redirect($self . '#paper');
            }
            $rows = [];
            foreach ((array)($_POST['sec'] ?? []) as $itemId => $sec) {
                $rows[(int)$itemId] = ['section' => (string)$sec, 'marks' => (string)($_POST['mk'][$itemId] ?? '')];
            }
            PrintPaper::saveItems($who, $id, $rows);
            flash('Sections and marks saved.');
            redirect($self . '#paper');
        }
        if ($action === 'random') {
            $n = PrintPaper::addRandom($who, $id, (int)($_POST['chapter_id'] ?? 0), (string)($_POST['type'] ?? ''), (string)($_POST['level'] ?? ''), (int)($_POST['count'] ?? 0), $section, $marks);
            flash($n > 0 ? $n . ' question' . ($n === 1 ? '' : 's') . ' added.' : 'No more questions of that kind in the chapter.', $n > 0 ? 'success' : 'error');
            redirect($self . '#paper');
        }
        if ($action === 'bank') {
            $n = PrintPaper::addBank($who, $id, (array)($_POST['q'] ?? []), $section, $marks);
            flash($n . ' question' . ($n === 1 ? '' : 's') . ' added.');
            redirect($self . '&' . http_build_query(array_filter($pick)) . '#pick');
        }
        if ($action === 'details') {
            PrintPaper::update($who, $id, $_POST);
            flash('Paper changed.');
            redirect($self);
        }
        if ($action === 'delete') {
            PrintPaper::delete($who, $id);
            flash('Paper deleted.');
            redirect('tutor/papers.php');
        }
    } catch (RuntimeException | InvalidArgumentException $e) {
        $error = error_text($e);
    }
}

$items = PrintPaper::items($paper);
$total = array_sum(array_map(static fn($it) => (float)($it['marks'] ?? 0), $items));
$chapters = PrintPaper::chapters($who);
$found = $pick['chapter'] > 0 ? PrintPaper::search($who, $paper, $pick['chapter'], $pick['type'], $pick['level'], $pick['text'], $pick['page']) : null;

/** A chapter <select>, grouped by course, and by subject once there are several. */
$chapterSelect = static function (string $name, int $chosen, string $idAttr) use ($chapters): void { ?>
    <select id="<?= e($idAttr) ?>" name="<?= e($name) ?>" class="s-select" required>
        <option value="">Choose a chapter</option>
        <?php foreach (Tutor::chapterGroups($chapters) as $group => $chs): ?>
            <optgroup label="<?= e($group) ?>">
                <?php foreach ($chs as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $chosen === (int)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?></option>
                <?php endforeach; ?>
            </optgroup>
        <?php endforeach; ?>
    </select>
<?php };

tutor_open((string)$paper['title'], $tutor, 'papers');
?>
<p style="margin: 0;"><a href="<?= e(url('tutor/papers.php')) ?>">← My papers</a></p>
<h1 style="margin: 0;"><?= e((string)$paper['title']) ?></h1>
<?php if ($error): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>

<div class="s-split">
<div class="s-split-main">
<section class="s-card">
    <p style="margin: 0 0 10px;"><?= e(PrintPaper::KINDS[$paper['kind']] ?? '') ?> · <?= count($items) ?> of up to <?= (int)$access['max_questions'] ?> questions<?= $total > 0 ? ' · ' . e(PrintPaper::num($total)) . ' marks' : '' ?></p>
    <?php if ($items && $viewOnly): ?>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <a class="s-btn" href="<?= e(url('tutor/paper_view.php?id=' . $id)) ?>">View paper</a>
            <a class="s-btn quiet" href="<?= e(url('tutor/paper_view.php?id=' . $id . '&key=1')) ?>">View answer key</a>
            <?php if ($onSale): ?><a class="s-btn quiet" href="<?= e(url('tutor/products.php')) ?>"><?= tutor_icon('download') ?> Buy a plan to download</a><?php endif; ?>
        </div>
        <p class="s-small s-muted" style="margin: 8px 0 0;">Free plan: papers are seen here, with your details across them; downloading and printing come with a plan.</p>
    <?php elseif ($items && $printWhy !== null): ?>
        <div class="tp-renew" role="note">
            <p><?= e($printWhy) ?></p>
            <?php if ($onSale): ?><a class="s-btn sm" href="<?= e(url('tutor/products.php')) ?>">Buy access</a><?php endif; ?>
        </div>
    <?php elseif ($items): ?>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <a class="s-btn" href="<?= e(url('tutor/paper_out.php?id=' . $id . '&download=1')) ?>" target="_blank" rel="noopener"><?= tutor_icon('download') ?> Download PDF</a>
            <a class="s-btn quiet" href="<?= e(url('tutor/paper_out.php?id=' . $id . '&key=1&download=1')) ?>" target="_blank" rel="noopener">Answer key PDF</a>
            <a class="s-btn quiet" href="<?= e(url('tutor/paper_out.php?id=' . $id . '&set=B&download=1')) ?>" target="_blank" rel="noopener">Set B</a>
            <a class="s-btn quiet" href="<?= e(url('tutor/paper_out.php?id=' . $id)) ?>" target="_blank" rel="noopener">Preview</a>
        </div>
        <?php if (!empty($paper['printed_at'])): ?><p class="s-small s-muted" style="margin: 8px 0 0;">Last downloaded <?= e(date('j M Y, g:i a', (int)strtotime((string)$paper['printed_at']))) ?>.</p><?php endif; ?>
        <?php if ($asTrial): ?><p class="s-small s-muted" style="margin: 8px 0 0;">On the free trial every printed page carries a "Free trial" mark<?= $onSale ? '; <a href="' . e(url('tutor/products.php')) . '">buy access</a> to print without it' : '' ?>.</p><?php endif; ?>
    <?php else: ?>
        <p class="s-small s-muted" style="margin: 0;">Add questions below, then print.</p>
    <?php endif; ?>
</section>

<section class="s-card" id="paper">
    <div class="s-label">Questions on the paper</div>
    <?php if (!$items): ?>
        <p class="s-muted">None yet.</p>
    <?php else: ?>
        <form method="post" action="<?= e(url($self)) ?>" class="tex">
            <?= csrf_field() ?><input type="hidden" name="action" value="items">
            <ol class="tp-items">
                <?php foreach ($items as $i => $it):
                    $q = $it['q']; ?>
                    <li>
                        <div class="tp-head">
                            <b>Q<?= $i + 1 ?></b>
                            <span class="s-small s-muted"><?= $q ? e(PrintPaper::TYPES[$q['question_type']] ?? '') . ' · ' . e((string)($q['chapter_name'] ?? '')) : 'No longer in the bank; left out of the print.' ?></span>
                        </div>
                        <?php if ($q): ?><div><?= rich((string)$q['question'], true) ?></div>
                            <?php if (!empty($q['image'])): ?><div class="tp-fig"><img src="<?= e(image_url((string)$q['image'])) ?>" alt="Figure"></div><?php endif; ?>
                            <p class="s-small" style="margin: 4px 0;">Answer: <?= e(PrintPaper::answer($q, array_values(array_filter(range(1, 6), static fn($o) => (string)($q['option' . $o] ?? '') !== '' || !empty($q['option' . $o . '_image']) || ((int)$q['options_in_figure'] && $o <= 4))))) ?></p>
                        <?php endif; ?>
                        <div class="tp-tools">
                            <input type="text" name="sec[<?= (int)$it['id'] ?>]" class="s-input" maxlength="80" placeholder="Section" value="<?= e((string)$it['section']) ?>" aria-label="Section of Q<?= $i + 1 ?>">
                            <input type="number" name="mk[<?= (int)$it['id'] ?>]" class="s-input tp-mk" min="0" max="1000" step="0.5" placeholder="Marks" value="<?= $it['marks'] !== null ? e(PrintPaper::num((float)$it['marks'])) : '' ?>" aria-label="Marks of Q<?= $i + 1 ?>">
                            <button type="submit" name="op" value="up-<?= (int)$it['id'] ?>" class="s-btn quiet sm" <?= $i === 0 ? 'disabled' : '' ?> aria-label="Move up">↑</button>
                            <button type="submit" name="op" value="down-<?= (int)$it['id'] ?>" class="s-btn quiet sm" <?= $i === count($items) - 1 ? 'disabled' : '' ?> aria-label="Move down">↓</button>
                            <button type="submit" name="op" value="remove-<?= (int)$it['id'] ?>" class="s-btn quiet sm">Remove</button>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ol>
            <button type="submit" class="s-btn">Save sections and marks</button>
        </form>
    <?php endif; ?>
</section>

<?php if ($access['edit'] && $chapters): ?>
        <section class="s-card" id="pick">
            <div class="s-label">Choose questions yourself</div>
            <form method="get" action="<?= e(url('tutor/paper.php')) ?>" style="margin-top: 8px;">
                <input type="hidden" name="id" value="<?= $id ?>">
                <div class="t-field"><label for="p-ch">Chapter</label><?php $chapterSelect('chapter', $pick['chapter'], 'p-ch'); ?></div>
                <div class="t-field"><label for="p-text">Words in the question <span class="s-small s-muted">optional</span></label><input type="search" id="p-text" name="text" class="s-input" maxlength="100" value="<?= e($pick['text']) ?>"></div>
                <button type="submit" class="s-btn quiet">Show questions</button>
            </form>
            <?php if ($found !== null): ?>
                <?php if (!$found['rows']): ?>
                    <p class="s-muted">No questions match.</p>
                <?php else: ?>
                    <form method="post" action="<?= e(url($self . '&' . http_build_query(array_filter($pick)))) ?>" class="tex" style="margin-top: 12px;">
                        <?= csrf_field() ?><input type="hidden" name="action" value="bank">
                        <p class="s-small s-muted"><?= (int)$found['total'] ?> questions. Tick those to add.</p>
                        <?php foreach ($found['rows'] as $r): ?>
                            <label class="tp-found"><input type="checkbox" name="q[]" value="<?= (int)$r['id'] ?>" <?= (int)$r['on_paper'] ? 'disabled checked' : '' ?>>
                                <span><span class="s-small s-muted"><?= e(PrintPaper::TYPES[$r['question_type']] ?? '') ?> · <?= e(PrintPaper::LEVELS[$r['difficulty']] ?? '') ?><?= (int)$r['on_paper'] ? ' · on the paper' : '' ?></span><br><?= rich(mb_strimwidth(RichText::plain((string)$r['question']), 0, 400, '…'), true) ?></span></label>
                        <?php endforeach; ?>
                        <div class="t-field"><label for="b-sec">Section <span class="s-small s-muted">optional</span></label><input type="text" id="b-sec" name="section" class="s-input" maxlength="80"></div>
                        <div class="t-field"><label for="b-mk">Marks each <span class="s-small s-muted">optional</span></label><input type="number" id="b-mk" name="marks" class="s-input" min="0" max="1000" step="0.5"></div>
                        <button type="submit" class="s-btn">Add the ticked questions</button>
                        <?php $pages = (int)ceil($found['total'] / PrintPaper::PAGE); if ($pages > 1): ?>
                            <p class="s-small">Page <?= $pick['page'] ?> of <?= $pages ?>
                                <?php if ($pick['page'] > 1): ?> · <a href="<?= e(url('tutor/paper.php?' . http_build_query(['id' => $id] + array_filter(['page' => $pick['page'] - 1] + $pick)))) ?>#pick">Earlier</a><?php endif; ?>
                                <?php if ($pick['page'] < $pages): ?> · <a href="<?= e(url('tutor/paper.php?' . http_build_query(['id' => $id] + array_filter(['page' => $pick['page'] + 1] + $pick)))) ?>#pick">More</a><?php endif; ?></p>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>
<?php endif; ?>
</div>

<aside class="s-split-side" aria-label="Add questions and the paper's details">
<?php if ($access['edit']): ?>
    <section class="s-card">
        <div class="s-label">Add questions at random from a chapter</div>
        <?php if (!$chapters): ?>
            <p class="s-muted">No chapter is open to teachers yet.</p>
        <?php else: ?>
            <form method="post" action="<?= e(url($self)) ?>" style="margin-top: 8px;">
                <?= csrf_field() ?><input type="hidden" name="action" value="random">
                <div class="t-field"><label for="r-ch">Chapter</label><?php $chapterSelect('chapter_id', $pick['chapter'], 'r-ch'); ?></div>
                <div class="t-grid2">
                <div class="t-field"><label for="r-type">Kind</label><select id="r-type" name="type" class="s-select"><option value="">Any</option><?php foreach (['single', 'multiple', 'numerical'] as $t): ?><option value="<?= $t ?>"><?= e(PrintPaper::TYPES[$t]) ?></option><?php endforeach; ?></select></div>
                <div class="t-field"><label for="r-level">Level</label><select id="r-level" name="level" class="s-select"><option value="">Any</option><?php foreach (PrintPaper::LEVELS as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
                <div class="t-field"><label for="r-count">How many</label><input type="number" id="r-count" name="count" class="s-input" min="1" max="<?= PrintPaper::MAX_PICK ?>" value="10" required></div>
                <div class="t-field"><label for="r-sec">Section <span class="s-small s-muted">optional</span></label><input type="text" id="r-sec" name="section" class="s-input" maxlength="80" placeholder="Section A"></div>
                <div class="t-field"><label for="r-mk">Marks each <span class="s-small s-muted">optional</span></label><input type="number" id="r-mk" name="marks" class="s-input" min="0" max="1000" step="0.5"></div>
                </div>
                <button type="submit" class="s-btn">Add at random</button>
            </form>
        <?php endif; ?>
    </section>
<?php else: ?>
    <section class="s-card"><p class="s-muted" style="margin: 0;"><?= e($access['why']) ?><?= $printWhy === null ? ' You can still print the papers you made.' : '' ?></p></section>
<?php endif; ?>

<section class="s-card">
    <div class="s-label">The paper's details</div>
    <form method="post" action="<?= e(url($self)) ?>" style="margin-top: 8px;">
        <?= csrf_field() ?><input type="hidden" name="action" value="details">
        <div class="t-field"><label for="d-title">Title</label><input type="text" id="d-title" name="title" class="s-input" maxlength="160" required value="<?= e((string)$paper['title']) ?>"></div>
        <div class="t-field"><label for="d-kind">Kind</label><select id="d-kind" name="kind" class="s-select"><?php foreach (PrintPaper::KINDS as $k => $l): ?><option value="<?= e($k) ?>" <?= $paper['kind'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="t-field"><label for="d-head">Name at the top</label><input type="text" id="d-head" name="header_name" class="s-input" maxlength="160" value="<?= e((string)$paper['header_name']) ?>"></div>
        <div class="t-field"><label for="d-min">Time in minutes</label><input type="number" id="d-min" name="duration_min" class="s-input" min="1" max="600" value="<?= e((string)$paper['duration_min']) ?>"></div>
        <div class="t-field"><label for="d-ins">Instructions</label><textarea id="d-ins" name="instructions" class="s-input" rows="3" maxlength="4000"><?= e((string)$paper['instructions']) ?></textarea></div>
        <label style="display: flex; gap: 8px; align-items: center; margin-bottom: 12px;"><input type="checkbox" name="show_marks" value="1" <?= (int)$paper['show_marks'] ? 'checked' : '' ?>> <span>Print the marks beside each question</span></label>
        <button type="submit" class="s-btn quiet">Save changes</button>
    </form>
    <form method="post" action="<?= e(url($self)) ?>" style="margin-top: 10px;" onsubmit="return confirm('Delete this paper?');">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete">
        <button type="submit" class="s-btn danger sm">Delete the paper</button>
    </form>
</section>
</aside>
</div>

<style>
    .tp-items { margin: 8px 0 12px; padding-left: 0; list-style: none; display: grid; gap: 12px; }
    .tp-items > li { border-bottom: 1px solid var(--s-line); padding-bottom: 10px; }
    .tp-head { display: flex; gap: 8px; align-items: baseline; flex-wrap: wrap; }
    .tp-tools { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; margin-top: 6px; }
    .tp-tools .s-input { width: 150px; }
    .tp-tools .tp-mk { width: 90px; }
    @media (max-width: 599px) { .tp-tools .s-input { width: auto; flex: 1 1 110px; } .tp-tools .tp-mk { flex: 0 1 76px; } }
    .tp-fig { background: var(--s-figure-bg); display: inline-block; padding: 6px; border-radius: 8px; margin: 4px 0; }
    .tp-fig img { max-width: 100%; max-height: 200px; }
    .tp-found { display: flex; gap: 10px; align-items: flex-start; padding: 8px; border: 1px solid var(--s-line); border-radius: 10px; margin-bottom: 6px; }
</style>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
    document.querySelectorAll('.tex').forEach(function (el) {
        if (window.renderMathInElement) renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}, {left: '\\[', right: '\\]', display: true}], throwOnError: false });
    });
</script>
<?php tutor_close(); ?>
