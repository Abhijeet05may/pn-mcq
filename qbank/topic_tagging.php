<?php
/**
 * Putting the bank's questions on their topics (migration 061): one
 * chapter at a time, the questions with no topic yet, twenty at a time.
 * A person chooses each topic; "Suggest with AI" only fills the choices
 * (Topic::sortQuestions()), and nothing changes until Save.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);

const TAG_PAGE = 20;
$errors = [];
$ready = Question::topicReady();
$chapterId = (int)($_REQUEST['chapter_id'] ?? 0);
$canAi = AiGenerator::enabled();
$self = 'qbank/topic_tagging.php' . ($chapterId ? '?chapter_id=' . $chapterId : '');
$topics = $ready && $chapterId ? Topic::forChapter($chapterId) : [];
$topicIds = array_map('intval', array_column($topics, 'id'));

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST' && $topics) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'suggest' && $canAi) {
            $ids = array_map('intval', (array)($_POST['shown'] ?? []));
            $got = Topic::sortQuestions($chapterId, $ids);
            $_SESSION['topic_ai'][$chapterId] = array_replace($_SESSION['topic_ai'][$chapterId] ?? [], $got);
            $named = count(array_filter($got, static fn($t) => $t !== null));
            flash("The AI suggested a topic for $named of " . count($ids) . ' questions. Check each one, then press Save.');
            redirect($self);
        }
        if ($action === 'save') {
            $byTopic = [];
            foreach ((array)($_POST['topic'] ?? []) as $qid => $tid) {
                $tid = (int)$tid;
                if ($tid > 0 && in_array($tid, $topicIds, true)) {
                    $byTopic[$tid][] = (int)$qid;
                }
            }
            $n = 0;
            foreach ($byTopic as $tid => $qids) {
                $n += Question::setTopic($qids, $tid, 'topic tagging');
            }
            unset($_SESSION['topic_ai'][$chapterId]);
            flash("$n question" . ($n === 1 ? '' : 's') . ' put on their topics.');
            redirect($self);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$chapters = $ready ? Db::all('SELECT c.id, c.name, c.category, c.subject_id, s.name AS subject_name,
                                     (SELECT COUNT(*) FROM topics t WHERE t.chapter_id = c.id) AS topics,
                                     (SELECT COUNT(*) FROM questions q WHERE q.chapter_id = c.id AND q.topic_id IS NULL AND ' . Question::bankSql('q') . ') AS untagged
                                FROM chapters c LEFT JOIN subjects s ON s.id = c.subject_id
                               ORDER BY COALESCE(s.sort_order, 9999), s.name, c.category, c.sort_order, c.name') : [];
require_once __DIR__ . '/../includes/chapter_options.php';

$rows = [];
$left = 0;
if ($topics) {
    $where = 'q.chapter_id = ? AND q.topic_id IS NULL AND ' . Question::bankSql('q');
    $left = (int)Db::value("SELECT COUNT(*) FROM questions q WHERE $where", [$chapterId]);
    $rows = Db::all("SELECT q.id, q.question, q.question_type, q.difficulty, q.image FROM questions q WHERE $where ORDER BY q.id LIMIT " . TAG_PAGE, [$chapterId]);
}
$ai = $_SESSION['topic_ai'][$chapterId] ?? [];
$chapter = $chapterId ? Db::one('SELECT id, name, category FROM chapters WHERE id = ?', [$chapterId]) : null;

$pageTitle = 'Tag topics';
$area      = AREA_QBANK;
$navKey    = 'topic-tagging';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if (!$ready): ?>
    <div class="notice notice-error">Run the database update first: questions have no topic column yet (migration 061).</div>
<?php else: ?>
    <div class="panel">
        <div class="panel-head">Choose a chapter</div>
        <div class="panel-body">
            <form method="get" action="topic_tagging.php" class="field-row" style="align-items: end;">
                <div class="form-group grow-2" style="margin-bottom: 0;">
                    <label class="form-label" for="tt-ch">Chapter</label>
                    <select id="tt-ch" name="chapter_id" class="form-control" onchange="this.form.submit()">
                        <option value="">Choose a chapter</option>
                        <?php $cat = null; foreach ($chapters as $c):
                            if (chapter_group($c) !== $cat): ?><?= $cat !== null ? '</optgroup>' : '' ?><optgroup label="<?= e(chapter_group($c)) ?>"><?php $cat = chapter_group($c); endif; ?>
                            <option value="<?= (int)$c['id'] ?>" <?= $chapterId === (int)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?> · <?= (int)$c['untagged'] ?> without a topic<?= (int)$c['topics'] === 0 ? ' · no topics yet' : '' ?></option>
                        <?php endforeach; ?><?= $cat !== null ? '</optgroup>' : '' ?>
                    </select>
                </div>
                <noscript><button type="submit" class="btn">Show</button></noscript>
            </form>
        </div>
    </div>

    <?php if ($chapter && !$topics): ?>
        <div class="panel"><div class="panel-body">
            <span class="cell-sub"><?= e((string)$chapter['name']) ?> has no topics yet.</span>
            <a class="btn btn-sm" href="<?= e(url('qbank/topics.php?chapter_id=' . $chapterId)) ?>">Add its topics</a>
        </div></div>
    <?php elseif ($topics): ?>
        <div class="panel" id="tag">
            <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;">
                <span><?= e((string)$chapter['name']) ?> · <?= $left ?> question<?= $left === 1 ? '' : 's' ?> without a topic</span>
                <a class="btn btn-sm" href="<?= e(url('qbank/questions.php?chapter_id=' . $chapterId . '&topic=none')) ?>">See them in Questions</a>
            </div>
            <?php if (!$rows): ?>
                <div class="panel-body"><span class="cell-sub">Every question of this chapter has a topic.</span></div>
            <?php else: ?>
                <?php if ($canAi): ?>
                    <div class="panel-body" style="padding-bottom: 0;">
                        <form method="post" action="topic_tagging.php?chapter_id=<?= $chapterId ?>" class="inline-form">
                            <?= csrf_field() ?><input type="hidden" name="action" value="suggest"><input type="hidden" name="chapter_id" value="<?= $chapterId ?>">
                            <?php foreach ($rows as $r): ?><input type="hidden" name="shown[]" value="<?= (int)$r['id'] ?>"><?php endforeach; ?>
                            <button type="submit" class="btn">Suggest with AI</button>
                            <span class="cell-sub">Fills in the topics below for you to check. Nothing is saved until you press Save.</span>
                        </form>
                    </div>
                <?php endif; ?>
                <form method="post" action="topic_tagging.php?chapter_id=<?= $chapterId ?>">
                    <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="chapter_id" value="<?= $chapterId ?>">
                    <ol class="tt-list tt-math">
                        <?php foreach ($rows as $r):
                            $qid = (int)$r['id'];
                            $pick = array_key_exists($qid, $ai) ? $ai[$qid] : null; ?>
                            <li class="tt-row">
                                <div class="tt-text">
                                    <span class="cell-sub">#<?= $qid ?> · <?= e((string)$r['question_type']) ?> · <?= e((string)$r['difficulty']) ?></span>
                                    <div><?= rich(mb_strimwidth(RichText::plain((string)$r['question']), 0, 500, '…'), true) ?></div>
                                </div>
                                <div class="tt-pick">
                                    <select name="topic[<?= $qid ?>]" class="form-control" aria-label="Topic of question <?= $qid ?>">
                                        <option value="">— Leave without a topic —</option>
                                        <?php foreach ($topics as $t): ?><option value="<?= (int)$t['id'] ?>" <?= $pick === (int)$t['id'] ? 'selected' : '' ?>><?= e((string)$t['name']) ?></option><?php endforeach; ?>
                                    </select>
                                    <?php if (array_key_exists($qid, $ai)): ?><span class="cell-sub"><?= $pick !== null ? 'Suggested by the AI' : 'The AI found no topic that fits' ?></span><?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                    <div class="panel-body" style="padding-top: 0;">
                        <button type="submit" class="btn btn-primary">Save these topics</button>
                        <span class="cell-sub">Questions left without a topic stay in the list; the next ones come up after saving.</span>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>

<style>
    .tt-list { margin: 0; padding: 0 16px; list-style: none; }
    .tt-row { display: grid; grid-template-columns: minmax(0, 1fr) 260px; gap: 12px; align-items: start; padding: 10px 0; border-bottom: 1px solid var(--border); }
    .tt-row:last-child { border-bottom: 0; }
    .tt-pick .cell-sub { display: block; margin-top: 2px; }
    @media (max-width: 760px) { .tt-row { grid-template-columns: 1fr; } }
</style>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
    document.querySelectorAll('.tt-math').forEach(function (el) {
        if (window.renderMathInElement) renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}, {left: '\\[', right: '\\]', display: true}], throwOnError: false });
    });
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
