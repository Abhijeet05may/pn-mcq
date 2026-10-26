<?php
/**
 * The general instructions of an Exam Center paper: on the first page
 * before the paper, and in the test screen's Instructions window.
 * Expects $durationMin and $docSections ([['name', 'count', 'describe'], ...]).
 */
$T = static fn(string $k, array $v = []): string => ExamCenterText::t($k, $v);
$strict = ExamUi::strictSave();
?>
<div class="ec-doc">
    <h2 class="ec-doc-head"><?= e($T('heading')) ?></h2>
    <h3><?= e($T('general')) ?></h3>
    <ol>
        <li><?= e($T('g.duration', ['minutes' => (int)$durationMin])) ?></li>
        <li><?= e($T('g.clock')) ?> <?= $strict ? $T('g.clock.strict') : e($T('g.clock.open')) ?></li>
        <li>
            <?= e($T('g.palette')) ?>
            <table class="ec-sym-table">
                <thead><tr><th><?= e($T('sym.symbol')) ?></th><th><?= e($T('sym.meaning')) ?></th></tr></thead>
                <tbody>
                    <?php foreach ([['not-visited', '1', 'sym.not_visited'], ['not-answered', '2', 'sym.not_answered'], ['answered', '3', 'sym.answered'],
                                    ['marked', '4', 'sym.marked'], ['marked-answered', '5', 'sym.marked_answered']] as [$state, $n, $key]): ?>
                        <tr><td><?= ec_symbol($state, $n) ?></td><td><?= e($T($key)) ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </li>
        <li><?= e($T('g.collapse')) ?></li>
        <li><?= e($T('g.scroll')) ?></li>
    </ol>

    <h3><?= e($T('navigating')) ?></h3>
    <ol start="6">
        <li><?= e($T('n.palette')) ?><?= $strict ? ' ' . $T('n.palette.strict') : '' ?></li>
        <li><?= $T('n.save') ?></li>
        <li><?= $T('n.mark') ?></li>
        <li><?= e($T('n.tabs')) ?></li>
    </ol>

    <h3><?= e($T('answering')) ?></h3>
    <ol start="10">
        <li><?= $T('a.mcq') ?></li>
        <li><?= $T('a.msq') ?></li>
        <li><?= $T('a.sa') ?> <?= e($T(ExamUi::keypadOnly() ? 'a.sa.keypad_only' : 'a.sa.keyboard')) ?></li>
        <li><?= $strict ? $T('a.save.strict') : e($T('a.save.open')) ?></li>
        <li><?= e($T('a.marked')) ?></li>
        <?php if ($strict): ?>
            <li><?= $T('a.time.strict') ?></li>
        <?php endif; ?>
    </ol>

    <h3><?= e($T('sections')) ?></h3>
    <ul class="ec-sec-list">
        <?php foreach ($docSections as $s): ?>
            <li><b><?= e($s['name']) ?></b> — <?= (int)$s['count'] ?> Q · <?= e($s['describe']) ?></li>
        <?php endforeach; ?>
    </ul>
</div>
