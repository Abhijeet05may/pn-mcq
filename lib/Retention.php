<?php

/**
 * Keeping personal data no longer than the Privacy Policy says (DPDP
 * Act: erase once the purpose is served). Run nightly by cron/backup.php,
 * after the backup; the periods are lib/Privacy.php's, which the notice
 * quotes, so the two cannot drift apart.
 *
 *   sign-in records         after Privacy::LOGIN_RECORD_DAYS
 *   a test's IP address     after Privacy::ATTEMPT_IP_DAYS
 *   failed sign-in counts   after Privacy::FAILED_LOGIN_DAYS
 *   one-time codes          after a day
 *   copies of emails sent   after Privacy::MAIL_DAYS
 *   a staff punch's location after Privacy::PUNCH_LOCATION_MONTHS (the punch stays)
 *   a guest's name, mobile, email (and their agreement's identity)
 *                           Privacy::GUEST_MONTHS after their last test;
 *                           the marks stay, unnamed, as Guest::forget() does
 *
 * Accounts are not touched: they are kept while in use and deleted by
 * the student (MyData::erase()) or by staff.
 */

declare(strict_types=1);

final class Retention
{
    /** @return array<string,int> what was removed, by kind */
    public static function run(?int $now = null): array
    {
        $now ??= time();
        $at = static fn(int $seconds): string => date('Y-m-d H:i:s', $now - $seconds);
        $day = 86400;
        $out = [];

        $out['sign_in_records'] = Db::run('DELETE FROM student_logins WHERE created_at < ?', [$at(Privacy::LOGIN_RECORD_DAYS * $day)])->rowCount();
        // A device not seen for as long is no longer signed in anyway.
        $out['devices'] = Db::run('DELETE FROM student_sessions WHERE last_seen_at < ?', [$at(Privacy::LOGIN_RECORD_DAYS * $day)])->rowCount();
        // Teacher users' sign-ins, the same period (1.81.0, lib/TutorSession.php).
        $out['tutor_sign_ins'] = TutorSession::purgeOld();
        $out['test_ips'] = Db::run('UPDATE quiz_attempts SET ip_address = NULL WHERE ip_address IS NOT NULL AND started_at < ?',
            [$at(Privacy::ATTEMPT_IP_DAYS * $day)])->rowCount();
        $out['failed_sign_ins'] = Db::run('DELETE FROM login_attempts WHERE attempted_at < ?', [$at(Privacy::FAILED_LOGIN_DAYS * $day)])->rowCount();
        $out['codes'] = Db::run('DELETE FROM otp_codes WHERE created_at < ?', [$at($day)])->rowCount();
        $out['contact_messages'] = ContactMessage::purgeOld(date('Y-m-d H:i:s', strtotime('-' . Privacy::CONTACT_MONTHS . ' months', $now)));
        $out['applications'] = Admission::purgeOld(date('Y-m-d H:i:s', strtotime('-' . Privacy::APPLICATION_MONTHS . ' months', $now)));
        // A resolved ticket, with its files (migration 086).
        $out['tickets'] = Ticket::purgeOld(date('Y-m-d H:i:s', strtotime('-' . Privacy::TICKET_MONTHS . ' months', $now)));
        // A conversation on the AI teacher's page (migration 088).
        $out['ai_chats'] = AiTutor::purgeOld(date('Y-m-d H:i:s', strtotime('-' . Privacy::AI_CHAT_MONTHS . ' months', $now)));
        $out['enquiries'] = Enquiry::purgeOld(date('Y-m-d H:i:s', strtotime('-' . Privacy::ENQUIRY_MONTHS . ' months', $now)));
        $out['punch_locations'] = Attendance::clearOldLocations(date('Y-m-d H:i:s', strtotime('-' . Privacy::PUNCH_LOCATION_MONTHS . ' months', $now)));
        // Who opened which student's record (migration 068).
        $out['data_views'] = StudentRecord::purgeViews(date('Y-m-d H:i:s', strtotime('-' . Privacy::DATA_VIEW_MONTHS . ' months', $now)));
        $out['emails'] = Db::run('DELETE FROM mail_queue WHERE created_at < ?', [$at(Privacy::MAIL_DAYS * $day)])->rowCount();
        // A result link whose paper was deleted has nothing left to open.
        $out['dead_links'] = Db::run('DELETE l FROM result_links l LEFT JOIN quiz_attempts a ON a.id = l.attempt_id WHERE a.id IS NULL')->rowCount();

        // Guests, a batch a night so a first run on an old database stays short.
        $guestCut = date('Y-m-d H:i:s', strtotime('-' . Privacy::GUEST_MONTHS . ' months', $now));
        $out['guests'] = 0;
        foreach (Guest::staleKeys($guestCut) as $key) {
            if (Guest::forget($key) > 0) {
                $out['guests']++;
            }
        }
        // A guest's agreement keeps its fact and date, not who gave it.
        $out['guest_agreements'] = Db::run(
            "UPDATE consents SET name = NULL, email = NULL, phone = NULL, guardian_contact = NULL, ip_address = '', user_agent = NULL
              WHERE student_id IS NULL AND created_at < ? AND (name IS NOT NULL OR email IS NOT NULL OR phone IS NOT NULL OR ip_address <> '')",
            [$guestCut]
        )->rowCount();

        set_setting('last_retention_at', date('Y-m-d H:i:s', $now));
        return $out;
    }
}
