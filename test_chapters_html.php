<?php
require 'config/config.php';
require 'lib/Chapter.php';
$activeCategory = 'IIT-JEE Advanced';
$chapters = Chapter::all($activeCategory);
ob_start();
?>
<tbody>
  <?php if (empty($chapters)): ?>
    <tr><td colspan="8" class="empty-state">No chapters in this category.</td></tr>
  <?php else: ?>
    <?php foreach ($chapters as $ch): 
      $totalQ = (int)$ch['count_single'] + (int)$ch['count_multiple'] + (int)$ch['count_numerical'] + (int)$ch['count_passage'];
    ?>
      <tr>
        <td class="num"><?= e((string)$ch['sort_order']) ?></td>
        <td><strong><?= e($ch['name']) ?></strong></td>
        <td class="num" style="text-align: center;"><?= $ch['count_single'] ?: '-' ?></td>
      </tr>
    <?php endforeach; ?>
  <?php endif; ?>
</tbody>
<?php
$html = ob_get_clean();
file_put_contents('test_chapters_html.txt', $html);
echo "Done";
