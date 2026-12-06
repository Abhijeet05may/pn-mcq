<?php

/**
 * Sends the queued emails (lib/Notify.php), run by the host's scheduler
 * every five minutes, never by a browser. First it queues what the clock
 * brings: mock papers that have just opened, and the staff's morning
 * summary. Prints one line, which the host can e-mail; exits 1 on failure.
 *
 * Hostinger: hPanel > Advanced > Cron Jobs > "Custom", every five
 * minutes (minute field "every 5"), command:
 *
 *     /usr/bin/php /home/USER/domains/SITE/public_html/cron/mail.php
 *
 * The exact command for this installation is shown on Super admin >
 * Sign-in & email.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/config.php';

try {
    // When this job last started and last finished, and how it last failed:
    // shown on the Email log, so a stopped job is seen without hPanel.
    set_setting(Notify::CRON_STARTED, date('Y-m-d H:i:s'));

    // The news the clock brings carries links, and a command line does not
    // know the site's address: it waits until the address is saved.
    $mocks = 0;
    $digest = false;
    $plans = 0;
    $groups = 0;
    $notes = 0;
    $classes = 0;
    $due = 0;
    $wait = '';
    if (Notify::canLink()) {
        $mocks = Notify::queueMockOpenings();
        $digest = Notify::queueStaffDigest();
        $plans = Notify::queuePlanReminders();
        // A teacher user's paper builder access ending soon, or just ended (1.77.0).
        $plans += Tutor::queueRenewReminders();
        $groups = GroupTest::queueReminders();
        $notes = Notify::queueNewNotes();
        // The day's classes, once each morning (Phase 10.1).
        $classes = Notify::queueClassToday();
        // Homework and class tests closing within a day, to those who have not done them (Phase 10.2).
        $due = Homework::queueDueReminders() + TeacherTest::queueDueReminders();
        // Messages unread for a while, one email per conversation an hour at most (migration 071).
        $due += Chat::queueUnreadEmails();
        // Parent-teacher meetings tomorrow, one reminder per booking (migration 073).
        $due += Ptm::queueReminders();
        // Students at risk: the week's counts to staff on Monday, when switched on (1.65.0).
        $digest = AtRisk::queueWeekly() > 0 || $digest;
    } else {
        $wait = '. Mock-paper, group-test, new-notes, classes-of-the-day and summary emails wait: save the site address on Sign-in & email';
    }
    // Tries with usernames that are no account, at most once an hour.
    $unknown = StaffLogin::queueUnknownDigest();
    // Fee reminders carry no link, so they need no site address (lib/Fees.php).
    // Late fees due today (migration 075), before the reminders that mention them.
    Fees::applyLateFees();
    $fees = Fees::queueReminders();
    $r = Notify::sendDue();
    // The bank's problem count, worked out here before it is due so the
    // admin dashboard never waits the seconds it takes. Never stops the mail.
    try {
        $stale = json_decode((string)get_setting('problem_count'), true);
        if (!is_array($stale) || (int)($stale['at'] ?? 0) < time() - (Question::PROBLEM_COUNT_SECONDS - 300)) {
            Question::problemIds();
        }
    } catch (Throwable $e) {
        error_log('Problem count failed: ' . $e->getMessage());
    }
    echo sprintf("Mail: %d sent, %d to retry, %d failed%s%s%s%s%s%s%s%s%s%s%s\n", $r['sent'], $r['retry'], $r['failed'],
        $classes ? ", $classes today's-classes emails queued" : '',
        $due ? ", $due homework and class-test reminders queued" : '',
        $fees ? ", $fees fee reminders queued" : '',
        $mocks ? ", $mocks mock-paper notices queued" : '', $plans ? ", $plans plan reminders queued" : '',
        $groups ? ", $groups group-test reminders queued" : '', $notes ? ", $notes new-notes emails queued" : '', $digest ? ', staff summary queued' : '',
        $unknown ? ", $unknown unknown-username tries reported" : '',
        $r['note'] ? '. ' . $r['note'] : '', $wait);
    set_setting(Notify::CRON_DONE, date('Y-m-d H:i:s'));
    exit(0);
} catch (Throwable $e) {
    error_log('Mail run failed: ' . $e->getMessage());
    fwrite(STDERR, 'Mail run failed: ' . $e->getMessage() . "\n");
    try {
        // The message only, never a path or SQL: error_text() decides.
        set_setting(Notify::CRON_ERROR, date('Y-m-d H:i:s') . '|' . mb_substr(error_text($e), 0, 300));
    } catch (Throwable) {
        // No database: nothing more can be recorded.
    }
    exit(1);
}
