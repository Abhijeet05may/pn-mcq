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
 *
 * Laid out in three steps with a summary beside them; every field is
 * inside the one form (#gen-form), so FormData(form) still sends it all.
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
$gfMax = AiGenerator::maxPerRun();
[$gfGp, $gfGm] = AiGenerator::generatorModel();
[$gfRp, $gfRm] = AiGenerator::reviewerModel();
$gfLevels = ['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard', 'mix' => 'Mix'];
$gfLevelPick = $gfRun ? (string)$gfRun['difficulty'] : '';
$gfOff = !AiGenerator::enabled() || $gfUsed >= $gfLimit;
?>
<form method="post" id="gen-form" class="gen-layout">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="start">

    <div class="gen-steps">
        <div class="panel">
            <div class="panel-head gen-step-head"><span class="gen-step-no">1</span><span>What to cover</span></div>
            <div class="panel-body">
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
                    <div class="form-group grow-2">
                        <label class="form-label" for="g-ch-search">Find a chapter</label>
                        <input type="search" id="g-ch-search" class="form-control" placeholder="Type part of a chapter's name" autocomplete="off">
                    </div>
                </div>

                <div class="gen-pickers">
                    <div class="form-group">
                        <div class="gen-pick-head">
                            <span class="form-label" id="g-ch-label">Chapters</span>
                            <span class="hint" id="g-ch-count" aria-live="polite"></span>
                        </div>
                        <div class="pick-list gen-pick" id="g-chapters" role="group" aria-labelledby="g-ch-label">
                            <?php foreach ($gfChapters as $gfC):
                                $gfB = $gfCounts[(int)$gfC['id']] ?? []; ?>
                                <label class="check-inline" data-category="<?= e($gfC['category']) ?>" data-subject="<?= (int)$gfC['subject_id'] ?>">
                                    <input type="checkbox" name="chapter_ids[]" value="<?= (int)$gfC['id'] ?>" <?= in_array((int)$gfC['id'], $gfRunChapters, true) ? 'checked' : '' ?>>
                                    <span><?= e($gfC['name']) ?></span>
                                    <span class="gen-levels" title="Questions in the bank: easy, medium, hard">
                                        <?php foreach (['easy' => 'E', 'medium' => 'M', 'hard' => 'H'] as $gfLk => $gfLs): $gfN = (int)($gfB[$gfLk] ?? 0); ?>
                                            <i class="<?= $gfN === 0 ? 'is-gap' : '' ?>"><?= $gfLs ?> <?= $gfN ?></i>
                                        <?php endforeach; ?>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                            <p class="pick-list-empty" id="g-ch-none" hidden>No chapter matches that.</p>
                        </div>
                        <p class="hint">Tick one or more. E, M and H are the bank's easy, medium and hard questions; a gap shows in amber.</p>
                    </div>
                    <div class="form-group">
                        <div class="gen-pick-head">
                            <span class="form-label" id="g-tp-label">Topics</span>
                            <span class="hint" id="g-tp-count" aria-live="polite"></span>
                        </div>
                        <div class="pick-list gen-pick" id="g-topics" role="group" aria-labelledby="g-tp-label"></div>
                        <p class="hint">None ticked means a mix of every topic of the chosen chapters. Topics are kept under <a href="topics.php">Question bank → Topics</a>.</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel">
            <div class="panel-head gen-step-head"><span class="gen-step-no">2</span><span>What kind of questions</span></div>
            <div class="panel-body">
                <div class="form-group">
                    <span class="form-label" id="g-level-label">Level</span>
                    <div class="gen-seg" role="radiogroup" aria-labelledby="g-level-label" id="g-level">
                        <?php $gfFirst = true; foreach ($gfLevels as $gfL => $gfLabel): ?>
                            <label class="gen-seg-opt">
                                <input type="radio" name="difficulty" value="<?= e($gfL) ?>" <?= $gfLevelPick === $gfL ? 'checked' : '' ?> <?= $gfFirst ? 'required' : '' ?>>
                                <span><?= e($gfLabel) ?></span>
                            </label>
                        <?php $gfFirst = false; endforeach; ?>
                    </div>
                    <p class="hint">Mix takes easy, medium and hard in turn.</p>
                </div>
                <div class="field-row" style="align-items: flex-start;">
                    <div class="form-group grow-2">
                        <label class="form-label" for="g-type">Question type</label>
                        <select id="g-type" name="question_type" class="form-control">
                            <?php foreach (AiGenerator::RUN_TYPES + ['mix' => 'Mix (every type in turn)'] as $gfT => $gfLabel): ?>
                                <option value="<?= e($gfT) ?>" <?= $gfRun && $gfRun['question_type'] === $gfT ? 'selected' : '' ?>><?= e($gfLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group grow-2">
                        <label class="form-label" for="g-count">Number of questions</label>
                        <div class="gen-count">
                            <input type="number" id="g-count" name="count" class="form-control" min="1" max="<?= $gfMax ?>" value="10" required>
                            <?php foreach (array_values(array_unique(array_filter([5, 10, 20, $gfMax], static fn($n) => $n <= $gfMax))) as $gfQ): ?>
                                <button type="button" class="btn btn-sm gen-quick" data-count="<?= (int)$gfQ ?>"><?= (int)$gfQ ?></button>
                            <?php endforeach; ?>
                        </div>
                        <p class="hint">Up to <?= $gfMax ?> in one run. A passage counts as its <?= AiGenerator::PASSAGE_SIZE ?> questions.</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel">
            <div class="panel-head gen-step-head"><span class="gen-step-no">3</span><span>Extras</span><span class="hint" style="margin: 0 0 0 auto;">Optional</span></div>
            <div class="panel-body">
                <div class="field-row" style="align-items: flex-start;">
                    <div class="form-group grow-2">
                        <label class="form-label" for="g-extra">Extra instruction</label>
                        <input type="text" id="g-extra" name="extra" class="form-control" maxlength="500"
                               placeholder="For example: JEE Main style, or take g = 9.8">
                    </div>
                    <div class="form-group grow-2">
                        <label class="form-label" for="g-figures">Figures</label>
                        <select id="g-figures" name="figures" class="form-control">
                            <?php foreach (AiGenerator::FIGURE_CHOICES as $gfF => $gfLabel): ?>
                                <option value="<?= e($gfF) ?>" <?= $gfRun && AiGenerator::figureMode($gfF) === (int)$gfRun['allow_figures'] ? 'selected' : '' ?>><?= e($gfLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <p class="hint" style="margin-top: 0;">Figures are drawn by the AI as line drawings. "Every question has a figure" drops a question whose figure does not come out usable; a wrong figure can be drawn again on the review card.</p>
            </div>
        </div>
    </div>

    <aside class="gen-aside">
        <div class="panel gen-summary">
            <div class="panel-head">Your run</div>
            <div class="panel-body">
                <dl class="gen-sum">
                    <div><dt>Chapters</dt><dd id="s-chapters">None ticked</dd></div>
                    <div><dt>Topics</dt><dd id="s-topics">Every topic</dd></div>
                    <div><dt>Level</dt><dd id="s-level">Not chosen</dd></div>
                    <div><dt>Type</dt><dd id="s-type">—</dd></div>
                    <div><dt>Questions</dt><dd id="s-count">10</dd></div>
                </dl>
                <button type="submit" class="btn btn-primary gen-go" id="gen-submit" <?= $gfOff ? 'disabled' : '' ?>>Generate questions</button>
                <div class="gen-today">
                    <div class="gen-today-row"><span>Today</span><span class="pill <?= $gfUsed >= $gfLimit ? 'pill-warn' : '' ?>" id="gen-today"><?= (int)$gfUsed ?> of <?= (int)$gfLimit ?></span></div>
                    <div class="ai-progress ai-progress-sm" aria-hidden="true"><div class="ai-progress-bar<?= $gfUsed >= $gfLimit ? ' is-full' : '' ?>" style="width: <?= $gfLimit > 0 ? min(100, (int)round(100 * $gfUsed / $gfLimit)) : 100 ?>%"></div></div>
                </div>
                <p class="hint gen-models">
                    Written by <b><?= e(Ai::PROVIDERS[$gfGp]['label']) ?></b> (<?= e($gfGm) ?>), checked by <b><?= e(Ai::PROVIDERS[$gfRp]['label']) ?></b> (<?= e($gfRm) ?>), one question at a time, each saved at once.
                    Nothing reaches students until it is approved.
                </p>
            </div>
        </div>
    </aside>
</form>
<script>
(function () {
    // Chapters follow the exam, subject and search; topics follow the ticked
    // chapters; the summary follows everything.
    var topics = <?= json_encode((object)$gfTopics, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var ticked = <?= json_encode($gfRunTopics) ?>;
    var form = document.getElementById('gen-form');
    var cat = document.getElementById('g-cat');
    var subject = document.getElementById('g-subject');
    var search = document.getElementById('g-ch-search');
    var chBox = document.getElementById('g-chapters');
    var tpBox = document.getElementById('g-topics');
    var rows = Array.from(chBox.querySelectorAll('label'));
    var count = document.getElementById('g-count');
    var type = document.getElementById('g-type');

    function inScope(row) {
        return row.getAttribute('data-category') === cat.value
            && (!subject || !subject.value || row.getAttribute('data-subject') === subject.value);
    }
    function filterChapters() {
        rows.forEach(function (row) {
            var ok = inScope(row);
            // A chapter of another exam or subject is never sent, so the form means what it shows.
            if (!ok) row.querySelector('input').checked = false;
        });
        applySearch();
        fillTopics();
    }
    // The search only hides rows; a ticked chapter stays ticked.
    function applySearch() {
        var q = search.value.trim().toLowerCase();
        var shown = 0;
        rows.forEach(function (row) {
            var ok = inScope(row) && (q === '' || row.querySelector('span').textContent.toLowerCase().indexOf(q) !== -1 || row.querySelector('input').checked);
            row.hidden = !ok;
            if (ok) shown++;
        });
        document.getElementById('g-ch-none').hidden = shown > 0;
    }
    function chosenRows() {
        return rows.filter(function (r) { return inScope(r) && r.querySelector('input').checked; });
    }
    function fillTopics() {
        var keep = Array.from(tpBox.querySelectorAll('input:checked')).map(function (i) { return +i.value; }).concat(ticked);
        ticked = [];
        tpBox.innerHTML = '';
        var chosen = chosenRows();
        if (!chosen.length) {
            tpBox.innerHTML = '<p class="pick-list-empty">Tick a chapter to see its topics.</p>';
            summary();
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
        summary();
    }
    function summary() {
        var ch = chosenRows().map(function (r) { return r.querySelector('span').textContent; });
        var tp = tpBox.querySelectorAll('input:checked').length;
        var level = form.querySelector('input[name="difficulty"]:checked');
        document.getElementById('s-chapters').textContent = ch.length === 0 ? 'None ticked'
            : (ch.length <= 2 ? ch.join(', ') : ch.slice(0, 2).join(', ') + ' and ' + (ch.length - 2) + ' more');
        document.getElementById('s-topics').textContent = tp === 0 ? 'Every topic' : tp + (tp === 1 ? ' topic' : ' topics');
        document.getElementById('s-level').textContent = level ? level.parentNode.textContent.trim() : 'Not chosen';
        document.getElementById('s-type').textContent = type.options[type.selectedIndex].textContent;
        document.getElementById('s-count').textContent = count.value || '—';
        document.getElementById('g-ch-count').textContent = ch.length ? ch.length + ' ticked' : '';
        document.getElementById('g-tp-count').textContent = tp ? tp + ' ticked' : '';
        Array.from(document.querySelectorAll('.gen-quick')).forEach(function (b) {
            b.classList.toggle('btn-primary', b.getAttribute('data-count') === count.value);
        });
    }
    cat.addEventListener('change', filterChapters);
    if (subject) subject.addEventListener('change', filterChapters);
    search.addEventListener('input', applySearch);
    chBox.addEventListener('change', fillTopics);
    tpBox.addEventListener('change', summary);
    form.addEventListener('change', summary);
    count.addEventListener('input', summary);
    Array.from(document.querySelectorAll('.gen-quick')).forEach(function (b) {
        b.addEventListener('click', function () { count.value = b.getAttribute('data-count'); summary(); });
    });
    form.addEventListener('submit', function (ev) {
        if (!chBox.querySelector('input:checked')) {
            ev.preventDefault();
            alert('Tick at least one chapter.');
        }
    });
    filterChapters();
})();
</script>
