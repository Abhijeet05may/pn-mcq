<?php

/**
 * What is new for a student or a parent (Phase 12.2, migration 072): their
 * inbox and the count beside it. Read from the tables that already hold each
 * event, never written on the event, so nothing is missed (the staff bell,
 * lib/Notices.php, works the same way). The only writer of
 * students.notices_seen_at and parents.notices_seen_at.
 *
 * A student sees: homework set or checked, a class of theirs cancelled, a
 * class test sent or its result out, a doubt answered, a fee due or late, a
 * notice, a report card or marks on paper out, something new on the calendar,
 * and messages not read. A parent sees the same of each child that the child
 * would see (and an absent mark, and a parent-teacher meeting to book), never
 * another student. Each item is as the student's own pages show it: results
 * only while results are shown, homework only if it is for them, and so on,
 * because each reader below is the owning lib's.
 */

declare(strict_types=1);

final class Inbox
{
    /** How far back an event is news. */
    public const DAYS = 21;
    public const LIMIT = 40;
    /** The count beside the inbox is worked out at most this often per session. */
    public const COUNT_SECONDS = 60;
    /** The kind of each item, as the inbox and the sign-in window name it. */
    public const LABELS = [
        'homework' => 'Homework', 'timetable' => 'Class', 'class-notes' => 'Class notes', 'class-tests' => 'Class test', 'dpp' => 'DPP', 'doubts' => 'Doubt',
        'fees' => 'Fees', 'notices' => 'Notice', 'report-cards' => 'Report card', 'offline-marks' => 'Test marks',
        'attendance' => 'Attendance', 'messages' => 'Messages', 'calendar' => 'Calendar', 'ptm' => 'Meeting',
        'badges' => 'Badge', 'surveys' => 'Survey', 'tickets' => 'Ticket', 'results' => 'Result',
    ];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'parents' AND COLUMN_NAME = 'notices_seen_at'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /**
     * A student's news, newest first: [key, title, text, at, link]. $parent
     * true words it for their parent and links to the parent's pages.
     */
    public static function forStudent(int $sid, bool $parent = false): array
    {
        $items = [];
        $since = date('Y-m-d H:i:s', strtotime('-' . self::DAYS . ' days'));
        $add = static function (string $key, string $title, string $text, ?string $at, string $link) use (&$items, $since): void {
            if ($at && $at >= $since) {
                $items[] = ['key' => $key, 'title' => $title, 'text' => $text, 'at' => $at, 'link' => $link];
            }
        };
        $safe = static function (callable $f): void {
            try {
                $f();
            } catch (PDOException $e) {
                error_log('inbox: ' . $e->getMessage());
            }
        };
        $home = $parent ? 'parent/index.php?child=' . $sid : null;
        $batches = Batch::idsOf($sid);

        if (Features::on('homework') && Homework::ready() && $batches) {
            $safe(static function () use ($add, $sid, $parent, $home): void {
                foreach (Homework::forStudent($sid) as $h) {
                    if ((int)$h['is_active'] !== 1) {
                        continue;
                    }
                    $add('homework', 'Homework set', $h['title'] . ' · due ' . date('D j M, g:i a', (int)strtotime((string)$h['due_at'])), (string)$h['created_at'], $home ?? 'student/homework.php');
                    if (!$parent && in_array($h['status'], ['checked', 'redo'], true)) {
                        $add('homework', $h['status'] === 'redo' ? 'Homework to do again' : 'Homework checked', (string)$h['title'], (string)$h['checked_at'], 'student/homework.php');
                    }
                }
            });
        }
        if (Features::on('timetable') && Timetable::ready() && $batches) {
            $safe(static function () use ($add, $batches, $home): void {
                $in = implode(',', array_map('intval', $batches));
                foreach (Db::all("SELECT cs.class_date, cs.starts_at, cs.note, cs.marked_at, b.name AS batch_name, sj.name AS subject_name FROM class_sessions cs
                                   JOIN batches b ON b.id = cs.batch_id LEFT JOIN subjects sj ON sj.id = cs.subject_id
                                  WHERE cs.batch_id IN ($in) AND cs.status = 'cancelled' AND cs.class_date >= CURDATE() ORDER BY cs.marked_at DESC LIMIT 10") as $c) {
                    $add('timetable', 'Class cancelled', trim(($c['subject_name'] ?? '') . ' ' . date('D j M', (int)strtotime((string)$c['class_date'])) . ' at ' . Timetable::time(substr((string)$c['starts_at'], 0, 5)))
                        . ($c['note'] ? ': ' . $c['note'] : ''), (string)$c['marked_at'], $home ?? 'student/classes.php?tab=cancelled');
                }
            });
        }
        // A teacher's notes on a class (migration 099): the student's own, never their parent's.
        if (!$parent && $batches && ClassNotes::on()) {
            $safe(static function () use ($add, $sid, $since): void {
                foreach (ClassNotes::recentFor($sid, $since) as $n) {
                    $day = (string)$n['class_date'];
                    $link = $day === date('Y-m-d') ? 'student/classes.php' : 'student/classes.php?' . http_build_query(['tab' => 'past', 'month' => substr($day, 0, 7) !== date('Y-m') ? substr($day, 0, 7) : null, 'notes' => 1]);
                    $what = trim(($n['subject_name'] ?? '') . ' class, ' . date('D j M', (int)strtotime($day)));
                    $add('class-notes', 'Notes from your teacher', $what . ($n['files'] ? ' · ' . count($n['files']) . ' file' . (count($n['files']) === 1 ? '' : 's') : ''),
                        (string)$n['updated_at'], $link . '#cl-session-' . (int)$n['session_id']);
                }
            });
        }
        if (Features::on('class_tests') && TeacherTest::ready() && $batches) {
            $safe(static function () use ($add, $sid, $home): void {
                $rows = TeacherTest::forStudent($sid);
                $sent = $rows ? array_column(Db::all('SELECT id, sent_at FROM teacher_tests WHERE id IN (' . implode(',', array_map('intval', array_column($rows, 'id'))) . ')'), 'sent_at', 'id') : [];
                foreach ($rows as $t) {
                    $add('class-tests', 'Class test set', $t['title'] . ' · opens ' . date('D j M, g:i a', (int)strtotime((string)$t['opens_at'])), (string)($sent[$t['id']] ?? ''), $home ?? 'student/tests.php');
                    if ($t['results_at'] && $t['attempt_id'] && !(int)$t['result_hidden'] && get_setting('show_result_to_student') === '1') {
                        $add('class-tests', 'Result out', (string)$t['title'], (string)$t['results_at'], $home ?? 'student/tests.php');
                    }
                }
            });
        }
        // A DPP from the teacher (migration 097): its result shows when handed in, so only "set".
        if (Features::on('dpp') && TeacherTest::kindReady() && $batches) {
            $safe(static function () use ($add, $sid, $home): void {
                $rows = TeacherTest::forStudent($sid, 'dpp');
                $sent = $rows ? array_column(Db::all('SELECT id, sent_at FROM teacher_tests WHERE id IN (' . implode(',', array_map('intval', array_column($rows, 'id'))) . ')'), 'sent_at', 'id') : [];
                foreach ($rows as $t) {
                    $add('dpp', 'DPP set', $t['title'] . ' · due ' . date('D j M, g:i a', (int)strtotime((string)$t['closes_at'])), (string)($sent[$t['id']] ?? ''), $home ?? 'student/dpp.php');
                }
            });
        }
        // A paper marked again after a key was put right, and a challenge
        // answered (lib/Rescore.php, lib/KeyChallenge.php): only papers whose
        // result the student may see.
        if (Rescore::ready() && get_setting('show_result_to_student') === '1') {
            $safe(static function () use ($add, $sid, $parent, $home): void {
                foreach (Db::all('SELECT a.id, MAX(r.created_at) AS at, COUNT(DISTINCT r.question_id) AS n FROM attempt_rescores r
                                    JOIN quiz_attempts a ON a.id = r.attempt_id
                                   WHERE a.student_id = ? AND ' . Attempt::shownSql('a') . ' GROUP BY a.id ORDER BY at DESC LIMIT 10', [$sid]) as $r) {
                    $a = Attempt::find((int)$r['id']);
                    $add('results', 'Marks changed', ($a ? Attempt::title($a) : 'A paper') . ': ' . (int)$r['n'] . ' question' . ((int)$r['n'] === 1 ? ' was' : 's were') . ' marked again after a key was put right.',
                        (string)$r['at'], $home ?? 'student/home.php');
                }
                if (!$parent && KeyChallenge::ready()) {
                    foreach (Db::all("SELECT kc.status, kc.decided_at FROM key_challenges kc JOIN quiz_attempts a ON a.id = kc.attempt_id
                                       WHERE a.student_id = ? AND kc.status <> 'open' ORDER BY kc.decided_at DESC LIMIT 10", [$sid]) as $c) {
                        $add('results', 'Challenge answered', $c['status'] === 'accepted' ? 'Your challenge of a key was accepted.' : 'Your challenge of a key was looked at: the key stands.',
                            (string)$c['decided_at'], 'student/home.php');
                    }
                }
            });
        }
        if (!$parent && Features::on('doubts')) {
            $safe(static function () use ($add, $sid): void {
                foreach (Db::all("SELECT replied_at FROM doubts WHERE student_id = ? AND reply IS NOT NULL AND replied_at IS NOT NULL ORDER BY replied_at DESC LIMIT 5", [$sid]) as $d) {
                    $add('doubts', 'Doubt answered', 'A teacher answered your doubt.', (string)$d['replied_at'], 'student/doubts.php');
                }
            });
        }
        if (Features::on('fees') && Fees::ready()) {
            $safe(static function () use ($add, $sid, $parent, $home): void {
                foreach (Fees::accountsOf($sid) as $f) {
                    $n = $f['next'];
                    if (!$n) {
                        continue;
                    }
                    $soon = $n['due_on'] <= date('Y-m-d', strtotime('+7 days'));
                    if ($n['state'] === 'overdue' || $soon) {
                        // News from when it became due (or a week before), but
                        // never from before the account was made: a fee given
                        // today would otherwise sink below today's news.
                        $from = (int)strtotime((string)$n['due_on']) - ($n['state'] === 'overdue' ? 0 : 7 * 86400);
                        $made = (int)strtotime((string)($f['created_at'] ?? '')) ?: 0;
                        $add('fees', $n['state'] === 'overdue' ? 'Fee overdue' : 'Fee due soon', $f['title'] . ': ' . Fees::money((int)$n['owed']) . ' due ' . date('j M', (int)strtotime((string)$n['due_on'])),
                            date('Y-m-d H:i:s', min(time(), max($from, $made))), $home ?? 'student/fees.php');
                    }
                }
            });
        }
        $safe(static function () use ($add, $batches, $home): void {
            $where = 'batch_id IS NULL' . ($batches ? ' OR batch_id IN (' . implode(',', array_map('intval', $batches)) . ')' : '');
            foreach (Db::all("SELECT title, created_at FROM announcements WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > NOW()) AND ($where) ORDER BY created_at DESC LIMIT 10") as $a) {
                $add('notices', 'Notice', (string)$a['title'], (string)$a['created_at'], $home ?? 'student/home.php');
            }
        });
        if (Features::on('report_cards') && ReportCard::ready()) {
            $safe(static function () use ($add, $sid, $parent, $home): void {
                foreach (ReportCard::forStudent($sid) as $r) {
                    $add('report-cards', 'Report card out', (string)$r['title'], (string)($r['published_at'] ?? ''), $parent ? 'parent/report_card.php?child=' . $sid . '&id=' . (int)$r['id'] : 'student/report_cards.php');
                }
            });
        }
        if (Features::on('offline_tests') && OfflineTest::ready()) {
            $safe(static function () use ($add, $sid, $home): void {
                foreach (OfflineTest::forStudent($sid, false, 10) as $o) {
                    $add('offline-marks', 'Marks out', (string)$o['title'], (string)($o['results_at'] ?? ''), $home ?? 'student/marks.php');
                }
            });
        }
        if (Calendar::on()) {
            $safe(static function () use ($add, $sid, $parent): void {
                foreach (Calendar::forStudent($sid, date('Y-m-d'), date('Y-m-d', strtotime('+60 days'))) as $e) {
                    $add('calendar', Calendar::KINDS[$e['kind']], $e['title'] . ' · ' . Calendar::days($e) . ($e['kind'] === 'holiday' ? ' (no classes)' : ''),
                        (string)($e['updated_at'] ?? '') ?: (string)$e['created_at'], $parent ? 'parent/calendar.php?child=' . $sid : 'student/calendar.php');
                }
            });
        }
        if ($parent && Ptm::on()) {
            $safe(static function () use ($add, $sid): void {
                foreach (Ptm::openFor($sid) as $d) {
                    $on = $d['title'] . ' on ' . date('D j M', (int)strtotime((string)$d['held_on']));
                    // Once a time is booked, the item says so instead of still asking to book.
                    $booked = array_map(static fn(array $k): string => date('g:i a', (int)strtotime('2000-01-01 ' . $k['slot_at'])) . ' with ' . $k['teacher_name'],
                        Ptm::bookedFor((int)$d['id'], $sid));
                    $add('ptm', 'Parent-teacher meeting', $booked
                        ? $on . ': booked ' . implode(', ', $booked)
                        : $on . ': book a time by ' . date('j M, g:i a', (int)strtotime((string)$d['book_until'])), (string)$d['opened_at'], 'parent/ptm.php');
                }
            });
        }
        // Badges (migration 082).
        if (Badges::on()) {
            $safe(static function () use ($add, $sid, $since, $home): void {
                foreach (Badges::since($sid, $since) as $b) {
                    $add('badges', 'New badge', Badges::LIST[$b['badge']][0] . ': ' . Badges::LIST[$b['badge']][1], (string)$b['earned_at'], $home ?? 'student/badges.php');
                }
            });
        }
        if ($parent && Features::on('attendance') && Attendance::ready()) {
            $safe(static function () use ($add, $sid, $home): void {
                foreach (Db::all("SELECT sa.marked_at, cs.class_date, cs.starts_at, b.name AS batch_name FROM student_attendance sa JOIN class_sessions cs ON cs.id = sa.session_id
                                   JOIN batches b ON b.id = cs.batch_id WHERE sa.student_id = ? AND sa.status = 'absent' ORDER BY sa.marked_at DESC LIMIT 5", [$sid]) as $a) {
                    $add('attendance', 'Absent', $a['batch_name'] . ', ' . date('D j M', (int)strtotime((string)$a['class_date'])) . ' at ' . Timetable::time(substr((string)$a['starts_at'], 0, 5)),
                        (string)$a['marked_at'], (string)$home);
                }
            });
        }
        return $items;
    }

    /** A signed-in student's inbox: their news and their unread messages. */
    public static function student(int $sid): array
    {
        $items = array_merge(self::forStudent($sid), self::own(Ticket::studentViewer($sid), Survey::on() ? Survey::waitingFor('s', $sid) : [], 'student'));
        if (Chat::on()) {
            $n = Chat::unreadCount(Chat::studentViewer($sid));
            if ($n > 0) {
                $at = (string)Db::value("SELECT MAX(x.created_at) FROM chat_members m JOIN chat_messages x ON x.thread_id = m.thread_id
                                          WHERE m.member_kind = 'student' AND m.member_id = ? AND NOT (x.sender_kind = 'student' AND x.sender_id = ?) AND x.id > m.last_read_id", [$sid, $sid]);
                $items[] = ['key' => 'messages', 'title' => 'New messages', 'text' => $n . ' message' . ($n === 1 ? '' : 's') . ' to read.', 'at' => $at, 'link' => 'student/chat.php'];
            }
        }
        return self::sorted($items);
    }

    /** A parent's inbox: each child's news (named), and their unread messages. */
    public static function parent(array $parent): array
    {
        $items = [];
        $children = Guardian::children((int)$parent['id']);
        foreach ($children as $c) {
            foreach (self::forStudent((int)$c['id'], true) as $it) {
                $it['text'] = (count($children) > 1 ? $c['name'] . ': ' : '') . $it['text'];
                $items[] = $it;
            }
        }
        $items = array_merge($items, self::own(Ticket::parentViewer($parent), Survey::on() ? Survey::waitingFor('p', (int)$parent['id'], $parent) : [], 'parent'));
        if (Chat::on()) {
            $n = Chat::unreadCount(Chat::parentViewer($parent));
            if ($n > 0) {
                $items[] = ['key' => 'messages', 'title' => 'New messages', 'text' => $n . ' message' . ($n === 1 ? '' : 's') . ' to read.', 'at' => date('Y-m-d H:i:s'), 'link' => 'parent/chat.php'];
            }
        }
        return self::sorted($items);
    }

    /**
     * What is the person's own rather than the child's (migration 086): a
     * survey waiting for their answer, and their tickets the office answered
     * last. Read through Survey and Ticket.
     */
    private static function own(array $viewer, array $surveys, string $door): array
    {
        $items = [];
        foreach ($surveys as $s) {
            $items[] = ['key' => 'surveys', 'title' => 'A survey for you', 'text' => (string)$s['title'] . ' · anonymous', 'at' => (string)$s['opened_at'], 'link' => $door . '/surveys.php?id=' . (int)$s['id']];
        }
        try {
            if (Ticket::on()) {
                foreach (Ticket::list($viewer, '', '', false, 20) as $t) {
                    if ($t['last_by'] === 'staff' && $t['last_at'] >= date('Y-m-d H:i:s', time() - self::DAYS * 86400)) {
                        $items[] = ['key' => 'tickets', 'title' => $t['status'] === 'resolved' ? 'Ticket resolved' : 'Ticket answered', 'text' => (string)$t['subject'], 'at' => (string)$t['last_at'], 'link' => $door . '/tickets.php?id=' . (int)$t['id']];
                    }
                }
            }
        } catch (PDOException $e) {
            error_log('Inbox tickets: ' . $e->getMessage());
        }
        return $items;
    }

    private static function sorted(array $items): array
    {
        usort($items, static fn($a, $b) => strcmp((string)$b['at'], (string)$a['at']));
        return array_slice($items, 0, self::LIMIT);
    }

    /** When the person last opened their inbox, or null. */
    public static function seenAt(string $kind, int $id): ?string
    {
        if (!self::ready()) {
            return null;
        }
        $v = Db::value('SELECT notices_seen_at FROM ' . ($kind === 'parent' ? 'parents' : 'students') . ' WHERE id = ?', [$id]);
        return $v ? (string)$v : null;
    }

    /** The person has seen everything up to now. */
    public static function markSeen(string $kind, int $id): void
    {
        if (self::ready()) {
            Db::run('UPDATE ' . ($kind === 'parent' ? 'parents' : 'students') . ' SET notices_seen_at = NOW() WHERE id = ?', [$id]);
        }
        $_SESSION['inbox_count'] = ['who' => $kind . ':' . $id, 'at' => time(), 'n' => 0];
    }

    /** Items newer than when the person last looked. */
    public static function newCount(array $items, ?string $seen): int
    {
        return count(array_filter($items, static fn($it) => $seen === null || (string)$it['at'] > $seen));
    }

    /** The count beside the inbox, worked out at most once a minute per session. */
    public static function badge(string $kind, int $id, callable $items): int
    {
        if (!self::ready()) {
            return 0;
        }
        $c = $_SESSION['inbox_count'] ?? null;
        if (is_array($c) && $c['who'] === $kind . ':' . $id && $c['at'] > time() - self::COUNT_SECONDS) {
            return (int)$c['n'];
        }
        $n = self::newCount($items(), self::seenAt($kind, $id));
        $_SESSION['inbox_count'] = ['who' => $kind . ':' . $id, 'at' => time(), 'n' => $n];
        return $n;
    }
}
