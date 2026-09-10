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

$pageTitle = 'Exam Patterns';
$area = AREA_ADMIN;
$navKey = 'patterns';
require __DIR__ . '/../includes/header.php';
?>

<div style="margin-bottom: var(--space-5); text-align: right;">
    <a href="pattern_edit.php" class="btn btn-primary">+ New Pattern</a>
</div>

<div class="panel">
  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr>
          <th>Name</th>
          <th>Code</th>
          <th>Mode</th>
          <th>Duration</th>
          <th>Sections</th>
          <th>Status</th>
          <th style="width: 100px; text-align: right;">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($patterns)): ?>
          <tr><td colspan="7" class="empty-state">No exam patterns defined.</td></tr>
        <?php else: ?>
          <?php foreach ($patterns as $p): ?>
            <tr>
              <td style="font-weight: 600;">
                  <?= e($p['name']) ?>
                  <?php if ($p['description']): ?>
                      <div style="font-size: 13px; font-weight: 400; color: var(--text-muted); margin-top: 2px;">
                          <?= e($p['description']) ?>
                      </div>
                  <?php endif; ?>
              </td>
              <td><span style="font-family: monospace;"><?= e($p['code']) ?></span></td>
              <td><span class="pill pill-type-<?= e($p['mode']) ?>"><?= e($p['mode']) ?></span></td>
              <td><?= (int)$p['duration_min'] ?> min</td>
              <td><?= (int)$p['section_count'] ?> sections</td>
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
