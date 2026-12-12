<?php
/**
 * Building one of a teacher user's papers (lib/PrintPaper.php, migration
 * 064): bank questions only from the chapters the institute opened to
 * teachers, never one a coming group test has fixed, within their access and
 * the questions a paper may hold. The answers are shown here: they are the
 * teacher's to check.
 *
 * 1.88.0: questions added by level (Easy, Medium, Hard at once), the ones
 * never on their papers first; each question swapped for another of its
 * chapter, kind and level, or an easier or harder one; a passage with its
 * questions; sections renamed, marked and moved as one; the questions
 * arranged (easy first, by chapter, shuffled) or put at a number; and the
 * next paper of the series in one press.
 *
 * 1.89.0 (migration 095): how it prints. Per section the marks lost for a
 * wrong answer and a line under its heading; for the paper the test date,
 * room to work after each question, each section on a new page, and the
 * answer key with or without the worked solutions (PrintPaper::options()).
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
    'text' => (string)($_GET['text'] ?? ''), 'new' => (string)($_GET['new'] ?? ''), 'page' => max(1, (int)($_GET['page'] ?? 1))];
$passageChapter = (int)($_GET['pc'] ?? 0);
$error = null;
// How it prints (migration 095); before the update the boxes are not shown.
$optionsOn = PrintPaper::optionsReady();

/** "Easy 4, Medium 3 of 4" and how many had been on their papers before. */
$addedNote = static function (int $added, int $reused, array $short): string {
    $msg = $added . ' question' . ($added === 1 ? '' : 's') . ' added.';
    foreach ($short as $l => [$got, $want]) {
        $msg .= ' ' . ($l === 'any' ? 'Any level' : PrintPaper::LEVELS[$l]) . ': only ' . $got . ' of ' . $want . ' left in the chapter.';
    }
    return $msg . ($reused > 0 ? ' ' . $reused . ' of them had been on your earlier papers: there were not enough new ones.' : '');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $section = (string)($_POST['section'] ?? '');
    $marks = (string)($_POST['marks'] ?? '');
    try {
        $op = (string)($_POST['op'] ?? '');
        $swapOp = $action === 'items' && preg_match('/^(swap|easier|harder)-\d+$/', $op);
        if ((in_array($action, ['random', 'bank', 'passage'], true) || $swapOp) && !$access['edit']) {
            throw new InvalidArgumentException($access['why']);
        }
        if ($action === 'items') {
            if (preg_match('/^(up|down|remove|swap|easier|harder)-(\d+)$/', $op, $m)) {
                $item = (int)$m[2];
                if ($m[1] === 'remove') {
                    PrintPaper::remove($who, $id, $item);
                } elseif (in_array($m[1], ['up', 'down'], true)) {
                    PrintPaper::move($who, $id, $item, $m[1] === 'up' ? -1 : 1);
                } else {
                    PrintPaper::swap($who, $id, $item, $m[1] === 'swap' ? '' : $m[1]);
                    flash($m[1] === 'swap' ? 'Question swapped.' : 'Swapped for ' . ($m[1] === 'easier' ? 'an easier' : 'a harder') . ' one.', 'success');
                }
                redirect($self . '#item-' . $item);
            }
            $before = array_map(static fn($it) => (int)$it['id'], PrintPaper::items($paper));
            $rows = [];
            foreach ((array)($_POST['sec'] ?? []) as $itemId => $sec) {
                $rows[(int)$itemId] = ['section' => (string)$sec, 'marks' => (string)($_POST['mk'][$itemId] ?? '')];
            }
            PrintPaper::saveItems($who, $id, $rows);
            // A number changed puts that question there; the others close up around it.
            $at = (array)($_POST['at'] ?? []);
            $place = [];
            foreach ($before as $i => $itemId) {
                $want = (int)($at[$itemId] ?? ($i + 1));
                $place[$itemId] = $want === $i + 1 ? $i + 1 : $want - 0.5;
            }
            asort($place);
            if (array_keys($place) !== $before) {
                PrintPaper::reorder($who, $id, array_keys($place));
            }
            flash('Sections, marks and places saved.');
            redirect($self . '#paper');
        }
        if ($action === 'arrange') {
            PrintPaper::arrange($who, $id, (string)($_POST['how'] ?? ''));
            flash('Questions arranged: ' . strtolower(PrintPaper::ARRANGE[(string)$_POST['how']]) . ', inside each section.');
            redirect($self . '#paper');
        }
        if ($action === 'random') {
            // The three level boxes; an older form's one count and level still works.
            $counts = isset($_POST['n_easy']) || isset($_POST['n_medium']) || isset($_POST['n_hard'])
                ? ['easy' => (int)($_POST['n_easy'] ?? 0), 'medium' => (int)($_POST['n_medium'] ?? 0), 'hard' => (int)($_POST['n_hard'] ?? 0)]
                : [isset(PrintPaper::LEVELS[$_POST['level'] ?? '']) ? (string)$_POST['level'] : 'any' => (int)($_POST['count'] ?? 0)];
            $got = PrintPaper::addMix($who, $id, (int)($_POST['chapter_id'] ?? 0), (string)($_POST['type'] ?? ''), $counts,
                $section, $marks, !isset($_POST['n_easy']) || !empty($_POST['fresh']));
            flash($got['added'] > 0 ? $addedNote($got['added'], $got['reused'], $got['short']) : 'No more questions of that kind and level in the chapter.', $got['added'] > 0 && !$got['short'] ? 'success' : 'error');
            redirect($self . '#paper');
        }
        if ($action === 'bank') {
            $n = PrintPaper::addBank($who, $id, (array)($_POST['q'] ?? []), $section, $marks);
            flash($n . ' question' . ($n === 1 ? '' : 's') . ' added.');
            redirect($self . '&' . http_build_query(array_filter($pick)) . '#pick');
        }
        if ($action === 'passage') {
            $n = PrintPaper::addPassage($who, $id, (int)($_POST['passage_id'] ?? 0), $section, $marks);
            flash('Passage added with its ' . $n . ' question' . ($n === 1 ? '' : 's') . '.', 'success');
            redirect($self . '#paper');
        }
        if ($action === 'section') {
            $name = (string)($_POST['name'] ?? '');
            $to = (string)($_POST['to'] ?? '');
            $step = (string)($_POST['step'] ?? 'save');
            if ($step === 'up' || $step === 'down') {
                PrintPaper::moveSection($who, $id, $name, $step === 'up' ? -1 : 1);
            } else {
                if ($optionsOn) {
                    PrintPaper::setSectionOptions($who, $id, $name, (string)($_POST['neg'] ?? ''), (string)($_POST['note'] ?? ''));
                }
                if (trim((string)($_POST['all_marks'] ?? '')) !== '') {
                    PrintPaper::sectionMarks($who, $id, $name, (string)$_POST['all_marks']);
                }
                if ($to !== $name) {
                    PrintPaper::renameSection($who, $id, $name, $to);
                }
                flash('Section saved.');
            }
            redirect($self . '#sections');
        }
        if ($action === 'next') {
            $made = PrintPaper::next($who, $id);
            flash('Next paper made: ' . $made['added'] . ' of ' . $made['want'] . ' questions'
                . ($made['added'] < $made['want'] ? ' (the chapters have no more of some kinds and levels)' : '')
                . ($made['reused'] > 0 ? '; ' . $made['reused'] . ' had been on your earlier papers' : '') . '.', $made['added'] < $made['want'] ? 'error' : 'success');
            redirect('tutor/paper.php?id=' . $made['id']);
        }
        if ($action === 'details') {
            PrintPaper::update($who, $id, $_POST);
            if ($optionsOn) {
                PrintPaper::setOptions($who, $id, $_POST);
            }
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
$cov = PrintPaper::coverage($who);
$found = $pick['chapter'] > 0 ? PrintPaper::search($who, $paper, $pick['chapter'], $pick['type'], $pick['level'], $pick['text'], $pick['page'], $pick['new'] === '1') : null;
$usedOn = $found ? PrintPaper::usedOn($who, array_column($found['rows'], 'id'), $id) : [];
$levelCount = array_fill_keys(array_keys(PrintPaper::LEVELS), 0);
foreach ($items as $it) {
    if ($it['q'] !== null && isset($levelCount[$it['q']['difficulty'] ?? ''])) {
        $levelCount[$it['q']['difficulty']]++;
    }
}
$sections = PrintPaper::sectionNames($id);
$opt = $optionsOn ? PrintPaper::options((array)PrintPaper::find($id)) : PrintPaper::OPTION_DEFAULTS;
$passageChapters = array_values(array_filter($chapters, static fn($c) => ($cov[(int)$c['id']]['passages'] ?? 0) > 0));
$passages = $passageChapter > 0 ? PrintPaper::passages($who, $passageChapter) : [];

/** A chapter <select>, grouped by course (and subject once there are several), with what is new to them. */
$chapterSelect = static function (string $name, int $chosen, string $idAttr, ?array $only = null) use ($chapters, $cov): void { ?>
    <select id="<?= e($idAttr) ?>" name="<?= e($name) ?>" class="s-select" required>
        <option value="">Choose a chapter</option>
        <?php foreach (Tutor::chapterGroups($only ?? $chapters) as $group => $chs): ?>
            <optgroup label="<?= e($group) ?>">
                <?php foreach ($chs as $c): $cv = $cov[(int)$c['id']] ?? null; ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $chosen === (int)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?><?= $cv ? ' · ' . ($cv['all'] - $cv['used']) . ' new of ' . $cv['all'] : '' ?></option>
                <?php endforeach; ?>
            </optgroup>
        <?php endforeach; ?>
    </select>
<?php };
/** "Easy 40 (12 new) · Medium …" for one chapter. */
$levelLine = static function (int $chapterId) use ($cov): string {
    $cv = $cov[$chapterId] ?? null;
    if (!$cv) {
        return '';
    }
    $parts = [];
    foreach (PrintPaper::LEVELS as $k => $l) {
        $parts[] = $l . ' ' . $cv[$k][0] . ' (' . ($cv[$k][0] - $cv[$k][1]) . ' new)';
    }
    return implode(' · ', $parts);
};

tutor_open((string)$paper['title'], $tutor, 'papers');
?>
<p style="margin: 0;"><a href="<?= e(url('tutor/papers.php')) ?>">← My papers</a></p>
<h1 style="margin: 0;"><?= e((string)$paper['title']) ?></h1>
<?php if ($error): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>

<div class="s-split">
<div class="s-split-main">
<section class="s-card">
    <p style="margin: 0 0 6px;"><?= e(PrintPaper::KINDS[$paper['kind']] ?? '') ?> · <?= count($items) ?> of up to <?= (int)$access['max_questions'] ?> questions<?= $total > 0 ? ' · ' . e(PrintPaper::num($total)) . ' marks' : '' ?></p>
    <?php if ($items): ?>
        <p class="tp-levels" aria-label="Questions by level">
            <?php foreach (PrintPaper::LEVELS as $k => $l): ?><span class="tp-lv lv-<?= e($k) ?>"><?= e($l) ?> <b><?= (int)$levelCount[$k] ?></b></span><?php endforeach; ?>
        </p>
    <?php endif; ?>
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
    <?php if ($items && $access['can_start']): ?>
        <form method="post" action="<?= e(url($self)) ?>" class="tp-next">
            <?= csrf_field() ?><input type="hidden" name="action" value="next">
            <div><b>Next in the series</b><span class="s-small s-muted">"<?= e(PrintPaper::nextTitle((string)$paper['title'])) ?>": the same chapters, kinds, levels, sections and marks, with questions new to you. One of this month's papers.</span></div>
            <button type="submit" class="s-btn quiet sm"><?= tutor_icon('plus') ?> Make the next one</button>
        </form>
    <?php endif; ?>
</section>

<section class="s-card" id="paper">
    <div class="th-card-head"><div class="s-label">Questions on the paper</div>
        <?php if (count($items) > 1): ?>
            <form method="post" action="<?= e(url($self)) ?>" class="tp-arrange">
                <?= csrf_field() ?><input type="hidden" name="action" value="arrange">
                <span class="s-small s-muted">Arrange:</span>
                <?php foreach (PrintPaper::ARRANGE as $k => $l): ?><button type="submit" name="how" value="<?= e($k) ?>" class="s-btn quiet sm"><?= e($l) ?></button><?php endforeach; ?>
            </form>
        <?php endif; ?>
    </div>
    <?php if (!$items): ?>
        <p class="s-muted">None yet.</p>
    <?php else: ?>
        <form method="post" action="<?= e(url($self)) ?>" class="tex">
            <?= csrf_field() ?><input type="hidden" name="action" value="items">
            <ol class="tp-items">
                <?php foreach ($items as $i => $it):
                    $q = $it['q'];
                    $canSwap = $q && $it['from'] === 'bank' && empty($q['passage_id']) && $access['edit'];
                    $lv = (string)($q['difficulty'] ?? ''); ?>
                    <li id="item-<?= (int)$it['id'] ?>">
                        <div class="tp-head">
                            <b>Q<?= $i + 1 ?></b>
                            <?php if ($q): ?>
                                <?php if (isset(PrintPaper::LEVELS[$lv])): ?><span class="tp-lv lv-<?= e($lv) ?>"><?= e(PrintPaper::LEVELS[$lv]) ?></span><?php endif; ?>
                                <span class="s-small s-muted"><?= e(PrintPaper::TYPES[$q['question_type']] ?? '') . ' · ' . e((string)($q['chapter_name'] ?? '')) ?><?= !empty($q['passage_id']) ? ' · passage' : '' ?></span>
                            <?php else: ?>
                                <span class="s-small s-muted">No longer in the bank; left out of the print.</span>
                            <?php endif; ?>
                        </div>
                        <?php if ($q): ?><div><?= rich((string)$q['question'], true) ?></div>
                            <?php if (!empty($q['image'])): ?><div class="tp-fig"><img src="<?= e(image_url((string)$q['image'])) ?>" alt="Figure"></div><?php endif; ?>
                            <?php // The choices as the paper prints them, so the answer letter means something here. ?>
                            <?php if (!(int)$q['options_in_figure'] && in_array($q['question_type'], ['single', 'multiple'], true)): ?>
                                <ol class="tp-opts" type="a">
                                    <?php foreach (range(1, 6) as $o):
                                        $oText = (string)($q['option' . $o] ?? ''); $oImg = (string)($q['option' . $o . '_image'] ?? '');
                                        if ($oText === '' && $oImg === '') continue; ?>
                                        <li><span class="tp-ol">(<?= chr(96 + $o) ?>)</span> <?= $oText !== '' ? rich($oText, true) : '' ?><?php if ($oImg !== ''): ?><span class="tp-fig"><img src="<?= e(image_url($oImg)) ?>" alt="Option <?= chr(96 + $o) ?>"></span><?php endif; ?></li>
                                    <?php endforeach; ?>
                                </ol>
                            <?php endif; ?>
                            <p class="s-small" style="margin: 4px 0;">Answer: <?= e(PrintPaper::answer($q, array_values(array_filter(range(1, 6), static fn($o) => (string)($q['option' . $o] ?? '') !== '' || !empty($q['option' . $o . '_image']) || ((int)$q['options_in_figure'] && $o <= 4))))) ?></p>
                        <?php endif; ?>
                        <div class="tp-tools">
                            <label class="tp-at" title="Its number on the paper">No. <input type="number" name="at[<?= (int)$it['id'] ?>]" class="s-input" min="1" max="<?= count($items) ?>" value="<?= $i + 1 ?>" aria-label="Number of Q<?= $i + 1 ?>"></label>
                            <input type="text" name="sec[<?= (int)$it['id'] ?>]" class="s-input" maxlength="80" placeholder="Section" value="<?= e((string)$it['section']) ?>" aria-label="Section of Q<?= $i + 1 ?>">
                            <input type="number" name="mk[<?= (int)$it['id'] ?>]" class="s-input tp-mk" min="0" max="1000" step="0.5" placeholder="Marks" value="<?= $it['marks'] !== null ? e(PrintPaper::num((float)$it['marks'])) : '' ?>" aria-label="Marks of Q<?= $i + 1 ?>">
                            <button type="submit" name="op" value="up-<?= (int)$it['id'] ?>" class="s-btn quiet sm" <?= $i === 0 ? 'disabled' : '' ?> aria-label="Move up">↑</button>
                            <button type="submit" name="op" value="down-<?= (int)$it['id'] ?>" class="s-btn quiet sm" <?= $i === count($items) - 1 ? 'disabled' : '' ?> aria-label="Move down">↓</button>
                            <?php if ($canSwap): ?>
                                <span class="tp-swap" role="group" aria-label="Swap Q<?= $i + 1 ?>">
                                    <button type="submit" name="op" value="swap-<?= (int)$it['id'] ?>" class="s-btn quiet sm" title="Another question of this chapter, kind and level">Swap</button>
                                    <button type="submit" name="op" value="easier-<?= (int)$it['id'] ?>" class="s-btn quiet sm" <?= $lv === 'easy' ? 'disabled' : '' ?> title="An easier one">Easier</button>
                                    <button type="submit" name="op" value="harder-<?= (int)$it['id'] ?>" class="s-btn quiet sm" <?= $lv === 'hard' ? 'disabled' : '' ?> title="A harder one">Harder</button>
                                </span>
                            <?php endif; ?>
                            <button type="submit" name="op" value="remove-<?= (int)$it['id'] ?>" class="s-btn quiet sm">Remove</button>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ol>
            <button type="submit" class="s-btn">Save sections, marks and numbers</button>
            <p class="s-small s-muted" style="margin: 8px 0 0;">Change a question's number to move it there. Questions of one section always print together.</p>
        </form>
    <?php endif; ?>
</section>

<?php if ($access['edit'] && $chapters): ?>
        <section class="s-card" id="pick">
            <div class="s-label">Choose questions yourself</div>
            <form method="get" action="<?= e(url('tutor/paper.php')) ?>" style="margin-top: 8px;">
                <input type="hidden" name="id" value="<?= $id ?>">
                <div class="t-field"><label for="p-ch">Chapter</label><?php $chapterSelect('chapter', $pick['chapter'], 'p-ch'); ?></div>
                <div class="t-grid2">
                    <div class="t-field"><label for="p-type">Kind</label><select id="p-type" name="type" class="s-select"><option value="">Any</option><?php foreach (['single', 'multiple', 'numerical'] as $t): ?><option value="<?= $t ?>" <?= $pick['type'] === $t ? 'selected' : '' ?>><?= e(PrintPaper::TYPES[$t]) ?></option><?php endforeach; ?></select></div>
                    <div class="t-field"><label for="p-level">Level</label><select id="p-level" name="level" class="s-select"><option value="">Any</option><?php foreach (PrintPaper::LEVELS as $k => $l): ?><option value="<?= $k ?>" <?= $pick['level'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
                </div>
                <div class="t-field"><label for="p-text">Words in the question <span class="s-small s-muted">optional</span></label><input type="search" id="p-text" name="text" class="s-input" maxlength="100" value="<?= e($pick['text']) ?>"></div>
                <label class="tp-check"><input type="checkbox" name="new" value="1" <?= $pick['new'] === '1' ? 'checked' : '' ?>> <span>Only questions not on my other papers</span></label>
                <button type="submit" class="s-btn quiet">Show questions</button>
            </form>
            <?php if ($pick['chapter'] > 0 && $levelLine($pick['chapter']) !== ''): ?><p class="s-small s-muted" style="margin: 10px 0 0;">In this chapter: <?= e($levelLine($pick['chapter'])) ?></p><?php endif; ?>
            <?php if ($found !== null): ?>
                <?php if (!$found['rows']): ?>
                    <p class="s-muted">No questions match.</p>
                <?php else: ?>
                    <form method="post" action="<?= e(url($self . '&' . http_build_query(array_filter($pick)))) ?>" class="tex" style="margin-top: 12px;">
                        <?= csrf_field() ?><input type="hidden" name="action" value="bank">
                        <p class="s-small s-muted"><?= (int)$found['total'] ?> questions. Tick those to add.</p>
                        <?php foreach ($found['rows'] as $r): $rl = (string)$r['difficulty']; ?>
                            <label class="tp-found"><input type="checkbox" name="q[]" value="<?= (int)$r['id'] ?>" <?= (int)$r['on_paper'] ? 'disabled checked' : '' ?>>
                                <span><span class="tp-found-meta"><?php if (isset(PrintPaper::LEVELS[$rl])): ?><span class="tp-lv lv-<?= e($rl) ?>"><?= e(PrintPaper::LEVELS[$rl]) ?></span><?php endif; ?>
                                    <span class="s-small s-muted"><?= e(PrintPaper::TYPES[$r['question_type']] ?? '') ?><?= (int)$r['on_paper'] ? ' · on this paper' : '' ?></span>
                                    <?php if (isset($usedOn[(int)$r['id']])): ?><span class="tp-used">Used in <?= e($usedOn[(int)$r['id']]) ?></span><?php endif; ?></span>
                                <?= rich(mb_strimwidth(RichText::plain((string)$r['question']), 0, 400, '…'), true) ?></span></label>
                        <?php endforeach; ?>
                        <div class="t-grid2">
                            <div class="t-field"><label for="b-sec">Section <span class="s-small s-muted">optional</span></label><input type="text" id="b-sec" name="section" class="s-input" maxlength="80" list="tp-sections"></div>
                            <div class="t-field"><label for="b-mk">Marks each <span class="s-small s-muted">optional</span></label><input type="number" id="b-mk" name="marks" class="s-input" min="0" max="1000" step="0.5"></div>
                        </div>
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
    <section class="s-card" id="add">
        <div class="s-label">Add questions by level</div>
        <?php if (!$chapters): ?>
            <p class="s-muted">No chapter is open to teachers yet.</p>
        <?php else: ?>
            <form method="post" action="<?= e(url($self)) ?>" style="margin-top: 8px;">
                <?= csrf_field() ?><input type="hidden" name="action" value="random">
                <div class="t-field"><label for="r-ch">Chapter</label><?php $chapterSelect('chapter_id', $pick['chapter'], 'r-ch'); ?></div>
                <div class="t-field"><label for="r-type">Kind</label><select id="r-type" name="type" class="s-select"><option value="">Any</option><?php foreach (['single', 'multiple', 'numerical'] as $t): ?><option value="<?= $t ?>"><?= e(PrintPaper::TYPES[$t]) ?></option><?php endforeach; ?></select></div>
                <fieldset class="t-field tp-mix">
                    <legend>How many of each level <span class="s-small s-muted">up to <?= PrintPaper::MAX_PICK ?> at a time</span></legend>
                    <?php foreach (['easy' => 4, 'medium' => 4, 'hard' => 2] as $k => $n): ?>
                        <label class="lv-<?= e($k) ?>"><span><?= e(PrintPaper::LEVELS[$k]) ?></span><input type="number" name="n_<?= e($k) ?>" class="s-input" min="0" max="<?= PrintPaper::MAX_PICK ?>" value="<?= $n ?>"></label>
                    <?php endforeach; ?>
                </fieldset>
                <label class="tp-check"><input type="checkbox" name="fresh" value="1" checked> <span>Questions new to me first</span></label>
                <div class="t-grid2">
                    <div class="t-field"><label for="r-sec">Section <span class="s-small s-muted">optional</span></label><input type="text" id="r-sec" name="section" class="s-input" maxlength="80" placeholder="Section A" list="tp-sections"></div>
                    <div class="t-field"><label for="r-mk">Marks each <span class="s-small s-muted">optional</span></label><input type="number" id="r-mk" name="marks" class="s-input" min="0" max="1000" step="0.5"></div>
                </div>
                <button type="submit" class="s-btn">Add the questions</button>
            </form>
        <?php endif; ?>
    </section>

    <?php if ($passageChapters): ?>
        <section class="s-card" id="passage">
            <div class="s-label">Add a passage</div>
            <p class="th-note" style="margin: 4px 0 8px;">A passage prints once, with all its questions after it.</p>
            <form method="get" action="<?= e(url('tutor/paper.php')) ?>">
                <input type="hidden" name="id" value="<?= $id ?>">
                <div class="t-field"><label for="pa-ch">Chapter</label><?php $chapterSelect('pc', $passageChapter, 'pa-ch', $passageChapters); ?></div>
                <button type="submit" class="s-btn quiet sm">Show passages</button>
            </form>
            <?php if ($passageChapter > 0): ?>
                <?php if (!$passages): ?>
                    <p class="s-muted" style="margin: 10px 0 0;">No passage of this chapter can go on a paper.</p>
                <?php else: ?>
                    <ul class="tp-passages tex">
                        <?php foreach ($passages as $ps): ?>
                            <li>
                                <div><?= rich(mb_strimwidth(RichText::plain((string)($ps['title'] ?: $ps['content'])), 0, 160, '…'), true) ?><span class="s-small s-muted"><?= (int)$ps['n'] ?> question<?= (int)$ps['n'] === 1 ? '' : 's' ?></span></div>
                                <form method="post" action="<?= e(url($self . '&pc=' . $passageChapter)) ?>">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="passage"><input type="hidden" name="passage_id" value="<?= (int)$ps['id'] ?>">
                                    <button type="submit" class="s-btn sm">Add</button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
<?php else: ?>
    <section class="s-card"><p class="s-muted" style="margin: 0;"><?= e($access['why']) ?><?= $printWhy === null ? ' You can still print the papers you made.' : '' ?></p></section>
<?php endif; ?>

<?php if ($items): ?>
    <section class="s-card" id="sections">
        <div class="s-label">Sections</div>
        <p class="th-note" style="margin: 4px 0 8px;">Rename a section, give all its questions the same marks, or move it up or down as a whole.</p>
        <?php foreach ($sections as $si => $sn): $inSec = count(array_filter($items, static fn($it) => (string)$it['section'] === $sn)); ?>
            <form method="post" action="<?= e(url($self)) ?>" class="tp-sec">
                <?= csrf_field() ?><input type="hidden" name="action" value="section"><input type="hidden" name="name" value="<?= e($sn) ?>">
                <div class="tp-sec-head"><b><?= $sn === '' ? 'No heading' : e($sn) ?></b><span class="s-small s-muted"><?= $inSec ?> question<?= $inSec === 1 ? '' : 's' ?></span>
                    <span class="tp-sec-move">
                        <button type="submit" name="step" value="up" class="s-btn quiet sm" <?= $si === 0 ? 'disabled' : '' ?> aria-label="Move the section up">↑</button>
                        <button type="submit" name="step" value="down" class="s-btn quiet sm" <?= $si === count($sections) - 1 ? 'disabled' : '' ?> aria-label="Move the section down">↓</button>
                    </span></div>
                <?php $so = $opt['sections'][$sn] ?? ['neg' => null, 'note' => '']; ?>
                <div class="t-field"><label for="sn-<?= $si ?>">Heading</label><input type="text" id="sn-<?= $si ?>" name="to" class="s-input" maxlength="80" value="<?= e($sn) ?>" placeholder="No heading"></div>
                <div class="t-grid2">
                    <div class="t-field"><label for="sm-<?= $si ?>">Marks for each</label><input type="number" id="sm-<?= $si ?>" name="all_marks" class="s-input" min="0" max="1000" step="0.5" placeholder="Keep"></div>
                    <?php if ($optionsOn): ?>
                        <div class="t-field"><label for="sg-<?= $si ?>">Minus if wrong</label><input type="number" id="sg-<?= $si ?>" name="neg" class="s-input" min="0" max="1000" step="0.25" placeholder="None" value="<?= $so['neg'] !== null ? e(PrintPaper::num((float)$so['neg'])) : '' ?>"></div>
                    <?php endif; ?>
                </div>
                <?php if ($optionsOn): ?>
                    <div class="t-field"><label for="st-<?= $si ?>">Line under the heading <span class="s-small s-muted">optional</span></label><input type="text" id="st-<?= $si ?>" name="note" class="s-input" maxlength="<?= PrintPaper::NOTE_MAX ?>" placeholder="Each question has one right option." value="<?= e($so['note']) ?>"></div>
                <?php endif; ?>
                <button type="submit" name="step" value="save" class="s-btn quiet sm">Save the section</button>
            </form>
        <?php endforeach; ?>
        <datalist id="tp-sections"><?php foreach ($sections as $sn): if ($sn !== ''): ?><option value="<?= e($sn) ?>"><?php endif; endforeach; ?></datalist>
    </section>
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
        <?php if ($optionsOn): ?>
            <div class="tp-print">
                <div class="s-label">How it prints</div>
                <div class="t-field"><label for="d-date">Date of the test <span class="s-small s-muted">optional, printed at the top</span></label><input type="date" id="d-date" name="test_date" class="s-input" value="<?= e($opt['date']) ?>"></div>
                <fieldset class="t-field tq-seg">
                    <legend>Room to work after each question</legend>
                    <?php foreach (PrintPaper::SPACES as $k => [$l]): ?><label><input type="radio" name="space" value="<?= e($k) ?>" <?= $opt['space'] === $k ? 'checked' : '' ?>><span><?= e($l) ?></span></label><?php endforeach; ?>
                </fieldset>
                <fieldset class="t-field tq-seg">
                    <legend>The answer key</legend>
                    <?php foreach (PrintPaper::KEYS as $k => $l): ?><label><input type="radio" name="key" value="<?= e($k) ?>" <?= $opt['key'] === $k ? 'checked' : '' ?>><span><?= e($l) ?></span></label><?php endforeach; ?>
                </fieldset>
                <label class="tp-check"><input type="checkbox" name="section_page" value="1" <?= $opt['section_page'] ? 'checked' : '' ?>> <span>Start each section on a new page</span></label>
                <p class="th-note" style="margin: 0 0 12px;">Marks lost for a wrong answer and a line under each heading are set per section, under Sections.</p>
            </div>
        <?php endif; ?>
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
    .tp-items > li { border-bottom: 1px solid var(--s-line); padding-bottom: 10px; scroll-margin-top: 80px; }
    .tp-head { display: flex; gap: 8px; align-items: baseline; flex-wrap: wrap; }
    .tp-tools { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; margin-top: 6px; }
    .tp-tools .s-input { width: 150px; }
    .tp-tools .tp-mk { width: 90px; }
    @media (max-width: 599px) { .tp-tools .s-input { width: auto; flex: 1 1 110px; } .tp-tools .tp-mk { flex: 0 1 76px; } }
    .tp-fig { background: var(--s-figure-bg); display: inline-block; padding: 6px; border-radius: 8px; margin: 4px 0; }
    .tp-fig img { max-width: 100%; max-height: 200px; }
    .tp-opts { list-style: none; padding: 0; margin: 6px 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 4px 16px; font-size: .95em; }
    .tp-opts li { display: flex; gap: 6px; align-items: baseline; }
    .tp-ol { color: var(--s-muted); flex: none; }
    .tp-opts .tp-fig img { max-height: 120px; }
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
