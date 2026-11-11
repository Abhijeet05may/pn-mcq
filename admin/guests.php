<?php

/**
 * Guest students: everyone who sat a test without an account, with a way
 * to block them or to remove their details.
 *
 * Admin only: the list is names, phone numbers and emails. Every action
 * names a guest by key and the details are read again from the database
 * (lib/Guest.php); nothing a form sends is trusted as a phone or email.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $key = (string)($_POST['key'] ?? '');

    try {
        if ($action === 'block') {
            Guest::block($key, mb_substr((string)(Auth::user()['name'] ?? ''), 0, 60));
            flash('Guest blocked. They cannot start a test with that phone number or email.', 'success');
        } elseif ($action === 'unblock') {
            Guest::unblockGuest($key);
            flash('Block lifted.', 'success');
        } elseif ($action === 'unblock_id') {
            Guest::unblock((int)($_POST['id'] ?? 0));
            flash('Block lifted.', 'success');
        } elseif ($action === 'forget') {
            $n = Guest::forget($key);
            flash($n > 0
                ? 'Details removed from ' . $n . ' test' . ($n === 1 ? '' : 's') . '. The marks are kept under "' . Guest::FORGOTTEN_NAME . '".'
                : 'Nothing to remove: that guest was not found.', $n > 0 ? 'success' : 'warn');
        }
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'error');
    }

    $back = $_POST['back'] ?? '';
    redirect('admin/guests.php' . (is_string($back) && str_starts_with($back, '?') ? $back : ''));
}

$tab = ($_GET['tab'] ?? '') === 'blocked' ? 'blocked' : 'guests';
$qSearch = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 50;

$list = $tab === 'guests' ? Guest::list($qSearch, $limit, ($page - 1) * $limit) : ['rows' => [], 'total' => 0];
$totalPages = max(1, (int)ceil($list['total'] / $limit));
$blocks = $tab === 'blocked' ? Guest::blocks() : [];
$blockCount = Guest::blockCount();

$back = ($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '';

$pageTitle = 'Guests';
$area      = AREA_ADMIN;
$navKey    = 'guests';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
    <div class="panel-body">
        <div class="tab-row">
            <a class="btn <?= $tab === 'guests' ? 'btn-primary' : '' ?>" href="guests.php">Guests</a>
            <a class="btn <?= $tab === 'blocked' ? 'btn-primary' : '' ?>" href="guests.php?tab=blocked">Blocked (<?= $blockCount ?>)</a>
        </div>

        <?php if ($tab === 'guests'): ?>
            <form method="get" action="guests.php" class="filter-bar">
                <div class="form-group">
                    <label class="form-label" for="f-q">Search</label>
                    <input type="text" name="q" id="f-q" class="form-control" value="<?= e($qSearch) ?>" placeholder="Name, phone or email">
                </div>
                <div class="filter-actions">
                    <button type="submit" class="btn btn-primary">Filter</button>
                    <a href="guests.php" class="btn">Clear</a>
                </div>
            </form>
        <?php else: ?>
            <p class="hint" style="margin: 0;">
                A blocked phone number or email cannot start a test as a guest. A guest who types neither is not recognised,
                so for a firm stop use student accounts with sign-in required.
            </p>
        <?php endif; ?>
    </div>
</div>

<?php if ($tab === 'guests'): ?>
    <div class="panel">
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Guest</th>
                        <th class="num">Tests</th>
                        <th>Last test</th>
                        <th>Status</th>
                        <th class="actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($list['rows'] === []): ?>
                        <tr>
                            <td colspan="5">
                                <div class="empty-state">
                                    <strong>No guests found</strong>
                                    <?= $qSearch === '' ? 'Nobody has taken a test without an account yet.' : 'Nothing matches this search.' ?>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($list['rows'] as $g):
                            $canBlock = strlen(Pattern::phoneKey($g['phone'])) === 10 || trim((string)$g['email']) !== '';
                            $find = $g['phone'] ?: ($g['email'] ?: $g['name']);
                        ?>
                            <tr>
                                <td>
                                    <div class="cell-main"><?= e($g['name']) ?></div>
                                    <div class="cell-sub"><?= e($g['phone'] ?: '—') ?> · <?= e($g['email'] ?: '—') ?></div>
                                </td>
                                <td class="num">
                                    <a href="<?= e(url('admin/attempts.php?q=' . rawurlencode((string)$find))) ?>"><?= (int)$g['tests'] ?></a>
                                </td>
                                <td><?= e(fmt_datetime($g['last_test'])) ?></td>
                                <td>
                                    <?php if ($g['blocked']): ?>
                                        <span class="pill pill-warn">Blocked</span>
                                    <?php else: ?>
                                        <span class="pill">Can take tests</span>
                                    <?php endif; ?>
                                </td>
                                <td class="actions">
                                    <div class="actions-wrap">
                                        <?php if ($g['blocked']): ?>
                                            <form method="post" action="guests.php" class="inline-form">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="unblock">
                                                <input type="hidden" name="key" value="<?= e($g['gkey']) ?>">
                                                <input type="hidden" name="back" value="<?= e($back) ?>">
                                                <button type="submit" class="btn btn-sm">Unblock</button>
                                            </form>
                                        <?php elseif ($canBlock): ?>
                                            <form method="post" action="guests.php" class="inline-form"
                                                  onsubmit="return confirm('Block this guest? They will not be able to start a test with this phone number or email.');">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="block">
                                                <input type="hidden" name="key" value="<?= e($g['gkey']) ?>">
                                                <input type="hidden" name="back" value="<?= e($back) ?>">
                                                <button type="submit" class="btn btn-sm btn-warning">Block</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="hint" title="Only a name was given, so there is nothing to block by">No phone or email</span>
                                        <?php endif; ?>
                                        <form method="post" action="guests.php" class="inline-form"
                                              onsubmit="return confirm('Remove this guest\'s name, phone number and email from all <?= (int)$g['tests'] ?> of their tests? The marks stay, under &quot;<?= e(Guest::FORGOTTEN_NAME) ?>&quot;. This cannot be undone.');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="forget">
                                            <input type="hidden" name="key" value="<?= e($g['gkey']) ?>">
                                            <input type="hidden" name="back" value="<?= e($back) ?>">
                                            <button type="submit" class="btn btn-sm btn-danger">Delete details</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="pager">
                <?php
                $prev = null;
                foreach (page_window($page, $totalPages) as $p):
                    if ($prev !== null && $p > $prev + 1): ?>
                        <span class="pager-gap">…</span>
                    <?php endif;
                    $qs = $_GET;
                    $qs['page'] = $p; ?>
                    <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="?<?= e(http_build_query($qs)) ?>"><?= $p ?></a>
                <?php $prev = $p;
                endforeach; ?>
                <span class="pager-count"><?= (int)$list['total'] ?> guest<?= $list['total'] === 1 ? '' : 's' ?></span>
            </div>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="panel">
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Blocked</th>
                        <th>Name used</th>
                        <th>Blocked by</th>
                        <th>When</th>
                        <th class="actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($blocks === []): ?>
                        <tr>
                            <td colspan="5"><div class="empty-state"><strong>Nobody is blocked</strong>Block a guest from the Guests tab.</div></td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($blocks as $b): ?>
                            <tr>
                                <td class="cell-main"><?= e($b['phone_key'] !== null ? 'Phone ending ' . $b['phone_key'] : 'Email ' . $b['email']) ?></td>
                                <td><?= e($b['name'] !== '' ? $b['name'] : '—') ?></td>
                                <td><?= e($b['blocked_by'] ?: '—') ?></td>
                                <td><?= e(fmt_datetime($b['created_at'])) ?></td>
                                <td class="actions">
                                    <form method="post" action="guests.php" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="unblock_id">
                                        <input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
                                        <input type="hidden" name="back" value="?tab=blocked">
                                        <button type="submit" class="btn btn-sm">Unblock</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
