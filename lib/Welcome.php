<?php
/**
 * The welcome an account is shown on its first visit to the dashboard
 * (migration 087; owner's request of 6 Dec 2026). The only reader and
 * writer of students.welcomed_at, and of the admin's two welcome notes.
 *
 * Shown once, on whichever device comes first: claim() marks the account
 * in the same statement that decides it is due, so two tabs opened at
 * once cannot both show it. What it lists is read from the switches the
 * student's own menu reads, so it never offers what is off for them.
 */

declare(strict_types=1);

final class Welcome
{
    /** The admin's note, one per kind of account, plain text. */
    public const NOTE_KEYS = [Student::TYPE_STUDENT => 'welcome_note_student', Student::TYPE_USER => 'welcome_note_user'];
    public const NOTE_MAX = 1000;
    /** How many things the window lists at most, so it fits a phone. */
    public const MAX_POINTS = 6;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                                                  AND TABLE_NAME = 'students' AND COLUMN_NAME = 'welcomed_at'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /**
     * True once per account: the first call marks it welcomed. A page that
     * gets true must show the welcome on that same response.
     */
    public static function claim(int $studentId): bool
    {
        if (!self::ready() || $studentId <= 0) {
            return false;
        }
        return Db::run(
            'UPDATE students SET welcomed_at = NOW() WHERE id = ? AND welcomed_at IS NULL AND deleted_at IS NULL',
            [$studentId]
        )->rowCount() === 1;
    }

    /** The admin's note for this kind of account, or ''. */
    public static function note(string $type): string
    {
        $key = self::NOTE_KEYS[$type] ?? null;
        return $key === null ? '' : trim((string)get_setting($key));
    }

    /**
     * Saves the notes the form sent (admin Settings). Line breaks are
     * kept; anything past NOTE_MAX characters is cut.
     *
     * @param array<string,mixed> $in type => text
     */
    public static function saveNotes(array $in): void
    {
        foreach (self::NOTE_KEYS as $type => $key) {
            if (!array_key_exists($type, $in)) {
                continue;
            }
            $text = str_replace("\r\n", "\n", trim((string)$in[$type]));
            $text = (string)preg_replace("/\n{3,}/", "\n\n", $text);
            set_setting($key, mb_substr($text, 0, self::NOTE_MAX));
        }
    }

    /**
     * Everything the window shows for the student signed in on this
     * request. Reads the session, as the student's menu does.
     *
     * @return array{type:string,name:string,roll:string,batches:string,note:string,points:list<array{icon:string,title:string,text:string,href:string}>,tests:?string,plans:bool}
     */
    public static function content(): array
    {
        $me = $_SESSION['student'] ?? [];
        $id = (int)($me['id'] ?? 0);
        $type = ($me['type'] ?? '') === Student::TYPE_USER ? Student::TYPE_USER : Student::TYPE_STUDENT;
        $inBatch = $id > 0 && Batch::idsOf($id);

        $points = [];
        $add = static function (string $icon, string $title, string $text, string $href) use (&$points): void {
            $points[] = ['icon' => $icon, 'title' => $title, 'text' => $text, 'href' => url($href)];
        };
        $add('book', 'Practice tests', Access::allows('multi_chapter')
            ? 'Pick one chapter or several, and a level, and practise at your own pace.'
            : 'Pick a chapter and a level, and practise at your own pace.', 'student/select.php?mode=practice');
        if (Access::allows('mock_papers') && Exams::offered()) {
            $add('timer', 'Full mock tests', 'Whole papers on a clock, marked like the real exam.', 'student/select.php?mode=mock');
        }
        if ($inBatch && Features::on('class_tests') && TeacherTest::ready()) {
            $add('tests', 'Class tests', 'Tests your teachers set for your batch.', 'student/tests.php');
        }
        if ($inBatch && Features::on('timetable') && Timetable::ready()) {
            $add('calendar', 'Classes', 'Every class by date with its teacher and room, and the link to a live class.', 'student/classes.php');
        }
        if ($inBatch && Features::on('homework') && Homework::ready()) {
            $add('check', 'Homework', 'Work set for your batch; hand it in here.', 'student/homework.php');
        }
        if (DailySet::available()) {
            $add('flame', 'Daily revision', 'Ten questions a day from your own mistakes and weak chapters.', 'student/daily.php');
        }
        // Study material (migration 090): the first page that holds a file for them.
        if (Notes::canRead() && ($firstPage = array_key_first(array_filter(Notes::pageCounts())))) {
            $add('layers', 'Study material', 'Notes, DPPs, worksheets and more for your class.', Notes::PAGES[$firstPage][2]);
        }
        if (Features::on('videos') && Lectures::ready() && $id > 0 && Lectures::forStudent($id)) {
            $add('play', 'Lectures', 'Recorded classes to watch again.', 'student/lectures.php');
        }
        if (Features::on('notebook')) {
            $add('notebook', 'Notebook', 'Every question you got wrong, kept for revision.', 'student/notebook.php');
        }
        if (Features::on('doubts') && Access::allows('doubts_per_day')) {
            $add('doubt', 'Doubts', 'Ask a teacher about a question you are stuck on.', 'student/doubts.php');
        }
        if (Features::on('progress') && Access::allows('progress')) {
            $add('chart', 'Progress', 'Your strong and weak chapters, worked out from your tests.', 'student/progress.php');
        }

        // A user's daily tests, as their account stands now (free or a plan).
        $tests = null;
        $hasPlan = false;
        if ($type === Student::TYPE_USER) {
            $hasPlan = $id > 0 && Plans::active($id);
            $limit = Access::value('tests');
            if ($limit !== null) {
                $tests = ($hasPlan ? 'Your plan includes ' : 'Your free account includes ')
                    . $limit . ($limit === 1 ? ' test' : ' tests') . ' a day.';
            }
        }

        return [
            'type'    => $type,
            'name'    => (string)($me['name'] ?? ''),
            'roll'    => Student::showsRoll($me) ? (string)($me['roll_no'] ?? '') : '',
            'batches' => $id > 0 ? Batch::namesOf($id) : '',
            'note'    => self::note($type),
            'points'  => array_slice($points, 0, self::MAX_POINTS),
            'tests'   => $tests,
            'plans'   => $type === Student::TYPE_USER && !$hasPlan && (bool)Plans::all(true),
        ];
    }
}
