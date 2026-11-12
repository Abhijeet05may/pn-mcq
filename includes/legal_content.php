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
 *                   ai, signup, mail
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
        'Your tests: the answers you choose, your marks, the time you take, how sure you said you were, and how often you left the test screen.',
        'What you write to us: doubts you ask, mistakes you report in a question, and anything you type into the AI teacher.',
        'For security: the IP address and the kind of device and browser you use when you sign in and when you start a test.',
    ];
    if ($ctx['google']) {
        $collect[] = 'If you choose "Continue with Google": your name, email address and Google\'s account number for you. We never see your Google password.';
    }
    $collect[] = 'In your browser only: a session cookie that keeps you signed in, and your choice of day or night mode.';

    $share = [
        'Our hosting provider, which runs the website and its database for us.',
        'Our email service, to send you sign-in codes and the emails described above.',
    ];
    if ($ctx['google']) {
        $share[] = 'Google, only if you choose to sign in with Google.';
    }
    if ($ctx['ai']) {
        $share[] = 'The AI service that writes the AI teacher\'s answers. It receives the question, your answer choice and what you type to the AI teacher; never your name, email, mobile or roll number. Do not type personal details there.';
    }

    $privacy = [
        ['p', "This notice explains what personal data {$b} (\"we\", \"us\") collects through this website, why, how long we keep it, and the rights you have under the Digital Personal Data Protection Act, 2023. It applies to students, guests and parents who use the site."],
        ['h2', 'Who we are'],
        ['p', "{$b}{$where} is the Data Fiduciary for the personal data on this website: we decide why and how it is used. Questions or complaints go to {$officer}."],
        ['h2', 'What we collect'],
        ['ul', $collect],
        ['p', 'We do not collect your GPS location, your contacts, photos, Aadhaar or any government ID. We do not ask for more than these purposes need.'],
        ['h2', 'Why we use it'],
        ['ul', [
            'To run your tests and show your results, rank and mistakes. A guest who gives an email or mobile number gets a link to come back to their result, opened only with those details.',
            'To sign you in and keep your account safe, including sending you one-time codes.',
            'To prevent cheating, misuse and attacks on the site, which is why sign-ins and test starts record the IP address and device.',
            'To answer your doubts and fix questions you report.',
            'To email you your result after each test, and when a teacher answers your doubt or a new mock paper opens. Every such email has a link that stops them, and your Profile has the same switches.',
            'To improve our questions from totals and averages, never by singling you out.',
        ]],
        ['p', 'We use your data only with your consent, given when you tick the box on our forms, or where the law allows it without consent (for example to meet a legal duty). We do not sell your data, show you advertising, or build a profile of you for anyone else.'],
        ['h2', 'Children'],
        ['p', 'Many of our students are under 18. A student under 18 may use the site only with the agreement of a parent or lawful guardian, which our forms ask for, and a parent or guardian may contact us at any time to see, correct or delete the child\'s data. We do not track children across other websites, monitor their behaviour for advertising, or show them targeted advertising.'],
        ['h2', 'Who else handles it'],
        ['p', 'Our own staff see only what their work needs: teachers who write questions never see students\' contact details or marks. Data Processors that work for us under contract:'],
        ['ul', $share],
        ['h2', 'How long we keep it'],
        ['ul', [
            'Your account and its tests: while the account is in use. If you delete your account, your name, email and mobile are removed at once; your marks stay without your name, so that other students\' ranks do not change.',
            'A guest\'s name, email and mobile: removed ' . Privacy::GUEST_MONTHS . ' months after the last test, the marks again staying without a name. A guest who was given a link to their result keeps it, with those details, until they delete them ("Delete my details" on the result page) or ask us.',
            'Sign-in records (IP address and device): ' . Privacy::LOGIN_RECORD_DAYS . ' days. The IP address on a test: ' . Privacy::ATTEMPT_IP_DAYS . ' days.',
            'One-time codes: a day. Copies of the emails we send you: ' . Privacy::MAIL_DAYS . ' days. Backups of the database: 14 days.',
        ]],
        ['h2', 'Your rights'],
        ['ul', [
            'To get a summary of your data and of what we do with it. Signed-in students can download it from their Profile.',
            'To have it corrected, completed or brought up to date. You can change your name and mobile on your Profile; write to us for anything else.',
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
        ['h2', 'Your account'],
        ['p', 'You can delete your account at any time from your Profile. We may suspend an account that breaks these terms, after telling you why where we can. The site may be unavailable at times for maintenance.'],
        ['h2', 'Responsibility'],
        ['p', 'The site is a practice tool. We do our best to keep it accurate and available, but we are not responsible for loss caused by a wrong question, an interruption, or a device or connection problem, beyond what the law does not let us exclude.'],
        ['h2', 'Law and contact'],
        ['p', 'These terms are governed by the laws of India, and the courts at Delhi have jurisdiction. Questions about these terms: ' . $officer . '. Version: ' . Privacy::VERSION . '.'],
    ];

    return ['privacy' => $privacy, 'terms' => $terms];
};
