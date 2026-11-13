<?php
/**
 * The daily revision set (lib/DailySet.php): ten questions, each answered,
 * marked and explained at once. Before today's set starts, what it will
 * hold; while it runs, one question at a time; once done, today's summary.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/mistake_chips.php';

Student::requireStudent();
$sid = Student::id();
$me  = $_SESSION['student'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        DailySet::start($me + ['id' => $sid]);
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
    }
    redirect('student/daily.php');
}

Attempt::expireStale();
$open    = $sid !== null && DailySet::available();
$attempt = $open ? DailySet::today($sid) : null;
$plan    = $open && !$attempt ? DailySet::plan($sid) : null;

$questions = $passages = $reveals = [];
if ($attempt) {
    $questions = Attempt::questions((int)$attempt['id']);
    $passages  = Attempt::passages($questions);
    // Questions already answered come with what was right: their answers are locked.
    $answers = Attempt::answers((int)$attempt['id'], true);
    foreach ($questions as $q) {
        $given = $answers[(int)$q['id']]['answer_value'] ?? null;
        if ($given !== null && $given !== '') {
            $full = DailySet::question((int)$attempt['id'], (int)$q['id']);
            if ($full) {
                $reveals[(int)$q['id']] = DailySet::reveal($attempt, $full, (string)$given);
            }
        }
    }
}
$done = $attempt && $attempt['status'] !== 'in_progress';
$week = $sid !== null && $open ? DailySet::week($sid) : [];
$streak = $sid !== null && $open ? DailySet::streak($sid) : 0;

/** The options a question offers as buttons: number => html. */
function daily_options(array $q): array
{
    $out = [];
    for ($o = 1; $o <= 6; $o++) {
        $text = trim((string)($q["option$o"] ?? ''));
        $img  = (int)$q['options_in_figure'] === 1 ? null : ($q["option{$o}_image"] ?? null);
        if ((int)$q['options_in_figure'] === 1) {
            if ($o <= 4) {
                $out[$o] = '';
            }
            continue;
        }
        if ($text === '' && !$img) {
            continue;
        }
        $out[$o] = $img ? '<img src="' . e(image_url($img)) . '" alt="Option ' . e(option_letter($o)) . '">' : rich($text);
    }
    return $out;
}

ob_start(); ?>
<?= $attempt ? mistake_chips_script() : '' ?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/student-daily.css')) ?>">
<?php
student_shell_start('Daily revision', 'daily', ['head' => ob_get_clean()]);
?>
<main class="s-main daily">
    <div class="s-head">
        <h1>Daily revision</h1>
        <p>Ten questions a day from your own mistakes and weaker chapters, each marked at once with its solution.</p>
    </div>
    <?php if (!$open): ?>
        <div class="s-card s-empty">
            <p class="s-muted">
                <?= $sid === null
                    ? 'Ten questions a day, each answered and explained at once, for students with an account.'
                    : 'The daily revision set is not open on your account.' ?>
            </p>
            <?php if ($sid === null): ?>
                <a class="s-btn" href="<?= e(url('student/login.php')) ?>">Sign in</a>
            <?php elseif (($me['type'] ?? '') === Student::TYPE_USER && Plans::all(true)): ?>
                <a class="s-btn" href="<?= e(url('student/plans.php')) ?>">See plans</a>
            <?php endif; ?>
        </div>
    <?php else: ?>
    <div class="s-cols">
    <div class="s-grid">

    <?php if (!$attempt): ?>
        <section class="dl-hero">
            <div>
                <div class="dl-eyebrow">Today's revision</div>
                <h2><?= Attempt::DAILY_SIZE ?> questions, answers as you go</h2>
                <p>Pick an answer and you see at once whether it is right, with the full solution. About 15 minutes, no clock. It does not count as one of your tests.</p>
                <form method="post">
                    <?= csrf_field() ?>
                    <button type="submit" class="s-btn dl-go">Start today's set</button>
                </form>
            </div>
            <ul class="dl-what">
                <li><b><?= (int)$plan['mistakes'] ?></b><span><?= $plan['mistakes'] === 1 ? 'question' : 'questions' ?> you got wrong before</span></li>
                <li><b><?= max(0, Attempt::DAILY_SIZE - (int)$plan['mistakes']) ?></b><span><?= $plan['weak'] ? 'from ' . e(implode(', ', $plan['weak'])) : 'from across ' . e(Exams::label((string)$plan['exam'])) ?></span></li>
            </ul>
        </section>

    <?php elseif (!$done): ?>
        <div class="dl-bar">
            <div>
                <div class="dl-eyebrow">Today's revision</div>
                <div class="dl-count" id="dl-count"></div>
            </div>
            <ol class="dl-dots" id="dl-dots" aria-label="Questions">
                <?php foreach ($questions as $i => $q): $r = $reveals[(int)$q['id']] ?? null; ?>
                    <li><button type="button" data-go="<?= $i ?>" class="<?= $r ? ($r['result'] === 'correct' ? 'ok' : ($r['result'] === 'partial' ? 'part' : 'bad')) : '' ?>" aria-label="Question <?= $i + 1 ?>"><?= $i + 1 ?></button></li>
                <?php endforeach; ?>
            </ol>
        </div>

        <div id="dl-cards">
            <?php foreach ($questions as $i => $q):
                $qid = (int)$q['id'];
                $type = (string)$q['question_type']; ?>
                <article class="s-card dl-q" data-i="<?= $i ?>" data-q="<?= $qid ?>" data-type="<?= e($type) ?>" hidden>
                    <div class="dl-meta"><?= e((string)($q['chapter_name'] ?? '')) ?> · <?= e(QUESTION_TYPES[$type] ?? $type) ?><?= $type === 'multiple' ? ' · one or more' : '' ?></div>
                    <?php if (!empty($q['passage_id']) && isset($passages[(int)$q['passage_id']])): $p = $passages[(int)$q['passage_id']]; ?>
                        <div class="dl-passage"><div class="s-label">Passage</div><div><?= rich($p['content']) ?></div>
                            <?php if (!empty($p['image'])): ?><img class="dl-fig" src="<?= e(image_url($p['image'])) ?>" alt="Passage figure"><?php endif; ?></div>
                    <?php endif; ?>
                    <div class="dl-text"><?= rich($q['question']) ?></div>
                    <?php if ($q['image']): ?><img class="dl-fig" src="<?= e(image_url($q['image'])) ?>" alt="Figure"><?php endif; ?>

                    <?php if ($type === 'numerical'): ?>
                        <label class="dl-num">
                            <span>Your answer</span>
                            <input type="text" inputmode="decimal" class="s-input" autocomplete="off" maxlength="20" data-num>
                        </label>
                    <?php else: ?>
                        <?php if ((int)$q['options_in_figure'] === 1): ?><p class="s-small">The choices are labelled inside the figure.</p><?php endif; ?>
                        <div class="dl-opts" role="<?= $type === 'multiple' ? 'group' : 'radiogroup' ?>">
                            <?php foreach (daily_options($q) as $o => $html): ?>
                                <button type="button" class="dl-opt" data-o="<?= $o ?>" aria-pressed="false">
                                    <span class="dl-letter"><?= e(option_letter($o)) ?></span><span class="dl-otext"><?= $html ?></span>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <div class="dl-acts">
                        <button type="button" class="s-btn" data-check disabled>Check answer</button>
                    </div>
                    <div class="dl-reveal" aria-live="polite" hidden></div>
                    <div class="dl-nav">
                        <button type="button" class="s-btn quiet sm" data-prev <?= $i === 0 ? 'disabled' : '' ?>>&lsaquo; Previous</button>
                        <button type="button" class="s-btn sm" data-next><?= $i === count($questions) - 1 ? 'Finish' : 'Next &rsaquo;' ?></button>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

        <script>
            (function () {
                const ATTEMPT = <?= (int)$attempt['id'] ?>;
                const CSRF = <?= json_encode(csrf_token()) ?>;
                // Only questions already answered: their answers are locked.
                const REVEALS = <?= json_encode((object)$reveals, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                const cards = Array.from(document.querySelectorAll('.dl-q'));
                const dots = Array.from(document.querySelectorAll('#dl-dots button'));
                const count = document.getElementById('dl-count');
                let at = 0, shownAt = Date.now();
                const LABEL = { correct: 'Correct', partial: 'Partly right', wrong: 'Not right', unattempted: 'Not answered' };
                const letter = n => String.fromCharCode(96 + n);

                function maths(el) {
                    if (window.renderMathInElement) {
                        window.renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '\\[', right: '\\]', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false });
                    }
                }
                function answered() { return Object.keys(REVEALS).length; }
                function show(i) {
                    at = Math.max(0, Math.min(cards.length - 1, i));
                    cards.forEach((c, j) => { c.hidden = j !== at; });
                    dots.forEach((d, j) => d.toggleAttribute('aria-current', j === at));
                    count.textContent = 'Question ' + (at + 1) + ' of ' + cards.length + ' · ' + answered() + ' answered';
                    shownAt = Date.now();
                    cards[at].scrollIntoView({ block: 'nearest' });
                }
                function current(card) {
                    if (card.dataset.type === 'numerical') return card.querySelector('[data-num]').value.trim();
                    return Array.from(card.querySelectorAll('.dl-opt[aria-pressed="true"]')).map(b => b.dataset.o).join(',');
                }
                function paint(card, r) {
                    card.classList.add('is-done');
                    card.querySelectorAll('.dl-opt').forEach(b => {
                        b.disabled = true;
                        const o = parseInt(b.dataset.o, 10);
                        const mine = r.answer.split(',').map(Number).includes(o);
                        b.setAttribute('aria-pressed', String(mine));
                        if (r.key.includes(o)) b.classList.add('is-right');
                        else if (mine) b.classList.add('is-wrong');
                    });
                    const num = card.querySelector('[data-num]');
                    if (num) { num.value = r.answer; num.disabled = true; }
                    card.querySelector('[data-check]').hidden = true;
                    const box = card.querySelector('.dl-reveal');
                    box.hidden = false;
                    box.className = 'dl-reveal ' + (r.result === 'correct' ? 'ok' : (r.result === 'partial' ? 'part' : 'bad'));
                    box.innerHTML = '';
                    const head = document.createElement('div');
                    head.className = 'dl-verdict';
                    const b = document.createElement('b');
                    b.textContent = LABEL[r.result] || r.result;
                    const s = document.createElement('span');
                    s.textContent = r.numerical !== null ? 'Answer: ' + r.numerical : 'Answer: ' + r.key.map(n => '(' + letter(n) + ')').join(', ');
                    head.append(b, s);
                    box.append(head);
                    if (r.solution || r.solution_image) {
                        const sol = document.createElement('div');
                        sol.className = 'dl-sol';
                        const lab = document.createElement('div');
                        lab.className = 's-label';
                        lab.textContent = 'Solution';
                        sol.append(lab);
                        if (r.solution) {
                            // Built on the server by rich(), which escapes and allow-lists it.
                            const body = document.createElement('div');
                            body.innerHTML = r.solution;
                            sol.append(body);
                        }
                        if (r.solution_image) {
                            const img = document.createElement('img');
                            img.src = r.solution_image;
                            img.alt = 'Solution figure';
                            img.className = 'dl-fig';
                            sol.append(img);
                        }
                        box.append(sol);
                        maths(sol);
                    }
                    if ((r.result === 'wrong' || r.result === 'partial') && window.MistakeType) {
                        box.append(window.MistakeType.box(ATTEMPT, card.dataset.q, CSRF, r.mistake_type || null));
                    }
                    const dot = dots[cards.indexOf(card)];
                    dot.className = r.result === 'correct' ? 'ok' : (r.result === 'partial' ? 'part' : 'bad');
                }

                cards.forEach(card => {
                    const check = card.querySelector('[data-check]');
                    const multi = card.dataset.type === 'multiple';
                    card.querySelectorAll('.dl-opt').forEach(b => b.addEventListener('click', () => {
                        if (!multi) card.querySelectorAll('.dl-opt').forEach(x => x.setAttribute('aria-pressed', 'false'));
                        b.setAttribute('aria-pressed', String(multi ? b.getAttribute('aria-pressed') !== 'true' : true));
                        check.disabled = current(card) === '';
                    }));
                    const num = card.querySelector('[data-num]');
                    if (num) num.addEventListener('input', () => { check.disabled = num.value.trim() === ''; });
                    check.addEventListener('click', () => {
                        const fd = new FormData();
                        fd.append('_csrf', CSRF);
                        fd.append('attempt', ATTEMPT);
                        fd.append('q', card.dataset.q);
                        fd.append('a', current(card));
                        fd.append('t', Math.round((Date.now() - shownAt) / 1000));
                        check.disabled = true;
                        check.textContent = 'Checking…';
                        fetch('daily_answer.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                            .then(r => r.json())
                            .catch(() => ({ ok: false, error: 'Could not reach the server. Check your connection and try again.' }))
                            .then(r => {
                                check.textContent = 'Check answer';
                                if (!r.ok) {
                                    check.disabled = false;
                                    const box = card.querySelector('.dl-reveal');
                                    box.hidden = false;
                                    box.className = 'dl-reveal bad';
                                    box.textContent = r.error;
                                    return;
                                }
                                REVEALS[card.dataset.q] = r;
                                paint(card, r);
                                show(at);
                                if (r.done) {
                                    const nx = card.querySelector('[data-next]');
                                    nx.textContent = 'See today\'s summary';
                                    nx.dataset.finish = '1';
                                }
                            });
                    });
                    card.querySelector('[data-prev]').addEventListener('click', () => show(at - 1));
                    card.querySelector('[data-next]').addEventListener('click', e => {
                        if (e.currentTarget.dataset.finish || answered() === cards.length) { location.reload(); return; }
                        // The next one not answered yet, else simply the next.
                        const next = cards.findIndex((c, j) => j > at && !REVEALS[c.dataset.q]);
                        const first = cards.findIndex(c => !REVEALS[c.dataset.q]);
                        show(next !== -1 ? next : (first !== -1 ? first : at + 1));
                    });
                });
                dots.forEach(d => d.addEventListener('click', () => show(parseInt(d.dataset.go, 10))));

                window.addEventListener('load', () => {
                    cards.forEach(c => { if (REVEALS[c.dataset.q]) paint(c, REVEALS[c.dataset.q]); maths(c); });
                    const first = cards.findIndex(c => !REVEALS[c.dataset.q]);
                    show(first === -1 ? 0 : first);
                });
                show(0);
            })();
        </script>

    <?php else:
        $right = (int)$attempt['correct_count'];
        $total = (int)$attempt['total_questions']; ?>
        <section class="dl-hero is-done">
            <div>
                <div class="dl-eyebrow">Today's revision · done</div>
                <h2><?= $right ?> of <?= $total ?> right</h2>
                <p><?= $right === $total ? 'Every one right. A new set is ready tomorrow.' : 'The ones you missed come back in a later set. A new set is ready tomorrow.' ?></p>
                <form method="post" action="open_attempt.php" class="inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int)$attempt['id'] ?>">
                    <button type="submit" class="s-btn dl-go">Review with solutions</button>
                </form>
            </div>
            <ul class="dl-what">
                <li><b><?= (int)$attempt['correct_count'] ?></b><span>right</span></li>
                <li><b><?= (int)$attempt['wrong_count'] + (int)$attempt['partial_count'] ?></b><span>to revise again</span></li>
            </ul>
        </section>
    <?php endif; ?>
    </div>

    <aside class="s-side">
        <section class="s-card dl-week" aria-label="This week">
            <div class="dl-week-head"><span class="s-label">This week</span>
                <span class="dl-streak"><b><?= $streak ?></b> day<?= $streak === 1 ? '' : 's' ?> in a row</span></div>
            <ol>
                <?php foreach ($week as $d => $ok): ?>
                    <li class="<?= $ok ? 'ok' : '' ?><?= $d === date('Y-m-d') ? ' today' : '' ?>"><span><?= e(date('D', strtotime($d))) ?></span><i aria-label="<?= $ok ? 'done' : 'not done' ?>"><?= $ok ? '✓' : '' ?></i></li>
                <?php endforeach; ?>
            </ol>
            <p class="s-small dl-week-note"><?= $streak > 0 ? 'Keep it going: finish today\'s set to add a day.' : 'Finish a set to start a streak.' ?></p>
        </section>
        <section class="s-card dl-how" aria-label="How it works">
            <span class="s-label">How it works</span>
            <ol>
                <li>Up to five questions you got wrong before, oldest first.</li>
                <li>The rest from your weaker chapters.</li>
                <li>Pick an answer: it is marked at once, with the full solution.</li>
                <li>Missed ones come back in a later set. A new set is ready each day.</li>
            </ol>
        </section>
    </aside>
    </div>
    <?php endif; ?>
</main>
<?php student_shell_end(); ?>
