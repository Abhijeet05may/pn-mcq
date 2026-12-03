<?php

/**
 * A student's documents (Phase 11.2, migration 069; owner's choice: staff
 * upload, the student and their parents only read). The only reader and
 * writer of student_documents.
 *
 * - Staff (the part people.students, kept to their branches by the page)
 *   add a document of a KIND with a title, mark it checked against the
 *   original, and delete it (the file goes too). Each is a staff_audit line.
 * - Files: PDF, JPG, PNG or WEBP by content (rule 8), our own name, up to
 *   Homework::maxBytes(), in uploads/documents/ (deny-all); read only through
 *   admin/student_doc.php, student/document.php and parent/document.php,
 *   each after its own check.
 * - No Aadhaar or other identity number is ever typed: a photo ID is kept as
 *   the picture only, and the title must not be a long number.
 * - The student's personal data: listed in their download, deleted with
 *   their account (erase()).
 */

declare(strict_types=1);

final class StudentDocs
{
    public const DIR = 'documents';
    public const KINDS = ['photo_id' => 'Photo ID', 'marksheet' => 'Marksheet', 'birth' => 'Birth certificate', 'tc' => 'Transfer certificate', 'other' => 'Other'];
    public const TYPES = ['pdf', 'jpg', 'png', 'webp'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_documents'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** Add a document for a student. The page has checked the student is the staff member's to see. */
    public static function add(array $staff, int $sid, string $kind, string $title, ?array $file): int
    {
        if (!self::ready()) {
            throw new InvalidArgumentException('Documents need the database update (migration 069).');
        }
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Choose what kind of document it is.');
        }
        $title = trim((string)preg_replace('/\s+/u', ' ', $title));
        if ($title === '') {
            $title = self::KINDS[$kind];
        }
        if (mb_strlen($title) > 120) {
            throw new InvalidArgumentException('A title of up to 120 characters.');
        }
        // Never an identity number in a title (an Aadhaar is twelve digits).
        if (preg_match('/\d[\d\s-]{9,}\d/', $title)) {
            throw new InvalidArgumentException('Leave identity numbers out of the title: write what the document is, not its number.');
        }
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new InvalidArgumentException('Choose the file.');
        }
        $f = Homework::store($file, self::TYPES, 'document', self::DIR);
        try {
            $id = Db::insert('student_documents', ['student_id' => $sid, 'kind' => $kind, 'title' => $title, 'file_path' => $f['path'],
                'file_name' => $f['name'], 'file_ext' => $f['ext'], 'uploaded_by' => isset($staff['id']) ? (int)$staff['id'] : null]);
        } catch (Throwable $e) {
            Homework::remove($f['path'], self::DIR);
            throw $e;
        }
        StaffAudit::log('document.add', self::who($sid) . ': ' . $title, ['kind' => $kind], $staff);
        return $id;
    }

    /** Keep a stored file of ours (an admission application's marksheet) as a document of the student. */
    public static function adopt(array $staff, int $sid, string $kind, string $title, string $stored, string $fromDir, string $name): int
    {
        if (!self::ready() || !isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Documents need the database update (migration 069).');
        }
        $f = Homework::adopt($stored, $fromDir, self::TYPES, self::DIR, $name);
        try {
            $id = Db::insert('student_documents', ['student_id' => $sid, 'kind' => $kind, 'title' => $title, 'file_path' => $f['path'],
                'file_name' => $f['name'], 'file_ext' => $f['ext'], 'uploaded_by' => isset($staff['id']) ? (int)$staff['id'] : null]);
        } catch (Throwable $e) {
            Homework::remove($f['path'], self::DIR);
            throw $e;
        }
        StaffAudit::log('document.add', self::who($sid) . ': ' . $title, ['kind' => $kind], $staff);
        return $id;
    }

    /** Mark a document checked against the original, or take the mark off. */
    public static function verify(array $staff, int $id, bool $on): void
    {
        $d = self::find($id);
        if (!$d) {
            throw new InvalidArgumentException('That document is no longer here.');
        }
        Db::update('student_documents', ['verified_at' => $on ? date('Y-m-d H:i:s') : null, 'verified_by' => $on ? (int)($staff['id'] ?? 0) ?: null : null], 'id = ?', [$id]);
        StaffAudit::log($on ? 'document.verify' : 'document.unverify', self::who((int)$d['student_id']) . ': ' . $d['title'], [], $staff);
    }

    /** Delete a document and its file. */
    public static function delete(array $staff, int $id): void
    {
        $d = self::find($id);
        if (!$d) {
            throw new InvalidArgumentException('That document is no longer here.');
        }
        Db::run('DELETE FROM student_documents WHERE id = ?', [$id]);
        Homework::remove((string)$d['file_path'], self::DIR);
        StaffAudit::log('document.delete', self::who((int)$d['student_id']) . ': ' . $d['title'], [], $staff);
    }

    public static function find(int $id): ?array
    {
        return self::ready() ? (Db::one('SELECT * FROM student_documents WHERE id = ?', [$id]) ?: null) : null;
    }

    /** A student's documents, newest first, with who uploaded and checked each (staff only read those names). */
    public static function of(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT d.*, u.display_name AS uploaded_name, v.display_name AS verified_name FROM student_documents d
                          LEFT JOIN admin_users u ON u.id = d.uploaded_by LEFT JOIN admin_users v ON v.id = d.verified_by
                         WHERE d.student_id = ? ORDER BY d.created_at DESC, d.id DESC', [$sid]);
    }

    /** Send a document's file; the caller has checked who is asking. */
    public static function send(array $d, bool $inline): void
    {
        Homework::send((string)$d['file_path'], (string)$d['file_name'], (string)$d['file_ext'], $inline, self::DIR);
    }

    /** For the student's data download: kind, title, date and whether checked. */
    public static function export(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        return array_map(static fn($d) => ['kind' => self::KINDS[$d['kind']] ?? $d['kind'], 'title' => $d['title'], 'file' => $d['file_name'],
            'added' => $d['created_at'], 'checked' => $d['verified_at']], Db::all('SELECT * FROM student_documents WHERE student_id = ? ORDER BY id', [$sid]));
    }

    /** Erasing an account: every document and its file. */
    public static function erase(int $sid): void
    {
        if (!self::ready()) {
            return;
        }
        foreach (Db::all('SELECT file_path FROM student_documents WHERE student_id = ?', [$sid]) as $d) {
            Homework::remove((string)$d['file_path'], self::DIR);
        }
        Db::run('DELETE FROM student_documents WHERE student_id = ?', [$sid]);
    }

    private static function who(int $sid): string
    {
        return (string)(Db::value("SELECT CONCAT(name, ' (', roll_no, ')') FROM students WHERE id = ?", [$sid]) ?: 'student #' . $sid);
    }
}
