<?php
/**
 * A teacher user's papers (lib/PrintPaper.php for the paper, lib/Tutor.php
 * for who may: migration 064). Their own papers, and starting one while their
 * access is open and they have papers left this month.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$who = Tutor::who($tutor);
$access = Tutor::paperAccess($tutor);
$form = ['kind' => 'dpp', 'title' => '', 'header_name' => (string)($tutor['institute_name'] ?: $tutor['name']), 'duration_min' => '', 'instructions' => '', 'show_marks' => 1];
$error = null;
$tplError = false;
$tplPick = ['pattern' => 0, 'chapters' => [], 'title' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form = array_merge($form, array_intersect_key($_POST, $form), ['show_marks' => empty($_POST['show_marks']) ? 0 : 1]);
    try {
        if (($_POST['action'] ?? '') === 'template') {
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
        $tplError = ($_POST['action'] ?? '') === 'template';
    }
}
$templates = $access['can_start'] ? PrintPaper::templates() : [];
$tplChapters = $templates ? PrintPaper::chapters($who) : [];
$list = PrintPaper::listFor($who);

tutor_open('My papers', $tutor, 'papers');
?>
<h1 style="margin: 0;">My papers</h1>
<div class="s-split">
<aside class="s-split-side" aria-label="Your access">
<section class="s-card">
    <div class="s-label">Your access</div>
    <?php if ($access['open']): ?>
        <p style="margin: 6px 0 0;">Open until <b><?= e(date('j M Y', (int)strtotime((string)$access['until']))) ?></b> · <?= (int)$access['used'] ?> of <?= (int)$access['per_month'] ?> papers started this month · up to <?= (int)$access['max_questions'] ?> questions a paper.</p>
    <?php else: ?>
        <p style="margin: 6px 0 0;" class="s-muted"><?= e($access['why']) ?></p>
    <?php endif; ?>
</section>

<?php if ($access['can_start']): ?>
    <section class="s-card" id="start">
        <div class="s-label">Start a paper</div>
        <?php if ($error && !$tplError): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
        <form method="post" action="<?= e(url('tutor/papers.php')) ?>" style="margin-top: 8px;">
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
    </section>
<?php endif; ?>
<?php if ($templates && $tplChapters): ?>
    <section class="s-card" id="pattern">
        <div class="s-label">Start from an exam pattern</div>
        <p class="th-note" style="margin: 4px 0 10px;">Sections, kinds of question, counts and marks as the exam sets them; the questions are picked at random from the chapters you tick, in turn. A section of one subject is filled only from that subject's chapters, so tick some of each.</p>
        <?php if ($error && $tplError): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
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
                <?php foreach (Tutor::chapterGroups($tplChapters) as $group => $chs): ?><span class="t-chap-group"><?= e($group) ?></span>
                    <?php foreach ($chs as $c): ?>
                        <label class="t-chap"><input type="checkbox" name="chapter_ids[]" value="<?= (int)$c['id'] ?>" <?= in_array((int)$c['id'], $tplPick['chapters'], true) ? 'checked' : '' ?>> <span><?= e((string)$c['name']) ?></span></label>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </fieldset>
            <button type="submit" class="s-btn">Make the paper</button>
        </form>
    </section>
<?php endif; ?>

</aside>

<div class="s-split-main">
<section class="s-card">
    <div class="th-card-head"><div class="s-label">Your papers<?= $list ? ' · ' . count($list) : '' ?></div></div>
    <?php if (!$list): ?>
        <p class="th-empty">None yet. <?= $access['can_start'] ? 'Start one with the form beside this list.' : '' ?></p>
    <?php else: ?>
        <ul class="th-papers">
            <?php foreach ($list as $p): ?>
                <li>
                    <span class="th-ico"><?= tutor_icon('papers') ?></span>
                    <div class="th-pmain">
                        <a href="<?= e(url('tutor/paper.php?id=' . (int)$p['id'])) ?>"><?= e((string)$p['title']) ?></a>
                        <span><?= e(PrintPaper::KINDS[$p['kind']] ?? '') ?> · <?= (int)$p['items'] ?> questions · <?= e(date('j M Y', (int)strtotime((string)$p['updated_at']))) ?></span>
                    </div>
                    <a class="s-btn quiet sm" href="<?= e(url('tutor/paper.php?id=' . (int)$p['id'])) ?>">Open</a>
                    <?php if ((int)$p['items'] > 0): ?><a class="s-btn quiet sm" href="<?= e(url('tutor/paper_out.php?id=' . (int)$p['id'])) ?>" target="_blank" rel="noopener">Print</a><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
</div>
</div>
<?php tutor_close(); ?>
