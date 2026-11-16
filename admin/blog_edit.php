<?php

/**
 * Write or edit one blog post. The body is the blog's small Markdown
 * (lib/Blog.php); pictures are uploaded from here (blog_upload.php) and
 * placed as a line of their own. The Preview tab draws the article on the
 * server (blog_preview.php, Blog::render). "Write a draft with AI" fills
 * the boxes (blog_ai.php); nothing is saved until Save is pressed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('blog');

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

// What the saved post is now, for the pill at the top.
$state = !$post ? 'new' : ($post['status'] !== 'published' ? 'draft'
    : (strtotime((string)$post['published_at']) > time() ? 'scheduled' : 'published'));
$stateLabel = ['new' => 'Not saved yet', 'draft' => 'Draft', 'scheduled' => 'Scheduled', 'published' => 'Published'][$state];
$stateClass = ['new' => '', 'draft' => 'pill-warn', 'scheduled' => '', 'published' => 'pill-ok'][$state];
$whenValue = $vals['published_at'] ? date('Y-m-d\TH:i', strtotime((string)$vals['published_at'])) : '';
$isPublished = $vals['status'] === 'published';
$aiOn = Ai::enabled();

$pageTitle = $post ? 'Edit post' : 'Write a post';
$area      = AREA_ADMIN;
$navKey    = 'blog';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .be-top { display: flex; align-items: center; gap: var(--space-3); flex-wrap: wrap; margin-bottom: var(--space-4); }
    .be-top .grow { flex: 1; }
    .be-back { display: inline-flex; align-items: center; gap: 6px; color: var(--text-secondary); text-decoration: none; font-size: 14px; }
    .be-back:hover { color: var(--accent); }
    .be-stats { font-size: 13px; color: var(--text-muted); }

    .be-layout { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: var(--space-5); align-items: start; }
    @media (max-width: 1100px) { .be-layout { grid-template-columns: minmax(0, 1fr); } }
    .be-aside { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--space-4); position: sticky; top: var(--space-4); min-width: 0; }
    @media (max-width: 1100px) { .be-aside { position: static; } }
    .be-aside .panel { margin: 0; }
    .be-main { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--space-4); min-width: 0; }
    .be-main .panel { margin: 0; }

    .be-title { width: 100%; border: 0; background: transparent; color: var(--text-primary); font: inherit; font-size: 28px; font-weight: 700; line-height: 1.25; letter-spacing: -.01em; padding: 0; resize: none; overflow: hidden; }
    .be-title:focus { outline: none; }
    .be-title::placeholder { color: var(--text-faint); }
    .be-titlebox { padding: var(--space-4) var(--space-5); }
    .be-titlebox:focus-within { box-shadow: 0 0 0 3px var(--accent-soft); border-color: var(--accent); }
    .be-label-row { display: flex; justify-content: space-between; align-items: baseline; gap: var(--space-2); }
    .be-count { font-size: 12px; color: var(--text-muted); font-variant-numeric: tabular-nums; }
    .be-count.is-warn { color: var(--state-warning); }
    .be-meter { height: 4px; border-radius: 2px; background: var(--surface-sunken); overflow: hidden; margin-top: 6px; }
    .be-meter i { display: block; height: 100%; width: 0; background: var(--accent); transition: width .15s; }
    .be-meter.is-good i { background: var(--state-success); }
    .be-meter.is-warn i { background: var(--state-warning); }

    /* The article */
    .be-tools { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; padding: var(--space-2) var(--space-3); border-bottom: 1px solid var(--border); background: var(--surface-sunken); }
    .be-tools .sep { width: 1px; align-self: stretch; background: var(--border); margin: 2px 6px; }
    .be-tools .grow { flex: 1; }
    .be-tool { display: inline-grid; place-items: center; min-width: 32px; height: 32px; padding: 0 8px; border: 1px solid transparent; border-radius: var(--radius); background: transparent; color: var(--text-secondary); font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; }
    .be-tool:hover, .be-tool:focus-visible { background: var(--surface-raised); border-color: var(--border); color: var(--text-primary); }
    .be-tool svg { width: 16px; height: 16px; }
    .be-tool[disabled] { opacity: .45; cursor: default; }
    .be-tabs { display: inline-flex; border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; }
    .be-tabs button { border: 0; background: var(--surface-raised); color: var(--text-secondary); padding: 5px 14px; font: inherit; font-size: 13px; cursor: pointer; }
    .be-tabs button + button { border-left: 1px solid var(--border); }
    .be-tabs button[aria-selected="true"] { background: var(--accent); color: var(--text-on-accent); }
    .be-body { display: block; width: 100%; min-height: 520px; border: 0; padding: var(--space-4) var(--space-5); background: var(--surface-raised); color: var(--text-primary); font-family: var(--font-mono); font-size: 14px; line-height: 1.7; resize: vertical; }
    .be-body:focus { outline: none; box-shadow: inset 0 0 0 2px var(--accent-soft); }
    .be-status { margin: 0; padding: var(--space-2) var(--space-5); font-size: 13px; color: var(--text-muted); border-top: 1px solid var(--border); min-height: 34px; }
    .be-status:empty { display: none; }
    .be-ai { padding: var(--space-4) var(--space-5); border-bottom: 1px solid var(--border); background: var(--accent-soft); display: grid; gap: var(--space-2); }
    .be-ai[hidden] { display: none; }
    .be-ai .row { display: flex; gap: var(--space-2); align-items: center; flex-wrap: wrap; }
    .be-help { padding: var(--space-3) var(--space-5); border-top: 1px solid var(--border); }
    .be-help summary { cursor: pointer; font-size: 13px; color: var(--text-secondary); }
    .be-help pre { margin: var(--space-3) 0 0; white-space: pre-wrap; font-family: var(--font-mono); font-size: 13px; color: var(--text-secondary); background: var(--surface-sunken); border-radius: var(--radius); padding: var(--space-3); }

    /* The preview: the public article's shape, in staff colours */
    .be-preview { padding: var(--space-5) var(--space-6); min-height: 520px; }
    .be-preview .be-pv-title { margin: 0 0 var(--space-2); font-size: 30px; line-height: 1.2; letter-spacing: -.02em; }
    .be-preview .be-pv-sum { margin: 0 0 var(--space-4); font-size: 17px; color: var(--text-secondary); }
    .be-preview .be-pv-cover { display: block; width: 100%; aspect-ratio: 16 / 9; object-fit: cover; border-radius: var(--radius-lg); margin: 0 0 var(--space-5); }
    .be-article { max-width: 720px; font-size: 16px; line-height: 1.75; color: var(--text-secondary); }
    .be-article h2 { color: var(--text-primary); font-size: 23px; margin: 32px 0 10px; line-height: 1.3; }
    .be-article h3 { color: var(--text-primary); font-size: 18px; margin: 24px 0 8px; }
    .be-article p { margin: 0 0 16px; }
    .be-article ul, .be-article ol { margin: 0 0 16px; padding-left: 22px; }
    .be-article a { color: var(--accent); text-decoration: underline; }
    .be-article blockquote { margin: 0 0 16px; padding: 12px 16px; border-left: 3px solid var(--accent); background: var(--accent-soft); border-radius: 0 var(--radius) var(--radius) 0; color: var(--text-primary); }
    .be-article img { display: block; max-width: 100%; height: auto; margin: 0 auto 16px; border-radius: var(--radius); background: var(--figure-paper); }
    .be-article code { padding: 2px 6px; border-radius: 6px; background: var(--surface-sunken); font-size: .9em; }
    .be-article .katex-display { overflow-x: auto; overflow-y: hidden; }

    /* Side cards */
    .be-card-head { display: flex; justify-content: space-between; align-items: center; gap: var(--space-2); }
    .be-seg { display: grid; grid-template-columns: 1fr 1fr; border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; }
    .be-seg label { margin: 0; cursor: pointer; }
    .be-seg input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .be-seg span { display: block; text-align: center; padding: 8px 10px; font-size: 14px; color: var(--text-secondary); background: var(--surface-raised); }
    .be-seg label + label span { border-left: 1px solid var(--border); }
    .be-seg input:checked + span { background: var(--accent); color: var(--text-on-accent); font-weight: 600; }
    .be-seg input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: -3px; }
    .be-when-note { margin: 0; padding: var(--space-2) var(--space-3); border-radius: var(--radius); background: var(--surface-sunken); font-size: 13px; color: var(--text-secondary); }
    .be-save { display: grid; gap: var(--space-2); }
    .be-save .btn { width: 100%; justify-content: center; }
    .be-kbd { font-size: 12px; color: var(--text-faint); text-align: center; }
    .be-dirty { font-size: 12px; color: var(--state-warning); text-align: center; }

    .be-drop { position: relative; display: block; border: 2px dashed var(--border-strong); border-radius: var(--radius-lg); background: var(--surface-sunken); cursor: pointer; overflow: hidden; aspect-ratio: 16 / 9; }
    .be-drop:hover, .be-drop:focus-within, .be-drop.is-over { border-color: var(--accent); }
    .be-drop input[type=file] { position: absolute; inset: 0; opacity: 0; cursor: pointer; }
    .be-drop .ratio { position: absolute; inset: 0; display: grid; place-items: center; text-align: center; color: var(--text-muted); font-size: 13px; padding: var(--space-3); }
    .be-drop .ratio b { display: block; color: var(--text-primary); font-size: 14px; margin-bottom: 2px; }
    .be-drop img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; pointer-events: none; }
    .be-drop.has-pic .ratio { display: none; }

    .be-slug { display: flex; align-items: stretch; border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; background: var(--surface-raised); }
    .be-slug:focus-within { border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-soft); }
    .be-slug span { padding: 0 8px; display: grid; place-items: center; background: var(--surface-sunken); color: var(--text-muted); font-size: 13px; border-right: 1px solid var(--border); font-family: var(--font-mono); }
    .be-slug input { border: 0; flex: 1; min-width: 0; box-shadow: none; font-family: var(--font-mono); font-size: 13px; }
    .be-slug input:focus { box-shadow: none; outline: none; }

    .be-serp { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--space-3); background: var(--surface-raised); }
    .be-serp-url { font-size: 12px; color: var(--text-muted); overflow-wrap: anywhere; }
    .be-serp-title { margin: 2px 0 4px; font-size: 17px; line-height: 1.3; color: var(--accent); overflow-wrap: anywhere; }
    .be-serp-desc { margin: 0; font-size: 13px; line-height: 1.5; color: var(--text-secondary); overflow-wrap: anywhere; }
    .be-serp-desc.is-empty { color: var(--state-warning); }

    .be-checks { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
    .be-checks li { display: flex; gap: 8px; align-items: flex-start; font-size: 13px; color: var(--text-secondary); line-height: 1.4; }
    .be-checks li::before { content: ''; flex: 0 0 16px; height: 16px; margin-top: 1px; border-radius: 50%; border: 2px solid var(--border-strong); box-sizing: border-box; }
    .be-checks li.is-ok { color: var(--text-primary); }
    .be-checks li.is-ok::before { border-color: var(--state-success); background: var(--state-success); box-shadow: inset 0 0 0 2px var(--surface-raised); }
    .be-checks li.is-must:not(.is-ok)::before { border-color: var(--state-warning); }
    .be-checks small { display: block; color: var(--text-muted); }
</style>
<link rel="stylesheet" href="<?= e(asset_url('assets/vendor/katex/katex.min.css')) ?>">

<?php if ($errors): ?>
    <div class="notice notice-error"><strong>Please check the post.</strong><ul style="margin: 6px 0 0;"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<div class="be-top">
    <a class="be-back" href="<?= e(url('admin/blog.php')) ?>">&larr; All posts</a>
    <span class="pill <?= $stateClass ?>"><?= e($stateLabel) ?></span>
    <span class="be-stats" id="be-stats" aria-live="polite"></span>
    <span class="grow"></span>
    <?php if ($post): ?><a class="btn btn-sm" href="<?= e(Blog::href($post) . ($state === 'published' ? '' : '?preview=1')) ?>" target="_blank" rel="noopener"><?= $state === 'published' ? 'View on the site' : 'Preview on the site' ?></a><?php endif; ?>
</div>

<form method="post" action="blog_edit.php<?= $id ? '?id=' . $id : '' ?>" enctype="multipart/form-data" id="blog-form"
      data-upload="<?= e(url('admin/blog_upload.php')) ?>" data-ai="<?= e(url('admin/blog_ai.php')) ?>"
      data-preview="<?= e(url('admin/blog_preview.php')) ?>" data-site="<?= e(public_url('blog/')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">

    <div class="be-layout">
        <div class="be-main">
            <div class="panel be-titlebox">
                <label class="visually-hidden" for="b-title">Title</label>
                <textarea id="b-title" name="title" class="be-title" rows="1" maxlength="<?= Blog::TITLE_MAX ?>" required placeholder="The question a student would type into Google"><?= e($vals['title']) ?></textarea>
                <div class="be-label-row" style="margin-top: var(--space-2);">
                    <p class="hint" style="margin: 0;">For example "How many mock tests should I take before JEE Main?"</p>
                    <span class="be-count" id="b-title-count"></span>
                </div>
            </div>

            <div class="panel">
                <div class="panel-body">
                    <div class="be-label-row">
                        <label class="form-label" for="b-summary">Summary</label>
                        <span class="be-count" id="b-summary-count"></span>
                    </div>
                    <textarea id="b-summary" name="summary" class="form-control" rows="2" maxlength="<?= Blog::SUMMARY_MAX ?>" placeholder="One or two sentences that answer the title"><?= e($vals['summary']) ?></textarea>
                    <div class="be-meter" id="b-summary-meter"><i></i></div>
                    <p class="hint" style="margin-bottom: 0;">Shown in search results, on the blog list and when the link is shared. About 150 characters is ideal; a published post needs one.</p>
                </div>
            </div>

            <div class="panel" style="overflow: hidden;">
                <div class="be-tools" role="toolbar" aria-label="Format the article">
                    <div class="be-tabs" role="tablist">
                        <button type="button" role="tab" aria-selected="true" id="b-tab-write" aria-controls="b-write">Write</button>
                        <button type="button" role="tab" aria-selected="false" id="b-tab-preview" aria-controls="b-preview">Preview</button>
                    </div>
                    <span class="sep"></span>
                    <button type="button" class="be-tool" data-md="h2" title="Section heading (##)">H2</button>
                    <button type="button" class="be-tool" data-md="h3" title="Smaller heading (###)">H3</button>
                    <button type="button" class="be-tool" data-md="bold" title="Bold (Ctrl+B)"><b>B</b></button>
                    <button type="button" class="be-tool" data-md="italic" title="Italic (Ctrl+I)"><i>I</i></button>
                    <span class="sep"></span>
                    <button type="button" class="be-tool" data-md="ul" title="Bullet list" aria-label="Bullet list"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M9 6h11M9 12h11M9 18h11"/><circle cx="4" cy="6" r="1"/><circle cx="4" cy="12" r="1"/><circle cx="4" cy="18" r="1"/></svg></button>
                    <button type="button" class="be-tool" data-md="ol" title="Numbered steps" aria-label="Numbered steps"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M10 6h10M10 12h10M10 18h10M4 4v4M3 18h3l-3 3h3M3 12h2v-1"/></svg></button>
                    <button type="button" class="be-tool" data-md="quote" title="Quote or tip" aria-label="Quote or tip"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 5v14M9 8h11M9 12h11M9 16h7"/></svg></button>
                    <button type="button" class="be-tool" data-md="link" title="Link" aria-label="Link"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/></svg></button>
                    <button type="button" class="be-tool" data-md="math" title="Maths ($ … $)">$x$</button>
                    <label class="be-tool" for="b-pic" title="Insert a picture" aria-label="Insert a picture"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="m21 16-5-5-9 9"/></svg></label>
                    <input type="file" id="b-pic" accept="image/jpeg,image/png,image/webp,image/gif" class="visually-hidden">
                    <span class="grow"></span>
                    <?php if ($aiOn): ?><button type="button" class="btn btn-sm" id="b-ai" aria-expanded="false" aria-controls="b-ai-box">Write a draft with AI</button><?php endif; ?>
                </div>

                <?php if ($aiOn): ?>
                    <div class="be-ai" id="b-ai-box" hidden>
                        <label class="form-label" for="b-notes" style="margin: 0;">Notes for the AI (optional): points to cover, the exam, the level</label>
                        <textarea id="b-notes" class="form-control" rows="3" maxlength="2000"></textarea>
                        <div class="row">
                            <button type="button" class="btn btn-primary btn-sm" id="b-ai-go">Write the draft</button>
                            <span class="hint" id="b-ai-status" role="status" style="margin: 0;"></span>
                        </div>
                        <p class="hint" style="margin: 0;">The draft replaces the summary and the article. Read every line before publishing: check each exam fact and every number.</p>
                    </div>
                <?php endif; ?>

                <div id="b-write" role="tabpanel" aria-labelledby="b-tab-write">
                    <label class="visually-hidden" for="b-body">Article</label>
                    <textarea id="b-body" name="body" class="be-body" rows="22" placeholder="Start with two or three sentences that answer the title. Then use ## headings for the sections."><?= e($vals['body']) ?></textarea>
                </div>
                <div id="b-preview" role="tabpanel" aria-labelledby="b-tab-preview" class="be-preview" hidden>
                    <h1 class="be-pv-title" id="b-pv-title"></h1>
                    <p class="be-pv-sum" id="b-pv-sum"></p>
                    <img class="be-pv-cover" id="b-pv-cover" alt="" hidden>
                    <div class="be-article" id="b-pv-body"></div>
                </div>
                <p class="be-status" id="b-pic-status" role="status"></p>
                <details class="be-help">
                    <summary>How to format the article</summary>
                    <pre>## A section heading (phrase it as a question)
### A smaller heading
A paragraph is lines of text; leave an empty line between paragraphs.
- a bullet point
1. a numbered step
&gt; a quote or a tip, set apart
**bold**   *italic*   `code`
[words to click](https://example.org)   or a page here: [the exams page](exams)
Maths: $v = u + at$ in a line, or on lines of their own:
$$
v^2 = u^2 + 2as
$$
A picture: use the picture button; it adds a line like
![what the picture shows](uploads/blog/…)</pre>
                </details>
            </div>
        </div>

        <aside class="be-aside">
            <div class="panel">
                <div class="panel-head">Publishing</div>
                <div class="panel-body" style="display: grid; gap: var(--space-3);">
                    <div class="be-seg" role="radiogroup" aria-label="Status">
                        <label><input type="radio" name="status" value="draft"<?= !$isPublished ? ' checked' : '' ?>><span>Draft</span></label>
                        <label><input type="radio" name="status" value="published"<?= $isPublished ? ' checked' : '' ?>><span>Published</span></label>
                    </div>
                    <div class="form-group" style="margin: 0;">
                        <label class="form-label" for="b-when">Publish date</label>
                        <input type="datetime-local" id="b-when" name="published_at" class="form-control" value="<?= e($whenValue) ?>">
                    </div>
                    <p class="be-when-note" id="b-when-note">
                        <?= $isPublished ? 'Readers see it once saved.' : 'Only staff can see a draft, through Preview.' ?>
                    </p>
                    <div class="be-save">
                        <button type="submit" class="btn btn-primary" id="b-save"><?= $isPublished ? 'Save and publish' : 'Save draft' ?></button>
                        <span class="be-dirty" id="b-dirty" hidden>Changes not saved yet</span>
                        <span class="be-kbd">Ctrl + S saves</span>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head be-card-head"><span>Cover picture</span><span class="cell-sub">optional</span></div>
                <div class="panel-body" style="display: grid; gap: var(--space-2);">
                    <label class="be-drop<?= !empty($post['cover_image']) ? ' has-pic' : '' ?>" id="b-cover-drop">
                        <input type="file" id="b-cover" name="cover" accept="image/jpeg,image/png,image/webp" aria-label="Cover picture">
                        <?php if (!empty($post['cover_image'])): ?><img src="<?= e(image_url($post['cover_image'])) ?>" alt="" id="b-cover-img" data-saved="1"><?php else: ?><img alt="" id="b-cover-img" hidden><?php endif; ?>
                        <span class="ratio"><span><b>Choose or drop a picture</b>16:9, at least 600 pixels wide</span></span>
                    </label>
                    <?php if (!empty($post['cover_image'])): ?>
                        <label class="hint" style="margin: 0;"><input type="checkbox" name="remove_cover" value="1" id="b-cover-remove"> Remove the cover picture</label>
                    <?php endif; ?>
                    <p class="hint" style="margin: 0;">Shown on the blog list and when the link is shared. Click the picture to replace it.</p>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head">Details</div>
                <div class="panel-body">
                    <div class="form-group">
                        <label class="form-label" for="b-slug">Web address</label>
                        <div class="be-slug"><span>blog/</span><input type="text" id="b-slug" name="slug" class="form-control" maxlength="100" pattern="[a-z0-9-]*" value="<?= e($vals['slug']) ?>" placeholder="made from the title"></div>
                        <p class="hint">Lower-case letters, digits and hyphens. Changing it later breaks links people have shared.</p>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="b-cat">Category</label>
                        <input type="text" id="b-cat" name="category" class="form-control" maxlength="60" list="b-cats" value="<?= e($vals['category']) ?>">
                        <datalist id="b-cats"><?php foreach ($cats as $cat): ?><option value="<?= e($cat) ?>"><?php endforeach; ?></datalist>
                    </div>
                    <div class="form-group" style="margin-bottom: 0;">
                        <label class="form-label" for="b-author">Author shown</label>
                        <input type="text" id="b-author" name="author_name" class="form-control" maxlength="120" value="<?= e($vals['author_name']) ?>">
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head">In search results</div>
                <div class="panel-body">
                    <div class="be-serp" aria-hidden="true">
                        <div class="be-serp-url" id="b-serp-url"></div>
                        <div class="be-serp-title" id="b-serp-title"></div>
                        <p class="be-serp-desc" id="b-serp-desc"></p>
                    </div>
                    <p class="hint" style="margin-bottom: 0;">A likely look; search engines choose the final words themselves.</p>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head">Before publishing</div>
                <div class="panel-body">
                    <ul class="be-checks" id="b-checks">
                        <li data-check="summary" class="is-must"><span>A summary<small>Needed to publish</small></span></li>
                        <li data-check="title"><span>Title fits a search result<small>Under 65 characters is shown whole</small></span></li>
                        <li data-check="headings"><span>Sections with ## headings</span></li>
                        <li data-check="length"><span>At least 300 words</span></li>
                        <li data-check="alts"><span>Every picture says what it shows</span></li>
                        <li data-check="cover"><span>A cover picture</span></li>
                    </ul>
                    <p class="hint" style="margin-bottom: 0;">Advice only, apart from the summary. Check every fact and number yourself.</p>
                </div>
            </div>
        </aside>
    </div>
</form>

<script src="<?= e(asset_url('assets/vendor/katex/katex.min.js')) ?>" defer></script>
<script src="<?= e(asset_url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" defer></script>
<script src="<?= e(asset_url('assets/js/blog-editor.js')) ?>" defer></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
