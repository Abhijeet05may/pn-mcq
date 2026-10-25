<?php
/**
 * The question generator's form: exam, subject, chapters, topics, level,
 * type, how many. Shared by qbank/ai_generate.php and qbank/ai_studio.php.
 *
 * Runs in the page's scope, so its own variables start with $gf. Reads
 * $run (a run row or null) when the page has one, to tick its chapters
 * and topics again. Posts action=start to the page it sits on; a page
 * that wants to send it another way listens for the form's submit event
 * and checks defaultPrevented first (no chapter ticked).
 */

$gfChapters = Db::all('SELECT id, name, category, subject_id FROM chapters ORDER BY category, sort_order, name');
$gfSubjects = Subject::options();
$gfTopics = Topic::byChapter();
$gfRun = $run ?? null;
$gfRunChapters = $gfRun ? array_map('intval', explode(',', (string)($gfRun['chapter_ids'] ?: $gfRun['chapter_id']))) : [];
$gfRunTopics = $gfRun && $gfRun['topic_ids'] ? array_map('intval', explode(',', (string)$gfRun['topic_ids'])) : [];
// The bank's shape by level, so gaps show before anything is asked for:
// many chapters have no hard questions at all.
$gfCounts = [];
foreach (Db::all('SELECT chapter_id, difficulty, COUNT(*) n FROM questions WHERE is_active = 1 GROUP BY chapter_id, difficulty') as $gfRow) {
    $gfCounts[(int)$gfRow['chapter_id']][$gfRow['difficulty']] = (int)$gfRow['n'];
}
$gfUsed = AiGenerator::generatedToday();
$gfLimit = AiGenerator::dailyLimit();
[$gfGp, $gfGm] = AiGenerator::generatorModel();
[$gfRp, $gfRm] = AiGenerator::reviewerModel();
?>
<div class="panel">
    <div class="panel-head panel-head-split">
        <span>Generate questions</span>
        <span class="pill <?= $gfUsed >= $gfLimit ? 'pill-warn' : '' ?>" id="gen-today"><?= (int)$gfUsed ?> of <?= (int)$gfLimit ?> today</span>
    </div>
    <div class="panel-body">
        <form method="post" id="gen-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="start">
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="g-cat">Exam</label>
                    <select id="g-cat" class="form-control">
                        <?php foreach (array_unique(array_column($gfChapters, 'category')) as $gfCat): ?>
                            <option value="<?= e($gfCat) ?>" <?= $gfRun && $gfRun['category'] === $gfCat ? 'selected' : '' ?>><?= e($gfCat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if (count($gfSubjects) > 1): ?>
                    <div class="form-group">
                        <label class="form-label" for="g-subject">Subject</label>
                        <select id="g-subject" class="form-control">
                            <option value="">Every subject</option>
                            <?php foreach ($gfSubjects as $gfSid => $gfSname): ?>
                                <option value="<?= (int)$gfSid ?>"><?= e($gfSname) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            </div>

            <div class="field-row" style="align-items: flex-start;">
                <div class="form-group grow-2">
                    <span class="form-label" id="g-ch-label">Chapters</span>
                    <div class="pick-list" id="g-chapters" role="group" aria-labelledby="g-ch-label">
                        <?php foreach ($gfChapters as $gfC):
                            $gfB = $gfCounts[(int)$gfC['id']] ?? []; ?>
                            <label class="check-inline" data-category="<?= e($gfC['category']) ?>" data-subject="<?= (int)$gfC['subject_id'] ?>">
                                <input type="checkbox" name="chapter_ids[]" value="<?= (int)$gfC['id'] ?>" <?= in_array((int)$gfC['id'], $gfRunChapters, true) ? 'checked' : '' ?>>
                                <span><?= e($gfC['name']) ?></span>
                                <span class="hint">easy <?= (int)($gfB['easy'] ?? 0) ?> · medium <?= (int)($gfB['medium'] ?? 0) ?> · hard <?= (int)($gfB['hard'] ?? 0) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="hint">Tick one or more. The counts are the bank's questions at each level, so the gaps show first.</p>
                </div>
                <div class="form-group grow-2">
                    <span class="form-label" id="g-tp-label">Topics</span>
                    <div class="pick-list" id="g-topics" role="group" aria-labelledby="g-tp-label"></div>
                    <p class="hint">Tick topics to keep to them. None ticked means a mix of every topic of the chosen chapters.
                        Topics are kept under <a href="topics.php">Question bank → Topics</a>.</p>
                </div>
            </div>

            <div class="field-row" style="align-items: flex-start;">
                <div class="form-group">
                    <label class="form-label" for="g-level">Level</label>
                    <select id="g-level" name="difficulty" class="form-control" required>
                        <option value="">Choose…</option>
                        <?php foreach (['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard', 'mix' => 'Mix (easy, medium, hard in turn)'] as $gfL => $gfLabel): ?>
                            <option value="<?= e($gfL) ?>" <?= $gfRun && $gfRun['difficulty'] === $gfL ? 'selected' : '' ?>><?= e($gfLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="g-type">Question type</label>
                    <select id="g-type" name="question_type" class="form-control">
                        <?php foreach (AiGenerator::RUN_TYPES + ['mix' => 'Mix (every type in turn)'] as $gfT => $gfLabel): ?>
                            <option value="<?= e($gfT) ?>" <?= $gfRun && $gfRun['question_type'] === $gfT ? 'selected' : '' ?>><?= e($gfLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="g-count">Number of questions</label>
                    <input type="number" id="g-count" name="count" class="form-control" min="1" max="<?= AiGenerator::maxPerRun() ?>" value="10" required>
                    <p class="hint">Up to <?= AiGenerator::maxPerRun() ?> in one run. A passage counts as its <?= AiGenerator::PASSAGE_SIZE ?> questions.</p>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="g-extra">Extra instruction <span class="hint">(optional)</span></label>
                <input type="text" id="g-extra" name="extra" class="form-control" maxlength="500"
                       placeholder="For example: JEE Main style, or take g = 9.8">
            </div>
            <div class="form-group">
                <label class="form-label" for="g-figures">Figures</label>
                <select id="g-figures" name="figures" class="form-control" style="max-width: 360px;">
                    <?php foreach (AiGenerator::FIGURE_CHOICES as $gfF => $gfLabel): ?>
                        <option value="<?= e($gfF) ?>" <?= $gfRun && AiGenerator::figureMode($gfF) === (int)$gfRun['allow_figures'] ? 'selected' : '' ?>><?= e($gfLabel) ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="hint">Figures are drawn by the AI as line drawings (SVG). "Every question has a figure" drops a question whose figure does not come out usable. A wrong figure can be drawn again on the review card.</p>
            </div>
            <button type="submit" class="btn btn-primary" id="gen-submit" <?= !AiGenerator::enabled() || $gfUsed >= $gfLimit ? 'disabled' : '' ?>>Generate</button>
            <p class="hint" style="margin-top: var(--space-3);">
                Written by <?= e(Ai::PROVIDERS[$gfGp]['label']) ?> (<?= e($gfGm) ?>), checked by <?= e(Ai::PROVIDERS[$gfRp]['label']) ?> (<?= e($gfRm) ?>).
                Questions, options and solutions are written one question at a time and each is saved at once.
                Nothing reaches students until it is approved.
            </p>
        </form>
    </div>
</div>
<script>
(function () {
    // Chapters follow the exam and subject; topics follow the ticked chapters.
    var topics = <?= json_encode((object)$gfTopics, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var ticked = <?= json_encode($gfRunTopics) ?>;
    var cat = document.getElementById('g-cat');
    var subject = document.getElementById('g-subject');
    var chBox = document.getElementById('g-chapters');
    var tpBox = document.getElementById('g-topics');
    var rows = Array.from(chBox.querySelectorAll('label'));

    function filterChapters() {
        rows.forEach(function (row) {
            var ok = row.getAttribute('data-category') === cat.value
                && (!subject || !subject.value || row.getAttribute('data-subject') === subject.value);
            row.hidden = !ok;
            // A hidden chapter is never sent, so the form means what it shows.
            if (!ok) row.querySelector('input').checked = false;
        });
        fillTopics();
    }
    function fillTopics() {
        var keep = Array.from(tpBox.querySelectorAll('input:checked')).map(function (i) { return +i.value; }).concat(ticked);
        ticked = [];
        tpBox.innerHTML = '';
        var chosen = rows.filter(function (r) { return !r.hidden && r.querySelector('input').checked; });
        if (!chosen.length) {
            tpBox.innerHTML = '<p class="pick-list-empty">Tick a chapter to see its topics.</p>';
            return;
        }
        chosen.forEach(function (row) {
            var id = row.querySelector('input').value;
            var head = document.createElement('p');
            head.className = 'pick-list-group';
            head.textContent = row.querySelector('span').textContent;
            tpBox.appendChild(head);
            var list = topics[id] || [];
            if (!list.length) {
                var none = document.createElement('p');
                none.className = 'pick-list-empty';
                none.textContent = 'No topics yet: the whole chapter.';
                tpBox.appendChild(none);
            }
            list.forEach(function (t) {
                var label = document.createElement('label');
                label.className = 'check-inline';
                var box = document.createElement('input');
                box.type = 'checkbox';
                box.name = 'topic_ids[]';
                box.value = t.id;
                box.checked = keep.indexOf(t.id) !== -1;
                var name = document.createElement('span');
                name.textContent = t.name;
                label.appendChild(box);
                label.appendChild(name);
                tpBox.appendChild(label);
            });
        });
    }
    cat.addEventListener('change', filterChapters);
    if (subject) subject.addEventListener('change', filterChapters);
    chBox.addEventListener('change', fillTopics);
    document.getElementById('gen-form').addEventListener('submit', function (ev) {
        if (!chBox.querySelector('input:checked')) {
            ev.preventDefault();
            alert('Tick at least one chapter.');
        }
    });
    filterChapters();
})();
</script>
