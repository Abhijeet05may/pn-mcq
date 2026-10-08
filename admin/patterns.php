<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$patterns = Db::all(
    "SELECT p.*, COUNT(s.id) AS section_count
       FROM exam_patterns p
       LEFT JOIN exam_sections s ON s.pattern_id = p.id
      GROUP BY p.id
      ORDER BY p.mode, p.name"
);

$practicePatterns = [];
$mockPatterns = [];
foreach ($patterns as $p) {
    if ($p['mode'] === 'mock') {
        $mockPatterns[] = $p;
    } else {
        $practicePatterns[] = $p;
    }
}

$pageTitle = 'Exam Patterns';
$area = AREA_ADMIN;
$navKey = 'patterns';
require __DIR__ . '/../includes/header.php';
?>

<h2 style="margin-bottom: var(--space-2); margin-top: 0;">Chapter Practice</h2>
<p style="font-size: 14px; color: var(--text-muted); margin-top: 0; margin-bottom: var(--space-4); line-height: 1.5; max-width: 800px;">
    <strong>How it works:</strong> Chapter Practice patterns define the marking scheme and time limit used when a student practices a single chapter. They are automatically matched to chapters by their <strong>Category</strong> (e.g., JEE Mains). To change how a category is scored, simply <strong>Edit</strong> its corresponding pattern here. (If a category doesn't have a specific pattern, it falls back to the Generic Practice default).
</p>
<div class="panel">
  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr>
          <th>Name</th>
          <th>Category</th>
          <th>Duration</th>
          <th>Status</th>
          <th style="width: 100px; text-align: right;">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($practicePatterns)): ?>
          <tr><td colspan="5" class="empty-state">No chapter practice patterns defined.</td></tr>
        <?php else: ?>
          <?php foreach ($practicePatterns as $p): ?>
            <tr>
              <td style="font-weight: 600;">
                  <?= e($p['name']) ?>
                  <?php if ($p['description']): ?>
                      <div style="font-size: 13px; font-weight: 400; color: var(--text-muted); margin-top: 2px;">
                          <?= e($p['description']) ?>
                      </div>
                  <?php endif; ?>
              </td>
              <td><?= e($p['code']) ?></td>
              <td><?= (int)$p['duration_min'] ?> min</td>
              <td>
                  <?php if ($p['is_active']): ?>
                      <span class="pill pill-ok">Active</span>
                  <?php else: ?>
                      <span class="pill pill-warn">Hidden</span>
                  <?php endif; ?>
              </td>
              <td class="actions" style="text-align: right;">
                <a href="pattern_edit.php?id=<?= $p['id'] ?>" class="btn">Edit</a>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div style="margin-top: var(--space-6); margin-bottom: var(--space-2); display: flex; align-items: center; justify-content: space-between;">
  <h2 style="margin: 0;">Mock Papers</h2>
  <a href="pattern_edit.php?mode=mock" class="btn btn-primary">+ New mock paper</a>
</div>
<p style="font-size: 14px; color: var(--text-muted); margin-top: 0; margin-bottom: var(--space-4); line-height: 1.5; max-width: 800px;">
    <strong>How to add:</strong> Mock Papers are custom full-length exams that can mix questions from multiple chapters. Click <strong>+ New mock paper</strong> to create the test shell, then <strong>Edit</strong> it to configure its sections and precisely choose which chapters and difficulties to draw questions from.
</p>
<div class="panel">
  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr>
          <th>Name</th>
          <th>Sections</th>
          <th>Duration</th>
          <th>Status</th>
          <th style="width: 100px; text-align: right;">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($mockPatterns)): ?>
          <tr><td colspan="5" class="empty-state">No mock patterns defined.</td></tr>
        <?php else: ?>
          <?php foreach ($mockPatterns as $p): ?>
            <tr>
              <td style="font-weight: 600;">
                  <?= e($p['name']) ?>
                  <?php if ($p['description']): ?>
                      <div style="font-size: 13px; font-weight: 400; color: var(--text-muted); margin-top: 2px;">
                          <?= e($p['description']) ?>
                      </div>
                  <?php endif; ?>
              </td>
              <td><?= (int)$p['section_count'] ?> sections</td>
              <td><?= (int)$p['duration_min'] ?> min</td>
              <td>
                  <?php if ($p['is_active']): ?>
                      <span class="pill pill-ok">Active</span>
                  <?php else: ?>
                      <span class="pill pill-warn">Hidden</span>
                  <?php endif; ?>
              </td>
              <td class="actions" style="text-align: right;">
                <a href="pattern_edit.php?id=<?= $p['id'] ?>" class="btn">Edit</a>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
