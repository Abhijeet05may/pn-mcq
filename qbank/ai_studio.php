<?php
/**
 * AI question studio: the generator's form, and below it each question
 * as it is written, ready to correct and add to the bank on the spot.
 *
 * The run is the same as on ai_generate.php, stepped through
 * ai_generate_step.php. Drafts still live in ai_gen_questions; "Add to
 * bank" goes through AiGenerator::approve() like the review page, so
 * nothing reaches `questions` any other way.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
$staffId = (int)(Auth::user()['id'] ?? 0);

/** A draft with the names its card shows. */
function studio_draft(int $id): ?array
{
    return Db::one('SELECT g.*, c.name AS chapter_name, t.name AS topic_name FROM ai_gen_questions g
                      JOIN chapters c ON c.id = g.chapter_id LEFT JOIN topics t ON t.id = g.topic_id WHERE g.id = ?', [$id]);
}

function studio_card(int $id): string
{
    $studioDraft = studio_draft($id);
    if (!$studioDraft) {
        return '';
    }
    ob_start();
    require __DIR__ . '/../includes/ai_studio_card.php';
    return (string)ob_get_clean();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    header('Content-Type: application/json');
    $reply = static function (array $b): never { echo json_encode($b, JSON_UNESCAPED_UNICODE); exit; };
    $id = (int)($_POST['id'] ?? 0);
    @set_time_limit(120);
    try {
        switch ((string)($_POST['action'] ?? '')) {
            case 'start':
                $run = AiGenerator::startRun([
                    'chapter_ids' => (array)($_POST['chapter_ids'] ?? []),
                    'topic_ids'   => (array)($_POST['topic_ids'] ?? []),
                    'type'        => (string)($_POST['question_type'] ?? ''),
                    'level'       => (string)($_POST['difficulty'] ?? ''),
                    'count'       => (int)($_POST['count'] ?? 0),
                    'extra'       => (string)($_POST['extra'] ?? ''),
                    'figures'     => (string)($_POST['figures'] ?? (!empty($_POST['allow_figures']) ? 'auto' : 'none')),
                ], $staffId);
                $reply(['ok' => true, 'run' => $run, 'next' => AiGenerator::nextAction($run)]);
            case 'list':
                // Light enough to ask after every step; cards are fetched only when they change.
                $reply(['ok' => true, 'drafts' => Db::all(
                    'SELECT id, status, review_status FROM ai_gen_questions WHERE run_id = ? ORDER BY id', [(int)($_POST['run'] ?? 0)])]);
            case 'card':
                $reply(['ok' => true, 'html' => studio_card($id)]);
            case 'save':
                AiGenerator::saveEdit($id, $_POST);
                $reply(['ok' => true, 'html' => studio_card($id), 'message' => 'Saved and checked again.']);
            case 'approve':
                // An edited card is stored as it stands first; the reviewer is
                // not asked again, since a person has just read it.
                if (!empty($_POST['edited'])) {
                    AiGenerator::saveEdit($id, $_POST, false);
                }
                $qid = AiGenerator::approve($id, $staffId);
                $reply(['ok' => true, 'html' => studio_card($id), 'question' => $qid]);
            case 'reject':
                AiGenerator::reject($id, $staffId);
                $reply(['ok' => true, 'html' => studio_card($id)]);
        }
        $reply(['ok' => false, 'error' => 'Unknown request.']);
    } catch (RuntimeException $e) {
        $reply(['ok' => false, 'error' => $e->getMessage()]);
    }
}

$runId = (int)($_GET['run'] ?? 0);
$run = $runId ? AiGenerator::run($runId) : null;
$runDrafts = $run ? array_map('intval', array_column(Db::all('SELECT id FROM ai_gen_questions WHERE run_id = ? ORDER BY id DESC', [$runId]), 'id')) : [];

$pageTitle = 'AI question studio';
$area      = AREA_QBANK;
$navKey    = 'ai-studio';
require __DIR__ . '/../includes/header.php';
?>

<?php if (!AiGenerator::enabled()): ?>
    <div class="notice notice-info">The question generator is switched off. The super admin turns it on under Super admin → AI helpers.</div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/ai_gen_form.php'; ?>

<div class="panel" id="studio-run" <?= $run ? '' : 'hidden' ?>>
    <div class="panel-head panel-head-split">
        <span id="studio-title"><?= $run ? 'Run #' . (int)$run['id'] . ' · ' . e(AiGenerator::runLabel($run)) : '' ?></span>
        <span class="pill" id="studio-status"><?= $run ? e($run['status']) : '' ?></span>
    </div>
    <div class="panel-body">
        <div class="ai-progress" aria-hidden="true"><div class="ai-progress-bar" id="studio-bar" style="width: 0%"></div></div>
        <p id="studio-text" class="hint" style="margin: var(--space-3) 0;"></p>
        <div id="studio-msg" class="notice notice-error" hidden></div>
        <div id="studio-activity" hidden style="margin-bottom: var(--space-3);"></div>
        <div style="display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: center;">
            <button type="button" class="btn" id="studio-cancel" hidden>Stop writing</button>
            <button type="button" class="btn btn-primary" id="studio-continue" hidden>Continue</button>
            <button type="button" class="btn" id="studio-bulk">Add every question both models agree on</button>
            <span class="hint" id="studio-bulk-msg" aria-live="polite"></span>
        </div>
    </div>
</div>

<div id="studio-cards">
    <?php foreach ($runDrafts as $did): ?>
        <?= studio_card($did) ?>
    <?php endforeach; ?>
</div>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/rich-text.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/ai-activity.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/ai-studio.js')) ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    AiStudio({
        run: <?= $run ? (int)$run['id'] : 0 ?>,
        running: <?= $run && $run['status'] === 'running' ? 'true' : 'false' ?>,
        next: <?= json_encode($run ? AiGenerator::nextAction((int)$run['id']) : null, JSON_HEX_TAG | JSON_HEX_AMP) ?>
    });
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
