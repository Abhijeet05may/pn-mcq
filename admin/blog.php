<?php

/**
 * The blog's posts, drafts first, for the admin: open one to edit, see it
 * on the site, or delete it. Writing is admin/blog_edit.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'delete') {
        Blog::delete((int)($_POST['id'] ?? 0));
        flash('Post deleted.');
    }
    redirect('admin/blog.php');
}

$posts = Blog::all();

$pageTitle = 'Blog';
$area      = AREA_ADMIN;
$navKey    = 'blog';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
    <div class="panel-body" style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center; justify-content: space-between;">
        <span class="hint" style="margin: 0;"><?= count($posts) ?> post<?= count($posts) === 1 ? '' : 's' ?>. Published posts appear at <a href="<?= e(url('blog/')) ?>" target="_blank" rel="noopener">blog/</a>, on the homepage and in the sitemap.</span>
        <a class="btn btn-primary btn-sm" href="<?= e(url('admin/blog_edit.php')) ?>">Write a post</a>
    </div>
</div>

<?php if (!$posts): ?>
    <div class="panel"><div class="panel-body"><div class="empty-state"><strong>No posts yet</strong>Write the first one: a question students ask often makes a good title.</div></div></div>
<?php else: ?>
    <div class="panel">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Title</th><th>Category</th><th>Status</th><th>Date</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($posts as $p): $live = $p['status'] === 'published' && strtotime((string)$p['published_at']) <= time(); ?>
                        <tr>
                            <td>
                                <a href="<?= e(url('admin/blog_edit.php?id=' . (int)$p['id'])) ?>"><strong><?= e($p['title']) ?></strong></a>
                                <div class="cell-sub">blog/<?= e($p['slug']) ?> · <?= Blog::minutes((string)$p['body']) ?> min read</div>
                            </td>
                            <td><?= e($p['category']) ?></td>
                            <td>
                                <?php if ($live): ?><span class="pill pill-ok">Published</span>
                                <?php elseif ($p['status'] === 'published'): ?><span class="pill">Scheduled</span>
                                <?php else: ?><span class="pill pill-warn">Draft</span><?php endif; ?>
                            </td>
                            <td class="cell-sub"><?= e(fmt_datetime($p['published_at'] ?: $p['created_at'])) ?></td>
                            <td style="white-space: nowrap;">
                                <a class="btn btn-sm" href="<?= e(Blog::href($p) . ($live ? '' : '?preview=1')) ?>" target="_blank" rel="noopener"><?= $live ? 'View' : 'Preview' ?></a>
                                <form method="post" action="blog.php" class="inline-form" onsubmit="return confirm('Delete this post and its pictures for good?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                    <button type="submit" name="action" value="delete" class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
