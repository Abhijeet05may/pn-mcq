<?php
/**
 * A teacher user's papers (lib/PrintPaper.php for the paper, lib/Tutor.php
 * for who may: migration 064). Their own papers, and starting one while their
 * access is open and they have papers left this month.
 *
 * 1.88.0: the quick paper takes a level mix (ready ones, or the teacher's own
 * number of each level) and the questions new to them first; a DPP with no
 * title is numbered after their last; every card can make the next paper of
 * its series; ?chapter= ticks a chapter (from the Chapters page).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$who = Tutor::who($tutor);
$access = Tutor::paperAccess($tutor);
// The empty paper starts with the instructions and marks setting of their Paper design (1.80.0).
$design = Tutor::design($tutor['paper_design'] ?? null);
$form = ['kind' => 'dpp', 'title' => '', 'header_name' => (string)($tutor['institute_name'] ?: $tutor['name']), 'duration_min' => '', 'instructions' => $design['instructions'], 'show_marks' => $design['show_marks']];
$error = null;
// Which form the error belongs to: quick, template or start.
$errorFor = '';
$tplPick = ['pattern' => 0, 'chapters' => [], 'title' => ''];
$maxQ = min(PrintPaper::MAX_ITEMS, (int)$access['max_questions']);
$quick = ['kind' => 'dpp', 'chapters' => array_filter([(int)($_GET['chapter'] ?? 0)]), 'count' => (string)min(15, $maxQ), 'level' => 'balanced', 'title' => '',
    'fresh' => 1, 'own' => ['easy' => 6, 'medium' => 6, 'hard' => 3]];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form = array_merge($form, array_intersect_key($_POST, $form), ['show_marks' => empty($_POST['show_marks']) ? 0 : 1]);
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'quick') {
            // A whole paper from one form (1.78.0), then straight to it with Download PDF.
            $quick = ['kind' => (string)($_POST['q_kind'] ?? 'dpp'), 'chapters' => array_map('intval', (array)($_POST['chapter_ids'] ?? [])),
                'count' => (string)($_POST['q_count'] ?? ''), 'level' => (string)($_POST['q_level'] ?? 'mix'), 'title' => (string)($_POST['q_title'] ?? ''),
                'fresh' => empty($_POST['q_fresh']) ? 0 : 1, 'own' => ['easy' => (int)($_POST['q_easy'] ?? 0), 'medium' => (int)($_POST['q_medium'] ?? 0), 'hard' => (int)($_POST['q_hard'] ?? 0)]];
            $made = PrintPaper::quick($who, $quick['kind'], $quick['chapters'], (int)$quick['count'], $quick['level'], $quick['title'], (bool)$quick['fresh'], $quick['own']);
            $msg = $made['added'] < $made['want']
                ? 'Paper ready with ' . $made['added'] . ' of ' . $made['want'] . ' questions: the chapters chosen have no more of that level. Add more below, or download it as it is.'
                : 'Paper ready: ' . $made['added'] . ' questions. Download it as a PDF, or change it below.';
            foreach ($made['short'] as $l => [$got, $want]) {
                if (isset(PrintPaper::LEVELS[$l]) && $made['added'] >= $made['want']) {
                    $msg .= ' ' . PrintPaper::LEVELS[$l] . ' had only ' . $got . ' of ' . $want . '; the rest are of other levels.';
                }
            }
            if ($made['reused'] > 0) {
                $msg .= ' ' . $made['reused'] . ' had been on your earlier papers: there were not enough new ones.';
            }
            flash($msg, $made['added'] < $made['want'] ? 'error' : 'success');
            redirect('tutor/paper.php?id=' . $made['id']);
        }
        if ($action === 'next') {
            // The next paper of a card's series (1.88.0).
            $made = PrintPaper::next($who, (int)($_POST['paper_id'] ?? 0));
            flash('Next paper made: ' . $made['added'] . ' of ' . $made['want'] . ' questions' . ($made['reused'] > 0 ? '; ' . $made['reused'] . ' had been on your earlier papers' : '') . '.', $made['added'] < $made['want'] ? 'error' : 'success');
            redirect('tutor/paper.php?id=' . $made['id']);
        }
        if ($action === 'template') {
            $tplPick = ['pattern' => (int)($_POST['pattern_id'] ?? 0), 'chapters' => array_map('intval', (array)($_POST['chapter_ids'] ?? [])), 'title' => (string)($_POST['tpl_title'] ?? '')];
            $made = PrintPaper::fromTemplate($who, $tplPick['pattern'], $tplPick['chapters'], $tplPick['title']);
            $msg = 'Paper made from the pattern: ' . $made['added'] . ' questions.';
            foreach ($made['short'] as $sh) {
                $msg .= ' ' . $sh['name'] . ': ' . $sh['got'] . ' of ' . $sh['want'] . (!empty($sh['no_chapter'])
                    ? ' (no ' . $sh['subject'] . ' chapter was ticked).'
                    : ' (the chapters chosen have no more of that kind).');
            }
            flash($msg, $made['short'] ? 'error' : 'success');
            redirect('tutor/paper.php?id=' . $made['id']);
        }
        $id = PrintPaper::create($who, $form);
        flash('Paper started. Add its questions below.');
        redirect('tutor/paper.php?id=' . $id);
    } catch (RuntimeException | InvalidArgumentException $e) {
        $error = error_text($e);
        $errorFor = in_array($action, ['quick', 'template', 'next'], true) ? $action : 'start';
    }
}
$templates = $access['can_start'] ? PrintPaper::templates() : [];
$myChapters = $access['can_start'] ? PrintPaper::chapters($who) : [];
$tplChapters = $templates ? $myChapters : [];
/** Chapter tick boxes, grouped by course (and subject when there are several). */
// Each chapter's questions and how many are new to them (the Chapters page's figures).
$chapterCounts = $myChapters ? PrintPaper::coverage($who) : [];
$chapterBoxes = static function (array $picked) use ($myChapters, $chapterCounts): void {
    foreach (Tutor::chapterGroups($myChapters) as $group => $chs): ?><span class="t-chap-group"><?= e($group) ?></span>
        <?php foreach ($chs as $c): $cc = $chapterCounts[(int)$c['id']] ?? null; ?>
            <label class="t-chap"><input type="checkbox" name="chapter_ids[]" value="<?= (int)$c['id'] ?>" <?= in_array((int)$c['id'], $picked, true) ? 'checked' : '' ?>> <span><?= e((string)$c['name']) ?><?php if ($cc): ?> <small class="s-muted"><?= number_format($cc['all'] - $cc['used']) ?> new of <?= number_format($cc['all']) ?></small><?php endif; ?></span></label>
        <?php endforeach;
    endforeach;
};
$list = PrintPaper::listFor($who);
// Printing is the plan's too (1.77.0).
$printWhy = Tutor::printBlock($tutor);
// The free plan (1.79.0): papers are seen inside the panel, never downloaded.
$viewOnly = $printWhy !== null && $access['free'];
$onSale = TutorShop::ready() && TutorShop::products(true);
// Tabs by kind and a search by title, over the list already read.
$kindTab = isset(PrintPaper::KINDS[$_GET['kind'] ?? '']) ? (string)$_GET['kind'] : '';
$search = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
$kindCounts = array_count_values(array_map(static fn($p) => (string)$p['kind'], $list));
$shown = array_values(array_filter($list, static fn($p) => ($kindTab === '' || $p['kind'] === $kindTab)
    && ($search === '' || mb_stripos((string)$p['title'], $search) !== false)));

tutor_open('My papers', $tutor, 'papers');
?>
<h1 style="margin: 0;">My papers</h1>
<div class="s-split tp-split">
<aside class="s-split-side" aria-label="Your access">
<section class="s-card">
    <div class="s-label">Your access</div>
    <?php if ($access['free']): ?>
        <p style="margin: 6px 0 0;"><b>Free plan</b> · <?= (int)$access['per_month'] ?> paper<?= (int)$access['per_month'] === 1 ? '' : 's' ?> a month · up to <?= (int)$access['max_questions'] ?> questions · seen here only, with your details across it.</p>
        <?php if ($onSale): ?><a class="s-btn sm" href="<?= e(url('tutor/products.php')) ?>" style="margin-top: 10px;"><?= tutor_icon('download') ?> Buy a plan to download</a><?php endif; ?>
    <?php elseif ($access['open']): ?>
        <p style="margin: 6px 0 0;">Open until <b><?= e(date('j M Y', (int)strtotime((string)$access['until']))) ?></b> · <?= (int)$access['per_month'] ?> papers a month · up to <?= (int)$access['max_questions'] ?> questions a paper.</p>
    <?php else: ?>
        <p style="margin: 6px 0 0;" class="s-muted"><?= e($access['why']) ?></p>
    <?php endif; ?>
</section>

<?php if ($access['can_start'] && $myChapters): ?>
    <section class="s-card tq-card" id="quick">
        <div class="tq-head"><span class="th-ico"><?= tutor_icon('bolt') ?></span><div><div class="s-label" style="margin: 0;">Quick paper</div><p class="th-note" style="margin: 2px 0 0;">Pick chapters and a number; the paper is ready to download.</p></div></div>
        <?php if ($error && $errorFor === 'quick'): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
        <form method="post" action="<?= e(url('tutor/papers.php')) ?>#quick">
            <?= csrf_field() ?><input type="hidden" name="action" value="quick">
            <fieldset class="t-field tq-seg">
                <legend>Kind</legend>
                <?php foreach (PrintPaper::KINDS as $k => $l): ?>
                    <label><input type="radio" name="q_kind" value="<?= e($k) ?>" <?= $quick['kind'] === $k ? 'checked' : '' ?>><span><?= e($l) ?></span></label>
                <?php endforeach; ?>
            </fieldset>
            <fieldset class="t-field t-chapters">
                <legend>Chapters</legend>
                <?php $chapterBoxes($quick['chapters']); ?>
            </fieldset>
            <div class="t-grid2">
                <div class="t-field"><label for="tq-n">Questions <span class="s-small s-muted">up to <?= $maxQ ?></span></label><input type="number" id="tq-n" name="q_count" class="s-input" min="1" max="<?= $maxQ ?>" required value="<?= e($quick['count']) ?>"></div>
                <div class="t-field"><label for="tq-l">Level</label>
                    <select id="tq-l" name="q_level" class="s-select">
                        <optgroup label="A mix">
                            <?php foreach (PrintPaper::MIXES as $k => [$l, $sh]): ?><option value="<?= e($k) ?>" <?= $quick['level'] === $k ? 'selected' : '' ?>><?= e($l) ?> (<?= (int)$sh['easy'] ?>/<?= (int)$sh['medium'] ?>/<?= (int)$sh['hard'] ?>)</option><?php endforeach; ?>
                            <option value="mix" <?= $quick['level'] === 'mix' ? 'selected' : '' ?>>Any level</option>
                            <option value="custom" <?= $quick['level'] === 'custom' ? 'selected' : '' ?>>My own numbers</option>
                        </optgroup>
                        <optgroup label="One level">
                            <?php foreach (PrintPaper::LEVELS as $k => $l): ?><option value="<?= e($k) ?>" <?= $quick['level'] === $k ? 'selected' : '' ?>>Only <?= e(strtolower($l)) ?></option><?php endforeach; ?>
                        </optgroup>
                    </select></div>
            </div>
            <fieldset class="t-field tp-mix" id="tq-own" <?= $quick['level'] === 'custom' ? '' : 'data-hide' ?>>
                <legend>My own numbers <span class="s-small s-muted">the paper has their total</span></legend>
                <?php foreach (PrintPaper::LEVELS as $k => $l): ?>
                    <label class="lv-<?= e($k) ?>"><span><?= e($l) ?></span><input type="number" name="q_<?= e($k) ?>" class="s-input" min="0" max="<?= $maxQ ?>" value="<?= (int)$quick['own'][$k] ?>"></label>
                <?php endforeach; ?>
            </fieldset>
            <label class="tp-check"><input type="checkbox" name="q_fresh" value="1" <?= $quick['fresh'] ? 'checked' : '' ?>> <span>Questions not on my earlier papers first</span></label>
            <div class="t-field"><label for="tq-t">Title <span class="s-small s-muted">optional, made for you if empty</span></label><input type="text" id="tq-t" name="q_title" class="s-input" maxlength="160" placeholder="<?= e($myChapters ? 'DPP ' . PrintPaper::nextNumber($who, 'dpp') . ' · ' . $myChapters[0]['name'] : 'DPP 01') ?>" value="<?= e($quick['title']) ?>"></div>
            <button type="submit" class="s-btn tq-go"><?= tutor_icon('bolt') ?> Make the paper</button>
        </form>
        <script>
            (function () {
                // "My own numbers" shows its three boxes; the count box then follows their total.
                var sel = document.getElementById('tq-l'), own = document.getElementById('tq-own'), n = document.getElementById('tq-n');
                if (!sel || !own || !n) { return; }
                var boxes = own.querySelectorAll('input');
                var sync = function () {
                    var custom = sel.value === 'custom';
                    own.hidden = !custom;
                    n.readOnly = custom;
                    if (custom) { var t = 0; boxes.forEach(function (b) { t += Math.max(0, parseInt(b.value, 10) || 0); }); n.value = t; }
                };
                own.removeAttribute('data-hide');
                sel.addEventListener('change', sync);
                boxes.forEach(function (b) { b.addEventListener('input', sync); });
                sync();
            })();
        </script>
    </section>
<?php endif; ?>
<?php if ($access['can_start']): ?>
    <details class="s-card tq-more" id="start" <?= ($error && $errorFor === 'start') || !$myChapters ? 'open' : '' ?>>
        <summary><span class="s-label" style="margin: 0;">Start an empty paper</span> <span class="s-small s-muted">choose every question yourself</span></summary>
        <?php if ($error && $errorFor === 'start'): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
        <form method="post" action="<?= e(url('tutor/papers.php')) ?>#start" style="margin-top: 8px;">
            <?= csrf_field() ?>
            <div class="t-field"><label for="tp-title">Title</label><input type="text" id="tp-title" name="title" class="s-input" maxlength="160" required placeholder="DPP 07: Laws of motion" value="<?= e((string)$form['title']) ?>"></div>
            <div class="t-field"><label for="tp-kind">Kind</label>
                <select id="tp-kind" name="kind" class="s-select"><?php foreach (PrintPaper::KINDS as $k => $l): ?><option value="<?= e($k) ?>" <?= $form['kind'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
            <div class="t-field"><label for="tp-head">Name at the top of the paper</label><input type="text" id="tp-head" name="header_name" class="s-input" maxlength="160" value="<?= e((string)$form['header_name']) ?>"></div>
            <div class="t-field"><label for="tp-min">Time in minutes <span class="s-small s-muted">optional</span></label><input type="number" id="tp-min" name="duration_min" class="s-input" min="1" max="600" value="<?= e((string)$form['duration_min']) ?>"></div>
            <div class="t-field"><label for="tp-ins">Instructions <span class="s-small s-muted">optional, one a line</span></label><textarea id="tp-ins" name="instructions" class="s-input" rows="3" maxlength="4000"><?= e((string)$form['instructions']) ?></textarea></div>
            <label style="display: flex; gap: 8px; align-items: center; margin-bottom: 12px;"><input type="checkbox" name="show_marks" value="1" <?= !empty($form['show_marks']) ? 'checked' : '' ?>> <span>Print the marks beside each question</span></label>
            <button type="submit" class="s-btn">Start and add questions</button>
        </form>
    </details>
<?php endif; ?>
<?php if ($templates && $tplChapters): ?>
    <section class="s-card" id="pattern">
        <div class="s-label">Start from an exam pattern</div>
        <p class="th-note" style="margin: 4px 0 10px;">Sections, kinds of question, counts and marks as the exam sets them; the questions are picked at random from the chapters you tick, in turn. A section of one subject is filled only from that subject's chapters, so tick some of each.</p>
        <?php if ($error && $errorFor === 'template'): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
        <form method="post" action="<?= e(url('tutor/papers.php')) ?>#pattern">
            <?= csrf_field() ?><input type="hidden" name="action" value="template">
            <div class="t-field"><label for="tp-pat">Pattern</label>
                <select id="tp-pat" name="pattern_id" class="s-select" required>
                    <?php foreach ($templates as $tp): $tooBig = $tp['total'] > (int)$access['max_questions']; ?>
                        <option value="<?= $tp['id'] ?>" <?= $tooBig ? 'disabled' : '' ?> <?= $tplPick['pattern'] === $tp['id'] ? 'selected' : '' ?>><?= e($tp['name']) ?> · <?= $tp['total'] ?> questions · <?= e(PrintPaper::num($tp['marks'])) ?> marks<?= $tooBig ? ' (more than your ' . (int)$access['max_questions'] . ')' : '' ?></option>
                    <?php endforeach; ?>
                </select></div>
            <div class="t-field"><label for="tp-ttl">Title <span class="s-small s-muted">optional, the pattern's name if empty</span></label><input type="text" id="tp-ttl" name="tpl_title" class="s-input" maxlength="160" value="<?= e($tplPick['title']) ?>"></div>
            <fieldset class="t-field t-chapters">
                <legend>Chapters</legend>
                <?php $chapterBoxes($tplPick['chapters']); ?>
            </fieldset>
            <button type="submit" class="s-btn">Make the paper</button>
        </form>
    </section>
<?php endif; ?>

</aside>

<div class="s-split-main">
<section class="s-card">
    <div class="th-card-head"><div class="s-label">Your papers<?= $list ? ' · ' . count($list) : '' ?></div><?php if ($access['can_start']): ?><a class="tp-new" href="<?= $myChapters ? '#quick' : '#start' ?>">+ New paper</a><?php endif; ?></div>
    <?php if ($error && $errorFor === 'next'): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if ($list && $printWhy !== null): ?>
        <div class="tp-renew" role="note">
            <p><?= e($viewOnly ? 'Free plan: open a paper to see it here. Downloading and printing come with a plan.' : $printWhy) ?></p>
            <?php if ($onSale): ?><a class="s-btn sm" href="<?= e(url('tutor/products.php')) ?>">Buy access</a><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($access['open'] || $access['free']):
        $usedShare = $access['per_month'] > 0 ? min(100, (int)round(100 * $access['used'] / $access['per_month'])) : 100;
        $usedState = $access['used'] >= $access['per_month'] ? 'full' : ($usedShare >= 80 ? 'near' : ''); ?>
        <div class="tp-usage <?= $usedState ?>">
            <div class="tp-usage-row"><span>This month</span><b><?= (int)$access['used'] ?> of <?= (int)$access['per_month'] ?> papers</b></div>
            <div class="tp-bar" role="progressbar" aria-label="Papers made this month" aria-valuemin="0" aria-valuemax="<?= (int)$access['per_month'] ?>" aria-valuenow="<?= (int)$access['used'] ?>"><i style="width: <?= $usedShare ?>%"></i></div>
            <?php if ($access['free']): ?><p class="tp-usage-note">Free plan<?= $usedState === 'full' ? ': used for this month. More from the first of next month, or buy a plan for more papers and downloads.' : '. A deleted paper still counts for its month.' ?></p>
            <?php elseif ($usedState === 'full'): ?><p class="tp-usage-note">All used: new papers from the first of next month. Papers made still open and print.</p>
            <?php else: ?><p class="tp-usage-note">A deleted paper still counts for its month.</p><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if (!$list): ?>
        <div class="tp-none">
            <span class="th-ico"><?= tutor_icon('papers') ?></span>
            <p><b>No papers yet.</b><br><?= $access['can_start'] ? 'Start one with the form beside this list, or from an exam pattern.' : 'Once your access is open you can start one here.' ?></p>
            <?php if ($access['can_start']): ?><a class="s-btn sm" href="<?= $myChapters ? '#quick' : '#start' ?>">Make a quick paper</a><?php endif; ?>
        </div>
    <?php else: ?>
        <nav class="tp-tabs" aria-label="Kind of paper">
            <a href="<?= e(url('tutor/papers.php' . ($search !== '' ? '?q=' . rawurlencode($search) : ''))) ?>" <?= $kindTab === '' ? 'aria-current="page"' : '' ?>>All <span class="tp-n"><?= count($list) ?></span></a>
            <?php foreach (PrintPaper::KINDS as $k => $label): if (empty($kindCounts[$k])) continue; ?>
                <a href="<?= e(url('tutor/papers.php?kind=' . $k . ($search !== '' ? '&q=' . rawurlencode($search) : ''))) ?>" <?= $kindTab === $k ? 'aria-current="page"' : '' ?>><?= e($label) ?> <span class="tp-n"><?= (int)$kindCounts[$k] ?></span></a>
            <?php endforeach; ?>
        </nav>
        <form class="tp-search" method="get" action="<?= e(url('tutor/papers.php')) ?>" role="search">
            <?php if ($kindTab !== ''): ?><input type="hidden" name="kind" value="<?= e($kindTab) ?>"><?php endif; ?>
            <label class="tp-sr" for="tp-q">Search your papers</label>
            <input type="search" id="tp-q" name="q" class="s-input" placeholder="Search by title" value="<?= e($search) ?>" maxlength="80">
            <button type="submit" class="s-btn quiet sm">Search</button>
        </form>
        <?php if (!$shown): ?>
            <p class="th-empty">No paper matches. <a href="<?= e(url('tutor/papers.php')) ?>">Show all</a></p>
        <?php else: ?>
            <ul class="tp-grid">
                <?php foreach ($shown as $p): $pid = (int)$p['id']; $n = (int)$p['items']; $open = url('tutor/paper.php?id=' . $pid); ?>
                    <li class="tp-card">
                        <div class="tp-top">
                            <span class="tp-kind k-<?= e((string)$p['kind']) ?>"><?= e(PrintPaper::KINDS[$p['kind']] ?? '') ?></span>
                            <span class="tp-date" title="Last changed">Changed <?= e(date('j M Y', (int)strtotime((string)$p['updated_at']))) ?></span>
                        </div>
                        <a class="tp-title" href="<?= e($open) ?>"><?= e((string)$p['title']) ?></a>
                        <?php if ((string)$p['header_name'] !== ''): ?><span class="tp-head"><?= e((string)$p['header_name']) ?></span><?php endif; ?>
                        <div class="tp-meta">
                            <?php if ($n > 0): ?><span><b><?= $n ?></b> question<?= $n === 1 ? '' : 's' ?></span><?php else: ?><span class="tp-empty-pill">No questions yet</span><?php endif; ?>
                            <?php if ((int)$p['duration_min'] > 0): ?><span><b><?= (int)$p['duration_min'] ?></b> min</span><?php endif; ?>
                            <?php if (!empty($p['printed_at'])): ?><span class="tp-dl"><?= tutor_icon('check') ?>Downloaded <?= e(date('j M', (int)strtotime((string)$p['printed_at']))) ?></span><?php endif; ?>
                        </div>
                        <div class="tp-actions">
                            <?php if ($n > 0 && $printWhy === null): ?>
                                <a class="s-btn sm" href="<?= e(url('tutor/paper_out.php?id=' . $pid . '&download=1')) ?>" target="_blank" rel="noopener"><?= tutor_icon('download') ?> Download PDF</a>
                                <a class="s-btn quiet sm" href="<?= e(url('tutor/paper_out.php?id=' . $pid . '&key=1&download=1')) ?>" target="_blank" rel="noopener">Answer key</a>
                                <a class="s-btn quiet sm" href="<?= e($open) ?>">Open</a>
                                <?php if ($access['can_start']): ?><form method="post" action="<?= e(url('tutor/papers.php')) ?>" class="tp-card-next"><?= csrf_field() ?><input type="hidden" name="action" value="next"><input type="hidden" name="paper_id" value="<?= $pid ?>"><button type="submit" class="s-btn quiet sm" title="<?= e(PrintPaper::nextTitle((string)$p['title'])) ?>: new questions of the same kinds">Next →</button></form><?php endif; ?>
                            <?php elseif ($n > 0 && $viewOnly): ?>
                                <a class="s-btn sm" href="<?= e(url('tutor/paper_view.php?id=' . $pid)) ?>">View</a>
                                <a class="s-btn quiet sm" href="<?= e(url('tutor/paper_view.php?id=' . $pid . '&key=1')) ?>">Answer key</a>
                                <a class="s-btn quiet sm" href="<?= e($open) ?>">Open</a>
                            <?php else: ?>
                                <a class="s-btn sm" href="<?= e($open) ?>"><?= $n > 0 ? 'Open' : 'Add questions' ?></a>
                                <?php if ($n > 0 && $onSale): ?><a class="s-btn quiet sm" href="<?= e(url('tutor/products.php')) ?>">Renew to print</a><?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    <?php endif; ?>
</section>
</div>
</div>
<?php tutor_close(); ?>
