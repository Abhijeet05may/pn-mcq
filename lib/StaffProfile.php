<?php

/**
 * A staff member's own profile extras (migration 046): the photo, stored
 * under uploads/staff/ by our own name with the type from the file's
 * content (rule 8), and the institute's details (staff code, joining date,
 * employment) that only the admin sets. The photo is shown to staff, never
 * to students.
 */

declare(strict_types=1);

final class StaffProfile
{
    private const DIR = 'staff';
    public const EMPLOYMENT = ['full_time' => 'Full time', 'part_time' => 'Part time', 'visiting' => 'Visiting'];
    private const MAX_BYTES = 2 * 1024 * 1024;

    private static ?bool $ready = null;

    /** Migration 046 has run here. */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_users' AND COLUMN_NAME = 'staff_code'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** Replace a staff member's photo with an uploaded one; the old file goes. */
    public static function setPhoto(int $staffId, ?array $file): void
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return;
        }
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('The photo did not upload. Try again.');
        }
        if (filesize($file['tmp_name']) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The photo is larger than 2 MB. Save it as a smaller JPG.');
        }
        $info = @getimagesize($file['tmp_name']);
        $ext = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_WEBP => 'webp',
            default        => null,
        };
        if ($info === false || $ext === null) {
            throw new InvalidArgumentException('Only JPG, PNG and WEBP photos are accepted.');
        }
        $dir = UPLOAD_DIR . '/' . self::DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new InvalidArgumentException('Cannot write to the uploads folder.');
        }
        $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $ok = is_uploaded_file($file['tmp_name'])
            ? move_uploaded_file($file['tmp_name'], "$dir/$name")
            : (PHP_SAPI === 'cli' && copy($file['tmp_name'], "$dir/$name")); // tests only
        if (!$ok) {
            throw new InvalidArgumentException('Saving the photo failed.');
        }
        $old = (string)Db::value('SELECT photo FROM admin_users WHERE id = ?', [$staffId]);
        Db::update('admin_users', ['photo' => 'uploads/' . self::DIR . '/' . $name], 'id = ?', [$staffId]);
        self::removeFile($old);
    }

    public static function removePhoto(int $staffId): void
    {
        $old = (string)Db::value('SELECT photo FROM admin_users WHERE id = ?', [$staffId]);
        Db::update('admin_users', ['photo' => null], 'id = ?', [$staffId]);
        self::removeFile($old);
    }

    /** Delete one of our staff photos, and nothing else. */
    private static function removeFile(?string $stored): void
    {
        if (!$stored || !str_starts_with($stored, 'uploads/' . self::DIR . '/') || str_contains($stored, '..')) {
            return;
        }
        $path = APP_ROOT . '/' . $stored;
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * The admin's fields, checked: staff code, qualification, joining date,
     * employment. Returns the columns to write.
     *
     * @throws InvalidArgumentException
     */
    public static function adminFields(array $in): array
    {
        $code = trim((string)($in['staff_code'] ?? ''));
        if (mb_strlen($code) > 30 || ($code !== '' && !preg_match('/^[A-Za-z0-9\-\/_. ]+$/', $code))) {
            throw new InvalidArgumentException('The staff ID can be up to 30 letters, digits and - / _ .');
        }
        $qual = trim((string)preg_replace('/\s+/u', ' ', (string)($in['qualification'] ?? '')));
        if (mb_strlen($qual) > 190) {
            throw new InvalidArgumentException('The qualification can be up to 190 characters.');
        }
        $joined = trim((string)($in['joined_on'] ?? ''));
        if ($joined !== '' && (!($d = DateTime::createFromFormat('!Y-m-d', $joined)) || $d->format('Y-m-d') !== $joined)) {
            throw new InvalidArgumentException('The joining date does not look right.');
        }
        $emp = (string)($in['employment'] ?? '');
        return [
            'staff_code' => $code !== '' ? $code : null,
            'qualification' => $qual !== '' ? $qual : null,
            'joined_on' => $joined !== '' ? $joined : null,
            'employment' => isset(self::EMPLOYMENT[$emp]) ? $emp : null,
        ];
    }
}
