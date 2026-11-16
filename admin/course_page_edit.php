<?php

/**
 * Write or edit one course's public page (lib/CoursePage.php). A course
 * with no page opens with a starting draft made from what the site knows
 * of it; nothing is saved until Save. Pictures go through the blog's
 * uploader (blog_upload.php); the body is the blog's Markdown.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('course_pages');

$courseId = (int)($_GET['course'] ?? $_POST['course'] ?? 0);
$course = Course::byId($courseId);
if ($courseId <= 0 || !$course) {
    flash('That course is no longer here.', 'error');
    redirect('admin/course_pages.php');
}
$page = CoursePage::find($courseId);
$fresh = $page === null;
$vals = $page ?? CoursePage::starter($courseId);
$errors = [];
$me = Auth::user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach (['headline', 'slug', 'summary', 'body', 'official_url', 'checked_on', 'status'] as $k) {
        $vals[$k] = (string)($_POST[$k] ?? '');
    }
    $zip = static fn(array $a, array $b): array => array_map(null, array_values($a), array_pad(array_values($b), count($a), ''));
    $vals['facts'] = $zip((array)($_POST['facts_label'] ?? []), (array)($_POST['facts_value'] ?? []));
    $vals['faq'] = $zip((array)($_POST['faq_q'] ?? []), (array)($_POST['faq_a'] ?? []));
    try {
        CoursePage::save($courseId, $_POST, (string)($me['name'] ?? 'Staff'));
        $saved = CoursePage::find($courseId);
        flash($saved['status'] === 'published'
            ? ((int)$course['is_active'] === 1 ? 'Page saved and published.' : 'Page saved. It shows once the course is switched on again.')
            : 'Draft saved. Visitors cannot see it yet.');
        redirect('admin/course_page_edit.php?course=' . $courseId);
    } catch (RuntimeException $e) {
        $errors = explode("\n", error_text($e));
    }
}

// Every row is drawn, so the form works without the script; the script
// hides the empty ones behind "Add".
$facts = array_pad(array_slice((array)$vals['facts'], 0, CoursePage::FACTS_MAX), CoursePage::FACTS_MAX, ['', '']);
$faq = array_pad(array_slice((array)$vals['faq'], 0, CoursePage::FAQ_MAX), CoursePage::FAQ_MAX, ['', '']);

$pageTitle = 'Course page: ' . $course['short_name'];
$area      = AREA_ADMIN;
$navKey    = 'course-pages';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .cp-row[hidden] { display: none; }
    .cp-rows .cp-row + .cp-row { margin-top: 4px; }
</style>

<?php if ($errors): ?>
    <div class="notice notice-error"><strong>Please check the page.</strong><ul style="margin: 6px 0 0;"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php elseif ($fresh): ?>
    <div class="notice notice-info">A starting draft, made from the course's name, subjects and practice marking. Add the exam's own facts and check each one against the official notice. Nothing is saved until you press Save.</div>
<?php endif; ?>
<?php if ((int)$course['is_active'] !== 1): ?>
    <div class="notice notice-warn">This course is switched off, so its page is not shown on the site, even when published.</div>
<?php endif; ?>

<form method="post" action="course_page_edit.php?course=<?= $courseId ?>" id="course-page-form" data-upload="<?= e(url('admin/blog_upload.php')) ?>" data-ai="<?= e(url('admin/course_page_ai.php')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="course" value="<?= $courseId ?>">

    <div class="panel">
        <div class="panel-head panel-head-split">
            <span><?= e($course['name']) ?></span>
            <?php if (!$fresh && (int)$course['is_active'] === 1): ?><a class="btn btn-sm" href="<?= e(url('courses/' . $page['slug']) . ($page['status'] === 'published' ? '' : '?preview=1')) ?>" target="_blank" rel="noopener"><?= $page['status'] === 'published' ? 'View on the site' : 'Preview' ?></a><?php endif; ?>
        </div>
        <div class="panel-body">
            <div class="form-group">
                <label class="form-label" for="cp-headline">Heading</label>
                <input type="text" id="cp-headline" name="headline" class="form-control" maxlength="<?= CoursePage::HEADLINE_MAX ?>" required value="<?= e($vals['headline']) ?>">
                <p class="hint">What a student would search for, such as "SSC CGL mock tests and chapter practice".</p>
            </div>
            <div class="form-group">
                <label class="form-label" for="cp-slug">Web address</label>
                <input type="text" id="cp-slug" name="slug" class="form-control" maxlength="100" pattern="[a-z0-9-]*" value="<?= e($vals['slug']) ?>" placeholder="made from the course's short name if left empty">
                <p class="hint">courses/<span id="cp-slug-show"><?= e($vals['slug']) ?></span>. Lower-case letters, digits and hyphens. Changing it later breaks links people have shared.</p>
            </div>
            <div class="form-group">
                <label class="form-label" for="cp-summary">Summary <span class="cell-sub" id="cp-summary-count"></span></label>
                <textarea id="cp-summary" name="summary" class="form-control" rows="2" maxlength="<?= CoursePage::SUMMARY_MAX ?>"><?= e($vals['summary']) ?></textarea>
                <p class="hint">One or two sentences: what the course is and what a student can do here. Shown in search results and on the course list.</p>
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">Facts at a glance</div>
        <div class="panel-body">
            <p class="hint" style="margin-top: 0;">Short label and value, such as "Questions · 100", "Time · 60 minutes", "Marking · +2 / −0.5". Up to <?= CoursePage::FACTS_MAX ?>. Only facts you have checked.</p>
            <div class="cp-rows" data-rows="facts">
                <?php foreach ($facts as $i => [$l, $v]): ?>
                    <div class="field-row cp-row">
                        <div class="form-group"><input type="text" name="facts_label[]" class="form-control" maxlength="40" value="<?= e($l) ?>" placeholder="Label" aria-label="Fact <?= $i + 1 ?> label"></div>
                        <div class="form-group grow-2"><input type="text" name="facts_value[]" class="form-control" maxlength="80" value="<?= e($v) ?>" placeholder="Value" aria-label="Fact <?= $i + 1 ?> value"></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <button type="button" class="btn btn-sm cp-add" data-for="facts" hidden>Add a fact</button>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head panel-head-split">
            <span>The page</span>
            <span style="display: flex; gap: 8px; flex-wrap: wrap;"><label class="btn btn-sm" for="cp-pic">Insert a picture</label>
                <input type="file" id="cp-pic" accept="image/jpeg,image/png,image/webp,image/gif" class="visually-hidden">
                <?php if (Ai::enabled()): ?><button type="button" class="btn btn-sm" id="cp-ai">Write a draft with AI</button><?php endif; ?></span>
        </div>
        <div class="panel-body">
            <?php if (Ai::enabled()): ?>
                <div class="form-group" id="cp-ai-box" hidden>
                    <label class="form-label" for="cp-notes">Notes for the AI (optional): what to cover, the level, the year of the pattern</label>
                    <textarea id="cp-notes" class="form-control" rows="3" maxlength="2000"></textarea>
                    <p class="hint">The draft replaces the heading, summary, text, facts and questions, and clears the date the facts were checked. Check every exam fact and number against the official notice before publishing.</p>
                    <button type="button" class="btn btn-primary btn-sm" id="cp-ai-go">Write the draft</button>
                    <span class="hint" id="cp-ai-status" role="status"></span>
                </div>
            <?php endif; ?>
            <div class="form-group">
                <label class="form-label" for="cp-body">Text</label>
                <textarea id="cp-body" name="body" class="form-control" rows="18" style="font-family: var(--font-mono, monospace); font-size: 14px;"><?= e($vals['body']) ?></textarea>
                <p class="hint" id="cp-pic-status" role="status">Formatted like a blog post: "## " for a heading, "- " for a point, an empty line between paragraphs, maths between dollar signs. The live counts, the chapter list and the buttons to practise are added to the page by the site.</p>
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">Questions students ask</div>
        <div class="panel-body">
            <p class="hint" style="margin-top: 0;">Up to <?= CoursePage::FAQ_MAX ?>. Shown on the page and to search engines as a FAQ.</p>
            <div class="cp-rows" data-rows="faq">
                <?php foreach ($faq as $i => [$q, $a]): ?>
                    <div class="cp-row">
                        <div class="form-group"><input type="text" name="faq_q[]" class="form-control" maxlength="200" value="<?= e($q) ?>" placeholder="Question" aria-label="Question <?= $i + 1 ?>"></div>
                        <div class="form-group"><textarea name="faq_a[]" class="form-control" rows="2" maxlength="1500" placeholder="Answer" aria-label="Answer <?= $i + 1 ?>"><?= e($a) ?></textarea></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <button type="button" class="btn btn-sm cp-add" data-for="faq" hidden>Add a question</button>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">Checking and publishing</div>
        <div class="panel-body">
            <div class="field-row">
                <div class="form-group grow-2">
                    <label class="form-label" for="cp-url">Official website (optional)</label>
                    <input type="url" id="cp-url" name="official_url" class="form-control" maxlength="255" value="<?= e($vals['official_url'] ?? '') ?>" placeholder="https://">
                    <p class="hint">Where students can confirm the facts, such as the exam body's notice page.</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="cp-checked">Facts checked on</label>
                    <input type="date" id="cp-checked" name="checked_on" class="form-control" max="<?= e(date('Y-m-d')) ?>" value="<?= e((string)($vals['checked_on'] ?? '')) ?>">
                    <p class="hint">Needed to publish; printed on the page.</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="cp-status">Status</label>
                    <select id="cp-status" name="status" class="form-control">
                        <option value="draft"<?= ($vals['status'] ?? 'draft') !== 'published' ? ' selected' : '' ?>>Draft: only staff can see it</option>
                        <option value="published"<?= ($vals['status'] ?? '') === 'published' ? ' selected' : '' ?>>Published</option>
                    </select>
                    <p class="hint">&nbsp;</p>
                </div>
            </div>
            <div class="row">
                <button type="submit" class="btn btn-primary">Save</button>
                <a class="btn" href="<?= e(url('admin/course_pages.php')) ?>">Back to course pages</a>
            </div>
        </div>
    </div>
</form>

<script src="<?= e(asset_url('assets/js/course-page-editor.js')) ?>"></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
