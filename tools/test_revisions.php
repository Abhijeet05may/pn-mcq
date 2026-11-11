<?php
// Revisions: a copy before every save, restore, and restore of a restore.
//     php tools/test_revisions.php
require __DIR__ . '/../config/config.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -- $detail") . "\n";
}
$ch = Db::one('SELECT id, category FROM chapters ORDER BY id LIMIT 1');
$base = ['question_type' => 'single', 'category' => $ch['category'], 'chapter_id' => $ch['id'], 'option1' => 'a', 'option2' => 'b',
         'option3' => 'c', 'option4' => 'd', 'correct_options' => '2', 'difficulty' => 'easy', 'is_active' => 0];
$id = Question::save($base + ['question' => 'ZZ revision test v1']);
try {
    check('a new question has no revision', (int)Db::value('SELECT COUNT(*) FROM question_revisions WHERE question_id = ?', [$id]) === 0);
    Question::save($base + ['question' => 'ZZ revision test v2', 'correct_options' => '3'], [], $id);
    $rev = Db::one('SELECT * FROM question_revisions WHERE question_id = ? ORDER BY id DESC LIMIT 1', [$id]);
    $snap = json_decode($rev['snapshot'], true);
    check('editing keeps the old version', $snap['question'] === 'ZZ revision test v1' && $snap['correct_options'] === '2' && $rev['reason'] === 'edited');
    Question::restoreRevision((int)$rev['id']);
    $now = Question::find($id);
    check('restore brings v1 back, key included', $now['question'] === 'ZZ revision test v1' && $now['correct_options'] === '2');
    $latest = Db::one('SELECT * FROM question_revisions WHERE question_id = ? ORDER BY id DESC LIMIT 1', [$id]);
    check('the replaced version is kept, so a restore can be undone', json_decode($latest['snapshot'], true)['question'] === 'ZZ revision test v2' && $latest['reason'] === 'before restore');
    Question::restoreRevision((int)$latest['id']);
    check('undo the restore', Question::find($id)['question'] === 'ZZ revision test v2');
} finally {
    Db::run('DELETE FROM questions WHERE id = ?', [$id]);
}
check('revisions go with the question', (int)Db::value('SELECT COUNT(*) FROM question_revisions WHERE question_id = ?', [$id]) === 0);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
