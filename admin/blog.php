<?php

/**
 * The blog's posts for the admin: figures at the top, a filter by status,
 * category and words, and each post as a card to edit, see on the site
 * or delete. Writing is admin/blog_edit.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('blog');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'delete') {
        Blog::delete((int)($_POST['id'] ?? 0));
        flash('Post deleted.');
    }
    $back = (string)($_POST['back'] ?? '');
    redirect('admin/blog.php' . (preg_match('/^[A-Za-z0-9_=&%+.\-]*$/', $back) && $back !== '' ? '?' . $back : ''));
}

$all = Blog::all();
$now = time();
/** "published", "scheduled" (published with a date to come) or "draft". */
$state = static fn(array $p): string => $p['status'] !== 'published' ? 'draft'
    : (strtotime((string)$p['published_at']) > $now ? 'scheduled' : 'published');
$counts = ['published' => 0, 'scheduled' => 0, 'draft' => 0];
$categories = [];
foreach ($all as $p) {
    $counts[$state($p)]++;
    if ((string)$p['category'] !== '') {
        $categories[(string)$p['category']] = true;
    }
}
ksort($categories);

$fStatus = isset($counts[(string)($_GET['status'] ?? '')]) ? (string)$_GET['status'] : '';
$fCat = isset($categories[(string)($_GET['c'] ?? '')]) ? (string)$_GET['c'] : '';
$fQ = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$posts = array_values(array_filter($all, static function (array $p) use ($state, $fStatus, $fCat, $fQ): bool {
    return ($fStatus === '' || $state($p) === $fStatus)
        && ($fCat === '' || (string)$p['category'] === $fCat)
        && ($fQ === '' || mb_stripos((string)$p['title'] . ' ' . (string)$p['summary'] . ' ' . (string)$p['slug'], $fQ) !== false);
}));
// Drafts first, then the newest: what needs doing is at the top.
usort($posts, static function (array $a, array $b) use ($state): int {
    $rank = ['draft' => 0, 'scheduled' => 1, 'published' => 2];
    return [$rank[$state($a)], -strtotime((string)($a['published_at'] ?: $a['created_at']))]
       <=> [$rank[$state($b)], -strtotime((string)($b['published_at'] ?: $b['created_at']))];
});

$perPage = 12;
$total = count($posts);
$pages = max(1, (int)ceil($total / $perPage));
$page = min(max(1, (int)($_GET['page'] ?? 1)), $pages);
$shown = array_slice($posts, ($page - 1) * $perPage, $perPage);
$query = array_filter(['status' => $fStatus, 'c' => $fCat, 'q' => $fQ, 'page' => $page > 1 ? $page : null]);
$link = static fn(array $change): string => 'blog.php' . (($q = http_build_query(array_filter($change + $query))) !== '' ? '?' . $q : '');

$pageTitle = 'Blog';
$area      = AREA_ADMIN;
$navKey    = 'blog';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .bl-top { display: flex; align-items: center; gap: var(--space-3); flex-wrap: wrap; margin-bottom: var(--space-4); }
    .bl-top .stat-grid { flex: 1; margin-bottom: 0; min-width: 300px; }
    .bl-top-actions { display: flex; flex-direction: column; gap: var(--space-2); }
    .bl-bar { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: center; justify-content: space-between; padding: var(--space-3) var(--space-4); border-bottom: 1px solid var(--border); }
    .bl-tabs { display: flex; flex-wrap: wrap; gap: var(--space-2); }
    .bl-tab { padding: 5px 12px; border-radius: var(--radius-pill); border: 1px solid var(--border); color: var(--text-secondary); text-decoration: none; font-size: 13px; background: var(--surface-raised); }
    .bl-tab b { font-weight: 600; color: var(--text-muted); margin-left: 4px; }
    .bl-tab:hover { border-color: var(--accent); color: var(--text-primary); }
    .bl-tab.is-on { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); }
    .bl-tab.is-on b { color: var(--accent); }
    .bl-find { display: flex; gap: var(--space-2); align-items: center; flex-wrap: wrap; }
    .bl-find .form-control { width: auto; min-width: 160px; }
    .bl-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: var(--space-4); padding: var(--space-4); }
    .bl-card { border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); overflow: hidden; display: flex; flex-direction: column; }
    .bl-card:hover { border-color: var(--border-strong); }
    .bl-cover { position: relative; aspect-ratio: 16 / 9; background: var(--surface-sunken); display: grid; place-items: center; color: var(--text-faint); }
    .bl-cover img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
    .bl-cover svg { width: 40px; height: 40px; }
    .bl-cover .pill { position: absolute; left: 10px; top: 10px; background: var(--surface-raised); }
    .bl-body { padding: var(--space-4); display: grid; gap: 8px; align-content: start; flex: 1; }
    .bl-cat { font-size: 12px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: var(--accent); }
    .bl-title { margin: 0; font-size: 17px; line-height: 1.35; font-weight: 600; }
    .bl-title a { color: var(--text-primary); text-decoration: none; }
    .bl-title a:hover { color: var(--accent); }
    .bl-sum { margin: 0; font-size: 14px; color: var(--text-secondary); line-height: 1.5; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
    .bl-sum.is-missing { color: var(--state-warning); }
    .bl-meta { display: flex; flex-wrap: wrap; gap: 4px 12px; font-size: 12px; color: var(--text-muted); }
    .bl-slug { font-family: var(--font-mono); font-size: 12px; color: var(--text-faint); overflow-wrap: anywhere; }
    .bl-foot { display: flex; gap: var(--space-2); align-items: center; padding: var(--space-3) var(--space-4); border-top: 1px solid var(--border); background: var(--surface-sunken); }
    .bl-foot .grow { flex: 1; }
    .bl-empty { text-align: center; padding: var(--space-7) var(--space-4); }
    .bl-empty h3 { margin: 0 0 var(--space-2); font-size: 20px; }
    .bl-empty p { margin: 0 auto var(--space-4); max-width: 560px; color: var(--text-secondary); }
    .bl-ideas { display: flex; flex-wrap: wrap; gap: var(--space-2); justify-content: center; margin: 0 0 var(--space-4); padding: 0; list-style: none; }
    .bl-ideas li { font-size: 13px; padding: 6px 12px; border-radius: var(--radius-pill); border: 1px dashed var(--border-strong); color: var(--text-secondary); }
</style>

<div class="bl-top">
    <div class="stat-grid">
        <a class="stat-card stat-link" href="<?= e($link(['status' => 'published', 'page' => null])) ?>"><div class="stat-val"><?= $counts['published'] ?></div><div class="stat-label">Published</div></a>
        <a class="stat-card stat-link" href="<?= e($link(['status' => 'scheduled', 'page' => null])) ?>"><div class="stat-val"><?= $counts['scheduled'] ?></div><div class="stat-label">Scheduled</div></a>
        <a class="stat-card stat-link" href="<?= e($link(['status' => 'draft', 'page' => null])) ?>"><div class="stat-val"><?= $counts['draft'] ?></div><div class="stat-label">Drafts</div></a>
    </div>
    <div class="bl-top-actions">
        <a class="btn btn-primary" href="<?= e(url('admin/blog_edit.php')) ?>">Write a post</a>
        <a class="btn" href="<?= e(url('blog/')) ?>" target="_blank" rel="noopener">View the blog</a>
    </div>
</div>

<div class="panel">
    <?php if (!$all): ?>
        <div class="bl-empty">
            <h3>Write your first post</h3>
            <p>Articles bring students to the site from Google and AI assistants. Write the title as a question a student would type, and answer it in the first paragraph. Published posts appear on the blog, on the homepage, in the sitemap and in the RSS feed.</p>
            <ul class="bl-ideas">
                <li>How many mock tests before the exam?</li>
                <li>How to analyse a mock in thirty minutes</li>
                <li>Negative marking: when to leave a question</li>
            </ul>
            <a class="btn btn-primary" href="<?= e(url('admin/blog_edit.php')) ?>">Write a post</a>
            <?php if (Ai::enabled()): ?><p class="hint" style="margin-top: var(--space-3);">The editor can write a first draft with AI for you to check.</p><?php endif; ?>
        </div>
    <?php else: ?>
        <div class="bl-bar">
            <nav class="bl-tabs" aria-label="Posts by status">
                <a class="bl-tab<?= $fStatus === '' ? ' is-on' : '' ?>" href="<?= e($link(['status' => null, 'page' => null])) ?>">All <b><?= count($all) ?></b></a>
                <?php foreach (['published' => 'Published', 'scheduled' => 'Scheduled', 'draft' => 'Drafts'] as $k => $lbl): ?>
                    <a class="bl-tab<?= $fStatus === $k ? ' is-on' : '' ?>" href="<?= e($link(['status' => $k, 'page' => null])) ?>" <?= $fStatus === $k ? 'aria-current="page"' : '' ?>><?= e($lbl) ?> <b><?= $counts[$k] ?></b></a>
                <?php endforeach; ?>
            </nav>
            <form method="get" action="blog.php" class="bl-find">
                <?php if ($fStatus !== ''): ?><input type="hidden" name="status" value="<?= e($fStatus) ?>"><?php endif; ?>
                <?php if ($categories): ?>
                    <select name="c" class="form-control" aria-label="Category" onchange="this.form.submit()">
                        <option value="">Every category</option>
                        <?php foreach (array_keys($categories) as $cat): ?><option value="<?= e($cat) ?>" <?= $fCat === $cat ? 'selected' : '' ?>><?= e($cat) ?></option><?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <input type="search" name="q" class="form-control" value="<?= e($fQ) ?>" placeholder="Find a post" aria-label="Find a post">
                <button type="submit" class="btn btn-sm">Find</button>
                <?php if ($fCat !== '' || $fQ !== ''): ?><a class="btn btn-sm" href="<?= e($link(['c' => null, 'q' => null, 'page' => null])) ?>">Clear</a><?php endif; ?>
            </form>
        </div>

        <?php if (!$shown): ?>
            <div class="panel-body"><div class="empty-state"><strong>No post matches</strong>Try another word, category or status.</div></div>
        <?php else: ?>
            <div class="bl-grid">
                <?php foreach ($shown as $p):
                    $st = $state($p);
                    $cover = image_url($p['cover_image'] ?? null);
                    $edit = url('admin/blog_edit.php?id=' . (int)$p['id']);
                    $view = Blog::href($p) . ($st === 'published' ? '' : '?preview=1'); ?>
                    <article class="bl-card">
                        <a class="bl-cover" href="<?= e($edit) ?>" tabindex="-1" aria-hidden="true">
                            <?php if ($cover): ?><img src="<?= e($cover) ?>" alt="" loading="lazy">
                            <?php else: ?><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20l4-1 11-11-3-3L5 16z"/><path d="M14 6l3 3"/></svg><?php endif; ?>
                            <span class="pill <?= $st === 'published' ? 'pill-ok' : ($st === 'scheduled' ? '' : 'pill-warn') ?>"><?= $st === 'published' ? 'Published' : ($st === 'scheduled' ? 'Scheduled' : 'Draft') ?></span>
                        </a>
                        <div class="bl-body">
                            <?php if ((string)$p['category'] !== ''): ?><span class="bl-cat"><?= e($p['category']) ?></span><?php endif; ?>
                            <h3 class="bl-title"><a href="<?= e($edit) ?>"><?= e($p['title']) ?></a></h3>
                            <?php if (trim((string)$p['summary']) !== ''): ?>
                                <p class="bl-sum"><?= e($p['summary']) ?></p>
                            <?php else: ?>
                                <p class="bl-sum is-missing">No summary yet: search results will have nothing to show.</p>
                            <?php endif; ?>
                            <div class="bl-meta">
                                <span><?= $st === 'draft' ? 'Started ' . e(date('j M Y', strtotime((string)$p['created_at']))) : ($st === 'scheduled' ? 'Goes live ' : '') . e(fmt_datetime($p['published_at'])) ?></span>
                                <span><?= Blog::minutes((string)$p['body']) ?> min read</span>
                                <?php if ((string)$p['author_name'] !== ''): ?><span>By <?= e($p['author_name']) ?></span><?php endif; ?>
                            </div>
                            <span class="bl-slug">blog/<?= e($p['slug']) ?></span>
                        </div>
                        <div class="bl-foot">
                            <a class="btn btn-sm btn-primary" href="<?= e($edit) ?>">Edit</a>
                            <a class="btn btn-sm" href="<?= e($view) ?>" target="_blank" rel="noopener"><?= $st === 'published' ? 'View' : 'Preview' ?></a>
                            <span class="grow"></span>
                            <form method="post" action="blog.php" class="inline-form" onsubmit="return confirm('Delete this post and its pictures for good?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                <input type="hidden" name="back" value="<?= e(http_build_query($query)) ?>">
                                <button type="submit" name="action" value="delete" class="btn btn-sm btn-danger">Delete</button>
                            </form>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($pages > 1): ?>
            <div class="pager">
                <?php if ($page > 1): ?><a class="btn btn-sm" href="<?= e($link(['page' => $page - 1])) ?>">&lsaquo; Previous</a><?php endif;
                $prev = null;
                foreach (page_window($page, $pages) as $pg):
                    if ($prev !== null && $pg > $prev + 1): ?><span class="pager-gap">…</span><?php endif; ?>
                    <a class="btn btn-sm <?= $pg === $page ? 'btn-primary' : '' ?>" href="<?= e($link(['page' => $pg])) ?>"<?= $pg === $page ? ' aria-current="page"' : '' ?>><?= $pg ?></a>
                <?php $prev = $pg; endforeach;
                if ($page < $pages): ?><a class="btn btn-sm" href="<?= e($link(['page' => $page + 1])) ?>">Next &rsaquo;</a><?php endif; ?>
                <span class="pager-count">Page <?= $page ?> of <?= $pages ?> · <?= $total ?> post<?= $total === 1 ? '' : 's' ?></span>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
