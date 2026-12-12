<?php

/**
 * Every word on the public homepage (index.php), as data.
 *
 * Kept in one file so a copy of the app for another institute changes
 * its homepage here and nowhere else. The page itself only draws what
 * this returns.
 *
 * Rules for whoever edits it:
 * - Nothing that is not true. No invented results, toppers, years or
 *   teachers. A field left empty hides its part of the page.
 * - What the site does is worded from $ctx, which index.php fills from
 *   the settings, so switching a feature off never leaves the homepage
 *   promising it.
 * - Plain text only; the page escapes everything. {brand}, {questions},
 *   {chapters} and {mocks} are filled in when it is drawn.
 * - Exam patterns change. Check them against the official bulletins
 *   each year and move 'updated' when you do.
 *
 * Block types a section may use: p, h3, ul, ol, checks (ticked list),
 * table, note, links, cards, palette (the five-state legend), mock (the
 * drawn test screen), split (two columns of blocks), chapters (the live
 * chapter list).
 *
 * @param array $ctx brand, loginMode, guestVerify, showResult,
 *                   showSolutions, ai, leaderboard, phone, email,
 *                   plans (any paid plan on sale), payOnline (a gateway set up)
 *
 * The other public pages (features, exams, pricing, FAQ…) read their words
 * from here too: 'pages' holds each page's title, description and opening
 * lines, written so the first sentence answers the page's question.
 * {questions+} and {people+} are live counts rounded down (PublicSite).
 */

declare(strict_types=1);

return static function (array $ctx): array {
    $mode     = $ctx['loginMode'];
    $guests   = $mode !== Student::LOGIN_REQUIRED;
    $accounts = $mode !== Student::LOGIN_OFF;
    // Anyone may make their own account (Student::signupOpen()).
    $signup   = !empty($ctx['signup']);
    // A guest must confirm their email with a code (super/signin.php).
    $codeGuest = !empty($ctx['guestVerify']);
    $guestAsk = $codeGuest
        ? "Type your name and email; we email you a six-digit code to confirm it. A phone number is optional"
        : "A phone number and email are optional";

    $who = match ($mode) {
        Student::LOGIN_OFF      => "Type your name to begin. $guestAsk, and no account or password is needed.",
        Student::LOGIN_REQUIRED => ($signup
            ? "Make a free account with your email, or sign in with the roll number and password given to you by the institute."
            : "Sign in with the roll number and password given to you by the institute.")
            . " Your tests, results and notebook stay with your account.",
        default                 => ($codeGuest
            ? "Type your name and email and confirm the email with the code we send"
            : "Type your name and start straight away")
            . ", or sign in with the roll number and password given to you by the institute to keep a history of every test you sit.",
    };

    // ---- why students use it: short, scannable, each one true -------
    $features = [
        ['phone', 'Works on any phone', "The Modern test screen is built for phones. Nothing to install: it runs in the browser you already have, even on a slow connection."],
        ['screen', 'The real exam screen', "The Exam Center screen copies the computer-based test layout: the five-colour palette, section tabs, Save & Next and Mark for Review."],
        ['wifi', 'Safe when the internet drops', "Answers are kept on your device and sent the moment the connection returns. Nothing you answered is lost."],
        ['clock', 'A clock you can trust', "The deadline is kept by the server. A sleeping phone or a closed browser neither adds nor takes away time."],
        ['shield', 'A fair paper for everyone', "The answer key never reaches your device during a test, and every paper is marked on the server with the exam's own scheme."],
    ];
    if ($ctx['showResult']) {
        $features[] = ['chart', 'Results that teach', "See every chapter's score weakest first, the time each question took, and your rank among everyone who sat the same paper."];
    }
    if ($accounts) {
        $features[] = ['book', 'A mistake notebook', "With a student account, every question you got wrong is gathered in one place to revise and practise again."];
        $features[] = ['chat', 'Ask a doubt', "Ask the teachers about any question from your finished papers and read their reply in the app."];
    }
    if ($ctx['ai']) {
        $features[] = ['spark', 'AI study help, after the test', "Signed-in students can have a wrong answer explained or a finished paper reviewed. It never works during a test."];
    }

    // ---- exams ----------------------------------------------------------
    $exams = [
        [
            'id'    => 'jee-main',
            'name'  => 'JEE Main',
            'tag'   => 'NTA · computer-based · January and April',
            'chips' => [['75', 'questions'], ['3 hours', 'duration'], ['+4 / −1', 'marking'], ['25', 'in physics']],
            'summary' => "The entrance examination for the NITs, IIITs and other centrally funded technical institutes, and the qualifying step for JEE Advanced. Paper 1 has 25 questions each in Physics, Chemistry and Mathematics, all compulsory.",
            'blocks' => [
                ['p', "JEE Main is conducted by the National Testing Agency (NTA) as a computer-based test, usually in two sessions, in January and in April."],
                ['p', "Paper 1 (B.E./B.Tech.) has 75 questions in three subjects. Each subject has 25 questions: 20 multiple-choice questions with one correct option, and 5 questions whose answer is a number you type in. From 2025 all 75 are compulsory; the earlier choice of answering any 5 of 10 numerical questions was removed."],
                ['table', 'JEE Main Paper 1 at a glance', ['Subject', 'Multiple choice', 'Numerical value', 'Marks'], [
                    ['Physics', '20', '5', '100'],
                    ['Chemistry', '20', '5', '100'],
                    ['Mathematics', '20', '5', '100'],
                    ['Total', '60', '15', '300'],
                ]],
                ['ul', [
                    "Marking: +4 for a correct answer, −1 for a wrong one, 0 for a question left unanswered. The negative mark applies to the numerical questions too.",
                    "Time: 3 hours for the whole paper. There is no separate time limit for each subject.",
                    "What it means for physics: split evenly, that is 2 minutes 24 seconds a question. Physics numericals often take longer than that, so decide in practice which subject you open first.",
                ]],
            ],
        ],
        [
            'id'    => 'jee-advanced',
            'name'  => 'JEE Advanced',
            'tag'   => 'An IIT, for the Joint Admission Board · computer-based',
            'chips' => [['2 papers', 'both compulsory'], ['3 hours', 'each paper'], ['Changes', 'pattern by year'], ['Partial', 'marking']],
            'summary' => "The entrance examination for the IITs, open to the top performers of JEE Main. Its pattern changes from year to year, and its one-or-more-correct questions use partial marking.",
            'blocks' => [
                ['p', "JEE Advanced is conducted each year by one of the IITs on behalf of the Joint Admission Board, as a computer-based test with two compulsory papers of 3 hours each. Only candidates who place among the top performers in JEE Main Paper 1 may register; in recent years that has been about 2.5 lakh candidates across all categories."],
                ['p', "Unlike JEE Main, the pattern is not fixed. The number of questions, the kinds of question and the marks for each change from year to year and are printed in the paper's own instructions. Recent papers have used these kinds of question in every subject:"],
                ['ul', [
                    "Single correct: four options, exactly one right.",
                    "One or more correct: four options, any number of them right, with partial marking.",
                    "Numerical value: the answer is a number, sometimes to two decimal places.",
                    "Matching and paragraph questions: match two lists, or answer several questions on one passage.",
                ]],
                ['table', 'Partial marking for one-or-more-correct questions (recent JEE Advanced papers)', ['What you chose', 'Marks'], [
                    ['Exactly the correct options, all of them', '+4'],
                    ['Three options, all correct, when four are correct', '+3'],
                    ['Two options, both correct, when three or more are correct', '+2'],
                    ['One option, correct, when two or more are correct', '+1'],
                    ['Nothing', '0'],
                    ['Any wrong option among the ones chosen', 'Negative (−2 in recent papers)'],
                ]],
                ['p', "On this site the marking is set separately for each section of each test, including the partial-marking ladder. When the exam changes its scheme, the teachers change the numbers and every new paper is marked the new way."],
            ],
        ],
        [
            'id'    => 'neet',
            'name'  => 'NEET (UG)',
            'tag'   => 'NTA · pen and paper (OMR) · one sitting',
            'chips' => [['180', 'questions'], ['3 hours', 'duration'], ['+4 / −1', 'marking'], ['45', 'in physics']],
            'summary' => "The single entrance test for MBBS, BDS and other undergraduate medical courses in India. It gives about a minute a question, the tightest timing of the four exams.",
            'blocks' => [
                ['p', "NEET (UG) is conducted by the NTA as a pen-and-paper test answered on an OMR sheet, in one sitting. From 2025 the paper has 180 questions in 3 hours (180 minutes), all compulsory. The optional Section B used until 2024 was dropped."],
                ['table', 'NEET (UG) at a glance', ['Subject', 'Questions', 'Marks'], [
                    ['Physics', '45', '180'],
                    ['Chemistry', '45', '180'],
                    ['Biology (Botany and Zoology)', '90', '360'],
                    ['Total', '180', '720'],
                ]],
                ['ul', [
                    "Marking: +4 for a correct answer, −1 for a wrong one, 0 for a question left unanswered.",
                    "What it means for physics: about one minute a question if time is split evenly. Speed with standard results matters as much as depth.",
                    "NEET is written on paper, but practising on a screen still trains what decides the score: reading quickly, choosing which questions to leave, and keeping to time.",
                ]],
            ],
        ],
        [
            'id'    => 'bitsat',
            'name'  => 'BITSAT',
            'tag'   => 'BITS Pilani · computer-based · two sessions',
            'chips' => [['130', 'questions'], ['3 hours', 'duration'], ['+3 / −1', 'marking'], ['30', 'in physics']],
            'summary' => "The online admission test of BITS Pilani for its Pilani, Goa and Hyderabad campuses, with English and Logical Reasoning alongside the sciences.",
            'blocks' => [
                ['p', "BITSAT is a computer-based test of 130 questions in 3 hours, usually offered in two sessions, with no time limit for each part."],
                ['table', 'BITSAT at a glance', ['Part', 'Questions'], [
                    ['Physics', '30'],
                    ['Chemistry', '30'],
                    ['English Proficiency', '10'],
                    ['Logical Reasoning', '20'],
                    ['Mathematics (Biology for B.Pharm.)', '40'],
                    ['Total', '130 (390 marks)'],
                ]],
                ['ul', [
                    "Marking: +3 for a correct answer, −1 for a wrong one.",
                    "Extra questions: a candidate who answers all 130 before time runs out may take up to 12 more, but can no longer go back to change the earlier answers.",
                    "What it means for physics: about 80 seconds a question on average. With Mathematics carrying 40 questions, physics time has to be guarded.",
                ]],
            ],
        ],
    ];

    $examsIntro = [
        ['table', 'The four exams side by side', ['Exam', 'Conducted by', 'Mode', 'Physics questions', 'Marking'], [
            ['JEE Main (Paper 1)', 'NTA', 'Computer-based', '25 of 75', '+4, −1'],
            ['JEE Advanced', 'An IIT, for the Joint Admission Board', 'Computer-based, two papers', 'Varies by year', 'Varies; partial marking'],
            ['NEET (UG)', 'NTA', 'Pen and paper (OMR)', '45 of 180', '+4, −1'],
            ['BITSAT', 'BITS Pilani', 'Computer-based', '30 of 130', '+3, −1'],
        ]],
        ['p', "The exams differ less in the physics they ask than in how they ask it. JEE Advanced rewards depth and careful reading of multi-step problems; JEE Main rewards breadth and steady accuracy; NEET and BITSAT reward speed with standard results. The same chapter practice serves all four, and the mock papers are where each exam's own timing and marking are learnt."],
    ];
    $examsAfter = [
        ['note', "Exam patterns are set by the exam bodies and can change between years. The figures here are the ones used in the most recent exams; always confirm them in the official information bulletin before your exam."],
        ['links', [
            ['JEE Main (NTA)', 'https://jeemain.nta.nic.in/'],
            ['JEE Advanced', 'https://jeeadv.ac.in/'],
            ['NEET (UG) (NTA)', 'https://neet.nta.nic.in/'],
            ['BITSAT (BITS Pilani)', 'https://www.bitsadmission.com/'],
        ]],
    ];

    // ---- sections drawn in the ordinary way ------------------------------
    $sections = [];

    $sections['test-screen'] = [
        'nav'   => 'Test screen',
        'title' => 'Two test screens: Modern for phones, Exam Center for the real thing',
        'lead'  => "Every test opens in one of two screens. Modern is built for a phone. Exam Center copies the layout of the computer-based test screen used in the national entrance exams.",
        'blocks' => [
            ['cards', [
                ['Modern', "Works on any phone, tablet or computer. One question at a time with large buttons, the timer always in view, and a question palette that opens from the bottom of the screen. Your answer is saved the moment you pick it."],
                ['Exam Center', "For a computer with a screen at least 900 pixels wide. The question palette sits on the right with its five colours, sections have their own tabs, and the three buttons are the ones you will meet in the exam hall: Save & Next, Mark for Review & Next and Clear Response."],
            ]],
            ['split', [['mock']], [['palette']]],
            ['p', "A test may let you choose the screen, or may be set to one of them. On Exam Center a test can also be set so that a choice counts only once you press Save & Next or Mark for Review & Next, exactly as in the exam hall; moving to another question without pressing it leaves the old answer as it was. Sitting your mocks this way means the screen holds no surprises on the day."],
            ['p', "If you start a paper on Exam Center and then have to carry on from a phone, the paper can be moved to the Modern screen with every answer kept, unless the test is set to use Exam Center only. It never moves the other way."],
            ['h3', 'If the internet drops during a test'],
            ['p', "Your answers are sent to the server as you go. If the connection drops, the screen keeps them on your device and sends them as soon as it is back, in the order you gave them, so a later change is never overwritten by an earlier one."],
            ['p', "The clock is kept by the server, not by your phone. Closing the browser, a phone going to sleep, or a wrong clock on your device neither gives nor takes away time. If you have to leave, open the same paper again and carry on with the time that is left; refreshing the page never deals you a different set of questions. When time runs out the paper is handed in with every answer you saved, including one picked in the last second."],
            ['p', "Correct answers and solutions are never sent to your device while a test is running, and the score is worked out only on the server. Nobody can find the answer key in the page, so every student sits the same fair paper."],
        ],
    ];

    $after = [];
    if ($ctx['showResult']) {
        $items = [
            "Your score, with the number of questions you got right, got wrong and left.",
            "Your rank and percentile among everyone who has taken the same test, which change as more students take it.",
            "A chapter-by-chapter breakdown, weakest chapter first, so you know what to revise next.",
            "How long you spent on each question, which shows where the time went.",
            $ctx['showSolutions']
                ? "Every question with your answer, the correct answer, and the worked solution where the teacher has added one."
                : "Every question with your answer and the correct answer.",
            "A button to retry just the questions you got wrong.",
            "A way to report a question you think is wrong, which goes straight to the teachers.",
        ];
        if ($ctx['leaderboard'] && $accounts) {
            $items[] = "On mock papers, a leaderboard for students with an account, limited to your own batch where you have one.";
        }
        $after[] = ['p', "As soon as you submit, your result page shows:"];
        $after[] = ['checks', $items];
    } else {
        $after[] = ['p', "Your paper is marked on the server as soon as you submit. Results are released by the institute rather than shown straight away."];
    }
    if ($accounts) {
        $after[] = ['h3', 'With a student account'];
        $after[] = ['p', $signup
            ? "Students of the institute are given a roll number and a password; anyone else can make a free account with their email. Signed in, you also get:"
            : "Students of the institute are given a roll number and a password. Signed in, you also get:"];
        $tools = [
            "A dashboard with the paper you left running, the tests open to you now or coming up, and every paper you have sat.",
            "A mistake notebook that gathers the questions you got wrong, with bookmarks for the ones you want to keep and a tick for the ones you have understood.",
            "Practice from your own past mistakes, so a weak spot is worked on until it is not one.",
            "A progress page showing each chapter's accuracy and how your speed and accuracy go together.",
            "Doubts: ask the teachers about a question from one of your finished papers and read their reply.",
            "Notices from the institute, and tests set for your batch.",
        ];
        if ($ctx['ai']) {
            $tools[] = "AI study helpers that explain a question you got wrong, review a finished paper and suggest a week's plan. They never work during a test, only on questions from your own finished papers, and each student has a daily limit.";
        }
        $after[] = ['checks', $tools];
        if ($guests) {
            $after[] = ['p', "Papers you sat as a guest before your account existed join your account history when you sign in, as long as the phone number or email you typed matches the one on your account."];
        }
    }
    $sections['results'] = [
        'nav'   => 'Results',
        'title' => 'After the test: results that show where the marks went',
        'lead'  => $ctx['showResult']
            ? "Your result is more than a score. It shows which chapters cost you marks, how you used your time, and how you compare with everyone else who took the same paper."
            : "Every paper is marked on the server with the exam's own scheme, including negative and partial marking.",
        'blocks' => $after,
    ];

    $sections['chapters'] = [
        'nav'   => 'Chapters',
        'title' => 'Chapters you can practise',
        'lead'  => "Chapter practice covers {chapters} physics chapters for JEE Main, JEE Advanced, NEET and BITSAT, and the list grows as the teachers add more.",
        'blocks' => [
            ['chapters'],
            ['p', "Questions come in four kinds, as they do in the exams: single correct, one or more correct, numerical value, and passage-based questions that share one paragraph or figure. Many physics questions are built round a figure, a graph or a circuit, and where the options themselves are pictures they are shown as pictures on every screen."],
        ],
    ];

    // ---- study guide: one accordion item each -----------------------------
    $guide = [
        ['Start with chapters, then move to full papers', [
            ['p', "A full mock tests everything at once, so it says little about any one chapter. Early in the year, practise each chapter as you finish it in class: one practice set within a day or two of the lesson, and another a week later. The first shows whether you understood it; the second shows whether you kept it."],
            ['p', "Aim for accuracy before speed. If more than a third of a chapter set is wrong, go back to the notes and the solved examples before taking another set. Practising a chapter you do not yet understand mostly practises guessing."],
            ['p', "Once most chapters of a year's syllabus have been covered, bring in full mock papers. They train what chapter practice cannot: switching between topics, choosing which questions to leave, and keeping your head for three hours."],
        ]],
        ['How often to sit a full mock', [
            ['p', "There is no single right number, but a steady rhythm works better than a burst at the end. A pattern many students follow:"],
            ['ul', [
                "While the syllabus is still being taught: one full mock every two weeks, with chapter practice in between.",
                "Once the syllabus is complete: one full mock a week.",
                "In the last six to eight weeks: two or three a week, at the same time of day as your exam slot.",
            ]],
            ['p', "A mock that is not analysed is mostly wasted. If you cannot find the time to go through a paper properly, sit fewer mocks and analyse each one well."],
        ]],
        ['How to analyse a mock in thirty minutes', [
            ['p', "Go through every question you got wrong, and every one you got right by guessing, and put each into one of four groups:"],
            ['ol', [
                "Did not know the idea: the concept is missing. Go back to the chapter, then practise it again.",
                "Knew the idea but made a slip: a sign, a unit, a calculation, or misreading the question. Write the slip down; the same few slips tend to repeat.",
                "Ran out of time: you could have solved it with more time. Look at where the time went; the time-per-question figures on the result page show it.",
                "Should have left it: a long or uncertain question that cost you a negative mark. Practise recognising these early.",
            ]],
            ['p', "Count the groups. If most of your lost marks are slips, slow down and check units and signs. If most are missing ideas, more chapter practice will help more than more mocks. If most are time, practise sets against a strict clock."],
            ['p', "Tagging how sure you were as you answer (sure, 50-50 or a guess), on tests where that option is switched on, makes this much quicker: a correct guess is a question you still need to learn, and a wrong \"sure\" is a misunderstanding worth finding."],
        ]],
        ['Negative marking: when to attempt and when to leave', [
            ['p', "With +4 for a right answer and −1 for a wrong one, a blind guess between four options gains on average a quarter of a mark: a one-in-four chance of +4 against a three-in-four chance of −1. If you can rule out even one option, the odds improve further."],
            ['p', "That arithmetic is not a reason to guess everything. A guess costs time that a question you can solve deserves, and a run of wrong guesses hurts confidence in the rest of the paper. A sensible rule: attempt a question when you can rule out at least two options, or when you have a definite method; leave it when you would be guessing blind with time still needed elsewhere."],
            ['p', "The sums differ by exam. In BITSAT, at +3 and −1, a blind guess between four options is worth nothing on average, so only an informed guess helps. In the one-or-more-correct questions of JEE Advanced, choosing a single option you are sure of usually earns a safe +1, while adding an option you are unsure of risks the whole question."],
        ]],
        ['Time per question, exam by exam', [
            ['table', 'Average time per question if the paper is split evenly', ['Exam', 'Questions', 'Time', 'Per question'], [
                ['JEE Main Paper 1', '75', '180 minutes', '2 min 24 s'],
                ['NEET (UG)', '180', '180 minutes', '1 min'],
                ['BITSAT', '130', '180 minutes', 'about 1 min 23 s'],
                ['JEE Advanced (each paper)', 'varies by year', '180 minutes', 'varies'],
            ]],
            ['p', "Averages hide the real pattern: some questions take thirty seconds and some take five minutes. Use two rounds. In the first, answer everything you can do quickly and mark the rest for review. In the second, return to the marked ones in order of how close you came. The palette's marked-for-review colour exists for exactly this."],
        ]],
        ['Physics skills that pay off in every chapter', [
            ['ul', [
                "Check units and dimensions. A quick dimensional check rules out wrong options in seconds, in almost every chapter.",
                "Read graphs before formulas. Many questions on motion, waves, thermodynamics and circuits are really questions about a slope or an area.",
                "Draw the free-body diagram. Most mistakes in mechanics are a missing or misdirected force, not wrong algebra.",
                "Use limiting cases. Ask what the answer should be when a mass goes to zero, an angle to 90 degrees, or a resistance to infinity, and discard options that fail.",
                "Approximate where the options allow. If the options are far apart, a rough estimate is enough and saves minutes.",
                "Keep sign conventions fixed. In optics and electrostatics, choose one convention and never switch mid-question.",
            ]],
        ]],
        ['Common ways to lose marks in a physics test', [
            ['ul', [
                "Mixing units, for example centimetres with metres, or grams with kilograms.",
                "Reading \"which is not correct\" as \"which is correct\".",
                "Answering a numerical question in the wrong form; read the instructions on whether a whole number or decimals are expected.",
                "Spending ten minutes on one question while easy marks wait later in the paper.",
                "Changing a right answer at the end without a clear reason.",
                "Leaving the paper's last section until there is no time to read it.",
            ]],
        ]],
        ['The last thirty days', [
            ['p', "The final month is for sharpening, not for new chapters. Sit full mocks at the time of day of your exam slot, go through your mistake notebook rather than whole chapters, and revise from your own short notes and formula sheet. Keep sleep regular in the last week; the final days are better spent on calm revision of what you know than on anything new."],
            ['p', "On the day before the exam, do not sit a full mock. Look through your formula sheet and the slips you listed after earlier mocks, check your admit card and the route to the centre, and stop early."],
        ]],
        ['Preparing for JEE and NEET in the same year', [
            ['p', "The physics syllabus of JEE Main and NEET overlaps almost completely, so one round of chapter practice serves both. What differs is the paper. NEET gives about a minute a question and favours direct use of standard results; JEE Main gives more than two minutes and expects longer working, including numerical answers with no options to check against."],
            ['p', "If you are preparing for both, practise each chapter at JEE depth, then take some timed sets at NEET speed so the faster pace is familiar. In the final months, sit full mocks in the pattern of whichever exam comes first, and switch to the other's pattern as soon as it is over. Practising the switch matters: the habit of checking options carefully, which helps in NEET, can cost time in a JEE numerical."],
        ]],
        ['If you are preparing for a second year', [
            ['p', "A repeat year starts with an advantage: you already know the syllabus and the exam. The risk is spending the year re-reading what you know. Begin with one full mock in the pattern of your exam, without preparation, and analyse it in the four groups described above. That paper tells you which chapters to rebuild and which only need practice."],
            ['p', "Keep a steady weekly rhythm of chapter sets and full mocks from the first month rather than saving mocks for the end, and keep your mistake notebook from the very first test. By the final months it becomes your revision list, built from your own errors rather than from a book."],
        ]],
    ];

    // ---- parents ---------------------------------------------------------
    $parents = [
        'lead' => "The portal gives your child regular, exam-style practice and gives the teachers a clear picture of where they need help.",
        'text' => "Regular tests matter most in the months before an entrance exam, and they matter most when they feel like the exam. Every paper here is timed by the server and marked with the exam's own scheme, so the score your child sees is the score the same answers would earn in the exam.",
        'points' => [
            "Tests are marked on the server from the answer key held there, never in the browser, and the answer key is never sent to a student's device during a test.",
            "The clock and the attempt are recorded on the server, so a test sat at home is timed exactly like one sat at the institute.",
            "Each paper served to a student is recorded when it starts, so the exact paper can be looked at again months later.",
            "Teachers who write questions work in a separate part of the site and cannot see students' phone numbers or marks.",
        ],
        'close' => $accounts
            ? "With a student account, every paper your child sits stays in their history with its score, so you can look at progress together over weeks rather than judge one test."
            : "Ask your child to show you the result page after each test: the chapter breakdown shows quickly where the work is needed.",
    ];

    // ---- FAQ -------------------------------------------------------------
    $faq = [];
    $faq[] = ['What is the {brand} test portal?',
        "It is the online test website of {brand}, a physics coaching institute in Delhi. Students practise physics chapter by chapter and sit full mock papers in the pattern of JEE Main, JEE Advanced, NEET and BITSAT, on a timer, with marking done by the server."];
    $faq[] = ['Which exams can I prepare for here?',
        "JEE Main, JEE Advanced, NEET (UG) and BITSAT. Each test uses that exam's question types and marking scheme, including negative marking and the JEE Advanced partial marking. The questions on this site are physics questions."];
    $faq[] = ['Do I need an account to take a test?', match ($mode) {
        Student::LOGIN_OFF      => $codeGuest
            ? "No. Type your name and email to start; we email you a code to confirm the address. A phone number is optional."
            : "No. Type your name to start; a phone number and email are optional.",
        Student::LOGIN_REQUIRED => $signup
            ? "Yes, a free one. Make an account with your email, or sign in with the roll number and password given to you by the institute."
            : "Yes. Sign in with the roll number and password given to you by the institute.",
        default                 => ($codeGuest
            ? "No. You can start as a guest with your name and an email address, confirmed by a code we send to it."
            : "No. You can type your name and start as a guest.") . " Students of the institute can sign in with their roll number and password to keep a history of every test, a mistake notebook and their progress.",
    }];
    $faq[] = ['Can I take the tests on my phone?',
        "Yes. The Modern test screen is built for phones and works on any recent phone browser, with nothing to install. The Exam Center screen, which copies the computer-based exam layout, needs a computer with a screen at least 900 pixels wide."];
    $faq[] = ['What happens if my internet stops during a test?',
        "Your answers are kept on your device and sent to the server as soon as the connection returns. Nothing you answered is lost, and a later change is never replaced by an earlier one."];
    $faq[] = ['Does the timer stop if I close the browser or my phone goes to sleep?',
        "No. The deadline is kept on the server from the moment you start. You can open the paper again and continue with the time that is left, but the clock does not pause."];
    $faq[] = ['How is my test marked?',
        "On the server, from the answer key held there, using the marking set for that test's section: for example +4 and −1 in JEE Main and NEET, +3 and −1 in BITSAT, and partial marking for one-or-more-correct questions in JEE Advanced. Your browser never calculates or sends a score."];
    $faq[] = ['How does partial marking work for JEE Advanced questions?',
        "In a one-or-more-correct question you earn +4 for choosing exactly the correct options, and +3, +2 or +1 for choosing only some of them, all correct. Choosing any wrong option gives a negative mark. The exact numbers are set by the teachers to match the current exam."];
    $faq[] = ['Will I see the correct answers and solutions after the test?', $ctx['showResult']
        ? ($ctx['showSolutions']
            ? "Yes. After you submit, the result page shows every question with your answer, the correct answer and the worked solution where one has been added."
            : "Yes. After you submit, the result page shows every question with your answer and the correct answer.")
        : "Results are released by the institute. Correct answers are never shown while a test is running."];
    if ($ctx['showResult']) {
        $faq[] = ['Can I see my rank?',
            "Yes. Your result page shows your rank and percentile among everyone who has taken the same test. They change as more students take it."];
    }
    $faq[] = ['What is the difference between chapter practice and a mock paper?',
        "Chapter practice takes questions from one chapter, to check one topic soon after it is taught. A mock paper is a full test with sections, a fixed time and the exam's marking, to practise the real exam."];
    $faq[] = ['Can I take the same test again?',
        "Usually, yes. Some tests allow only a set number of attempts, or open only between set times, as a class test would; the test list says so before you start."
        . ($ctx['showResult'] ? " After any test you can also retry just the questions you got wrong." : "")];
    $faq[] = ['What is a numerical value question?',
        "A question with no options: you work out the answer and type the number. JEE Main has five in each subject, and JEE Advanced and this portal use them too. Read the instructions on whether a whole number or decimals are expected; in the exam, an answer in the wrong form can be marked wrong."];
    $faq[] = ['What does "marked for review" mean in the question palette?',
        "It is a flag you put on a question to come back to it. A question marked for review with no answer counts as unanswered. Use it in a first quick round through the paper, then return to the flagged questions in a second round."];
    $faq[] = ['What is a passage-based question?',
        "Several questions that share one paragraph, figure or set of data. Read the passage once with care and answer all of its questions while it is fresh, rather than coming back to it later and reading it again."];
    $faq[] = ['What is the Exam Center screen?',
        "A test screen laid out like the computer-based screen of the national entrance exams: a question palette with five colours, section tabs, and the buttons Save & Next, Mark for Review & Next and Clear Response. Practising on it means the real exam's screen is familiar."];
    $faq[] = ['How many questions are there?',
        "{questions} physics questions in {chapters} chapters at present, and the number grows as the teachers add more. The Chapters page lists every chapter you can practise."];
    $faq[] = ['Is it worth guessing when there is negative marking?',
        "Only with some knowledge. At +4 and −1 a blind guess among four options gains a quarter of a mark on average, and more if you can rule options out, but it costs time. At +3 and −1 (BITSAT) a blind guess gains nothing on average. Attempt when you can rule out at least two options."];
    $faq[] = ['How many mock tests should I take before JEE Main?',
        "There is no fixed number. A steady rhythm works best: one full mock every two weeks while the syllabus is being taught, one a week once it is complete, and two or three a week in the final six to eight weeks, each followed by a proper analysis."];
    $faq[] = ['Is NEET an online or an offline exam?',
        "NEET (UG) is a pen-and-paper exam answered on an OMR sheet. Practising on screen still trains speed, choosing which questions to leave, and keeping to time. JEE Main, JEE Advanced and BITSAT are computer-based."];
    $faq[] = ['How long is the JEE Main paper and how many questions does it have?',
        "3 hours and 75 questions: 25 each in Physics, Chemistry and Mathematics, of which 20 are multiple choice and 5 need a numerical answer. All are compulsory, for 300 marks."];
    $faq[] = ['I think a question is wrong. What should I do?',
        "Use the report option next to the question on your result page and say what looks wrong. It goes straight to the teachers, who check the question and correct it."];
    $faq[] = ['What details do you ask for?',
        $guests
            ? ($codeGuest
                ? "To start as a guest, your name and an email address, which you confirm with a six-digit code we send to it. A phone number is optional. They let the institute link your papers to your account later. Teachers who write questions cannot see students' phone numbers or marks."
                : "To start as a guest, only your name. A phone number and email are optional; they let the institute link your papers to your account later. Teachers who write questions cannot see students' phone numbers or marks.")
            : ($signup
                ? "For a free account, your name, your email, which you confirm with a six-digit code we send to it, and a password. A mobile number is optional. Students of the institute use the roll number and password it gives them. Teachers who write questions cannot see students' phone numbers or marks."
                : "Your roll number and password, issued by the institute. Teachers who write questions cannot see students' phone numbers or marks.")];
    $how = array_filter([
        $ctx['phone'] !== '' ? 'call ' . $ctx['phone'] : '',
        $ctx['whatsapp'] !== '' ? 'send a WhatsApp message' : '',
        $ctx['email'] !== '' ? 'write to ' . $ctx['email'] : '',
    ]);
    if ($how) {
        $faq[] = ['How do I contact {brand}?', 'You can ' . implode(', or ', $how) . '. The contact buttons are at the bottom of this page.'];
    }

    // ---- FAQ topics, for the FAQ page's groups ------------------------------
    $faqTopic = [
        'What is the {brand} test portal?' => 'start',
        'Which exams can I prepare for here?' => 'exams',
        'Do I need an account to take a test?' => 'start',
        'Can I take the tests on my phone?' => 'test',
        'What happens if my internet stops during a test?' => 'test',
        'Does the timer stop if I close the browser or my phone goes to sleep?' => 'test',
        'How is my test marked?' => 'marks',
        'How does partial marking work for JEE Advanced questions?' => 'marks',
        'Will I see the correct answers and solutions after the test?' => 'marks',
        'Can I see my rank?' => 'marks',
        'What is the difference between chapter practice and a mock paper?' => 'start',
        'Can I take the same test again?' => 'test',
        'What is a numerical value question?' => 'exams',
        'What does "marked for review" mean in the question palette?' => 'test',
        'What is a passage-based question?' => 'exams',
        'What is the Exam Center screen?' => 'test',
        'How many questions are there?' => 'start',
        'Is it worth guessing when there is negative marking?' => 'exams',
        'How many mock tests should I take before JEE Main?' => 'exams',
        'Is NEET an online or an offline exam?' => 'exams',
        'How long is the JEE Main paper and how many questions does it have?' => 'exams',
        'I think a question is wrong. What should I do?' => 'marks',
        'What details do you ask for?' => 'privacy',
        'How do I contact {brand}?' => 'start',
    ];
    if ($accounts) {
        $faq[] = ['What is the daily revision set?',
            "Ten questions a day for a signed-in student: up to five of your own earlier mistakes, oldest first, then questions from your weakest chapters. Each answer is checked the moment you give it, with the solution, and the set stays open until midnight."];
        $faq[] = ['What is the mistake notebook?',
            "A page that gathers every question you got wrong in your finished papers. You can bookmark the ones to keep, tick the ones you have understood, note what went wrong (careless, the idea, a calculation slip or time), and practise them again."];
        $faq[] = ['What is a group test?',
            "A paper you sit with friends at the same time. One student makes it, shares the link, and everyone with an account starts together on the same questions. No one sees a question before the start time, and the standings appear when it ends."];
        $faq[] = ['Can I download or delete my details?',
            "Yes. Signed in, open your profile: you can download everything held about you, correct your name and mobile, or erase your account. Erasing keeps your marks without your name, so other students' ranks do not change."];
        $faqTopic += [
            'What is the daily revision set?' => 'study',
            'What is the mistake notebook?' => 'study',
            'What is a group test?' => 'study',
            'Can I download or delete my details?' => 'privacy',
        ];
    }
    if ($ctx['ai']) {
        $faq[] = ['Can the AI teacher help during a test?',
            "No. The AI helpers work only after a paper is finished, and only on questions from your own finished papers. During a test nothing on the screen can reach them."];
        $faqTopic['Can the AI teacher help during a test?'] = 'study';
    }
    if ($accounts && !empty($ctx['plans'])) {
        $faq[] = ['Is it free?',
            "You can start free. A free account has its own daily limits and tools, and paid plans add more; the Pricing page lists exactly what each includes, from the institute's current settings. Students of the institute need no plan."];
        $faq[] = ['Does a paid plan renew by itself?',
            "No. You pay once for the days shown. When the days are over the account goes back to the free limits; nothing is charged again unless you buy another plan."];
        if (!empty($ctx['payOnline'])) {
            $faq[] = ['How do I pay, and is it safe?',
                "On the payment partner's own secure page. Card and bank details never come to this site. A receipt is emailed once the payment is confirmed."];
        }
        $faq[] = ['Can I use an offer code?',
            "Yes. Type it on the plan page before you pay and the price changes there. A redeem code given by the institute starts a plan without paying."];
        $faqTopic += [
            'Is it free?' => 'plans',
            'Does a paid plan renew by itself?' => 'plans',
            'How do I pay, and is it safe?' => 'plans',
            'Can I use an offer code?' => 'plans',
        ];
    }
    foreach ($faq as $i => $f) {
        $faq[$i][2] = $faqTopic[$f[0]] ?? 'start';
    }

    // ---- what comes with the tests (homepage tiles) -------------------------
    $offer = [];
    if ($ctx['showResult']) {
        $offer[] = ['chart', 'A result that teaches', "Score, rank, chapter-by-chapter breakdown weakest first, and the time each question took.", true];
    }
    if ($ctx['showSolutions']) {
        $offer[] = ['book', 'Worked solutions', "Every question with the correct answer and the teacher's working, once the paper is closed.", false];
    }
    if ($ctx['showResult']) {
        $offer[] = ['repeat', 'Retry only the wrong ones', "One button makes a short paper from the questions you got wrong.", false];
    }
    if ($accounts) {
        $offer[] = ['target', 'Daily revision set', "Ten questions a day from your own mistakes and weakest chapters, checked as you go.", false];
        $offer[] = ['layers', 'Mistake notebook', "Every wrong answer in one place, with what went wrong and practice until it sticks.", false];
        $offer[] = ['chat', 'Doubts answered by teachers', "Ask about any question from your finished papers and read the teacher's reply.", false];
    }
    if ($ctx['ai']) {
        $offer[] = ['spark', 'An AI teacher, after the test', "Explains a wrong answer step by step, reviews a finished paper and plans your week. Never during a test.", true];
    }
    if ($accounts) {
        $offer[] = ['users', 'Group tests with friends', "One link, one start time, the same paper for everyone, and standings at the end.", false];
    }
    $offer[] = ['screen', 'Two test screens', "Modern for a phone, Exam Center laid out like the computer-based exam.", false];
    $offer[] = ['wifi', 'Safe on patchy data', "Answers wait on your phone when the signal drops and are sent the moment it is back.", false];
    $offer[] = ['pen', 'Free study guide', "How to plan chapter practice and mocks, analyse a paper in thirty minutes and handle negative marking.", false];

    // ---- why it is worth your time (reasons, each one a fact) ---------------
    $reasons = [
        ['A fair paper, every time', "The answer key never reaches your device during a test, and the score is worked out only on the server. Nobody can find the answers in the page, so a rank here means something."],
        ['The real exam screen', "Exam Center copies the computer-based test: the five-colour palette, section tabs, Save & Next, Mark for Review & Next and Clear Response. On the day, nothing on the screen is new."],
        ["Marked exactly like the exam", "Each section carries its own marking, including negative marks and the JEE Advanced partial-marking ladder. When an exam changes its scheme the teachers change a number and every new paper follows it."],
        ['Your answers are never lost', "Every change is numbered and kept on your phone until the server confirms it. A dropped signal, a refresh or a closed browser loses nothing, and the clock is kept by the server."],
        ['Made by a physics institute', "{brand} teaches JEE and NEET physics in Delhi. The questions are loaded by its teaching team, and a question that looks wrong can be reported from the result page straight to them."],
        ['Built to learn from mistakes', $accounts
            ? "The notebook, the daily revision set, retrying wrong answers and the progress map all start from your own mistakes, so practice goes where the marks are."
            : "Retry the questions you got wrong as a short paper, and read the worked solutions, so practice goes where the marks are."],
        ['Works on any phone', "Nothing to install. The Modern screen runs in the browser you already have, on slow or patchy mobile data, by day or by night."],
        ['Your details stay yours', $accounts
            ? "Teachers who write questions cannot see students' phone numbers or marks. Signed in, you can download or erase your details at any time."
            : "Teachers who write questions cannot see students' phone numbers or marks, and only what a test needs is asked for."],
        ['Fair, simple pricing', $accounts && !empty($ctx['plans'])
            ? "Start free. A paid plan is paid once for the days shown and never renews by itself, and payment happens on the payment partner's own secure page."
            : "Tests are part of the institute's course; there is nothing to buy and nothing to install."],
    ];

    // ---- what to check in any test portal ------------------------------------
    $checklist = [
        ['Is the answer key kept off your device during the test?', "If the key is in the page, anyone can read it with View Source, and every rank is meaningless.", "Yes. Answers reach your screen only after the paper is closed."],
        ['Who keeps the clock?', "A phone's clock can be wrong or go to sleep, giving some students more time than others.", "The server. The deadline is stored the moment you start."],
        ['What happens if the internet drops?', "On mobile data it will, usually in the middle of a test.", "Answers wait on your phone and are sent, in order, when it is back."],
        ["Is the marking the exam's own?", "Practice with the wrong marking teaches the wrong habits about guessing.", "Yes, set for each section, including partial marking."],
        ['Does the screen look like the real exam?', "The first time you meet the palette should not be in the exam hall.", "Yes. Exam Center follows the computer-based test layout."],
        ['Can you learn from your mistakes afterwards?', "A score alone does not say what to do next.", $accounts ? "Yes: solutions, retry, a mistake notebook and a daily set." : "Yes: solutions and retrying the wrong ones."],
        ['Do you have to install anything?', "An app takes space and updates; a phone browser is already there.", "No. Any recent phone browser works."],
    ];
    if ($accounts) {
        $checklist[] = ['Can you see and delete your own data?', "India's Digital Personal Data Protection Act gives you that right.", "Yes, from your profile: download, correct or erase."];
    }
    if ($accounts && !empty($ctx['plans'])) {
        $checklist[] = ['Does a paid plan renew without asking?', "Automatic renewals are easy to forget.", "No. You pay once for the days shown."];
    }

    // ---- a day with the portal -------------------------------------------------
    $day = [];
    $day[] = $accounts
        ? ['sun', 'Morning', 'Ten questions with breakfast', "The daily revision set: your own earlier mistakes first, then your weakest chapters, checked as you answer."]
        : ['sun', 'Morning', 'Revise yesterday', "Retry the questions you got wrong yesterday while the solutions are fresh."];
    $day[] = ['book', 'After class', "Practise today's chapter", "One chapter set within a day of the lesson shows whether the idea landed. Another a week later shows whether it stayed."];
    $day[] = ['screen', 'Weekend', 'A full mock on the clock', "Sections, the exam's own time and marking, on the Exam Center screen if you sit at a computer."];
    $day[] = $accounts
        ? ['repeat', 'Night', 'Fix what went wrong', "Tag each mistake, ask a teacher about the one you still do not get" . ($ctx['ai'] ? ", or have the AI teacher explain it" : "") . "."]
        : ['repeat', 'Night', 'Read the solutions', "Go through each wrong answer and note the slip, so the same one does not cost marks again."];

    // ---- interactive pieces ---------------------------------------------------
    // A sample written for this page, not taken from any test.
    $try = [
        'title'    => 'Try a question',
        'lead'     => 'One physics question in the JEE Main style. Pick an answer and check it.',
        'question' => 'A ball is thrown straight up at 20 m/s. Taking g = 10 m/s², what is the greatest height it reaches?',
        'options'  => ['10 m', '20 m', '30 m', '40 m'],
        'answer'   => 1,
        'solution' => "At the top the ball stops for an instant, so v = 0. From v² = u² − 2gh: 0 = 20² − 2 × 10 × h, so h = 400 ÷ 20 = 20 m. A quick check: the height should grow with the square of the speed, and only h = u²/2g does.",
    ];
    $calc = [
        'title' => 'Marks calculator',
        'lead'  => "Type how many you got right and wrong; the rest count as left. Uses each exam's own marking.",
        // id, label, questions, + for right, − for wrong
        'exams' => [
            ['jee-main', 'JEE Main Paper 1 (75 questions)', 75, 4, 1],
            ['jee-main-phy', 'JEE Main, physics only (25)', 25, 4, 1],
            ['neet', 'NEET (UG) (180 questions)', 180, 4, 1],
            ['neet-phy', 'NEET, physics only (45)', 45, 4, 1],
            ['bitsat', 'BITSAT (130 questions)', 130, 3, 1],
            ['bitsat-phy', 'BITSAT, physics only (30)', 30, 3, 1],
        ],
        'note' => "JEE Advanced is left out: its marking changes from year to year and is printed in each paper's own instructions.",
    ];

    // ---- features, grouped, for the Features page ----------------------------
    $featureGroups = [];
    $g = [
        ['phone', 'Modern screen for phones', "One question at a time, large buttons, the timer always in view and a palette that opens from the bottom. Your answer is saved the moment you pick it."],
        ['screen', 'Exam Center screen', "For a computer at least 900 pixels wide: the palette on the right with its five colours, section tabs, and Save & Next, Mark for Review & Next and Clear Response."],
        ['wifi', 'Answers never lost', "Each change is numbered and kept on your device until the server confirms it, then sent in order when the signal returns."],
        ['clock', 'A clock you cannot fool', "The deadline is stored on the server when you start. Sleep, refresh or a wrong phone clock change nothing, and the paper is handed in at zero."],
        ['layers', 'Four question types', "Single correct, one or more correct with partial marking, numerical value, and passage-based questions, with figures and picture options shown on every screen."],
        ['target', 'Mark for review', "Flag a question and come back in a second round; the palette's five colours show at a glance what is answered, left or marked."],
    ];
    $featureGroups['screen'] = ['On the test screen', "Practise on the screen you will meet on the day, on a phone or a computer.", $g];
    if ($ctx['showResult']) {
        $g = [
            ['chart', 'Score and breakdown', "Right, wrong and left, and each chapter's score with the weakest first, so the next thing to revise is obvious."],
            ['clock', 'Time per question', "How long each question took, which shows where the minutes went and which questions to leave next time."],
        ];
        if ($ctx['leaderboard']) {
            $g[] = ['trophy', 'Rank and percentile', "Your place among everyone who sat the same paper. It moves as more students take it."];
        }
        $g[] = ['book', $ctx['showSolutions'] ? 'Worked solutions' : 'Correct answers', $ctx['showSolutions']
            ? "Every question with your answer, the correct one, and the teacher's working where it has been added."
            : "Every question with your answer and the correct one."];
        $g[] = ['repeat', 'Retry the wrong ones', "One button makes a short paper from just the questions you got wrong."];
        $g[] = ['help', 'Report a question', "Think a question is wrong? Say so from the result page and it goes straight to the teachers."];
        $g[] = ['mail', 'Result in your inbox', "Give an email and the result reaches it when the paper closes, so you can open it again later."];
        $featureGroups['results'] = ['After you hand in', "A result that says what to do next, not just a number.", $g];
    }
    if ($accounts) {
        $featureGroups['daily'] = ['Every day', "Short, regular practice built from your own mistakes.", [
            ['target', 'Daily revision set', "Ten questions a day: up to five of your earlier mistakes, then your weakest chapters. Each answer is checked as you give it."],
            ['layers', 'Mistake notebook', "Every wrong answer from your papers in one place. Bookmark, tick what you have understood, and practise the rest."],
            ['tag', 'What went wrong', "Tag each mistake as careless, the idea, a calculation slip or time; the notebook counts them and suggests what to change."],
            ['chart', 'Progress map', "Each chapter's accuracy, and how your speed and accuracy move together over weeks."],
            ['book', 'Several chapters in one test', "Tick up to a handful of chapters and get one paper with a fair share from each, where your plan includes it."],
        ]];
        $g = [
            ['chat', 'Ask a teacher', "Ask about any question from your finished papers and read the reply in the app. Earlier replies on the same question are shown first."],
        ];
        if ($ctx['ai']) {
            $g[] = ['spark', 'AI teacher', "After the test only: a wrong answer explained step by step, a finished paper reviewed, and a plan for the week. Each student has a daily limit."];
        }
        $featureGroups['help'] = ['When you are stuck', "Help that comes after the paper, never during it.", $g];
        $g = [
            ['users', 'Group tests', "Make a paper, share its link, and everyone starts at the same minute on the same questions. Standings when it ends."],
            ['bell', 'Reminders', "An email 30 and 15 minutes before a group test starts, and when a new mock paper opens."],
        ];
        $g[] = ['calendar', 'Tests for your batch', "Students of the institute see the tests and notices set for their own batch."];
        $featureGroups['together'] = ['With friends and your batch', "Sit the same paper together, the way a class test feels.", $g];
    }
    $featureGroups['safe'] = ['Safe and fair', "The rules every paper follows, for every student.", [
        ['shield', 'Answer key stays on the server', "Correct answers and solutions are never sent to your device while a test is running."],
        ['lock', 'Marked by the server', "Your browser sends only your answers. The score is worked out from the database with the section's own marking."],
        ['eye', 'The exact paper is kept', "Each paper is recorded when it starts, so a refresh never deals a new one and the paper can be looked at again months later."],
        ['users', 'Your details are protected', "Teachers who write questions work in a separate part of the site and never see phone numbers or marks."],
        ['moon', 'Day and night', "Every page outside the test follows your device or your choice. The test screens stay light, like the real exam."],
    ]];

    $pages = [
        'features' => [
            'title'       => 'Features: Online Physics Test Portal for JEE & NEET | {brand}',
            'description' => 'Every feature of the {brand} test portal: exam-style test screens, answers saved offline, server marking, results with chapter analysis, mistake notebook, daily revision set, doubts and group tests.',
            'kicker'      => 'Features',
            'h1'          => 'Everything that comes with a {brand} test',
            'lead'        => "A test here is more than questions on a timer. It is the exam's own screen and marking, a result that says what to revise, and tools that turn every mistake into practice.",
        ],
        'why-us' => [
            'title'       => 'Why {brand}: A Fair, Exam-Style Physics Test Portal',
            'description' => 'Why students choose {brand} for JEE and NEET physics practice: answer key kept off your device, the real exam screen, marking exactly like the exam, answers never lost, and tools to learn from mistakes.',
            'kicker'      => 'Why {brand}',
            'h1'          => 'Why practise physics on {brand}',
            'lead'        => "Because a practice test is only useful if it is fair, feels like the exam and shows what to do next. Here is what that means on this site, and what to check in any test portal.",
        ],
        'exams' => [
            'title'       => 'JEE Main, JEE Advanced, NEET & BITSAT Exam Pattern for Physics | {brand}',
            'description' => 'Exam pattern, marking scheme and time per question for JEE Main, JEE Advanced, NEET (UG) and BITSAT, with what each means for physics and a marks calculator.',
            'kicker'      => 'The four exams',
            'h1'          => 'Exam patterns for JEE Main, JEE Advanced, NEET and BITSAT',
            'lead'        => "JEE Main has 75 questions in 3 hours at +4/−1, NEET has 180 in 3 hours at +4/−1, BITSAT has 130 in 3 hours at +3/−1, and JEE Advanced changes its pattern each year. Here is each paper in detail and what it means for physics.",
        ],
        'how-it-works' => [
            'title'       => 'How the {brand} Online Physics Test Works',
            'description' => 'How to take an online physics test on {brand}: choose a chapter or mock, answer on the exam-style screen, and read a result with chapter-wise analysis. What happens if the internet drops, and how marking works.',
            'kicker'      => 'How it works',
            'h1'          => 'How an online test works on {brand}',
            'lead'        => "Choose a chapter or a full mock paper, answer on a timer kept by the server, and submit. Your paper is marked with the exam's own scheme the moment you hand it in.",
        ],
        'group-tests' => [
            'title'       => 'Group Tests: Sit the Same Physics Paper With Friends | {brand}',
            'description' => 'Make a physics test, share one link, and sit the same paper with friends at the same minute. Standings when it ends. How group tests work on {brand}.',
            'kicker'      => 'Group tests',
            'h1'          => 'Group tests: the same paper as your friends, at the same minute',
            'lead'        => "One student makes a test and shares its link. Everyone with an account starts together on the same questions, nobody sees a question before the start, and the standings appear when it ends.",
        ],
        'chapters' => [
            'title'       => 'Physics Chapters for JEE & NEET Practice ({chapters} Chapters) | {brand}',
            'description' => 'All {chapters} physics chapters you can practise for JEE Main, JEE Advanced, NEET and BITSAT on {brand}, from mechanics to modern physics.',
            'kicker'      => 'Chapter practice',
            'h1'          => 'Physics chapters you can practise',
            'lead'        => "{chapters} physics chapters for JEE Main, JEE Advanced, NEET and BITSAT, from Units and Dimensions onwards. Find yours below and start practising; the list grows as the teachers add more.",
        ],
        'pricing' => [
            'title'       => 'Pricing: Free and Paid Plans | {brand}',
            'description' => 'Start free on {brand}. Compare the free account and paid plans for JEE and NEET physics tests: tests a day, mock papers, AI teacher and more. Paid once, never renews by itself.',
            'kicker'      => 'Pricing',
            'h1'          => 'Start free. Upgrade when you need more.',
            'lead'        => "A free account gets you started. A paid plan is paid once for the days shown and never renews by itself. Students of the institute need no plan at all.",
        ],
        'guide' => [
            'title'       => 'How to Prepare for Physics With Practice Tests: JEE & NEET Guide | {brand}',
            'description' => 'A practical guide to JEE and NEET physics preparation: chapter practice, how often to sit mocks, how to analyse a mock in thirty minutes, negative marking, time per question and the last thirty days.',
            'kicker'      => 'Study guide',
            'h1'          => 'How to prepare for physics with practice tests',
            'lead'        => "Practise a chapter as soon as it is taught, sit full mock papers regularly, and spend as long analysing each mock as you spent sitting it. Ten steps, each with what to do and why.",
        ],
        'faq' => [
            'title'       => 'Frequently Asked Questions | {brand}',
            'description' => 'Answers to what students and parents ask about the {brand} physics test portal: accounts, the test screen, marking, results, the exams, plans and your details.',
            'kicker'      => 'Questions',
            'h1'          => 'Frequently asked questions',
            'lead'        => "Short, direct answers to what students and parents ask most, grouped by topic.",
        ],
        'about' => [
            'title'       => 'About {brand}: Physics Coaching for JEE & NEET in Delhi',
            'description' => 'About {brand}, a physics coaching institute in Delhi for JEE and NEET, and the online test portal its students use for chapter practice and mock papers.',
            'kicker'      => 'About us',
            'h1'          => 'About {brand}',
            'lead'        => "{brand} is a physics coaching institute in Delhi preparing students for JEE and NEET. This portal is where its students, and anyone preparing, practise physics on an exam-style screen.",
        ],
        'contact' => [
            'title'       => 'Contact {brand}',
            'description' => 'Contact {brand} about the physics test portal, plans and payment, or classes: call, WhatsApp, email or send a message.',
            'kicker'      => 'Contact us',
            'h1'          => 'Contact {brand}',
            'lead'        => "Questions about the test portal, a plan or a payment, or the institute's classes? Call, send a WhatsApp message or write to us, and we will reply.",
        ],
        // Offered only while an admin has opened the form (lib/Admission.php).
        'admission' => [
            'title'       => 'Admission Form | {brand}',
            'description' => 'Apply for admission to {brand}: choose a batch, give the student\'s and a parent\'s details, add a photo and confirm your email with a code. The office replies by email.',
            'kicker'      => 'Admission',
            'h1'          => 'Apply for admission',
            'lead'        => "Choose the batch you want to join and fill in the form. We send a code to your email to confirm it, and the office gets in touch once it has looked at your form.",
        ],
        'blog' => [
            'title'       => 'Physics Preparation Blog for JEE & NEET | {brand}',
            'description' => 'Articles on JEE and NEET physics preparation from {brand}: chapter strategies, exam patterns, mock test analysis and study planning.',
            'kicker'      => 'Blog',
            'h1'          => 'The {brand} blog',
            'lead'        => "Articles on preparing for JEE and NEET physics: how to study a chapter, sit and analyse mocks, and plan the year.",
        ],
    ];

    return [
        // Move this when the exam facts are checked again.
        'updated' => '2026-11-14',

        'pages'         => $pages,
        // Words the page code itself needs (PublicSite::word()).
        'words'         => [
            'questions'   => 'physics questions',
            'patterns'    => 'exam patterns',
            'tagline'     => 'Physics practice and mock tests for JEE Main, JEE Advanced, NEET and BITSAT.',
            'mockSection' => 'Physics · Section A',
            'aTest'       => 'an online physics test',
            'chapterList' => 'Physics chapters',
            'teaches'     => 'Physics for JEE Main, JEE Advanced, NEET (UG) and BITSAT',
            'city'        => 'Delhi',
            'anExam'      => 'an entrance exam',
            'prep'        => 'JEE and NEET physics',
        ],
        'what'          => [
            'title'  => 'What is {brand}?',
            'answer' => "{brand} is an online physics test portal for JEE Main, JEE Advanced, NEET and BITSAT. You practise physics chapter by chapter or sit full mock papers on an exam-style screen; every paper is timed and marked by the server with the exam's own scheme, and the result shows which chapters cost you marks.",
            'cards'  => [
                ['Who is it for?', "Students preparing for JEE Main, JEE Advanced, NEET (UG) or BITSAT physics, in class 11, class 12 or a repeat year, and the institute's own students."],
                ['What does it cost?', $accounts && !empty($ctx['plans'])
                    ? "You can start free. Paid plans add more tests and tools, are paid once and never renew by themselves."
                    : "Tests are part of the institute's course. There is nothing to buy."],
                ['What do I need?', "A phone or a computer with a browser. Nothing to install, and it works on slow mobile data."],
            ],
        ],
        'offer'         => [
            'kicker' => 'More than a test',
            'title'  => 'What comes with every paper',
            'lead'   => "The questions are only the start. Here is what you get around them.",
            'items'  => $offer,
        ],
        'reasons'       => $reasons,
        'checklist'     => $checklist,
        'day'           => [
            'kicker' => 'A day with {brand}',
            'title'  => 'Fits round school, coaching and sleep',
            'lead'   => "A few minutes at a time adds up. This is how students use it through a week.",
            'items'  => $day,
        ],
        'try'           => $try,
        'calc'          => $calc,
        'featureGroups' => $featureGroups,
        'faqTopics'     => [
            'start'   => 'Getting started',
            'test'    => 'During a test',
            'marks'   => 'Marks and results',
            'exams'   => 'The exams',
            'study'   => 'Study tools',
            'plans'   => 'Plans and payment',
            'privacy' => 'Your details',
        ],

        'meta' => [
            'title'       => 'JEE & NEET Physics Mock Tests Online | {brand}',
            'description' => 'Chapter-wise physics practice and full mock tests for JEE Main, JEE Advanced, NEET and BITSAT, on an exam-style screen that saves every answer as you go.',
        ],

        'hero' => [
            'kicker' => 'Online physics tests for JEE and NEET',
            'title'  => 'Physics mock tests and chapter practice for JEE and NEET',
            'text'   => "Practise one chapter at a time, then sit full mock papers on a screen built like the real computer-based test.",
            'points' => [
                'Every answer saved as you go',
                'Clock kept by the server',
                $ctx['showResult'] ? 'Result with chapter-wise analysis' : "Marked with the exam's own scheme",
            ],
        ],

        'summary' => [
            'title' => 'In short',
            'text'  => "{brand} runs this website so that its JEE and NEET students can practise physics online. You choose a chapter or a full mock paper, answer on a timer, and submit. The bank holds {questions} physics questions in {chapters} chapters, loaded by the institute's teaching team. Tests work on a phone or a computer, keep your answers if the internet drops, and are marked by the server with each exam's own scheme, including negative marking and the JEE Advanced partial marking.",
        ],

        'steps' => [
            'title' => 'How it works',
            'lead'  => "Four steps from opening this page to reading your result. The server marks your paper with the exam's own scheme the moment you hand it in.",
            'items' => [
                ['Tell us who you are', $who],
                ['Choose what to practise', "Pick Chapter practice to work through one chapter at a time, or Mock papers to sit a full paper with sections, a fixed time and the exam's marking. Some mock papers open and close at set times, or allow only a set number of attempts, as a class test would."],
                ['Answer on the timer', "Read the instructions, then start. Move between questions freely, mark the ones you want to come back to, and change an answer as often as you like. The paper is handed in by itself when the clock reaches zero."],
                ['Read your result', $ctx['showResult']
                    ? "Submit and your result opens at once: your score, what you got right and wrong, how you did chapter by chapter, and how long each question took you."
                    : "Submit and your paper is marked on the server straight away. Results are released by the institute."],
            ],
            'note' => "Nothing has to be installed. The portal runs in the browser you already have, on a phone, a tablet or a computer, and it is built to work on a slow or patchy mobile connection.",
        ],

        'features' => [
            'title' => 'Why students practise here',
            'lead'  => "Built for the way students actually prepare: on a phone, on patchy data, a few minutes at a time, and for the exam that decides the year.",
            'items' => $features,
        ],

        // Lines around the hero's picture of the dashboard.
        'badge'    => $accounts ? 'Group tests: one link, one start time' : '',
        'showcase' => 'Sample dashboard. Your own numbers appear once you sit papers.',
        'strip'    => 'One question bank · four exams · {questions} questions · {chapters} chapters',

        // Shown only while accounts are on: a group test needs one.
        'group' => $accounts ? [
            'kicker' => 'Group tests',
            'title'  => 'The same paper as your friends, at the same minute',
            'lead'   => "Make a test, share its link, and everyone with an account starts together. The same questions, each in their own order, and standings the moment it ends.",
            'points' => [
                "No one sees a question before the start time, the one who made it included.",
                "Every paper ends at the same time; starting late leaves less time.",
                "An email reminder 30 and 15 minutes before it starts.",
                "Teachers can set one for a whole batch, and check every question first.",
            ],
            'sample' => 'Sample standings',
            // For the Group tests page. {gmax} and {glead} are GroupTest's limits.
            'steps'  => [
                ['Make the test', "Signed in, choose the exam, one chapter, several or all of them, the level, the number of questions and a start time at least {glead} minutes away."],
                ['Share the link', "Send the test's link to your friends on WhatsApp or anywhere else. Each friend opens it, signs in and joins; up to {gmax} people can sit one test."],
                ['Start together', "At the start time everyone opens the same paper, each with the questions in their own order. Nobody, the one who made it included, sees a question before then."],
                ['See the standings', "Every paper ends at the same moment. Once the last answers are in, the standings show each member's score, by first name and initial."],
            ],
            // The guest's question only while guests may sit tests at all.
            'faq' => array_merge($guests ? [
                ['Can a guest join a group test?', "No. A group test needs an account, so the reminders and the standings know who you are. Signing up is free."],
            ] : [], [
                ['How many people can sit one group test?', "Up to {gmax}, the person who made it included."],
                ['What if I start late?', "You can still join until the paper ends, but the end time is the same for everyone, so a late start leaves less time."],
                ['Can a teacher set a group test for a batch?', "Yes. Teachers make a group test for chosen students of the institute, check every question first, and send the invitation by email."],
                ['Does a group test count as one of my tests for the day?', "Yes. Sitting a group test counts like any other test against the day's limit. Making one has its own limit, shown on the Pricing page."],
            ]),
        ] : null,

        // Plans and their lines come from the settings (Plans::features()).
        'pricing' => [
            'kicker'    => 'Pricing',
            'title'     => 'Start free. Upgrade when you need more.',
            'lead'      => "Pay once for the days shown. A plan does not renew by itself. Students of the institute need no plan.",
            'free'      => 'Free account',
            'free_sub'  => 'For trying the platform and the daily revision set.',
            'note'      => "Prices and limits are the institute's current settings. You pay on the payment partner's own secure page; card and bank details never come to this site.",
        ],

        'exams' => [
            'title'  => 'Exams covered: JEE Main, JEE Advanced, NEET and BITSAT',
            'lead'   => "Tests here follow the pattern and the marking of four entrance exams. Physics is one part of each; open an exam to see the whole paper and where physics sits in it.",
            'intro'  => $examsIntro,
            'items'  => $exams,
            'after'  => $examsAfter,
        ],

        'sections' => $sections,

        'guide' => [
            'title' => 'How to prepare for physics with practice tests',
            'lead'  => "Practise a chapter as soon as it is taught, sit full mock papers regularly, and spend as long analysing each mock as you spent sitting it. Open any step to read more.",
            'items' => $guide,
        ],

        'parents' => $parents,
        'faq'     => $faq,

        // The institute. Empty fields hide themselves; fill only with facts.
        'about' => [
            'title'    => 'About {brand}',
            'text'     => "{brand} is a physics coaching institute in Delhi preparing students for JEE and NEET. This portal is where its students sit their chapter tests and mock papers between classes, and where the teachers see which topics need more time.",
            'founded'  => '',          // e.g. '2015'
            'teachers' => [],          // e.g. [['name' => '…', 'about' => 'M.Sc. Physics, …']]
            'courses'  => [],          // e.g. ['Class 11 JEE and NEET', 'Class 12 …', 'Repeat year']
            'address'  => [
                'street'   => '',
                'locality' => 'Delhi',
                'region'   => 'Delhi',
                'postcode' => '',
                'country'  => 'IN',
            ],
            // How the institute runs the portal: each line true of the code.
            'principles' => [
                ['shield', 'Fair to every student', "The answer key stays on the server during a test, and every paper is marked there. A rank here means the same for everyone."],
                ['target', 'The exam, as it is', "The same question types, timing and marking as the real paper, set per section so a change in the exam is a change of numbers here."],
                ['users', 'Teachers see what to teach', "Results show the teachers which chapters a batch finds hard, so class time goes where it is needed."],
                ['lock', 'Students\' details kept apart', "The people who write questions work in a separate part of the site and never see phone numbers or marks."],
            ],
            'hours'    => '',          // e.g. 'Monday to Saturday, 9 am to 7 pm'
            'map_url'  => '',          // a Google Maps link
            'social'   => [],          // e.g. ['YouTube' => 'https://…', 'Instagram' => 'https://…']
        ],
    ];
};
