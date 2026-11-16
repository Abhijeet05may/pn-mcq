<?php

/**
 * Course pages: one public page per course, for the admin and the super
 * admin. Each course is listed with its page's state; open one to write
 * it (course_page_edit.php). The rules are in lib/CoursePage.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('course_pages');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'delete') {
        CoursePage::delete((int)($_POST['course_id'] ?? 0));
        flash('Course page deleted. The course itself is unchanged.');
    }
    redirect('admin/course_pages.php');
}

$rows = CoursePage::forStaff();
$live = count(array_filter($rows, static fn($r) => $r['status'] === 'published' && (int)$r['is_active'] === 1));

$pageTitle = 'Course pages';
$area      = AREA_ADMIN;
$navKey    = 'course-pages';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
    <div class="panel-body">
        <span class="hint" style="margin: 0;"><?= $live ?> of <?= count($rows) ?> course<?= count($rows) === 1 ? '' : 's' ?> have a published page.
            <?php if ($live > 0): ?>They appear at <a href="<?= e(url('courses/')) ?>" target="_blank" rel="noopener">courses/</a>, in the site's menu and in the sitemap.<?php endif; ?></span>
    </div>
</div>

<div class="panel">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Course</th><th>Page</th><th>Status</th><th>Facts checked</th><th>Last change</th><th class="actions">Actions</th></tr></thead>
            <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="6" class="empty-state">No courses yet. The super admin adds them on Courses.</td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $r): $has = $r['slug'] !== null; $on = (int)$r['is_active'] === 1; ?>
                    <tr>
                        <td>
                            <span class="cell-main"><?= e($r['name']) ?></span>
                            <?php if (!$on): ?><span class="cell-sub">Course switched off: its page is not shown</span><?php endif; ?>
                        </td>
                        <td><?= $has ? e($r['headline']) . '<span class="cell-sub">courses/' . e($r['slug']) . '</span>' : '<span class="cell-sub">No page yet</span>' ?></td>
                        <td>
                            <?php if (!$has): ?><span class="cell-sub">—</span>
                            <?php elseif ($r['status'] === 'published' && $on): ?><span class="pill pill-ok">Published</span>
                            <?php elseif ($r['status'] === 'published'): ?><span class="pill">Published, hidden</span>
                            <?php else: ?><span class="pill pill-warn">Draft</span><?php endif; ?>
                        </td>
                        <td class="cell-sub"><?= $r['checked_on'] ? e(date('j M Y', strtotime((string)$r['checked_on']))) : '—' ?></td>
                        <td class="cell-sub"><?= $r['updated_at'] ? e(fmt_datetime((string)$r['updated_at'])) . ($r['updated_by'] ? ', ' . e($r['updated_by']) : '') : '—' ?></td>
                        <td class="actions">
                            <div class="actions-wrap">
                                <a class="btn btn-sm<?= $has ? '' : ' btn-primary' ?>" href="<?= e(url('admin/course_page_edit.php?course=' . (int)$r['course_id'])) ?>"><?= $has ? 'Edit' : 'Write the page' ?></a>
                                <?php if ($has && $on): ?>
                                    <a class="btn btn-sm" href="<?= e(url('courses/' . $r['slug']) . ($r['status'] === 'published' ? '' : '?preview=1')) ?>" target="_blank" rel="noopener"><?= $r['status'] === 'published' ? 'View' : 'Preview' ?></a>
                                <?php endif; ?>
                                <?php if ($has): ?>
                                    <form method="post" action="course_pages.php" class="inline-form" onsubmit="return confirm('Delete this course page? The course and its tests are not touched.');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="course_id" value="<?= (int)$r['course_id'] ?>">
                                        <button type="submit" name="action" value="delete" class="btn btn-sm btn-danger">Delete</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
