<?php
/**
 * Super admin: the Email log. Every email the site sends: those that went
 * out, those waiting for the mail job, and those that failed with the
 * reason; one opens to its text. Also how the mail job (cron/mail.php)
 * is doing, so a job that stopped is seen here, not only in hPanel.
 *
 * Owner's request (Nov 2026). Reads and writes mail_queue only through
 * Notify. A sign-in code is never kept, so it shows only that one was sent.
 * Copies are deleted after Privacy::MAIL_DAYS (Retention).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

$me = Auth::user() ?? [];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $back = (string)($_POST['back'] ?? '');
    $back = preg_match('/^[a-z0-9=&_.:%@+-]*$/i', $back) ? $back : '';
    try {
        if ($action === 'retry') {
            flash(Notify::retry($id) ? 'Back in the queue. The mail job sends it within five minutes, or press Send waiting now.' : 'That email cannot be sent again.',
                'success');
        } elseif ($action === 'cancel') {
            flash(Notify::cancel($id, (string)($me['name'] ?? 'the super admin')) ? 'Cancelled. It will not be sent.' : 'That email was no longer waiting.', 'success');
        } elseif ($action === 'send_now') {
            $r = Notify::sendDue();
            flash($r['note'] ?? ($r['sent'] . ' sent, ' . $r['retry'] . ' to retry, ' . $r['failed'] . ' failed.'), 'success');
        }
        redirect('super/mail_log.php' . ($back !== '' ? '?' . $back : ''));
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$status = in_array($_GET['status'] ?? '', ['waiting', 'sent', 'failed'], true) ? (string)$_GET['status'] : '';
$f = [
    'status' => $status,
    'kind'   => isset(Notify::KINDS[$_GET['kind'] ?? '']) ? (string)$_GET['kind'] : '',
    'q'      => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80),
    'from'   => (string)($_GET['from'] ?? ''),
    'to'     => (string)($_GET['to'] ?? ''),
];
$page = max(1, (int)($_GET['page'] ?? 1));
$per = 50;
$log = Notify::log($f, $page, $per);
$pages = max(1, (int)ceil($log['total'] / $per));
$ns = Notify::status();
$cron = Notify::cronStatus();
$counts = [];
foreach (['' => '', 'waiting' => 'waiting', 'sent' => 'sent', 'failed' => 'failed'] as $k => $s) {
    $counts[$k] = Notify::log(['status' => $s] + $f, 1, 1)['total'];
}
$view = isset($_GET['view']) ? Notify::one((int)$_GET['view']) : null;
$mailCron = '/usr/bin/php ' . str_replace('\\', '/', (string)realpath(APP_ROOT)) . '/cron/mail.php';

/** This page's address with some query values changed. */
$here = static function (array $change = []) use ($f): string {
    $q = array_filter($change + ['status' => $f['status'], 'kind' => $f['kind'], 'q' => $f['q'], 'from' => $f['from'], 'to' => $f['to']],
        static fn($v) => $v !== null && $v !== '');
    return 'mail_log.php' . ($q ? '?' . http_build_query($q) : '');
};
$backQuery = (string)parse_url($here(['page' => $page > 1 ? $page : null]), PHP_URL_QUERY);
$ago = static function (?string $at): string {
    if (!$at) {
        return 'never';
    }
    $s = max(0, time() - (int)strtotime($at));
    return match (true) {
        $s < 90    => 'just now',
        $s < 3600  => round($s / 60) . ' min ago',
        $s < 86400 => ($h = (int)round($s / 3600)) . ($h === 1 ? ' hour ago' : ' hours ago'),
        default    => ($d = (int)round($s / 86400)) . ($d === 1 ? ' day ago' : ' days ago'),
    };
};
$statusPill = static function (array $r): array {
    return match (true) {
        $r['status'] === 'sent'                         => ['Sent', 'pill-ok'],
        $r['status'] === 'failed'                       => ['Failed', 'pill-danger'],
        (int)$r['tries'] > 0                            => ['Waiting to retry', 'pill-warn'],
        default                                         => ['Waiting', 'pill-live'],
    };
};
$kindLabel = static fn(string $k): string => Notify::KINDS[$k]['label'] ?? $k;
$cronText = [
    'never'   => ['Has never run', 'pill-danger'],
    'ok'      => ['Running', 'pill-ok'],
    'late'    => ['Not finished for a while', 'pill-warn'],
    'failing' => ['Failing', 'pill-danger'],
][$cron['state']];

$pageTitle = 'Email log';
$area      = AREA_SUPER;
$navKey    = 'super-mail-log';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';
?>
<?= pp_assets() ?>
<style>
    .ml-to { font-family: var(--font-mono); font-size: 13px; overflow-wrap: anywhere; }
    .ml-sub { display: block; font-size: 12px; color: var(--text-muted); }
    .ml-err { display: block; margin-top: 4px; font-size: 12px; color: var(--state-danger); overflow-wrap: anywhere; max-width: 360px; }
    .ml-table td:first-child, .ml-table .pill { white-space: nowrap; }
    .ml-subject { max-width: 340px; overflow-wrap: anywhere; }
    .ml-filters { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: flex-end; padding: var(--space-4) var(--space-5); border-bottom: 1px solid var(--border); }
    .ml-filters .form-group { margin: 0; }
    .ml-filters .form-label { font-size: 12px; margin-bottom: 4px; }
    .ml-filters .form-control { width: auto; min-width: 140px; }
    .ml-empty { padding: var(--space-6) var(--space-5); text-align: center; color: var(--text-muted); }
    .ml-job { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 6px var(--space-4); margin: 0; font-size: 14px; }
    .ml-job dt { color: var(--text-muted); }
    .ml-job dd { margin: 0; overflow-wrap: anywhere; }
    .ml-code { margin: var(--space-2) 0 0; padding: var(--space-3); border-radius: var(--radius); background: var(--surface-sunken); font-family: var(--font-mono); font-size: 12px; white-space: pre-wrap; overflow-wrap: anywhere; }
    .ml-body { max-height: 50vh; overflow: auto; margin: 0; padding: var(--space-3); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-sunken); font-size: 13px; white-space: pre-wrap; overflow-wrap: anywhere; }
    .ml-html { width: 100%; height: 320px; border: 1px solid var(--border); border-radius: var(--radius); background: var(--figure-paper); }
    .ml-meta { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 4px var(--space-3); margin: 0 0 var(--space-3); font-size: 13px; }
    .ml-meta dt { color: var(--text-muted); }
    .ml-meta dd { margin: 0; overflow-wrap: anywhere; }
    .ps-fig.is-full { border-color: var(--state-danger); }
    @media (max-width: 640px) {
        .ml-filters .form-control { min-width: 0; width: 100%; }
        .ml-filters .form-group { flex: 1 1 140px; }
    }
</style>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="ui-head">
    <div>
        <h1>Email log</h1>
        <p>Every email the site sends: sent, waiting for the mail job, or failed with the reason. Copies are kept for <?= Privacy::MAIL_DAYS ?> days.</p>
    </div>
    <div class="ui-head-actions">
        <form method="post" action="mail_log.php" style="margin: 0;">
            <?= csrf_field() ?><input type="hidden" name="action" value="send_now"><input type="hidden" name="back" value="<?= e($backQuery) ?>">
            <button type="submit" class="ui-btn ui-btn-sm"<?= $ns['queued'] ? '' : ' disabled' ?>>Send waiting now</button>
        </form>
    </div>
</div>

<div class="ps-figs">
    <div class="ps-fig<?= $ns['queued'] && $cron['state'] !== 'ok' ? ' is-full' : '' ?>"><b><?= number_format($ns['queued']) ?></b><span>Waiting to be sent</span></div>
    <div class="ps-fig"><b><?= number_format($ns['sent24']) ?></b><span>Sent, last 24 hours</span></div>
    <div class="ps-fig<?= $ns['failed'] ? ' is-full' : '' ?>"><b><?= number_format($ns['failed']) ?></b><span>Failed, last 7 days</span></div>
    <div class="ps-fig<?= $cron['state'] !== 'ok' ? ' is-full' : '' ?>"><b><?= e($cronText[0]) ?></b><span>Mail job, last finished <?= e($ago($cron['done'])) ?></span></div>
</div>

<?php if (StaffLogin::mailIsFileOnly()): ?>
    <div class="notice notice-warn">Emails are not leaving this server: <a href="<?= e(url('super/signin.php')) ?>">Sign-in & email</a> is set to write them to logs/mail-outbox. "Sent" below means written there. Choose SMTP for them to reach inboxes.</div>
<?php endif; ?>

<?php if ($cron['state'] !== 'ok'): ?>
    <div class="ui-card" style="margin-bottom: var(--space-5);">
        <div class="ui-card-header"><div><h2 class="ui-card-title">Mail job <span class="pill <?= e($cronText[1]) ?>"><?= e($cronText[0]) ?></span></h2>
            <p class="ui-card-desc"><?= match ($cron['state']) {
                'never'   => 'cron/mail.php has not run on this server yet, so queued emails are not going out. Add it in hPanel: Advanced, Cron Jobs, every 5 minutes.',
                'failing' => 'The last run stopped with an error. Until it is fixed, queued emails are not going out.',
                default   => 'It has not finished in the last 15 minutes. Check the cron job in hPanel, and its View Output.',
            } ?></p></div></div>
        <div class="ui-card-content">
            <dl class="ml-job">
                <dt>Last started</dt><dd><?= $cron['started'] ? e(fmt_datetime($cron['started'])) . ' (' . e($ago($cron['started'])) . ')' : 'Never' ?></dd>
                <dt>Last finished</dt><dd><?= $cron['done'] ? e(fmt_datetime($cron['done'])) . ' (' . e($ago($cron['done'])) . ')' : 'Never' ?></dd>
                <?php if ($cron['error']): ?><dt>Last error</dt><dd><span class="ml-err" style="margin: 0;"><?= e($cron['error']) ?></span><span class="ml-sub"><?= e(fmt_datetime($cron['error_at'])) ?></span></dd><?php endif; ?>
            </dl>
            <p class="hint" style="margin: var(--space-3) 0 0;">The command, every 5 minutes (<code>*/5 * * * *</code>):</p>
            <pre class="ml-code"><?= e($mailCron) ?></pre>
        </div>
    </div>
<?php endif; ?>

<nav class="ui-tabs-list" aria-label="Status">
    <?php foreach (['' => 'All', 'waiting' => 'Waiting', 'sent' => 'Sent', 'failed' => 'Failed'] as $sk => $sl): ?>
        <a class="ui-tab" href="<?= e($here(['status' => $sk, 'page' => null])) ?>" aria-selected="<?= $status === $sk ? 'true' : 'false' ?>"><?= e($sl) ?>&nbsp;<span class="ml-sub" style="display: inline;"><?= number_format($counts[$sk]) ?></span></a>
    <?php endforeach; ?>
</nav>

<div class="panel">
    <form method="get" action="mail_log.php" class="ml-filters">
        <?php if ($status !== ''): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
        <div class="form-group">
            <label class="form-label" for="f-kind">Kind</label>
            <select id="f-kind" name="kind" class="form-control">
                <option value="">Every kind</option>
                <?php foreach (Notify::KINDS as $kk => $kv): ?>
                    <option value="<?= e($kk) ?>"<?= $f['kind'] === $kk ? ' selected' : '' ?>><?= e($kv['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group"><label class="form-label" for="f-q">Address or subject</label><input type="search" id="f-q" name="q" class="form-control" value="<?= e($f['q']) ?>" placeholder="Any"></div>
        <div class="form-group"><label class="form-label" for="f-from">From</label><input type="date" id="f-from" name="from" class="form-control" value="<?= e($f['from']) ?>"></div>
        <div class="form-group"><label class="form-label" for="f-to">To</label><input type="date" id="f-to" name="to" class="form-control" value="<?= e($f['to']) ?>"></div>
        <button type="submit" class="btn">Show</button>
        <?php if ($f['kind'] !== '' || $f['q'] !== '' || $f['from'] !== '' || $f['to'] !== ''): ?>
            <a class="btn" href="<?= e($here(['kind' => null, 'q' => null, 'from' => null, 'to' => null, 'page' => null])) ?>">Clear</a>
        <?php endif; ?>
    </form>

    <?php if (!$log['rows']): ?>
        <div class="ml-empty">No emails here.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table ml-table">
                <thead><tr><th>When</th><th>To</th><th>What</th><th>Subject</th><th>Status</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($log['rows'] as $r): [$sl, $sc] = $statusPill($r); ?>
                    <tr>
                        <td><?= e(date('d M Y', (int)strtotime((string)$r['created_at']))) ?><span class="ml-sub"><?= e(date('h:i A', (int)strtotime((string)$r['created_at']))) ?></span></td>
                        <td class="ml-to"><?= e((string)$r['to_email']) ?></td>
                        <td><?= e($kindLabel((string)$r['kind'])) ?><span class="ml-sub"><?= $r['via'] === 'direct' ? 'Sent at once' : 'By the mail job' ?></span></td>
                        <td class="ml-subject"><?= e((string)$r['subject']) ?></td>
                        <td>
                            <span class="pill <?= e($sc) ?>"><?= e($sl) ?></span>
                            <?php if ($r['status'] === 'sent' && $r['sent_at']): ?><span class="ml-sub"><?= e(date('d M, h:i A', (int)strtotime((string)$r['sent_at']))) ?></span><?php endif; ?>
                            <?php if ($r['status'] === 'queued' && (int)$r['tries'] > 0): ?><span class="ml-sub">Try <?= (int)$r['tries'] + 1 ?> of <?= Notify::MAX_TRIES ?>, after <?= e(date('h:i A', (int)strtotime((string)$r['send_after']))) ?></span><?php endif; ?>
                            <?php if ($r['last_error']): ?><span class="ml-err"><?= e((string)$r['last_error']) ?></span><?php endif; ?>
                        </td>
                        <td class="actions">
                            <a class="btn btn-sm" href="<?= e($here(['view' => (int)$r['id'], 'page' => $page > 1 ? $page : null])) ?>">View</a>
                            <?php if ($r['status'] === 'failed' && !in_array($r['kind'], Notify::NOT_RESENDABLE, true)): ?>
                                <form method="post" action="mail_log.php" style="display: inline;"><?= csrf_field() ?><input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= e($backQuery) ?>"><button type="submit" class="btn btn-sm">Send again</button></form>
                            <?php elseif ($r['status'] === 'queued'): ?>
                                <form method="post" action="mail_log.php" style="display: inline;"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= e($backQuery) ?>"><button type="submit" class="btn btn-sm btn-danger">Cancel</button></form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1): ?>
            <div class="pager">
                <?php if ($page > 1): ?><a class="btn btn-sm" href="<?= e($here(['page' => $page - 1 > 1 ? $page - 1 : null])) ?>">&lsaquo; Previous</a><?php endif;
                $prev = null;
                foreach (page_window($page, $pages) as $p):
                    if ($prev !== null && $p > $prev + 1): ?><span class="pager-gap">…</span><?php endif; ?>
                    <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="<?= e($here(['page' => $p > 1 ? $p : null])) ?>"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
                <?php $prev = $p; endforeach;
                if ($page < $pages): ?><a class="btn btn-sm" href="<?= e($here(['page' => $page + 1])) ?>">Next &rsaquo;</a><?php endif; ?>
                <span class="pager-count">Page <?= $page ?> of <?= $pages ?> · <?= number_format($log['total']) ?> <?= $log['total'] === 1 ? 'email' : 'emails' ?></span>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
<p class="hint">Sign-in codes go out at once and only the fact is kept here, never the code. Copies, sent or not, are deleted after <?= Privacy::MAIL_DAYS ?> days, as the Privacy Policy says.</p>

<?php if ($view): [$vl, $vc] = $statusPill($view); ?>
    <?= pp_open('view', (string)$view['subject'], $kindLabel((string)$view['kind']), true) ?>
    <div class="pp-body">
        <dl class="ml-meta">
            <dt>To</dt><dd class="ml-to"><?= e((string)$view['to_email']) ?></dd>
            <dt>Made</dt><dd><?= e(fmt_datetime($view['created_at'])) ?> · <?= $view['via'] === 'direct' ? 'sent at once' : 'by the mail job' ?></dd>
            <dt>Status</dt><dd><span class="pill <?= e($vc) ?>"><?= e($vl) ?></span><?= $view['sent_at'] ? ' ' . e(fmt_datetime($view['sent_at'])) : '' ?><?= (int)$view['tries'] ? ' · ' . (int)$view['tries'] . ' ' . ((int)$view['tries'] === 1 ? 'try' : 'tries') : '' ?></dd>
            <?php if ($view['last_error']): ?><dt>Error</dt><dd><span class="ml-err" style="margin: 0;"><?= e((string)$view['last_error']) ?></span></dd><?php endif; ?>
        </dl>
        <pre class="ml-body"><?= e((string)$view['body_text']) ?></pre>
        <?php if (!empty($view['body_html'])): ?>
            <details style="margin-top: var(--space-3);">
                <summary>As the email looks</summary>
                <?php // Our own HTML, still shown sandboxed: no script, no form, no link that navigates this page. ?>
                <iframe class="ml-html" sandbox="" srcdoc="<?= e((string)$view['body_html']) ?>" title="The email as sent"></iframe>
            </details>
        <?php endif; ?>
    </div>
    <div class="pp-foot"><?= pp_cancel('Close') ?></div>
    <?= pp_close() ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
