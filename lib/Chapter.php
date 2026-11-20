<?php
declare(strict_types=1);

final class Chapter
{
    /**
     * Get all chapters, optionally filtered by category, with question counts.
     */
    public static function all(?string $category = null): array
    {
        $sql = "
            SELECT c.*, s.name AS subject_name,
                   SUM(q.question_type = 'single') AS count_single,
                   SUM(q.question_type = 'multiple') AS count_multiple,
                   SUM(q.question_type = 'numerical') AS count_numerical,
                   SUM(q.question_type = 'passage') AS count_passage
              FROM chapters c
              LEFT JOIN subjects s ON s.id = c.subject_id
              LEFT JOIN questions q ON c.id = q.chapter_id AND " . Question::bankSql('q') . "
        ";
        
        $params = [];
        if ($category !== null && $category !== '') {
            $sql .= ' WHERE c.category = ? ';
            $params[] = $category;
        }

        $sql .= ' GROUP BY c.id ORDER BY c.category, c.sort_order, c.name';

        return Db::all($sql, $params);
    }

    /**
     * Find a single chapter by ID.
     */
    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM chapters WHERE id = ?', [$id]);
    }

    /**
     * Get all visible chapters for a specific category.
     */
    public static function visibleToStudents(string $category): array
    {
        return Db::all(
            'SELECT * FROM chapters WHERE category = ? AND is_visible = 1 ORDER BY sort_order, name',
            [$category]
        );
    }

    /**
     * Create or update a chapter.
     */
    public static function save(array $in, ?int $id = null): int
    {
        $data = [
            'name'       => trim($in['name'] ?? ''),
            'category'   => trim($in['category'] ?? ''),
            'is_visible' => (int)($in['is_visible'] ?? 1),
            'sort_order' => (int)($in['sort_order'] ?? 0),
        ];

        // Only when a real subject is named. Left out, a new chapter
        // takes the column's default and an existing one keeps what it
        // has — so a form that does not show the field changes nothing.
        if (!empty($in['subject_id']) && Subject::find((int)$in['subject_id'])) {
            $data['subject_id'] = (int)$in['subject_id'];
        }

        if ($data['name'] === '' || $data['category'] === '') {
            throw new InvalidArgumentException('Chapter name and category are required.');
        }

        if ($id) {
            Db::update('chapters', $data, 'id = ?', [$id]);
            return $id;
        }

        return Db::insert('chapters', $data);
    }

    /**
     * Delete a chapter.
     * Refuses if the chapter still contains questions.
     */
    public static function delete(int $id): void
    {
        try {
            Db::run('DELETE FROM chapters WHERE id = ?', [$id]);
        } catch (PDOException $e) {
            // 23000 is the SQLSTATE for constraint violations
            if ($e->getCode() === '23000' || strpos($e->getMessage(), 'fk_q_chapter') !== false) {
                throw new RuntimeException('This chapter still contains questions and cannot be deleted. Move or delete its questions first.');
            }
            throw $e;
        }
    }
}
