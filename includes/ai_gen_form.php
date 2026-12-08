<?php
/**
 * The question generator's form: exam, subject, chapters, topics, level,
 * type, how many. Shared by qbank/ai_generate.php and qbank/ai_studio.php.
 *
 * Runs in the page's scope, so its own variables start with $gf. Reads
 * $run (a run row or null) when the page has one, to tick its chapters
 * and topics again, and $gfInPage: true when the page already shows
 * today's count and the two models itself (the generator's band), so the
 * summary beside the form leaves them out. Posts action=start to the
 * page it sits on; a page that wants to send it another way listens for
 * the form's submit event and checks defaultPrevented first (no chapter
 * ticked).
 *
 * Laid out in three steps with a one-sentence summary beside them (on a
 * phone, a bar at the foot of the screen); every field is inside the one
 * form (#gen-form), so FormData(form) still sends it all. Type and
 * figures are radio cards with the same names and values the selects had.
 */

$gfChapters = Db::all('SELECT id, name, category, subject_id FROM chapters ORDER BY category, sort_order, name');
$gfSubjects = Subject::options();
$gfTopics = Topic::byChapter();
$gfRun = $run ?? null;
$gfInPage = !empty($gfInPage);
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
// Each type as a card: its name, one line on what it is, and the word the
// summary uses ("10 numerical questions").
$gfTypes = [
    'single'    => ['One correct', 'Four options, one of them right.', 'one-correct'],
    'multiple'  => ['More than one correct', 'Four options, two or three right.', 'more-than-one-correct'],
    'numerical' => ['Numerical', 'The answer is a number; no options.', 'numerical'],
    'passage'   => ['Passage', 'A passage with ' . AiGenerator::PASSAGE_SIZE . ' questions on it.', 'passage'],
    'table'     => ['With a table', 'One correct option, the data in a table.', 'table'],
    'mix'       => ['Mix', 'Every type in turn.', 'mixed-type'],
];
$gfTypePick = $gfRun && isset($gfTypes[(string)$gfRun['question_type']]) ? (string)$gfRun['question_type'] : 'single';
$gfFigureLines = [
    'auto'   => 'The AI adds a figure when a question needs one.',
    'always' => 'A question whose figure does not come out usable is dropped.',
    'none'   => 'Text only.',
];
$gfFigurePick = 'auto';
foreach ($gfRun ? array_keys(AiGenerator::FIGURE_CHOICES) : [] as $gfF) {
    if (AiGenerator::figureMode($gfF) === (int)$gfRun['allow_figures']) {
        $gfFigurePick = $gfF;
        break;
    }
}
$gfOff = !AiGenerator::enabled() || $gfUsed >= $gfLimit;
$gfLevelWords = static function (array $b): string {
    $parts = [];
    foreach (['easy', 'medium', 'hard'] as $lv) {
        $n = (int)($b[$lv] ?? 0);
        $parts[] = $n === 0 ? '<i class="is-gap">0 ' . $lv . '</i>' : $n . ' ' . $lv;
    }
    return implode(' · ', $parts);
};
?>
<form method="post" id="gen-form" class="gen-layout">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="start">

    <div class="gen-steps">
        <section class="panel gen-step" aria-labelledby="g-step1">
            <div class="panel-head gen-step-head"><span class="gen-step-no">1</span><span id="g-step1">Chapters and topics</span></div>
            <div class="panel-body">
                <div class="gen-find">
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
                    <div class="form-group gen-find-q">
                        <label class="form-label" for="g-ch-search">Find a chapter</label>
                        <input type="search" id="g-ch-search" class="form-control" placeholder="Type part of a chapter's name" autocomplete="off">
                    </div>
                </div>

                <div class="gen-pickers" id="g-pickers">
                    <div class="form-group">
                        <div class="gen-pick-head">
                            <span class="form-label" id="g-ch-label">Chapters</span>
                            <span class="gen-pick-count" id="g-ch-count" aria-live="polite"></span>
                        </div>
                        <div class="pick-list gen-pick" id="g-chapters" role="group" aria-labelledby="g-ch-label">
                            <?php foreach ($gfChapters as $gfC):
                                $gfB = $gfCounts[(int)$gfC['id']] ?? []; ?>
                                <label class="gen-ch" data-category="<?= e($gfC['category']) ?>" data-subject="<?= (int)$gfC['subject_id'] ?>">
                                    <input type="checkbox" name="chapter_ids[]" value="<?= (int)$gfC['id'] ?>" <?= in_array((int)$gfC['id'], $gfRunChapters, true) ? 'checked' : '' ?>>
                                    <span class="gen-ch-name"><?= e($gfC['name']) ?></span>
                                    <?php if (array_sum($gfB) === 0): ?>
                                        <span class="gen-levels is-empty">Nothing in the bank yet</span>
                                    <?php else: ?>
                                        <span class="gen-levels" title="Questions in the bank now"><?= $gfLevelWords($gfB) ?></span>
                                    <?php endif; ?>
                                </label>
                            <?php endforeach; ?>
                            <p class="pick-list-empty" id="g-ch-none" hidden>No chapter matches that.</p>
                        </div>
                        <p class="hint">Tick one or more. Beside each, the questions the bank already has; a level with none is marked in amber.</p>
                    </div>
                    <div class="form-group" id="g-tp-wrap" hidden>
                        <div class="gen-pick-head">
                            <span class="form-label" id="g-tp-label">Topics</span>
                            <span class="gen-pick-count" id="g-tp-count" aria-live="polite"></span>
                        </div>
                        <div class="pick-list gen-pick" id="g-topics" role="group" aria-labelledby="g-tp-label"></div>
                        <p class="hint">None ticked: a mix of every topic of these chapters. Topics are kept under <a href="topics.php">Question bank → Topics</a>.</p>
                    </div>
                </div>
            </div>
        </section>

        <section class="panel gen-step" aria-labelledby="g-step2">
            <div class="panel-head gen-step-head"><span class="gen-step-no">2</span><span id="g-step2">Level, type and how many</span></div>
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

                <div class="form-group">
                    <span class="form-label" id="g-type-label">Question type</span>
                    <div class="gen-cards gen-types" role="radiogroup" aria-labelledby="g-type-label" id="g-type">
                        <?php foreach ($gfTypes as $gfT => [$gfName, $gfLine, $gfWord]): ?>
                            <label class="gen-card">
                                <input type="radio" name="question_type" value="<?= e($gfT) ?>" data-sum="<?= e($gfWord) ?>" <?= $gfTypePick === $gfT ? 'checked' : '' ?>>
                                <span class="gen-card-box">
                                    <strong><?= e($gfName) ?></strong>
                                    <span><?= e($gfLine) ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="form-group gen-count-group">
                    <label class="form-label" for="g-count">How many questions</label>
                    <div class="gen-count">
                        <input type="number" id="g-count" name="count" class="form-control" min="1" max="<?= $gfMax ?>" value="10" required>
                        <?php foreach (array_values(array_unique(array_filter([5, 10, 20, $gfMax], static fn($n) => $n <= $gfMax))) as $gfQ): ?>
                            <button type="button" class="btn btn-sm gen-quick" data-count="<?= (int)$gfQ ?>"><?= (int)$gfQ ?></button>
                        <?php endforeach; ?>
                    </div>
                    <p class="hint">Up to <?= $gfMax ?> in one run. A passage counts as its <?= AiGenerator::PASSAGE_SIZE ?> questions.</p>
                </div>
            </div>
        </section>

        <details class="panel gen-step gen-more" <?= $gfFigurePick !== 'auto' ? 'open' : '' ?>>
            <summary class="panel-head gen-step-head"><span class="gen-step-no">3</span><span>More choices</span><span class="gen-optional">Optional</span></summary>
            <div class="panel-body">
                <div class="form-group">
                    <label class="form-label" for="g-extra">Extra instruction</label>
                    <input type="text" id="g-extra" name="extra" class="form-control" maxlength="500"
                           placeholder="For example: JEE Main style, or take g = 9.8">
                </div>
                <div class="form-group gen-last">
                    <span class="form-label" id="g-fig-label">Figures</span>
                    <div class="gen-cards gen-figs" role="radiogroup" aria-labelledby="g-fig-label" id="g-figures">
                        <?php foreach (AiGenerator::FIGURE_CHOICES as $gfF => $gfLabel): ?>
                            <label class="gen-card">
                                <input type="radio" name="figures" value="<?= e($gfF) ?>" <?= $gfFigurePick === $gfF ? 'checked' : '' ?>>
                                <span class="gen-card-box">
                                    <strong><?= e($gfLabel) ?></strong>
                                    <span><?= e($gfFigureLines[$gfF] ?? '') ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="hint">Figures are line drawings made by the AI. A wrong one can be drawn again on the review card.</p>
                </div>
            </div>
        </details>
    </div>

    <aside class="gen-aside">
        <div class="panel gen-summary">
            <div class="panel-head">Your run</div>
            <div class="panel-body">
                <p class="gen-sum-line" id="s-line" aria-live="polite">Tick at least one chapter.</p>
                <button type="submit" class="btn btn-primary gen-go" id="gen-submit" <?= $gfOff ? 'disabled' : '' ?>>Generate questions</button>
                <?php if (!$gfInPage): ?>
                    <div class="gen-today">
                        <div class="gen-today-row"><span>Today</span><span class="pill <?= $gfUsed >= $gfLimit ? 'pill-warn' : '' ?>" id="gen-today"><?= (int)$gfUsed ?> of <?= (int)$gfLimit ?></span></div>
                        <div class="ai-progress ai-progress-sm" aria-hidden="true"><div class="ai-progress-bar<?= $gfUsed >= $gfLimit ? ' is-full' : '' ?>" style="width: <?= $gfLimit > 0 ? min(100, (int)round(100 * $gfUsed / $gfLimit)) : 100 ?>%"></div></div>
                    </div>
                    <p class="hint gen-models">
                        Written by <b><?= e(Ai::PROVIDERS[$gfGp]['label']) ?></b> (<?= e($gfGm) ?>), checked by <b><?= e(Ai::PROVIDERS[$gfRp]['label']) ?></b> (<?= e($gfRm) ?>), one question at a time, each saved at once.
                        Nothing reaches students until it is approved.
                    </p>
                <?php elseif ($gfUsed >= $gfLimit): ?>
                    <p class="hint gen-models">Today's limit is used up. It starts again tomorrow.</p>
                <?php endif; ?>
            </div>
        </div>
    </aside>
</form>
<script>
(function () {
    // Chapters follow the exam, subject and search; topics follow the ticked
    // chapters; the sentence beside the form follows everything.
    var topics = <?= json_encode((object)$gfTopics, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var ticked = <?= json_encode($gfRunTopics) ?>;
    var form = document.getElementById('gen-form');
    var cat = document.getElementById('g-cat');
    var subject = document.getElementById('g-subject');
    var search = document.getElementById('g-ch-search');
    var chBox = document.getElementById('g-chapters');
    var tpBox = document.getElementById('g-topics');
    var tpWrap = document.getElementById('g-tp-wrap');
    var pickers = document.getElementById('g-pickers');
    var rows = Array.from(chBox.querySelectorAll('label'));
    var count = document.getElementById('g-count');
    function nameOf(row) { return row.querySelector('.gen-ch-name').textContent; }

    function inScope(row) {
        return row.getAttribute('data-category') === cat.value
            && (!subject || !subject.value || row.getAttribute('data-subject') === subject.value);
    }
    function filterChapters() {
        rows.forEach(function (row) {
            // A chapter of another exam or subject is never sent, so the form means what it shows.
            if (!inScope(row)) row.querySelector('input').checked = false;
        });
        applySearch();
        fillTopics();
    }
    // The search only hides rows; a ticked chapter stays ticked.
    function applySearch() {
        var q = search.value.trim().toLowerCase();
        var shown = 0;
        rows.forEach(function (row) {
            var ok = inScope(row) && (q === '' || nameOf(row).toLowerCase().indexOf(q) !== -1 || row.querySelector('input').checked);
            row.hidden = !ok;
            if (ok) shown++;
        });
        document.getElementById('g-ch-none').hidden = shown > 0;
    }
    function chosenRows() {
        return rows.filter(function (r) { return inScope(r) && r.querySelector('input').checked; });
    }
    // Topics show only once a chapter is ticked: before that there is nothing to choose.
    function fillTopics() {
        var keep = Array.from(tpBox.querySelectorAll('input:checked')).map(function (i) { return +i.value; }).concat(ticked);
        ticked = [];
        tpBox.innerHTML = '';
        var chosen = chosenRows();
        tpWrap.hidden = chosen.length === 0;
        pickers.classList.toggle('has-topics', chosen.length > 0);
        chosen.forEach(function (row) {
            var id = row.querySelector('input').value;
            var head = document.createElement('p');
            head.className = 'pick-list-group';
            head.textContent = nameOf(row);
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
    function picked(name) { return form.querySelector('input[name="' + name + '"]:checked'); }
    function summary() {
        var ch = chosenRows().map(nameOf);
        var tp = tpBox.querySelectorAll('input:checked').length;
        var level = picked('difficulty');
        var type = picked('question_type');
        var n = parseInt(count.value, 10) || 0;
        var line;
        if (!ch.length) {
            line = 'Tick at least one chapter.';
        } else {
            var chText = ch.length <= 2 ? ch.join(' and ') : ch.slice(0, 2).join(', ') + ' and ' + (ch.length - 2) + ' more';
            line = (n || '—') + ' ' + (type ? type.getAttribute('data-sum') : '') + (n === 1 ? ' question' : ' questions')
                + ', ' + (level ? (level.value === 'mix' ? 'mixed levels' : level.value) : 'level not chosen yet')
                + ', from ' + chText + (tp ? ' (' + tp + (tp === 1 ? ' topic)' : ' topics)') : '') + '.';
        }
        document.getElementById('s-line').textContent = line;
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
