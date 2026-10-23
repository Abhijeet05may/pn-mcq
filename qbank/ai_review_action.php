<?php
/**
 * Approve, reject, bulk-approve, re-check and audit AI drafts. Plain
 * form posts that go back to the review page they came from.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('qbank/ai_review.php');
}
csrf_check();

$staffId = (int)(Auth::user()['id'] ?? 0);
$id = (int)($_POST['id'] ?? 0);

// Back to the same tab, filters and page. Only the query string is
// taken from the form, never a path.
parse_str((string)($_POST['return'] ?? ''), $back);
$back = array_intersect_key($back, array_flip(['tab', 'chapter_id', 'difficulty', 'question_type', 'run', 'review_status', 'page']));
$return = 'qbank/ai_review.php' . ($back ? '?' . http_build_query($back) : '');

@set_time_limit(120);

try {
    switch ((string)($_POST['action'] ?? '')) {
        case 'approve':
            $qid = AiGenerator::approve($id, $staffId);
            flash('Approved. It is question #' . $qid . (AiGenerator::approvedActive() ? ' and students can get it now.' : ', hidden from students until you show it.'));
            break;

        case 'reject':
            AiGenerator::reject($id, $staffId);
            flash('Rejected. It stays on record so the generator does not write it again.');
            break;

        case 'bulk_approve':
            $done = 0;
            $skipped = [];
            foreach (array_map('intval', (array)($_POST['ids'] ?? [])) as $gid) {
                $g = Db::one('SELECT * FROM ai_gen_questions WHERE id = ?', [$gid]);
                // Only what the page offered for bulk approval: checked by
                // both models, no figure, nothing flagged.
                if (!$g || !AiGenerator::bulkApprovable($g)) {
                    $skipped[] = '#' . $gid;
                    continue;
                }
                try {
                    AiGenerator::approve($gid, $staffId);
                    $done++;
                } catch (RuntimeException $e) {
                    $skipped[] = '#' . $gid . ' (' . $e->getMessage() . ')';
                }
            }
            flash($done . ' approved.' . ($skipped ? ' Not approved: ' . implode(', ', $skipped) . '.' : ''), $skipped ? 'warn' : 'success');
            break;

        case 'rereview':
            if (!Db::value("SELECT 1 FROM ai_gen_questions WHERE id = ? AND status IN ('draft','needs_attention')", [$id])) {
                throw new RuntimeException('Only a draft can be checked again.');
            }
            Db::update('ai_gen_questions', ['review_status' => 'pending'], 'id = ?', [$id]);
            AiGenerator::review($id);
            flash('Checked again by the reviewer.');
            break;

        case 'audit':
            AiGenerator::audit($id, ($_POST['result'] ?? '') === 'ok', $staffId);
            flash(($_POST['result'] ?? '') === 'ok' ? 'Marked correct.' : 'Marked wrong. The question has been hidden from students.');
            break;

        default:
            flash('Unknown action.', 'error');
    }
} catch (RuntimeException $e) {
    flash($e->getMessage(), 'error');
}
redirect($return);
