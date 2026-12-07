<?php
/**
 * A teacher user's chapters (1.88.0): for each chapter open to them, the
 * questions in the bank by level, how many have been on their papers, how
 * many are still new, and its passages (PrintPaper::coverage()). "Make a
 * paper" opens the quick paper with that chapter ticked. Read only.
 *
 * "Used" is read from the papers they keep: a deleted paper's questions are
 * new again.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$who = Tutor::who($tutor);
$access = Tutor::paperAccess($tutor);
$chapters = PrintPaper::chapters($who);
$cov = PrintPaper::coverage($who);
$sum = ['all' => 0, 'used' => 0];
foreach ($cov as $c) {
    $sum['all'] += $c['all'];
    $sum['used'] += $c['used'];
}
$share = $sum['all'] > 0 ? (int)floor(100 * $sum['used'] / $sum['all']) : 0;

tutor_open('Chapters', $tutor, 'chapters');
?>
<section class="tb-band tc-band">
    <div>
        <p class="th-hi">Chapters</p>
        <h1>What you have covered</h1>
        <p class="tb-sub">Each chapter open to you, with its questions by level and how many have been on your papers. New ones are picked first when you make a paper.</p>
    </div>
    <div class="tb-use">
        <span>Questions used</span>
        <b><?= number_format($sum['used']) ?> of <?= number_format($sum['all']) ?></b>
        <i><em style="width: <?= $share ?>%"></em></i>
        <span><?= count($chapters) ?> chapter<?= count($chapters) === 1 ? '' : 's' ?> · <?= number_format($sum['all'] - $sum['used']) ?> still new</span>
    </div>
</section>

<?php if (!$chapters): ?>
    <section class="s-card"><p class="th-note" style="margin: 0;">No chapter is open to you yet<?= $access['open'] || $access['free'] ? '' : ': your access decides which chapters you may use' ?>.</p></section>
<?php else: ?>
    <section class="s-card">
        <div class="tc-tools">
            <label class="tp-sr" for="tc-q">Find a chapter</label>
            <input type="search" id="tc-q" class="s-input" placeholder="Find a chapter" maxlength="80" data-filter>
            <span class="s-small s-muted tc-legend"><span class="tp-lv lv-easy">Easy</span><span class="tp-lv lv-medium">Medium</span><span class="tp-lv lv-hard">Hard</span> new of all</span>
        </div>
        <?php foreach (Tutor::chapterGroups($chapters) as $group => $chs): ?>
            <h2 class="tc-group"><?= e($group) ?></h2>
            <ul class="tc-list">
                <?php foreach ($chs as $c): $cv = $cov[(int)$c['id']] ?? ['all' => 0, 'used' => 0, 'passages' => 0, 'easy' => [0, 0], 'medium' => [0, 0], 'hard' => [0, 0]];
                    $pct = $cv['all'] > 0 ? (int)floor(100 * $cv['used'] / $cv['all']) : 0;
                    $left = $cv['all'] - $cv['used']; ?>
                    <li data-name="<?= e(mb_strtolower((string)$c['name'])) ?>">
                        <div class="tc-main">
                            <b><?= e((string)$c['name']) ?></b>
                            <div class="tc-bar" role="progressbar" aria-label="Questions of <?= e((string)$c['name']) ?> used" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $pct ?>"><i style="width: <?= $pct ?>%"></i></div>
                            <span class="s-small s-muted"><?= $cv['used'] ?> of <?= $cv['all'] ?> used · <b class="tc-left<?= $left === 0 && $cv['all'] > 0 ? ' none' : '' ?>"><?= $left ?> new</b><?= $cv['passages'] ? ' · ' . $cv['passages'] . ' passage' . ($cv['passages'] === 1 ? '' : 's') : '' ?></span>
                        </div>
                        <div class="tc-levels">
                            <?php foreach (PrintPaper::LEVELS as $k => $l): ?><span class="tp-lv lv-<?= e($k) ?>" title="<?= e($l) ?>: <?= $cv[$k][0] - $cv[$k][1] ?> new of <?= $cv[$k][0] ?>"><?= $cv[$k][0] - $cv[$k][1] ?>/<?= $cv[$k][0] ?></span><?php endforeach; ?>
                        </div>
                        <?php if ($access['can_start'] && $cv['all'] > 0): ?>
                            <a class="s-btn quiet sm" href="<?= e(url('tutor/papers.php?chapter=' . (int)$c['id'])) ?>#quick">Make a paper</a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endforeach; ?>
        <p class="th-empty" id="tc-none" hidden>No chapter matches.</p>
    </section>
<?php endif; ?>
<script>
    (function () {
        // Find a chapter as you type; a group with nothing left is hidden.
        var box = document.querySelector('[data-filter]');
        if (!box) { return; }
        box.addEventListener('input', function () {
            var q = box.value.trim().toLowerCase(), any = false;
            document.querySelectorAll('.tc-list').forEach(function (ul) {
                var shown = 0;
                ul.querySelectorAll('li').forEach(function (li) { var ok = li.getAttribute('data-name').indexOf(q) !== -1; li.hidden = !ok; shown += ok ? 1 : 0; });
                ul.hidden = shown === 0;
                ul.previousElementSibling.hidden = shown === 0;
                any = any || shown > 0;
            });
            document.getElementById('tc-none').hidden = any;
        });
    })();
</script>
<?php tutor_close(); ?>
