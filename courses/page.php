<?php

/**
 * One course's page, at courses/<slug> (rewritten here in .htaccess).
 * Written by the institute (admin/course_page_edit.php); the counts, the
 * chapter list and the buttons are the site's own, worked out live. A
 * draft answers 404 except to signed-in staff previewing it (?preview=1),
 * and then it is noindex. A switched-off course has no page.
 *
 * The body is Blog::render()'s HTML: escaped, with only the tags it adds.
 * Facts and FAQ are plain text. KaTeX is loaded only when the body has maths.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/public_shell.php';
Features::guard('course_pages');

$slug = (string)($_GET['s'] ?? '');
$preview = isset($_GET['preview']) && Auth::check();
$page = preg_match('/^[a-z0-9-]{1,100}$/', $slug) ? CoursePage::bySlug($slug, $preview) : null;
if (!$page) {
    http_response_code(404);
    header('X-Robots-Tag: noindex');
    pub_open(['key' => PublicSite::has('courses') ? 'courses' : 'home', 'title' => 'Course not found | {brand}', 'description' => 'This course page is not here. It may have moved.',
        'crumbs' => PublicSite::has('courses') ? [['Courses', PublicSite::abs('courses')], 'Not found'] : ['Not found'], 'robots' => 'noindex, follow']);
    pub_page_head('Courses', 'This course page is not here', 'It may have moved, or the address may be mistyped.');
    echo '<div class="h-wrap">';
    PublicSite::has('courses') ? pub_more('courses', 'See every course') : pub_more('home', 'Go to the homepage');
    echo '</div>';
    pub_close();
    exit;
}

$x = PublicSite::ctx();
$course = (string)$page['course_name'];
$self = public_url(CoursePage::path($page));
$stats = CoursePage::stats($course);
$updated = substr((string)($page['updated_at'] ?: $page['created_at']), 0, 10);
$hasMath = str_contains((string)$page['body'], '$');
$practiceUrl = url('student/select.php?mode=practice&exam=' . rawurlencode($course));
$mockUrl = url('student/select.php?mode=mock&exam=' . rawurlencode($course));
$others = array_values(array_filter($x['coursePages'], static fn($p) => (int)$p['course_id'] !== (int)$page['course_id']));

// The chapters a student of this course practises: its own and any bank it offers.
$sources = ExamBank::sources($course);
$chapters = array_values(array_filter($x['chapterRows'], static fn($r) => in_array($r['category'], $sources, true)));

$head = '';
if ($hasMath) {
    $head = '<link rel="stylesheet" href="' . e(asset_url('assets/vendor/katex/katex.min.css')) . '">'
        . '<script defer src="' . e(asset_url('assets/vendor/katex/katex.min.js')) . '"></script>'
        . '<script defer src="' . e(asset_url('assets/vendor/katex/contrib/auto-render.min.js')) . '"></script>';
}

$ld = [[
    '@type' => 'Course', '@id' => $self . '#course', 'name' => (string)$page['headline'], 'url' => $self,
    'description' => $page['summary'] !== '' ? (string)$page['summary'] : (string)$page['headline'],
    'provider' => ['@id' => public_url('') . '#organization'], 'inLanguage' => 'en-IN',
    'about' => $course, 'isAccessibleForFree' => true,
]];
if ($page['faq']) {
    $ld[] = PublicSite::faqNode($self . '#faq', $page['faq']);
}

pub_open([
    'key'         => 'courses',
    'title'       => $page['headline'] . ' | {brand}',
    'description' => $page['summary'] !== '' ? (string)$page['summary'] : mb_strimwidth(strip_tags(Blog::render((string)$page['body'])), 0, 160, '…'),
    'crumbs'      => [['Courses', PublicSite::abs('courses')], (string)$page['short_name']],
    'canonical'   => $self,
    'updated'     => $updated,
    'robots'      => $page['status'] !== 'published' ? 'noindex, nofollow' : null,
    'head'        => $head,
    'ld'          => $ld,
]);
$crumbs = $GLOBALS['pub_page']['crumbs'] ?? [];
?>
    <section class="h-phero" id="hero-actions" aria-labelledby="page-title">
        <div class="h-wrap">
            <nav class="h-crumbs" aria-label="Breadcrumb">
                <ol>
                    <?php foreach ($crumbs as $i => [$label, $abs]): $last = $i === count($crumbs) - 1; ?>
                        <li><?php if ($last): ?><span aria-current="page"><?= e($label) ?></span><?php else: ?><a href="<?= e($abs) ?>"><?= e($label) ?></a><?php endif; ?></li>
                    <?php endforeach; ?>
                </ol>
            </nav>
            <?php if ($page['status'] !== 'published'): ?><p class="h-note">Preview of a draft. Visitors cannot see this page.</p><?php endif; ?>
            <p class="h-course-head"><?= pub_course_badge($page) ?><span class="h-k"><?= e($course) ?></span></p>
            <h1 id="page-title" class="h-title h-title-sub"><?= e($page['headline']) ?></h1>
            <?php if ($page['summary'] !== ''): ?><p class="h-hero-lead"><?= e($page['summary']) ?></p><?php endif; ?>
            <div class="h-actions h-actions-left">
                <a class="h-btn solid" href="<?= e($practiceUrl) ?>">Practise a chapter<?= pub_icon('arrow') ?></a>
                <?php if ($stats['mocks'] > 0): ?><a class="h-btn ghost" href="<?= e($mockUrl) ?>">Mock papers</a><?php endif; ?>
            </div>
            <p class="h-course-meta">
                <?php if ($stats['chapters'] > 0): ?><span><?= (int)$stats['chapters'] ?> chapter<?= $stats['chapters'] === 1 ? '' : 's' ?> to practise</span><?php endif; ?>
                <?php if ($stats['questions'] > 0): ?><span><?= e(PublicSite::approx($stats['questions'])) ?> questions</span><?php endif; ?>
                <?php if ($stats['mocks'] > 0): ?><span><?= (int)$stats['mocks'] ?> mock paper<?= $stats['mocks'] === 1 ? '' : 's' ?></span><?php endif; ?>
            </p>
        </div>
    </section>

    <section class="h-sec h-sec-tight" aria-labelledby="page-title">
        <div class="h-wrap h-course-grid">
            <article class="h-article-body" id="article-body"><?= Blog::render((string)$page['body']) ?></article>
            <aside>
                <?php if ($page['facts']): ?>
                    <div class="h-card">
                        <h2 class="h-related-title">At a glance</h2>
                        <dl class="h-chips">
                            <?php foreach ($page['facts'] as [$label, $value]): ?>
                                <div><dt><?= e($label) ?></dt><dd><?= e($value) ?></dd></div>
                            <?php endforeach; ?>
                        </dl>
                    </div>
                <?php endif; ?>
                <p class="h-course-checked"><?= pub_icon('calendar') ?> Facts checked on <time datetime="<?= e((string)$page['checked_on']) ?>"><?= e($page['checked_on'] ? date('j F Y', strtotime((string)$page['checked_on'])) : 'not yet') ?></time>.
                    <?php if ($page['official_url']): ?>Confirm them on the <a href="<?= e($page['official_url']) ?>" rel="noopener nofollow" target="_blank">official website</a> before your exam.<?php else: ?>Confirm them in the official notice before your exam.<?php endif; ?></p>
            </aside>
        </div>
    </section>

    <?php if ($chapters): ?>
        <section id="chapters" class="h-sec" aria-labelledby="chapters-title">
            <div class="h-wrap h-prose h-prose-wide">
                <?php pub_h2('chapters-title', 'Chapters', 'Chapters you can practise for ' . $page['short_name'], ''); ?>
                <ul class="h-chapters">
                    <?php foreach ($chapters as $r): ?><li><span><?= e($r['name']) ?></span></li><?php endforeach; ?>
                </ul>
                <p class="h-actions h-actions-left"><a class="h-btn solid" href="<?= e($practiceUrl) ?>">Practise a chapter<?= pub_icon('arrow') ?></a></p>
            </div>
        </section>
    <?php endif; ?>

    <?php
    $forCourse = array_values(array_filter($x['plans'], static fn($pl) => Plans::covers((int)$pl['id'], $course)));
    if ($forCourse): ?>
        <section id="plans" class="h-sec" aria-labelledby="plans-title">
            <div class="h-wrap">
                <?php pub_h2('plans-title', 'Plans', 'Plans for ' . $page['short_name'], 'Start free. A plan is paid once for the days shown and never renews by itself.', true); ?>
                <?php pub_plans($forCourse, false); ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($page['faq']): ?>
        <section id="faq" class="h-sec" aria-labelledby="faq-title">
            <div class="h-wrap">
                <?php pub_h2('faq-title', 'Questions', 'Questions about ' . $page['short_name'], ''); ?>
                <?php pub_faq_list($page['faq'], true); ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($others): ?>
        <section class="h-sec" aria-labelledby="more-title">
            <div class="h-wrap">
                <h2 id="more-title" class="h-related-title">Other courses</h2>
                <ul class="h-courses"><?php foreach (array_slice($others, 0, 3) as $o): ?><li><?php pub_course_card($o); ?></li><?php endforeach; ?></ul>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($hasMath): ?>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                var el = document.getElementById('article-body');
                if (el && window.renderMathInElement) {
                    try {
                        renderMathInElement(el, { delimiters: [{ left: '$$', right: '$$', display: true }, { left: '$', right: '$', display: false }], throwOnError: false });
                    } catch (e) {}
                }
            });
        </script>
    <?php endif; ?>
<?php
pub_cta('Start with one chapter', 'Practise a ' . $page['short_name'] . ' chapter you finished this week, then sit a full mock paper on the clock.');
pub_close();
