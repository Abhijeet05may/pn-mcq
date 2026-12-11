<?php
/**
 * Chapter pickers grouped by subject (1.97.0), from rows of Subject::chapters().
 */

/**
 * The <option>s of a chapter picker. With chapters of more than one subject
 * the chapters sit under their subject's name, so Physics and Chemistry
 * chapters are never mixed; with one subject the list looks as it always did.
 * Every option carries its course (data-category) and subject (data-subject)
 * for the pages that narrow the list in the browser.
 *
 * $selected: one chapter id or a list. $label: 'name-course' ("Optics — NEET"),
 * 'name', or 'grouped' (2.10.6): names only, under a heading per course (with
 * its subject in front once there are several), so a teacher's long list does
 * not repeat the course on every line.
 */
function chapter_options(array $rows, int|array $selected = 0, string $label = 'name-course'): string
{
    $sel = array_map('intval', (array)$selected);
    $subjects = count(array_unique(array_map(static fn(array $r): int => (int)($r['subject_id'] ?? 0), $rows))) > 1;
    $heading = static function (array $r) use ($label, $subjects): string {
        $subject = (string)($r['subject_name'] ?? '') !== '' ? (string)$r['subject_name'] : 'Other';
        if ($label !== 'grouped') {
            return $subject;
        }
        $course = (string)($r['category'] ?? '') !== '' ? (string)$r['category'] : 'Other';
        return $subjects ? $subject . ' · ' . $course : $course;
    };
    $group = $label === 'grouped' ? count(array_unique(array_map($heading, $rows))) > 1 : $subjects;
    $out = '';
    $open = null;
    foreach ($rows as $r) {
        if ($group) {
            $g = $heading($r);
            if ($g !== $open) {
                $out .= ($open !== null ? '</optgroup>' : '') . '<optgroup label="' . e($g) . '">';
                $open = $g;
            }
        }
        $course = (string)($r['category'] ?? '');
        $text = (string)$r['name'] . ($label === 'name-course' && $course !== '' ? ' — ' . $course : '');
        $out .= '<option value="' . (int)$r['id'] . '" data-category="' . e($course) . '" data-subject="' . (int)($r['subject_id'] ?? 0) . '"'
            . (in_array((int)$r['id'], $sel, true) ? ' selected' : '') . '>' . e($text) . '</option>';
    }
    return $out . ($open !== null ? '</optgroup>' : '');
}

/**
 * A Subject box above a chapter picker (the question editors, 1.97.0). It only
 * narrows the chapter list and sends nothing: a question's subject is its
 * chapter's. A subject with no chapters yet says so, with the way to add one.
 * Drawn only while there is more than one subject to choose: every active
 * subject ($all, the bank's editor) or those among the rows (a teacher's own).
 * A new question may start on a subject with ?subject=.
 */
function subject_field(array $rows, int $chapterId, string $chapSelectId = 'f-chap', bool $all = true, string $wrap = 'qe-field', string $labelClass = 'qe-label'): string
{
    $counts = [];
    $now = 0;
    $own = [];
    foreach ($rows as $r) {
        $sid = (int)($r['subject_id'] ?? 0);
        $counts[$sid] = ($counts[$sid] ?? 0) + 1;
        $own[$sid] = (string)($r['subject_name'] ?? '');
        if ((int)$r['id'] === $chapterId) {
            $now = $sid;
        }
    }
    $opts = $all ? Subject::options() : array_filter($own, static fn($n) => $n !== '');
    if (count($opts) < 2) {
        return '';
    }
    if ($now === 0 && isset($opts[(int)($_GET['subject'] ?? 0)])) {
        $now = (int)$_GET['subject'];
    }
    $add = StaffAccess::allowsPage('qbank/chapters.php') ? url('qbank/chapters.php') : '';
    $out = '<div class="' . e($wrap) . '"><label for="f-subject" class="' . e($labelClass) . '">Subject</label>'
        . '<select id="f-subject" class="form-control" data-for="' . e($chapSelectId) . '" data-add="' . e($add) . '">'
        . '<option value="">Every subject</option>';
    foreach ($opts as $sid => $name) {
        $n = $counts[(int)$sid] ?? 0;
        $out .= '<option value="' . (int)$sid . '" data-name="' . e($name) . '" data-count="' . $n . '"' . ((int)$sid === $now ? ' selected' : '') . '>'
            . e($name) . ($n === 0 ? ' (no chapters yet)' : '') . '</option>';
    }
    $out .= '</select><p class="qe-sub-empty" id="f-subject-empty" hidden>No chapters in <b></b> yet. '
        . ($add !== '' ? '<a href="' . e($add) . '">Add its first chapter</a>, then come back here.' : 'Ask an admin to add one first.') . '</p></div>';
    return $out . <<<'JS'
<script>
(function () {
  // The chapter list follows the subject; choosing a chapter (or the AI's suggestion) sets the subject back.
  // The box is drawn above the chapter list, so this waits for the page.
  function init() {
  var sub = document.getElementById('f-subject');
  if (!sub) return;
  var chap = document.getElementById(sub.dataset.for);
  var empty = document.getElementById('f-subject-empty');
  if (!chap) return;
  function narrow() {
    var s = sub.value, keep = false;
    chap.querySelectorAll('option').forEach(function (o) {
      if (!o.value) return;
      var show = !s || o.dataset.subject === s;
      o.hidden = !show;
      o.disabled = !show;
      if (show && o.selected) keep = true;
    });
    chap.querySelectorAll('optgroup').forEach(function (g) { g.hidden = !g.querySelector('option:not([hidden])'); });
    if (!keep && chap.value) { chap.value = ''; chap.dispatchEvent(new Event('change')); }
    var opt = sub.options[sub.selectedIndex];
    var none = !!s && !!opt && opt.dataset.count === '0';
    if (empty) {
      empty.hidden = !none;
      if (none) {
        empty.querySelector('b').textContent = opt.dataset.name;
        var a = empty.querySelector('a');
        if (a && sub.dataset.add) a.href = sub.dataset.add + (sub.dataset.add.indexOf('?') < 0 ? '?' : '&') + 'subject=' + s + '&open=chapter';
      }
    }
  }
  sub.addEventListener('change', narrow);
  chap.addEventListener('change', function () {
    var o = chap.options[chap.selectedIndex];
    if (o && o.value && o.dataset.subject && sub.value !== o.dataset.subject) { sub.value = o.dataset.subject; narrow(); }
  });
  narrow();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
</script>
JS;
}

/** The heading a chapter sits under in a list grouped by course: its course, with its subject in front once there is more than one subject. */
function chapter_group(array $r): string
{
    $course = (string)($r['category'] ?? '') !== '' ? (string)$r['category'] : 'Other';
    return Subject::many() && (string)($r['subject_name'] ?? '') !== '' ? $r['subject_name'] . ' · ' . $course : $course;
}
