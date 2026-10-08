<?php

/**
 * Subjects: Physics, and whatever else the institute teaches.
 *
 * A chapter belongs to one subject. A section of a paper may be tied
 * to one, so a three-subject paper draws each section from the right
 * chapters. Subjects are created by the super admin only; everyone
 * else chooses from the list.
 */

declare(strict_types=1);

final class Subject
{
    /** Physics, from the migration. The subject everything belonged to before there were subjects. */
    public const DEFAULT_ID = 1;

    /** @return array<int,array> every subject, with how many chapters it holds */
    public static function all(): array
    {
        return Db::all(
            'SELECT s.*, COUNT(c.id) AS chapter_count
               FROM subjects s
               LEFT JOIN chapters c ON c.subject_id = s.id
              GROUP BY s.id
              ORDER BY s.sort_order, s.name'
        );
    }

    /** @return array<int,string> id => name, for a select; switched-off subjects left out */
    public static function options(): array
    {
        $out = [];
        foreach (Db::all('SELECT id, name FROM subjects WHERE is_active = 1 ORDER BY sort_order, name') as $row) {
            $out[(int)$row['id']] = $row['name'];
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM subjects WHERE id = ?', [$id]);
    }

    /**
     * The id for a subject name, creating it if it is new.
     * Used when a chapter arrives from the publishing machine: ids
     * differ between the two databases, names do not.
     */
    public static function idForName(string $name): int
    {
        $name = mb_substr(trim($name), 0, 80);
        if ($name === '') {
            return self::DEFAULT_ID;
        }
        $id = Db::value('SELECT id FROM subjects WHERE name = ?', [$name]);
        if ($id) {
            return (int)$id;
        }
        return Db::insert('subjects', [
            'name'       => $name,
            'sort_order' => (int)Db::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM subjects'),
        ]);
    }
}
