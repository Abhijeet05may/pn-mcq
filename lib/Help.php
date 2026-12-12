<?php

/**
 * The "How this page works" box at the top of each staff page.
 *
 * All the wording lives here, in one file, keyed by the page it
 * belongs to. That is deliberate: when a feature changes, its tip is
 * found by looking in one place, and somebody who only wants to fix a
 * sentence never has to open a page's code to do it.
 *
 * includes/header.php prints the box. A page with no entry here simply
 * has none.
 *
 * Each entry is [what the page is for, [tips…]]. Tips are plain text:
 * they are escaped on the way out, so write words, not markup.
 */

declare(strict_types=1);

final class Help
{
    /** Tips shown before the rest fold under "N more tips" (includes/header.php). */
    public const SHOWN = 4;

    /** A tip that starts with this is shown only to an admin or the super admin (an admin in the teacher panel). */
    private const ADMIN_ONLY = '@admin ';

    private const PAGES = [

        // ---- question bank ------------------------------------------

        'qbank/questions.php' => [
            'Every question in the bank. Find, check, change or remove questions from here.',
            [
                'Once there is more than one subject, Subject narrows the list to one (Physics, Chemistry…), the chapter list keeps only that subject\'s chapters, and each question shows its subject beside its chapter.',
                'Use the filters to narrow the list by chapter, type, level, status or where a question came from (typed in, file import, AI), then press Filter. Clear puts everything back. With a chapter chosen, Topic narrows it to one of its topics, or to the questions with no topic yet.',
                'With a chapter or category chosen, the cards above the filters count its Easy, Medium and Hard questions and the total, with the other filters applied. Click a card to list only that level; Total shows every level again.',
                'Preview, under each question, opens the whole question in a window: passage, figures, options with the key marked (or the numerical answer) and the solution with its figures. Previous and Next (or the arrow keys) move through the list; Esc closes it.',
                'A red "LaTeX error" under a question means some of its maths cannot be drawn: a $ never closed, braces that do not match, or a command written outside $ … $. Point at it to see where. In Preview and in the editor the broken part itself is shown in red.',
                '"AI fixed" means an AI fix changed the question\'s text. Click it to open History, where the earlier version can be compared and restored.',
                '"Fix with AI", at the bottom of Preview, sends just that question to the AI fixer. Write what looks wrong if you like; the AI checks that first. It shows what it would change, side by side, and its own answer against the key. Accept, edit or reject it there; it is also listed under AI fixes. The key, type, chapter and level are never changed by the AI.',
                '"Try a demo test", top right, puts 25 random questions from the list as filtered (fewer if fewer are listed, hidden ones included) on the students\' own test screen, two minutes each. Submitting marks it and shows the answers and solutions. It is a preview for staff: nothing is saved and no student sees it.',
                'Under each level: the share of students who got it right in their first paper with it, how many sat it and their time. "Key in doubt" means most of the strongest students picked one other answer; "Plays easy" (or hard) means the results disagree with the level set. Preview shows how often each answer was picked. "Students\' results" lists those; they are worked out each night, or at once with "Work them out now". Nothing changes by itself.',
                '"Has problem" shows questions with a missing figure, a duplicate in the same chapter, an answer pointing at an empty option, a key students\' results doubt, a broken picture or table in the text, LaTeX that cannot be drawn, or a flag from the AI review of the bank. "AI fix pending" and "AI flagged" show questions with something waiting on the AI fixes page. "LaTeX error" shows only the questions with the red LaTeX error mark.',
                'Tick several questions and use "With selected…" to hide, show, change the level, move to another chapter, set the topic (with a chapter chosen) or delete them all at once. Moving to another chapter takes the topic off. "Fix with AI" sends up to ' . AiFixer::SELECT_MAX . ' ticked questions to the AI checker, with a note of what you doubt.',
                'Hidden questions stay in the bank but are never given to a student. Hide a question you are unsure about instead of deleting it.',
                'An import that came in hidden shows a bar at the top. "Look through them" lists just that import; a demo test from there uses only its questions. Move the bad ones to the recycle bin first: "Show to students" shows all the rest at once, except any with a missing figure or sent back by a checker: those are shown one by one when put right.',
                'Delete moves a question to the Recycle bin. It can be restored from there.',
                'A question that has already been used in a test cannot be deleted, only hidden, so the student\'s paper stays complete.',
            ],
        ],

        'qbank/ai_questions.php' => [
            'Every question the AI wrote that is now in the bank, kept apart on this page.',
            [
                'These are ordinary bank questions marked as written by the AI, so they are used in papers and practice like any other once they are visible. Drafts still waiting to be approved are on AI studio and AI review, not here.',
                'Everything the Questions page does works here: the filters, Preview, Edit, the question\'s History, "With selected…" to hide, show, change the level, move or delete, and the Recycle bin.',
                'An approved AI question may start hidden, depending on the AI helpers settings. Check it with Preview, then tick it and choose "Show to students".',
                '"+ Write more with AI" opens AI studio.',
                '"Try a demo test", top right, gives you 25 random AI questions from the list as filtered on the students\' test screen. Nothing is saved.',
            ],
        ],

        'qbank/question_edit.php' => [
            'Write a new question or correct an existing one.',
            [
                'The form goes in four steps: 1 Where it goes, 2 Question, 3 Options and answer, 4 Solution. Beside it, the Live preview shows the question as a student sees it on the test screen, and changes as you type: maths, pictures, tables, the figure and the options, and the passage above a passage question. Tick "Show the answer and solution" to see the right options in green and the solution. On a phone, press Preview in the bar at the foot.',
                'Write maths between dollar signs, for example $\frac{1}{2}mv^2$. Maths that cannot be drawn shows in red in the preview.',
                'Pick the type first, with the buttons in step 2. Single correct allows one right option, one or more correct allows several, numerical asks for a number, and passage attaches the question to a passage.',
                'Press the letter of each right option: it turns green. For a numerical question, give the answer and how far off a student may be and still be marked right.',
                'Options (a) to (d) are always there and must be filled, with text or a picture: saving with one empty takes you to it. "+ Add option" adds (e) and then (f); the last extra one has a Remove button, which empties it and takes it off.',
                'An option can be a picture instead of text: open "Add a picture" under it and choose the file.',
                'Where it goes: once there is more than one subject, choose the Subject first (Physics, Chemistry…) and the Chapter list shows only its chapters. A subject with no chapters yet says so, with a link to add its first chapter. A question\'s subject is its chapter\'s; the Course fills itself from the chapter when it is still empty.',
                'If all the choices are drawn inside one figure, tick "choices are inside the figure" and upload that figure. Students then pick (a) to (d).',
                'If the same question already exists in the chapter you are warned before saving, and can still choose to save it. One only alike (the same words with other numbers, a different sign or decimal, or most of the words reworded) is saved with a note naming it. An opened question lists what in its chapter repeats it or is like it.',
                'Topic is one of the chapter\'s topics (Topics); the list follows the chapter chosen. Results and reports then say which topic is weak. Many questions at once: Tag topics.',
                'With the AI helpers on, the AI assistant can draft a solution, check the question for mistakes, or suggest its difficulty and chapter. It works on the text in the form (figures are not sent) and changes nothing until you save. Always read a draft before saving it.',
                'Pictures can sit anywhere in the question or the solution: put the cursor where it should go and press "Insert image here". Under the box, "Pictures in the text" then shows each picture with buttons to move it up or down, change its size, replace it or remove it. It shows as [[img:…]] in the box; leave that line as it is.',
                '"Insert table" adds a table at the cursor and opens a grid to fill in: add or remove rows and columns, merge cells, and turn the header row on or off. "Edit table at cursor" opens it again. Maths in $…$ works inside cells.',
                '"List match (List-I / List-II)" writes a matching question as JEE Advanced and NEET ask it: a two-list table to fill in, and four coded options (A-P, B-Q …) in any empty option box, as a single-correct question. Edit the codes to fit, and tick the right one.',
                'History lists every earlier version of the question, kept each time it was changed, and can put any of them back.',
                'Save, Cancel, History and "Visible to students" stay in sight in the bar at the top while you scroll (on a phone, Save is in the bar at the foot). Ctrl+S saves too, and leaving with changes not saved asks first.',
                '"Students\' results", on the right under the preview, shows how students answered the saved question in their first paper with it: right share, time, how often each answer was picked, and whether the strongest students doubt the key. It opens by itself when they do.',
                'With the AI fixer on, "Check with AI" reads the saved version, pictures included, and lists what needs fixing. Accept the fixes on the AI fixes page.',
            ],
        ],

        'qbank/question_history.php' => [
            'Every earlier version of this question, newest first.',
            [
                'A version is kept just before each change: an edit, an action from the question list, an AI fix, or a restore.',
                'Open a version to see it as students would, then press "Restore this version" to put it back. The version it replaces is kept too, so a restore can be undone the same way.',
            ],
        ],

        'qbank/ai_fixed.php' => [
            'Every change the AI fixer suggested or made, to check and decide.',
            [
                'Pending are safe fixes (LaTeX, grammar, formatting) waiting for you. Each changed field shows Before and After as students would see it; "Show changes" marks deleted words in red and added words in green.',
                'Accept writes the fix into the question; a copy of the question is kept first, so Revert can undo it. "Edit then accept" opens the AI\'s version for you to correct before saving.',
                'A red "LaTeX does not render" badge means KaTeX cannot draw the new text: Accept is off; use "Edit then accept".',
                'Auto-fixed (verify) lists fixes applied without a person, when that is switched on. Read each one and press "Looks right", or Revert it.',
                'Proposals rewrite content: a value the question never gives, a wrong solution, a wrong option. Read them carefully before "Accept proposal".',
                'Flagged lists questions where the AI got a different answer from the key, found two right options, or found a missing or wrong figure. "Use the AI\'s answer as the key" changes the key of that one question, after a copy is kept; read the solution first. Papers already sat keep their marks.',
                'A figure: "Draw new figure" asks the AI to draw one (one call each, so only where needed). "Use new figure" puts it in the question; the old figure stays until you press "Remove old figure". The AI never removes a figure by itself.',
                'The AI may only fix wording, LaTeX and formatting as a safe fix. A change that moves a number, a picture, a table or an option is thrown away or becomes a proposal before it reaches this page.',
                '"One at a time" shows a single question: decide, and the next one comes up. Skip leaves it for later.',
                'Keys on a computer: A accept, R reject, E edit, J next, K previous.',
                'To accept many at once, tick them on Pending (or "Tick all on this page") and press "Accept all selected safe fixes". A fix whose question also lacks a solution can be ticked; the missing solution is still yours to add. A doubted answer, a figure, wrong content or a proposal cannot be ticked: read those one by one.',
            ],
        ],

        'qbank/ai_fix_edit.php' => [
            'Correct the AI\'s version before it goes into the question.',
            [
                'Each box holds the AI\'s version of one field; "Before the AI" shows the question as it is now.',
                'Save writes what is in the boxes, after keeping a copy of the question, so it can be reverted from the History.',
            ],
        ],

        'qbank/chapters.php' => [
            'Chapters hold the questions. Students practise one chapter at a time.',
            [
                'Use the tabs to switch between exam types. A chapter with the same name can exist under more than one.',
                'Untick Visible to keep a chapter and its questions but take it out of the student\'s list. New chapters that arrive by publishing start hidden.',
                'Order decides where the chapter appears in lists. Smaller numbers come first.',
                'A chapter can only be deleted when it holds no questions. Move or delete its questions first.',
                'Publish sends a chapter\'s questions to the live website. It appears once the chapter has questions.',
                'When more than one subject exists, each chapter is filed under one, and the row of subjects under the tabs shows one subject\'s chapters (with how many). Add a chapter from a subject\'s row and that subject is already chosen. The Subjects button opens the list of subjects, where an admin adds Chemistry, Biology or any other.',
                'Topics opens the list of topics inside a chapter, which the AI question generator writes about.',
            ],
        ],

        'qbank/chapter_levels.php' => [
            'How many Easy, Medium and Hard questions each chapter holds, one exam type at a time.',
            [
                'Use the tabs to switch between exam types. Every chapter is listed, the empty ones too, in the same order as on Chapters.',
                'Once there is more than one subject, the row of subjects under the tabs shows one subject\'s chapters, with how many; the totals follow what is shown.',
                'Click a number to open the Questions list showing just those questions.',
                'Only questions that can go into a paper are counted. Switched-off questions are shown as "+n off" beside the total; click it to list them.',
                'The last row adds up the whole exam type.',
            ],
        ],

        'qbank/notes.php' => [
            'Study material for students: notes, DPPs, worksheets with their answer keys, syllabus and references.',
            [
                'The tabs split the list the way students see it: each kind has its own page for them (Notes, DPP, Worksheets, Syllabus, Reference), offered only once it holds a file they may open.',
                'Upload: choose the kind and where it goes (class › subject › chapter), then the file. A syllabus or reference may go on the whole subject. Every batch ticked for the class on Classes & subjects sees it.',
                'A worksheet takes its answer key in the same window, as a second file; students see the key beside the worksheet. Edit it later to add, replace or remove the key.',
                'Files: PDF, Word (.docx), PowerPoint (.pptx), Excel (.xlsx) and JPG, PNG or WEBP pictures are taken, up to the size shown in the window. The type is read from the file itself, not its name.',
                'The eye opens a PDF or picture in a window; other files download. Students read PDFs on the site and download the rest.',
                '"Students may download a PDF or picture" is off by default, so it can only be read on the site, with the student\'s name faintly across each page. Nothing can stop a screenshot, but a file is never at an address anyone can share: every file is checked against who is asking.',
                'A picture is optional. Choosing a PDF draws its first page as the cover, in the browser, at no cost; a picture you choose wins. Anything else without a picture shows a cover in its subject\'s colour with its title.',
                '"Covers from PDFs" gives every PDF note without a picture its first page as the cover, one at a time; keep the page open until it reloads.',
                '"AI cover" (while the super admin has the AI helper on) draws a cover with the note\'s title and a picture of the topic. Check the spelling before "Use this cover"; nothing is kept until then, and "Make another" asks again. Only the title, description and where the note is filed are sent.',
                'Hide keeps a note but takes it away from students; Delete removes it and its file for good. Opened counts how many times students opened it.',
                'Students see a file only while it, its chapter, subject and class are all shown, its class is for one of their batches (or for everyone), and the super admin has notes switched on.',
                '"Show from" hides a file until that time.',
                'A teacher\'s upload waits for review ("Waiting for review") until an admin or editor approves it on Review uploads; students do not see it before.',
            ],
        ],

        'qbank/notes_review.php' => [
            'Study files teachers uploaded, waiting for an admin or editor.',
            [
                'Open the file, check it, then Approve: the students it is for see it at once, or from its "show from" time.',
                'Send back with a note saying what to change; the teacher sees the note on their Study material page and in their bell.',
                'Every decision is kept in the staff record with who made it.',
                'The admin can let a trusted teacher publish without review under Control access ("Publish without review").',
            ],
        ],

        'teacher/materials.php' => [
            'Your study material for your batches: notes, DPPs, worksheets with their answer keys, syllabus, references.',
            [
                'Choose the kind, the batch and where it goes (class › subject › chapter), give it a title and pick the file. Only that batch\'s students see it. A worksheet takes its answer key as a second file.',
                '"Show from" keeps it hidden until a time.',
                'Unless the admin lets you publish without review, an admin or editor approves each upload first. Sent back? The reason is shown; delete it, fix the file and upload again.',
                'PDFs and pictures are read on the site with the student\'s name across each page unless you allow downloads.',
            ],
        ],

        'qbank/note_folders.php' => [
            'Where study material is filed: classes or exams, their subjects, and chapters.',
            [
                'A class or exam (Class 8, NEET) holds subjects (Physics), and a subject holds chapters. Notes, DPPs and worksheets go into a chapter; a syllabus or reference may sit on the whole subject. Students browse in the same order, by the Order numbers.',
                'Tick the batches a class is for: every one of them sees exactly the same files, so Class 8 with three batches needs each file uploaded once. A class with no batch ticked is for everyone who may read notes (students with a plan and no batch, for instance).',
                'This tree is the study material\'s own; the question bank is not touched by it.',
                'Switching something off hides it, and everything under it, from students. Only an empty class, subject or chapter can be deleted.',
                'The subject\'s colour is used on its badge and on the covers of files without a picture.',
            ],
        ],

        'qbank/topics.php' => [
            'The topics inside a chapter. The AI question generator writes questions on the topics chosen here.',
            [
                'Choose a chapter, then type its topics in the box, one per line, and press Save topics. A topic already listed is skipped.',
                '"Suggest with AI" fills the box with a list for the chapter. Read and edit it first: nothing is saved until you press Save topics.',
                'Rename a topic in place, or change its Order number to move it. Deleting a topic keeps the AI drafts written for it; they only lose the label.',
                'Questions in the bank do not carry a topic. Topics only steer the generator.',
            ],
        ],

        'qbank/bulk_upload.php' => [
            'Bring in a whole chapter from two Word files (the paper and its key), from one Excel or CSV file that holds both, or from a PDF read by the AI.',
            [
                '"PDF (read by AI)": choose the PDF and tick its pages; mark a page that holds the answer key as "Answer key". The PDF opens in your browser; each ticked page goes as a picture to the AI, one call a page, which copies out the questions, the options, any printed answer or solution, and where each figure is (the figure is then cut from the page). It never works out a key: a question with no printed answer is flagged. The preview shows each card beside its page. At most ' . PdfImport::DAILY_DEFAULT . ' pages a day; it needs the AI checker switched on.',
                'Drag a file onto its box, or press the box to choose one. For Word, drop both files at once on either box: the one whose name says key, answer or solution goes to Answer key, and "Swap the two files" switches them if they went the wrong way. A file of the wrong kind, or larger than the server takes, is named before anything is sent.',
                'Once there is more than one subject, choose the Subject first and the Chapter list shows only its chapters; a subject with no chapters yet says so, with a link to add one. The preview says which subject and chapter the questions are going into. The text under "The format for the AI" names the chapter\'s subject, so the AI writes questions of the right one.',
                '"Single file (Excel or CSV)" takes an .xlsx, or a CSV saved as "CSV UTF-8", with one question on a row: Question, Option (a) to Option (d), Correct Option and Solution, with Type, Difficulty, Topic and image columns if you like. The columns are found by their names, in any order. An image cell holds SVG code; a picture pasted on the sheet cannot be read and is flagged.',
                'A CSV has the same columns. Excel\'s plain "CSV" is refused, because it writes √ and ° in an old code that garbles them; comma, semicolon and tab between cells all read. A value Excel already turned into a date (1/2, 1-2) or a short number (1.02E+15) is flagged.',
                '"The format for the AI", under the Excel form, is text to copy for the AI that writes the file, so it reads here without hand work.',
                'For a single file, two ticks are on to begin with: the questions get the AI label, and they stay hidden from students until you press "Show to students" on the Questions list.',
                'For Word, both files must be .docx, and the questions must use Word\'s own numbering (the numbered list button), not numbers typed by hand — unless the file is in the DPP table layout below.',
                'The answer key lists the answers in the same order as the paper, one per numbered line: a letter such as (c), several letters such as (a, c), or a number.',
                'A DPP file laid out as one table is read too: a row "1. | question", rows of a) b) c) d) with each option beside its label, and a key file with a table of worked solutions ("1 | (d) …") and an ANSWER-KEY grid. Answers are matched by question number, and the grid\'s letter wins if a worked solution starts with a different one; that question is marked for a look.',
                'Options should be written as (a), (b), (c), (d). A fifth and sixth option are picked up when present.',
                'Figures drawn inside Word with shapes are not picture files and cannot be read. Save them as pictures in Word first, or attach a PNG on the next screen.',
                'The level and tolerance chosen here apply to every question in the file. Both can be changed per question on the next screen.',
                'Nothing is saved yet. The next screen shows every question for checking before it goes into the bank.',
            ],
        ],

        'qbank/bulk_preview.php' => [
            'Check what was read from the file before it is saved. Nothing is in the bank until you press "Save N questions".',
            [
                'The band at the top says where the questions go, which file they came from, how many are ready and how many need a look.',
                'A card marked "Needs a look" (red) has a problem, given in red at its top. "Needs a look" in the bar lists only those, and "Next to check" jumps to the next one.',
                '"With figures" lists only questions that carry a picture, on the question, the solution or an option. Worth a quick look: Word sometimes hands over the wrong picture or a symbol saved as one.',
                'Fix the text, options, type or level right here. Press the letter of an option, (a) to (d), to mark it as the right answer; it turns green. The changes are saved with the questions, and are kept while you switch between the tabs above.',
                'Turn on Skip on a card to leave that question out. Under More, "Skip all shown" skips every question in the open tab (open "Needs a look" first to skip only those) and "Un-skip all shown" brings them back. The Save button counts only the questions that will be saved.',
                'Pictures and tables come in where they sit in the Word file. "Mixed text + images" marks a question or solution with two or more pictures between its lines: check they are in the right order. "With tables" lists the questions with a table.',
                'Each picture in the preview has buttons to move it, size it, replace it or remove it, and "Insert image here" adds one at the cursor. Tables can be edited with "Edit table at cursor".',
                'A figure under the question or the solution can be added, replaced (PNG or JPG) or removed with the buttons beside it. This happens straight away and keeps your other edits. The solution opens by itself when it has something in it.',
                'With the AI fixer on, "AI check this batch" (under More) sends each question to the AI and marks the cards with suggestions. "Use these fixes" writes them into that card\'s boxes; nothing is saved until you press Save.',
                '"Duplicates" lists a question repeated within this same document, or already in the chapter. Skip it unless you mean to have it twice. A question worded like another with a different sign, decimal or symbol is another question: it gets a blue note and is not a duplicate.',
                'A question only alike one in the chapter (the same words with other numbers, or most of the words reworded) gets a blue note naming it: read both. Inside the file this is summed up once above the cards, with the patterns used most, because a file written from patterns has hundreds.',
                'From a PDF, each card names its page and number, and "Page N of the PDF, to compare" opens the page itself: read the card against it, above all the maths and the options. A question joined across two pages says so. "AI check this batch" has a second model look at the keys.',
                'From Excel or CSV, each card names its row and S.No. Nothing is mended: a formula, a cell Excel made a date, a drawing that lost parts when cleaned, or a fraction such as /3√2 that reads two ways is flagged for you to put right on the card.',
                '"Options unreadable" lists a question where the four options could not be split out of the text. Type the options into the boxes yourself, or, with the AI fixer on, press "Split options with AI" on the card: the AI only divides the text that is already there, and its split is refused if a single character is added, dropped or changed. Check the proposed split, then press "Use this split" to write it into the boxes (it is saved with the questions) or Discard. Press the letter of the right answer afterwards if it is not marked.',
                '"Answer key problems" lists a question whose answer could not be taken from the key: no answer at its place in the key, a number where the question has options, an entry that is neither a letter nor a number, or a DPP key whose table and worked solution disagree. Set the right answer on the card, or skip it. Many "No answer found" near the end usually means the key has fewer entries than the paper, so check that the answers before them line up too.',
                'A question whose figure cannot be shown is saved hidden, so no student is asked to read a figure that is not there.',
                '"Cancel import" (top right) throws the whole file away, with its pictures. It asks first.',
            ],
        ],

        'qbank/passages.php' => [
            'Passages are shared pieces of text that several questions refer to.',
            [
                'Create the passage first, then add questions to it from the passage\'s own page.',
                'Deleting a passage keeps its questions but detaches them. They will no longer be given as passage questions.',
                'In a test, questions from one passage are given together and in order, with the passage shown above each.',
            ],
        ],

        'qbank/passage_edit.php' => [
            'Write a passage and see the questions attached to it.',
            [
                'Maths goes between dollar signs, the same as in a question.',
                'A figure is optional and is shown under the passage text.',
                'Save the passage once before adding questions. "Add Question" then opens the question editor with this passage already chosen.',
            ],
        ],

        'qbank/duplicate_question.php' => [
            'Questions that appear more than once in the same chapter, and questions that are only alike.',
            [
                '"The same question twice": the wording matches after ignoring capitals, punctuation and maths formatting, and no sign, decimal or symbol differs. These are what "Has problem" counts.',
                'Each group lists every copy. Keep one and delete the rest, or open them to check they really are the same.',
                '"Alike" lists questions that are not the same but close: the same words with other numbers, the same wording with a different sign or decimal, and, once a chapter is chosen, most of the words in the same order. Many are real variants, so nothing here is deleted in bulk; read both first.',
                'Deleted copies go to the Recycle bin, so a mistake can be undone.',
                'The same question in two different chapters is not listed here. That is allowed. Class tests\' own copies are never listed.',
            ],
        ],

        'qbank/question_reports.php' => [
            'Questions that students have reported as wrong, from their result page.',
            [
                'Each question is listed once, with how many students reported it and what they said.',
                'Open the question to check it against the answer on record, and correct it if the students are right.',
                'Press "I have fixed it" once corrected, or "Nothing wrong" to close the reports without a change. Both move it to the Closed tab.',
                'Who sent a report is not shown here, on purpose.',
                'With the AI helpers on, "Ask the AI" reads the question and the reports and says whether they look right. Treat it as a second opinion, not a verdict.',
            ],
        ],

        'qbank/ai_explanations.php' => [
            'The answers "Why? Explain with AI" has written for students, saved so the next student with the same answer reads them without a new AI call.',
            [
                'One explanation is kept for each question, answer and language. A student who gave answer (b) and one who gave (c) read different explanations.',
                'A student who thinks an explanation is wrong presses "This explanation looks wrong" on their result. When two students say so, it is deleted by itself and the next student who asks gets a new one.',
                'Reported ones are listed first. Read it, then press "It is fine, keep it" or "Delete it". Who asked or reported is not shown here, on purpose.',
                'Changing a question (its text, options, answer or solution) or its passage deletes its saved explanations, so nobody reads one written for the old version.',
            ],
        ],

        'qbank/ai_generate.php' => [
            'Ask the AI to write new questions, with options and solutions. They wait on the AI review page until a teacher approves them.',
            [
                'The band at the top shows today\'s count against the daily limit, how many questions wait for review and how many runs are not finished. Press either of the last two to go there.',
                'Pick the exam (and subject, when there are several), then tick one or more chapters. Beside each chapter, the questions the bank already has at each level; a level with none is in amber, so the gaps show first.',
                'Topics appear once a chapter is ticked. Tick some to keep to them; leave every topic unticked for a mix of all the chosen chapters\' topics. Topics are kept under Question bank → Topics.',
                'Level is one of four buttons, Mix taking turns through easy, medium and hard. The type is one of six cards: one correct option, more than one correct, numerical, passage (a passage with three questions on it), a question with a table, or Mix.',
                'The sentence beside the form says what will be written. On a phone it sits at the foot of the screen with the Generate button.',
                '"More choices" is folded: an extra instruction (for example "JEE Main style" or "take g = 9.8") and figures: "Only when a question needs one", "Every question has a figure" (a question whose figure does not come out usable is dropped and counted as failed), or "No figures". A wrong figure can be drawn again from the review card.',
                'Questions are written one at a time and each is saved as soon as it arrives, so a model hitting its limit loses nothing. A passage is written with its three questions in one go. The card shows how many are saved; when the run is done, its "Review" button opens those questions.',
                'While a run is open the form is folded behind "Start another run". You can close the page: open the run from the list at the bottom and press Resume to carry on.',
                'A second AI call, the reviewer, solves each question without being told the answer and checks it, including that it is on the topic asked for. Its verdict shows on the review page.',
                'Questions that repeat one already in the chapter, or only change its numbers, are skipped and counted as duplicates. A question that breaks a rule (not four options, a key that does not fit, no table when a table was asked for, broken LaTeX) is dropped and counted as failed.',
                'There is a daily limit on generated questions for the whole institute. The cost of each run is shown in the list, roughly, in rupees (at the dollar rate set on AI helpers).',
            ],
        ],

        'qbank/ai_studio.php' => [
            'Write questions with the AI and finish them on this one page: each appears below as it is written, ready to correct and add to the bank.',
            [
                'Fill the form as on the AI generator page (chapters, topics, the level buttons, a type card, how many; the extra instruction and figures are under "More choices") and press Generate. Each question, with its options and solution, appears below the moment it is written, newest first.',
                'Every box can be changed: the passage, the question, the options and which are correct (or the numerical answer), the solution, the level. The preview under each box shows it as students will see it.',
                '"Add to bank" stores the card as it stands and puts it in the bank. If you changed it, the reviewer is not asked again, since you have just read it; the card says so.',
                '"Save and check again" stores your changes and has the reviewer solve it again; its verdict replaces the old one.',
                'Figures are line drawings (SVG) made by the AI. If one is wrong or missing, press "Draw a figure with AI" under the question (or under the solution, for a figure of the working). The AI reads the text as it is in the card, your edits included, and draws it again. The new figure shows in the card only; Add to bank or Save is what keeps it.',
                '"Add every question both models agree on" adds, one by one, the cards the reviewer passed, with no similarity warning and no changes of yours. That includes cards with a figure the reviewer matched to the question, so look at those figures first. Read the others yourself.',
                'Reject keeps the question on record, so the AI does not write it again.',
                'You can leave the page: open the run again from the AI generator page\'s list, or come back to this page\'s address, which carries the run.',
            ],
        ],

        'qbank/ai_review.php' => [
            'Every question the AI wrote, waiting for a decision.',
            [
                'The tabs carry their counts. The page opens on "Needs attention", or on the first tab with something in it. "Write more with AI" goes to the generator.',
                '"Needs attention" holds the ones to look at first: the two AIs disagree on the answer, the reviewer found a problem, the question looks like one already in the bank, or a figure was removed.',
                '"Drafts" are the ones both AIs agree on. Read them anyway: two models can be wrong together.',
                'The coloured line at the top of each card is the verdict: green when both AIs got the same answer, red when they disagree, amber when the reviewer raised a problem or did not answer. In the options the key is green; an option only the reviewer picked is red.',
                '"Look at" lists what to check before approving: the reviewer\'s problems, a level it thinks is wrong, a question that looks like one in the bank or another draft, and notes such as a figure taken out. The solution and the formatting fixes are folded under the question.',
                'Approve copies the question into the bank. Whether it is shown to students straight away is a setting of the super admin; otherwise it arrives hidden and is shown from the Questions page.',
                'Edit lets you correct the text, options, answer or figure; saving sends it to the reviewer again. Reject keeps it on record so the AI does not write it again.',
                'Tick several questions and press "Approve ticked" to approve them together. A question can be ticked when the reviewer passed it and it has no similarity warning; any other card says why it cannot. A question with a figure can be ticked too (the reviewer checked its labels against the question), but look at the figure first. Auto-approve never takes one.',
                '"Formatting the reviewer fixed" shows what it changed. It may only fix LaTeX, spelling and spacing; a change to any number or to the meaning is thrown away.',
                'Audit: when auto-approve is on, a few auto-approved questions are shown here each day. Mark each Correct or Wrong; Wrong hides it from students at once.',
            ],
        ],

        'qbank/ai_draft_edit.php' => [
            'Correct an AI question before approving it.',
            [
                'Tick the box above each correct option. Single correct takes one; multiple correct takes two or three.',
                'The figure is a drawing in SVG. Change a label or a number in it if it does not match the question, or tick "Remove this figure". Anything unsafe in it is removed on saving.',
                '"Draw a figure with AI" has the AI read the question (or the solution) as typed here and draw its figure again into the box. Check it, then save; nothing is kept before that.',
                'Saving sends the question to the reviewer again. It is still a draft: approve it on the review page.',
            ],
        ],

        'qbank/trash.php' => [
            'Deleted questions wait here and can be put back.',
            [
                'Tick questions and press Restore to return them to the bank exactly as they were, figures included.',
                'A question cannot be restored if its chapter has been deleted since. Create the chapter again first.',
                'Only an admin can delete a question for good. That also removes its figures and cannot be undone.',
                'Nothing here is ever given to a student.',
            ],
        ],

        'qbank/publish.php' => [
            'Send this chapter\'s questions and figures from this computer to the live website.',
            [
                'Press Run checks first. It confirms every figure is present and counts what is new, what has changed here since it was published, what is the same, and what would be hidden.',
                'Publishing keeps the live site the same as this chapter: new questions are added, changed ones are updated in place (students\' past papers and marks stay as they were), and unchanged ones are skipped, so publishing twice is safe.',
                'A question deleted here, or moved to another chapter, is hidden on the live site, never deleted, because a student\'s paper may have used it. Bring it back from the Recycle bin and publish again to show it again.',
                'This computer\'s version wins: if a question was also edited on the live site, that edit is kept in its History there and replaced.',
                'Run checks lists questions whose answer key changed since the last publish. Future papers use the new key; papers already submitted keep their marks.',
                'A chapter that is new to the live site arrives hidden. Make it visible there from Chapters when you have looked it over.',
                'If something does not arrive, the result lists which questions and why. Publish again after fixing them.',
            ],
        ],

        // ---- results ------------------------------------------------

        'admin/dashboard.php' => [
            'Your day at a glance: today\'s classes, what is waiting for you, and how the students are doing.',
            [
                'The buttons under the greeting are the commonest jobs. Each figure below them opens the page behind it.',
                'A red box at the top is something to deal with straight away, such as the admin account still having its first password.',
                '"Waiting for you" shows each kind of waiting work with its count: doubts, tickets, leave requests and so on. Press one to open it. When nothing waits it says so.',
                '"Today" lists today\'s classes (taught, on now, not marked yet, or later), how many teachers have punched in, and tests that open or close this week.',
                'Point at a bar to see its exact number. The tests chart can also be shown as a table.',
                '"Chapters students find hard" counts only questions students chose to answer, over the last 30 days.',
                'Only what you may open is shown: a part locked for you under Control access, or switched off in the Control Panel, is left out. An admin kept to some branches sees only those branches\' students.',
                'Opening this page also closes any test whose time ran out while the student was away.',
            ],
        ],

        'admin/attempts.php' => [
            'Every test a student has taken or is taking.',
            [
                'Search by name, phone number or email, or filter by status, kind of test, course, subject, chapter, test screen and dates. Course is the course the paper was sat for; Subject keeps the papers that had questions of that subject.',
                'Click a column heading to sort by it. Click again to reverse the order.',
                'View opens the paper question by question, with what the student chose and the marks for each.',
                '"Expired" means the time ran out before the student pressed Submit. The answers saved up to then are still marked, including any the phone sent in the 30 seconds after the deadline.',
                'Deleting an attempt removes the student\'s paper and marks for good.',
            ],
        ],

        'admin/attempt_view.php' => [
            'One student\'s paper, question by question.',
            [
                'Each question shows what the student chose, the correct answer and the marks given. The running total on the right adds up to the final score.',
                'The marking rule used is shown above each section.',
                'For a one-or-more-correct question with partial marking, choosing some of the right options and no wrong one earns part marks.',
                '"View Printable Report" gives a sheet suitable for printing or saving as a PDF.',
                'The time next to a question is how long the student had it open. "Left the test screen" counts every time the page went out of view, which includes a phone call or the screen locking, so treat it as something to ask about rather than proof.',
                '"Test screen" is Modern or Exam Center. Marking is the same on both; on Exam Center a choice the student never saved was not counted.',
            ],
        ],

        'admin/reports.php' => [
            'How tests are going across all students, for the dates you choose.',
            [
                'Pick a period (Last 7, 30 or 90 days, This year) or set the dates and filters and press Show. Every figure, chart and table below then describes the same papers.',
                'The charts: tests finished each day (each week or month over a longer period), how the scores spread in tenths of the full marks, and the average score over time, with gaps where nothing was sat. Point at a bar or the line, or move to it with Tab, for its numbers; "Show as a table" lists them all.',
                'Chapters are drawn weakest first, by the share of answered questions that were right (the 12 weakest; the table under it has every chapter). With more than one subject, a card above it does the same by subject; press a subject, or choose it under Subject, to see only its papers, chapters and questions.',
                'A question most students get wrong is either hard or has the wrong answer on record. Open it to check which. "Answers chosen" shows which options they picked; the key is ticked.',
                '"Answer key worth checking" lists questions where more students chose one other option than chose the key. That is the usual sign of a wrong key, so check these first.',
                'Students are grouped by the name and phone number on their papers. A name spelled two ways appears twice. "Find a student" filters the table.',
                'Download as CSV gives every test in the period, for opening in Excel.',
                '"Test screen" narrows everything to papers sat on Modern or on Exam Center, to compare the two.',
                '"By course" (with more than one course) shows each course\'s papers, students and average in these dates, how many chapters and questions its students can practise now, and how many users hold a plan for it today. "Only this" narrows the whole page to that course; the CSV has a Course column.',
            ],
        ],

        'admin/reports.php?id' => [
            'A printable report of one test.',
            [
                'Use your browser\'s Print to print it or save it as a PDF. The menu and buttons are left out of the printout.',
                'The table at the top breaks the result down by chapter.',
            ],
        ],

        'admin/patterns.php' => [
            'Patterns are the blueprints for tests: how many questions, of which type, and what each is worth.',
            [
                'A practice pattern is used when a student practises chapters. A mock paper is a full paper the student picks from the list.',
                '"How each course is marked in practice" shows which practice pattern each course uses and why: a pattern listed under the course comes first, then an older pattern whose name matches (NEET, Main, Advanced), then that of an exam whose chapters the course offers. A course left to the fallback pattern is marked amber: give it a pattern of its own.',
                'Each card shows the questions, minutes, full marks and the marks of every section (correct / wrong), so a scheme can be checked without opening it. "Part marks" is the JEE Advanced ladder.',
                'Mock papers can be filtered by what students find now (open, upcoming, closed, hidden), by course and by name. Only patterns that are on are offered to students.',
                '"Questions" on a pattern that has been sat opens its questions as its sitters answered them.',
            ],
        ],

        'admin/paper_analysis.php' => [
            'One paper\'s questions as its sitters answered them, from its closed papers only.',
            [
                'For each question: how many sat it, the share who got it right (half for part right), the time they spent on it, and how well it tells the strongest students from the weakest (the right share of the top 27% by marks minus that of the bottom 27%).',
                'Open a question to see how often each answer was picked; the key\'s bar is green. "Key in doubt" means the strongest students mostly picked one other answer: check the key before anything else.',
                'Below ' . ItemStats::MIN_SITTERS . ' papers no doubt or level is given: the figures are too early to say.',
                'No student is named here. An admin kept to branches counts only their branches\' papers.',
            ],
        ],

        'admin/rescore.php' => [
            'Mark closed papers again after a question\'s key is put right.',
            [
                'The papers that carry the question are listed by test (a mock paper, a class test, a group test, practice, daily sets), every one ticked to begin with. Untick a test whose papers should keep their marks.',
                '"With this key" marks with the key ticked here; a new key is saved into the question too (its old version stays in History) and every later paper uses it. "Either of two answers is right" and "Bonus" apply to the ticked papers only: the question\'s key does not change.',
                'A bonus gives everyone who sat the question full marks, whether they answered it or not.',
                '"Check what changes" shows how many papers gain or lose marks and changes nothing. "Mark them again" then applies exactly that. Every changed answer keeps its old marks, and students see the change and your reason beside the question.',
                'Opened from a key challenge, marking again also answers that paper\'s challenges of this question as accepted.',
            ],
        ],

        'admin/challenges.php' => [
            'Students\' challenges of a mock paper\'s keys, sent in the hours after it closed.',
            [
                'Each card is one question of one paper: how many challenged it, why, and what they wrote. Who sent them is not shown.',
                '"Accept" opens Mark papers again on that paper. "Reject" needs a word on why the key stands; the students read it beside the question.',
                'A paper\'s results say Provisional while its window is open or a challenge waits, and Final after. Set the window as "Keys open to challenge" on the mock paper. A class test\'s challenges are answered by its teacher.',
            ],
        ],

        'admin/pattern_edit.php' => [
            'Set up one test in five steps: the paper, its sections and marks, the test screen, who may sit it and when, and the instructions.',
            [
                'Each section is a card: its name, the type of question it draws, how many, and the marks for a right, wrong and blank answer (a penalty is a negative number, such as -1). The arrows move a section; students see them in this order.',
                'Part marks: choose JEE Advanced on a one-or-more-correct section and a box opens with the three part marks (3, 2 and 1 to start with); type new numbers there when the exam changes its scheme.',
                'Minutes: give every section its own minutes (IBPS PO prelims: 20 each) and the paper is sat section by section; the line above the sections says which way it is timed. When a section\'s time is up the next opens and the last cannot be opened again; the paper\'s minutes become their total. Tick "end a section early" to let students move on before the time is up. A practice paper of another length and a group test always keep one clock.',
                'For a mock paper, "Chapters to draw from" under a section takes a fixed number of questions from chosen chapters; with none chosen it draws from every chapter of the course.',
                'Under each count is what the bank holds for that type (for the course chosen under "Listed under"). Asking for more gives a shorter paper.',
                '"This paper" on the right adds up questions, full marks and minutes as you type, and lists anything worth checking before you save. Ctrl+S saves; the page asks before you leave with changes not saved.',
                '"Listed under" ties a mock paper to one course, so a JEE paper is not offered under NEET; for a practice pattern it makes it that course\'s own. The field appears once there is more than one course.',
                'Opens, Closes and Attempts per student are optional. A test with an attempt limit asks a guest for a phone number, because attempts are counted by it.',
                '"Strict mode" (Test screen): the paper is sat in full screen. Leaving it covers the paper until the student goes back and is counted (shown beside tab switches on the paper); right-click and copying are off. Nothing is handed in for it: a call or a notification leaves full screen too, and an iPhone cannot go full screen at all.',
                '"Keys open to challenge" (a mock paper with a closing time): for that many hours after it closes, students may challenge a key from their result, which says Provisional until the window ends and every challenge is answered (Key challenges). 0 is none.',
                '"Set for batches" limits a test to the ticked batches and lists it on their students\' dashboards with the due date. Guests and other batches cannot start it.',
                'The test screen: Both lets the student choose Modern or Exam Center; "Picked first" is chosen for them unless they saved their own choice. Marking is the same on both.',
                'Changing marks affects future tests only. Papers already submitted keep their marks.',
            ],
        ],

        'admin/staff.php' => [
            'The people who can sign in.',
            [
                'An editor works in the question bank only and never sees a student\'s name, phone number or marks.',
                'An admin also sees results, reports, marking and settings.',
                'A teacher works on their own pages and sees only the students of their own batches: name, roll number and marks, never a mobile or an email. Put a teacher on a batch with Batches beside them here, or from the batch\'s own page; both are the same list. Under each teacher\'s name is what they teach, or "No batch yet". What else a teacher may do is set under Control access.',
                'Only the super admin can create or change an admin account, including its password. Admins make editors and teachers.',
                'Editors, teachers and admins sign in at the staff sign-in page. The super admin has a separate page, superadmin/login.php, and cannot sign in at the staff one.',
                'Accounts are switched off, not deleted. A disabled account cannot sign in from its very next page.',
                'The Add button at the top opens the form for a new account; Edit opens it for that account. "Suggest one" fills in a strong password: copy it and give it to them yourself. Leave the password box empty when editing to keep the current password.',
                'The list shows ten accounts a page, active ones first. Filter it by role or status, or find one by username or name.',
                'The super admin may set a limit on active editors and admins. When one is full, disable an account before adding or switching on another.',
                'Access, beside an editor, opens Control access for that one person: lock a part for them, or open one their role lacks, until a date.',
                'With branches on, tick the branches each person works at. An admin with branches ticked sees only those branches; none ticked means every branch.',
            ],
        ],

        'admin/control_access.php' => [
            'Which parts of the staff side editors and teachers may open, and, for the super admin, admins too.',
            [
                'Lock a part and it leaves that person\'s menu; its pages tell them it is locked and ask them to come to you. Nothing is deleted, and unlocking brings it straight back.',
                'For editors and admins everything is open until someone locks it, so the site works as it always did.',
                'Teachers start with their own batches\' students, doubts, attempts and reports open, and "Put students in their batches" and the question bank locked. Open those for every teacher here, or for one under One person.',
                '"—" means that role never has the part; "Teachers only" means a teacher\'s own part, which no admin holds.',
                'Locking "Question bank" locks every part of it below too (editing, deleting, import, AI and the rest).',
                'You can give editors only what you can open yourself. A switch you cannot turn on is shown greyed, with the reason.',
                'The super admin\'s Admins column is also the most editors can have: a part locked for admins is locked for editors too.',
                'One person: choose someone, set a part to Open or Locked instead of "As their role", and pick the last day if it should end. On that day it goes back to their role by itself.',
                'A feature switched off in the super admin\'s Control Panel stays off for everyone, whatever is set here.',
                'Every change is kept under Latest changes, with who made it and when.',
                'The admission form on the website: tick the batches it offers. Only an admin of every branch opens or closes it; it also needs email set up, because the applicant proves their email with a code.',
            ],
        ],

        'admin/settings.php' => [
            'What a student sees after finishing a test, how students get in, and the test screen.',
            [
                '"Show result" off means the student sees only a confirmation that the test was submitted. It also hides scores on a signed-in student\'s own page, and the "Retry" button.',
                '"Show solutions" off hides the worked solutions on the result page but still shows right and wrong.',
                'Student sign-in (shown to the super admin only): Off works as before, with a name and phone typed in. Optional lets students with a roll number sign in and keep their results together, while anyone else can still continue as a guest. Required turns guests away: visitors then make a free account (while sign-up is on) or try the demo, and an old guest\'s result link still opens that result.',
                'The institute\'s name and logo are set by the super admin under App details.',
                'The line at the top sums up what students get now and changes as you switch. A setting that cannot matter (solutions and the leaderboard while the result is hidden) says so. The bar under the settings counts what is changed but not saved; "Undo changes" puts it back. The questions offered under each exam are saved with their own button.',
                'Test screen: Modern saves every choice at once. Exam Center copies the computer-based exam, where by default only Save & Next and Mark for Review & Next save, so an unsaved choice does not count. Each test can allow one screen or both under Marking.',
                '"Questions offered under each exam": tick JEE Mains beside NEET and NEET students see every JEE Mains chapter and question as well, with nothing copied. New and corrected JEE Mains questions show there at once. A paper is still marked with the exam the student chose (its own practice pattern under Marking). NEET and BITSAT offer JEE Mains until this is changed.',
                'With more than one exam, give each mock paper its exam under Marking ("Listed under"), or it is offered under every exam.',
                'Welcome message: a new account sees a welcome window once, on its first visit to the dashboard, listing only what is switched on for them. Write a line for institute students and one for users if you like; it shows at the top of the window. Accounts already in use before this came are not shown it.',
                'Demo for visitors: choose a chapter and how many questions, and "Try the app first" appears on the homepage. A visitor sits those questions with no sign-up and nothing typed, and sees the rest of the student side locked. Nothing about them is kept; only the number of demo tests is counted. "Pick again" chooses a new set; "Take the demo questions away" stops the demo.',
            ],
        ],

        'admin/students.php' => [
            'Student accounts, for signing in with a roll number.',
            [
                'Add students one at a time, or a whole class from a CSV file with Import. "Add a student" and Edit open a window over the list: roll number, name, contact, type, batches and password. Saved, you come back to the list with your filters, and a new password is shown once at the top: give it to the student then.',
                'The window holds the account only. A student\'s details (date of birth, address, photo), documents, parents, plan and feature access are on their full page: "More" in the Edit window opens it.',
                'Search by roll number, name, phone or email, and filter by batch.',
                'The Tests number opens that student\'s attempts.',
                'Switch off stops an account signing in without losing anything. Delete removes the account but keeps its test results, under the name on each one.',
                'Accounts do nothing until Student sign-in is set to Optional or Required under Settings.',
                'Give each account the phone number or email the student used before as a guest: at sign-in, tests they sat as a guest with that number or email join their account and appear in its history.',
                'Only institute students are here: the ones you add, import or assign, with no free-plan limits and no plan needed. People who made their own account are on the Users page.',
                'A user you make an institute student (on the Users page, or Type on their Edit page) moves here with a number starting with S; give them a roll number and batch on their Edit page.',
                'With email set up, a student with an email on their account can sign in with a code and reset a forgotten password without asking you. Give two students different emails: one email shared by two accounts cannot be used to sign in.',
                'At first sign-in a student must agree to the Privacy Policy and Terms (a parent agrees for a student under 18). A student can correct their name and mobile, download their data, or delete their account from My profile; a deleted account keeps its marks under "Deleted student".',
                'The eye button opens everything about the account in a window: details, plan and payments, tests, the devices it is signed in on with their IP addresses, and its recent sign-ins. Sign out one device, or every device (for example when a password may have leaked).',
            ],
        ],

        'admin/batch_sheet.php' => [
            'One mock paper\'s results for a batch, ranked, to print or send to parents.',
            [
                'Choose the mock paper and the batch, then press Show. Only students with an account are on a sheet, since a guest has no batch.',
                'A student who sat the paper twice counts once: their first sitting, so a retake cannot lift a rank, unless you choose their best.',
                'Equal scores share a rank. Section columns are the marks from each section of the paper.',
                '"Did not sit" lists the batch\'s active students with no finished sitting of this paper.',
                '"Print or save as PDF" opens the browser\'s print window; choose "Save as PDF" there for a file. The sheet always prints light, whatever the screen theme.',
                'No phone numbers or emails are on the sheet. "Download as CSV" gives the same table for Excel.',
            ],
        ],

        'admin/guests.php' => [
            'Everyone who took a test without an account, with a way to block them or remove their details.',
            [
                'A guest is grouped by the phone number they typed, else their email, else their name. Search by any of the three.',
                'The Tests number opens their attempts.',
                'Block stops that phone number and email starting a test as a guest. A guest who typed only a name cannot be blocked. Someone blocked could still leave both boxes empty, so for a firm stop use student accounts with sign-in set to Required.',
                'Unblock, here or on the Blocked tab, lets them back in.',
                'Delete details removes the name, phone number and email from every one of their tests. The marks stay, under "Deleted guest", so ranks and reports do not change. This cannot be undone, and a block stays in place.',
            ],
        ],

        'admin/payments.php' => [
            'Every payment for a plan: who, which plan, how much, and how it ended.',
            [
                '"Not finished" is a payment a student started and left; nothing was taken, or the gateway returns it by itself.',
                'A plan starts only when the gateway\'s signature checks out on the server, from the student\'s return or the gateway\'s webhook, once, and only at the price asked.',
                'Refunds are made in the gateway\'s own dashboard; "Mark refunded" records it here. To take the plan away too, end it on the student\'s page. The Terms allow a refund only for a double charge or a plan that never started.',
                'Payment settings: choose Razorpay or PayU, paste the keys, add the webhook address shown there in the gateway\'s dashboard, and try a payment in Test mode before going Live.',
            ],
        ],

        'admin/coupons.php' => [
            'Offer codes typed at checkout, and redeem codes that give a plan for free.',
            [
                'An offer code takes a percentage or an amount off, for the plans ticked (none: all), between optional dates, a number of times in all and per student. A use counts only when the payment is made.',
                'A code that takes the whole price off starts the plan with no payment.',
                'A redeem code gives one plan once, with its own days if you set them. Codes are shown only once, when made: copy them or download the CSV then. Only a fingerprint of each is kept, so a lost code cannot be looked up; make another.',
                '"Cancel unused" stops every code of a batch that has not been used.',
                'A student who types ten wrong codes in a day must wait until the next day.',
            ],
        ],

        'admin/payment_settings.php' => [
            'Which gateway takes payments, and its keys.',
            [
                'Test mode uses the gateway\'s test keys and no real money; Live takes real payments. A Razorpay test key cannot be saved with Live, nor a live key with Test.',
                'Secrets are stored encrypted and never shown again beyond their last four characters. Leave a box empty to keep what is saved.',
                'Add the webhook address in the gateway\'s dashboard, so a plan starts (or fees paid online are recorded) even if a student closes the page before coming back.',
                'The same gateway takes institute fees once Online fees is switched on in the Control Panel; the institute bears the gateway\'s charge.',
                'Links back from the gateway use the site address set by the super admin on Sign-in & email, or this page\'s own address.',
            ],
        ],

        'admin/plans.php' => [
            'The paid plans students can buy: name, price, days, description, and a sale price with an end date.',
            [
                'What a plan includes is its column on Feature access, so its card on the student\'s Plans page always says what it really gives.',
                '"Write it better with AI" rewrites your description from your draft and what the plan includes. It only fills the box; read it and press Save.',
                'Courses it is for: tick some to make a course plan (an SSC plan for SSC CGL and SSC CHSL); tick none for every course. In a course the plan is not for, the user gets the free account\'s limits and is told why. The card says which courses.',
                'A plan does not renew by itself. Buying a plan while one runs starts the new one at once and adds the days left (the owner\'s rule). A student holds one plan at a time, so for two courses make one plan with both ticked. No refund once a plan has started; the Terms say so.',
                'A plan someone has held is switched off, not deleted, so their receipts still name it.',
                'To give a plan by hand (paid at the office, a scholarship), open the student under Students.',
                'An institute student needs no plan and is never limited by one.',
            ],
        ],

        'admin/access.php' => [
            'What each kind of student may use: a guest, a free user (made their own account), an institute student (one you assign), and each paid plan.',
            [
                'Switches are on (green) or off. For a number, ∞ means no limit and 0 switches the feature off. Tests a day counts every paper started that day, retries and notebook practice included; for a guest it counts every paper ever, by their mobile or email.',
                'Anything you change turns yellow and is counted in the bar at the bottom. Nothing is saved until you press Save; "Undo changes" puts the page back.',
                '"Only the first chapter" lets them practise the first chapter of the exam (the first under Chapters) and no other.',
                'Changes apply at once, on the server: a feature switched off cannot be reached by typing its address. A test already running carries on.',
                'For one student only (a week of mock papers, say), open them under Students: their page has their own feature access, with an end date.',
                '"Devices signed in at once" (2 unless changed): signing in on one more device asks the student which device to sign out; nothing is signed out until they choose. A device unused for 30 days frees its place by itself.',
                'The AI number cannot go above the site\'s own daily limit set by the super admin.',
                'Study notes: on for institute students and every plan, off for free users and guests, until you change it. Students see notes only while the super admin has them switched on.',
                'Recorded lectures for every student: on for institute students, off for free users, guests and every plan, until you change it. Tick a plan\'s column to give its holders the lectures not put up for one batch. A batch\'s lectures always stay for its students.',
            ],
        ],

        'admin/users.php' => [
            'People who made their own account, by signing up or with Google.',
            [
                'A user lives on the free limits or a paid plan (Feature access and Plans). The Plan column shows the plan running now, the courses it is for, and when it ends; Free means none. "Plan is for" finds users whose plan covers a course.',
                'Make institute student turns a user into a student: no free-plan limits, no plan needed, and they move to the Students list. Their tests, notebook and plans so far stay. Give them a roll number and batch on their Edit page.',
                'Edit opens a window over the list: name, contact, type, batches and password. Saved, you come back to this list with your filters, and a new password is shown once at the top. "More" in the window opens their full page (details, documents, parents, plan, access).',
                'A user signs in with their email, an email code or Google. They are never shown a roll number.',
                'The Tests number opens their attempts; "today" is what counts against the free daily limit (the daily revision set is not counted).',
                'Switch off stops an account signing in without losing anything. Delete removes the account but keeps its test results.',
                'The eye button opens everything about the account in a window: details, plan and payments, tests, the devices it is signed in on with their IP addresses, and its recent sign-ins. Sign out one device, or every device (for example when a password may have leaked).',
            ],
        ],

        'admin/group_tests.php' => [
            'Tests your institute students sit together at one time, and the ones students make for their friends.',
            [
                'Make one here: name, exam, chapters (none ticked is every chapter), level, how many questions and when it starts. Its questions are picked at once, so you can check them before anyone sees them.',
                'A new test is a draft: no student sees it until you invite students and press Send on its page.',
                'Everyone gets the same questions, each in their own order, and every paper ends at the same time; a student who starts late has less time.',
                'Students get an email with the link when you send it, and reminders 30 and 15 minutes before. The questions open at the start time, not before.',
                'Tests students made are listed too, for you to look at; only the student who made one can change it.',
                'The list puts live and upcoming tests first. Filter it by Live, Upcoming, Drafts, Over or Cancelled, or find a test by its name, chapters or who made it. A draft\'s button is "Check and send".',
            ],
        ],

        'admin/group_test.php' => [
            'One group test: its questions with answers, who is invited, and the results once it is over.',
            [
                'Swap replaces a question with another from the same chapter, kind and level. Changes are possible until the start.',
                'Invite institute students by batch or by name. Only institute students can be invited; users who made their own account join their friends\' tests instead.',
                'Send emails every invited student the link. Students added after sending get the email when you save.',
                'Changing the time emails the invited students the new time. Cancel stops the test for everyone.',
                'Results show each student\'s score once the test is over, best first, with a link to their answers.',
            ],
        ],

        'admin/student_edit.php' => [
            'One student account.',
            [
                'The roll number is what the student types to sign in. Letters and digits are kept in capitals, so jee27-1 and JEE27-1 are the same.',
                'A new password is shown once, at the top of the page after saving. Give it to the student then; it cannot be looked up later.',
                'A forgotten password is replaced, not recovered: choose "Make a new password for me" and save.',
                'Recent tests at the bottom open the full paper, as from Attempts.',
                'Feature access for this student: tick a feature to give this student their own value, apart from their type, until a date or until you change it. Untick to go back to what their type gives.',
                'Type: an "Institute student" is one you assign, with no free-plan limits and no plan needed; a "User" made their own account and has the free limits or a paid plan. Accounts you add or import are institute students. When someone who signed up joins a course, set them to Institute student; their tests and notebook stay. They stay one until you change it back.',
                'Details: date of birth, gender, address, school and class, admission number and date, emergency contact and photo, saved with their own button. Leave the admission number empty and give an admission date: one is made (its start is under Settings). Never type an Aadhaar or other identity number anywhere.',
                'Teachers of the student\'s batches see the photo and nothing else of the details. The student corrects their own address, school and class on their Profile.',
                'Opening this page is noted for the super admin (who opened which student\'s record, and when).',
                'Parents and guardians: one you add here sees the student at once. One the student named (at sign-up, or on their Profile) shows "Waiting" until that parent signs in and confirms; adding the same email here confirms it for them.',
                'Documents: add a marksheet, birth or transfer certificate, a photo ID (as a picture) or another document as a PDF or picture, mark it checked against the original, or delete it. The student and their parents can open them, not change them. Each step is in Staff activity.',
            ],
        ],

        'admin/batch_promote.php' => [
            'A new year: move a batch\'s students on to the next batch.',
            [
                'Choose the batch they are in, then the batch they go to, or a new one made here on the same course and branch (give its name, session and days).',
                'Tick the students to move, or none for everyone. They join the new batch and leave the old one today; those not moved stay.',
                'Switch the old batch off afterwards, when everyone has moved. Attendance, marks, fees and report cards of the old batch stay as they are.',
                'Fees are not moved: apply the new batch\'s fee structure under Fees. Put its teachers and timetable in place too. Every move is listed below and in Staff activity.',
            ],
        ],

        'admin/id_cards.php' => [
            'ID cards for a batch, eight to an A4 page.',
            [
                'Choose the batch and the last day the cards hold (the batch\'s end, or a year from now, unless you change it). Tick some students, or none for everyone.',
                'Open the cards to print: each shows the photo (or initials), name, roll and admission number, batch, course, the last day and the emergency number from the student\'s details, with your logo and contact number.',
                'Print or save as PDF from the browser: choose A4 and 100% scale so each card is the size of a bank card. Every print is in Staff activity.',
            ],
        ],

        'admin/student_import.php' => [
            'Add a class list from a CSV file.',
            [
                'The first row must be headings. roll_no and name are needed; phone, email, batch and password are optional.',
                'A roll number that already has an account is skipped, never changed, so importing the same file twice does no harm.',
                'A batch named in the file is created if it does not exist yet.',
                'Where the password is left empty, one is made. They are listed once, after the import; use "Download passwords" before leaving the page.',
                'Details may come too (dob, gender, address, school, class, admission_no, admitted_on and the emergency contact); a row with a wrong detail is skipped whole, so fix it and import that row again.',
            ],
        ],

        'admin/batches.php' => [
            'The classes students sit in. Teachers set homework for them; timetables and attendance will hang on them too.',
            [
                'Give a batch a name, and if you like its course, session (2026-27) and dates. The note is for staff only. With branches on, choose the branch it meets at.',
                'A student can be in several batches, a regular one and a crash course say. Students opens the list of who is in a batch, where you add and take out students.',
                'A batch receives notices and can be the only group allowed to take a test ("Set for batches" on the pattern screen). A student in any of the ticked batches may take it. Marking never depends on it.',
                'Teachers shows who teaches each batch and the subject; "No teacher" (amber) opens the batch\'s page to add one, and "No teacher for Chemistry" names a subject of the batch\'s course nobody teaches. The tab No teacher lists the active batches nobody teaches.',
                'Switch an old batch off rather than deleting it: it leaves the pickers and its record stays.',
                'Deleting a batch keeps its students. A student whose main batch it was moves to another of theirs, or to none.',
                'With the AI helpers on, "AI summary" reads the batch\'s last 60 days of results and writes a short note on weak chapters. Only numbers are sent, never names.',
            ],
        ],

        'admin/batch_students.php' => [
            'Who is in this batch.',
            [
                'Tick students on the left and "Take out of the batch" to remove them. Their accounts, results and other batches are kept, and the record that they were in it stays.',
                'On the right, find institute students by name or roll number, tick them and "Add to the batch". Or paste roll numbers, one per line or separated by commas; any not found are named.',
                'A student\'s first batch is their main one (shown in lists). "Main batch elsewhere" means this is an extra batch for them.',
                'A student\'s batches can also be ticked on their own Edit page.',
                'Teachers, at the top: choose a teacher and the subject they teach here, or "Every subject". They then see this batch\'s students (name, roll number and marks, never a mobile or an email). A teacher can be on several batches, and on one batch for several subjects.',
                'For a substitute, give From and Until: the batch is theirs only on those days, and no longer once the last day has passed.',
                'An amber line names any subject of the batch\'s course that nobody here teaches. The same list is on the Staff page, under Batches beside each teacher.',
                '"I will teach this batch" puts you on it as its teacher, for a subject or every subject. "Teacher panel" then appears in the top bar: the teacher\'s pages for your batches (classes, attendance, homework, class tests, DPPs), with "Admin panel" to come back; the dashboard and this page also have a button to it. Teaching some subjects, the button offers the others. The super admin can lock this under Control access.',
                'When a teacher comes, Hand over beside your name gives them your place: the batch and its classes still to come move to them; classes already taught keep who taught them.',
            ],
        ],

        'teacher/index.php' => [
            'Your day at a glance: today\'s classes, what waits for you, your batches and your students\' latest papers.',
            [
                'Today\'s classes are at the top, in time order, with where each one stands: Later, In 10 min, On now, Taught, Not marked, Cancelled or Holiday. They change by themselves as the minutes pass.',
                'Start class and End class punch the class from here, the same as on Punch in / out; the button shows from half an hour before the class. Mark taught opens the class on My classes, and saving brings you back here.',
                '@admin You see this panel because you teach a batch: "Admin panel" in the top bar takes you back. It shows only the batches you teach.',
                'The top bar of every page shows your class on now, or your next one today. Press it to come back to this list.',
                'Waiting for you counts what needs you: doubts, homework and written answers to check, results to publish, unread messages, classes not marked and more. Press one to open it.',
                'The admin puts you on your batches and says which subject you teach in each. Open a card to see its students. Each batch has its own colour, on its card and down the edge of its classes, so you can tell at a glance which batch a class is.',
                'You see each student\'s name, roll number and marks. Never a mobile number or an email.',
                'Latest papers lists your students\' five newest finished tests; See all lists every one. Open a paper to go through it question by question.',
                'Needs a look lists the first of your students at risk: attendance low, marks low or falling, no test lately, or homework not handed in, by the limits the admin sets. See all opens the whole list.',
                'Anything else, such as the question bank, opens in your menu only when the admin gives it to you under Control access.',
            ],
        ],

        'teacher/at_risk.php' => [
            'Your students who need a look, each with the reasons.',
            [
                'A student is listed for attendance below the limit, an average of their last papers below the limit, marks fallen against the three papers before, no test for some days, or homework not handed in.',
                'The admin sets the limits for the whole institute. A student new to your batches is not held to "no test" in their first days.',
                'Only the students of your own batches show, by name and roll number. Fees are never shown here.',
                'Open a student to see their papers and weak chapters, or write them a note.',
            ],
        ],

        'teacher/my_feedback.php' => [
            'What students and parents said about your teaching in feedback surveys.',
            [
                'Each survey that rated you shows how many answered. Your average and how many gave each number show once five have answered, so that no one answer can be told apart.',
                'Nobody, you included, sees who gave which rating. Written answers go to the admin only.',
            ],
        ],

        'teacher/batch.php' => [
            'The students of one of your batches.',
            [
                'Tests and average count finished papers of the last 180 days; open a name for the student\'s progress.',
                'Batch report shows the weakest chapters and the questions most often got wrong, with a CSV to download.',
                'If the admin has given you "Put students in their batches", add institute students by roll number and take students out here. A student taken out keeps their account and results.',
            ],
        ],

        'teacher/student.php' => [
            'One of your students: their papers, marks and weakest chapters.',
            [
                'The bars are the last papers, as a percent of each paper\'s marks, oldest on the left.',
                'Weakest chapters count the last 180 days; a chapter shows once they have answered three of its questions.',
                'Open a paper to see each answer, the key, the time taken and how sure they were.',
                'Weakest chapters count only the subjects you teach them.',
                'Your notes: write what you see in this student. The admin reads every note; the student sees a note only if you tick the box, and then as from their teacher. Only you can delete your own notes.',
            ],
        ],

        'teacher/papers.php' => [
            'Every finished paper of your students, newest first.',
            [
                'Twenty-five a page. Open a name for the student, or a paper to go through it question by question.',
            ],
        ],

        'teacher/leave.php' => [
            'Ask for leave and see the answer.',
            [
                'Choose the kind, the first and last day (one day: leave the last empty) and give a reason. Half a day is for a single day.',
                'The admin approves or refuses it, and puts a substitute on each of your classes in those days; the substitute sees them under My classes.',
                'Withdraw a request still waiting, or an approved leave that has not begun. After that, ask the admin.',
                'Approved days show on My hours and in the admin\'s monthly sheet.',
            ],
        ],

        'teacher/questions.php' => [
            'Your own questions, for your class tests only.',
            [
                'Questions you write here stay in your pool: they never go into the question bank, practice papers, mock papers, the daily set or another teacher\'s tests.',
                'Filter by chapter or kind, or search the words. "Used" counts the sent tests that hold the question.',
                'Changing or deleting a question never changes a test already sent: a sent paper keeps its own copy.',
            ],
        ],

        'teacher/question_edit.php' => [
            'Write one question for your pool.',
            [
                'The Live preview beside the form shows the question as a student sees it, and changes as you type. Tick "Show the answer and solution" to see the right option in green. On a phone, press Preview in the bar at the foot.',
                'Write maths between dollar signs, for example $\\frac{1}{2}mv^2$. Maths that cannot be drawn shows in red in the preview.',
                'Options (a) to (d) must all be filled; saving with one empty takes you to it. Single correct: tick one option. One or more correct: tick every correct option. Numerical: give the answer and, if you like, how far off still counts (tolerance).',
                'Written answer: give the marks it is worth and a model answer. Students type the answer or add photos of their working, and you mark it by hand after the test.',
                'When the four choices are drawn in the figure, labelled (a) to (d), tick "The choices are inside the figure" and add the figure; the option boxes may then stay empty.',
                'Chapters are those of the subjects you teach.',
            ],
        ],

        'admin/tutors.php' => [
            'Teacher users: teachers outside the institute who buy the paper builder and content.',
            [
                'They sign up and sign in at tutor/ with a code sent to their email; there is no password. They never see a student, a mark or a phone number.',
                'Close an account with a note saying why: they are out at once and cannot sign in. Open it again any time. Each change is in Staff activity.',
                'The whole feature is off until it is switched on in the Control Panel (Teacher users).',
                'Paper builder: give a teacher access until a day on their row, with papers a month and questions a paper of their own (empty: the usual limits below). When access ends they cannot start papers, add questions or print: printing a paper, its Set B and its answer key comes with access (the usual limits set how many days it still prints after). Their papers are kept, to print again on renewing. Prints made on the free trial carry a "Free trial" mark on every page.',
                'Free plan: a teacher with no access may still make papers, the number a month set under the usual limits (1 to start; 0 switches it off). They see them only inside their panel, with their name and email across the page; there is no download, and a print or PDF shows only "NOT TO BE SOLD".',
                'Devices: a teacher may be signed in on the number of devices set under the usual limits (2 to start); signing in on one more asks them which to sign out. Each sign-in\'s IP address and device are kept for the days the Privacy Policy names. "Devices & sign-ins" on a teacher\'s row shows them, and signs a device or all of them out (each in Staff activity).',
                'A teacher is reminded three days before their access ends, on their Home page and by email, and again the day after it ended (the email waits until the site address is saved on Sign-in & email).',
                'Chapters teachers may use: tick only chapters whose questions are wholly the institute\'s own. Teachers see nothing of the others. Their printed papers carry their own institute and logo and a line naming them as licensee.',
                '"Open all" and "Close all" tick or untick every chapter of a course, or of a subject chosen above the list, and save at once (ticks you changed and did not save are kept).',
                'Exam patterns teachers may start from: a teacher picks one and ticks chapters, and gets a paper with its sections, kinds of question, counts and marks, filled at random from those chapters. They are your active practice and mock patterns; paragraph and written sections are left out. Until you save this list, every one is offered.',
            ],
        ],

        'admin/tutor_products.php' => [
            'Teacher products: what teacher users buy, and their purchases.',
            [
                'A product is days of the paper builder with papers a month, questions a paper and, if you tick any, only those chapters (none ticked: every chapter open to teachers). Its card shows exactly these numbers.',
                'Teachers pay through the same gateway as students\' plans (Payment settings). A product starts only when the gateway confirms the money, and a receipt is emailed.',
                'Buying the same product again adds its days after the one held. Different products run together: papers a month are added up, questions a paper are the largest, chapters are all of them.',
                'Give a product by hand for money taken at the office or a trial, with a note; End stops a purchase today. Both are in Staff activity. A refund itself is made in the gateway\'s dashboard.',
                'Free trial on sign-up: choose a product and every new teacher account starts with it free, once; their purchases call it "Free trial". Make a product just for the trial and keep it off sale. An account deleted and made again with the same email gets it again.',
                'A product someone bought cannot be deleted; take it off sale. The super admin\'s own access on Teacher users, with its own limits, still works beside products and wins where it sets a limit.',
                'Study notes: tick it in a product and its buyers read the notes open to everyone (never a batch\'s), in the sections ticked or all of them, on the site with their name and email across each page. Downloads only where a note allows them.',
                'Offer codes for products are made here and are separate from the admin\'s plan codes: a percentage or rupees off, for chosen products or all, between dates, uses in all and per teacher. A use counts once the money is paid; a code that takes off the whole price starts the product at once. They work while "Offer and redeem codes" is on in the Control Panel.',
                'Teachers can also sign in with Google once the Google keys are saved (Sign-in & email). Their teacher account stays apart from any student account with the same email.',
            ],
        ],

        'qbank/verify.php' => [
            'Checking questions: one person writes, another checks.',
            [
                'One question at a time, with its key and solution. Verified passes it; Send back needs a note saying what is wrong, which its writer sees in the list, the editor and their bell; Skip leaves it for later.',
                'A question you changed last is never offered to you, so nobody checks their own work. Any later change to what a student sees (text, options, key, solution, pictures) takes the verification off, and it comes back here.',
                'With "Only checked questions in papers" on (admin Settings), students\' papers draw verified questions only. It is off until the admin turns it on.',
            ],
        ],

        'qbank/topic_tagging.php' => [
            'Putting the questions of a chapter on its topics.',
            [
                'Choose a chapter: its questions with no topic yet come up twenty at a time. Choose each one\'s topic and press Save; those left without a topic come up again.',
                'Suggest with AI fills in the topics for the twenty shown. Check them: nothing is saved until you press Save.',
                'A chapter needs its topics first (Topics). A topic on questions lets results and reports say which topic is weak.',
                'Many questions at once: filter the Questions list by chapter and "No topic yet", tick them and choose "Set the topic".',
            ],
        ],

        'admin/report_cards.php' => [
            'Report cards: one term of one batch at a time.',
            [
                'Add a term with its batch and its first and last day. The cards are worked out from what the app already holds in those days: published class tests and offline tests, attendance in the batch\'s classes and homework.',
                'Teachers of the batch write their remark on each card; you can too. Publish when the cards are ready: each student and their parents can then open and print their own.',
                'An admin kept to some branches sees and adds terms for those branches\' batches only.',
                '"Grades on the cards" (an admin of every branch): off, the CBSE nine-point scale, A to F, or your own ("A+ 95, A 85, B 70, C 50, D 0"). One scale for every batch; each subject and the whole term get the grade their share earns, worked out when a card is shown, so published cards follow a change.',
            ],
        ],

        'admin/report_card.php' => [
            'One term: every student\'s card at a glance.',
            [
                'Marks are the share of the tests each student sat; an absence or a test not sat is shown on the card but not counted. Rank is on that share, in the batch.',
                'Write the remarks and Save remarks; an emptied box removes a remark. Remarks can still be changed after publishing.',
                'A mark that looks wrong is corrected where it was entered (the class test or the offline test); the card follows at once.',
                'Print every card prints the whole batch, one card a page. Publish the cards to let students and parents see them; until then the term can be changed or deleted.',
            ],
        ],

        'teacher/report_cards.php' => [
            'Report cards of your batches.',
            [
                'The admin adds a term for a batch. Open it to see each student\'s term and write your remark on their card.',
            ],
        ],

        'teacher/report_card.php' => [
            'One term: every student\'s card at a glance, and your remarks.',
            [
                'Marks are the share of the tests each student sat; rank is on that share, in the batch. Attendance and homework are from the term\'s days.',
                'Write a remark for each student and Save remarks. Students and parents see it once the admin publishes the cards, without your name, as "Teacher\'s remark".',
            ],
        ],

        'qbank/mock_papers.php' => [
            'Upload a full mock test from an Excel or CSV file, for one course (NEET, JEE Mains, JEE Advanced, BITSAT...).',
            [
                'Choose the course, give the paper a name and time, pick the subject of the file and read it. The next page shows every question, with the Topic it is filed under.',
                'The paper is fixed: every student gets the same questions in the file\'s order. Its questions belong to it alone and never join the question bank, practice or another paper, even if the same file is uploaded again.',
                'A paper is a draft until you publish it on its page. Then students of its course see it under their mock tests, with its subjects as badges.',
                'The file has the same columns as Bulk upload\'s Excel import (open "The file\'s format" under the file box).',
            ],
        ],

        'qbank/mock_preview.php' => [
            'Check a mock test file before it goes on the paper. Nothing is saved until you press Save.',
            [
                'Each question is filed under its Topic as written in the file: a chapter of that name if the course has one, else one made with that name, hidden from practice, which only names the questions on results. A question with no Topic goes under "<subject> (no topic)".',
                'A question marked in red has a problem (a missing figure, no answer, an empty option). The paper keeps the file\'s numbering, so put it right with the AI check, or in the file and read it again.',
                'Check with AI on a card (or Check all with AI at the top) looks at the question\'s text, maths, figure and answer. Nothing changes until you press a button under it: Use the fix (formatting and LaTeX), Use the rewrite (read it first), Draw a new figure then Use this figure, or Use the AI\'s answer as the key. Each check and each drawing uses one of the day\'s AI checks; shown only while the AI checker is on.',
                'Cancel throws the file away. Save puts every question on the paper in one go.',
            ],
        ],

        'qbank/mock_paper.php' => [
            'One uploaded mock test: its details, marking, files and questions.',
            [
                'Publish puts it on the students\' list for its course; "Take off the students\' list" hides it again, and a paper already started can still be finished.',
                'Add another file to add a subject (Chemistry, Maths): each file adds its own sections after the ones before.',
                'Questions, files and marking change only until a student starts the paper. The name, times and attempts can change at any time.',
                'Edit opens a question in the editor; it goes back to this page after Save. A mistake in the key after students sat it is put right by an admin under Mark again.',
                'Delete works only while nobody has started it.',
            ],
        ],

        'qbank/print_papers.php' => [
            'Papers to print: a DPP, a practice paper or a test paper made from the bank.',
            [
                'Start a paper with its kind, title, time and the name printed at its top, then add its questions.',
                'Print opens the paper laid out on A4 in two columns. In the print window choose "Save as PDF" for a file to send or share.',
                'Admins see every paper; editors and teachers see their own.',
            ],
        ],

        'qbank/print_paper.php' => [
            'One paper to print: its questions, sections and marks.',
            [
                'Add questions at random from a chapter (kind, level, how many), or choose them from the bank by ticking. A question already on the paper is not added twice.',
                'Questions a group test still to come has fixed are not offered, so a printed paper never gives a coming test away.',
                'A passage goes on whole: choose a chapter under "Choose questions", then "Add a passage with its questions". The passage prints once, above its questions; Set B moves them together and keeps their order.',
                'Give questions a section (Section A, Physics) and marks; the same section prints under one heading. Move questions up and down to set the order.',
                'Set B prints the questions of each section and the options in another order, the same every time; its answer key follows. Options drawn inside a figure are never moved.',
                'Answer key and solutions prints the key of the set, then each worked solution.',
            ],
        ],

        'teacher/print_papers.php' => [
            'Papers to print for your classes, from the bank and your own questions.',
            [
                'Start a paper with its kind, title, time and the name printed at its top, then add its questions.',
                'Print opens the paper laid out on A4 in two columns. In the print window choose "Save as PDF" for a file to send or share.',
            ],
        ],

        'teacher/print_paper.php' => [
            'One paper to print: its questions, sections and marks.',
            [
                'Bank questions come from chapters of the subjects you teach: at random (kind, level, how many) or ticked by hand. Your own questions are added from your pool, written answers too, with space left on the paper to write.',
                'Give questions a section and marks; the same section prints under one heading. Move questions up and down to set the order.',
                'Set B prints the questions of each section and the options in another order, the same every time; its answer key follows.',
                'A passage from the bank goes on whole (choose a chapter, then "Add a passage with its questions"); it prints once above its questions, and Set B keeps them together.',
            ],
        ],

        'teacher/offline_tests.php' => [
            'Tests sat on paper in the classroom, whose marks you type here.',
            [
                'Add a test: the batch, a title, the day it was held and what it was out of (and the subject, when there is more than one to choose). Then type the marks; students and parents see nothing until the results are published.',
                'Average and "Marks typed" count only the students with marks or "absent".',
            ],
        ],

        'teacher/offline_test.php' => [
            'One offline test: type the marks, then publish them.',
            [
                'Type each student\'s marks, or tick Absent, and a remark if you like, then Save marks. A row left empty is not saved, so the sheet can be filled in more than one go.',
                'A list from a spreadsheet works too: one student a line, roll number, marks (AB for absent), remark. Nothing is saved while any line is wrong; the lines to correct are shown.',
                'Publish results when the marks are in. Each student then sees their marks, rank among those who sat it, the class average and the remark, and so do their parents. Marks can still be corrected after publishing; students see the change at once.',
                'Until it is published, whoever added the test (or an admin) can change its title, day and marks, or delete it.',
            ],
        ],

        'admin/offline_tests.php' => [
            'Tests sat on paper in the classroom, whose marks you type here.',
            [
                'Add a test: the batch, a title, the day it was held and what it was out of (and the subject, when there is more than one to choose). Then type the marks; students and parents see nothing until the results are published.',
                'Average and "Marks typed" count only the students with marks or "absent".',
                'An admin kept to some branches sees and adds tests for those branches\' batches only.',
            ],
        ],

        'admin/offline_test.php' => [
            'One offline test: type the marks, then publish them.',
            [
                'Type each student\'s marks, or tick Absent, and a remark if you like, then Save marks. A row left empty is not saved, so the sheet can be filled in more than one go.',
                'A list from a spreadsheet works too: one student a line, roll number, marks (AB for absent), remark. Nothing is saved while any line is wrong; the lines to correct are shown.',
                'Publish results when the marks are in. Each student then sees their marks, rank among those who sat it, the class average and the remark, and so do their parents. Marks can still be corrected after publishing; students see the change at once.',
                'Until it is published, whoever added the test (or an admin) can change its title, day and marks, or delete it.',
            ],
        ],

        'teacher/tests.php' => [
            'Class tests for your batches.',
            [
                'New test: give it a title, the batches, when it opens and closes, the minutes for the paper and the marking for each kind of question. It starts as a draft that no student sees.',
                'Open a test to build its paper from your questions and from the bank, then Send. Students of those batches see it under Class tests and may sit it once while it is open.',
                'A student who starts late gets the paper\'s time or until the close, whichever is less.',
                'Only some students: tick the students it is for (each in a ticked batch); nothing ticked means everyone in the batches. Others neither see it nor have it on their report card.',
                'The students it is for are emailed when it is sent and, if they have not started it, a day before it closes.',
            ],
        ],

        'teacher/dpp.php' => [
            'DPPs (daily practice problems) for your batches.',
            [
                'Write with the AI: choose the batches, the chapter (a topic if you like), the level, how many questions and of which kinds. Tell the AI what you taught in your own words, or add photos or a PDF of your notes (up to five pages). Nothing goes to students yet.',
                'The AI writes the questions with their answers and solutions, and a second AI solves each one without the answer. Where it gets another answer the question is marked "Check this": read it before you keep it.',
                'Read every question. Change it, remove it, or ask for a new one in its place. Then Make the DPP: the questions go to your own questions (marked AI), never the question bank, and the DPP waits as a draft.',
                'Make one yourself: a DPP from your own questions and the bank, without the AI.',
                'Pictures of your notes are read once and deleted; a draft not made into a DPP is deleted after two weeks.',
            ],
        ],

        'teacher/dpp_draft.php' => [
            'The questions the AI wrote, waiting for you.',
            [
                'Keep this page open while the AI writes and checks: it goes one step at a time and shows how far it has got.',
                '"Agrees" means the second AI got the same answer. "Check this" means it got another answer or found a problem: read the question and the solution, and change the answer if it is wrong.',
                'Change opens a question to edit its words, options, answer, solution and level. New one asks the AI for another question of the same kind and level. Remove takes it out.',
                'Make the DPP when you are happy. You then set when it opens and closes and send it.',
            ],
        ],

        'teacher/dpp_paper.php' => [
            'One DPP: its questions, then who has done it.',
            [
                'While it is a draft, add questions from your own or at random from the bank, remove any, and change its title, times and marking under Change details. Minutes 0 means no time limit: a student works on it until it closes.',
                'Send gives it to the batches. A student sees it under DPP and does it once while it is open; their marks, answers and solutions show the moment they hand it in. Nothing waits for publishing.',
                'Print gives the paper for the classroom or a PDF (the browser\'s Save as PDF), with the answers and solutions on a page of their own if you tick it.',
                'A DPP is practice: it is not on report cards and gives no first-place badge.',
            ],
        ],

        'teacher/test.php' => [
            'One class test: its paper, and then its results.',
            [
                'While it is a draft, add questions from your pool (tick and Add) or at random from the bank (chapter, kind, level, a topic of the chapter, how many), and remove any. Shuffle gives each student the questions of each kind in their own order.',
                'Send fixes the paper. Until the test opens you may still change its title, instructions and times; a sent test nobody has started may be cancelled.',
                'Results: who has sat it, marks and rank. Students see nothing of their marks until you press Publish results, which you can do once the test has closed and every written answer has its marks. Each student is then emailed their result.',
                'A paper with written questions is sat on the Modern screen. Check written answers opens them one question at a time.',
                'Open a student\'s paper to go through it question by question.',
                '"Question by question" shows, from the papers handed in, how many got each question right, the time spent and how often each answer was picked. A key most of the strongest students answered against is marked: check it.',
                '"Key…" beside a question corrects its key and marks this test\'s papers again, before or after publishing; students see the change and your reason. "Keys open to challenge" lets students challenge a key for that many hours after you publish; challenges wait under "Keys challenged by students".',
            ],
        ],

        'teacher/test_key.php' => [
            'One question of your class test: correct its key, or answer the students who challenged it.',
            [
                '"With this key" marks this test\'s papers with the key you tick, and saves it into the test and your own question too. "Either of two answers is right" and "Bonus" (full marks to everyone who sat it) apply to this test\'s papers only.',
                '"Check what changes" shows how many papers gain or lose marks; "Mark them again" applies it. Every change is kept and shown to the student with your reason.',
                'Challenges: marking again accepts them; "Reject" needs a word on why the key stands, which the students read. Who challenged is not shown.',
            ],
        ],

        'teacher/test_check.php' => [
            'Mark the written answers of a class test.',
            [
                'Choose a question at the top; each student\'s answer is below it, typed text and photos (open a photo to see it full size). Those waiting come first.',
                'Type the marks, from 0 to what the question is worth, and if you like a word for the student. Save marks saves every answer with marks typed in; a blank box is left as it is.',
                'Marks can be changed any time. The paper\'s score is added up again at once. Students see the marks and your word, as "From your teacher", once the results are published.',
            ],
        ],

        'admin/teacher_test_check.php' => [
            'Mark the written answers of a teacher\'s class test.',
            [
                'The same page the teacher uses, for when the teacher cannot. Who gave the marks is kept.',
            ],
        ],

        'admin/fee_structures.php' => [
            'A batch\'s fees: title, total and instalments.',
            [
                'Make one for a batch, with its instalments and due dates (they must add up to the total). Apply to the batch gives every student now in it an account; a student who joins later gets it the next time you press Apply.',
                'Changing a structure changes no account already made. A student\'s own account (discount, a different amount) is changed on their fee page.',
                'Late fee (optional): a fixed sum on each instalment still unpaid a number of days after its due date, once per instalment, up to a most per account. It is added every morning and copied to each account made from the structure.',
            ],
        ],

        'admin/payroll.php' => [
            'Staff salaries.',
            [
                'How each is paid: a profile from a day on, a fixed sum each month, by teaching hours or by classes taught (the classes they marked taught, a substitute\'s included), with fixed allowances and deductions, and whether unpaid leave is cut. A later profile replaces it from its day.',
                'Work out a month: a draft slip for everyone with a profile, from their hours and approved unpaid leave. Add a bonus or an advance recovered with a note, and work it out again if hours or leave change.',
                'Make it final (an admin of every branch): the figures lock. Mark each slip paid with the day and reference; it goes on the income and expense book under Salaries.',
                'Salaries are personal: this part is shut for admins until the super admin opens it under Control access. Each staff member sees only their own final slips. PF, ESI, TDS and professional tax are not worked out here.',
            ],
        ],
        'admin/ledger.php' => [
            'The institute\'s income and expense book.',
            [
                'Enter money spent (rent, bills, stationery) or received outside fees and plans (books sold), under a head, with how it was paid, to or from whom, and a photo or PDF of the bill.',
                'An entry cannot be changed. If one is wrong, Cancel it with a reason (it stays, struck out, and is left out of the sums) and enter it again. Both are in Staff activity.',
                'Month\'s statement: fees received (less reversals) and, for an admin of every branch, plans and teachers\' products sold, are read where they are kept; other income and expenses come from the book. With last month beside it, and a CSV.',
                'Heads: add, rename or switch off. An admin kept to some branches sees and enters only those branches\' money.',
            ],
        ],
        'admin/fees.php' => [
            'Every student\'s fees, and the money received.',
            [
                'Students\' accounts: what is to be paid, paid, left and overdue, by batch or state, with a CSV. Open one to record money.',
                'Money received: every receipt between two days (the day book), by method, with a CSV. A reversal shows as a minus amount.',
                'Paid online: fees students and parents paid through the gateway (while Online fees is on in the Control Panel). Each is recorded with the next receipt number only after the payment company confirms it, and the receipt goes by email. If a payment came in but did not reach the account, press Put on the account. After refunding one in the payment company\'s dashboard, press Refunded with its reference: the receipt is reversed.',
                'An account that received more than it owes (an online payment and cash at the office for the same instalment) is listed at the top of Paid online, to return.',
                'Students and their parents get an email ' . Fees::REMIND_BEFORE_DAYS . ' days before an instalment is due and the day after, while it is unpaid.',
            ],
        ],

        'admin/fee_student.php' => [
            'One student\'s fees: instalments, payments and receipts.',
            [
                'Record money received: amount, how (cash, UPI, cheque, bank, card), the reference for anything but cash, and the day. It fills the instalments in due-date order and makes a numbered receipt to print.',
                'A payment is never changed or deleted. If one was wrong, Reverse it with a reason: a credit note with its own number undoes it, and both stay on the record. Then record it again correctly.',
                'A discount (scholarship, sibling) needs a reason and comes off the last instalments first. Close an account when nothing more is to be asked for; an account with no payment made by mistake can be deleted.',
                'Late fees are added every morning by the account\'s rule (open "Late fee" under the account to change it). One is never deleted: Waive it with a reason, and both entries stay. Payments fill instalments and late fees together, in date order.',
                'Every change is kept in the staff activity log.',
            ],
        ],

        'admin/lectures.php' => [
            'Recorded lectures for your batches, and teachers\' lectures to approve.',
            [
                'Paste an unlisted YouTube link, or a video\'s id on Bunny Stream or VdoCipher once the super admin has set them up under Integrations. Choose the batch, or every student: then who sees it is the "Recorded lectures for every student" line on Feature access (institute students, and a plan you tick there).',
                'A teacher\'s lecture waits at the top until you approve it or send it back with what should change. Open its title to watch it first. A teacher you trust can publish without review (Control access, "Publish lectures without review").',
                'Students of the batch see it under Lectures, with their name and roll number laid over the player. A Bunny link runs out after two hours; VdoCipher draws the name on the video itself and blocks downloading. Nothing stops a screen recording, but a copy shows whose it was.',
                '"Students" counts who opened each lecture and who watched it: 90% of it played, skipping ahead not counted. VdoCipher\'s player does not say how much was played, so there only opening is counted.',
                'A Zoom class\'s recording adds itself here when Zoom and Bunny Stream are both set up.',
                'Deleting a lecture here leaves the video on its host.',
            ],
        ],

        'admin/lecture.php' => [
            'One lecture: watch it, approve it, and see who of the batch watched.',
            [
                'A teacher\'s lecture waiting for review can be approved or sent back here. Sending back needs a few words on what should change; the teacher sees them.',
                '"Who watched it" lists every student of the batch: how much of the video each played, where they stopped and when they last opened it. A student counts as having watched at 90%.',
                'Hide takes it away from students without deleting it.',
            ],
        ],

        'admin/enquiries.php' => [
            'People who asked about joining, and what happens next.',
            [
                'New enquiry: a walk-in or a call, with a mobile or an email, the course, and the day to follow up. A Contact page message becomes one with "Make it an enquiry" on Messages.',
                'Follow-ups due lists those to call today or earlier; the bell says how many. Open one to note the call and set what comes next.',
                'An enquiry that does not join is deleted ' . Privacy::ENQUIRY_MONTHS . ' months after the last note, as the Privacy Policy says.',
            ],
        ],

        'admin/admission.php' => [
            'Admit a student in one go: the account, record, documents, parent and fees.',
            [
                'Fill in the student, choose the batch and press Admit. The account is made with a password shown once, to give the student; the roll number is the admission number unless you type one.',
                'The photo, the documents and the parent\'s email are optional. With the parent\'s email the parent gets an account and signs in with a code sent to it.',
                'Choose the batch\'s fee to make the fee account, and type the first payment to record it with a receipt. Only office payments here; online fees stay for later instalments.',
                'Everything is checked before anything is made. If one piece still could not be done (a parent account already full, say), the student is admitted and the page says what to finish on the student\'s page.',
                'Forms from the website wait under their own tab. Open one: the desk is filled in from it, with its photo and marksheet shown. Add the fee and admit, and the photo and marksheet are copied to the student; or refuse it with a reason, which is emailed to the applicant.',
                'At the foot of that tab: open the form on the website and tick its batches. Only an admin of every branch opens or closes it; an admin kept to branches ticks their own batches. It needs email set up, because the applicant proves their email with a code.',
            ],
        ],

        'admin/enquiry.php' => [
            'One enquiry: its story, what comes next, and admission.',
            [
                'Add a call or a note each time you speak; the first one moves a new enquiry to Contacted.',
                'Set the next follow-up day, book a demo class, or mark it lost with a reason. Every change goes on the story.',
                'Admit: choose the batch and a roll number. The student account is made at once and its password shown once, to give the student. Add the parent\'s email to make the parent account too.',
            ],
        ],

        'admin/parents.php' => [
            'Parents and guardians with an account.',
            [
                'Add a parent with Add a parent at the top: the student\'s roll number, the parent\'s name, email, mobile if you like, and how they are related. Or open the student and use Parents (the Go to links at the top of their page). One parent can have several children; use the same email for each.',
                'A parent signs in at the parent sign-in page with a code sent to their email (no password), and sees only their own children: attendance, the week\'s classes, homework, results the student may see, the teachers\' notes the student sees (never who wrote them), notices, fees and the meeting days to book. They may write to their child\'s teachers and the office under Messages; nobody there sees their email or mobile.',
                'A parent is emailed when their child is marked absent. Taking the last child off a parent deletes the parent\'s account.',
                'A student can name a parent too: when making an account under 18, or on their Profile under Parent. That parent is emailed and sees nothing until they sign in and confirm they are the child\'s parent; until then the child shows here as "waiting for the parent". Adding the same email on the student\'s page confirms it for them.',
            ],
        ],

        'admin/teacher_tests.php' => [
            'Every teacher\'s class tests.',
            [
                'Drafts are the teacher\'s own work in progress; sent tests are with their batches.',
                'Open a test to see its paper with answers and its results, and publish the results if the teacher has not.',
            ],
        ],

        'admin/teacher_test.php' => [
            'One class test: its paper and its results.',
            [
                'The paper is shown with its answers. Questions from the teacher\'s pool are marked "Teacher\'s"; they are not in the bank.',
                'Publish results shows every student their marks and answers and emails them. It can be done once the test has closed, by its teacher or by you.',
            ],
        ],

        'admin/leave.php' => [
            'Teachers\' leave and the substitutes for their classes.',
            [
                'Open a request to approve or refuse it. Refusing needs a word, which the teacher reads.',
                'Once approved, the page lists every class the timetable gives that teacher in those days. Choose a substitute for each and Save substitutes; the substitute sees the class under My classes, marks it, takes its attendance, and its hours count as theirs.',
                'No one to send? Cancel the class with a word: the students see it in their timetable.',
                'Every decision and substitute is kept in the staff activity log.',
            ],
        ],

        'teacher/punch.php' => [
            'Punch in when you arrive and out when you leave.',
            [
                'Press the button: the page asks your phone for its location once, then saves the punch with where you were. Allow location when the phone asks.',
                'No location (refused, switched off, or too slow) still saves the punch, as "No location". Away from your branch saves it as "Away from the branch". The admin sees both.',
                'Today\'s classes: press Start class when you begin and End class when you finish. The location is taken the same way. A start more than the admin\'s minutes after the class\'s time shows as late, an end before its time as early. Marking a class Taught works without these punches too.',
                'Forgot to punch? Ask the admin below with the time and why (for a class, choose the class and Start or End); it is added when they approve it.',
            ],
        ],

        'teacher/attendance.php' => [
            'Attendance for one class.',
            [
                'Mark each student present, absent, late or excused, then Save. "All present" fills every student not yet marked.',
                'You can change it on the day of the class and for ' . Attendance::EDIT_DAYS . ' days after. Later, ask the admin for each change, with why.',
                'Students see their own mark and their share of classes attended on their Classes page; parents see the mark on their dashboard.',
            ],
        ],

        'teacher/hours.php' => [
            'Your month: classes taught and time at work.',
            [
                'Teaching hours add up the classes you marked Taught on My classes: from Start class to End class where you punched both, by their timetable length otherwise.',
                'Class by class shows each class\'s punches, and whether it started late or ended early.',
                'Time at work runs from each day\'s first punch in to its last punch out. A day without a punch out has no time.',
            ],
        ],

        'admin/attendance.php' => [
            'Teachers\' punches, corrections, teaching hours and students\' attendance.',
            [
                'Punches: each punch with its place. "Away from the branch" and "No location" stand out; tick "Only away or without location" to see just those. A punch is checked against the location and radius of the teacher\'s branch, set under Branches.',
                'Corrections: teachers ask for a forgotten punch or a change to an old attendance mark. Approve applies it at once; Refuse needs a word for the teacher. Each decision is kept in the staff activity log.',
                'Teaching hours: by month, from classes marked Taught (real minutes where the class was started and ended on the punch page) and from punches, with classes started late or ended early. Download the sheet for salaries.',
                'Each class\'s start and end punch shows under Punches with its batch. Set below how many minutes make a class late or early; nothing is refused for it.',
                'Teacher report: one teacher\'s month in one place (classes, time, homework, doubts, material, tests), the same page the teacher sees as My report.',
                'Students: each student\'s share of classes attended in a batch between two days. Present and late count as attended; excused classes are left out.',
                'Punch locations are cleared after ' . Privacy::PUNCH_LOCATION_MONTHS . ' months; the time and place stay.',
            ],
        ],

        'teacher/classes.php' => [
            'Your classes week by week, from the timetable the admin sets.',
            [
                'You see the classes named for you, and those of your batches with no teacher named.',
                'Mark: on the day or after, press Taught with the chapter and topic; the chapter then shows as in progress on Syllabus progress. Cancel class needs a word for the students, who see it in their timetable.',
                'The live class link opens for students ' . Timetable::LIVE_BEFORE_MIN . ' minutes before the class and closes at its end. Change it under Mark.',
                'Add an extra class for one of your batches below; you can remove it until it is taught. A class that would clash with another of yours, or of the batch, is refused.',
                'Ask to change, on a class still to come: move it to another day and time, or have a substitute take it (suggest one, or leave it to the admin). The admin decides; the answer shows under My requests and in your bell. Withdraw a request while it waits.',
                'Start / end, on today\'s classes, opens your punch page.',
                'Add notes, on a class you took, once it has begun: a short note and up to ' . ClassNotes::MAX_FILES . ' photos or PDFs (the board, a sheet, what to do next). The batch\'s students see them on their Classes page as soon as you save; parents do not. Change or delete them later with Edit notes.',
            ],
        ],

        'teacher/syllabus.php' => [
            'How far each of your batches has got with its course, chapter by chapter.',
            [
                'You see the chapters of the batch\'s course in the subjects you teach there. Set each to not started, in progress or done, then Save progress.',
                'The batch\'s students see how many chapters of each subject are done, and so does the admin.',
                'A batch without a course has no syllabus here: the admin gives it one under Batches.',
            ],
        ],

        'admin/timetable.php' => [
            'Each batch\'s weekly timetable.',
            [
                'Choose the batch, then add each class: day, time, subject, teacher, room and, for an online class, its live link (Zoom, Meet or YouTube).',
                'A teacher left as "Any teacher of the batch" lets every teacher of it mark the class. First and last day limit a class to a term; a new class left without a first day starts today, so earlier weeks are not counted as classes not marked. Switch one off to keep it without showing it.',
                'The batch\'s own teachers come first in the list. Choosing another teacher offers to put them on the batch too, so its students, homework and tests are theirs. Classes whose teacher is not on the batch are listed at the top, with Put on the batch.',
                'Teachers mark each class taught or cancelled; the week below shows what happened, and the syllabus progress shows how far the batch has got.',
                'Removing a class from the timetable keeps the record of classes already marked.',
                'A class that would clash is refused: the same batch, the same teacher, or the same room of a branch at overlapping times. Clashes already in the next two weeks are listed at the top.',
                'Teachers\' requests: a move or a substitute a teacher asked for. Approve makes the change at once (a moved class is cancelled with a word saying where it went, and the batch\'s students are emailed); Refuse needs a word for the teacher. Each decision is kept in the staff activity log.',
            ],
        ],

        'teacher/homework.php' => [
            'Homework for your own batches.',
            [
                'Choose the batch, give it a title and the day and time it is due. What to do, marks out of and a sheet (PDF, Word or a picture) are optional.',
                'The batch\'s students see it under Homework and hand it in as photos or a PDF, or write the answer.',
                'Untick "Take it after the due time" to stop handing in at that time; ticked, late work is kept and marked late. Close stops handing in at once.',
                'Every teacher of the batch sees its homework and may check it. Only whoever set it changes or deletes it; deleting removes everything handed in.',
                'Only some students: tick the students it is for; nothing ticked means the whole batch. Only they see it, are emailed and are counted.',
                'The students it is for are emailed when it is set and, if they have not handed it in, a day before it is due.',
            ],
        ],

        'teacher/homework_view.php' => [
            'Every student of the batch and what each handed in.',
            [
                'Open a file to look at it. Give marks (when the homework has marks) and a word, then press Checked.',
                'Do again sends it back with your word: the student hands it in again and it comes back to you.',
                'Until it is checked a student may hand in again; new files replace the old.',
            ],
        ],

        'admin/at_risk.php' => [
            'Students who need a look, each with the reasons, worked out every time the page opens.',
            [
                'A student now in an active batch is listed for attendance below the limit, an average of their last papers below the limit, marks fallen against the three papers before, no test for some days, homework not handed in in the last 30 days, or a fee overdue for some days.',
                'The fee reason shows only to an admin who may open Institute fees, and never to teachers. Teachers see their own students on their own list.',
                'Limits: 0 switches a reason off. Only an admin of every branch changes them; each change is a line in Staff activity.',
                'The weekly email, when ticked, goes each Monday morning to admins and teachers with an email on their account: the counts and a link, never a name.',
                'An admin kept to some branches sees the students of those branches only.',
            ],
        ],

        'admin/surveys.php' => [
            'Anonymous feedback surveys for a batch\'s students, parents or both.',
            [
                'Make a draft: a title, the batch (every batch only for an admin of every branch), who answers, and the questions: each teacher of the batch rated 1 to 5, "would you recommend us" 0 to 10, questions rated 1 to 5 and written ones.',
                'Open it to email the people it is for; it shows on their Surveys page until you close it or its closing time comes.',
                'Answers carry no name and no time, and who answered is kept apart from what they said. Nothing shows until five have answered; written answers come in no particular order.',
                'A teacher sees only their own average, also from five answers on, never the written answers.',
                'A draft or a closed survey can be deleted with its answers. Opening, closing and deleting are lines in Staff activity.',
            ],
        ],

        'admin/tickets.php' => [
            'Complaints and requests students and parents raised, by category.',
            [
                'Open a ticket to read it, answer it (they see "The office", never your name, and are emailed), give it to an admin, or mark it resolved.',
                'When the person writes again, a resolved ticket opens again and waits for you.',
                'The figures at the top are the last 30 days: tickets raised, the average time to the first answer and to resolve.',
                'A parent shows as "Parent of" their child; their email and mobile are never on this page.',
                'An admin kept to some branches sees the tickets of those branches\' students only. A resolved ticket is deleted a year after its last change.',
            ],
        ],

        'admin/class_notes.php' => [
            'The notes teachers left on their classes for the students.',
            [
                'After a class, the teacher who took it adds a note and photos or PDFs from My classes in the teacher panel. The batch\'s students see them on their Classes page at once, with no review; parents never see them.',
                'Remove takes a note and its files off, with a reason that is kept in the staff activity log.',
                'With branches on and your account kept to some, you see their batches only.',
            ],
        ],

        'admin/homework.php' => [
            'The homework teachers set for each batch, and what students handed in.',
            [
                'Open one to see every student of the batch, their work, marks and the teacher\'s word. This page only reads: teachers set and check homework from their own panel.',
                'With branches on and your account kept to some, you see their batches only.',
            ],
        ],

        'teacher/lectures.php' => [
            'Recorded lectures for your batches.',
            [
                'Upload the video to YouTube as Unlisted and paste its link, or paste its id on the institute\'s video host. Choose the batch; only its students see it.',
                'Unless the admin lets you publish lectures without review, an admin approves each one first. Sent back? The reason is shown; delete it, fix the video and add it again.',
                'The list also holds the lectures the admin added for your batches. Open one to see who watched how much.',
            ],
        ],

        'teacher/lecture.php' => [
            'One lecture, and who of the batch watched it.',
            [
                'Each student of the batch: how much of the video they played, where they stopped and when they last opened it. 90% played counts as watched; skipping ahead does not count.',
                'Only names and roll numbers are shown here.',
            ],
        ],

        'teacher/notices.php' => [
            'Notices to your own batches.',
            [
                'A notice shows at the top of the dashboard of every student in that batch, until its last day or until you remove it.',
                'You see and remove only your own notices. Notices to the whole institute are made by the admin.',
            ],
        ],

        'teacher/attempt.php' => [
            'One finished paper, question by question.',
            [
                'Green is the key; a chosen wrong option is marked. The marks on the right add up to the paper\'s score.',
                '"Sure", "50-50" and "Guess" are what the student said while answering; "They say" is what they think went wrong. Neither changes the marks.',
                'Only finished papers open here. A test still running never shows its answers.',
            ],
        ],

        'teacher/report.php' => [
            'One batch over the last 180 days.',
            [
                'Who sat a test, how many papers, and the average score.',
                'Weakest chapters first, in the subjects you teach in this batch. A chapter shows once three of its questions were answered.',
                'Download CSV gives one line per student: roll number, name, tests, average and last test. No mobile or email. The admin may switch the sheet off for you (Control access, "Download sheets").',
            ],
        ],

        'teacher/my_report.php' => [
            'Your month in one place.',
            [
                'Classes: how many the timetable gave you, taught, cancelled, and any whose day passed with nothing marked; extra classes you added and classes you covered as a substitute.',
                'Time: teaching hours (from Start class to End class where you punched both), classes started late or ended early, days at work and leave.',
                'Work: study material uploaded, homework set and checked, doubts answered and how fast, notes on students, class tests sent and tests on paper added.',
                'The admin sees the same page for each teacher under Attendance, Teacher report.',
            ],
        ],

        'teacher/ptm.php' => [
            'Your list for each parent-teacher meeting.',
            [
                'The office makes the day and sets your hours; parents of your batches\' students book a time with you.',
                'You see the time, the student\'s name, roll number and batch. A parent\'s name, mobile number and email are not shown.',
                'For an online meeting your link is here. If a day is called off, the office\'s word shows.',
            ],
        ],
        'teacher/chat.php' => [
            'Messages with the students of your batches and their parents.',
            [
                'New message: choose a student or a parent (shown as "parent of" the student) and write. A conversation with the same person about the same student carries on.',
                'Students and parents can also write to you first. Nobody sees a mobile number or email; the office can read every conversation.',
                'Up to ' . Chat::MAX_FILES . ' photos or PDFs with a message. New messages show every 30 seconds while the page is open, and in your bell.',
                'If a student leaves your batches you can still read your conversations with them, but not write.',
            ],
        ],

        'teacher/doubts.php' => [
            'Doubts from your students: your batches, and the subject you teach there.',
            [
                'Write a reply and send it. The student sees it as from their teacher and gets an email if they have one; your name is shown only to the admin.',
                '"Close without reply" puts a doubt away; Reopen brings it back.',
                'If the student asked from a paper, "Their paper" opens it question by question. A doubt not about a test question names the subject (and chapter) the student chose.',
                'The student may add photos or a PDF; open them from the links. Your reply may carry up to ' . Doubts::MAX_FILES . ' photos or PDFs of your own and a video link (an unlisted YouTube video or any https page).',
                'At the top: how many you answered in the last 30 days and how long after asking, on average.',
            ],
        ],

        'teacher/profile.php' => [
            'Your own details and password.',
            [
                'Your name shows in the staff side. Your mobile and the line about you are for the institute; students never see them.',
                'Your username and email, staff ID, joining date and employment are set by the admin. Sign-in codes, when switched on, go to that email.',
                'Your photo shows only on the staff side, never to students.',
                'A new password needs at least 8 characters. It works from your next sign-in; you stay signed in now.',
            ],
        ],

        'admin/calendar.php' => [
            'Holidays, exams and events.',
            [
                'For everyone, a branch, a course, or one batch (a batch chosen wins over a course and branch). An admin kept to some branches adds them for those only.',
                'On a holiday the batches it is for have no classes: the timetable shows them as a holiday, teachers cannot mark them, no "today\'s classes" email goes out, and the teacher\'s report does not count them. A class already marked taught stays. No class can be added or moved onto a holiday.',
                'Students, parents and teachers see their own calendar. Every change is in Staff activity.',
            ],
        ],
        'admin/ptm.php' => [
            'Parent-teacher meeting days.',
            [
                'Make the day (for every batch or one), choose how long each meeting is and when booking closes. It stays a draft until you open it.',
                'Add each teacher with their hours; the times parents can book are worked out from those. A teacher\'s hours cannot leave out a time already booked.',
                'Open it: the parents it is for are emailed. Each parent books one time with each of their child\'s teachers at the meeting, and can cancel until booking closes. They are reminded the day before.',
                'Call it off with a word, and the parents who booked are told. Teachers see their own list without parents\' details.',
            ],
        ],
        'admin/bulk.php' => [
            'One notice or email to many people at once.',
            [
                'To: a batch\'s students or parents, every institute student or parent, or enquiries in a state. An admin kept to some branches reaches only those branches.',
                'A notice in the app is the batch\'s notice, so its students and their parents both see it. A notice to every student is for an admin of every branch.',
                'An email goes to each address once, with the link to stop these emails; anyone who stopped them is left out. The whole site sends at most 500 a day this way.',
                'Check who it reaches first, then send. Every message sent is listed below and in Staff activity.',
            ],
        ],
        'admin/ai_chats.php' => [
            'What students asked the AI teacher on its own page, and what it answered.',
            [
                'Reading only: nothing here changes a conversation. A photo a student sent went to the AI and was not kept; the conversation says that there was one.',
                'You see the students of your branches. Opening a conversation is noted for the super admin, as opening a student\'s record is.',
                '"Sent to a teacher" means the student pressed "Ask a teacher" under an answer: it became a doubt, answered under Doubts.',
                'Conversations are deleted six months after their last message, and with the student\'s account. The student can delete one sooner.',
                'The page and the student\'s AI teacher page are switched on and off together in the Control Panel (AI teacher page).',
            ],
        ],

        'admin/chat.php' => [
            'Conversations with students, parents and teachers.',
            [
                'Mine: conversations you are in. To the office: what students and parents wrote to the office; any admin of the student\'s branch can answer, and answering adds you to it. All about students: every conversation about a student of your branches.',
                'Opening someone else\'s conversation about a student is noted for the super admin, as opening a student\'s record is.',
                'Close a conversation to stop anyone writing in it; open it again later. Both are in Staff activity.',
                'New message: write to any teacher, or find a student by name or roll number to write to them or their parents. No mobile number or email is shown to anyone.',
            ],
        ],

        'admin/doubts.php' => [
            'Questions students have asked about questions in their tests.',
            [
                'Students ask from a result page or their notebook, about a question from a test they have finished.',
                'Your reply appears on the student\'s Doubts page, and the student gets an email the first time a doubt is answered (if their account has an email and they have not stopped these). Close a doubt that needs no reply.',
                'With the AI helpers on, the student also got a first answer from the AI; it is shown here folded up, so you can correct it if it was wrong.',
                'Open the question to fix it if the doubt shows a mistake in it.',
                'A student of a batch may also ask about a subject without a test question. Photos or PDFs the student added, and those on a reply, open from the links; a reply may carry its own and a video link.',
            ],
        ],

        'admin/blog.php' => [
            'Articles on the public blog (blog/).',
            [
                'A published post appears on the blog, on the homepage (the newest three), in the sitemap, in llms.txt and in the RSS feed. A draft is seen only by staff, through Preview.',
                'A post with a future publish date stays hidden until then.',
                'Deleting a post removes its cover and the pictures only it uses. It cannot be undone.',
            ],
        ],

        'admin/course_pages.php' => [
            'One public page for each course, at courses/ on the site.',
            [
                'A published page appears on the course list (courses/), in the site\'s menu, on the homepage of a newly installed site, in the sitemap and in llms.txt. A draft is seen only by staff, through Preview.',
                'A course that is switched off takes its page off the site, even when it is published.',
                'Deleting a page leaves the course, its chapters and its tests as they are.',
            ],
        ],

        'admin/course_page_edit.php' => [
            'Write or edit one course\'s public page.',
            [
                'A course with no page opens with a starting draft from its name, subjects and practice marking. Add the exam\'s own facts: questions, time, marking, who conducts it.',
                'Check every fact against the official notice, then enter the date you checked them. A page is not published without that date, and the page shows it.',
                'The live counts (chapters, questions, mock papers), the chapter list and the buttons to practise are added by the site; do not type them.',
                'The text is formatted like a blog post. Insert a picture works as in the blog editor.',
                'Write a draft with AI fills the heading, summary, text, facts and questions from the course and your notes. It saves nothing, clears the date the facts were checked and sets the page back to a draft: check every fact before publishing.',
                'Only true statements: no invented results, toppers or numbers.',
            ],
        ],

        'admin/blog_edit.php' => [
            'Write or edit one blog post.',
            [
                'Write the title as the question a student would search for, and make the first paragraph answer it in two or three sentences: search engines and AI assistants quote that part.',
                'Use ## headings for sections, short paragraphs and lists. The buttons above the article add the marks for you (Ctrl+B bold, Ctrl+I italic); "How to format the article" under the box shows every mark the blog understands. Nothing else is turned into formatting, and no HTML is ever shown as HTML.',
                'Preview shows the article as readers will see it, maths included, drawn the same way as the blog itself. It saves nothing.',
                'The picture button uploads a picture and adds its line where the cursor is. Say what it shows; that is read out to readers who cannot see it.',
                'On the right: Draft or Published and the date (a future date schedules the post), the cover picture, the web address, how the post may look in search results, and a short checklist. Only the summary is required to publish; the rest is advice. Ctrl+S saves, and the page warns before you leave with changes not saved.',
                'Write a draft with AI fills the summary and the article from the title and your notes. It saves nothing. Check every exam fact and number before publishing: the post goes out under the institute\'s name.',
                'Only true statements: no invented results, toppers or numbers.',
            ],
        ],

        'admin/messages.php' => [
            'Messages sent from the public Contact page.',
            [
                'Each message names its sender and gives an email or a mobile to reply on; reply from your own email, phone or WhatsApp, then mark it Replied so the others know.',
                'The staff note is for the team only and is never sent. New messages also reach the staff email (Sign-in & email, morning summary list, else the contact email).',
                'Messages are deleted ' . Privacy::CONTACT_MONTHS . ' months after they arrive, as the form tells the sender. Delete one sooner if the sender asks.',
            ],
        ],

        'admin/institute.php' => [
            'The month at a glance: admissions, money, attendance and results.',
            [
                'Each figure is read from its own page (Students, Enquiries, Fees, the income and expense book, Attendance, Reports); open that page for the detail. Nothing is kept here.',
                'Use the arrows for an earlier month. "Fees still to pay", "Teachers punched in" and "Classes today" are always as of today.',
                'An admin kept to some branches sees their branches only; plans sold and users are the whole institute\'s, so they show only to an admin of every branch.',
                'A part shows only while its feature is on and you may open the page it comes from, so this page never shows more than those pages.',
            ],
        ],

        'admin/announcements.php' => [
            'Notices shown at the top of signed-in students\' dashboards.',
            [
                'Send one to every student, or to one batch. An admin kept to some branches sends only to their own batches and sees only those notices.',
                'Set "Hide after" and a notice disappears by itself; Hide takes it down at once.',
                'Guests do not see notices, as they have no dashboard.',
            ],
        ],

        'admin/posters.php' => [
            'Pictures that turn at the top of the students\' dashboard and their Practice and Mock papers pages.',
            [
                'The wide picture is 1600 × 400 pixels (4 to 1). Keep words away from the edges: a little may be trimmed to fit.',
                'A phone picture (800 × 400, 2 to 1) is optional. Without one, phones show the wide picture whole, only smaller.',
                'The title is what a student who cannot see the picture hears. Write what the poster says.',
                'A tap can open a page of this site (for example student/plans.php) or another site (https://…). Leave it empty for a picture alone.',
                'Tick who sees it. Dates are optional: a poster appears on its first day and goes after its last.',
                'Up to eight show at once, in the order of this list; move them with the arrows. Off hides one without deleting it.',
            ],
        ],

        // ---- super admin ----------------------------------------------

        'super/index.php' => [
            'The state of this installation at a glance.',
            [
                'The health check puts what needs fixing first (red), then what is worth checking (amber): backups older than three days, errors in the last day, email not set up or failing, emails waiting while the mail job has not run, payment off while plans are on sale or still in test mode, and setup files (install.php, pn_db_update.php, the tools folder) left on a live server.',
                '"Waiting for someone" counts open doubts, question reports, new messages, staff group tests not yet sent and failed emails; each opens its page.',
                'The figures are today\'s: tests finished, new users and this month\'s income (live payments only, as on Revenue). Staff shows who signed in when.',
                '"System details" under Storage shows what the server is running and whether Word import and the error log are available.',
                'Five wrong passwords lock a sign-in for fifteen minutes. If a colleague is locked out, clear the failed sign-ins here.',
            ],
        ],

        'super/revenue.php' => [
            'Who paid for a plan, how much, and which plan sells most, for the period you choose.',
            [
                'Paying users are accounts that paid in the period; total income is what they paid, after offer codes. A refunded payment is not counted in the income and is shown apart.',
                'The best-selling plan is the one paid for most often (more income wins a tie). Plans given by a redeem code or by staff are not sales and are counted on their own.',
                'New users are accounts made by sign-up or Google in the period. "Of the new users paid" counts those who also paid in it.',
                'Payments made while the gateway is in test mode are not real money and are left out. Tick "Include test payments" to see them, for example while trying the gateway out.',
                'Point at a bar, or move to it with Tab, for its numbers; "Show as a table" lists them. "Who paid" lists every payment in the period, newest first, and can be searched by name, email, phone, plan or order.',
            ],
        ],

        'super/control.php' => [
            'Every feature that can be switched off for the whole site, with its switch.',
            [
                'Off means gone for students, admins and staff: out of every menu and dashboard, its pages say "not available", its emails stop, and Feature access treats it as not given to anyone.',
                'You alone can still open a feature that is off, under a yellow band, to prepare it (upload notes, write blog posts) before switching it on. In the staff menu it shows "(off)" for you only.',
                'Nothing is deleted. Switching a feature on brings back its pages, data and settings as they were.',
                'Start from a preset (Coaching institute, School, Government exam test series) to switch many at once. "See what changes" lists every switch that would move; nothing changes until you press Apply. A preset never touches the outside services, the AI or branches, and every switch stays yours afterwards.',
                'Switching off something in use asks first and says what it affects: plans running, group tests scheduled, doubts waiting, notes shown.',
                'Plans off: nothing can be bought, but a plan already bought keeps working until it ends, and payments in progress still complete.',
                'Practice tests, mock papers, results, the question bank, students, settings and your own pages are always on, so they are not listed.',
                'Who among the students gets a feature that is on is set on Feature access; a feature off there shows "Off in Control Panel".',
            ],
        ],

        'super/access_guide.php' => [
            'What every switch of Control access, the Control Panel and Feature access does, and how each is set today. It changes nothing.',
            [
                'Hinglish or English: pick it at the top; the page remembers it while you are signed in.',
                'Control access: each part with what it opens, what switching it off does, who may hold it (admins, editors, teachers), what it needs first, the Control Panel feature it rests on, its pages, and its value now for each role.',
                'An editor\'s value is shown under the admins\' ceiling, and a teacher\'s too for parts that are not their own, so "On" means they can really open it.',
                'Control Panel: each feature, on or off now, and the Control access parts and Feature access values that rest on it.',
                'Feature access: each value for guests, free users, institute students and every plan.',
                'Search narrows all three to the rows that mention every word typed. Print gives the whole guide on paper.',
                'To change anything, use the links to Control access, the Control Panel and Feature access.',
            ],
        ],

        'super/app.php' => [
            'The name, logo and icon everyone sees, and the switch that closes the app.',
            [
                'The institute name appears on every page, in the browser tab and on printed reports.',
                'A logo replaces the name in the menu and appears on the sign-in and student welcome pages. Without one, the name is shown as text.',
                'The icon is the small picture in the browser tab. Browsers keep the old one for a while after a change.',
                'Contact details are shown on the homepage as Call, WhatsApp and Email buttons, and phone and email on the student welcome page. A box left empty hides its button. Write the WhatsApp number with its country code.',
                'Grievance Officer and address: the law (DPDP Act) asks for a named person students can write to about their data, and the Privacy Policy prints these. Fill them before the site is used by students; until then the policy points to the contact email.',
                'Features: Study notes. Switched on, institute students and paid plans see the notes staff upload (who exactly is the Study notes line on Feature access). Switched off, students see nothing and every file is refused; staff keep uploading.',
                'Maintenance mode shows your message to everyone except super admins. Students in the middle of a test are stopped, so use it at a quiet time.',
            ],
        ],

        'super/setup.php' => [
            'What kind of institute this site is for, and the subjects and courses that go with it.',
            [
                'Choose a kind (JEE/NEET, school, government exams, one subject or something else). Its usual subjects and courses are ticked for you; untick what the institute does not teach and type anything missing.',
                '"Review changes" lists exactly what will happen. Nothing changes until "Apply these changes".',
                'Each course added gets its own practice pattern at that exam\'s marking (SSC CGL +2 and −0.5, for example). Change it afterwards on Marking.',
                'Nothing a student has used is deleted. A course or subject in use is only switched off; one nobody has used is removed.',
                'The one line about the institute is told to the AI helpers, so they write for your students. Run the page again whenever the institute adds or drops a course.',
            ],
        ],

        'admin/courses.php' => [
            'The courses this site teaches: exams or classes, such as JEE Mains, Class 10 or SSC CGL.',
            [
                'A chapter is filed under a course, a student prepares for one, and each shows in the student menu with its badge and colour.',
                'Tick the subjects a course teaches. A subject such as Physics can belong to several courses; add new subjects on Subjects first.',
                'Renaming a course changes the name everywhere it is used, in chapters, questions, batches, papers and old results, at once.',
                'The super admin can lock this page, and Subjects, for admins under Control access.',
                '"Shown" off hides a course from students; staff still see it, marked (off). A course with chapters, papers or results cannot be deleted, only switched off.',
                'Group is optional, for telling Engineering from Medical or School from Govt exams.',
            ],
        ],

        'admin/subjects.php' => [
            'The subjects the institute teaches: Physics, Chemistry, Biology or any other.',
            [
                'To teach a new subject: add it here (a common one with one press, or + Add a subject and type its name), then press + Add a chapter on its card, then add questions to those chapters as usual.',
                'In the Add or Edit window, tick the courses that teach the subject. A course\'s page and plans list its subjects.',
                '"Set up subjects for your courses" appears when a course usually teaches subjects it does not have here (JEE: Physics, Chemistry, Mathematics; NEET: Physics, Chemistry, Biology). One press adds them; nothing is removed.',
                'Each card shows the subject\'s chapters and questions. Questions opens the question list for that subject only.',
                'A section of a mock paper can be tied to a subject from Marking, so each section draws from the right chapters.',
                'Students are asked to choose a subject only when more than one has chapters they can see.',
                'Switching a subject off hides it from the lists without touching its chapters. A subject holding chapters cannot be deleted.',
            ],
        ],

        'super/integrations.php' => [
            'Outside services: video hosts, Zoom, SMS and WhatsApp.',
            [
                'Each needs your own account with the provider; the box at the top says what to get. Paste the details and Save: keys are stored encrypted and shown again only as their last four characters. Leave a key box empty to keep the saved one.',
                'Nothing is used until its switch is on in the Control Panel (Recorded lectures, Zoom classes, SMS and WhatsApp to parents), so you can save and check first.',
                'Check the Zoom account asks Zoom for a token. Send a test message sends the absent alert template to the mobile you give.',
                'Give Zoom\'s app the event notification address shown under Zoom. A class\'s recording then goes to Bunny Stream by itself and becomes a lecture of the class\'s batch.',
            ],
        ],

        'super/ai.php' => [
            'The AI helpers: choose the provider, add its key, set limits, and see what they cost.',
            [
                'Pick the provider (Claude, ChatGPT or Gemini), paste that provider\'s API key and press Save. The key is stored encrypted and only its last four characters are ever shown again.',
                'After pasting a key, press "Test key and show models". It checks the key with the provider (free) and lists every text model that key can use; "Use as quick" and "Use as careful" put a model in its box. Then press Save.',
                '"Test the quick model" sends one tiny question with the chosen quick model, to confirm it answers. It is a very small real charge.',
                'Each provider\'s key is kept separately, so switching provider and back does not lose a key. A key in the credentials file wins over a saved one and can only be changed there.',
                'Students get: why an answer was wrong, a review of a test, a weekly plan, a similar practice question and a first reply to a doubt. Only after a test is finished, never during one.',
                'Staff get: solution drafts, question checks, difficulty and chapter suggestions, an opinion on reported questions and batch summaries.',
                'Answers to the same question are saved and reused, so the institute pays once. Saved answers for a question are cleared when it is edited.',
                'The daily limit counts each student\'s new AI answers; saved ones are free. No names or phone numbers are ever sent.',
                'Question generator: choose which provider and model writes questions and which one checks them. Two different companies catch more mistakes. Both need their key saved above.',
                'Auto-approve puts questions both AIs agree on straight into the bank, never ones with a figure. Leave it off until teachers have reviewed a good number by hand; watch the audit error rate and switch it off above 5%.',
                '"Fill duplicate-check data for old questions" is needed once after the update, so the generator can tell when it repeats an old question with new numbers.',
                'Backup models: when a model hits its limit (common on Gemini\'s free plan), the same request goes to the next model on the list and the work carries on. The tired model rests until its limit resets, a day\'s limit until midnight Pacific time. The list shows which are resting; "Try them all again now" clears it.',
                'AI fixer: choose its model (Gemini by default) and the daily limit. Leave "Apply safe fixes straight away" off until teachers have checked a good number of fixes by hand.',
            ],
        ],

        'super/ai_bank_review.php' => [
            'Have the reviewer AI read questions already in the bank and flag the ones that look wrong.',
            [
                'Choose all chapters or a few. The estimate is the number of questions times the cost per question set on the AI helpers page; check it before pressing Start.',
                'The reviewer solves each question without being told the answer, and looks at its figures when they are pictures it can read.',
                'Nothing is changed here. Flagged questions are listed below and also show under "Has problem" on the Questions page.',
                'Open a flagged question, fix it if the reviewer is right, then press Mark resolved. A question edited since its review is reviewed again next time; unchanged ones are skipped.',
                'It works a few questions at a time and stops at the daily limit. Stop and Continue pick up where it left off.',
            ],
        ],

        'super/admins.php' => [
            'Add admins, and see every admin and super admin account.',
            [
                'An admin sees results, marking, students and the question bank, and signs in at the normal sign-in page. A super admin sees everything and signs in at super/login.php.',
                'Choose a password of at least 8 characters and give it to the person privately.',
                'The list shows when each account was added and last signed in, and from which IP. Sign-ins opens its history on Staff security. Edit opens the Staff page, where a password or email can be changed or an account disabled; accounts are never deleted.',
                'Editors (question bank only) are added from Staff, under Results.',
                'Staff limits cap how many admins and editors can be active at once, for a client whose package includes a set number. Empty means no limit; super admins are never counted. Lowering a limit switches nobody off.',
            ],
        ],

        'qbank/notifications.php' => [
            'Everything new for you in the last ' . Notices::DAYS . ' days. The bell in the top bar shows the same, newest first.',
            [
                'The red number on the bell counts what is new since you last opened it. Opening the bell, or this page, marks it all read.',
                'What you see depends on your role. Editors: question reports and AI fixes waiting. Admins also: new users, doubts, Contact messages, payments and group tests not sent. The super admin also: staff sign-ins (a new IP is marked), locked accounts, unknown usernames, failed emails and a stopped mail job.',
                'Each line opens the page where it is dealt with. A feature switched off in the Control Panel shows nothing here.',
                'Just after you sign in, a window lists up to five of these that came since you last looked. Got it marks them read; Later closes it, and it comes back at your next sign-in. Students and parents get the same window on their dashboard. Switch it off in the Control Panel as "What is new, at sign-in".',
            ],
        ],

        'super/branches.php' => [
            'The institute\'s centres. Leave branches off if there is only one: nothing then says "branch" anywhere.',
            [
                'Add each centre, then switch branches on. Switching off later keeps everything set; switching on again brings it back.',
                'With branches on, the batch, student and staff forms ask for the branch, and the Students list can be filtered by it.',
                'Tick branches for an admin on the Staff page and that admin sees only those branches\' students, batches, papers and doubts. Admin pages that cannot yet tell branches apart (users, guests, messages, reports, plans, settings and the like) are locked for them; open one for that admin under Control access, One person, if they need it.',
                'The location and radius are for the teachers\' punch in and out when attendance comes: "Use where I am now" fills it while you stand at the centre. A punch from outside the circle is saved and marked for the admin, never refused.',
                'A branch with batches or students cannot be deleted; switch it off instead.',
            ],
        ],

        'super/staff_activity.php' => [
            'Every change staff made to who may open what. Only you see this page.',
            [
                'Each line says who changed it, when, from which IP, and every part that moved (open → locked, or back to their role).',
                'Filter by what was done, by who did it, or by dates.',
                'Nothing here is deleted on a schedule, so a change made months ago can still be traced.',
                'Changes are made under Control access; the Admins column there is yours alone.',
            ],
        ],

        'super/ai_students.php' => [
            'How much each student used the AI helpers. Only you see this page.',
            [
                'Answers and tokens are what the AI provider reported for each answer: the AI teacher page, explanations, doubt replies and every other student helper. A saved answer given again costs nothing and is not counted.',
                'The estimated cost uses today\'s provider and the prices under AI helpers > Question generator, in rupees at the rate set there. If the provider was changed during the period, it is only an estimate.',
                'Today shows the answers used and left against the student\'s own daily limit (Feature access, never more than the site\'s limit on AI helpers).',
                'Chats opens that student\'s conversations with the AI teacher.',
            ],
        ],

        'super/data_views.php' => [
            'Who opened which student\'s record. Only you see this page.',
            [
                'A line each time a member of staff opens a student\'s page, the student window, or one of their papers, with the time and the IP address; at most one line per person, student and page in ' . StudentRecord::VIEW_GAP_MIN . ' minutes.',
                'Look up a student by name, roll or admission number, or a member of staff, between two dates.',
                'Lines are deleted after ' . Privacy::DATA_VIEW_MONTHS . ' months; the Privacy Policy tells students so.',
            ],
        ],

        'super/mail_log.php' => [
            'Every email the site sends, and what happened to it. Only you see this page.',
            [
                'Sent at once: sign-in codes, staff sign-in alerts, tests and a parent\'s notice go out the moment they are made. Everything else (results, answered doubts, welcomes, receipts, reminders) waits in the queue for the mail job, which runs every five minutes.',
                'Waiting emails go out on the next run of the mail job. Send waiting now sends them at once. Cancel stops one; it stays in the list, marked with who cancelled it.',
                'A failed email shows the mail server\'s reason. Send again puts it back in the queue. A sign-in code cannot be sent again: only the fact that one was sent is kept, never the code.',
                'The Mail job card appears when cron/mail.php has never run, stopped with an error, or has not finished for 15 minutes. It shows the last error and the exact command to set in hPanel.',
                'View opens one email: its text, and how it looked. Copies are deleted after ' . Privacy::MAIL_DAYS . ' days, as the Privacy Policy says.',
            ],
        ],

        'super/staff_logins.php' => [
            'Every staff sign-in and failed try, with when, from which IP and on which device. Only you see this page.',
            [
                'Each staff account has its own tab; a new account gets one by itself. Overview shows them all at once.',
                'Passwords are never kept, right or wrong: a wrong password is often the right one mistyped, or the person\'s password somewhere else. A wrong one shows as "Wrong password".',
                'Five wrong passwords or codes lock an editor\'s or admin\'s account for 30 minutes, from anywhere. Unlock opens it at once. A super admin is locked only from the IP that got it wrong, so nobody can keep you out from elsewhere.',
                'Click an IP to see every try from it, on every account. Unknown names lists usernames that belong to no account; many from one IP usually mean someone is guessing.',
                'Under Settings, save your own email: every sign-in (yours too) and every lock is emailed there. Send a test to be sure it arrives.',
                'Sign-in code by email: after the password every staff account types a code sent to its own email. It can be switched on once email works, the test has reached you, every active account has an email (add it on the Staff page) and you have made your recovery codes.',
                'Recovery codes are shown once: print them and keep them away from the computer. Each signs you in once at the super admin page, with your password, when the email code will not come or your IP is locked.',
                'History is never deleted by itself. Deleting it asks you to type DELETE, and the deletion is recorded under Settings with your name; that record cannot be deleted.',
            ],
        ],

        'qbank/ai_fix_run.php' => [
            'Check the question bank with AI, a chapter at a time or the questions you ticked, and check its LaTeX with KaTeX.',
            [
                'Run "Scan LaTeX" first: it draws every bit of maths in this browser, costs nothing, and remembers the questions KaTeX cannot draw.',
                '"Quick check first" (the usual choice) checks everything: the text, the solution, the options, the key and the figures. A cheap check reads ' . AiFixer::SCREEN_BATCH . ' questions in one call and only says "fine" or "look closer"; only the doubtful ones, and those the free checks or the scan flag, get the full look, one call each. A chapter where most questions are right costs a fraction of a full check.',
                '"Errors only" gives the full look to just the questions the free checks or the scan flagged. "Full check" gives it to every question not already fully checked, and costs the most.',
                'To send questions you doubt, tick them in the Questions list (up to ' . AiFixer::SELECT_MAX . ') and choose "Fix with AI". They arrive here; write what you doubt, for example "check the solutions", and press "Check these with AI". Each gets the full look, even if checked before.',
                'Press "Count and estimate" to see how many questions and roughly what it costs before starting. A run, once started, checks every question it counted, even past the daily limit; the limit only stops a new run from starting. Cancel and Resume pick up where it left off.',
                'Press Check beside a chapter under "One chapter at a time" to check just that chapter. Checked counts questions checked as they now stand; editing a question makes it due again.',
                'When a run ends, "Review one by one" shows its findings one question at a time: decide, and the next one comes up.',
                'A missing or wrong figure is never drawn during a run, since each drawing costs a call. Open the fix and press "Draw new figure" where a figure is really needed.',
                'Nothing changes in the bank unless "Apply safe fixes straight away" is on; otherwise everything waits under AI fixes.',
            ],
        ],

        'super/logs.php' => [
            'Errors the app has recorded, newest first. Useful when something stops working.',
            [
                'Type a word in "Find text" to show only matching lines, for example a page name.',
                'Download the whole log to send it to whoever looks after the app.',
                'Emptying the log does no harm. Download it first if a problem is still being looked into.',
            ],
        ],

        'super/signin.php' => [
            'Outgoing email, which sends students their sign-in codes.',
            [
                'On the host, create an email account in the hosting panel (for example noreply@ your domain) and enter it here: server smtp.hostinger.com, port 465, SSL, the full address as the account, and its password.',
                'Send a test email after saving. If it does not arrive, look in spam, then check the password.',
                'The password is stored encrypted and is never shown again; leave the box empty to keep it.',
                'Each code works for 10 minutes and once only. One address gets at most a code a minute and eight a day, so the form cannot be used to flood an inbox.',
                'Once email works, a student whose account has an email can sign in with a code instead of a password, and reset a forgotten password without asking a teacher.',
                'Student accounts: tick the box to let students make their own account. They confirm their email with a code and get a roll number starting with S. They appear under Students, with no batch.',
                'Guest form: tick the box to make guests confirm their email with a code before a test, so a test with a set number of sittings cannot be sat again under a made-up address.',
                'Sign in with Google: follow the steps in its box once in Google Cloud Console, paste the Client ID and secret, and tick the box. A student whose account has the same email is signed in to it; a new student gets an account if sign-up is on, otherwise sits as a guest whose email Google has confirmed.',
                'Emails with news (a doubt answered, a new mock paper, a welcome, the staff\'s morning summary) wait in a queue. Add the second cron job shown in that box, every five minutes, or they are never sent. Fill in the site address so the links in them point at the live site.',
                'Anyone can stop the optional emails from the link in each one, and students also from their Profile. Sign-in codes are not queued; they go at once.',
            ],
        ],

        'super/backup.php' => [
            'Download a copy of everything, to keep somewhere safe.',
            [
                'The database file holds the questions, tests, marks and accounts. Download it regularly, and always before a large change.',
                'The figures are separate files. Download each images folder too, or a restored copy will have questions with missing figures.',
                'The database file contains students\' names and phone numbers. Store it privately.',
                'Nightly backup: once the cron job shown on this page is added in the hosting panel, the database is copied every night to a folder outside the website, and the newest 14 copies are kept. A warning appears here if no copy has been made for two days.',
                'The same nightly run removes personal data the Privacy Policy says is not kept longer: old sign-in records, old IP addresses, and the details of a guest who has not sat a test for two years. Marks are never removed.',
                'Restoring is done by hand through your hosting panel. The steps are at the bottom of the page.',
            ],
        ],
    ];

    /**
     * The help for a page, or null when it has none.
     *
     * @param string $page path under the app root, such as "qbank/questions.php"
     * @return array{0:string,1:string[]}|null
     */
    public static function forPage(string $page): ?array
    {
        // reports.php is two pages in one file: the overview, and one
        // attempt's printable sheet when an id is given.
        if ($page === 'admin/reports_overview.php') {
            $page = 'admin/reports.php';
        }
        if ($page === 'admin/reports.php' && (int)($_GET['id'] ?? 0) > 0) {
            $page .= '?id';
        }
        $help = self::PAGES[$page] ?? null;
        if ($help === null) {
            return null;
        }
        $admin = in_array(Auth::realRole(), [ROLE_ADMIN, ROLE_SUPER], true);
        $tips = [];
        foreach ($help[1] as $tip) {
            if (str_starts_with($tip, self::ADMIN_ONLY)) {
                if (!$admin) {
                    continue;
                }
                $tip = substr($tip, strlen(self::ADMIN_ONLY));
            }
            $tips[] = $tip;
        }
        return [$help[0], $tips];
    }
}
