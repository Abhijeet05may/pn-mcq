<?php

/**
 * Clear the question bank. Temporary tool — delete this file when done.
 *
 * Empties: chapters, questions, passages, every attempt, the
 * import/publish logs, and the chapter rules on mock patterns — a rule
 * names a chapter, so it cannot outlive the chapter it points at.
 *
 * Kept untouched: admin_users, exam_patterns, exam_sections,
 * app_settings.
 *
 * Attempts have to go too, and this page says so before it does
 * anything: attempt_questions references questions with
 * ON DELETE RESTRICT, so a question that was ever served in a test
 * cannot be removed while that attempt survives. That constraint
 * exists so a student's paper stays readable months later — clearing
 * the bank means clearing the papers that were sat from it.
 *
 * GET shows the current counts and asks for confirmation.
 * POST only deletes, and only with the right phrase and a valid CSRF
 * token — no GET link can trigger this by itself.
 *
 * Open at: /admin/reset_bank.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

// Empties the whole bank and every paper: the kind of thing super/ is
// for, so the super admin only, though the file lives here.
Auth::require(AREA_SUPER);

const CONFIRM_PHRASE = 'DELETE EVERYTHING';

// Children before parents: the foreign keys stay on, and that order is
// what lets every DELETE below go through.
const TABLES_TO_CLEAR = [
  'pattern_chapter_rules',
  'attempt_answers',
  'attempt_questions',
  'result_links',
  'quiz_attempts',
  'questions',
  'passages',
  'chapters',
  'import_batches',
  'publish_log',
];

const TABLES_KEPT = [
  'admin_users',
  'exam_patterns',
  'exam_sections',
  'app_settings',
];

function table_count(string $name): int
{
  try {
    return (int)Db::value("SELECT COUNT(*) FROM `$name`");
  } catch (Throwable) {
    // The table may not exist on every install (pattern_chapter_rules
    // is new). Not an error worth stopping over here.
    return 0;
  }
}

$done  = false;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  csrf_check();

  if (trim((string)($_POST['confirm'] ?? '')) !== CONFIRM_PHRASE) {
    $error = 'That did not match. Nothing was deleted. '
      . 'Type exactly: ' . CONFIRM_PHRASE;
  } else {
    try {
      // DELETE, not TRUNCATE. TRUNCATE commits on the spot and cannot be
      // rolled back, so a failure half way left some tables empty while
      // this page reported that nothing had been deleted.
      Db::begin();

      foreach (TABLES_TO_CLEAR as $t) {
        Db::run("DELETE FROM `$t`");
      }

      Db::commit();
      $done = true;
    } catch (Throwable $e) {
      Db::rollback();
      $error = 'Failed, and rolled back — nothing was deleted: ' . error_text($e);
    }
  }
}

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <title>Reset question bank</title>
  <style>
    body {
      font: 15px/1.6 system-ui, sans-serif;
      max-width: 640px;
      margin: 40px auto;
      padding: 0 20px;
      color: #1a1a1a;
    }

    h1 {
      font-size: 20px;
    }

    .warn {
      background: #fdf3e3;
      border: 1px solid #e0b34d;
      border-radius: 6px;
      padding: 14px 16px;
      margin: 16px 0;
    }

    .error {
      background: #fbeceb;
      border: 1px solid #d9534f;
      border-radius: 6px;
      padding: 14px 16px;
      margin: 16px 0;
    }

    .ok {
      background: #e8f3ec;
      border: 1px solid #4caf7d;
      border-radius: 6px;
      padding: 14px 16px;
      margin: 16px 0;
    }

    table {
      border-collapse: collapse;
      width: 100%;
      margin: 16px 0;
    }

    th,
    td {
      text-align: left;
      padding: 6px 10px;
      border-bottom: 1px solid #ddd;
      font-size: 14px;
    }

    code {
      background: #f0f0f0;
      padding: 2px 6px;
      border-radius: 4px;
    }

    input[type=text] {
      font: inherit;
      padding: 8px 10px;
      width: 100%;
      box-sizing: border-box;
      margin: 8px 0;
    }

    button {
      font: inherit;
      padding: 10px 18px;
      background: #b3382f;
      color: #fff;
      border: none;
      border-radius: 6px;
      cursor: pointer;
    }

    button:hover {
      background: #932a22;
    }
  </style>
</head>

<body>

  <h1>Reset the question bank</h1>

  <?php if ($done): ?>

    <div class="ok"><strong>Done.</strong> The tables below are now empty.</div>

    <table>
      <?php foreach (TABLES_TO_CLEAR as $t): ?>
        <tr>
          <td><?= htmlspecialchars($t) ?></td>
          <td><?= table_count($t) ?> rows</td>
        </tr>
      <?php endforeach; ?>
    </table>

    <p>Kept untouched: <?= htmlspecialchars(implode(', ', TABLES_KEPT)) ?>.</p>
    <p><strong>Delete this file now.</strong> It has done its job.</p>

  <?php else: ?>

    <?php if ($error): ?>
      <div class="error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <p>This empties the question bank and every attempt taken from it. It
      does not touch staff logins, exam patterns, marking rules or
      settings.</p>

    <table>
      <tr>
        <th>Will be emptied</th>
        <th>Rows now</th>
      </tr>
      <?php foreach (TABLES_TO_CLEAR as $t): ?>
        <tr>
          <td><?= htmlspecialchars($t) ?></td>
          <td><?= table_count($t) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>

    <p>Kept as they are: <?= htmlspecialchars(implode(', ', TABLES_KEPT)) ?>.</p>

    <div class="warn">
      <strong>There is no undo.</strong> Take a backup first —
      phpMyAdmin → this database → Export → Go — before typing the
      phrase below.
    </div>

    <form method="post">
      <?= csrf_field() ?>
      <label for="confirm">
        Type <code><?= htmlspecialchars(CONFIRM_PHRASE) ?></code> to confirm:
      </label>
      <input type="text" id="confirm" name="confirm" autocomplete="off" required>
      <button type="submit"
        onclick="return confirm('This deletes every question, chapter and attempt. Are you sure?');">
        Delete everything listed above
      </button>
    </form>

  <?php endif; ?>

</body>

</html>