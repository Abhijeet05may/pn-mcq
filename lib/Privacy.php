<?php

/**
 * The facts the privacy notice states and the code must keep true
 * (Digital Personal Data Protection Act, 2023): which version of the
 * notice a person agreed to, who answers complaints, and how long each
 * kind of personal data is kept. includes/legal_content.php words the
 * notice from these; Consent records agreement to VERSION; Retention
 * (cron) deletes on these numbers. Change one here, and the notice and
 * the deleting change with it.
 */

declare(strict_types=1);

final class Privacy
{
    /**
     * The notice's version. Raising it (after changing what the notice
     * says in substance) asks every account to agree again at its next
     * visit; see Student::requireStudent().
     */
    public const VERSION = '2026-12-06';

    /** Sign-in records (IP, device), for security. */
    public const LOGIN_RECORD_DAYS = 90;
    /** The IP address kept on each test. */
    public const ATTEMPT_IP_DAYS = 180;
    /** Failed sign-in counts. */
    public const FAILED_LOGIN_DAYS = 30;
    /** A guest's name, phone and email, after their last test; marks stay, unnamed. */
    public const GUEST_MONTHS = 24;
    /** A copy of each email we send (lib/Notify.php's queue). */
    public const MAIL_DAYS = 30;
    /** A message sent from the Contact page, with the sender's details. */
    public const CONTACT_MONTHS = 12;
    /** An enquiry not admitted, untouched for this long (lib/Enquiry.php). */
    public const ENQUIRY_MONTHS = 24;
    /** An admission form (lib/Admission.php), with its photo and marksheet, after its last change. */
    public const APPLICATION_MONTHS = 6;
    /** A resolved ticket (lib/Ticket.php), with its messages and files, after its last change. */
    public const TICKET_MONTHS = 12;
    /** A conversation on the AI teacher's page (lib/AiTutor.php), after its last message. */
    public const AI_CHAT_MONTHS = 6;
    /** The location of a staff member's punch (lib/Attendance.php); the punch itself stays. */
    public const PUNCH_LOCATION_MONTHS = 12;
    /** The record of which staff member opened which student's record (lib/StudentRecord.php). */
    public const DATA_VIEW_MONTHS = 24;

    /** The Grievance Officer, as set on super/app.php. Empty strings where not set. */
    public static function officer(): array
    {
        return [
            'name'  => trim((string)get_setting('grievance_name')),
            'email' => trim((string)get_setting('grievance_email')) ?: trim((string)get_setting('contact_email')),
            'phone' => trim((string)get_setting('grievance_phone')) ?: trim((string)get_setting('contact_phone')),
        ];
    }

    /** The institute's postal address for the notice, or ''. */
    public static function address(): string
    {
        return trim((string)get_setting('legal_address'));
    }

    /** Is AI help switched on, so question text goes to an AI provider? */
    public static function aiInUse(): bool
    {
        return Ai::enabled() || get_setting('aigen_enabled') === '1' || get_setting('aifix_enabled') === '1';
    }
}
