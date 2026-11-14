<?php

/**
 * Write or edit one blog post. The body is the blog's small Markdown
 * (lib/Blog.php); pictures are uploaded from here (blog_upload.php) and
 * placed as a line of their own. "Write a draft with AI" fills the boxes
 * (blog_ai.php); nothing is saved until Save is pressed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$post = $id ? Blog::find($id) : null;
if ($id && !$post) {
    flash('That post is no longer here.', 'error');
    redirect('admin/blog.php');
}
$me = Auth::user();
$vals = $post ?? [
    'title' => '', 'slug' => '', 'summary' => '', 'body' => '', 'category' => '',
    'author_name' => (string)($me['name'] ?? ''), 'status' => 'draft', 'published_at' => null, 'cover_image' => null,
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach (['title', 'slug', 'summary', 'body', 'category', 'author_name', 'status', 'published_at'] as $k) {
        $vals[$k] = (string)($_POST[$k] ?? '');
    }
    try {
        $saved = Blog::save($_POST, $_FILES, (string)($me['name'] ?? 'Staff'), $id ?: null);
        $p = Blog::find($saved);
        flash($p['status'] === 'published' ? 'Post saved and published.' : 'Draft saved. Students cannot see it yet.');
        redirect('admin/blog_edit.php?id=' . $saved);
    } catch (RuntimeException $e) {
        $errors = explode("\n", error_text($e));
    }
}

$cats = array_keys(Blog::categories());
foreach (Db::all("SELECT DISTINCT category FROM blog_posts WHERE category <> ''") as $r) {
    $cats[] = (string)$r['category'];
}
$cats = array_values(array_unique(array_merge($cats, ['Exam patterns', 'Study planning', 'Chapter strategy', 'Mock test analysis', 'For parents'])));

$pageTitle = $post ? 'Edit post' : 'Write a post';
$area      = AREA_ADMIN;
$navKey    = 'blog';
require __DIR__ . '/../includes/header.php';
?>

<?php if ($errors): ?>
    <div class="notice notice-error"><strong>Please check the post.</strong><ul style="margin: 6px 0 0;"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="post" action="blog_edit.php<?= $id ? '?id=' . $id : '' ?>" enctype="multipart/form-data" id="blog-form"
      data-upload="<?= e(url('admin/blog_upload.php')) ?>" data-ai="<?= e(url('admin/blog_ai.php')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">

    <div class="panel">
        <div class="panel-head panel-head-split">
            <span><?= $post ? 'Edit post' : 'New post' ?></span>
            <?php if ($post): ?><a class="btn btn-sm" href="<?= e(Blog::href($post) . ($post['status'] === 'published' ? '' : '?preview=1')) ?>" target="_blank" rel="noopener"><?= $post['status'] === 'published' ? 'View on the site' : 'Preview' ?></a><?php endif; ?>
        </div>
        <div class="panel-body">
            <div class="form-group">
                <label class="form-label" for="b-title">Title</label>
                <input type="text" id="b-title" name="title" class="form-control" maxlength="<?= Blog::TITLE_MAX ?>" required value="<?= e($vals['title']) ?>">
                <p class="hint">Write it as the question a student would type into Google, for example "How many mock tests should I take before JEE Main?".</p>
            </div>
            <div class="form-group">
                <label class="form-label" for="b-slug">Web address</label>
                <input type="text" id="b-slug" name="slug" class="form-control" maxlength="100" pattern="[a-z0-9-]*" value="<?= e($vals['slug']) ?>" placeholder="made from the title if left empty">
                <p class="hint">blog/<span id="b-slug-show"><?= e($vals['slug']) ?></span>. Lower-case letters, digits and hyphens. Changing it later breaks links people have shared.</p>
            </div>
            <div class="form-group">
                <label class="form-label" for="b-summary">Summary <span class="cell-sub" id="b-summary-count"></span></label>
                <textarea id="b-summary" name="summary" class="form-control" rows="2" maxlength="<?= Blog::SUMMARY_MAX ?>"><?= e($vals['summary']) ?></textarea>
                <p class="hint">One or two sentences that answer the title. Shown in search results, on the blog list and when the link is shared. About 150 characters is ideal.</p>
            </div>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: var(--space-3);">
                <div class="form-group">
                    <label class="form-label" for="b-cat">Category</label>
                    <input type="text" id="b-cat" name="category" class="form-control" maxlength="60" list="b-cats" value="<?= e($vals['category']) ?>">
                    <datalist id="b-cats"><?php foreach ($cats as $cat): ?><option value="<?= e($cat) ?>"><?php endforeach; ?></datalist>
                </div>
                <div class="form-group">
                    <label class="form-label" for="b-author">Author shown</label>
                    <input type="text" id="b-author" name="author_name" class="form-control" maxlength="120" value="<?= e($vals['author_name']) ?>">
                </div>
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head panel-head-split">
            <span>The article</span>
            <span style="display: flex; gap: 8px; flex-wrap: wrap;">
                <label class="btn btn-sm" for="b-pic">Insert a picture</label>
                <input type="file" id="b-pic" accept="image/jpeg,image/png,image/webp,image/gif" class="visually-hidden">
                <?php if (Ai::enabled()): ?><button type="button" class="btn btn-sm" id="b-ai">Write a draft with AI</button><?php endif; ?>
            </span>
        </div>
        <div class="panel-body">
            <?php if (Ai::enabled()): ?>
                <div class="form-group" id="b-ai-box" hidden>
                    <label class="form-label" for="b-notes">Notes for the AI (optional): points to cover, the exam, the level</label>
                    <textarea id="b-notes" class="form-control" rows="3" maxlength="2000"></textarea>
                    <p class="hint">The draft replaces the summary and the article boxes. Read every line before publishing: check each exam fact and every number.</p>
                    <button type="button" class="btn btn-primary btn-sm" id="b-ai-go">Write the draft</button>
                    <span class="hint" id="b-ai-status" role="status"></span>
                </div>
            <?php endif; ?>
            <div class="form-group">
                <label class="form-label" for="b-body">Article</label>
                <textarea id="b-body" name="body" class="form-control" rows="22" style="font-family: var(--font-mono, monospace); font-size: 14px;"><?= e($vals['body']) ?></textarea>
                <p class="hint" id="b-pic-status" role="status"></p>
            </div>
            <details>
                <summary class="hint" style="cursor: pointer;">How to format the article</summary>
                <div class="hint" style="white-space: pre-wrap; font-family: var(--font-mono, monospace);">## A section heading (phrase it as a question)
### A smaller heading
A paragraph is lines of text; leave an empty line between paragraphs.
- a bullet point
1. a numbered step
> a quote or a tip, set apart
**bold**   *italic*   `code`
[words to click](https://example.org)   or a page here: [the exams page](exams)
Maths: $v = u + at$ in a line, or on lines of their own:
$$
v^2 = u^2 + 2as
$$
A picture: use "Insert a picture"; it adds a line like
![what the picture shows](uploads/blog/…)</div>
            </details>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">Cover picture and publishing</div>
        <div class="panel-body">
            <div class="form-group">
                <label class="form-label" for="b-cover">Cover picture (optional, at least 600 pixels wide, 16:9 looks best)</label>
                <?php if (!empty($post['cover_image'])): ?>
                    <p><img src="<?= e(image_url($post['cover_image'])) ?>" alt="" style="max-width: 320px; border-radius: 8px; display: block;"></p>
                    <label class="hint"><input type="checkbox" name="remove_cover" value="1"> Remove the cover picture</label>
                <?php endif; ?>
                <input type="file" id="b-cover" name="cover" class="form-control" accept="image/jpeg,image/png,image/webp">
            </div>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: var(--space-3);">
                <div class="form-group">
                    <label class="form-label" for="b-status">Status</label>
                    <select id="b-status" name="status" class="form-control">
                        <option value="draft"<?= $vals['status'] !== 'published' ? ' selected' : '' ?>>Draft: only staff can see it</option>
                        <option value="published"<?= $vals['status'] === 'published' ? ' selected' : '' ?>>Published</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="b-when">Publish date</label>
                    <input type="datetime-local" id="b-when" name="published_at" class="form-control" value="<?= e($vals['published_at'] ? date('Y-m-d\TH:i', strtotime((string)$vals['published_at'])) : '') ?>">
                    <p class="hint">Empty: now, when published. A future date keeps it hidden until then.</p>
                </div>
            </div>
            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                <button type="submit" class="btn btn-primary">Save</button>
                <a class="btn" href="<?= e(url('admin/blog.php')) ?>">Back to the posts</a>
            </div>
        </div>
    </div>
</form>

<script src="<?= e(asset_url('assets/js/blog-editor.js')) ?>"></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
