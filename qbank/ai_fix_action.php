<?php
/**
 * Accept, reject, revert and verify AI fixes. Plain form posts that go
 * back to the page they came from.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('qbank/ai_fixed.php');
}
csrf_check();

$staffId = (int)(Auth::user()['id'] ?? 0);
$id = (int)($_POST['id'] ?? 0);
parse_str((string)($_POST['return'] ?? ''), $back);
$back = array_intersect_key($back, array_flip(['tab', 'chapter_id', 'type', 'field', 'confidence', 'run', 'date', 'page']));
$return = 'qbank/ai_fixed.php' . ($back ? '?' . http_build_query($back) : '');

try {
    switch ((string)($_POST['action'] ?? '')) {
        case 'accept':
            AiFixer::apply($id, $staffId, 'accepted');
            flash('Fix applied. The earlier version is in the question\'s History.');
            break;

        case 'accept_proposal':
            $p = json_decode((string)Db::value('SELECT proposal FROM ai_fixes WHERE id = ?', [$id]), true) ?: [];
            $fields = array_filter(['question' => $p['question'] ?? null, 'solution' => $p['solution'] ?? null], 'is_string');
            AiFixer::apply($id, $staffId, 'edited', $fields);
            flash('Proposal written into the question. The earlier version is in its History.');
            break;

        case 'reject':
            AiFixer::reject($id, $staffId);
            flash('Rejected. The question is unchanged.');
            break;

        case 'verify':
            AiFixer::verify($id, $staffId);
            flash('Marked as checked.');
            break;

        case 'revert':
            AiFixer::revert($id, $staffId);
            flash('Reverted: the question is back as it was before the fix.');
            break;

        case 'bulk_accept':
            $done = 0;
            $skipped = [];
            foreach (array_map('intval', (array)($_POST['ids'] ?? [])) as $fid) {
                $fix = Db::one('SELECT * FROM ai_fixes WHERE id = ?', [$fid]);
                $types = array_filter(explode(',', (string)($fix['fix_types'] ?? '')));
                // Safe fixes only; anything flagged or incomplete needs reading.
                if (!$fix || $fix['status'] !== 'pending' || !$fix['fixed'] || $fix['proposal'] || array_diff($types, AiFixer::SAFE)) {
                    $skipped[] = '#' . $fid;
                    continue;
                }
                try {
                    AiFixer::apply($fid, $staffId, 'accepted');
                    $done++;
                } catch (RuntimeException $e) {
                    $skipped[] = '#' . $fid . ' (' . $e->getMessage() . ')';
                }
            }
            flash($done . ' applied.' . ($skipped ? ' Not applied: ' . implode(', ', $skipped) . '.' : ''), $skipped ? 'warn' : 'success');
            break;

        case 'bulk_verify':
            $n = 0;
            foreach (array_map('intval', (array)($_POST['ids'] ?? [])) as $fid) {
                AiFixer::verify($fid, $staffId);
                $n++;
            }
            flash($n . ' marked as checked.');
            break;

        default:
            flash('Unknown action.', 'error');
    }
} catch (RuntimeException $e) {
    flash($e->getMessage(), 'error');
}
redirect($return);
