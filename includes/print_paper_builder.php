<?php
require_once __DIR__ . '/popup.php';
require_once __DIR__ . '/chapter_options.php';
/**
 * Building one paper to print (lib/PrintPaper.php, migration 059), shared
 * by qbank/print_paper.php and teacher/print_paper.php. The page has
 * signed the person in and set:
 *   $listPage, $builderPage, $printPage (see includes/print_papers_page.php)
 *   $area, $navKey for the header.
 * Staff only: the answers are shown here.
 */
$me = Auth::user();
$id = (int)($_GET['id'] ?? 0);
$paper = PrintPaper::forStaff($me, $id);
if (!$paper) {
    flash('That paper is not one you can open.', 'error');
    redirect($listPage);
}
$mine = PrintPaper::mayChange($me, $paper);
$isTeacher = Auth::role() === ROLE_TEACHER;
$self = $builderPage . '?id=' . $id;
$errors = [];

$pick = [
    'chapter' => (int)($_GET['chapter'] ?? 0), 'type' => (string)($_GET['type'] ?? ''), 'level' => (string)($_GET['level'] ?? ''),
    'text' => (string)($_GET['text'] ?? ''), 'page' => max(1, (int)($_GET['page'] ?? 1)),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $mine) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $section = (string)($_POST['section'] ?? '');
    $marks = (string)($_POST['marks'] ?? '');
    try {
        if ($action === 'items') {
            $op = (string)($_POST['op'] ?? '');
            if (preg_match('/^(up|down|remove)-(\d+)$/', $op, $m)) {
                $m[1] === 'remove' ? PrintPaper::remove($me, $id, (int)$m[2]) : PrintPaper::move($me, $id, (int)$m[2], $m[1] === 'up' ? -1 : 1);
                redirect($self . '#paper');
            }
            $rows = [];
            foreach ((array)($_POST['sec'] ?? []) as $itemId => $sec) {
                $rows[(int)$itemId] = ['section' => (string)$sec, 'marks' => (string)($_POST['mk'][$itemId] ?? '')];
            }
            PrintPaper::saveItems($me, $id, $rows);
            flash('Sections and marks saved.');
            redirect($self . '#paper');
        }
        if ($action === 'random') {
            $n = PrintPaper::addRandom($me, $id, (int)($_POST['chapter_id'] ?? 0), (string)($_POST['type'] ?? ''), (string)($_POST['level'] ?? ''), (int)($_POST['count'] ?? 0), $section, $marks);
            flash($n > 0 ? $n . ' question' . ($n === 1 ? '' : 's') . ' added.' : 'No more questions of that kind in the chapter.', $n > 0 ? 'success' : 'error');
            redirect($self . '#paper');
        }
        if ($action === 'bank') {
            $n = PrintPaper::addBank($me, $id, (array)($_POST['q'] ?? []), $section, $marks);
            flash($n . ' question' . ($n === 1 ? '' : 's') . ' added.');
            redirect($self . '&' . http_build_query(array_filter($pick)) . '&open=pick');
        }
        if ($action === 'passage') {
            $n = PrintPaper::addPassage($me, $id, (int)($_POST['passage_id'] ?? 0), $section, $marks);
            flash('A passage and its ' . $n . ' question' . ($n === 1 ? '' : 's') . ' added.');
            redirect($self . '#paper');
        }
        if ($action === 'pool') {
            $n = PrintPaper::addPool($me, $id, (array)($_POST['pq'] ?? []), $section, $marks);
            flash($n . ' question' . ($n === 1 ? '' : 's') . ' added from your pool.');
            redirect($self . '#paper');
        }
        if ($action === 'details') {
            PrintPaper::update($me, $id, $_POST);
            flash('Paper changed.');
            redirect($self);
        }
        if ($action === 'delete') {
            PrintPaper::delete($me, $id);
            flash('Paper deleted.');
            redirect($listPage);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$items = PrintPaper::items($paper);
$total = array_sum(array_map(static fn($it) => (float)($it['marks'] ?? 0), $items));
$chapters = $mine ? PrintPaper::chapters($me) : [];
$found = $mine && $pick['chapter'] > 0 ? PrintPaper::search($me, $paper, $pick['chapter'], $pick['type'], $pick['level'], $pick['text'], $pick['page']) : null;
$pool = $mine && $isTeacher ? PrintPaper::pool((int)$me['id']) : [];
$sections = array_values(array_unique(array_filter(array_column($items, 'section'))));

/** A chapter <select>. */
$chapterSelect = static function (string $name, int $chosen, string $idAttr) use ($chapters): void { ?>
    <select id="<?= e($idAttr) ?>" name="<?= e($name) ?>" class="form-control" required>
        <option value="">Choose a chapter</option>
        <?php $cat = null; foreach ($chapters as $c):
            if (chapter_group($c) !== $cat): ?><?= $cat !== null ? '</optgroup>' : '' ?><optgroup label="<?= e(chapter_group($c)) ?>"><?php $cat = chapter_group($c); endif; ?>
            <option value="<?= (int)$c['id'] ?>" <?= $chosen === (int)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?></option>
        <?php endforeach; ?><?= $cat !== null ? '</optgroup>' : '' ?>
    </select>
<?php };
/** Section and marks boxes for an "add" form. */
$addTail = static function (string $prefix, string $form = '') use ($sections): void {
    $joined = $form !== '' ? ' form="' . e($form) . '"' : ''; ?>
    <div class="form-group">
        <label class="form-label" for="<?= e($prefix) ?>-sec">Section <span class="cell-sub">optional</span></label>
        <input type="text" id="<?= e($prefix) ?>-sec" name="section" class="form-control" maxlength="80" list="pp-sections" placeholder="Section A"<?= $joined ?>>
    </div>
    <div class="form-group">
        <label class="form-label" for="<?= e($prefix) ?>-mk">Marks each <span class="cell-sub">optional</span></label>
        <input type="number" id="<?= e($prefix) ?>-mk" name="marks" class="form-control" min="0" max="1000" step="0.5"<?= $joined ?>>
    </div>
<?php };

// Each way to add, and the paper's details, is a window (1.95.0). A refused form opens its own window
// again with the reason; a refusal of anything else is shown above the paper.
$errWin = $errors ? ([
    'random' => 'random', 'bank' => 'pick', 'passage' => 'passages', 'pool' => 'pool', 'details' => 'details',
][(string)($_POST['action'] ?? '')] ?? '') : '';
/** The refusal, inside window $win when it is the one that came back. */
$winErrors = static function (string $win) use ($errors, $errWin): void {
    if ($errWin !== $win) {
        return;
    }
    foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach;
};

$pageTitle = (string)$paper['title'];
require __DIR__ . '/header.php';
?>
<?= pp_assets() ?>
<p><a href="<?= e(url($listPage)) ?>">← Papers to print</a></p>
<?php if ($errWin === ''): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>
<datalist id="pp-sections"><?php foreach ($sections as $s): ?><option value="<?= e($s) ?>"><?php endforeach; ?></datalist>

<div class="panel">
    <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;">
        <span><?= e((string)$paper['title']) ?></span>
        <span class="cell-sub"><?= e(PrintPaper::KINDS[$paper['kind']] ?? '') ?> · <?= count($items) ?> question<?= count($items) === 1 ? '' : 's' ?><?= $total > 0 ? ' · ' . e(PrintPaper::num($total)) . ' marks' : '' ?><?= $mine ? '' : ' · made by ' . e((string)($paper['owner_name'] ?? 'staff')) ?></span>
    </div>
    <div class="panel-body" style="display: flex; gap: 8px; flex-wrap: wrap;">
        <?php if ($items): ?>
            <a class="btn btn-primary" href="<?= e(url($printPage . '?id=' . $id)) ?>" target="_blank" rel="noopener">Print the paper</a>
            <a class="btn" href="<?= e(url($printPage . '?id=' . $id . '&set=B')) ?>" target="_blank" rel="noopener">Print Set B</a>
            <a class="btn" href="<?= e(url($printPage . '?id=' . $id . '&key=1')) ?>" target="_blank" rel="noopener">Answer key and solutions</a>
            <a class="btn" href="<?= e(url($printPage . '?id=' . $id . '&key=1&set=B')) ?>" target="_blank" rel="noopener">Set B key</a>
            <span class="cell-sub" style="align-self: center;">Opens a page to print or save as PDF.</span>
        <?php else: ?>
            <span class="cell-sub"><?= $mine ? 'Add questions with the buttons under Questions on the paper, then print.' : 'No questions on it yet.' ?></span>
        <?php endif; ?>
    </div>
</div>

<div class="panel" id="paper">
    <div class="panel-head panel-head-split"><span>Questions on the paper</span>
        <?php if ($mine): ?>
            <span class="pp-adds">
                <?php if ($chapters): ?>
                    <?= pp_button('random', '+ At random', 'btn btn-sm btn-primary') ?>
                    <?= pp_button('pick', '+ From the bank', 'btn btn-sm') ?>
                    <?= pp_button('passages', '+ A passage', 'btn btn-sm') ?>
                <?php endif; ?>
                <?php if ($isTeacher): ?><?= pp_button('pool', '+ From your questions', 'btn btn-sm') ?><?php endif; ?>
                <?= pp_button('details', 'Paper details', 'btn btn-sm') ?>
            </span>
        <?php endif; ?>
    </div>
    <?php if (!$items): ?>
        <div class="panel-body"><span class="cell-sub"><?= $mine ? ($chapters || $isTeacher ? 'None yet. Press a button above to add questions.' : 'None yet. There is no chapter to take questions from' . ($isTeacher ? ' in the subjects you teach' : '') . '.') : 'None yet.' ?></span></div>
    <?php else: ?>
        <form method="post" action="<?= e(basename($builderPage)) ?>?id=<?= $id ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="items">
            <ol class="pp-items pp-math">
                <?php foreach ($items as $i => $it):
                    $q = $it['q']; ?>
                    <li class="pp-item">
                        <div class="pp-item-head">
                            <b>Q<?= $i + 1 ?></b>
                            <?php if ($q): ?>
                                <span class="pill"><?= e(PrintPaper::TYPES[$q['question_type']] ?? $q['question_type']) ?></span>
                                <span class="pill <?= $it['from'] === 'pool' ? 'pill-type' : '' ?>"><?= $it['from'] === 'pool' ? 'Your pool' : 'Bank' ?></span>
                                <span class="cell-sub"><?= e((string)($q['chapter_name'] ?? '')) ?><?= isset(PrintPaper::LEVELS[$q['difficulty'] ?? '']) ? ' · ' . e(PrintPaper::LEVELS[$q['difficulty']]) : '' ?></span>
                            <?php else: ?>
                                <span class="cell-sub">This question no longer exists and is left out of the print.</span>
                            <?php endif; ?>
                            <?php if ($mine): ?>
                                <span class="pp-item-tools">
                                    <input type="text" name="sec[<?= (int)$it['id'] ?>]" class="form-control" maxlength="80" list="pp-sections" placeholder="Section" value="<?= e((string)$it['section']) ?>" aria-label="Section of Q<?= $i + 1 ?>">
                                    <input type="number" name="mk[<?= (int)$it['id'] ?>]" class="form-control pp-mk" min="0" max="1000" step="0.5" placeholder="Marks" value="<?= $it['marks'] !== null ? e(PrintPaper::num((float)$it['marks'])) : '' ?>" aria-label="Marks of Q<?= $i + 1 ?>">
                                    <button type="submit" name="op" value="up-<?= (int)$it['id'] ?>" class="btn btn-sm" <?= $i === 0 ? 'disabled' : '' ?> aria-label="Move Q<?= $i + 1 ?> up">↑</button>
                                    <button type="submit" name="op" value="down-<?= (int)$it['id'] ?>" class="btn btn-sm" <?= $i === count($items) - 1 ? 'disabled' : '' ?> aria-label="Move Q<?= $i + 1 ?> down">↓</button>
                                    <button type="submit" name="op" value="remove-<?= (int)$it['id'] ?>" class="btn btn-sm btn-danger">Remove</button>
                                </span>
                            <?php else: ?>
                                <span class="cell-sub" style="margin-left: auto;"><?= e(implode(' · ', array_filter([(string)$it['section'], $it['marks'] !== null ? PrintPaper::num((float)$it['marks']) . ' marks' : '']))) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($q): ?>
                            <div class="pp-item-text"><?= rich((string)$q['question'], true) ?></div>
                            <?php if (!empty($q['image'])): ?><div class="pp-fig"><img src="<?= e(image_url((string)$q['image'])) ?>" alt="Figure"></div><?php endif; ?>
                            <?php if (in_array($q['question_type'], ['single', 'multiple'], true)):
                                $right = parse_options((string)$q['correct_options']); ?>
                                <ul class="pp-opts">
                                    <?php for ($o = 1; $o <= 6; $o++):
                                        $text = (string)($q['option' . $o] ?? '');
                                        $pic = (string)($q['option' . $o . '_image'] ?? '');
                                        if ($text === '' && $pic === '' && !((int)$q['options_in_figure'] && $o <= 4)) continue; ?>
                                        <li class="<?= in_array($o, $right, true) ? 'is-right' : '' ?>">(<?= e(option_letter($o)) ?>) <?= $text !== '' ? rich($text, true) : '<span class="cell-sub">in the figure</span>' ?>
                                            <?php if ($pic !== ''): ?><img src="<?= e(image_url($pic)) ?>" alt="Option <?= e(option_letter($o)) ?>"><?php endif; ?></li>
                                    <?php endfor; ?>
                                </ul>
                            <?php else: ?>
                                <p class="cell-sub" style="margin: 4px 0 0;">Answer: <?= e(PrintPaper::answer($q, [])) ?></p>
                            <?php endif; ?>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
            <?php if ($mine): ?>
                <div class="panel-body" style="padding-top: 0;">
                    <button type="submit" class="btn btn-primary">Save sections and marks</button>
                    <span class="cell-sub">Questions with the same section print under one heading, in the order shown.</span>
                </div>
            <?php endif; ?>
        </form>
    <?php endif; ?>
</div>

<?php if ($mine): ?>
    <?php if ($chapters): ?>
        <?= pp_open('random', 'Add questions at random from a chapter', 'Only questions not on the paper yet; a passage\'s questions are never taken one by one.', $errWin === 'random', 'wide') ?>
                <form method="post" action="<?= e(basename($builderPage)) ?>?id=<?= $id ?>">
                    <?= csrf_field() ?><input type="hidden" name="action" value="random">
                  <div class="pp-body">
                    <?php $winErrors('random'); ?>
                    <div class="pp-grid">
                        <div class="form-group grow-2"><label class="form-label" for="r-ch">Chapter</label><?php $chapterSelect('chapter_id', $pick['chapter'], 'r-ch'); ?></div>
                        <div class="form-group">
                            <label class="form-label" for="r-type">Kind</label>
                            <select id="r-type" name="type" class="form-control"><option value="">Any</option><?php foreach (['single', 'multiple', 'numerical'] as $t): ?><option value="<?= $t ?>"><?= e(PrintPaper::TYPES[$t]) ?></option><?php endforeach; ?></select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="r-level">Level</label>
                            <select id="r-level" name="level" class="form-control"><option value="">Any</option><?php foreach (PrintPaper::LEVELS as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="r-count">How many</label>
                            <input type="number" id="r-count" name="count" class="form-control" min="1" max="<?= PrintPaper::MAX_PICK ?>" value="10" required>
                        </div>
                    </div>
                    <div class="pp-grid"><?php $addTail('r'); ?></div>
                  </div>
                  <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Add at random</button></div>
                </form>
        <?= pp_close() ?>
    <?php endif; ?>

    <?php if ($chapters): ?>
        <?= pp_open('pick', 'Choose questions from the bank', 'Find a chapter\'s questions, tick those you want and add them.', $errWin === 'pick', 'xwide') ?>
            <div class="pp-body">
                <?php $winErrors('pick'); ?>
                <form method="get" action="<?= e(basename($builderPage)) ?>" class="pp-search">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <input type="hidden" name="open" value="pick">
                    <div class="field-row pp-search-bank">
                        <div class="form-group grow-2"><label class="form-label" for="p-ch">Chapter</label><?php $chapterSelect('chapter', $pick['chapter'], 'p-ch'); ?></div>
                        <div class="form-group">
                            <label class="form-label" for="p-type">Kind</label>
                            <select id="p-type" name="type" class="form-control"><option value="">Any</option><?php foreach (['single', 'multiple', 'numerical'] as $t): ?><option value="<?= $t ?>" <?= $pick['type'] === $t ? 'selected' : '' ?>><?= e(PrintPaper::TYPES[$t]) ?></option><?php endforeach; ?></select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="p-level">Level</label>
                            <select id="p-level" name="level" class="form-control"><option value="">Any</option><?php foreach (PrintPaper::LEVELS as $k => $l): ?><option value="<?= $k ?>" <?= $pick['level'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
                        </div>
                        <div class="form-group grow-2">
                            <label class="form-label" for="p-text">Words in the question <span class="cell-sub">optional</span></label>
                            <input type="search" id="p-text" name="text" class="form-control" maxlength="100" value="<?= e($pick['text']) ?>">
                        </div>
                        <div class="form-group col-auto"><button type="submit" class="btn">Show questions</button></div>
                    </div>
                </form>
                <?php if ($found === null): ?>
                    <p class="cell-sub" style="margin: 0;">Choose a chapter and press Show questions.</p>
                <?php else: ?>
                    <?php if (!$found['rows']): ?>
                        <p class="cell-sub">No questions match.</p>
                    <?php else: ?>
                        <form method="post" action="<?= e(basename($builderPage)) ?>?id=<?= $id ?>&amp;<?= e(http_build_query(array_filter($pick))) ?>" id="pk-form">
                            <?= csrf_field() ?><input type="hidden" name="action" value="bank">
                            <p class="cell-sub"><?= (int)$found['total'] ?> question<?= (int)$found['total'] === 1 ? '' : 's' ?>. Tick those to add.</p>
                            <ul class="pp-found pp-math">
                                <?php foreach ($found['rows'] as $r): ?>
                                    <li>
                                        <label class="pp-found-row">
                                            <input type="checkbox" name="q[]" value="<?= (int)$r['id'] ?>" <?= (int)$r['on_paper'] ? 'disabled checked' : '' ?>>
                                            <span>
                                                <span class="cell-sub"><?= e(PrintPaper::TYPES[$r['question_type']] ?? '') ?> · <?= e(PrintPaper::LEVELS[$r['difficulty']] ?? '') ?><?= (int)$r['on_paper'] ? ' · on the paper' : '' ?></span>
                                                <span class="pp-found-text"><?= rich(mb_strimwidth(RichText::plain((string)$r['question']), 0, 400, '…'), true) ?></span>
                                            </span>
                                        </label>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php $pages = (int)ceil($found['total'] / PrintPaper::PAGE);
                            if ($pages > 1): ?>
                                <span class="cell-sub">Page <?= $pick['page'] ?> of <?= $pages ?>
                                    <?php if ($pick['page'] > 1): ?> · <a href="<?= e(url($builderPage . '?' . http_build_query(['id' => $id] + array_filter(['page' => $pick['page'] - 1] + $pick) + ['open' => 'pick']))) ?>#pp-pick">Earlier</a><?php endif; ?>
                                    <?php if ($pick['page'] < $pages): ?> · <a href="<?= e(url($builderPage . '?' . http_build_query(['id' => $id] + array_filter(['page' => $pick['page'] + 1] + $pick) + ['open' => 'pick']))) ?>#pp-pick">More</a><?php endif; ?>
                                </span>
                            <?php endif; ?>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="pp-foot pp-foot-add">
                <?php if ($found && $found['rows']): ?>
                    <?php $addTail('b', 'pk-form'); ?>
                    <button type="submit" form="pk-form" class="btn btn-primary">Add the ticked questions</button>
                    <span class="grow"></span>
                <?php endif; ?>
                <?= pp_cancel('Done') ?>
            </div>
        <?= pp_close() ?>
    <?php endif; ?>

    <?php // A passage goes on whole, printed once above its questions (1.55.0).
    if ($chapters):
        $passageList = $pick['chapter'] > 0 ? PrintPaper::passages($me, $pick['chapter']) : []; ?>
        <?= pp_open('passages', 'Add a passage with its questions', 'The passage prints once, above all its questions.', $errWin === 'passages', 'wide') ?>
            <div class="pp-body">
                <?php $winErrors('passages'); ?>
                <form method="get" action="<?= e(basename($builderPage)) ?>" class="pp-search">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <input type="hidden" name="open" value="passages">
                    <div class="field-row">
                        <div class="form-group grow-2"><label class="form-label" for="ps-ch">Chapter</label><?php $chapterSelect('chapter', $pick['chapter'], 'ps-ch'); ?></div>
                        <div class="form-group col-auto" style="align-self: end;"><button type="submit" class="btn">Show passages</button></div>
                    </div>
                </form>
                <?php if ($pick['chapter'] <= 0): ?>
                    <p class="cell-sub" style="margin: 0;">Choose a chapter and press Show passages.</p>
                <?php elseif (!$passageList): ?>
                    <p class="cell-sub" style="margin: 0;">This chapter has no passage whose questions may go on a paper.</p>
                <?php else: ?>
                    <form method="post" action="<?= e(basename($builderPage)) ?>?id=<?= $id ?>" id="ps-form">
                        <?= csrf_field() ?><input type="hidden" name="action" value="passage">
                        <?php foreach ($passageList as $i => $ps): ?>
                            <label class="check-inline" style="display: flex; gap: 8px; align-items: flex-start; margin-bottom: 8px;">
                                <input type="radio" name="passage_id" value="<?= (int)$ps['id'] ?>"<?= $i === 0 ? ' checked' : '' ?>>
                                <span><?= $ps['title'] ? '<b>' . e((string)$ps['title']) . '</b> · ' : '' ?><?= e(mb_strimwidth(preg_replace('/\s+/u', ' ', RichText::plain((string)$ps['content'])) ?? '', 0, 160, '…')) ?>
                                    <span class="cell-sub">(<?= (int)$ps['n'] ?> question<?= (int)$ps['n'] === 1 ? '' : 's' ?>)</span></span>
                            </label>
                        <?php endforeach; ?>
                    </form>
                <?php endif; ?>
            </div>
            <div class="pp-foot pp-foot-add">
                <?php if ($passageList): ?><?php $addTail('ps', 'ps-form'); ?><span class="grow"></span><?php endif; ?>
                <?= pp_cancel() ?><?php if ($passageList): ?><button type="submit" form="ps-form" class="btn btn-primary">Add the passage</button><?php endif; ?>
            </div>
        <?= pp_close() ?>
    <?php endif; ?>

    <?php if ($isTeacher): ?>
        <?= pp_open('pool', 'Add from your own questions', 'Questions you wrote under My questions. Tick those to add.', $errWin === 'pool', 'xwide') ?>
            <div class="pp-body">
                <?php $winErrors('pool'); ?>
                <?php if (!$pool): ?>
                    <p class="cell-sub" style="margin: 0;">Your pool is empty. Write questions under My questions.</p>
                <?php else: ?>
                    <form method="post" action="<?= e(basename($builderPage)) ?>?id=<?= $id ?>" id="pq-form">
                        <?= csrf_field() ?><input type="hidden" name="action" value="pool">
                        <ul class="pp-found pp-math">
                            <?php foreach ($pool as $r): ?>
                                <li><label class="pp-found-row"><input type="checkbox" name="pq[]" value="<?= (int)$r['id'] ?>">
                                    <span><span class="cell-sub"><?= e(PrintPaper::TYPES[$r['question_type']] ?? '') ?> · <?= e((string)($r['chapter_name'] ?? '')) ?></span>
                                        <span class="pp-found-text"><?= rich(mb_strimwidth(RichText::plain((string)$r['question']), 0, 400, '…'), true) ?></span></span></label></li>
                            <?php endforeach; ?>
                        </ul>
                    </form>
                <?php endif; ?>
            </div>
            <div class="pp-foot pp-foot-add">
                <?php if ($pool): ?><?php $addTail('p', 'pq-form'); ?><span class="grow"></span><?php endif; ?>
                <?= pp_cancel() ?><?php if ($pool): ?><button type="submit" form="pq-form" class="btn btn-primary">Add the ticked questions</button><?php endif; ?>
            </div>
        <?= pp_close() ?>
    <?php endif; ?>

    <?= pp_open('details', 'The paper\'s details', 'Its kind, title, time, the name at the top and the instructions.', $errWin === 'details', 'wide') ?>
            <form method="post" action="<?= e(basename($builderPage)) ?>?id=<?= $id ?>" id="d-form">
                <?= csrf_field() ?><input type="hidden" name="action" value="details">
              <div class="pp-body">
                <?php $winErrors('details'); ?>
                <div class="field-row">
                    <div class="form-group">
                        <label class="form-label" for="d-kind">Kind</label>
                        <select id="d-kind" name="kind" class="form-control"><?php foreach (PrintPaper::KINDS as $k => $l): ?><option value="<?= e($k) ?>" <?= $paper['kind'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
                    </div>
                    <div class="form-group grow-2">
                        <label class="form-label" for="d-title">Title</label>
                        <input type="text" id="d-title" name="title" class="form-control" maxlength="160" required value="<?= e((string)$paper['title']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="d-min">Time <span class="cell-sub">minutes</span></label>
                        <input type="number" id="d-min" name="duration_min" class="form-control" min="1" max="600" value="<?= e((string)$paper['duration_min']) ?>">
                    </div>
                </div>
                <div class="field-row">
                    <div class="form-group grow-2">
                        <label class="form-label" for="d-head">Name at the top</label>
                        <input type="text" id="d-head" name="header_name" class="form-control" maxlength="160" value="<?= e((string)$paper['header_name']) ?>">
                    </div>
                    <div class="form-group" style="align-self: end;">
                        <label class="check-inline"><input type="checkbox" name="show_marks" value="1" <?= (int)$paper['show_marks'] ? 'checked' : '' ?>> <span>Print the marks beside each question</span></label>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="d-ins">Instructions</label>
                    <textarea id="d-ins" name="instructions" class="form-control" rows="4" maxlength="4000"><?= e((string)$paper['instructions']) ?></textarea>
                </div>
              </div>
            </form>
            <div class="pp-foot">
                <form method="post" action="<?= e(basename($builderPage)) ?>?id=<?= $id ?>" data-confirm="Delete this paper? The questions stay in the bank.">
                    <?= csrf_field() ?><input type="hidden" name="action" value="delete">
                    <button type="submit" class="btn btn-danger">Delete the paper</button>
                </form>
                <span class="grow"></span>
                <?= pp_cancel() ?><button type="submit" form="d-form" class="btn btn-primary">Save changes</button>
            </div>
    <?= pp_close() ?>
<?php endif; ?>

<style>
    .pp-items { margin: 0; padding: 0 16px; list-style: none; }
    .pp-item { padding: 12px 0; border-bottom: 1px solid var(--border); }
    .pp-item:last-child { border-bottom: 0; }
    .pp-item-head { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 6px; }
    .pp-item-tools { margin-left: auto; display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
    .pp-item-tools .form-control { width: 190px; padding: 4px 8px; }
    .pp-item-tools .pp-mk { width: 80px; }
    .pp-fig { background: var(--figure-paper); display: inline-block; padding: 6px; border-radius: var(--radius); margin: 4px 0; }
    .pp-fig img, .pp-opts img { max-width: 100%; max-height: 200px; }
    .pp-opts { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 2px 12px; }
    .pp-opts li { padding: 2px 6px; border-radius: var(--radius); }
    .pp-opts li.is-right { background: var(--state-success-soft); }
    .pp-found { list-style: none; margin: 0 0 12px; padding: 0; display: grid; gap: 6px; }
    .pp-found-row { display: flex; gap: 10px; align-items: flex-start; padding: 8px; border: 1px solid var(--border); border-radius: var(--radius); cursor: pointer; }
    .pp-found-row input { margin-top: 4px; }
    .pp-found-text { display: block; }
    .pp-adds { display: flex; gap: 6px; flex-wrap: wrap; justify-content: flex-end; }
    .pp-search .field-row { margin: 0; }
    .pp-found { margin: 0; }
    /* position: KaTeX keeps a hidden copy of each formula placed absolutely, which would make the window scroll. */
    dialog.pp .pp-found { position: relative; max-height: 46vh; overflow: auto; }
    @media (min-width: 900px) {
        .pp-search-bank { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1fr) minmax(0, 2fr) auto; align-items: end; }
    }
    /* Section and marks beside the add button, in the foot, so they stay in view below a long list. */
    .pp-foot-add { align-items: flex-end; }
    .pp-foot-add .form-group { margin: 0; width: 170px; }
    .pp-foot-add .form-label { font-size: 12px; margin-bottom: 4px; }
</style>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
    document.querySelectorAll('.pp-math').forEach(function (el) {
        if (window.renderMathInElement) renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}, {left: '\\[', right: '\\]', display: true}], throwOnError: false });
    });
</script>
<?php require __DIR__ . '/footer.php'; ?>
