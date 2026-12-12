<?php

/**
 * What each editor, teacher and admin may open on the staff side (migration 041,
 * admin/control_access.php). The only reader and writer of
 * staff_permissions, and the one place that answers "may this person
 * open this page".
 *
 * The steps, each able only to take away:
 *   1. The Control Panel (lib/Features.php): a feature off is off for all.
 *   2. The super admin's value for admins ('role:admin'). It is also the
 *      ceiling for editors: an admin cannot hand on what admins lack.
 *   3. For an editor or a teacher, the admin's value for their role
 *      ('role:editor', 'role:teacher'). A teacher's own parts
 *      (TEACHER_ONLY) have no admin above them.
 *   4. One person's own value ('person:<id>'), until its end date, in
 *      place of their role's (still under step 2).
 * The super admin is never limited here. No row means open for admins and
 * editors, so an updated site works as it did; a teacher, a role added
 * later, starts from TEACHER (teaching open, the bank shut).
 *
 * Pages are checked in one place: Auth::require() asks guardPage(), which
 * looks the page up in PAGES. tools/test_staff_access.php fails on a
 * qbank/ or admin/ page missing from PAGES and OPEN_PAGES, so a new page
 * cannot slip through unlocked. Actions inside a page that need more than
 * the page (bulk delete in the Questions list) call guard() themselves.
 */

declare(strict_types=1);

final class StaffAccess
{
    public const GROUPS = [
        'bank'   => 'Question bank',
        'ai'     => 'AI',
        'notes'  => 'Notes',
        'people' => 'Students',
        'academic' => 'Classes',
        'tests'  => 'Tests & results',
        'site'   => 'Public site',
        'money'  => 'Money',
        'admin'  => 'Settings',
        'teach'  => 'Teaching',
    ];

    /**
     * key => [label, group, what it covers, editors may have it].
     * Keys are stored; rename one only with a migration.
     */
    public const PERMS = [
        'bank.view'      => ['Question bank', 'bank', 'The whole question bank: the Questions list, passages and AI questions. Locked, every part below is locked too.', true],
        'bank.edit'      => ['Add and edit questions', 'bank', 'Write and change questions and passages, pictures in them, and handle duplicates.', true],
        'bank.delete'    => ['Delete and the recycle bin', 'bank', 'Delete questions, empty and restore the recycle bin.', true],
        'bank.import'    => ['Bulk upload', 'bank', 'Import questions from Word, Excel, CSV or PDF files.', true],
        'bank.chapters'  => ['Chapters, levels and topics', 'bank', 'Add, rename and hide chapters, their levels and topics.', true],
        'bank.reports'   => ['Reported questions', 'bank', 'Mistakes students reported. Shows no student.', true],
        'bank.history'   => ['History and restore', 'bank', 'Earlier versions of a question, and putting one back.', true],
        'bank.publish'   => ['Publish to the live site', 'bank', 'Send chapters from this copy to the live site. It is done from the Chapters page, so it needs Chapters too.', true],
        'bank.verify'    => ['Check questions', 'bank', 'Verify questions someone else wrote, or send them back with a note. Nobody checks a question they changed last.', true],
        'bank.mocks'     => ['Mock tests from a file', 'bank', 'Upload a full mock test from an Excel or CSV file as a fixed paper for a course, and publish it to its students.', true],
        'bank.papers'    => ['Papers to print', 'bank', 'Build a DPP or practice paper from the bank and print it, or save it as PDF, with its answer key.', true],
        'bank.demo'      => ['Demo test', 'bank', 'Sit a test as a student would, without saving anything.', true],
        'ai.generator'   => ['AI generator and studio', 'ai', 'AI writes draft questions for a person to review.', true],
        'ai.checker'     => ['AI checker and fixes', 'ai', 'AI checks questions and proposes fixes; also "Split options with AI" in the import.', true],
        'ai.tools'       => ['AI tools', 'ai', 'The AI tools page of the question bank.', true],
        'notes.upload'   => ['Study material', 'notes', 'Upload, change and hide notes, DPPs, worksheets, syllabus and references.', true],
        'notes.folders'  => ['Classes and subjects', 'notes', 'Shape the study material tree: classes and exams, subjects, chapters, and the batches each class is for.', true],
        'notes.review'   => ['Review teachers\' uploads', 'notes', 'Approve or send back the study files teachers upload.', true],
        'people.students' => ['Institute students', 'people', 'Student accounts, their import and their devices.', false],
        'people.users'   => ['Users', 'people', 'Accounts people made themselves.', false],
        'people.guests'  => ['Guests', 'people', 'Guest details, deleting them, blocking.', false],
        'people.batches' => ['Batches', 'academic', 'Making batches, their course and dates, and putting students in them.', false],
        'academic.courses' => ['Courses and subjects', 'academic', 'Adding, renaming and switching off courses and subjects. They shape every student page.', false],
        'academic.leave' => ['Leave and substitutes', 'academic', 'Approving teachers\' leave and putting substitutes on their classes.', false],
        'academic.lectures' => ['Recorded lectures', 'academic', 'Adding recorded lectures for batches, approving or sending back teachers\' lectures, hiding and deleting them, and who watched.', false],
        'people.enquiries' => ['Enquiries', 'people', 'Enquiries, follow-up, demo classes and admitting a student.', false],
        'people.admission' => ['Admission', 'people', 'The admission desk, and the applications from the public admission form.', false],
        'people.parents' => ['Parents', 'people', 'Adding parents and guardians to students, and seeing their details.', false],
        // Teacher users (outside teachers who buy the paper builder): the super admin's until 1.82.0.
        'people.tutors'  => ['Teacher users', 'people', 'Teachers outside the institute: their accounts, closing one, giving access, their devices and sign-in IPs, the chapters and exam patterns they may use, and the usual limits.', false],
        'academic.tests' => ['Class tests', 'academic', 'Every teacher\'s class tests, their papers and results, and publishing results.', false],
        'academic.cards' => ['Report cards', 'academic', 'Terms of a batch, the report cards worked out from tests, attendance and homework, remarks, publishing and printing.', false],
        'academic.offline' => ['Offline tests', 'academic', 'Tests sat on paper: adding one for any batch, typing its marks and publishing them.', false],
        'academic.attendance' => ['Attendance and hours', 'academic', 'Teachers\' punches and their places, corrections, teaching hours and students\' attendance.', false],
        'academic.calendar' => ['Calendar', 'academic', 'Holidays, exams and events for everyone, a branch, a course or a batch; on a holiday its classes are off.', false],
        'people.ptm'     => ['Parent meetings', 'people', 'Parent-teacher meeting days, the teachers\' hours, and every booking.', false],
        'academic.timetable' => ['Timetable', 'academic', 'Each batch\'s weekly timetable: days, times, teachers, rooms and live class links.', false],
        'academic.homework' => ['Homework', 'academic', 'What teachers set each batch and what students handed in (reading only).', false],
        'people.at_risk' => ['Students at risk', 'people', 'Students who need a look with the reasons, and their limits; a fee reason only with Institute fees too. Kept to the admin\'s branches.', false],
        'people.surveys' => ['Feedback surveys', 'people', 'Making anonymous surveys for a batch\'s students or parents, opening and closing them, and reading what everyone said together. Kept to the admin\'s branches.', false],
        'people.tickets' => ['Tickets', 'people', 'Students\' and parents\' tickets: answering, giving one to an admin, marking it resolved, and the times. Kept to the admin\'s branches.', false],
        'people.doubts'  => ['Doubts', 'people', 'Reading and answering students\' doubts.', false],
        'people.bulk'    => ['Message to many', 'people', 'Notices and emails to a batch\'s students or parents, every student or parent, or enquiries.', false],
        'people.chat'    => ['Conversations', 'people', 'Messages with students, parents and teachers; reading every conversation about a student.', false],
        'people.ai_chats' => ['AI teacher chats', 'people', 'Reading what students asked the AI teacher on its own page, and what it answered. Kept to the admin\'s branches; each opening is noted for the super admin.', false],
        'people.messages' => ['Contact messages', 'people', 'The inbox of the public Contact page and of teacher accounts\' Help & support.', false],
        'people.notices' => ['Notices to students', 'people', 'Announcements on the student dashboard.', false],
        'tests.patterns' => ['Marking and mock papers', 'tests', 'Exam patterns, sections, marking and schedules.', false],
        'tests.attempts' => ['Attempts', 'tests', 'Every paper sat, opening and deleting one.', false],
        'tests.group'    => ['Group tests', 'tests', 'Staff group tests and the students\' own.', false],
        'tests.reports'  => ['Reports and result sheets', 'tests', 'Overviews, batch result sheets and the AI summary.', false],
        'site.posters'   => ['Posters', 'site', 'Pictures in the dashboard carousel.', false],
        'site.blog'      => ['Blog', 'site', 'Writing and publishing articles.', false],
        'site.course_pages' => ['Course pages', 'site', 'The public page of each course.', false],
        'money.plans'    => ['Plans, payments and codes', 'money', 'Paid plans, payments, payment settings, offer and redeem codes.', false],
        'money.payroll'  => ['Salaries', 'money', 'Staff salary profiles, each month\'s slips and paying them. Shut for admins until the super admin opens it.', false],
        'money.ledger'   => ['Income and expenses', 'money', 'The income and expense book: money spent or received outside fees and plans, with bills, and the month\'s statement.', false],
        'money.fees'     => ['Institute fees', 'money', 'Fee structures, students\' fee accounts, recording payments and receipts, reversals.', false],
        'money.tutor_products' => ['Teacher products', 'money', 'What teacher users buy: products and prices, the free trial, offer codes, giving or ending a purchase, and their payments.', false],
        'money.access'   => ['Student feature access', 'money', 'What guests, users, institute students and each plan may use.', false],
        'admin.staff'    => ['Editors and teachers', 'admin', 'Making and changing editor and teacher accounts.', false],
        'admin.control'  => ['Control access', 'admin', 'Locking and unlocking parts of the staff side for editors and teachers (this page).', false],
        'admin.settings' => ['Settings', 'admin', 'Results shown, exam banks, test screens and the other settings.', false],
        'admin.overview' => ['Institute at a glance', 'admin', 'The owner\'s page of the month: admissions, money, attendance and results, each only as far as the person may open the page it comes from.', false],
        // An admin who teaches (2.7.0): on a batch by "I will teach this batch", working in the teacher panel.
        'admin.teach'    => ['Teach batches (teacher panel)', 'admin', 'Put themselves on a batch as its teacher and work in the teacher panel: classes, attendance, homework, class tests and DPPs of their own batches, with every teacher part on there, even those switched off for teachers. The question bank and study material stay in the admin panel.', false],
        // An institute teacher's own parts (migration 043). Their students are
        // those of their own batches; a mobile or an email is never shown (F8).
        'teach.students' => ['Their batches and students', 'teach', 'Their own batches: each student\'s name, roll number and marks. Never a mobile number or an email.', false],
        'teach.assign'   => ['Put students in their batches', 'teach', 'Add institute students to their own batches and take them out.', false],
        'teach.doubts'   => ['Answer doubts', 'teach', 'Doubts from the students of their batches.', false],
        'teach.attempts' => ['Attempts in detail', 'teach', 'Each finished paper of their students, question by question.', false],
        'teach.reports'  => ['Batch reports and CSV', 'teach', 'Weak chapters, most missed questions, and the sheet to download.', false],
        'teach.feedback' => ['Feedback on students', 'teach', 'A note on a student for staff, and if they choose for the student too.', false],
        'teach.materials' => ['Upload study material', 'teach', 'Notes, DPPs, worksheets, syllabus and answer keys for their batches; seen by students once approved.', false],
        'teach.publish'  => ['Publish without review', 'teach', 'Their uploads reach students at once, with no admin or editor review.', false],
        'teach.lectures' => ['Recorded lectures', 'teach', 'Add lectures for their batches (an unlisted YouTube link or a video on the institute\'s host), and see who watched how much.', false],
        'teach.lectures_publish' => ['Publish lectures without review', 'teach', 'Their lectures reach students at once, with no admin review.', false],
        'teach.notices'  => ['Notices to their batches', 'teach', 'Announcements on the dashboards of the students of their own batches.', false],
        'teach.homework' => ['Homework', 'teach', 'Set work for their batches, see who handed it in, and check it with marks and a word.', false],
        'teach.classes'  => ['Their classes', 'teach', 'Their timetable: marking a class taught or cancelled, its live link, and extra classes.', false],
        'teach.class_notes' => ['Class notes', 'teach', 'After a class they took: a short note and photos or PDFs for the batch\'s students (the board, a sheet, what to do next). Students see them at once; parents never do.', false],
        'teach.syllabus' => ['Syllabus progress', 'teach', 'Marking the chapters of their batches in progress or done.', false],
        'teach.punch'    => ['Punch in and out', 'teach', 'Their own punch with the phone\'s location, asking for a forgotten punch, and their hours.', false],
        'teach.attendance' => ['Students\' attendance', 'teach', 'Taking attendance in their classes, and asking the admin to correct an old one.', false],
        'teach.leave'    => ['Leave', 'teach', 'Asking for leave and seeing the answer.', false],
        'teach.tests'    => ['Class tests', 'teach', 'Their own question pool (never the bank), tests for their batches, and publishing the results.', false],
        'teach.dpp'      => ['DPP', 'teach', 'DPPs for their batches from their own questions and the bank, or written by the AI from what they taught, with a printable copy.', false],
        'teach.cards'    => ['Report cards', 'teach', 'The report cards of their batches: each student\'s term, and writing the remark on it.', false],
        'teach.export'   => ['Download sheets', 'teach', 'CSV sheets of their students\' marks (on until switched off).', false],
        'teach.ptm'      => ['Parent meetings', 'teach', 'Their list for a parent-teacher meeting: the times and the students booked, no parent\'s details.', false],
        'teach.messages' => ['Messages', 'teach', 'Conversations with the students of their batches and those students\' parents; no mobile number or email is shown.', false],
        'teach.papers'   => ['Papers to print', 'teach', 'Build a paper from the bank (their subjects) and their own questions, and print it with its answer key.', false],
        'teach.offline'  => ['Offline tests', 'teach', 'Tests sat on paper in their batches: typing the marks, from a list too, and publishing them.', false],
    ];

    /**
     * What a teacher may hold, and what they have until someone sets it
     * (a new role starts as a teacher should: teaching open, the bank shut).
     */
    public const TEACHER = [
        'teach.students' => 1, 'teach.assign' => 0, 'teach.doubts' => 1, 'teach.attempts' => 1, 'teach.reports' => 1,
        'teach.feedback' => 1, 'teach.notices' => 1, 'teach.materials' => 0, 'teach.publish' => 0, 'teach.lectures' => 1, 'teach.lectures_publish' => 0, 'teach.homework' => 1, 'teach.classes' => 1, 'teach.class_notes' => 1, 'teach.syllabus' => 1, 'teach.punch' => 1, 'teach.attendance' => 1, 'teach.leave' => 1, 'teach.tests' => 1, 'teach.dpp' => 1, 'teach.offline' => 1, 'teach.papers' => 1, 'teach.cards' => 1, 'teach.export' => 1, 'teach.messages' => 1, 'teach.ptm' => 1,
        'bank.view' => 0, 'bank.edit' => 0, 'bank.delete' => 0, 'bank.import' => 0, 'bank.chapters' => 0,
        'bank.reports' => 0, 'bank.history' => 0, 'bank.publish' => 0, 'bank.demo' => 0, 'bank.verify' => 0, 'bank.mocks' => 0,
        'ai.generator' => 0, 'ai.checker' => 0, 'ai.tools' => 0, 'notes.upload' => 0, 'notes.folders' => 0,
    ];

    /**
     * Parts shut for admins (and so for everyone under them) until the super
     * admin opens them: what is personal to staff, like salaries (migration 077).
     */
    public const ADMIN_OFF = ['money.payroll'];

    /**
     * Parts that belong to the whole institute, not to a branch (migration
     * 045; 1.59.0, decision F80): accounts and messages that carry no branch
     * (users, guests, the Contact page) and what is set for the whole site.
     * Locked for an admin kept to some branches unless the super admin opens
     * one for that admin (their own value). Every other admin part is kept to
     * the admin's branches on its own page. A new admin page that shows
     * students is either branch-aware or goes in here.
     */
    public const WHOLE_INSTITUTE = [
        'people.users', 'people.guests', 'people.messages',
        'money.plans', 'money.access', 'site.posters', 'site.blog', 'site.course_pages', 'academic.courses',
        'admin.settings', 'admin.control',
        // Teacher users belong to no branch (1.82.0).
        'people.tutors', 'money.tutor_products',
    ];

    /** Parts only a teacher holds: no admin column, no admin ceiling. */
    private const TEACHER_ONLY = ['teach.students', 'teach.assign', 'teach.doubts', 'teach.attempts', 'teach.reports', 'teach.feedback', 'teach.notices', 'teach.materials', 'teach.publish', 'teach.lectures', 'teach.lectures_publish', 'teach.homework', 'teach.classes', 'teach.class_notes', 'teach.syllabus', 'teach.punch', 'teach.attendance', 'teach.leave', 'teach.tests', 'teach.dpp', 'teach.offline', 'teach.papers', 'teach.cards', 'teach.export', 'teach.messages', 'teach.ptm'];

    /** Groups of parts an admin in the teacher panel does not hold there (2.9.5): they are the admin panel's. */
    private const NOT_IN_TEACHER_PANEL = ['bank', 'notes', 'ai'];

    /** A part that rests on a Control Panel feature (lib/Features.php): off there, off for all. */
    public const FEATURE = [
        'ai.generator' => 'ai_generator', 'ai.checker' => 'ai_fixer', 'notes.upload' => 'notes', 'notes.folders' => 'notes', 'notes.review' => 'notes', 'teach.materials' => 'notes',
        'academic.homework' => 'homework', 'teach.homework' => 'homework',
        'people.at_risk' => 'at_risk', 'people.surveys' => 'surveys', 'people.tickets' => 'tickets',
        'academic.calendar' => 'calendar', 'people.ptm' => 'ptm', 'teach.ptm' => 'ptm',
        'academic.timetable' => 'timetable', 'teach.classes' => 'timetable', 'teach.syllabus' => 'timetable', 'teach.class_notes' => 'class_notes',
        'academic.attendance' => 'attendance', 'teach.punch' => 'attendance', 'teach.attendance' => 'attendance',
        'academic.leave' => 'leave', 'teach.leave' => 'leave',
        'academic.tests' => 'class_tests', 'teach.tests' => 'class_tests', 'teach.dpp' => 'dpp',
        'academic.offline' => 'offline_tests', 'teach.offline' => 'offline_tests',
        'bank.papers' => 'paper_builder', 'teach.papers' => 'paper_builder',
        'academic.cards' => 'report_cards', 'teach.cards' => 'report_cards',
        'people.parents' => 'parents',
        'people.tutors' => 'tutors', 'money.tutor_products' => 'tutors',
        'people.enquiries' => 'crm',
        'people.admission' => 'admission',
        'academic.lectures' => 'videos', 'teach.lectures' => 'videos', 'teach.lectures_publish' => 'videos',
        'money.fees' => 'fees', 'money.ledger' => 'ledger', 'money.payroll' => 'payroll',
        'people.doubts' => 'doubts', 'teach.doubts' => 'doubts', 'people.chat' => 'chat', 'people.ai_chats' => 'ai_ask', 'people.bulk' => 'bulk', 'teach.messages' => 'chat', 'people.messages' => 'contact', 'tests.group' => 'group_tests',
        'site.posters' => 'posters', 'site.blog' => 'blog', 'site.course_pages' => 'course_pages', 'money.plans' => 'plans',
    ];

    /** A part that needs another first: locked parent, locked child. */
    private const PARENT = [
        'bank.edit' => 'bank.view', 'bank.delete' => 'bank.view', 'bank.import' => 'bank.view',
        'bank.chapters' => 'bank.view', 'bank.reports' => 'bank.view', 'bank.history' => 'bank.view',
        // Publish is reached from a chapter's row on the Chapters page.
        'bank.publish' => 'bank.chapters', 'bank.demo' => 'bank.view', 'bank.papers' => 'bank.view', 'bank.verify' => 'bank.view', 'bank.mocks' => 'bank.view',
        'ai.generator' => 'bank.view', 'ai.checker' => 'bank.view', 'ai.tools' => 'bank.view',
        'teach.assign' => 'teach.students', 'teach.attempts' => 'teach.students', 'teach.reports' => 'teach.students',
        'teach.feedback' => 'teach.students', 'teach.publish' => 'teach.materials', 'teach.lectures_publish' => 'teach.lectures', 'teach.export' => 'teach.reports',
        'teach.class_notes' => 'teach.classes',
    ];

    /** page => the part it belongs to. Every qbank/ and admin/ page is here or in OPEN_PAGES. */
    public const PAGES = [
        'admin/tutors.php' => 'people.tutors', 'admin/tutor_devices.php' => 'people.tutors', 'admin/tutor_products.php' => 'money.tutor_products',
        'qbank/questions.php' => 'bank.view', 'qbank/ai_questions.php' => 'bank.view', 'qbank/passages.php' => 'bank.view',
        'qbank/question_edit.php' => 'bank.edit', 'qbank/passage_edit.php' => 'bank.edit', 'qbank/rich_image.php' => 'bank.edit',
        'qbank/duplicate_question.php' => 'bank.edit', 'qbank/questions_bulk.php' => 'bank.view', 'qbank/item_stats_refresh.php' => 'bank.view', 'qbank/ai_figure.php' => 'bank.edit',
        'qbank/question_delete.php' => 'bank.delete', 'qbank/trash.php' => 'bank.delete',
        'qbank/bulk_upload.php' => 'bank.import', 'qbank/bulk_pdf.php' => 'bank.import', 'qbank/bulk_preview.php' => 'bank.import', 'qbank/bulk_commit.php' => 'bank.import',
        'qbank/bulk_replace_image.php' => 'bank.import', 'qbank/bulk_upload_cancel.php' => 'bank.import',
        'qbank/chapters.php' => 'bank.chapters', 'qbank/chapter_levels.php' => 'bank.chapters', 'qbank/topics.php' => 'bank.chapters',
        'qbank/question_reports.php' => 'bank.reports', 'qbank/ai_explanations.php' => 'bank.reports',
        'qbank/question_history.php' => 'bank.history',
        'qbank/publish.php' => 'bank.publish', 'qbank/publish_api.php' => 'bank.publish',
        'qbank/demo_test.php' => 'bank.demo',
        'qbank/topic_tagging.php' => 'bank.edit',
        'qbank/verify.php' => 'bank.verify',
        'qbank/mock_papers.php' => 'bank.mocks', 'qbank/mock_paper.php' => 'bank.mocks', 'qbank/mock_preview.php' => 'bank.mocks', 'qbank/mock_ai.php' => 'bank.mocks',
        'qbank/print_papers.php' => 'bank.papers', 'qbank/print_paper.php' => 'bank.papers', 'qbank/print_paper_out.php' => 'bank.papers',
        'qbank/ai_generate.php' => 'ai.generator', 'qbank/ai_generate_step.php' => 'ai.generator', 'qbank/ai_review.php' => 'ai.generator',
        'qbank/ai_review_action.php' => 'ai.generator', 'qbank/ai_draft_edit.php' => 'ai.generator', 'qbank/ai_studio.php' => 'ai.generator',
        'qbank/ai_fix_run.php' => 'ai.checker', 'qbank/ai_fixed.php' => 'ai.checker', 'qbank/ai_fix_action.php' => 'ai.checker',
        'qbank/ai_fix_edit.php' => 'ai.checker', 'qbank/ai_fix_figure.php' => 'ai.checker', 'qbank/ai_fix_one.php' => 'ai.checker',
        'qbank/ai_fix_preview.php' => 'ai.checker', 'qbank/ai_split_preview.php' => 'ai.checker',
        'qbank/ai_tools.php' => 'ai.tools',
        'qbank/notes.php' => 'notes.upload', 'qbank/note_cover.php' => 'notes.upload', 'qbank/note_file.php' => 'notes.upload',
        'qbank/note_folders.php' => 'notes.folders', 'qbank/notes_review.php' => 'notes.review',
        'admin/students.php' => 'people.students', 'admin/student_edit.php' => 'people.students',
        'admin/student_import.php' => 'people.students', 'admin/student_view.php' => 'people.students', 'admin/student_photo.php' => 'people.students',
        'admin/student_doc.php' => 'people.students', 'admin/id_cards.php' => 'people.students',
        'admin/users.php' => 'people.users',
        'admin/guests.php' => 'people.guests',
        'admin/batches.php' => 'people.batches', 'admin/batch_students.php' => 'people.batches', 'admin/batch_promote.php' => 'people.batches',
        'admin/courses.php' => 'academic.courses', 'admin/subjects.php' => 'academic.courses',
        'admin/homework.php' => 'academic.homework', 'admin/homework_file.php' => 'academic.homework',
        'admin/calendar.php' => 'academic.calendar', 'admin/ptm.php' => 'people.ptm', 'teacher/ptm.php' => 'teach.ptm',
        'admin/timetable.php' => 'academic.timetable', 'admin/class_notes.php' => 'academic.timetable', 'admin/class_note_file.php' => 'academic.timetable', 'admin/attendance.php' => 'academic.attendance', 'admin/leave.php' => 'academic.leave',
        'admin/report_cards.php' => 'academic.cards', 'admin/report_card.php' => 'academic.cards', 'admin/report_card_print.php' => 'academic.cards',
        'admin/offline_tests.php' => 'academic.offline', 'admin/offline_test.php' => 'academic.offline',
        'admin/institute.php' => 'admin.overview',
        'admin/teacher_tests.php' => 'academic.tests', 'admin/teacher_test.php' => 'academic.tests', 'admin/teacher_test_check.php' => 'academic.tests', 'admin/answer_file.php' => 'academic.tests',
        'admin/parents.php' => 'people.parents',
        'admin/enquiries.php' => 'people.enquiries', 'admin/enquiry.php' => 'people.enquiries',
        'admin/admission.php' => 'people.admission',
        'admin/application_file.php' => 'people.admission',
        'admin/lectures.php' => 'academic.lectures', 'admin/lecture.php' => 'academic.lectures',
        'admin/ledger.php' => 'money.ledger', 'admin/ledger_bill.php' => 'money.ledger', 'admin/payroll.php' => 'money.payroll', 'admin/payroll_slip.php' => 'money.payroll',
        'admin/fees.php' => 'money.fees', 'admin/fee_structures.php' => 'money.fees', 'admin/fee_student.php' => 'money.fees', 'admin/fee_receipt.php' => 'money.fees',
        'admin/at_risk.php' => 'people.at_risk', 'teacher/at_risk.php' => 'teach.students',
        'admin/surveys.php' => 'people.surveys', 'admin/tickets.php' => 'people.tickets', 'admin/ticket_file.php' => 'people.tickets',
        'admin/doubts.php' => 'people.doubts', 'admin/doubt_file.php' => 'people.doubts', 'admin/chat.php' => 'people.chat', 'admin/chat_file.php' => 'people.chat', 'admin/ai_chats.php' => 'people.ai_chats', 'admin/bulk.php' => 'people.bulk',
        'admin/messages.php' => 'people.messages',
        'admin/announcements.php' => 'people.notices',
        'admin/patterns.php' => 'tests.patterns', 'admin/paper_analysis.php' => 'tests.patterns', 'admin/pattern_edit.php' => 'tests.patterns',
        'admin/attempts.php' => 'tests.attempts', 'admin/rescore.php' => 'tests.attempts', 'admin/challenges.php' => 'tests.attempts', 'admin/attempt_view.php' => 'tests.attempts', 'admin/attempt_delete.php' => 'tests.attempts',
        'admin/group_tests.php' => 'tests.group', 'admin/group_test.php' => 'tests.group',
        'admin/reports.php' => 'tests.reports', 'admin/reports_overview.php' => 'tests.reports',
        'admin/batch_sheet.php' => 'tests.reports', 'admin/ai_tools.php' => 'tests.reports',
        'admin/posters.php' => 'site.posters',
        'admin/blog.php' => 'site.blog', 'admin/blog_edit.php' => 'site.blog', 'admin/blog_ai.php' => 'site.blog',
        'admin/blog_preview.php' => 'site.blog', 'admin/blog_upload.php' => 'site.blog',
        'admin/course_pages.php' => 'site.course_pages', 'admin/course_page_edit.php' => 'site.course_pages',
        'admin/course_page_ai.php' => 'site.course_pages',
        'admin/plans.php' => 'money.plans', 'admin/plan_ai.php' => 'money.plans', 'admin/payments.php' => 'money.plans',
        'admin/payment_settings.php' => 'money.plans', 'admin/coupons.php' => 'money.plans',
        'admin/access.php' => 'money.access',
        'admin/staff.php' => 'admin.staff',
        'admin/control_access.php' => 'admin.control',
        'admin/settings.php' => 'admin.settings',
        'teacher/batch.php' => 'teach.students', 'teacher/student.php' => 'teach.students', 'teacher/student_photo.php' => 'teach.students',
        'teacher/attempt.php' => 'teach.attempts', 'teacher/report.php' => 'teach.reports',
        'teacher/doubts.php' => 'teach.doubts', 'teacher/doubt_file.php' => 'teach.doubts', 'teacher/chat.php' => 'teach.messages', 'teacher/chat_file.php' => 'teach.messages', 'teacher/papers.php' => 'teach.students', 'teacher/notices.php' => 'teach.notices',
        'teacher/materials.php' => 'teach.materials', 'teacher/material_file.php' => 'teach.materials',
        'teacher/lectures.php' => 'teach.lectures', 'teacher/lecture.php' => 'teach.lectures',
        'teacher/homework.php' => 'teach.homework', 'teacher/homework_view.php' => 'teach.homework', 'teacher/homework_file.php' => 'teach.homework',
        'teacher/classes.php' => 'teach.classes', 'teacher/class_note_file.php' => 'teach.classes', 'teacher/syllabus.php' => 'teach.syllabus',
        'teacher/punch.php' => 'teach.punch', 'teacher/hours.php' => 'teach.punch', 'teacher/attendance.php' => 'teach.attendance', 'teacher/leave.php' => 'teach.leave',
        'teacher/report_cards.php' => 'teach.cards', 'teacher/report_card.php' => 'teach.cards', 'teacher/report_card_print.php' => 'teach.cards',
        'teacher/print_papers.php' => 'teach.papers', 'teacher/print_paper.php' => 'teach.papers', 'teacher/print_paper_out.php' => 'teach.papers',
        'teacher/offline_tests.php' => 'teach.offline', 'teacher/offline_test.php' => 'teach.offline',
        'teacher/tests.php' => 'teach.tests', 'teacher/test.php' => 'teach.tests', 'teacher/test_key.php' => 'teach.tests', 'teacher/questions.php' => 'teach.tests', 'teacher/question_edit.php' => 'teach.tests', 'teacher/test_check.php' => 'teach.tests', 'teacher/answer_file.php' => 'teach.tests',
        'teacher/dpp.php' => 'teach.dpp', 'teacher/dpp_draft.php' => 'teach.dpp', 'teacher/dpp_step.php' => 'teach.dpp', 'teacher/dpp_paper.php' => 'teach.dpp', 'teacher/dpp_print.php' => 'teach.dpp',
    ];

    /**
     * Pages nobody is locked out of: the bell, the admin's dashboard (where
     * a locked-out admin lands), and reset.php, which is the super admin's
     * alone already.
     */
    public const OPEN_PAGES = ['qbank/notices.php', 'qbank/notifications.php', 'qbank/news_seen.php', 'admin/dashboard.php', 'admin/reset.php',
        'teacher/index.php', 'teacher/profile.php', 'teacher/my_report.php', 'teacher/calendar.php', 'teacher/my_salary.php', 'qbank/my_salary.php', 'teacher/my_feedback.php'];

    /** Where an editor lands, the first one open to them. */
    private const EDITOR_HOMES = [
        'qbank/questions.php' => 'bank.view', 'qbank/notes.php' => 'notes.upload',
        'qbank/ai_fix_run.php' => 'ai.checker', 'qbank/ai_generate.php' => 'ai.generator',
    ];

    /** audience => key => [value, ends_at], read once a request. */
    private static ?array $rows = null;

    // ---- reading ---------------------------------------------------------------

    /**
     * May this staff member (default: the one signed in) use this part?
     *
     * @param array{id?:int,role?:string}|null $staff
     */
    public static function allows(string $key, ?array $staff = null): bool
    {
        if (!isset(self::PERMS[$key])) {
            throw new InvalidArgumentException("Unknown staff permission $key");
        }
        $staff ??= Auth::user();
        $role = (string)($staff['role'] ?? '');
        if ($role === ROLE_SUPER) {
            return true;
        }
        if (!self::mayHold($role, $key)) {
            return false;
        }
        // An admin in the teacher panel (2.7.0, Auth::teaching()) holds every teacher's own part,
        // even one the admin switched off for teachers (2.9.0, owner's request): they could do it
        // all from the admin side anyway. Leave stays shut: an admin does not ask themselves for
        // it. The bank, study material and the AI tools are shut there (2.9.5, owner's request):
        // the admin has them in the admin panel, so the teacher menu stays a teacher's. Any other
        // part a teacher can hold is the admin's own value.
        if (!empty($staff['as_teacher'])) {
            if (in_array($key, self::TEACHER_ONLY, true)) {
                return $key !== 'teach.leave';
            }
            if (in_array(self::PERMS[$key][1], self::NOT_IN_TEACHER_PANEL, true)) {
                return false;
            }
            $real = Auth::realUser();
            return $real !== null && (int)($real['id'] ?? 0) === (int)($staff['id'] ?? -1)
                && ($real['role'] ?? '') === ROLE_ADMIN && self::allows($key, $real);
        }
        if (isset(self::PARENT[$key]) && !self::allows(self::PARENT[$key], $staff)) {
            return false;
        }
        $id = (int)($staff['id'] ?? 0);
        $ceiling = self::stored('role:admin', $key) ?? (in_array($key, self::ADMIN_OFF, true) ? 0 : 1);
        if ($role === ROLE_ADMIN) {
            $own = self::personValue($id, $key);
            if ($own === null && in_array($key, self::WHOLE_INSTITUTE, true) && Branch::limited($staff)) {
                return false;
            }
            return ($own ?? $ceiling) === 1;
        }
        // What admins lack, editors and teachers lack too; a teacher's own
        // parts have no admin above them.
        if (!in_array($key, self::TEACHER_ONLY, true) && $ceiling !== 1) {
            return false;
        }
        return (self::personValue($id, $key) ?? self::roleValue($role, $key)) === 1;
    }

    /** Whether a role can ever hold a part. */
    public static function mayHold(string $role, string $key): bool
    {
        return match ($role) {
            ROLE_SUPER   => true,
            ROLE_ADMIN   => !in_array($key, self::TEACHER_ONLY, true),
            ROLE_EDITOR  => (bool)(self::PERMS[$key][3] ?? false),
            ROLE_TEACHER => isset(self::TEACHER[$key]),
            default      => false,
        };
    }

    /** The part a part needs first (locked parent, locked child), or null; for the Access guide. */
    public static function needs(string $key): ?string
    {
        return self::PARENT[$key] ?? null;
    }

    /** The parts a role can ever hold, in list order. */
    public static function keysFor(string $role): array
    {
        return array_values(array_filter(array_keys(self::PERMS), static fn($k) => self::mayHold($role, $k)));
    }

    /** Whether the page (as app_page() names it) is open to this staff member. */
    public static function allowsPage(string $page, ?array $staff = null): bool
    {
        $page = strtolower(ltrim(preg_replace('/[?#].*$/', '', $page) ?? '', '/'));
        $key = self::PAGES[$page] ?? null;
        return $key === null || self::allows($key, $staff);
    }

    /** The role's own value as saved (or open), without the person or the parent. */
    public static function roleValue(string $role, string $key): int
    {
        if (!self::mayHold($role, $key)) {
            return 0;
        }
        return self::stored('role:' . $role, $key) ?? ($role === ROLE_TEACHER ? self::TEACHER[$key] : (in_array($key, self::ADMIN_OFF, true) ? 0 : 1));
    }

    /**
     * One person's own values that are still in force.
     *
     * @return array<string,array{0:int,1:?string}> key => [value, ends_at]
     */
    public static function personValues(int $id): array
    {
        $out = [];
        foreach (self::load()['person:' . $id] ?? [] as $key => [$v, $ends]) {
            if ($ends === null || strtotime($ends) > time()) {
                $out[$key] = [$v, $ends];
            }
        }
        return $out;
    }

    /** Staff with a value of their own still in force: id => count. */
    public static function peopleWithOwn(): array
    {
        $out = [];
        foreach (self::load() as $aud => $keys) {
            if (!str_starts_with($aud, 'person:')) {
                continue;
            }
            $n = count(self::personValues((int)substr($aud, 7)));
            if ($n) {
                $out[(int)substr($aud, 7)] = $n;
            }
        }
        return $out;
    }

    /** The parts an editor could ever have, in list order. */
    public static function editorKeys(): array
    {
        return self::keysFor(ROLE_EDITOR);
    }

    // ---- guarding --------------------------------------------------------------

    /** Called by Auth::require() for every staff page. */
    public static function guardPage(): void
    {
        $page = app_page();
        if ($page === '' || !isset(self::PAGES[$page])) {
            return;
        }
        if (!self::allows(self::PAGES[$page])) {
            self::denied(self::PAGES[$page]);
        }
    }

    /** For an action inside a page that needs more than the page itself. */
    public static function guard(string $key): void
    {
        if (!self::allows($key)) {
            self::denied($key);
        }
    }

    /** Where this staff member lands: their role's home, or the first part open to an editor. */
    public static function homeFor(?string $role): string
    {
        if ($role === ROLE_EDITOR && Auth::user()) {
            foreach (self::EDITOR_HOMES as $page => $key) {
                if (self::allows($key)) {
                    return $page;
                }
            }
            return 'qbank/notifications.php';
        }
        return match ($role) {
            ROLE_SUPER   => 'super/index.php',
            ROLE_ADMIN   => 'admin/dashboard.php',
            ROLE_TEACHER => 'teacher/index.php',
            default      => 'qbank/questions.php',
        };
    }

    /** 403, said plainly, with the way home. A fetch gets JSON. */
    public static function denied(string $key): never
    {
        http_response_code(403);
        header('X-Robots-Tag: noindex');
        $label = self::PERMS[$key][0] ?? 'This part';
        $who = Auth::role() === ROLE_ADMIN ? 'the super admin' : 'your admin';
        $wantsJson = str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
            || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
            || (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' && !str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html'));
        if ($wantsJson) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $label . ' is locked for your account.']);
            exit;
        }
        $home = url(self::homeFor(Auth::role()));
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>Locked - ' . e(brand_name()) . '</title>' . favicon_tag()
            . '<link rel="stylesheet" href="' . e(asset_url('assets/css/tokens.css')) . '">'
            . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            . 'font-family:var(--font-ui);background:var(--surface-page);color:var(--text-primary);}'
            . '.box{max-width:440px;margin:var(--space-4);padding:var(--space-6);background:var(--surface-raised);'
            . 'border:1px solid var(--border);border-radius:var(--radius-lg);text-align:center;}'
            . 'h1{font-size:20px;margin:0 0 8px;}p{margin:0 0 16px;color:var(--text-secondary);line-height:1.5;}'
            . 'a{color:var(--accent);font-weight:600;}</style></head><body><div class="box">'
            . '<h1>' . e($label) . ' is locked</h1>'
            . '<p>Your account does not have this part of the staff side. If you need it, ask ' . e($who) . ' to open it under Control access.</p>'
            . '<a href="' . e($home) . '">Go to your start page</a></div></body></html>';
        exit;
    }

    // ---- writing ---------------------------------------------------------------

    /**
     * Why $actor may not set $key for $audience, or null when they may.
     * $on is the value they want; taking away is always allowed to those
     * who may manage the audience at all.
     */
    public static function refuse(array $actor, string $audience, string $key, bool $on): ?string
    {
        if (!isset(self::PERMS[$key])) {
            return 'Unknown part.';
        }
        $role = (string)($actor['role'] ?? '');
        $target = self::audienceRole($audience);
        if ($target === null) {
            return 'Unknown account.';
        }
        if (!self::mayHold($target, $key)) {
            return match ($target) {
                ROLE_EDITOR  => 'Editors never have the admin side.',
                ROLE_TEACHER => 'Teachers do not have this part.',
                default      => 'Admins do not have this part.',
            };
        }
        if ($role === ROLE_SUPER) {
            return null;
        }
        if ($role !== ROLE_ADMIN || !self::allows('admin.control', $actor)) {
            return 'Only the super admin, or an admin with Control access, can change this.';
        }
        if ($target === ROLE_ADMIN) {
            return 'Only the super admin can change what admins may open.';
        }
        // A teacher's own parts belong to no admin; the rest an admin hands on only if they have it.
        if ($on && !in_array($key, self::TEACHER_ONLY, true) && !self::allows($key, $actor)) {
            return 'You cannot open "' . self::PERMS[$key][0] . '" yourself, so you cannot give it.';
        }
        return null;
    }

    /**
     * Save a role's values. $values: key => true/false. Keys the actor may
     * not change are left as they were and named in the result.
     *
     * @return array{changed:int,refused:list<string>}
     */
    public static function saveRole(string $role, array $values, array $actor): array
    {
        $audience = 'role:' . $role;
        $changes = [];
        $refused = [];
        foreach ($values as $key => $on) {
            if (!isset(self::PERMS[$key])) {
                continue;
            }
            $on = (bool)$on;
            $before = self::roleValue($role, $key);
            if ($before === (int)$on) {
                continue;
            }
            $why = self::refuse($actor, $audience, $key, $on);
            if ($why !== null) {
                $refused[] = self::PERMS[$key][0] . ': ' . $why;
                continue;
            }
            Db::run('INSERT INTO staff_permissions (audience, perm_key, value, ends_at, set_by) VALUES (?, ?, ?, NULL, ?)
                     ON DUPLICATE KEY UPDATE value = VALUES(value), ends_at = NULL, set_by = VALUES(set_by)',
                [$audience, $key, (int)$on, (int)($actor['id'] ?? 0) ?: null]);
            $changes[$key] = [$before, (int)$on];
        }
        self::$rows = null;
        if ($changes) {
            StaffAudit::log('access.role', 'All ' . strtolower(StaffLogin::roleLabel($role)) . 's', ['changes' => $changes], $actor);
        }
        return ['changed' => count($changes), 'refused' => $refused];
    }

    /**
     * Save one person's own values. $values: key => true, false, or null
     * (back to their role's). One end date for what is saved together.
     *
     * @return array{changed:int,refused:list<string>}
     */
    public static function savePerson(int $staffId, array $values, ?string $endsAt, array $actor): array
    {
        $audience = 'person:' . $staffId;
        $person = Db::one('SELECT id, role, display_name, username FROM admin_users WHERE id = ?', [$staffId]);
        if (!$person || $person['role'] === ROLE_SUPER) {
            return ['changed' => 0, 'refused' => ['That account cannot be limited here.']];
        }
        if ($endsAt !== null && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endsAt) || strtotime($endsAt . ' 23:59:59') <= time())) {
            return ['changed' => 0, 'refused' => ['The end date must be a day from today on.']];
        }
        $ends = $endsAt !== null ? $endsAt . ' 23:59:59' : null;
        $own = self::personValues($staffId);
        $changes = [];
        $refused = [];
        foreach ($values as $key => $v) {
            if (!isset(self::PERMS[$key])) {
                continue;
            }
            $before = $own[$key][0] ?? null;
            $beforeEnds = $own[$key][1] ?? null;
            $after = $v === null ? null : (int)(bool)$v;
            if ($before === $after && ($after === null || $beforeEnds === $ends)) {
                continue;
            }
            // Taking away, or back to the role, needs only the right to manage
            // this person; giving needs the part itself (refuse()).
            $why = self::refuse($actor, $audience, $key, $after === 1);
            if ($why !== null) {
                $refused[] = self::PERMS[$key][0] . ': ' . $why;
                continue;
            }
            if ($after === null) {
                Db::run('DELETE FROM staff_permissions WHERE audience = ? AND perm_key = ?', [$audience, $key]);
            } else {
                Db::run('INSERT INTO staff_permissions (audience, perm_key, value, ends_at, set_by) VALUES (?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE value = VALUES(value), ends_at = VALUES(ends_at), set_by = VALUES(set_by)',
                    [$audience, $key, $after, $ends, (int)($actor['id'] ?? 0) ?: null]);
            }
            $changes[$key] = [$before, $after];
        }
        self::$rows = null;
        if ($changes) {
            $name = (string)($person['display_name'] ?: $person['username']);
            StaffAudit::log('access.person', $name . ' (' . strtolower(StaffLogin::roleLabel((string)$person['role'])) . ')',
                ['changes' => $changes, 'ends_at' => $ends, 'staff_id' => $staffId], $actor);
        }
        return ['changed' => count($changes), 'refused' => $refused];
    }

    /** Remove every value of one person's own (back to their role), as the actor may. */
    public static function clearPerson(int $staffId, array $actor): array
    {
        $values = array_fill_keys(array_keys(self::personValues($staffId)), null);
        return $values ? self::savePerson($staffId, $values, null, $actor) : ['changed' => 0, 'refused' => []];
    }

    // ---- inside ----------------------------------------------------------------

    private static function audienceRole(string $audience): ?string
    {
        if ($audience === 'role:admin') {
            return ROLE_ADMIN;
        }
        if ($audience === 'role:editor') {
            return ROLE_EDITOR;
        }
        if ($audience === 'role:teacher') {
            return ROLE_TEACHER;
        }
        if (preg_match('/^person:(\d+)$/', $audience, $m)) {
            $r = Db::value('SELECT role FROM admin_users WHERE id = ?', [(int)$m[1]]);
            return in_array($r, [ROLE_ADMIN, ROLE_EDITOR, ROLE_TEACHER], true) ? (string)$r : null;
        }
        return null;
    }

    private static function stored(string $audience, string $key): ?int
    {
        $row = self::load()[$audience][$key] ?? null;
        return $row === null ? null : (int)$row[0];
    }

    private static function personValue(int $id, string $key): ?int
    {
        if ($id <= 0) {
            return null;
        }
        $row = self::load()['person:' . $id][$key] ?? null;
        if ($row === null || ($row[1] !== null && strtotime($row[1]) <= time())) {
            return null;
        }
        return (int)$row[0];
    }

    private static function load(): array
    {
        if (self::$rows !== null) {
            return self::$rows;
        }
        self::$rows = [];
        try {
            foreach (Db::all('SELECT audience, perm_key, value, ends_at FROM staff_permissions') as $r) {
                self::$rows[$r['audience']][$r['perm_key']] = [(int)$r['value'], $r['ends_at']];
            }
        } catch (PDOException $e) {
            // Code uploaded before migration 041 ran: everything open, as before.
            error_log('staff permissions: ' . $e->getMessage());
        }
        return self::$rows;
    }

    /** For tests: forget what was read this request. */
    public static function reset(): void
    {
        self::$rows = null;
    }
}
