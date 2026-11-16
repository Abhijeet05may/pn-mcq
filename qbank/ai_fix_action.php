<?php
/**
 * Accept, reject, revert and verify AI fixes. Plain form posts that go
 * back to the page they came from.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('ai_fixer');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('qbank/ai_fixed.php');
}
csrf_check();

$staffId = (int)(Auth::user()['id'] ?? 0);
$id = (int)($_POST['id'] ?? 0);
parse_str((string)($_POST['return'] ?? ''), $back);
$back = array_intersect_key($back, array_flip(['tab', 'chapter_id', 'type', 'field', 'confidence', 'run', 'date', 'page', 'one', 'after', 'fix']));
$return = 'qbank/ai_fixed.php' . ($back ? '?' . http_build_query($back) : '');

try {
    switch ((string)($_POST['action'] ?? '')) {
        case 'accept':
            AiFixer::apply($id, $staffId, 'accepted');
            flash('Fix applied. The earlier version is in the question\'s History.');
            break;

        case 'accept_proposal':
            AiFixer::apply($id, $staffId, 'edited', AiFixer::proposalFields(Db::one('SELECT proposal FROM ai_fixes WHERE id = ?', [$id]) ?: []));
            flash('Proposal written into the question. The earlier version is in its History.');
            break;

        case 'reject':
            AiFixer::reject($id, $staffId);
            flash('Rejected. The question is unchanged.');
            break;

        case 'accept_key':
            AiFixer::applyKey($id, $staffId);
            flash('The answer key now has the AI\'s answer. The earlier key is in the question\'s History. Papers already sat keep their marks.');
            break;

        case 'use_figure':
            AiFixer::useFigure($id, $staffId);
            flash('The new figure is in the question. The old one is still there until you remove it.');
            break;

        case 'remove_old_figure':
            AiFixer::removeOldFigure($id, $staffId);
            flash('The old figure is taken out of the question. It is still in the question\'s History.');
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
                if (!$fix || !AiFixer::bulkAcceptable($fix)) {
                    $skipped[] = '#' . $fid;
                    continue;
                }
                try {
                    AiFixer::apply($fid, $staffId, 'accepted');
                    $done++;
                } catch (RuntimeException $e) {
                    $skipped[] = '#' . $fid . ' (' . error_text($e) . ')';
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
    flash(error_text($e), 'error');
}
redirect($return);
