<?php
require_once __DIR__ . '/../config/config.php';

Student::requireStudent();

$mode = $_GET['mode'] ?? 'practice';
if (!in_array($mode, ['practice', 'mock'])) {
    $mode = 'practice';
}

$categories = [];
$patterns = [];

if ($mode === 'practice') {
    $chapters = Db::all(
        'SELECT c.id, c.name, c.category, c.subject_id, s.name AS subject_name, COUNT(q.id) as q_count
           FROM chapters c
           JOIN subjects s ON s.id = c.subject_id AND s.is_active = 1
           LEFT JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1
          WHERE c.is_visible = 1
          GROUP BY c.id, c.name, c.category, c.subject_id, s.name
          ORDER BY c.category, c.sort_order, c.name'
    );
    // The subjects a student can actually practise: active, with at
    // least one visible chapter. Asked for only when there is more
    // than one, so a Physics-only institute sees the page unchanged.
    $practiceSubjects = [];
    foreach ($chapters as $c) {
        $categories[$c['category']][] = $c;
        $practiceSubjects[(int)$c['subject_id']] = $c['subject_name'];
    }
    asort($practiceSubjects);
} else {
    $patterns = Pattern::active('mock');
    $distinctCats = Db::all('SELECT DISTINCT category FROM chapters WHERE is_visible = 1 ORDER BY category');
    foreach ($distinctCats as $cat) {
        $categories[] = $cat['category'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Select Test - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(url('assets/css/tokens.css')) ?>">
    <style>
        body {
            font-family: var(--font-ui);
            background-color: var(--s-page);
            background-image: radial-gradient(circle at 100% 0%, var(--s-primary-soft), transparent 40%),
                              radial-gradient(circle at 0% 100%, var(--s-primary-soft), transparent 40%);
            color: var(--s-ink);
            margin: 0;
            padding: var(--space-4) 0;
            min-height: 100vh;
        }
        .container {
            max-width: 800px;
            margin: 0 auto;
            padding: 0 var(--space-4);
        }
        .header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: var(--space-6);
            background: var(--s-card);
            padding: var(--space-4) var(--space-5);
            border-radius: var(--s-radius-lg);
            box-shadow: var(--shadow-sm);
            border: 1px solid var(--s-line-soft);
        }
        .header h1 {
            margin: 0;
            font-size: 24px;
            font-weight: 700;
            background: linear-gradient(135deg, var(--s-primary), var(--accent));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }
        .tabs {
            display: flex;
            background: var(--s-line-soft);
            border-radius: var(--s-radius);
            padding: 4px;
            margin-bottom: var(--space-6);
        }
        .tab {
            flex: 1;
            text-align: center;
            padding: 12px;
            color: var(--s-ink-dim);
            text-decoration: none;
            font-weight: 600;
            border-radius: calc(var(--s-radius) - 2px);
            transition: all 0.2s ease;
        }
        .tab:hover {
            color: var(--s-ink);
        }
        .tab.active {
            background: var(--s-card);
            color: var(--s-primary);
            box-shadow: var(--shadow-sm);
        }
        .card {
            background: var(--s-card);
            border-radius: var(--s-radius-lg);
            box-shadow: var(--shadow-sm);
            margin-bottom: var(--space-4);
            overflow: hidden;
            border: 1px solid var(--s-line-soft);
            transition: box-shadow 0.3s ease;
        }
        .card:hover {
            box-shadow: var(--shadow-md);
        }
        .card-header {
            padding: var(--space-4) var(--space-5);
            background: var(--s-sunken);
            border-bottom: 1px solid var(--s-line-soft);
            font-weight: 700;
            font-size: 16px;
            color: var(--s-ink);
        }
        .item-list {
            list-style: none;
            padding: 0;
            margin: 0;
        }
        .item-list li {
            border-bottom: 1px solid var(--s-line-soft);
        }
        .item-list li:last-child {
            border-bottom: none;
        }
        .item-list a {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: var(--space-4) var(--space-5);
            color: var(--s-ink);
            text-decoration: none;
            transition: background 0.2s ease, padding-left 0.2s ease;
        }
        .item-list a:hover {
            background: var(--s-primary-soft);
            padding-left: calc(var(--space-5) + 4px);
        }
        .badge {
            background: var(--s-sunken);
            border: 1px solid var(--s-line);
            padding: 4px 10px;
            border-radius: var(--radius-pill);
            font-size: 12px;
            font-weight: 600;
            color: var(--s-ink-dim);
            transition: all 0.2s ease;
        }
        .item-list a:hover .badge {
            background: var(--s-card);
            border-color: var(--s-primary);
            color: var(--s-primary);
        }
        .pattern-desc {
            font-size: 13px;
            color: var(--s-ink-dim);
            margin-top: 4px;
        }
        .form-group {
            margin-bottom: var(--space-5);
        }
        .form-label {
            display: block;
            font-weight: 600;
            margin-bottom: var(--space-3);
            color: var(--s-ink);
        }
        .form-select {
            width: 100%;
            padding: var(--space-3);
            border-radius: var(--s-radius);
            border: 1px solid var(--s-line);
            background: var(--s-sunken);
            color: var(--s-ink);
            font-size: 16px;
            font-family: inherit;
            outline: none;
            transition: all 0.2s ease;
            appearance: none;
            background-image: url("data:image/svg+xml;charset=UTF-8,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%234b5563' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3e%3cpolyline points='6 9 12 15 18 9'%3e%3c/polyline%3e%3c/svg%3e");
            background-repeat: no-repeat;
            background-position: right 12px center;
            background-size: 16px;
            box-sizing: border-box;
        }
        .form-select:focus {
            border-color: var(--s-primary);
            box-shadow: 0 0 0 3px var(--s-primary-soft);
        }
        .btn-large {
            display: block;
            width: 100%;
            text-align: center;
            background: linear-gradient(135deg, var(--s-primary), var(--accent));
            color: var(--s-on-primary);
            border: none;
            padding: var(--space-4);
            border-radius: var(--s-radius);
            font-size: 16px;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .btn-large:hover:not(:disabled) {
            transform: translateY(-2px);
            box-shadow: var(--shadow-md);
        }
        .btn-large:disabled {
            background: var(--s-line);
            color: var(--s-ink-dim);
            cursor: not-allowed;
            background-image: none;
            transform: none;
            box-shadow: none;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1 style="margin: 0;">Select Test</h1>
            <div style="font-size: 14px; color: var(--s-ink-dim);">
                Welcome, <?= e($_SESSION['student']['name']) ?>
                <?php if (Student::id() !== null): ?>
                    · <a href="<?= e(url('student/home.php')) ?>" style="color: var(--s-primary); font-weight: 600;">My tests</a>
                <?php endif; ?>
            </div>
        </div>

        <div class="tabs">
            <a href="?mode=practice" class="tab <?= $mode === 'practice' ? 'active' : '' ?>">Chapter Practice</a>
            <a href="?mode=mock" class="tab <?= $mode === 'mock' ? 'active' : '' ?>">Mock Papers</a>
        </div>

        <?php if ($mode === 'practice'): ?>
            <?php if (!$categories): ?>
                <div class="card" style="padding: var(--space-6); text-align: center; color: var(--s-ink-dim);">
                    No chapters available for practice yet.
                </div>
            <?php else: ?>
                <div class="card" style="padding: var(--space-6);">
                    <form action="instructions.php" method="GET">
                        <input type="hidden" name="mode" value="practice">
                        <?php if (count($practiceSubjects) > 1): ?>
                            <div class="form-group">
                                <label class="form-label" for="subject-select">Subject</label>
                                <select id="subject-select" class="form-select">
                                    <option value="">-- Choose Subject --</option>
                                    <?php foreach ($practiceSubjects as $subId => $subName): ?>
                                        <option value="<?= (int)$subId ?>"><?= e($subName) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endif; ?>
                        <div class="form-group">
                            <label class="form-label" for="exam-type">1. Select Exam Type</label>
                            <select id="exam-type" class="form-select">
                                <option value="">-- Choose Exam Type --</option>
                                <?php foreach (array_keys($categories) as $cat): ?>
                                    <option value="<?= e($cat) ?>"><?= e($cat) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="chapter-select">2. Choose Chapter</label>
                            <select id="chapter-select" name="chapter_id" class="form-select" disabled>
                                <option value="">-- First Choose Exam Type --</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="level-select">3. Select Level</label>
                            <select id="level-select" name="level" class="form-select" disabled>
                                <option value="">-- First Choose Chapter --</option>
                                <option value="easy">Easy</option>
                                <option value="medium">Medium</option>
                                <option value="hard">Hard</option>
                                <option value="mixed">Mixed</option>
                            </select>
                            <div style="margin-top: 6px; font-size: 13px; color: var(--s-ink-dim);">
                                Easy, Medium and Hard give questions of that level. Mixed gives some of each, the way a real paper does.
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="count-select">4. Number of questions</label>
                            <select id="count-select" name="count" class="form-select">
                                <option value="">Standard length</option>
                                <?php foreach (Attempt::PRACTICE_COUNTS as $n): ?>
                                    <option value="<?= (int)$n ?>"><?= (int)$n ?> questions</option>
                                <?php endforeach; ?>
                            </select>
                            <div style="margin-top: 6px; font-size: 13px; color: var(--s-ink-dim);">
                                The time allowed grows or shrinks with the number of questions. The next page shows both before you start.
                            </div>
                        </div>
                        <button type="submit" id="btn-start" class="btn-large" disabled>Start Practice Test</button>
                    </form>
                </div>
                
                <script>
                    const categoriesData = <?= json_encode($categories, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                    const examSelect = document.getElementById('exam-type');
                    const chapterSelect = document.getElementById('chapter-select');
                    const levelSelect = document.getElementById('level-select');
                    const btnStart = document.getElementById('btn-start');
                    
                    // Present only when there is more than one subject.
                    const subjectSelect = document.getElementById('subject-select');

                    function chaptersFor(cat) {
                        const list = categoriesData[cat] || [];
                        if (!subjectSelect) return list;
                        return list.filter(function(chap) {
                            return String(chap.subject_id) === subjectSelect.value;
                        });
                    }

                    if (subjectSelect) {
                        examSelect.disabled = true;
                        subjectSelect.addEventListener('change', function() {
                            examSelect.disabled = !this.value;
                            examSelect.value = '';
                            examSelect.dispatchEvent(new Event('change'));
                        });
                    }

                    function updateBtnStart() {
                        btnStart.disabled = !(examSelect.value && chapterSelect.value && levelSelect.value);
                    }

                    examSelect.addEventListener('change', function() {
                        const selectedCat = this.value;
                        chapterSelect.innerHTML = '<option value="">-- Choose Chapter --</option>';
                        levelSelect.disabled = true;
                        levelSelect.value = "";
                        updateBtnStart();
                        
                        if (selectedCat && chaptersFor(selectedCat).length === 0) {
                            chapterSelect.innerHTML = '<option value="">-- No chapters for this subject here --</option>';
                            chapterSelect.disabled = true;
                        } else if (selectedCat && categoriesData[selectedCat]) {
                            chaptersFor(selectedCat).forEach(function(chap) {
                                const opt = document.createElement('option');
                                opt.value = chap.id;
                                opt.textContent = chap.name;
                                if (parseInt(chap.q_count, 10) === 0) {
                                    opt.disabled = true;
                                }
                                chapterSelect.appendChild(opt);
                            });
                            chapterSelect.disabled = false;
                        } else {
                            chapterSelect.innerHTML = '<option value="">-- First Choose Exam Type --</option>';
                            chapterSelect.disabled = true;
                        }
                    });
                    
                    chapterSelect.addEventListener('change', function() {
                        if (this.value) {
                            levelSelect.disabled = false;
                            if (levelSelect.options[0].value === "") {
                                levelSelect.options[0].textContent = "-- Choose Level --";
                            }
                        } else {
                            levelSelect.disabled = true;
                            levelSelect.value = "";
                            if (levelSelect.options[0].value === "") {
                                levelSelect.options[0].textContent = "-- First Choose Chapter --";
                            }
                        }
                        updateBtnStart();
                    });
                    
                    levelSelect.addEventListener('change', updateBtnStart);
                </script>
            <?php endif; ?>
        <?php else: ?>
            <?php if (!$patterns): ?>
                <div class="card" style="padding: var(--space-6); text-align: center; color: var(--s-ink-dim);">
                    No mock papers available yet.
                </div>
            <?php else: ?>
                <p style="margin: 0 0 var(--space-4); font-size: 14px; color: var(--s-ink-dim);">
                    A mock paper is a full, timed test. The clock starts when you press Start and cannot be paused.
                    A paper with opening and closing times can be taken only between them.
                </p>
                <?php foreach ($categories as $cat):
                    // A paper tied to an exam type is listed under that one
                    // only; an untied one under every type, as before.
                    $catPatterns = array_filter($patterns, static fn(array $p): bool =>
                        empty($p['category']) || $p['category'] === $cat);
                    if (!$catPatterns) continue;
                ?>
                    <div class="card">
                        <div class="card-header"><?= e($cat) ?> Mock Papers</div>
                        <ul class="item-list">
                            <?php foreach ($catPatterns as $p):
                                $schedule = Pattern::scheduleLabel($p);
                            ?>
                                <li>
                                    <a href="<?= e(url('student/instructions.php?mode=mock&pattern_id=' . $p['id'] . '&category=' . urlencode($cat))) ?>">
                                        <div>
                                            <div style="font-weight: 500;"><?= e($p['name']) ?></div>
                                            <?php if ($p['description']): ?>
                                                <div class="pattern-desc"><?= e($p['description']) ?></div>
                                            <?php endif; ?>
                                            <?php if ($schedule !== null): ?>
                                                <div class="pattern-desc"><?= e($schedule) ?></div>
                                            <?php endif; ?>
                                        </div>
                                        <span class="badge"><?= $p['duration_min'] ?> min</span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</body>
</html>
