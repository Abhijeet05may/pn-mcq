<?php

/**
 * Add a class list from a CSV file.
 *
 * One pass, no preview: each row either becomes an account or is
 * reported with the reason it did not. A roll number already in use is
 * skipped, never overwritten, so importing the same file twice is
 * harmless. Batches named in the file are created when missing.
 *
 * Passwords made here are shown once, on the result of the import, and
 * can be downloaded from that page as a CSV to print. Nothing about the
 * import is kept in the session or round-tripped through the browser.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

const IMPORT_MAX_ROWS  = 2000;
const IMPORT_MAX_BYTES = 2 * 1024 * 1024;

$results = null;
$errors  = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $file = $_FILES['csv'] ?? null;

    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $errors[] = 'Choose a CSV file to import.';
    } elseif ((int)$file['size'] > IMPORT_MAX_BYTES) {
        $errors[] = 'That file is larger than 2 MB. Split it into smaller files.';
    } else {
        $fh = fopen($file['tmp_name'], 'rb');
        $header = $fh ? fgetcsv($fh) : false;
        if (!$header) {
            $errors[] = 'That file is empty.';
        } else {
            // Excel adds a byte-order mark to "CSV UTF-8" files; left in,
            // the first heading would never match.
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
            $cols = [];
            foreach ($header as $i => $h) {
                $key = strtolower(trim(str_replace([' ', '.'], ['_', ''], (string)$h)));
                $key = ['roll' => 'roll_no', 'rollno' => 'roll_no', 'roll_number' => 'roll_no', 'mobile' => 'phone',
                    'class' => 'class_level', 'admission' => 'admission_no', 'date_of_birth' => 'dob'][$key] ?? $key;
                $cols[$key] = $i;
            }
            if (!isset($cols['roll_no'], $cols['name'])) {
                $errors[] = 'The first row must be headings, including roll_no and name. See the example below.';
            }
        }

        if (!$errors) {
            $batchIds = array_flip(array_map('mb_strtolower', Student::batchOptions()));
            $results  = [];
            $line     = 1;
            while (($row = fgetcsv($fh)) !== false) {
                $line++;
                if ($row === [null] || trim(implode('', $row)) === '') {
                    continue;
                }
                if (count($results) >= IMPORT_MAX_ROWS) {
                    $errors[] = 'Only the first ' . IMPORT_MAX_ROWS . ' rows were read. Import the rest from a second file.';
                    break;
                }
                $get = static fn(string $k): string => isset($cols[$k]) ? trim((string)($row[$cols[$k]] ?? '')) : '';

                $in = [
                    'roll_no'   => $get('roll_no'),
                    'name'      => $get('name'),
                    'phone'     => $get('phone'),
                    'email'     => $get('email'),
                    'is_active' => 1,
                ];
                $typed    = $get('password');
                $password = $typed !== '' ? $typed : Student::generatePassword();
                $roll     = Student::normaliseRoll($in['roll_no']);
                // The branch by name (migration 045); an admin kept to some branches files into theirs.
                if (Branch::on()) {
                    $brName = mb_strtolower($get('branch'));
                    $brMap = array_flip(array_map('mb_strtolower', Branch::options()));
                    if ($brName !== '' && !isset($brMap[$brName])) {
                        $results[] = ['line' => $line, 'roll' => $roll, 'name' => $in['name'], 'ok' => false, 'note' => 'No such branch here; skipped'];
                        continue;
                    }
                    $in['branch_id'] = $brName !== '' ? (int)$brMap[$brName] : (Branch::limited() ? (int)array_key_first(Branch::options()) : 0);
                }

                if ($roll !== '' && Db::value('SELECT 1 FROM students WHERE roll_no = ?', [$roll])) {
                    $results[] = ['line' => $line, 'roll' => $roll, 'name' => $in['name'], 'ok' => false, 'note' => 'Roll number already in use; skipped'];
                    continue;
                }

                // One row, one transaction: a row that fails must not
                // leave behind the new batch it named.
                $batchName = mb_substr($get('batch'), 0, 80);
                $bk        = mb_strtolower($batchName);
                $newBatch  = false;
                Db::begin();
                try {
                    if ($batchName !== '') {
                        if (!isset($batchIds[$bk])) {
                            $batchIds[$bk] = Batch::idForName($batchName, (int)($in['branch_id'] ?? 0) ?: null);
                            $newBatch = true;
                        }
                        $in['batch_id'] = $batchIds[$bk];
                    }
                    $newId = Student::save(0, $in, $password);
                    // The record's columns, where the sheet has them (lib/StudentRecord.php, migration 068).
                    $rec = [];
                    foreach (StudentRecord::FIELDS as $rk) {
                        if (isset($cols[$rk]) && $get($rk) !== '') {
                            $rec[$rk] = $rk === 'gender' ? strtolower($get($rk)) : $get($rk);
                        }
                    }
                    if ($rec && StudentRecord::ready()) {
                        StudentRecord::save(Auth::user(), $newId, $rec);
                    }
                    Db::commit();
                    $results[] = ['line' => $line, 'roll' => $roll, 'name' => $in['name'], 'ok' => true,
                                  'password' => $typed === '' ? $password : null];
                } catch (RuntimeException | InvalidArgumentException $e) {
                    Db::rollback();
                    if ($newBatch) {
                        unset($batchIds[$bk]);
                    }
                    if ($e instanceof PDOException) {
                        throw $e;
                    }
                    $results[] = ['line' => $line, 'roll' => $roll, 'name' => $in['name'], 'ok' => false, 'note' => error_text($e)];
                }
            }
            fclose($fh);
        }
    }
}

$pageTitle = 'Import students';
$area      = AREA_ADMIN;
$navKey    = 'students';
require __DIR__ . '/../includes/header.php';
?>

<p><a class="btn btn-sm" href="<?= e(url('admin/students.php')) ?>">← Back to students</a></p>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if ($results !== null):
    $added   = count(array_filter($results, static fn($r) => $r['ok']));
    $skipped = count($results) - $added;
    $made    = array_values(array_filter($results, static fn($r) => $r['ok'] && $r['password'] !== null)); ?>
    <div class="notice <?= $added > 0 ? 'notice-success' : 'notice-warn' ?>">
        <?= $added ?> account<?= $added === 1 ? '' : 's' ?> added<?= $skipped ? ', ' . $skipped . ' row' . ($skipped === 1 ? '' : 's') . ' not imported' : '' ?>.
        <?php if ($made): ?>
            The passwords made for <?= count($made) ?> of them are below and will not be shown again. Download them before leaving this page.
        <?php endif; ?>
    </div>

    <div class="panel">
        <div class="panel-head panel-head-split">
            <span>Import result</span>
            <?php if ($made): ?>
                <button type="button" class="btn btn-sm btn-primary" id="dl-pass">Download passwords (CSV)</button>
            <?php endif; ?>
        </div>
        <div class="table-wrap">
            <table class="table" id="import-result">
                <thead><tr><th class="num">Row</th><th>Roll no.</th><th>Name</th><th>Result</th><th>Password</th></tr></thead>
                <tbody>
                <?php foreach ($results as $r): ?>
                    <tr<?= $r['ok'] && $r['password'] !== null ? ' data-made="1"' : '' ?>>
                        <td class="num"><?= (int)$r['line'] ?></td>
                        <td class="num-strong"><?= e($r['roll']) ?></td>
                        <td><?= e($r['name']) ?></td>
                        <td>
                            <?php if ($r['ok']): ?>
                                <span class="pill pill-ok">Added</span>
                            <?php else: ?>
                                <span class="pill pill-warn">Not imported</span>
                                <div class="cell-sub"><?= e($r['note']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($r['ok']): ?>
                                <?= $r['password'] !== null ? '<code>' . e($r['password']) . '</code>' : '<span class="cell-sub">From the file</span>' ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($made): ?>
        <script>
        document.getElementById('dl-pass').addEventListener('click', function () {
            var lines = ['roll_no,name,password'];
            document.querySelectorAll('#import-result tr[data-made]').forEach(function (tr) {
                var c = tr.children;
                lines.push([c[1].textContent, c[2].textContent, c[4].textContent].map(function (v) {
                    return '"' + v.trim().replace(/"/g, '""') + '"';
                }).join(','));
            });
            var a = document.createElement('a');
            a.href = URL.createObjectURL(new Blob([lines.join('\r\n')], { type: 'text/csv' }));
            a.download = 'student-passwords.csv';
            document.body.appendChild(a);
            a.click();
            a.remove();
        });
        </script>
    <?php endif; ?>
<?php endif; ?>

<div class="panel">
    <div class="panel-head">Upload a class list</div>
    <div class="panel-body">
        <form method="post" action="student_import.php" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <div class="form-group" style="max-width: 420px;">
                <label class="form-label" for="csv">CSV file</label>
                <input type="file" id="csv" name="csv" class="form-control" accept=".csv,text/csv" required>
            </div>
            <button type="submit" class="btn btn-primary">Import</button>
        </form>
        <p class="hint" style="margin-top: var(--space-4);">
            The first row holds the headings. <strong>roll_no</strong> and <strong>name</strong> are needed;
            <strong>phone</strong>, <strong>email</strong>, <strong>batch</strong> and <strong>password</strong> are optional.
            Leave password empty and one is made for each student. In Excel, use Save As → "CSV UTF-8".
            <?php if (StudentRecord::ready()): ?>
                Details may follow too: <strong>dob</strong> and <strong>admitted_on</strong> (as 2009-04-23), <strong>gender</strong> (female, male, other or undisclosed),
                <strong>address</strong>, <strong>school</strong>, <strong>class</strong>, <strong>admission_no</strong> (empty with an admitted_on: one is made),
                <strong>emergency_name</strong>, <strong>emergency_relation</strong> and <strong>emergency_phone</strong>. A row with a wrong detail is skipped whole.
            <?php endif; ?>
        </p>
        <pre class="hint" style="background: var(--surface-sunken); padding: var(--space-3); border-radius: var(--radius); overflow-x: auto;">roll_no,name,phone,email,batch,password
JEE27-001,Aarav Sharma,9810000001,,JEE 2027 Morning,
JEE27-002,Diya Verma,9810000002,diya@example.com,JEE 2027 Morning,</pre>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
