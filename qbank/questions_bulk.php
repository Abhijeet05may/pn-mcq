<?php

/**
 * One action on many questions at once, from the questions list.
 *
 * Every action here can also be done one question at a time from the
 * editor; this exists because doing it twelve times in a row is how an
 * afternoon goes.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('qbank/questions.php');
}
csrf_check();

/** A page of the list is fifty rows; this is room for a few, not for a script. */
const BULK_MAX = 500;

// Back to the list as it was filtered. Only the list's own filter
// names are carried, so this can never become a redirect elsewhere.
parse_str((string)($_POST['return'] ?? ''), $back);
$back = array_intersect_key(
    $back,
    array_flip(['q', 'chapter_id', 'topic', 'verified', 'category', 'type', 'difficulty', 'visible', 'problem', 'source', 'import', 'results', 'sort', 'dir', 'page'])
);
$back = array_filter($back, static fn($v): bool => is_scalar($v) && (string)$v !== '');
// The AI questions page is the same list; go back to whichever it was.
$listUrl = (($_POST['list'] ?? '') === 'ai' ? 'qbank/ai_questions.php' : 'qbank/questions.php') . ($back ? '?' . http_build_query($back) : '');

$ids = array_values(array_unique(array_filter(
    array_map('intval', (array)($_POST['ids'] ?? [])),
    static fn(int $id): bool => $id > 0
)));
$action = (string)($_POST['action'] ?? '');

// A whole import, more than a page of ticks: the ids come from the database.
if ($action === 'show_import') {
    StaffAccess::guard('bank.edit');
    try {
        $r = ImportBatch::show((int)($_POST['import'] ?? 0));
        flash($r['shown'] . ' question' . ($r['shown'] === 1 ? '' : 's') . ' now shown to students.'
            . ($r['held'] ? ' ' . $r['held'] . ' stay hidden: a figure is missing or a checker sent them back.' : ''));
    } catch (Exception $e) {
        flash(error_text($e), 'error');
    }
    redirect($listUrl);
}

if ($ids === []) {
    flash('Tick at least one question first.', 'error');
    redirect($listUrl);
}
if (count($ids) > BULK_MAX) {
    flash('That is more than ' . BULK_MAX . ' questions at once. Do it in smaller groups.', 'error');
    redirect($listUrl);
}

$in = implode(',', array_fill(0, count($ids), '?'));
$s  = static fn(int $n): string => $n === 1 ? '' : 's';

// Each question as it was, so the change can be undone from its History.
if (in_array($action, ['hide', 'show', 'easy', 'medium', 'hard', 'move'], true)) {
    StaffAccess::guard('bank.edit');
    Question::snapshotMany($ids, 'list: ' . $action);
}

switch ($action) {
    case 'hide':
    case 'show':
        $n = Db::run(
            "UPDATE questions SET is_active = ? WHERE id IN ($in)",
            array_merge([$action === 'show' ? 1 : 0], $ids)
        )->rowCount();
        flash($action === 'show'
            ? "$n question{$s($n)} now shown to students."
            : "$n question{$s($n)} hidden from students.");
        break;

    case 'easy':
    case 'medium':
    case 'hard':
        $n = Db::run(
            "UPDATE questions SET difficulty = ? WHERE id IN ($in)",
            array_merge([$action], $ids)
        )->rowCount();
        flash("$n question{$s($n)} set to $action.");
        break;

    case 'move':
        $chapter = Chapter::find((int)($_POST['chapter_id'] ?? 0));
        if (!$chapter) {
            flash('Choose the chapter to move them to.', 'error');
            break;
        }
        // The category goes with the chapter. A question left carrying
        // its old one is skipped by every paper drawn from the new
        // chapter, which looks exactly like the move not having worked.
        $n = Db::run(
            "UPDATE questions SET chapter_id = ?, category = ?" . (Question::topicReady() ? ', topic_id = NULL' : '') . " WHERE id IN ($in)",
            array_merge([(int)$chapter['id'], $chapter['category']], $ids)
        )->rowCount();
        // A topic belongs to the old chapter, so it comes off (migration 061).
        flash("$n question{$s($n)} moved to {$chapter['name']}.");
        break;

    case 'topic':
        // One topic of the chapter on the ticked questions of that chapter; each kept in its History.
        StaffAccess::guard('bank.edit');
        $raw = (string)($_POST['topic_id'] ?? '');
        try {
            if ($raw === '') {
                throw new InvalidArgumentException('Choose the topic.');
            }
            $n = Question::setTopic($ids, $raw === 'none' ? null : (int)$raw, 'list: topic');
            flash($raw === 'none' ? "Topic taken off $n question{$s($n)}." : "$n question{$s($n)} put on the topic. Questions of another chapter are left as they were.");
        } catch (InvalidArgumentException $e) {
            flash($e->getMessage(), 'error');
        }
        break;

    case 'delete':
        StaffAccess::guard('bank.delete');
        $by     = Auth::user()['name'] ?? null;
        $moved  = 0;
        $served = 0;
        foreach ($ids as $id) {
            try {
                if (Question::find($id)) {
                    Question::delete($id, $by);
                    $moved++;
                }
            } catch (PDOException $e) {
                // A database fault is not "used in a paper"; PDOException
                // is a RuntimeException, so it has to be let through first.
                throw $e;
            } catch (RuntimeException $e) {
                // Used in somebody's paper: it stays, and is counted.
                $served++;
            }
        }
        $msg = "$moved question{$s($moved)} moved to the recycle bin.";
        if ($served > 0) {
            $msg .= " $served could not go because " . ($served === 1 ? 'it has' : 'they have')
                . ' been used in a test. Hide ' . ($served === 1 ? 'it' : 'them') . ' instead.';
        }
        flash($msg, $served > 0 ? 'warn' : 'success');
        break;

    case 'aifix':
        // The ticked questions wait in the session for the AI checker page,
        // which shows the count and cost and takes the teacher's note.
        Features::guard('ai_fixer');
        StaffAccess::guard('ai.checker');
        if (count($ids) > AiFixer::SELECT_MAX) {
            flash('The AI can take at most ' . AiFixer::SELECT_MAX . ' questions at once; ' . count($ids) . ' are ticked.', 'error');
            break;
        }
        $_SESSION['aifix_pick'] = ['ids' => $ids, 'return' => $listUrl];
        redirect('qbank/ai_fix_run.php?pick=1');

    default:
        flash('Choose what to do with the selected questions.', 'error');
}

redirect($listUrl);
