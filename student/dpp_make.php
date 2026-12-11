<?php
/**
 * A student's own DPP being made (2.8.0, lib/OwnDpp.php). POST action=start
 * (the form on student/dpp.php?tab=new) begins the draft in the session; the
 * page then steps it with assets/js/own-dpp.js, one model call per request
 * (action=step, JSON); when it is ready the paper is started and the
 * student goes straight to the test screen. Cancel throws the draft away.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';

Student::requireStudent();
$sid = (int)Student::id();
$action = (string)($_POST['action'] ?? '');

if ($action === 'step') {
    header('Content-Type: application/json');
    $reply = static function (array $body): never {
        echo json_encode($body, JSON_UNESCAPED_UNICODE);
        exit;
    };
    if (!hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
        $reply(['ok' => false, 'error' => 'Please reload the page and try again.']);
    }
    if (!OwnDpp::offered($sid ?: null)) {
        $reply(['ok' => false, 'error' => 'Making your own DPP is not available.', 'go' => url('student/dpp.php')]);
    }
    @set_time_limit(120);
    try {
        $p = OwnDpp::step(['id' => $sid] + ($_SESSION['student'] ?? []));
        if ($p['done'] && $p['attempt_id']) {
            // Straight into the paper, as start.php does.
            $_SESSION['attempt_id'] = (int)$p['attempt_id'];
            $p['go'] = url('student/quiz.php');
        } elseif ($p['done']) {
            flash((string)$p['error'], 'error');
            $p['go'] = url('student/dpp.php?tab=new');
        }
        $reply(['ok' => true] + $p);
    } catch (InvalidArgumentException $e) {
        $reply(['ok' => false, 'error' => $e->getMessage(), 'go' => url('student/dpp.php?tab=new')]);
    } catch (Throwable $e) {
        error_log('Own DPP step failed: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        $reply(['ok' => false, 'error' => 'This step failed. It tries again.']);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if ($action === 'start') {
        try {
            OwnDpp::start($sid, $_POST);
            redirect('student/dpp_make.php');
        } catch (InvalidArgumentException $e) {
            flash($e->getMessage(), 'error');
            redirect('student/dpp.php?tab=new' . (isset($_POST['course']) ? '&course=' . rawurlencode((string)$_POST['course']) : ''));
        }
    }
    if ($action === 'cancel') {
        OwnDpp::cancel();
        flash('Stopped. Nothing was kept.');
        redirect('student/dpp.php?tab=new');
    }
    redirect('student/dpp.php');
}

$d = $sid ? OwnDpp::draft($sid) : null;
if (!$d) {
    redirect('student/dpp.php?tab=' . ($sid && OwnDpp::offered($sid) ? 'mine' : 'teacher'));
}
$p = OwnDpp::progress($d);

ob_start(); ?>
<style>
    .od-bar { height: 10px; border-radius: 999px; background: var(--s-sunken); border: 1px solid var(--s-line-soft); overflow: hidden; }
    .od-bar span { display: block; height: 100%; background: var(--s-primary); transition: width .3s ease; }
    .od-wait { display: grid; gap: 12px; }
    .od-wait .s-muted { margin: 0; }
    .od-err { margin: 0; color: var(--s-danger); }
</style>
<?php
student_shell_start('Making your DPP', 'dpp', ['head' => ob_get_clean()]);
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>Making your DPP</h1>
        <p><?= e((string)$d['chapter_name']) ?><?= $d['topic_name'] ? ' · ' . e((string)$d['topic_name']) : '' ?> · <?= (int)$d['want_count'] ?> questions · <?= e(Dpp::LEVELS[(string)$d['level']] ?? '') ?></p>
    </div>
    <section class="s-card od-wait" id="od-wait" data-endpoint="<?= e(url('student/dpp_make.php')) ?>" data-csrf="<?= e(csrf_token()) ?>">
        <b id="od-label"><?= e($p['label']) ?></b>
        <div class="od-bar" role="progressbar" aria-labelledby="od-label" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int)$p['percent'] ?>"><span id="od-fill" style="width: <?= (int)$p['percent'] ?>%"></span></div>
        <p class="s-muted">Keep this page open. The AI writes each question and a second AI solves it; only the ones both agree on are kept. Your DPP opens by itself when it is ready.</p>
        <p class="od-err" id="od-err" <?= $p['error'] ? '' : 'hidden' ?>><?= e((string)$p['error']) ?></p>
        <noscript><p class="od-err">This page needs JavaScript to make the DPP.</p></noscript>
        <form method="post" action="<?= e(url('student/dpp_make.php')) ?>" onsubmit="return confirm('Stop making this DPP? It still counts for today.');">
            <?= csrf_field() ?><input type="hidden" name="action" value="cancel">
            <button type="submit" class="s-btn quiet">Stop</button>
        </form>
    </section>
</main>
<script src="<?= e(asset_url('assets/js/own-dpp.js')) ?>"></script>
<?php student_shell_end(); ?>
