<?php

/**
 * The public pages' words for a copy installed for any institute
 * (SiteProfile::publicContent() === 'generic').
 *
 * It starts from includes/home_content.php, so every feature, step and
 * general answer is written once, and replaces only what was written for
 * the original institute: its subject, its four entrance exams, its city.
 * What this copy teaches comes from its own subjects, courses and Site
 * profile ($ctx subjects, courses, about, city), so nothing here can claim
 * more than the site holds.
 *
 * Left out, because they are exam facts no generic text can make true:
 * the exam patterns, the study guide, the sample question and the marks
 * calculator. Their pages answer 404 (PublicSite::has()). Course pages
 * written by the institute will take their place.
 */

declare(strict_types=1);

return static function (array $ctx): array {
    $build = require __DIR__ . '/home_content.php';
    $c = $build($ctx);

    $subjects = array_values(array_filter(array_map('strval', (array)($ctx['subjects'] ?? []))));
    $courses = array_values(array_filter(array_map('strval', (array)($ctx['courses'] ?? []))));
    $about = trim((string)($ctx['about'] ?? ''));
    $city = trim((string)($ctx['city'] ?? ''));
    $accounts = $ctx['loginMode'] !== Student::LOGIN_OFF;

    $S = SiteProfile::listWords($subjects);
    $C = SiteProfile::listWords($courses);
    // A school has seven classes; a heading names a few.
    $Cshort = count($courses) > 4 ? implode(', ', array_slice($courses, 0, 3)) . ' and more' : $C;
    $forC = $C !== '' ? ' for ' . $C : '';
    $forCshort = $Cshort !== '' ? ' for ' . $Cshort : '';

    $c['words'] = [
        'questions'   => 'questions',
        'patterns'    => count($courses) === 1 ? 'course' : 'courses',
        'tagline'     => $about,
        'mockSection' => ($subjects[0] ?? '') !== '' ? $subjects[0] . ' · Section A' : 'Section A',
        'aTest'       => 'an online test',
        'chapterList' => 'Chapters',
        'teaches'     => $about,
        'city'        => $city,
        'anExam'      => 'an exam',
        'prep'        => $C !== '' ? $C : 'exams',
    ];

    $c['exams'] = ['title' => '', 'lead' => '', 'intro' => [], 'items' => [], 'after' => []];
    $c['guide'] = ['title' => '', 'lead' => '', 'items' => []];
    $c['try'] = null;
    $c['calc'] = null;
    $c['offer']['items'] = array_values(array_filter($c['offer']['items'], static fn($i) => $i[1] !== 'Free study guide'));

    $c['meta'] = [
        'title'       => 'Online Mock Tests and Chapter Practice | {brand}',
        'description' => 'Chapter-wise practice and full mock tests' . $forC . ', on an exam-style screen that saves every answer as you go.',
    ];
    $c['hero']['kicker'] = 'Online tests' . $forCshort;
    $c['hero']['title'] = 'Mock tests and chapter practice' . $forCshort;

    $c['what']['answer'] = '{brand} is an online test portal' . $forC . '. You practise chapter by chapter or sit full mock papers on an exam-style screen; every paper is timed and marked by the server, and the result shows which chapters cost you marks.';
    $c['what']['cards'][0][1] = $C !== ''
        ? 'Students preparing for ' . $C . ', and the institute\'s own students.'
        : 'The institute\'s own students, and anyone preparing with them.';

    $c['summary']['text'] = "{brand} runs this website so that its students can practise online. You choose a chapter or a full mock paper, answer on a timer, and submit. The bank holds {questions} questions in {chapters} chapters, loaded by the institute's teaching team. Tests work on a phone or a computer, keep your answers if the internet drops, and are marked by the server with each test's own marking scheme, including negative marking where it applies.";
    $c['strip'] = 'One question bank · ' . count($courses) . ' ' . (count($courses) === 1 ? 'course' : 'courses') . ' · {questions} questions · {chapters} chapters';

    $c['sections']['chapters']['lead'] = 'Chapter practice covers {chapters} chapters' . $forC . ', and the list grows as the teachers add more.';
    $c['sections']['chapters']['blocks'][1] = ['p', "Questions come in four kinds: single correct, one or more correct, numerical value, and passage-based questions that share one paragraph or figure. Where the options themselves are pictures they are shown as pictures on every screen."];

    $c['parents']['text'] = str_replace('before an entrance exam', 'before an exam', $c['parents']['text']);

    foreach ($c['reasons'] as $i => [$title]) {
        if ($title === 'Marked exactly like the exam') {
            $c['reasons'][$i][1] = "Each section carries its own marking, including negative marks and part marks where the exam gives them. When an exam changes its scheme the teachers change a number and every new paper follows it.";
        }
        if ($title === 'Made by a physics institute') {
            $c['reasons'][$i] = ['Made by your teachers', "The questions are loaded by the teaching team of {brand}, and a question that looks wrong can be reported from the result page straight to them."];
        }
    }

    // FAQ: the general answers stay; the exam-specific ones are reworded or dropped.
    $faq = [];
    foreach ($c['faq'] as $f) {
        switch ($f[0]) {
            case 'What is the {brand} test portal?':
                $f[1] = 'It is the online test website of {brand}' . ($city !== '' ? ', in ' . $city : '') . '. Students practise chapter by chapter and sit full mock papers' . $forC . ', on a timer, with marking done by the server.';
                break;
            case 'Which exams can I prepare for here?':
                if ($C === '') {
                    continue 2;
                }
                $f[1] = $C . '. Each test uses the question types and the marking the teachers set for it, including negative marking where the exam has it.' . ($S !== '' ? ' The questions cover ' . $S . '.' : '');
                break;
            case 'How is my test marked?':
                $f[1] = "On the server, from the answer key held there, using the marking set for that test's section: marks for a right answer, and a deduction for a wrong one where the exam has negative marking. Your browser never calculates or sends a score.";
                break;
            case 'What is a numerical value question?':
                $f[1] = 'A question with no options: you work out the answer and type the number. Read the instructions on whether a whole number or decimals are expected; an answer in the wrong form can be marked wrong.';
                break;
            case 'How many questions are there?':
                $f[1] = '{questions} questions in {chapters} chapters at present, and the number grows as the teachers add more. The Chapters page lists every chapter you can practise.';
                break;
            case 'Is it worth guessing when there is negative marking?':
                $f[1] = 'Only with some knowledge. At +4 and −1 a blind guess among four options gains a quarter of a mark on average, and more if you can rule options out, but it costs time. With a heavier deduction a blind guess can gain nothing at all. Attempt when you can rule out at least two options.';
                break;
            case 'How many mock tests should I take before JEE Main?':
                $f[0] = 'How many mock tests should I take before my exam?';
                break;
            case 'How does partial marking work for JEE Advanced questions?':
            case 'Is NEET an online or an offline exam?':
            case 'How long is the JEE Main paper and how many questions does it have?':
                continue 2;
        }
        $faq[] = $f;
    }
    $c['faq'] = $faq;

    $line = $about !== '' ? '{brand}: ' . rtrim($about, '.') . '. ' : '';
    $c['about']['text'] = $line . 'This portal is where its students sit their chapter tests and mock papers between classes, and where the teachers see which topics need more time.';
    $c['about']['address']['locality'] = $city;
    $c['about']['address']['region'] = '';

    $p = &$c['pages'];
    $p['features']['title'] = 'Features: Online Test Portal | {brand}';
    $p['why-us']['title'] = 'Why {brand}: A Fair, Exam-Style Test Portal';
    $p['why-us']['description'] = 'Why students choose {brand}' . ($C !== '' ? ' for ' . $C . ' practice' : '') . ': answer key kept off your device, the real exam screen, marking exactly like the exam, answers never lost, and tools to learn from mistakes.';
    $p['why-us']['h1'] = 'Why practise on {brand}';
    $p['how-it-works']['title'] = 'How the {brand} Online Test Works';
    $p['how-it-works']['description'] = 'How to take an online test on {brand}: choose a chapter or mock, answer on the exam-style screen, and read a result with chapter-wise analysis. What happens if the internet drops, and how marking works.';
    $p['group-tests']['title'] = 'Group Tests: Sit the Same Paper With Friends | {brand}';
    $p['group-tests']['description'] = 'Make a test, share one link, and sit the same paper with friends at the same minute. Standings when it ends. How group tests work on {brand}.';
    $p['chapters']['title'] = 'Chapters to Practise ({chapters} Chapters) | {brand}';
    $p['chapters']['description'] = 'All {chapters} chapters you can practise' . $forC . ' on {brand}.';
    $p['chapters']['h1'] = 'Chapters you can practise';
    $p['chapters']['lead'] = '{chapters} chapters' . $forC . '. Find yours below and start practising; the list grows as the teachers add more.';
    $p['pricing']['description'] = 'Start free on {brand}. Compare the free account and paid plans: tests a day, mock papers, AI teacher and more. Paid once, never renews by itself.';
    $p['faq']['description'] = 'Answers to what students and parents ask about the {brand} test portal: accounts, the test screen, marking, results, plans and your details.';
    $p['about']['title'] = 'About {brand}' . ($city !== '' ? ', ' . $city : '');
    $p['about']['description'] = 'About {brand} and the online test portal its students use for chapter practice and mock papers.';
    $p['about']['lead'] = 'This portal is where the students of {brand}, and anyone preparing with them, practise on an exam-style screen.';
    $p['contact']['description'] = 'Contact {brand} about the test portal, plans and payment, or classes: call, WhatsApp, email or send a message.';
    $p['blog']['title'] = 'Blog | {brand}';
    $p['blog']['description'] = 'Articles from {brand}' . ($C !== '' ? ' on preparing for ' . $C : '') . ': chapter strategies, mock test analysis and study planning.';
    $p['blog']['lead'] = 'Articles on preparing' . $forC . ': how to study a chapter, sit and analyse mocks, and plan the year.';
    unset($p);

    return $c;
};
