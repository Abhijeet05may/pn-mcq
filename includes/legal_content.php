<?php
/**
 * The Privacy Policy and the Terms & Conditions, as data, worded for the
 * Digital Personal Data Protection Act, 2023 and the rules under it.
 * Facts that must stay true (what is collected, who sees it, how long it
 * is kept, who answers complaints) come from the settings and from
 * lib/Privacy.php, so switching a feature off or changing a number
 * changes the notice too. A lawyer should read the wording once; nothing
 * here is legal advice.
 *
 * Blocks: ['h2', text], ['p', text], ['ul', [items]]. Plain text, escaped
 * when printed.
 *
 * @param array $ctx brand, officer (name, email, phone), address, google,
 *                   ai, signup, mail, city (for the courts in the Terms;
 *                   the Site profile's, else the public content's)
 */

return static function (array $ctx): array {
    $b = $ctx['brand'];
    $o = $ctx['officer'];
    $officer = implode(', ', array_filter([
        $o['name'] !== '' ? $o['name'] . ', our Grievance Officer' : 'our Grievance Officer',
        $o['email'] !== '' ? 'email ' . $o['email'] : '',
        $o['phone'] !== '' ? 'phone ' . $o['phone'] : '',
    ]));
    $where = $ctx['address'] !== '' ? ", {$ctx['address']}" : '';

    $collect = [
        'Your name, and the email address and mobile number you give us. A mobile number is optional unless a test asks for it.',
        'For an account: your roll number, batch and password (stored only as a one-way hash, never readable, even by us).',
        'If you are a student of the institute, what it keeps on your record: date of birth, gender (or that you prefer not to say), address, school and class, admission number and date, an emergency contact (name, relation, mobile) and your photo, and documents the institute keeps for you (such as a marksheet, a birth or transfer certificate, or a photo ID as a picture). We never keep an Aadhaar or any other identity number. Your teachers see your photo, nothing else of this record. Each time a member of staff opens your record or one of your papers, we note who and when, so the institute can check that only those who need it looked.',
        'Your tests: the answers you choose, your marks, the time you take, how sure you said you were, and how often you left the test screen.',
        'What you write to us: doubts you ask (with any photo or PDF you add to them), mistakes you report in a question, and anything you type into the AI teacher. On the AI teacher\'s own page, where the institute switches it on, we keep each question you ask and the answer, and note that you sent a photo (the photo itself goes to the AI service and is not kept). The institute\'s office can read these conversations.',
        'Messages in the app, where the institute switches them on: what you and your teachers or the office write to each other, with any photo or PDF, and when each was read. Nobody in a conversation is shown your mobile number or email. The institute\'s office can read every conversation about a student, so that it can keep them safe and answer for them.',
        'Parent-teacher meetings, where the institute holds them: the time a parent books with each teacher and for which child. The teacher sees the time and the student\'s name, roll number and batch, never the parent\'s mobile number or email.',
        'Tickets, where the institute switches them on: a complaint or request you raise with the office, its category, what you and the office write, with any photo or PDF, and when it was answered and resolved. Only the office reads them; a parent\'s ticket is not shown to the child.',
        'Feedback surveys, where the institute switches them on: that you answered a survey (so that nobody answers twice) and, kept apart from it with no name and no time, what you answered and whether a student or a parent gave it. The institute sees only what everyone said together, from five answers on, and a teacher only their own average rating.',
        'For security: the IP address and the kind of device and browser you use when you sign in and when you start a test.',
    ];
    if ($ctx['google']) {
        $collect[] = 'If you choose "Continue with Google": your name, email address and Google\'s account number for you. We never see your Google password.';
    }
    $collect[] = 'Only where the institute switches them on: recorded lectures are played from a video host, which receives your name and roll number to show over the video; online classes run on Zoom; and an absent alert may go to your parent\'s mobile by SMS or WhatsApp through a messaging provider. Each such provider works for us under contract and only for that purpose.';
    $collect[] = 'If you fill in our admission form: the student\'s name, email (proved with a code), mobile, date of birth, gender, address, school and class, the batch chosen, a parent\'s or guardian\'s name, relation, email and mobile, a photo and, if you add it, a marksheet, to decide the admission and to contact you. If the student is admitted, these become their record; either way the form is deleted ' . Privacy::APPLICATION_MONTHS . ' months after it was last changed, and refused forms lose their photo and marksheet at once.';
    $collect[] = 'If you ask about joining (at the office, by phone or on the Contact page): your name, mobile, email, the course you asked about and our notes of each conversation, to answer you and follow up. If you do not join, these are deleted ' . Privacy::ENQUIRY_MONTHS . ' months after we last spoke.';
    $collect[] = 'If you pay fees to the institute: what you owe, discounts, and each payment (amount, method, reference, date, receipt number, and for a payment made online who paid it and the payment provider\'s reference). These are the institute\'s accounts and are kept as the law on accounts requires, even if you delete your account.';
    $collect[] = 'If you are a teacher with a teacher account (not a student): your name, email, mobile if given, the institute name and logo you put on your papers, what you teach, the papers you build, the products you buy and your payments for them, the Privacy Policy version you agreed to, the IP address, browser and time of each sign-in and of each device you are signed in on (kept to show you, to keep your account to a set number of devices, and for security), and if you choose "Continue with Google", Google\'s account number for you (never your Google password; your teacher account stays apart from any student account with the same email). You never see a student\'s details, and students never see yours.';
    $collect[] = 'If you or the institute add your parent or guardian: their name, email and (if given) mobile, so they can sign in. A parent you name yourself (when making your account, or on your Profile) is emailed how to sign in and sees nothing until they sign in with a code sent to that email and confirm that they are your parent or guardian; we keep that agreement, with the date and their IP address. They then see what you see of your attendance, classes, homework, results and teachers\' notes, and get an email if you are marked absent.';
    $collect[] = 'If you are in one of our batches: your attendance in each class, the homework you hand in (photos, PDFs or what you write) and your written answers in class tests (what you type and photos of your working), the marks of tests you sit on paper in class, your report cards (worked out from these, with your teacher\'s remark), with your teacher\'s marks, comments and remarks, and notes your teachers write about your progress (they choose which of these you see).';
    $collect[] = 'If you read study notes on the site: which notes you opened and when, to show you the ones you opened lately and to count how often each note is read.';
    $collect[] = 'If you watch recorded lectures: which ones you opened, how much of each you played (in ten-second pieces) and where you stopped, so you can carry on where you left off and your teachers can see who has watched. Your parent does not see it.';
    $collect[] = 'If you write to us on the Contact page: your name, the email address or mobile number you give, the topic and your message.';
    $collect[] = 'If you buy a plan: which plan, when, the amount and the payment provider\'s reference for it. Never your card, UPI or bank details.';
    $collect[] = 'In your browser only: a session cookie that keeps you signed in, and your choice of day or night mode.';

    $share = [
        'Our hosting provider, which runs the website and its database for us.',
        'Our email service, to send you sign-in codes and the emails described above.',
        'Our payment provider, only when you buy a plan or pay fees online: your name, email, mobile and the amount, so it can take the payment. We never see or keep your card, UPI or bank details.',
    ];
    if ($ctx['google']) {
        $share[] = 'Google, only if you choose to sign in with Google.';
    }
    if ($ctx['ai']) {
        $share[] = 'The AI service that writes the AI teacher\'s answers. It receives the question, your answer choice and what you type to the AI teacher, and a photo of a question you send it; never your name, email, mobile or roll number. Do not type personal details there.';
    }

    $privacy = [
        ['p', "This notice explains what personal data {$b} (\"we\", \"us\") collects through this website, why, how long we keep it, and the rights you have under the Digital Personal Data Protection Act, 2023. It applies to students, guests and parents who use the site."],
        ['h2', 'Who we are'],
        ['p', "{$b}{$where} is the Data Fiduciary for the personal data on this website: we decide why and how it is used. Questions or complaints go to {$officer}."],
        ['h2', 'What we collect'],
        ['ul', $collect],
        ['p', 'We do not collect your GPS location, your contacts, the photos on your phone (only a photo you choose to hand in), Aadhaar or any government ID. We do not ask for more than these purposes need.'],
        ['h2', 'Why we use it'],
        ['ul', [
            'To run your tests and show your results, rank and mistakes. A guest who gives an email or mobile number gets a link to come back to their result, opened only with those details.',
            'To sign you in and keep your account safe, including sending you one-time codes.',
            'To prevent cheating, misuse and attacks on the site, which is why sign-ins and test starts record the IP address and device.',
            'To answer your doubts, your messages from the Contact page, and fix questions you report.',
            'To run your classes if you are in a batch: the timetable, attendance, homework and your teachers\' feedback.',
            'To email you your result after each test, and when a teacher answers your doubt, a new mock paper opens, new study notes are added (once a day) or your plan is about to end; and, for the students of a batch, the day\'s classes each morning, a class cancelled or moved, homework or a class test set for you, and one closing within a day that you have not done. Every such email has a link that stops them, and your Profile has the same switches.',
            'To improve our questions from totals and averages, never by singling you out.',
        ]],
        ['p', 'We use your data only with your consent, given when you tick the box on our forms, or where the law allows it without consent (for example to meet a legal duty). We do not sell your data, show you advertising, or build a profile of you for anyone else.'],
        ['h2', 'Children'],
        ['p', 'Many of our students are under 18. A student under 18 may use the site only with the agreement of a parent or lawful guardian, which our forms ask for. When such a student making an account gives a parent\'s email, the parent is emailed and may confirm their agreement themselves after signing in with a code sent to that address. A parent or guardian may contact us at any time to see, correct or delete the child\'s data. We do not track children across other websites, monitor their behaviour for advertising, or show them targeted advertising.'],
        ['h2', 'Who else handles it'],
        ['p', 'Our own staff see only what their work needs: teachers who write questions never see students\' contact details or marks, and your batch\'s teachers see your name, roll number, marks, attendance and homework, never your email or mobile. Data Processors that work for us under contract:'],
        ['ul', $share],
        ['h2', 'How long we keep it'],
        ['ul', [
            'Your account and its tests: while the account is in use. If you delete your account, your name, email and mobile are removed at once; your marks stay without your name, so that other students\' ranks do not change.',
            'A guest\'s name, email and mobile: removed ' . Privacy::GUEST_MONTHS . ' months after the last test, the marks again staying without a name. A guest who was given a link to their result keeps it, with those details, until they delete them ("Delete my details" on the result page) or ask us.',
            'Sign-in records (IP address and device): ' . Privacy::LOGIN_RECORD_DAYS . ' days. The IP address on a test: ' . Privacy::ATTEMPT_IP_DAYS . ' days.',
            'Which study notes you opened: while your account is in use; removed with it.',
            'How much of each recorded lecture you watched: while your account is in use; removed with it.',
            'Messages in the app: while your account is in use. Deleting a student\'s account deletes every conversation about them; deleting a parent\'s account deletes the conversations they are in.',
            'Parent-teacher meeting bookings: while the accounts are in use; deleted with the parent\'s or the student\'s account.',
            'Tickets: ' . Privacy::TICKET_MONTHS . ' months after a resolved ticket was last changed; deleted, with its files, with the account of the student it is about, or of the parent who raised it.',
            'Conversations on the AI teacher\'s page: ' . Privacy::AI_CHAT_MONTHS . ' months after the last message; you can delete one sooner, and all go with your account.',
            'Feedback surveys: the note that you answered goes with your account; the anonymous answers stay with the survey until the institute deletes it, as nobody can tell whose they are.',
            'Your record (date of birth, address, school, emergency contact, photo, documents and the rest): while your account is in use; emptied, and the photo and documents deleted, when the account is deleted. The note of which staff member opened your record: ' . Privacy::DATA_VIEW_MONTHS . ' months.',
            'Attendance, homework you handed in, your written answers in class tests, marks of tests on paper with their remarks, remarks on your report cards, and teachers\' notes about you: while your account is in use; removed with it (the marks of a class test or a test on paper stay, without your name or the remark, as for any test).',
            'A teacher account: while it is in use; deleted with its logo, papers and sign-in records when you delete it ("Settings"), or when we close the service. Its sign-in records (IP address and device) are deleted after ' . Privacy::LOGIN_RECORD_DAYS . ' days. The record that you agreed to this notice is kept without your name.',
            'Messages sent on the Contact page: ' . Privacy::CONTACT_MONTHS . ' months.',
            'Admission forms: ' . Privacy::APPLICATION_MONTHS . ' months after they were last changed (a refused form\'s photo and marksheet: deleted when it is refused).',
            'Records of plans and teachers\' products bought, and of payments: as long as the law on accounts and tax requires, even after an account is deleted, without being used for anything else.',
            'One-time codes: a day. Copies of the emails we send you: ' . Privacy::MAIL_DAYS . ' days. Backups of the database: 14 days.',
        ]],
        ['h2', 'Your rights'],
        ['ul', [
            'To get a summary of your data and of what we do with it. Signed-in students can download it from their Profile.',
            'To have it corrected, completed or brought up to date. You can change your name and mobile, and as a student of the institute your address, school and class, on your Profile; write to us for anything else.',
            'To have it erased, and to withdraw your consent at any time, as easily as you gave it: "Delete my account" on your Profile, or write to us. A guest can write to us with the name, email or mobile they used.',
            'To nominate another person to use these rights for you if you die or cannot act for yourself: write to us with their name and contact.',
            'To complain to us, and, if you are not satisfied with our answer, to the Data Protection Board of India.',
        ]],
        ['p', 'Write to ' . $officer . '. We answer as soon as we can, and in any case within the time the law allows.'],
        ['h2', 'How we protect it'],
        ['p', 'The site uses an encrypted connection (HTTPS). Passwords are stored only as one-way hashes, sign-in codes only as keyed hashes, and secret keys encrypted. Each member of staff sees only their own area, and every change to a question is recorded. If your personal data is ever breached, we will tell you and the Data Protection Board as the law requires.'],
        ['h2', 'Changes to this notice'],
        ['p', 'If we change this notice in a way that matters, we will ask you to agree again the next time you sign in. Version: ' . Privacy::VERSION . '.'],
    ];

    $terms = [
        ['p', "These terms apply to anyone who uses {$b}'s test website. By ticking the box on our forms you agree to them and to our Privacy Policy. If you are under 18, a parent or lawful guardian must agree to them for you."],
        ['h2', 'Using the site'],
        ['ul', [
            'Give your real name and your own email and mobile number. One account is for one person; do not share your password or sign-in codes.',
            'Sit tests yourself, without help or copying. Do not try to see answers early, run several sittings to collect questions, or interfere with the timer.',
            'Do not attack, overload or try to get into parts of the site that are not yours, or use automated tools on it.',
            'Questions, solutions and papers belong to ' . $b . '. Do not copy, publish or sell them.',
        ]],
        ['h2', 'Security records'],
        ['p', 'For security, to prevent cheating and to protect your account, the site records the IP address and the kind of device and browser used when you sign in and when you start a test. It does not ask for or record your GPS location. The Privacy Policy says how long these records are kept.'],
        ['h2', 'Results'],
        ['p', 'Marks are worked out by the server from the answer key held there. We check questions carefully, but a question or key can be wrong; report it from your result page and we will check it. Ranks and percentiles compare you with others who sat the same test here, not with any national exam. Exam names belong to the bodies that conduct them; this site is not connected with any of them.'],
        ['h2', 'Paid plans'],
        ['ul', [
            'A plan is paid once, at the price shown when you pay, and lasts the number of days shown. It does not renew by itself; nothing more is ever taken from your card or account.',
            'A plan starts as soon as the payment is confirmed. If you buy a plan while one is running, the new one starts at once and the days left on the old one are added to it.',
            'Refunds: a plan is a digital service that starts at once, so it is not refunded once it has started. If you were charged twice, or paid and the plan did not start, write to ' . $officer . ' within 7 days with the payment reference and the money will be returned to the way you paid.',
            'Payments are taken by our payment provider. We never see or keep your card, UPI or bank details.',
            'What each plan includes can be seen on the Plans page before you pay. An institute student who is given a plan by the institute follows the institute\'s own terms.',
        ]],
        ['h2', 'Teacher accounts'],
        ['ul', [
            'A teacher account buys products: access to the paper builder for a number of days, with papers a month, questions a paper and the chapters shown on the product before you pay. Each is paid once and does not renew by itself.',
            'A product starts as soon as the payment is confirmed. Buying the same product while it runs adds its days after the end of the one you hold; different products run side by side. The refund rule above applies to products as to plans.',
            'Papers you build are for your own students and classes. You may print them and hand them out, but not sell, publish or share the questions on their own, in print or online. Each printed paper names you as its licensee.',
            'We may close a teacher account that breaks these terms, after telling you why where we can. Papers you already printed stay yours to use.',
        ]],
        ['h2', 'Your account'],
        ['p', 'You can delete your account at any time from your Profile. We may suspend an account that breaks these terms, after telling you why where we can. The site may be unavailable at times for maintenance.'],
        ['h2', 'Responsibility'],
        ['p', 'The site is a practice tool. We do our best to keep it accurate and available, but we are not responsible for loss caused by a wrong question, an interruption, or a device or connection problem, beyond what the law does not let us exclude.'],
        ['h2', 'Law and contact'],
        ['p', 'These terms are governed by the laws of India, and the courts '
            . (($ctx['city'] ?? '') !== '' ? 'at ' . $ctx['city'] : 'of the place where ' . $b . ' has its office')
            . ' have jurisdiction. Questions about these terms: ' . $officer . '. Version: ' . Privacy::VERSION . '.'],
    ];

    return ['privacy' => $privacy, 'terms' => $terms];
};
