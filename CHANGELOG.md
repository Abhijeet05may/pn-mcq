# Changelog

What changed in each version of the app, newest first. The version
itself is in `config/version.php`; every installed copy shows it on the
super admin's dashboard and in the staff footer.

When updating a client's copy: upload the new files, then open
`pn_db_update.php` if the release lists a migration (see `INSTALL.md`).

## 2.12.3 — 12 December 2026

No migration.

- The demo's sidebar: "Leave the demo" beside the day/night switch ran past
  the sidebar's edge. It now takes the room left there and reads "Leave
  demo".
- "Classes and homework" in the demo's menu pushed its lock out of line with
  the others; it reads "Classes & homework", and a long name now gives way
  to its lock.
## 2.12.2 — 12 December 2026

No migration. Fixes from the walkthrough of the demo and of closing guests.

- **A guest's result link opened by mobile number works again where guests
  must confirm their email with a code.** It went to the guest form. The
  link proves the name and the email or mobile, so that result opens; a
  new test still asks for the code. The same goes for a paper from before
  agreements were asked.
- With guests closed, a guest who came by their result link is not offered
  "Another test", which only led to the sign-in page.
- The top bar's button reads "Get started" with guests closed (it said
  "Sign in to start" beside "Sign in"), and leads to the choice on the
  homepage.
- The FAQ says a mobile number is optional for a free account, as the
  sign-up form does.
- A free account's dashboard card no longer shows the email twice.
- The result's "Where the marks went" no longer says "Took time" for an
  answer whose time was not recorded: the line is "Not fully right".
## 2.12.1 — 12 December 2026

No migration.

- **Ready to close guests** (the next step after the demo). The super
  admin closes them under Settings > Student sign-in > Required; nothing
  else changes on its own. With guests closed:
  - The public pages no longer offer or explain the guest's way. They say
    "Make a free account with your email, or sign in with the roll number…"
    while sign-up is on, and the FAQ answers "Do I need an account?" with
    "Yes, a free one." Pricing has no Guest column, and the group tests
    page drops "Can a guest join?".
  - The student sign-in page offers "Try the app first" (the demo) where
    it used to offer "Continue as a guest".
  - **An old guest's result link still opens that result.** It used to
    send them to the sign-in page. Nothing else opens for them.
  - A visitor's guest details left in the browser no longer make the
    homepage say "Welcome back".
- The Required option on Settings now says what visitors can still do.
## 2.12.0 — 12 December 2026

No migration.

- **Try the app first: a demo of the student side** (owner's request). The
  homepage and the guest form offer "Try the app first". A visitor looks
  round the student side and sits a short demo test on the real test screen
  (Modern, or Exam Center on a computer), with no sign-up, no code and
  nothing to type. The test is marked on the server and shown with the
  answer and solution for each question. The other parts of the student
  side (practice, mock tests, notebook, AI teacher, notes and the rest)
  are shown locked, each saying what it gives and that it needs an account.
  Only parts switched on in the Control Panel are shown.
- **Nothing about a visitor is kept.** No paper, no agreement, no email; the
  test and its result stay in the browser's session only. The only thing
  counted is how many demo tests were started, shown to the admin.
- **The admin picks the demo's questions** under Settings > Demo for
  visitors: a chapter and 5, 10 or 15 questions, the easier ones first. A
  fixed set, so the demo never shows the rest of the bank. Until they are
  picked the demo is not offered. One browser may start six demo tests an
  hour.
- **The Control Panel has a switch for it**, "Try the app (demo)", on
  until switched off.
- The submit window says "8 questions have no answer and will score nothing
  for them" with more than one.
## 2.11.5 — 12 December 2026

No migration. Small fixes from a second walk through the guest, new
account and teacher pages.

- **A guest who makes an account** finds their name, email and mobile
  already filled in on the sign-up form.
- **Notes said the same thing twice.** After the free guest test, and on the
  mock papers page for an account without mock papers, the note no longer
  repeats what its link says.
- **The submit window** says "1 answer is not yet confirmed by the server;
  it is sent with the submission" for one answer.
- **A result's questions** no longer say the type twice when the section's
  name already says it ("Section A Single correct").
- **The teacher's dashboard help** no longer tells a teacher about admins
  who teach; an admin in the teacher panel still sees that tip.

**Data on this copy, to do by hand on the live site** (Admin > Exam
patterns, and the question editor):
- The "JEE Main Physics" practice pattern's text spoke of a Section B with
  numerical answers and had a broken dash ("value ù round"). The pattern has
  one section of 25 single-correct questions; its text now says so.
- Question 791 (cube of side 7.203 m): the solution used 7.023. Corrected
  in the editor, so History keeps the earlier version.

## 2.11.4 — 12 December 2026

No migration.

- **A paper sat as a guest no longer uses a new account's tests for the
  day.** A guest's papers join the account when it is made (same email or
  mobile), and they used to count as that day's tests, so someone who tried
  one test as a guest and then made a free account could not take a test
  until the next day. They are still in the account's history and results.
  The Users list's "today" column counts the same way.

## 2.11.3 — 12 December 2026

No migration. Fixes from a walk through the app as a beginner in every
profile not walked before: super admin, editor, teacher, guest, a new
account and a teacher user.

- **A guest who has used their free test is given the way on**: "Create a
  free account" (or Sign in) beside the message, and the count before then
  says "As a guest you can take 1 more free test."
- **The staff sign-in links to the super admin's sign-in** when the super
  admin's account is used there, and the other way round.
- **Mock papers a student's plan or today's tests do not allow** no longer
  offer "Start the paper" on each card: the card offers See plans (or, for a
  guest, Create a free account), as does the note above them.
- **Chapter practice for a guest** says "Up to 10 questions a test as a
  guest", drops the "Standard" length when a limit cuts every paper to it
  anyway (the largest allowed is chosen), and calls it "Full paper"
  otherwise. It opens on the student's own exam, else the first exam with
  chapters of its own, so a guest's paper is no longer filed under an exam
  that only borrows the chapters.
- **The dashboard's Quick access** no longer offers Progress when it is not
  in the plan, and says "Write to the office" and "Ask about a question" to a
  student with no teachers.
- **A teacher's menu shows "My salary slips" only once there is a slip.**
- **Putting a teacher on a batch from the Staff page** lists only the
  subjects that batch's course teaches, as the batch's own page does, and
  refuses another.
- **A long "How this page works" box shows its first four tips** and folds
  the rest under "N more tips", so a first visit does not push the page's
  work out of sight.
- The Staff page's button reads "Add teacher or editor" ("…or admin" for the
  super admin) in place of "Assign staff".
- **Teacher users:** the sign-up page's panel is about teachers, not
  students; Home says "Welcome" until the first paper and points to Paper
  design for the logo; only Download PDF (not a look at the preview) is
  recorded as a download, and the preview's button now downloads; the paper
  builder shows each question's choices; the quick paper lists how many
  questions each chapter has and how many are new.

## 2.11.2 — 12 December 2026

No migration. Fixes from a second walk through the app as a teacher,
students and a parent.

- **A class test's "Add from the question bank" lists only chapters with
  questions to give**, each with how many. Hidden chapters and empty ones
  were listed and only ever answered "no more questions".
- **A room is no longer written "Room Room 2"** on the student's classes and
  dashboard, nor in the timetable's clash messages, when the room was typed
  as "Room 2".
- **Opening the notes of a class that has not begun says why** instead of
  showing nothing.
- **A parent-teacher meeting for one batch lists that batch's teachers
  first**, under "Teach this batch".
- **A class test's results for one batch** head the rank column "Rank in the
  test", since the rank is the whole test's.
- The Parents page's help now says what a parent really sees, including the
  teachers they may write to and book a meeting with.

## 2.11.1 — 12 December 2026

No migration. Fixes from walking through the app as a teacher, students and
a parent.

- **A message that something worked no longer looks like an error** on the
  student, parent and teacher-user pages: green for done, amber for a
  warning, red only for an error.
- **Class notes go on a class only once it has begun**, not earlier on the
  same day.
- **A fee in the inbox is dated from when it was added**, never before the
  fee existed.
- **Adding a parent is easier to find**: "Add a parent" on the Parents page
  takes the student's roll number, and a student's page has "Go to" links
  (Record, Documents, Parents, Plan, Feature access) at the top.
- **The student dashboard's Upcoming lists class tests** that are coming or
  open, not only mock papers.
- **A booked parent-teacher meeting says so** in the inbox ("booked 10:20 am
  with …") instead of still asking to book.
- **The parent dashboard**: the classes list now covers the last three days
  too, shows "Held" (it never did), what was taught and the child's
  attendance mark; a card offers the parent-teacher meeting to book.
- Smaller things: the teacher's "homework to check" goes straight to the
  work when only one piece waits; a class test for several batches shows
  its results one batch at a time; the class notes window names the files
  picked; the inbox count clears on "Got it" without a reload; two help
  tips put right (attendance is on the Classes page; the subject on a test
  on paper is asked only when there is a choice).

## 2.11.0 — 12 December 2026

**Migration 099** (`class_notes`): open `pn_db_update.php` after uploading.

- **Class notes.** After a class, its teacher presses "Add notes" on My
  classes (or "Notes for students" on the dashboard) and writes what was
  done and the homework, with up to five photos of the board or PDFs. The
  batch's students see it at once on the class in their Classes page
  (Past has a "With notes" filter), on today's class on the dashboard and
  in their inbox. A note can be changed or deleted later; a photo or PDF
  taken off is deleted.
- Only the class's own teacher (or its substitute) writes it, from the
  class's day on, never on a cancelled class or a holiday.
- Parents do not see class notes.
- The admin reads every note of their branches under Timetable > Class
  notes and can remove one, with a reason kept in Staff activity.
- Switches: Control Panel "Class notes" (on), and the teacher's part
  "Class notes" under Control access (on).

## 2.10.6 — 11 December 2026

No migration. The last of the first-time-user walkthrough (points 13 to 16;
17, a clear "Handed in" after homework, came in 2.10.4).

- **Plain words for staff.** Decision numbers ("F32") are gone from the
  page tips and Control access.
- **The admin's Conversations open where a message waits.** Opened with
  nothing of their own unread but a student or parent waiting for the
  office, the page opens on "To the office", not an empty "Mine".
- **Shorter chapter lists for teachers.** In the class test and DPP
  builders, the question editor, the pool and lectures, chapters sit under
  a heading for their course instead of each carrying "— IIT-JEE Mains".
- **A student's own exam first.** The sidebar's Full mock tests show the
  student's course (and their batches' courses) first; the other exams
  fold under "Other exams", which opens when one of them is the page.
- **A DPP's instructions speak of no clock.** "Good to know" says there is
  no time limit and when it is handed in, and "Test in progress" says
  until when it is open, never "about 4000 min left".
- **The result page reads plainly.** A section named after its question
  type ("Single correct") says it once, and "Where the marks went" says
  "1 question · 5 marks lost", with a line on why a wrong answer loses 5.

## 2.10.5 — 11 December 2026

No migration. More from the first-time-user walkthrough, for an admin who
teaches.

- **The institute's teachers find the staff sign-in.** The Teacher tab of
  Sign in (for teachers outside the institute) now starts with "Teach at
  the institute? Staff sign-in" as a button.
- **No old news for a new account.** "Since you were last here" counts
  from when the account was made, not from the beginning. The default
  password warning is shown only to the super admin, who alone can change
  that account.
- **The way to teach is shown.** The dashboard has "Teach a batch" (to the
  Batches page, with a line saying what to press), or "Teacher panel" once
  teaching. A batch taught for every subject no longer offers "I will
  teach this batch" again; it offers "Open the Teacher panel", and one
  taught for some subjects offers "Teach another subject".
- **The two panels point to each other.** The admin's Homework and Class
  tests pages say where to set them in the Teacher panel; the Teacher
  panel's My classes has "Weekly timetable" for an admin.
- **"How this page works" opens only on the first visit to each page.**
  Ten tips no longer push the page's work down on every visit; a press
  opens them any time.
- **The teacher's menu starts with My students and Teaching open.**
- **"Only some students" shows the chosen batch's students only**, in
  homework, class tests and DPPs.
- **Subjects follow the batch's course**: "I will teach", Add a teacher,
  the timetable and homework no longer offer Biology to a JEE batch.
  Homework picks the subject when the batch has only one for the teacher.

## 2.10.4 — 11 December 2026

No migration. Four problems found by trying the site as a first-time
teacher and student.

- **A student can write to an admin who teaches them.** New message
  offered only "The office"; now the admin is listed as the batch's
  teacher, and shown to the student as "(teacher)", not "(office)".
- **A new weekly class no longer fills earlier weeks.** One saved with no
  first day starts today (or on the batch's first day, if later), so the
  teacher is not told about classes "not marked" from before it existed.
  The form says "empty: from today".
- **The Mocks tab opens the student's own exam**: the course they prepare
  for, else their batch's course, else the first exam with papers. It
  opened the first exam in the list, often one with no papers.
- **Homework says how to hand it in.** Each card shows "Hand in ›" (or
  "See what you handed in ›"), a single piece of work to do opens by
  itself, and after handing in the card says so.

## 2.10.3 — 11 December 2026

No migration.

- **The footer is centred** (owner's request): the contact links and the
  Privacy Policy and Terms line sit in the middle of the page.

## 2.10.2 — 11 December 2026

No migration.

- **The footer no longer repeats Home, Chapter practice and Mock papers**
  (owner's request): the menu and the phone tab bar already hold them. It
  keeps the institute's contact links, the Privacy Policy and the Terms. This
  is the footer of the student, parent, teacher-user and sign-in pages.

## 2.10.1 — 11 December 2026

No migration.

- **Practice and Group tests in Quick access** on the student's dashboard
  (owner's request), so it holds up to ten pages: two rows of five on a wide
  screen, two to a row on a phone.

## 2.10.0 — 11 December 2026

No migration.

- **The student menu is grouped by what each page is for** (owner's request):
  Classes & study (classes, homework, class tests, DPP, lectures, calendar,
  marks, report cards), Practice & tests (practice, daily revision, group
  tests, results, notebook, progress, badges), Full mock tests, Study
  material, Help (AI teacher, doubts, messages, tickets, surveys) and
  Account (fees, plans, profile). Nothing was added or taken away.
- **A student with classes has Classes in the phone tab bar**: Home, Classes,
  Practice, Mocks, Results.
- **The dashboard starts with what to do**: a smaller greeting, a test still
  running, today's classes, then **Still to do** (homework to hand in, class
  tests and DPPs open, tests set for them, a fee due or overdue, unread
  messages, doubts answered, surveys) and **Quick access** to up to eight of
  their pages with a count where something waits. Tests come next, then
  notices, and scores and results at the foot.

## 2.9.5 — 11 December 2026

No migration.

- **The teacher panel no longer shows the question bank or study material to
  an admin who teaches** (owner's request): they are in the admin panel, a
  press away on "Admin panel". The AI tools of the bank go with them.
- A teacher still gets the bank only if the admin opens it for them under
  Control access (it is shut for teachers unless opened).

## 2.9.4 — 11 December 2026

No migration.

- **All present works on a class already marked**: on a teacher's attendance
  sheet it ticked only students with no mark yet, so on a sheet where
  every student had a mark it seemed to do nothing. It now ticks Present
  for everyone; nothing is saved until Save attendance.

## 2.9.3 — 11 December 2026

No migration.

- **A teacher marks a class in a window** (owner's request): on My classes,
  Mark and Ask to change open a window over the page instead of a form
  squeezed into the table row, so the table no longer scrolls sideways. The
  dashboard's "Mark taught" opens the same window.

## 2.9.2 — 11 December 2026

No migration.

- **The DPP page uses the full width** on a computer (owner's request): DPPs
  sit side by side as cards, and the form to make your own DPP is in two
  columns. Phones are unchanged.

## 2.9.1 — 11 December 2026

No migration.

- **The Classes page uses the full width** on a computer (owner's request):
  classes of a day sit side by side, a single class runs across the row. The
  week tab is as wide, its days side by side, and is headed Classes too.
  Phones are unchanged.

## 2.9.0 — 11 December 2026

No migration.

- **Classes for students.** A new **Classes** page (in the menu where Timetable
  was) lists every class of the student's batches by date: the time from start
  to end, subject, teacher (a substitute named as one), room, and where it
  stands: On now, Starts in N min, Later today, Done (with what was taught),
  Over, Cancelled (with the teacher's word) or Holiday. Their own attendance
  shows on each class marked, and Join live class while the link is open.
- Tabs: **Today** (the class on now or next first, in a band of its own; with
  none today, the next class), **Coming** (four weeks), **Past** (a month at a
  time), **Cancelled** (a month either side) and **Week & syllabus** (the old
  timetable page, with attendance and syllabus covered). A subject filter when
  there is more than one subject.
- **The dashboard** shows Today's classes at the top, under the greeting,
  drawn like the Classes page, with "All classes"; with none today it names
  the next one. The welcome window, the inbox and the class emails now open
  the Classes page.
- **An admin teaching a batch holds every teacher part in the teacher panel**,
  even one the admin switched off for teachers under Control access (putting
  students in batches, uploading study material, publishing without review…).
  Only for admins; teachers keep their settings. A feature switched off in the
  Control Panel stays off, the super admin's "Teach batches" lock still shuts
  the panel, and Leave stays out of an admin's teacher panel.

## 2.8.0 — 11 December 2026

Migration **098** (`pn_db_update.php`).

- **A student makes their own DPP with the AI.** On the DPP page, **Make new**:
  a chapter of their course (a topic if they like), the level, 5, 10 or 15
  questions and the kinds. The AI writes them and a second AI solves each one
  without the answer; **only the questions both agree on are kept**, and the
  others are written again. In about a minute the DPP opens on the test screen
  (three minutes a question), and the marks and solutions show as soon as it
  is handed in.
- **My DPPs** lists them with their marks; the Results page has a "My DPPs"
  tab. The DPP page now has up to four tabs: From your teacher, My DPPs, Make
  new and Files; the menu shows DPP to any student who may make one, even
  without a batch.
- **How many a day** is the Feature access value "Own DPPs with the AI a day":
  guest 0, free user 1, institute student 5, each plan 5 (shown on plan
  cards). It counts when a DPP is started, even one stopped half way. It does
  not use the student's AI teacher answers.
- These questions are the student's own: never in the question bank, never in
  anyone else's paper, not reported to the bank (a note says a teacher has not
  checked them; a doubt is the way to ask), not retried ("Make another DPP"
  instead), not a test for "tests a day", and no result email.
- Switched off in the Control Panel as "Own DPPs with the AI"; it needs the
  AI generator's key.

## 2.7.0 — 11 December 2026

No migration.

- **An admin can teach a batch.** On a batch's page, **I will teach this
  batch** puts the admin on it as its teacher, for a subject or every
  subject. An admin puts only themselves on a batch; the super admin may put
  any admin. It does not use a teacher seat of the package.
- **Teacher panel button in the top bar.** Once an admin teaches a batch, the
  top bar (and the menu under their name) shows **Teacher panel**. It opens
  the teacher's own pages in the teacher's look: their menu, the dashboard
  with today's classes, Start/End class, attendance, homework, class tests,
  DPPs, doubts, report card remarks and tests on paper, for the batches they
  teach. **Admin panel** in the same place goes back. Same sign-in; after
  signing in an admin still lands on the admin dashboard. Leave is not asked
  for through the teacher panel by an admin, and material and lectures they
  add there need no review.
- The timetable can name an admin who teaches the batch; such an admin can be
  a substitute too, and is on the teaching hours sheet.
- **Hand over.** When a teacher comes, the admin's row on the batch page has
  "Give my place to…": the teacher takes the batch and its classes still to
  come; classes already taught, attendance and marks keep who did them.
- The super admin can lock it for admins under Control access ("Teach batches
  (teacher panel)"); then the button and the panel are gone.

## 2.6.0 — 11 December 2026

No migration.

- **Who teaches each batch, in one place.** The Batches list has a Teachers
  column: each teacher with the subject, an amber **No teacher** that opens
  the batch's page to add one, and "No teacher for Chemistry" when a subject
  of the batch's course has nobody. A **No teacher** tab lists the active
  batches nobody teaches. The batch's own page names the missing subject too.
- **The Staff page shows and sets a teacher's batches.** Under each teacher's
  name is what they teach, or "No batch yet". **Batches** beside them opens a
  window to put them on a batch (for a subject or every subject) or take them
  off: the same list as the batch's own page, so the two never differ. A new
  teacher account opens this window straight after it is made.
- **Timetable.** The teacher list shows the batch's own teachers first, then
  the others. Choosing a teacher who is not on the batch offers "Also put this
  teacher on the batch" (ticked), so its students, homework and tests are
  theirs. Classes already set with a teacher who is not on the batch are
  listed at the top, with **Put on the batch** and Change the class.
- **Dashboard.** "Waiting for you" says how many active batches have no
  teacher; it opens the Batches list on that tab. It shows only once the
  institute has a teacher account, so a copy without teachers is not asked.
- Putting a teacher on a batch still needs the Batches part under Control
  access; without it these buttons are not shown.

## 2.5.0 — 11 December 2026

Migration **097** (`pn_db_update.php`).

- **DPP written with the AI, for teachers.** On the new DPP page a teacher
  chooses their batches, a chapter (and topic), the level, how many
  questions (5 to 25) and the kinds, writes what they taught and, if they
  like, adds photos or a PDF of their notes (up to 5 pages; read by the AI
  once and then deleted). The AI writes the questions with answers and
  solutions; a second AI solves each one without the answer and marks any
  it disagrees with "Check this".
- The teacher reads every question, changes any of them (words, options,
  answer, solution, level), asks for a new one in its place or takes it
  out, then presses **Make the DPP**. The questions go to the teacher's own
  question pool, marked as written by the AI, never to the question bank.
  The DPP is a draft: the teacher can add their own or bank questions, sets
  when it opens and closes, and sends it to the batches (or chosen
  students). Up to 100 AI questions a teacher a day.
- **A DPP is also made by hand** from the teacher's own questions and the
  bank, like a class test. It has no time limit (or minutes, if the teacher
  sets them), is done once before it closes, and its marks and solutions
  show as soon as it is handed in. **Print** gives an A4 paper, with or
  without answers and solutions, to print or save as PDF.
- **Students** see DPP in their menu with the number still to do. The DPP
  page has two tabs when there are DPP files too: From your teacher, and
  Files. The test screen shows "Hand in by" instead of a clock (a clock in
  the last hour). New DPPs reach the inbox, the email of a new class test
  and the reminder a day before it closes.
- A DPP is not a class test: it is not on report cards, needs no
  publishing, takes no answer-key challenges and is not in the Class tests
  lists. Switched off in the Control Panel as "DPP from teachers"; a
  teacher's part "DPP" under Control access.
- Fixed: two lines of 2.4.0's Control Panel and access guide text showed
  `\x27` in place of an apostrophe.

## 2.4.0 — 11 December 2026

No migration.

- **What is new, at sign-in.** Right after signing in, a window lists what
  came since the person last looked: a student and a parent on their
  dashboard (a new notice, homework, a class test or its result, a fee due,
  a doubt answered and the rest of their inbox), a teacher, editor or admin
  on the first staff page they open (what their bell holds). Up to five,
  the most useful first (fees and today's classes before the rest), with
  "And N more" and See all.
- **Got it** marks it all read (the inbox and the bell lose their count);
  **Later** only closes it, and it comes back at the next sign-in. It shows
  once per sign-in, never during a test, and after the welcome window on a
  student's first visit, not with it.
- Switched off in the Control Panel as "What is new, at sign-in" (on until
  switched off).

## 2.3.0 — 11 December 2026

No migration.

- **How others did, on every result.** Each question of a student's result now
  shows its level (Easy, Medium or Hard, as set in the bank, drawn with one,
  two or three bars) and, of the students who sat it, the share who attempted
  it and the share who got it right, for example "Of 120 who sat this test:
  62% attempted, 41% got it right". A mock paper, group test or class test is
  compared with its own papers (each account's first paper only); a question
  too few of them sat, and every practice paper, takes the bank's nightly
  figures. Nothing shows until at least 10 students have sat a question in
  that test, or 20 in the bank. When the results say a question is harder or
  easier than its level, the line says "Students found it hard".
- **Two notes for the student.** "Only 18% got this right. You did." on a
  question few got right, and "Most students got this right" on one they
  missed. A new filter, "Easy ones missed", lists the wrong or part-right
  answers to questions that are easy or that most students got: the careless
  ones to look at first.
- Counts only, never a name, and nothing while results are hidden. Switched
  off in the Control Panel as "How others did, on results" (on until
  switched off).
- Files: `student/result.php`, `lib/ItemStats.php`, `lib/Attempt.php`,
  `lib/Features.php`, `includes/access_guide_content.php`.

## 2.2.1 — 9 December 2026

No migration.

- **Staff list in order.** On the super admin's dashboard the Staff list put
  teachers above the super admin and showed their role as "teacher". It now
  goes super admins, admins, teachers, editors, with "Teacher" written
  properly. The Staff security page listed teachers first the same way and
  is fixed too. A role the list does not name now goes last, never first.
- Files: `super/index.php`, `lib/StaffLogin.php`.

## 2.2.0 — 9 December 2026

No migration.

- **Colour on the dashboards.** The admin's, the teacher's and the super
  admin's dashboards are brighter, at the owner's request: the greeting is
  on a soft band of colour, and each kind of thing has a colour of its own,
  the same on every dashboard: students blue, tests violet, classes teal,
  messages and doubts pink, money indigo, questions orange. Each figure tile
  has a pale ground and its icon in that colour; each "Waiting for you" chip
  (all amber before) and each quick action takes the colour of its kind.
- On the teacher's dashboard each batch keeps one colour, shown down the
  edge of its classes in Today's classes and on its card under My batches,
  so a class is matched to its batch at a glance. The "On now / Next class"
  line is on a teal band.
- On the super admin's dashboard the four figures have icons, the tools
  below them coloured icons, and each person in the staff list an initial in
  their role's colour.
- Green, red and amber still mean only right, wrong and a warning (a class
  not marked, the default password band); the new colours never stand for
  them. Every colour was checked in light and dark: icons and text keep at
  least 4.5:1 against their ground.
- Files: `assets/css/tokens.css`, `assets/css/admin-dashboard.css`,
  `assets/css/teacher-dashboard.css`, `admin/dashboard.php`,
  `teacher/index.php`, `super/index.php`, `lib/Help.php`.

## 2.1.0 — 9 December 2026

No migration.

- **The teacher's dashboard.** A teacher's start page (`teacher/index.php`,
  "Dashboard" in their menu, was "My batches") opens on today's classes, in
  time order, each saying where it stands: Later, In 10 min, On now, Taught,
  Not marked, Cancelled or Holiday. The class on now, or the next one, is
  above the list ("Next class in 25 min"), and the list changes by itself as
  the minutes pass. Each class has Start class / End class (the same punch
  as on Punch in / out, location asked at the press), its live class link
  while it is open, Attendance, and Mark taught, which opens that class's
  form on My classes and comes back to the dashboard on Save. With no class
  today it names the next one.
- Beside the greeting: whether they have punched in today, with the Punch in
  or Punch out button. A punch or a refusal pressed here comes back here.
- **Waiting for you**: doubts, homework and written answers to check, class
  test and offline test results to publish, keys challenged, classes not
  marked in the last week, unread messages, parents to meet today, and the
  admin's answers to leave and class requests of the last three days; each
  opens the page that clears it. A few figures: students, classes this week
  (taught of planned) and teaching this month. Below, as before: students who
  need a look, their batches and their students' latest papers.
- **Every teacher page's top bar** shows their class on now ("On now till
  11:00 am, Batch A") or their next one today; on a phone it is a strip under
  the top bar. It leads back to the dashboard's list.
- Each part shows only while its feature is on and its page is open to the
  teacher under Control access; a student's mobile number or email is never
  shown.

Files: `teacher/index.php`, `teacher/punch.php`, `teacher/classes.php`,
`teacher/batch.php`, `teacher/papers.php`, `teacher/student.php`,
`includes/header.php`, `includes/nav_icons.php`, `lib/Timetable.php`,
`lib/Homework.php`, `lib/Help.php`, `assets/css/admin.css`,
`assets/css/teacher-dashboard.css` (new), `assets/js/teacher-today.js` (new),
`config/version.php`.

## 2.0.1 — 9 December 2026

No migration.

- A teacher's menu: My account (hours, report, feedback, salary slips, leave,
  profile) now comes last, after the Question bank and Study material opened
  to them, so the groups of daily work come first.

## 2.0.0 — 9 December 2026

No migration, and nothing works differently from 1.103.1. The version moves
to 2.0 at the owner's request: the app began as a test portal and is now the
whole institute in one copy (question bank and tests, study material and
lectures, classes, attendance and homework, fees and accounts, admissions and
enquiries, teachers, parents and students).

- A copy on 1.103.1: upload `config/version.php`.
- A copy on an older version: upload the app as for any update, then open
  `pn_db_update.php` for the migrations up to 096, as before.

## 1.103.1 — 9 December 2026

No migration. A fix.

- The student's AI helpers ("Explain with AI", the test review) no longer
  answer about a paper whose result is not out yet. A class test's result
  waits for its teacher to publish it; until then a student who handed in
  early could get the right answers from the AI, by a request made by hand,
  and pass them to those still sitting the test.

## 1.103.0 — 9 December 2026

Migration **096** (open `pn_db_update.php` after uploading). Saved AI
explanations: given again, checked and reported.

- "Why? Explain with AI" was already saved by question, answer and language,
  so a second student with the same answer read the first one's explanation
  with no new call. Now the same answer written another way finds it too: a
  number is written one way ("4", "4.0" and "04" are one answer), and options
  in any order are one answer ("3,1" is "1,3").
- Each time a saved explanation is given again it is counted, with the tokens
  it would have cost. Super admin → AI helpers has a "Saved, given again"
  column (and no longer adds those to the tokens used); AI use by student shows
  how many were given again and what that saved in rupees.
- Changing a question in any way a student reads (text, options, answer,
  solution, pictures) deletes its saved explanations, wherever the change is
  made: the editor, an import, publishing, the AI fixer, a restore. Editing a
  passage deletes those of its questions. A change of level, chapter or
  visibility keeps them.
- Under an explanation a student can press "This explanation looks wrong".
  Once per student; at most ten a day. When two students say so it is deleted,
  and the next student who asks gets a new one.
- Question bank → Check questions → **AI explanations**: what students
  reported first (with a count beside the tab and in the bell), then every
  saved explanation, by question number, newest or most shown. Read it, then
  "It is fine, keep it" or "Delete it". Nobody who asked or reported is shown.

## 1.102.0 — 8 December 2026

No migration. The AI generator and AI review, redesigned.

- AI generator: a band at the top with today's questions against the daily
  limit, how many wait for review and how many runs are not finished (press
  either to go there), and who writes and who checks.
- The run in hand is a card: its status in words (Writing, Done, Stopped), a
  large "7 of 10 saved", chips for duplicates skipped and questions failed, and
  "Review this run's questions", which becomes the main button when the run is
  done. While a run is open the form folds behind "Start another run".
- The form is in three steps. Beside each chapter, the questions the bank
  already has at each level ("12 easy · 3 medium · 0 hard", a level with none
  in amber) or "Nothing in the bank yet". Topics appear once a chapter is
  ticked. Level is four buttons, the type six cards, the count has quick
  buttons, and "More choices" (the extra instruction and the figures, as
  cards) is folded. One sentence beside the form says what will be written,
  with Generate under it; on a phone they sit at the foot of the screen.
  AI Studio uses the same form.
- The runs list: "N of M saved" with a bar and chips, "Not finished" for a run
  that stopped part way, with Resume, and the last 30 days' cost above it. On a
  phone each run is a card.
- AI review: tabs with their counts, "Write more with AI", and the page opens
  on the first tab with something in it. Filters fold away on a phone; the
  "Approve ticked" bar stays on screen.
- Each card starts with the verdict in a coloured line: "Both AIs got the same
  answer" (green), "The two AIs disagree" with both answers (red), a problem
  raised or no answer from the reviewer (amber), not checked yet (grey). The
  options are lettered, the key green and an option only the reviewer picked
  red. "Look at" lists the problems, a level the reviewer thinks is wrong and a
  question that looks like one in the bank. The solution and the formatting
  fixes are folded; Approve, Edit, Check again and Reject are at the foot.
- What is saved, the field names and Resume are unchanged.

## 1.101.0 — 8 December 2026

No migration. The import preview (after Bulk upload), redesigned.

- One band at the top: where the questions are going, the file names, and in
  large figures how many are ready to save and how many need a look, with a
  green and red bar. Small figures beside it (with figures, choices in figure,
  duplicates, options unreadable, answer key problems) turn red or amber only
  when they are not zero. "Cancel import" is at its top right and asks first.
- One bar that stays on screen: the tabs (an empty one is greyed), "Next to
  check" to jump to the next question that needs a look, More (Skip all shown,
  Un-skip all shown, AI check this batch) and "Save N questions", which counts
  only what will be saved. On a phone the tabs scroll sideways and Save sits at
  the foot of the screen.
- Each card says Ready, Needs a look or Skipped, and has a Skip switch. Its
  problems are red lines at the top. Press the letter of an option to mark the
  right answer, as in the question editor. A figure shows small with Add,
  Replace and Remove beside it; each option has "Add picture". The solution is
  folded when it is empty.
- "Commit to Database" is now "Save N questions" and "Parsed" is "Read from the
  file". What is saved, and how, is unchanged.

## 1.100.0 — 8 December 2026

No migration. The bulk upload page, redesigned, with drag and drop.

- The kind of file is three cards at the top (Word: paper and key; Single file,
  Excel or CSV; PDF read by AI), each with a line saying what it takes.
- The form is in numbered steps: where the questions go (Subject, Chapter,
  Level, and Tolerance, "only for numerical answers"), the files, and for
  Excel and PDF the two ticks. One big button reads the files; nothing is saved
  until the preview. Beside the form, "What the files need" for that kind.
- Drag a file onto its box, or press the box to choose one. A chosen file shows
  its name and size, with Change and Remove. A file of the wrong kind, or larger
  than the server takes, is named before anything is sent.
- Word: drop both files at once on either box; the one whose name says key,
  answer or solution goes to Answer key. "Swap the two files" switches them.
- A file let go anywhere else on the page no longer opens in the browser and
  loses the form. On a phone the box says "Choose a file".
- What is posted and how it is read are unchanged.

## 1.99.0 — 8 December 2026

No migration. The question editor, redesigned, with a live preview.

- Live preview beside the form: the question as a student sees it on the test
  screen, changing as you type: maths, pictures, tables, the figure, the
  options (circles for one answer, squares for several) or the answer box, and
  the passage above a passage question. A picture just chosen shows at once;
  maths that cannot be drawn shows in red. "Show the answer and solution"
  marks the right options in green and adds the solution. On a phone, Preview
  in the bar at the foot opens it full screen.
- Options: (a) to (d) are always there and must be filled; saving with one
  empty points to it. "+ Add option" adds (e) and (f), and the last extra one
  has a Remove button.
- Layout: Save, Cancel, History and "Visible to students" in a bar at the top
  that stays in sight; the form in four numbered steps (Where it goes,
  Question, Options & answer, Solution); the small previews under each option
  are gone (the live preview shows them).
- The teacher's question editor has the same design and live preview.

## 1.98.0 — 8 December 2026

No migration. The subject everywhere a chapter is chosen or shown (the list
of 16 places found after 1.97.1).

- Bulk upload (Word, Excel/CSV, PDF): a Subject box beside Target Chapter, as
  in the editor; the text "The format for the AI" names the subject ("Write
  20 Chemistry questions on …"); the preview says "Going into Chemistry ›
  chapter · course".
- Question bank: Chapter levels has the row of subjects; Passages and
  Reported questions name each one's subject.
- Attempts and Reports: a Subject filter (papers that had questions of that
  subject; on Reports its chapters and hardest questions follow), chapters
  under their subject in the Chapter list; Reports adds "Subjects, weakest
  first" and names each chapter's subject.
- Lectures (admin and teacher), staff group tests and the student's own group
  tests: chapters under their subject. The dashboard's hard chapters name
  their subject.
- Students: the notebook's chapter list, the progress map (course · subject)
  and the result's new "By subject" for a paper of more than one subject.
- With one subject every page looks as before.
- Test: `tools/test_subjects.php` (53 checks).

## 1.97.1 — 8 December 2026

No migration. Adding and changing a question with subjects.

- The question editor (and the teacher's) has a Subject box above the
  chapter: choose Chemistry and the chapter list shows only Chemistry's
  chapters; a subject with no chapters yet says so, with a link to add its
  first chapter. Choosing a chapter sets the subject. The box saves nothing:
  a question's subject is its chapter's.
- A new question may start on a subject (`question_edit.php?subject=`); each
  subject card on the Subjects page has "+ Add a question".
- The Course fills itself from the chosen chapter while it is still empty.

## 1.97.0 — 8 December 2026

No migration. Questions of every subject, not only Physics, made plain to
find and use (owner's request). Subjects existed since 1.13.0 but sat in a
tab under Courses, and the bank's pages never showed them.

- Subjects page: add a common subject (Chemistry, Biology, Mathematics,
  English…) with one press, or type any name; tick the courses that teach it;
  each subject is a card with its chapters and questions and buttons to add a
  chapter and see its questions. "Set up subjects for your courses" joins
  each known course to its usual subjects (JEE: Physics, Chemistry,
  Mathematics; NEET: Physics, Chemistry, Biology) with one press and removes
  nothing. Also reached from Question bank → Chapters (a tab and a button).
- Chapters: a row of subjects with counts; Add a chapter from a subject starts
  with that subject chosen.
- Questions list: a Subject filter (the chapter list narrows to it), each
  question's subject beside its chapter.
- Every chapter picker of the bank and the teacher panel (editor, uploads from
  Word, Excel and PDF, Check questions, Topics, Tag topics, the passage
  editor, the AI checker and its fixes, AI review, Duplicates, papers to
  print, the teacher's questions and class tests) puts chapters under their
  subject. With one subject every page looks as before.
- The dashboard's question bank card counts questions by subject.
- On this site the four courses now name Chemistry, and Biology (NEET) or
  Mathematics (JEE, BITSAT): on a live copy press "Set these up" on the
  Subjects page once.
- Test: `tools/test_subjects.php`.

## 1.96.1 — 8 December 2026

No migration. A fix.

- Institute at a glance: "Classes today" said 0 marked taught however many
  classes were taught. It looked for a status the timetable never stores
  (`taught`; a taught class is `done`). `tools/test_glance.php` now checks the
  count.

## 1.96.0 — 8 December 2026

No migration. The admin's dashboard is redesigned for the teacher who runs
the institute: fewer, clearer parts, plain words, and every part a way to the
page that deals with it.

- A greeting with what is happening now (students taking a test), and buttons
  for the commonest jobs: New question, Upload questions, New mock paper, Add
  a student, Send a message, Reports.
- A red box for what cannot wait (the default admin password, maintenance
  mode, an old backup).
- Figures: tests this week (against last week, in words), average score,
  active students, enrolled students, fees received this month, questions.
- Today: today's classes (taught, on now, not marked yet, later), teachers
  punched in and on leave, tests opening or closing this week.
- Waiting for you: a chip with a count for each kind of waiting work (doubts,
  tickets, messages, enquiry call-backs, admission forms, leave and class
  change requests, attendance corrections, challenged keys, reported
  questions, study files and lectures to approve). Question bank fixes below,
  small things folded away.
- How students scored (four bands), their answers, the week's top students,
  chapters students find hard, recent activity (tests, new students, fees,
  doubts), the question bank and the latest uploads. A long upload file name
  no longer runs out of its card.
- Every part follows Control access and the Control Panel; an admin kept to
  branches now sees only their branches' students' papers in every figure.
- Test: `tools/test_dashboard.php`.

## 1.95.0 — 8 December 2026

No migration. The last forms that sat on their pages open in a window (the
third part of 1.93.0).

- A batch's page: Add students (find and tick on the left, roll numbers on the
  right; a search comes back with the window open) and Add a teacher. The
  teacher's batch page: Add students by roll number.
- A student's fees: Add a fee by hand (title and total beside the instalments;
  a refusal brings the window back with the reason and what was typed).
- Group tests: Make a group test.
- Papers to print (editors, admins and teachers): Questions on the paper has a
  button for each way to add (at random, from the bank, a passage, from your
  own questions) and Paper details, each a window. The bank's and the
  passage's searches come back with their window open; a refused form opens
  its own window with the reason. Delete the paper is in the details window.
- Test: `tools/test_form_windows.php` covers these pages (150 checks).

## 1.94.0 — 8 December 2026

No migration. The question bank's and the teacher panel's add forms open in a
window too (the second part of 1.93.0).

- Question bank: Chapters (Add, and Edit fills the same window), Topics (add
  topics, with Suggest with AI inside), New mock test (a file it cannot read
  brings the window back with the reason and what was typed).
- Teacher panel: Homework (set and change), Notices, Lectures, Class tests (a
  new test, and Change details on the test's page), Tests on paper, Leave, an
  extra class on My classes, and Study material uploads.
- Shared with the admin: Tests on paper (add) and Report cards (a term, and the
  grades scale, now a window opened from its button above the terms).
- Test: `tools/test_form_windows.php` covers these pages, as the super admin and
  as a teacher on a batch.

## 1.93.0 — 8 December 2026

No migration. The admin's add and edit forms open in a window over their list
(owner's request: every form in a popup), instead of sitting under it.

- Batches, Calendar, Timetable (a weekly class), Recorded lectures, Enquiries
  (new enquiry), Notices, Feedback surveys (new survey), Parent meetings (a
  meeting day), Plans, Offer codes and Redeem codes, Fee structures, Income &
  expenses (an entry), Salaries (a salary profile), Teacher products and their
  codes, Posters, and the super admin's Branches.
- An Add button opens the window at once; Edit opens the page with the window
  open on that item. A refused save opens it again with the reason and what
  was typed. Without script the window is a part of the page, as before.
- Long forms are two columns in a wider window (`pp-xwide`, `pp-cols` in
  `popups.css`), so each shows whole on a computer.
- Test: `tools/test_form_windows.php`.

## 1.92.1 — 8 December 2026

No migration. Users (own accounts): Edit opens the same window as on the
Students list. Saved, you are back on the Users list with its filters and a
new password shown once (no roll number for a user); a refusal opens the
window again with what was typed. The window's pieces are shared by both lists
(`student_window_top()`, `student_window_dialogs()`); the form posts which
list it came from (`students` or `users`, anything else is the Students list).

## 1.92.0 — 8 December 2026

No migration. Adding and editing a student in a window.

- On the Students list, "Add a student" and Edit open a wide window instead of
  a page: roll number, name, phone, email, branch, type and sign-in on the
  left; batches and the password on the right. Saved, you are back on the list
  with its filters, and a new password is shown once at the top. A refusal (a
  roll number already used) opens the window again with what was typed and
  the reason, never the password.
- The Edit window links to the full page ("More") for details, documents,
  parents, plan and feature access. The full page draws the same two-column
  account fields (`includes/student_account_form.php`, one copy).
- Without script both buttons open the full page as before.
- Test: `tools/test_student_window.php`.

## 1.91.3 — 8 December 2026

No migration. Study material: the Upload / Edit file window is wide on a
computer (from 1000px): kind, show from, where, title and about on the left;
the file, the answer key of a worksheet, the picture, order and the two
switches on the right, so it shows whole without scrolling. A phone keeps one
column.

## 1.91.2 — 8 December 2026

No migration.

- Staff accounts: the Add / Edit account window is wide on a computer (from
  1000px): the details three to a row on the left, role, password and status
  on the right, so the whole form shows without scrolling. A phone keeps one
  column.
- Tests: the role access test sets the teacher users' free plan to none where
  it checks that no paper is made, and opens the AI checker part with
  `bank.mocks` for `qbank/mock_ai.php`, which needs both.

## 1.91.1 — 8 December 2026

No migration. The institute teacher's question editor (`teacher/question_edit.php`)
in the same design as the bank's: two columns, the kind of question and the
level as buttons, the option letter marks it right, labelled previews, Save,
Save and write another and Cancel on the right (a bar at the foot on a phone),
Ctrl+S, and a warning on leaving with changes not saved. A written answer still
shows only the marks it is worth.

## 1.91.0 — 8 December 2026

No migration. The question editor (`qbank/question_edit.php`) redesigned.

- Two columns on a computer: the question, its options and the solution on
  the left; on the right Save, Cancel and History (they stay in sight while
  the page scrolls), Visible to students as a switch, whether it was
  verified, then Chapter, Topic, Course and Difficulty, the AI tools and the
  students' results. On a phone it is one column with Save in a bar at the
  foot of the screen.
- The type and the difficulty are buttons. Each option's letter is the
  button that marks it right; a right option turns green with a tick. The
  line above the options says whether one or several may be right.
- The preview under the question and the solution is labelled. An option's
  preview shows only when it has maths, a picture or a table.
- An option's picture box is folded under "Add a picture" (open when the
  option has one). Picture thumbnails sit on white, so a figure shows in
  dark mode too.
- Ctrl+S saves. Leaving the page with changes not saved asks first.
- "+ Add option" names the next letter after each press.
- Field names and saving are unchanged.

## 1.90.0 — 7 December 2026

No migration. A shorter staff menu.

- The admin's menu is in groups by job: Question bank, Study material,
  Students, Communication, Classes, Tests & results, Money, Website and
  Settings, none over nine items (74 items before, about 47 now).
- Pages that belong to another are tabs above it instead of menu items:
  Institute at a glance (Dashboard); Chapter levels, Topics, Tag topics
  (Chapters); Duplicates, Reported, Recycle bin (Check questions); AI review,
  AI questions (AI generator); AI fixes (AI checker); Classes & subjects,
  Review uploads (Study material); Users, Guests, Parents, Teacher users
  (Students); Admission (Admissions); Message to many (Notices); Subjects
  (Courses); Move students on (Batches); Calendar (Timetable); Leave
  (Attendance); Key challenges (Attempts); Result sheets, Report cards
  (Reports); Fee structures (Fees); Control access (Staff); Access guide
  (Control Panel); My questions (a teacher's Class tests).
- The menu item stays marked on its tabs and counts what waits on them; the
  menu search finds an item by a tab's name. A page locked for someone is not
  a tab for them, and an item whose own page is locked gives its place to its
  first open tab.
- Renamed: Marking is Exam patterns, Messages (the contact form) is Website
  messages; Feature access moved to Settings.
- The teacher's menu is in four groups (the day at the top, My students,
  Teaching, My account) and the super admin's in four (Super admin,
  Security, AI settings, System).
- Every address is as it was; no page moved.
- Test: `tools/test_staff_menu.php`.

## 1.89.0 — 7 December 2026

Migration **095** (open `pn_db_update.php` after uploading).

- **How a paper prints, chosen per paper** (teacher accounts, under the
  paper's details and its Sections): the date of the test at the top; room
  to work after each question (none, a little, a lot); each section on a new
  page; the answer key with the worked solutions or answers only. Per section:
  the marks lost for a wrong answer, printed with its heading ("+4 for a right
  answer, −1 for a wrong answer") and as one sentence in the instructions, and
  a line under the heading. A renamed section keeps its choices; the next paper
  of a series keeps them, without the date. A paper with no choices prints as
  before.
## 1.88.0 — 7 December 2026

- **Teacher accounts build papers by level.** The quick paper takes a mix
  (Balanced 40/40/20, More easy, More hard, any level, one level, or their own
  number of easy, medium and hard), and a mix short of a level is made up from
  the others. On a paper, "Add questions by level" adds easy, medium and hard
  at once; "Choose questions yourself" filters by kind and level, says how many
  of each level the chapter has and how many are new, and marks a question used
  on another paper.
- **Questions not repeated**: every pick takes the questions never on their
  papers first, then the ones used longest ago, and says how many had been used
  (a switch on each form). Read from the papers they keep.
- **Swap, Easier, Harder** beside each question: another of its chapter and
  kind, at its level or one easier or harder, in the same place with the same
  section and marks. A passage's questions are not swapped alone.
- **Passages**: "Add a passage" puts a passage and all its questions on the
  paper.
- **The next paper of a series**: "Make the next one" on a paper and "Next"
  on each card make a paper with the same chapters, kinds, levels, sections,
  marks and details, new questions (never the last paper's) and the title's
  number moved on (DPP 07 → DPP 08). A DPP with no title is numbered after
  their last. It is one of the month's papers.
- **Chapters**: a page with each chapter's questions by level, how many they
  have used and how many are new, and "Make a paper" from it.
- **Arranging**: sections renamed, given one mark for all their questions and
  moved up or down as a whole; questions arranged easy first, by chapter or
  shuffled inside each section (a passage stays together), or put at a number.
  The list's numbers are now always the printed ones. No migration.
## 1.87.1 — 7 December 2026

- **Help & support laid out in two columns** on a computer: the form with
  your messages under it, and the ways to reach the office with the short
  answers under them, so a short card leaves no gap. The line at the top
  names only the ways the institute has set (no "call" without a number).

## 1.87.0 — 7 December 2026

- **Help & support for teacher accounts** (`tutor/support.php`, in the
  Account part of their menu): a form to write to the institute's office,
  with five topics of their own (papers, plan and payment, account and
  sign-in, something not working, something else); their name, email and
  mobile come from the account. It lands in the admin's Messages inbox
  marked "Teacher account" (editors never see it), with an email to the
  office and a copy to the teacher; the reply goes by email. Beside it the
  office's Call, WhatsApp (the teacher's name and email written in), Email
  and Address from App details, each hidden when not set; then the messages
  they sent with their state (sent, read, replied), and short answers to
  common questions. The Contact page's checks and limits apply; with the
  Contact feature off the form is gone and the numbers stay. Their messages
  are in their data download and deleted with the account. No migration.
## 1.86.0 — 7 December 2026

- **A teacher account's Buy access redesigned**: a band saying where they
  stand (free plan, or open until a day with the days left) with this month's
  papers; on the free plan, the free plan beside a plan; product cards with
  the price a month worked out, "Best value" on the lowest price a day, and
  "You have it until" on one they hold; checkout as the order beside the
  payment (code, price, discount, total, the Terms, Pay); what they bought
  with Running, Starts later or Over; and short questions. Paying, codes and
  starting a product are unchanged.

## 1.85.0 — 7 December 2026

- **A teacher account's Paper design redesigned**: four numbered parts (top
  of the paper with a logo box, layout as picture choices, foot, and what new
  papers start with: ready instruction lines and a marks switch) beside a
  whole sample page that changes as the form is filled (logo, name, line,
  instructions, one or two columns, text size, marks, footer). A save bar
  shows once something changed, with Discard. On a phone, "See the preview"
  goes to the sample page.

## 1.84.0 — 7 December 2026

- **A teacher account's My profile redesigned**: a band with their initial
  (or logo), name, institute and since when, their plan, papers made and what
  they teach, with Paper design and Settings; the details form with +91 beside
  the mobile, one-click subjects for "What you teach", the email shown locked
  (their sign-in) and Save on only once something changed; beside it the
  paper preview and the way to devices, their plan and their data.

## 1.83.1 — 7 December 2026

- A teacher account's Settings page in rows: signed-in devices beside the
  emails, recent sign-ins beside their data, and deleting the account as one
  strip under both; one column on a phone.

## 1.83.0 — 7 December 2026

- **The teacher users' panel in navy and teal**: a navy sidebar, teal for
  buttons, links and the page chosen, a navy-to-teal band on Home, and a
  light grey-blue page; the same colours deeper at night. Students' pages keep
  their own colours.

## 1.82.0 — 7 December 2026

- **Admins run teacher users too.** Teacher users, their devices and Teacher
  products moved from the super admin's pages to the admin's (Students >
  Teacher users, Plans & money > Teacher products). Two Control access parts
  say who opens them: "Teacher users" and "Teacher products"; both are open to
  admins until the super admin locks them, never to editors, and an admin kept
  to branches gets them only when the super admin gives them. The old
  addresses lead to the new pages.

## 1.81.0 — 7 December 2026

Migration: `094_tutor_sessions.sql`. Privacy Policy version 2026-12-07:
every account is asked to agree again once.

- **Settings for teacher accounts**, in place of My account: the reminder
  email on or off, the devices they are signed in on with each one's IP
  (sign one out, or every other one), their recent sign-ins with IP, device
  and way in, and their data (download, delete the account).
- **The IP of every teacher sign-in is kept and shown** to the teacher in
  Settings and to the super admin ("Devices & sign-ins" on Teacher users),
  who can sign a device or all of them out. Kept for 90 days.
- **At most 2 devices at once** (the super admin can change it). Signing in
  on another asks which device to sign out, or to cancel; the device signed
  out is told so on its next page. A device unused for 30 days frees its place.

## 1.80.0 — 7 December 2026

Migration: `093_tutor_paper_design.sql`.

- **Paper design, a page of its own** for teacher accounts: the institute's
  name and logo, a line under the name (address, phone or tagline), a footer
  line, questions in one or two columns, normal or large text, and the
  instructions and marks setting new papers start with. A preview beside the
  form changes as it is filled. Every print, PDF and free-plan view follows it.
- **My profile** is now the person only: name, mobile and what they teach.

## 1.79.0 — 7 December 2026

- **A free plan for teacher accounts.** A teacher with no plan may make 1
  paper a month (the super admin sets the number under Teacher users > The
  usual limits; 0 switches the free plan off). They see their papers and
  answer keys only inside their panel, with their name, email and mobile
  across the page; there is no Download, and printing or saving it as a PDF
  gives only a "NOT TO BE SOLD" page. A plan brings Download PDF back.

## 1.78.0 — 7 December 2026

Migration: `092_tutor_downloads.sql`.

- **Download PDF in one press** for teacher accounts: the print window opens
  by itself, the file is named after the paper ("… - Answer key" for the
  key), and a short guide says how to save it on a computer, an Android phone
  or an iPhone. Cards and the paper page lead with Download PDF; a card says
  when the paper was last downloaded.
- **Quick paper**: kind, chapters, how many questions and a level on one
  form; the paper is made and opens ready to download. A search that finds
  nothing makes no paper and uses none of the month's papers. The empty
  paper is still there, under "Start an empty paper".
- **Getting started** on a new teacher's Home: open the paper builder, put
  the institute on papers, make the first paper, download it; it goes once
  all four are done, or on Hide.
- **After buying**, the payment page leads to the first paper (or the
  papers), and Home says once what the purchase gives, with Make a quick
  paper and Download your papers.

## 1.77.0 — 7 December 2026

- **Printing is part of a teacher account's plan.** A paper, its Set B and its
  answer key print only while the teacher's access runs. Once it ends the
  print page does not open; the papers are kept and print again on renewing.
  The super admin may allow a few days after the end (Teacher users > The
  usual limits, 0 by default).
- **Free-trial prints are marked.** While a teacher is on the free trial,
  every printed page carries a faint "Free trial" mark and the foot says it
  was made on a free trial. A paid product or the super admin's own grant
  prints without it.
- **Reminders to renew.** Three days before a teacher's access ends, Home
  shows a band with the day and a Renew button, and an email goes out; once
  it has ended, a red band and one more email. Nothing is sent when the next
  product is already bought.

## 1.76.3 — 7 December 2026

- **A teacher account's papers as cards.** My papers shows each paper as a
  card: its kind, title, the name on top, questions, time, when it last
  changed, and Open, Print and Answer key (Add questions for an empty one).
  Above them: this month's papers against the limit (amber near it, red when
  used up), tabs by kind with counts, and a search by title. On a phone the
  papers come first, with "New paper" to the form.

## 1.76.2 — 7 December 2026

Migration: `091_tutor_paper_log.sql`.

- **A teacher account's papers a month can no longer be passed by deleting.**
  A paper made counts for its month even after it is deleted; before, a
  teacher could make, print and delete papers without end. Papers already
  made are counted from the start. Two presses at once cannot both take the
  last place.

## 1.76.1 — 7 December 2026

- **Teacher accounts with more than one subject.** Every chapter list for
  teacher users (the paper builder, "Start from an exam pattern", the super
  admin's chapters and a product's chapters) is grouped by course and subject
  once the chapters span more than one subject; with one subject they read as
  before.
- **A paper from an exam pattern keeps each section to its subject.** A
  Physics section is filled only from the Physics chapters ticked, never
  another subject's; with no chapter of its subject ticked the section stays
  empty and the message says so. A section of no subject takes every chapter
  ticked, as before. The super admin's pattern list names each pattern's
  subjects.

## 1.76.0 — 6 December 2026

- **Free trial for teacher accounts.** The super admin picks a product on
  Teacher products; every new teacher account gets it once, shown as "Free
  trial" with its end date.
- **Open or close many chapters at once** on Teacher users: Open all / Close
  all of a course, or of every chapter of a subject.
- **Papers from an exam pattern.** A teacher picks a pattern and chapters and
  gets a test paper with the pattern's sections, kinds of question, counts and
  marks. The super admin chooses which patterns are offered.

## 1.75.1 — 6 December 2026

- The teacher's paper builder is two columns: the paper on one side, adding
  questions on the other.

## 1.75.0 — 6 December 2026

- **Teacher accounts with a sidebar.** The teacher users' pages use the
  student site's frame: a sidebar menu on a computer, a tab bar on a phone, a
  new home page and a preview of the paper's top.

## 1.74.1 — 6 December 2026

- Doubts, Tickets and Results use the whole width of a wide screen.

## 1.74.0 — 6 December 2026

- **A Results page for students.** "Results" in the menu now opens a page of
  its own: tests finished, average score, accuracy and best score, the score
  trend, tabs by kind of test (Practice, Mock tests, Class tests, Group tests,
  Daily revision), a search by test or chapter, and every paper by month with
  its marks, a right / wrong / skipped bar and "View result". Nothing is shown
  that the result page would not show, and no score while results are hidden.
- **Tickets redesigned** for students and parents: tabs with counts, a card
  per ticket with its last message, category buttons and a photo box on the
  form, and each ticket as a conversation with Sent, Answered and Resolved.

## 1.73.2 — 6 December 2026

- **The student's Doubts page, redesigned.** Tabs with counts (All, Waiting,
  Answered, Clear), each doubt a short conversation (the question's chapter,
  what you asked, the teacher's reply first), the AI's answer folded once a
  teacher has replied, the whole question one tap away, doubts left today,
  and a tidier form with a box for photos and a count of what is typed. A
  long formula scrolls inside its box on a phone.

## 1.73.1 — 6 December 2026

- **The evening email of new study files follows the batches.** A file of a
  class kept for batches (or a file kept for one batch) is now announced to
  the students of those batches, who were left out before; each student's
  email lists only the files they can open, and a student with nothing new
  gets none.

## 1.73.0 — 6 December 2026

Migration 090 (run `pn_db_update.php`).

- **Study material by class.** The library is now filed class or exam >
  subject > chapter (Class 8 > Science > Force and Pressure), kept apart from
  the question bank. The old tree turns round by itself: "Physics > IIT-JEE
  Mains" becomes "IIT-JEE Mains > Physics", with every chapter and file kept.
  "Import from the question bank" is gone from the notes.
- **A class names its batches.** Tick 8A, 8B and 8C on Class 8 and all three
  see exactly the same files; a class with no batch ticked is for everyone who
  may read notes. A student sees only their own classes.
- **A page per kind for students.** Notes, DPP, Worksheets, Syllabus and
  Reference each have their own page under "Study material" in the menu, shown
  only once it holds a file the student may open. The staff list has the same
  tabs.
- **Worksheets with their answer key.** A worksheet is uploaded with its
  answer key as a second file, and students see the key beside it (Worksheet /
  Answer key in the reader).
- **Syllabus and references on the whole subject**, without a chapter.
- **Uploads are the editors' and admins'.** A teacher's "Upload study
  material" is off until the admin opens it under Control access.

## 1.72.0 — 6 December 2026

No migration.

- **The AI fixer on the mock test preview.** Each question has "Check with
  AI", and "Check all with AI" goes through them one by one (with Stop). The AI
  looks at the text, maths, figure and answer. Nothing changes until you press
  a button under its findings: "Use the fix" (formatting, LaTeX, spelling),
  "Use the rewrite" (read it first), "Draw a new figure" then "Use this
  figure" (for a figure that is missing or wrong; a question held back for a
  missing figure can then be saved), or "Use the AI's answer as the key".
  Each check and each drawing uses one of the day's AI checks. Shown while the
  AI checker is on and the person may use it (Control access "AI checker").

## 1.71.1 — 6 December 2026

No migration.

- **Mock tests from a file: topics as in the file.** The preview no longer
  asks to match each Topic to a chapter. Each question is filed under its own
  Topic: the chapter of that name when the course has one, else a chapter of
  that name made for it, hidden from practice, so results show each topic by
  the file's own name. A question with no Topic goes under
  "<subject> (no topic)".

## 1.71.0 — 6 December 2026

Migration 089 (`mock_papers`, `mock_paper_files`, `mock_paper_questions`;
`questions.source` takes `mock`).

- **Mock tests from a file** (Question bank > Mock tests from a file). Editors,
  admins and the super admin upload a full mock test from an Excel or CSV file
  (the same columns as Bulk upload's Excel import) for one course: NEET, JEE
  Mains, JEE Advanced, BITSAT or any other. The next page shows every question
  with its figures and maths, and matches each Topic to a chapter (exact,
  a guess to check, or choose; a new hidden chapter if none fits). Saved, the
  paper is a draft; published, its course's students see it under their mock
  tests.
- The paper is fixed: every student gets the same questions in the file's
  order, with marking per section. Its questions belong to it alone: never in
  the question bank, practice or another paper.
- A paper may have several files, one per subject (Physics, Chemistry,
  Maths), each adding its own sections. Questions and marking change only
  until a student starts it.
- Every mock paper's card now shows its subjects as badges.
- Control access part "Mock tests from a file" (editors may hold it).

## 1.70.0 — 6 December 2026

Migration 088 (`ai_chats`, `ai_chat_messages`).

- **The AI teacher's own page** (student menu > AI teacher). A student asks
  any study question in their own words, or as a photo from their book, and
  the AI explains it step by step; they ask again below the answer until it is
  clear. Earlier questions are listed beside the page and can be deleted.
  Each answer uses one of the student's AI answers for the day (Feature access
  "AI teacher answers a day"). The page is closed while one of their tests is
  running. A student of a batch can send an answer that is still not clear to
  their teacher as a doubt ("Ask a teacher").
- The photo goes to the AI and is not kept. Conversations are kept six months
  after their last message, are in the student's data download and are
  deleted with the account. The Privacy Policy says so (version 2026-12-06:
  every account is asked to agree again).
- **AI teacher chats** (Admin > Students). The office reads every
  conversation of its branches' students; each opening is noted for the super
  admin under Data views. Control access part "AI teacher chats".
- Control Panel: "AI teacher page" switches the student page and the staff
  list together; it also needs the AI teacher switched on.
- **AI use by student** (Super admin > AI use by student). How much each
  student used the AI helpers today or in the last 7, 30 or 90 days: answers,
  tokens, an estimated cost in rupees at the provider's prices, and today's
  answers used and left. Search by name or roll number.
- Also since 1.69.0: the student Profile's emails as switches, the password
  eye, "Sign out on this device", a day, night and device switch in the
  student sidebar, the Profile's Study tab, a larger calendar on a computer,
  and Conversations laid out like a messenger.

## 1.69.0 — 6 December 2026

Migration 087 (`students.welcomed_at`).

- **A welcome on the first visit** (the student dashboard). A new institute
  student or user who opens their dashboard for the first time sees a welcome
  window once, on whichever device: their first name, an institute student's
  roll number and batch, and up to six parts of the site open to them
  (practice, mock tests, class tests, timetable, homework, daily revision,
  notes and the rest), each only while it is switched on for them. A user also
  sees their tests a day and, while a plan is on sale, "See plans". The admin
  may add a message of their own, one for institute students and one for
  users, under Admin > Settings > Welcome message. Accounts already in use
  before this release are not shown it.

## 1.68.0 — 4 December 2026

No migration.

- **Access guide** (Super admin > Access guide). One page that explains every
  part of Control access (what it opens, what switching it off does, who may
  hold it, what it needs first, its pages and its value now for admins,
  editors and teachers), every Control Panel feature (on or off now, and what
  rests on it) and every Feature access value (for guests, free users,
  institute students and each plan). In Hinglish or English, with a search
  box and a print button. It changes nothing; the Control Panel and the super
  admin's Control access link to it. It also answers who approves a
  teacher's recorded lecture: an admin or the super admin, never an editor.

## 1.67.0 — 4 December 2026

No migration.

- **Recorded lectures in paid plans** (Admin > Feature access, row
  "Recorded lectures for every student"). The lectures put up for every
  student, not for one batch, now go by Feature access: on for institute
  students, off for free users and guests, and off for every plan until the
  admin ticks that plan's column. A ticked plan's card says "Recorded
  lectures". A batch's lectures stay for its students as before. With
  Recorded lectures switched off in the Control Panel nobody has them.
- The Pricing page's comparison table no longer lists a feature switched off
  for the whole site.

## 1.66.0 — 3 December 2026

Migration `086_surveys_tickets.sql`. The Privacy Policy changes (version
2026-12-03.2), so every account is asked to agree again.

- **Feedback surveys** (Admin > Students > Feedback surveys; Control Panel
  feature "Feedback surveys"). An admin makes a survey for a batch's
  students, parents or both: each teacher of the batch rated 1 to 5, "would
  you recommend us" 0 to 10, questions rated 1 to 5 and written ones. Opening
  it emails them; they answer on their Surveys page. Anonymous: who answered
  is kept apart from what they said, with no name and no time on the answers.
  Nothing shows before five answers; written answers come in no particular
  order. A teacher sees only their own average ("My feedback"), also from five
  answers on.
- **Tickets** (Admin > Students > Tickets; students and parents under
  Tickets; Control Panel feature "Tickets"). A student, or a parent about
  their child, raises a complaint or request with a category, words and up to
  three photos or a PDF. The office answers (signed "The office", with an
  email), gives it to an admin, and marks it resolved; writing again opens it
  again. The list shows the average time to the first answer and to resolve.
  A parent's ticket is not shown to the child. A resolved ticket is deleted
  12 months after its last change.

## 1.65.0 — 3 December 2026

No migration.

- **Students at risk** (Admin > Students > Students at risk; a teacher's own
  under "Students at risk", and the first few on their start page as "Needs a
  look"; Control Panel feature "Students at risk"). The students who need a
  look, each with the reasons: attendance below 75% over 30 days, an average
  under 40% over the last papers, marks fallen 10 points against the three
  papers before, no test for 14 days, two pieces of homework not handed in, a
  fee overdue for 7 days. Counted, never stored. A teacher never sees a fee
  reason; an admin sees it only with Institute fees, and only the students of
  their branches. An admin of every branch changes the limits (0 switches a
  reason off) and may tick a weekly email to admins and teachers on Monday
  mornings: counts and a link, never a name.

## 1.64.0 — 3 December 2026

Migration `085_admission.sql`. The Privacy Policy changes (version
2026-12-03), so every account is asked to agree again.

- **Admission desk** (Admin > People > Admission, Control Panel feature
  "Admission desk", off until the super admin switches it on): one form
  admits a student, with the record and photo, up to three documents, the
  batch, the parent's account, the batch's fee and the first payment. One
  press makes the account (the roll number is the admission number unless
  one is typed), shows the password once and offers the receipt. A mistake
  anywhere makes nothing.
- **Admission form on the website** (`/admission`): open only while an
  admin has opened it for at least one batch, on Control access or under
  Admission, "Forms from the website". The applicant gives the student's
  and a parent's details, a photo and, if they have it, a marksheet, and
  proves their email with a code. The form then waits for the office: the
  applicant and staff are emailed, and the bell says so. Opening a form
  fills in the desk with it; admitting copies its photo and marksheet to the
  student. Refusing needs a reason, which is emailed. Only an admin of every
  branch opens or closes the form; an admin kept to branches ticks their
  own batches.
- Forms are deleted six months after their last change, and a refused
  form's photo and marksheet straight away. The Privacy Policy says so.
- Tests: `tools/test_admission.php`, `tools/test_admission_public.php`.

## 1.63.1 — 1 December 2026

No migration.

- The installer now asks for PHP 8.1 or newer, not 8.0. The code has used
  8.1's `never` return type and `array_is_list()` for a while, so a server
  on 8.0 passed the installer's check and then failed on every page.
  `INSTALL.md` and `pn_db_update.php` say 8.1 too. A live site on 8.2 is
  not affected.
- Tests: `tools/test_all_pages_http.php` opens every page as every kind of
  person (1,015 pages) looking for PHP errors, and
  `tools/test_content_reach_http.php` checks who sees notes, DPPs and
  lectures uploaded by staff and teachers, before and after review.

## 1.63.0 — 30 November 2026

No migration.

- One Sign in page for students, parents and teachers, with a tab for each,
  at the site's address `/signin`; one Create an account page, with Student
  account and Teacher account, at `/signup`. A tab shows only while that way
  in is switched on. Each tab keeps its own checks, and every old address
  (`student/login.php`, `parent/login.php`, `tutor/login.php`) still works.
- The homepage now offers three ways to start: Sign in, Create an account and
  Continue as a guest. The menu and footer have one Sign in.
- Beside the form on a computer, the panel speaks to the person signing in:
  students, parents or teachers.
- The Teacher tab is for teachers outside the institute; it points the
  institute's own teachers to the staff sign-in, which stays separate.

## 1.62.0 — 30 November 2026

Migration `084_parent_from_student.sql`: run `pn_db_update.php` after
uploading.

- A student under 18 who makes an account and gives a parent's email gets
  that parent their own parent sign-in. The agreement form now asks for the
  parent's email and mobile in two boxes (either is enough) and says what the
  email is for. The parent is emailed which address to sign in with.
- The parent sees nothing of the child, and gets no alert, until they sign in
  with the code sent to that email and confirm that they are the child's
  parent or guardian (their own agreement is kept). "Not my child" takes the
  link off, and the account with it when nothing else is left.
- The parent sign-in page says which email to use, and answers a mobile
  number plainly: signing in by mobile waits for an SMS provider.
- Students have a Parent tab on their Profile: who can follow them, whether
  each has confirmed, and adding or taking off a parent they named. One the
  institute added stays.
- Staff see on the student's page and the Parents list who joined each parent
  and who is still waiting; adding the same email there confirms it for the
  parent.
- The Privacy Policy says how a parent named by a student is handled
  (version 2026-11-30): every account is asked to agree again at its next
  visit.


## 1.61.4 — 30 November 2026

No migration.

- The parent sign-in (`parent/login.php`) is offered where a parent looks
  for it: under the choices on the homepage, in the phone menu and the footer
  of every public page, in the "For parents" part of About, and on the student
  sign-in and sign-up pages. Shown while Parents is on in the Control Panel;
  the footer used to show it only once a parent account existed.
- On a phone, the menu of the public pages scrolls inside itself, so the
  sign-in buttons at its end can always be reached.
- The "Not you? Change details" line under "Welcome back" on the homepage no
  longer shows a strip of the card's coloured frame above it.


## 1.61.3 — 29 November 2026

No migration.

- With group tests switched off in the Control Panel, a group test's shared
  link now answers "not available" to everyone. Before, only a signed-in
  account was turned away; a guest or someone not signed in could still open
  the link and see the test's name and time.


## 1.61.2 — 25 November 2026

No migration.

- Conversations, on the staff side, follow the dark theme: the list and the
  open conversation were drawn white on the dark page. Students and parents
  see them as before.
- On the New message and reply forms, "(optional)" stays on the line of its
  label.
- The calendar on the admin's and the teacher's Calendar pages follows the
  dark theme too; it had the same fault.


## 1.61.1 — 24 November 2026

No migration.

The Questions list on a phone.

- The filters fold behind one "Filters" button (it says how many are set),
  with New question beside it; opened, they sit two to a row.
- Each question is a card: the tick box, number, type, Edit and Del on top,
  then the question, its chapter and its level. The same cards show on a
  tablet with the menu open, wherever the list is too narrow for the table.
  A computer screen keeps the table as before.
- The bar for ticked questions, the page numbers and the preview window fit
  a phone. The bar for ticked questions no longer shows to someone who may
  not use any of its actions.

## 1.61.0 — 24 November 2026

**Migration 083** (run `pn_db_update.php`).

Teacher users: offer codes, study notes in a product, Sign in with Google.

- Offer codes for teacher products, made by the super admin on Teacher
  products (a percentage or rupees off, for chosen products or all, between
  dates, uses in all and per teacher). Teachers type one at checkout and see
  the new price before paying; a use counts only once the money is paid, and
  a code that takes off the whole price starts the product at once. Plan
  codes and product codes are kept apart: the admin's Offer codes page shows
  and makes plan codes only.
- A product can include study notes: its buyers read the notes open to
  everyone (never a batch's) in the sections ticked, on the site with their
  name and email across each page; downloads only where a note allows. Notes
  appears in their menu while such a product runs.
- "Continue with Google" on the teacher sign-in, once the Google keys are
  saved: their own account (joined by Google, or by its email the first
  time), or a new one after sign-up. Never a student's account, and never an
  account joined to a different Google login.
- The Privacy Policy names Google for teacher accounts (version
  2026-11-24.2), so everyone is asked to agree again.

## 1.60.0 — 24 November 2026

No migration.

Institute at a glance: the owner's page of the month.

- A new page beside the Dashboard: admissions (institute students, new ones,
  enquiries and how many were admitted, follow-ups due, users), money (fees
  received against the month before, fees still to pay and overdue, plans
  sold, income, expenses and what is left over), attendance (students' share
  this month, the batches lowest first, teachers punched in and classes
  today) and results (tests finished, the average score, the last six months,
  batches lowest first, class tests waiting to publish).
- Each figure comes from its own page and links to it; nothing is kept here.
  Arrows show an earlier month.
- An admin kept to some branches sees their branches. A part shows only while
  its feature is on and the person may open its page; a new Control access
  part, "Institute at a glance", locks the page itself.

## 1.59.0 — 24 November 2026

No migration.

Control Panel presets; reports, notices and group tests for branch admins.

- Control Panel, "Start from a preset": Coaching institute, School or
  Government exam test series switch many features at once. "See what
  changes" lists every switch that would move, and nothing changes until
  Apply. A preset never touches the outside services (lectures, Zoom, SMS and
  WhatsApp, online fees, teacher users), the AI or branches. The preset that
  fits the Site profile is marked. Each use is a line in Staff activity.
- An admin kept to some branches can now use Reports (the overview and its
  CSV, a paper's report, the batch result sheet, the AI batch summary),
  Notices (only to their own batches) and Group tests (the ones they made and
  their students' own; inviting and standings show their own students only),
  each kept to their branches. Users, guests, Contact messages and the
  site-wide settings stay with an admin of every branch, unless the super
  admin opens one for them.

## 1.58.0 — 24 November 2026

**Migration 082** (run `pn_db_update.php`).

Badges.

- Students with an account earn badges by what they do: their first test,
  100, 500 and 1,000 questions answered, 7 and 30 days in a row, full marks in
  a test of 10 or more questions, first place in a mock paper, class test or
  group test that five or more sat (once it has finished; equal best scores
  share it), and ten lectures watched through. Each is earned once.
- Badges in the menu shows them all, earned with the day or how far along
  ("64 of 100"); the dashboard shows the latest; the inbox says "New badge".
  Teachers see a student's badges on their page, parents on their dashboard.
- Nothing that tells a mark is given while results are hidden. Nothing to buy
  or win, and marking never reads them. A Control Panel switch (Badges) turns
  them off; what was earned is kept.
- The nightly job gives the first places settled by tests that finished that
  day. Lecture progress and badges now go with a student's row if it is ever
  removed.

## 1.57.0 — 24 November 2026

**Migration 081** (run `pn_db_update.php`).

Teachers' lectures with review, and how much each student watched.

- A teacher adds a recorded lecture for a batch they teach (Lectures in their
  menu): an unlisted YouTube link or a video id on the institute's host, as
  the admin does. It waits for an admin, who approves it or sends it back with
  what should change; the teacher reads the reason. A teacher the admin trusts
  can publish without review (Control access).
- How much was watched: the lecture page listens to the YouTube and Bunny
  Stream players and keeps each ten-second piece played through; skipping
  ahead does not count. 90% is "watched". The student sees a bar on each
  lecture and "Continue from" where they stopped; the teacher and the admin
  see every student of the batch. VdoCipher's player does not say how much
  was played, so there only opening it is shown. Parents do not see it.
- The admin's bell says when a teacher's lecture waits; the teacher's says
  when it was approved or sent back. It is in the student's data download and
  goes when the account is deleted. The Privacy Policy says so (version
  2026-11-24), so students are asked to agree again.

## 1.56.0 — 24 November 2026

No migration.

Questions from a PDF, read by the AI.

- Bulk upload, "PDF (read by AI)": the PDF opens in the browser, the pages to
  read are ticked (a page of answers is marked "Answer key"), and each goes to
  the AI as a picture, one call a page. The AI copies out the questions,
  options, any answer or solution the page prints, and where each figure is;
  the figure is cut from the page. It never works a key out: a question with
  no printed answer is flagged.
- Everything waits in the same preview as Word and Excel, with the AI label
  and hidden until shown; each card has its page beside it to compare, and
  "AI check this batch" gives a second model's view of the keys.
- The server never stores or opens the PDF itself. At most 100 pages a day;
  it needs the AI checker on.

## 1.55.0 — 24 November 2026

**Migration 080** (run `pn_db_update.php`).

Strict mode, grades on report cards, passages on printed papers, list match.

- Strict mode, a switch on a pattern's test screen: the paper is sat in full
  screen; leaving it covers the paper until the student goes back and is
  counted (shown to staff beside tab switches); right-click and copying are
  off. Nothing is handed in for it, and an iPhone, which cannot go full
  screen, is told so. Both test screens.
- Report cards: grades from one scale for the site (CBSE nine-point, A to F,
  or the institute's own), off until chosen, worked out with each card.
- Papers to print: a bank passage goes on whole, printed once above its
  questions; Set B moves it as one block.
- The question editor's "List match (List-I / List-II)" writes a matching
  question as a table and four coded options, single correct, as JEE Advanced
  and NEET ask it. No new question type.

## 1.54.0 — 24 November 2026

**Migration 079** (run `pn_db_update.php`).

A key put right and the papers marked again; a window to challenge a key.

- Each answer remembers the key it was marked with. A result shows that key,
  and says so when the question's key has since changed (before, it showed
  today's key beside marks given with the old one).
- Mark papers again (from a key challenge, or the editor's notice when closed
  papers carry an earlier key): the papers that carry the question, by test, all ticked to begin
  with; with a new key (saved into the question too), "either of two answers
  is right", or a bonus of full marks to everyone who sat it. "Check what
  changes" first; every changed answer keeps its old marks, students see the
  change and the reason under the question and in their inbox.
- Class tests: "Key…" beside each question lets the teacher do the same for
  the test's papers, before or after publishing; the pool question takes the
  new key too.
- Keys open to challenge: hours after a scheduled mock paper closes (or a class
  test's results are published). Students challenge a key from their result,
  up to 10 a paper, in writing; results say Provisional until the window ends
  and every challenge is answered, then Final. Staff see counts, reasons and
  words, never who sent them; accepting is marking again, rejecting needs a
  word students read. Admins answer mock papers' (Key challenges, in the
  menu and the bell), teachers their class tests'.

## 1.53.0 — 24 November 2026

**Migration 078** (run `pn_db_update.php`).

What students' answers say about each question.

- Each question's figures, worked out every night by the backup cron job (or
  with "Work them out now" under the Questions list): how many sat it, the
  share who got it right, the time spent, how often each answer was picked,
  and how well it tells the strongest students from the weakest. A student's
  first paper with a question counts, not a retry or practice of an old
  mistake.
- "Key in doubt": with 20 or more who sat it, most of the strongest students
  picked one other answer. It is listed under "Has problem", filtered on the
  Questions list, and given a full look by the AI checker. Nothing changes by
  itself; the level the results suggest is a hint only.
- The Questions list shows the figures under each level and the answer bars in
  Preview; the editor shows them above the form.
- Exam patterns: "Questions" opens a sat paper's questions as its sitters
  answered them. A class test's page has "Question by question".

## 1.52.0 — 24 November 2026

No migration.

Repeats are told apart from questions that are only alike, everywhere; CSV
files import.

- Duplicates page, the editor's warning and "Has problem" now call two
  questions the same only when no sign, decimal or symbol differs, as the
  import preview has since 1.51.0. A class test's own copies are no longer
  listed or deleted there.
- A new "Alike" tab on the Duplicates page: the same words with other numbers,
  the same wording with another sign, and (for one chapter) most of the words
  reworded. Nothing there is deleted in bulk.
- The editor saves a question that is only alike with a note naming the
  other, and an opened question lists what in its chapter repeats it or is
  like it.
- Import preview: a question alike one in the chapter gets a note naming it;
  inside the file, questions that only change each other's numbers are summed
  up in one line above the cards.
- Bulk upload, Single file: a CSV saved as "CSV UTF-8" (comma, semicolon or
  tab; Excel's Unicode text too) reads like the .xlsx. Excel's plain CSV is
  refused, as it garbles √ and °; a value Excel made a date or 1.02E+15 is
  flagged.

## 1.51.0 — 23 November 2026

No migration.

Questions, answers and solutions from one Excel file.

- Bulk upload, Single file (Excel): an .xlsx with one question on a row. The
  columns are found by their names; single, multiple and numerical questions;
  figures as SVG code in their own columns. The same preview and commit as
  Word. What cannot be read faithfully is flagged, never mended.
- "The format for the AI" on that page is the text to give the AI, so the file
  it writes reads without hand work.
- Such questions get the AI label and come in hidden (both can be unticked).
  After checking, "Show to students" on the Questions list shows the whole
  import at once, except questions with a missing figure or sent back.
- Import preview: questions that differ by a sign, a decimal or a symbol are
  no longer called duplicates (Word imports too).
- The Questions list's "Word import" source now reads "File import".

## 1.50.1 — 22 November 2026

No migration.

- A salary slip's amount in words no longer reads "rupees only only".
- The salary test chooses months that have no salary run yet, so it also runs
  on a copy that holds real months.

## 1.50.0 — 22 November 2026

**Migration 077** (run `pn_db_update.php`).

Staff salaries.

- Plans & money, Salaries: how each staff member is paid, from a day on: a
  fixed sum each month, by teaching hours, or by classes taught, with fixed
  allowances and deductions, and approved unpaid leave cut.
- Each month is worked out as a draft from the classes marked taught and the
  leave; add a bonus or an advance recovered with a note, then make it final.
  Mark each slip paid and it goes on the income and expense book under
  Salaries.
- Slips print on A4. Each staff member sees their own final slips (My salary
  slips, in their menu).
- Salaries are shut for admins until the super admin opens them under Control
  access. PF, ESI, TDS and professional tax are not worked out here.
- Control Panel: Staff salaries.
## 1.49.0 — 22 November 2026

**Migration 076** (run `pn_db_update.php`).

The income and expense book.

- Plans & money, Income & expenses: enter money spent (rent, electricity,
  stationery, marketing...) or received outside fees and plans, under a head,
  with how it was paid, to or from whom, and a photo or PDF of the bill.
- An entry is never changed: a wrong one is cancelled with a reason and stays
  on the book, struck out. Both are in Staff activity.
- The month's statement: fees received and plans sold are read where they are
  kept (nothing is entered twice), with other income and expenses by head, the
  net, last month beside it, and a CSV.
- Heads can be added, renamed and switched off. An admin kept to some branches
  sees and enters only those branches' money.
- Control Panel: Income and expenses. Control access: Income and expenses.
## 1.48.0 — 22 November 2026

**Migration 075** (run `pn_db_update.php`).

Late fees.

- A fee structure can carry a late fee: a fixed sum on each instalment still
  unpaid a number of days after its due date, once per instalment, up to a most
  per account. It is copied to each student's account, where it can be changed.
- Late fees are added every morning and become part of what is owed: payments
  fill instalments and late fees in date order, online payments include them,
  and receipts count them.
- A late fee is never deleted: the admin waives it with a reason, and both
  entries stay (in Staff activity).
- Fee reminders say when a late fee will be added. Students and parents see
  late fees and the rule on their fees page.
## 1.47.0 — 22 November 2026

**Migration 074** (run `pn_db_update.php`).

Institute fees paid online.

- Students and parents pay fees through the same Razorpay or PayU account as
  plans: the next instalment, everything overdue, or the whole balance. The
  institute bears the gateway's charge.
- The money is recorded on the fee account only after the payment company
  confirms it, with the next receipt number of the same series, once even if
  the confirmation arrives twice. The receipt goes by email to whoever paid and
  to the student.
- Fees, Paid online (admin): every online fee payment, accounts that received
  more than they owe (to return), a payment that did not reach its account
  (put it there), and refunds (the receipt is reversed).
- Plan revenue and the plan Payments page leave fee payments out.
- Control Panel: Online fees (off until switched on; needs Payment settings).
  Privacy Policy updated; every account is asked to agree again.
## 1.46.1 — 22 November 2026

No migration.

- Parents' pages on a phone: the links (Inbox, Messages, Calendar, Meetings,
  My account) are one row that scrolls sideways, under the name and Sign out,
  instead of three rows.
- A meeting's room shows as typed ("Room 2", not "room Room 2") on the
  parent's and teacher's pages and in the reminder email.

## 1.46.0 — 22 November 2026

**Migration 073** (run `pn_db_update.php`).

The institute calendar, and parent-teacher meetings.

- Calendar (Courses & batches, Calendar): holidays, exams and events for
  everyone, a branch, a course or one batch. Students, parents and teachers
  each see their own calendar.
- On a holiday the batches it is for have no classes: the timetable shows the
  day as a holiday, teachers cannot mark those classes, no "today's classes"
  email names them, and the teacher's report does not count them as missed. No
  class can be added or moved onto a holiday. Taking the holiday off brings the
  classes back.
- Parent meetings (Students, Parent meetings): make a day for every batch or
  one, add each teacher with their hours, and open it; the parents are emailed.
  Each parent books one time with each of their child's teachers and can cancel
  until booking closes, and is reminded the day before. Online meetings carry a
  link. Calling a day off tells the parents who booked.
- Teachers see their own list of who booked: the student's name, roll number
  and batch, never the parent's details.
- The inbox tells students and parents of new calendar entries, and parents of
  a meeting to book.
- Control Panel: Calendar and Parent-teacher meetings (on until switched off).
  Control access: Calendar and Parent meetings for admins, Parent meetings for
  teachers. Privacy Policy updated (meeting bookings); every account is asked to
  agree again.
## 1.45.0 — 22 November 2026

**Migration 072** (run `pn_db_update.php`).

An inbox for students and parents, and messages to many at once.

- Students have an Inbox (a bell in the top bar and in the menu): homework set
  or checked, a class cancelled, a class test set or its result out, a doubt
  answered, a fee due soon or late, notices, report cards, marks on paper and
  unread messages, newest first. Opening it marks everything seen.
- Parents have the same for each child, with absent marks, in the top bar.
- Admins can send one message to many (Students, Message to many): a batch's
  students or parents, every institute student or parent, or enquiries in a
  state, as a notice in the app, an email, or both. The page shows how many it
  reaches before sending. Emails carry the link to stop them, and the site
  sends at most 500 a day this way. Kept to the admin's branches; every message
  is listed on the page and in Staff activity.
- Control Panel: Message to many (on until switched off). Control access:
  Message to many for admins. Students can switch these emails off on the
  Profile.
## 1.44.0 — 22 November 2026

**Migration 071** (run `pn_db_update.php`).

Messages inside the app.

- Teachers write to the students of their batches and to those students'
  parents; students and parents write to their teachers and to the office.
  Admins write to anyone of their branches and to teachers, and can read every
  conversation about a student (each reading is noted for the super admin).
- Nobody is shown a mobile number or an email: a parent appears as "parent of"
  the student, staff as teacher or office.
- Up to three photos or PDFs with a message. New messages appear every 30
  seconds while the page is open, in the staff bell and as a count in the
  student and parent menus, and by email at most once an hour per conversation
  (can be switched off on the Profile).
- Written to the office: any admin of the student's branch can answer. An admin
  can close a conversation and open it again (in Staff activity). Students and
  parents can send up to 30 messages a day.
- Control Panel: Messages (on until switched off). Control access: Messages for
  teachers, Conversations for admins. Privacy Policy updated; every account is
  asked to agree again.
## 1.43.1 — 22 November 2026

No migration. Two fixes found by the full check after 1.43.0.

- Teacher accounts (outside teachers): signing up without ticking the
  agreement, or giving a logo that is not a picture, showed an error page
  instead of saying what was wrong. Every teacher-account page now shows the
  message (since 1.35.0).
- My report / Teacher report: a weekly class added to the timetable without a
  first day was counted in the weeks before it was added, as "day passed, not
  marked". Those weeks are no longer counted.

## 1.43.0 — 22 November 2026

**Migration 070** (run `pn_db_update.php`).

A new year: move a batch's students on.

- Courses & batches > Move students on: choose the batch, the batch they go
  to (or make a new one there, on the same course), tick the students (or none
  for everyone) and whether to switch the old batch off once everyone has
  moved.
- Their attendance, marks, fees and report cards in the old batch stay as they
  are. Fees are not moved: apply the new batch's fee structure under Fees.
- Every move is listed on the page and in Staff activity.
## 1.42.0 — 22 November 2026

**Migration 069** (run `pn_db_update.php`).

A student's documents, and ID cards.

- Student page (admin): Documents. Add a marksheet, birth or transfer
  certificate, a photo ID (as a picture only) or another document as a PDF or
  picture; mark it checked against the original; delete it. The student sees
  them on the Profile and parents on their dashboard; neither can change them.
  Every step is in Staff activity.
- Students > ID cards: choose a batch, the last day and the students, then
  print eight cards to an A4 page (or save as PDF): photo, name, roll and
  admission number, batch, course, last day and emergency number, with your
  logo and contact number.
- Privacy Policy: names documents. Every account is asked to agree again.
## 1.41.0 — 22 November 2026

**Migration 068** (run `pn_db_update.php`).

A student's full record, and who opened it.

- Student page (admin): Details with date of birth, gender, address, school
  and class, admission number and date, emergency contact and photo. An
  admission number is made when you give an admission date with no number
  (Settings: how numbers start); a student admitted from an enquiry gets one
  at once. The CSV import takes these too.
- Teachers see a student's photo on their student page, nothing else of the
  details. Students see their details on the Profile and correct their own
  address, school and class.
- Super admin: "Who opened records" lists each time staff opened a student's
  page, window or paper. Kept 24 months.
- No Aadhaar or other identity number is kept. The data download has the
  record; deleting an account empties it and deletes the photo. Privacy Policy
  updated; every account is asked to agree again.
## 1.40.0 — 22 November 2026

No migration.

The teacher's own report, a permission for sheets, and a full record of teachers' work.

- My report (teachers): the month in one place. Classes in the timetable,
  taught, cancelled and any whose day passed with nothing marked; extra and
  covered classes; teaching hours, late starts and early ends; days at work
  and leave; study material, homework set and checked, doubts answered and how
  fast, notes on students, class tests and tests on paper.
- Attendance (admin): a Teacher report tab shows the same for any teacher.
- Control access: "Download sheets" for teachers (on by default) decides
  whether a teacher may download the batch report as CSV.
- Staff activity now records a teacher's uploads and deletions, homework set,
  changed or deleted, classes marked, extra classes, and every mark changed
  after it was first given (homework, attendance, written answers), notes on
  students, and class tests sent or cancelled.
## 1.39.0 — 22 November 2026

**Migration 067** (run `pn_db_update.php`).

Homework and class tests for chosen students, topic-wise tests, reminders, and doubts with pictures.

- Homework and class tests: "Only some students" ticks the students the work
  or test is for; nothing ticked means the whole batch, as before. Only they
  see it, sit or hand it in, are counted, emailed and have it on their report
  card.
- Class tests: add bank questions from one topic of a chapter.
- Students are emailed when homework or a class test is set for them, and a day
  before it is due or closes if they have not done it (each can be switched off
  on the Profile).
- Doubts: a student adds up to three photos or PDFs; a student of a batch can
  also ask about a subject (and a chapter) without a test question. The
  teacher's reply can carry its own photos or PDF and a video link. The student
  marks a doubt clear. Teachers see how many they answered and how fast.
- Privacy Policy: names doubt pictures and the new emails. Every account is
  asked to agree again.
## 1.38.0 — 22 November 2026

**Migration 066** (run `pn_db_update.php`).

Teachers: a punch for each class, and requests to move a class or have a substitute.

- Punch page: today's classes, each with Start class and End class. The
  location is taken at the press, as for the day's punch, which stays as it
  was. A class started more than 5 minutes late or ended 5 minutes early is
  marked; the admin changes the minutes on Attendance. Nothing is refused for
  it, and marking a class Taught still works without these punches.
- Teaching hours count a class from its start to its end punch; a taught class
  without them counts its timetable time and shows "no punch". The hours page
  lists class by class; the admin's sheet adds late, early and no punch.
- Forgot a class punch? Ask the admin on the punch page; it is added when they
  approve it.
- My classes: "Ask to change" on a class still to come, to move it to another
  day and time or to have a substitute. The admin approves or refuses on
  Timetable; a moved class is cancelled with a word saying where it went, and
  the new class appears for the batch.
- The timetable refuses a clash: the same batch, the same teacher, or the same
  room of a branch at overlapping times. Clashes already there in the next two
  weeks are listed on Timetable.
- Students get an email when a class of theirs is cancelled or moved, and one
  email each morning with the day's classes (both can be switched off on the
  Profile).
## 1.37.0 — 21 November 2026

**Migration 065** (run `pn_db_update.php`).

Teacher products: teacher users buy access.

- Super admin > Teacher products: add what teachers can buy, with its price,
  days, papers a month, questions a paper and, if you like, only some chapters
  (none ticked: every chapter open to teachers). Take one off sale; one nobody
  bought can be deleted.
- Teachers see the products under Buy access and pay online through the same
  Razorpay or PayU set up for students' plans. Access starts when the payment
  is confirmed, and a receipt is emailed. Buying the same product again adds its
  days after the one held; two products run together (their papers a month add
  up).
- Give a product by hand (paid at the office, a trial) with a reason, or end a
  purchase today; both are in Staff activity. The access you set yourself on
  Teacher users still works beside products.
- Teachers' payments are listed on the Teacher products page and are not
  counted in Revenue or the admin's Payments, which stay for students' plans.
- Terms: a part for teacher accounts (papers are for their own students; the
  questions are not to be resold). Privacy Policy: names what they buy. Every
  account is asked to agree again.
- Not yet: offer codes for products, and notes inside a product.
## 1.36.0 — 21 November 2026

**Migrations 063 and 064** (run `pn_db_update.php`). 1.35.0 and 1.36.0 go out
together.

Teacher users' papers.

- Super admin > Teacher users: tick the chapters teachers may use (none until
  ticked; only chapters wholly the institute's own should be sold), and give a
  teacher access to the paper builder until a day, with papers a month and
  questions a paper (their own, or the usual limits set on the same page).
- Teachers then build papers under My papers from those chapters only, at
  random or by hand, with sections and marks, and print them, Set B and the
  answer key. A question fixed in a coming group test is never offered.
- The printed paper carries the teacher's own institute name and logo, and a
  small line at its foot naming them as its licensee.
- When access ends, new papers and questions stop; papers already made still
  print.
## 1.35.0 — 21 November 2026

**Migration 063** (run `pn_db_update.php`).

Teacher users: the first part of selling to teachers outside the institute.

- Teachers sign up and sign in at tutor/ with a code sent to their email;
  there is no password. They give their name and the institute name printed on
  their papers, upload a logo, and agree to the Privacy Policy and the Terms.
  The same email can also be a student's; the two accounts stay separate.
- Their home says what is coming (papers from the bank, then products to buy).
  They download their data or delete their account at any time.
- Super admin > Teacher users: every teacher user, with closing an account
  (with a note) and opening it again.
- Off until switched on in the Control Panel (Teacher users). The Privacy
  Policy names teacher accounts (version 2026-11-21.8).
## 1.34.0 — 21 November 2026

**Migration 062** (run `pn_db_update.php`).

Checking questions: one person writes, another verifies.

- Question bank > Check questions: one question at a time with its key and
  solution, and Verified, Send back (with a note) or Skip. Nobody is offered a
  question they changed last.
- A question sent back shows the note in the Questions list, in the editor
  and on its writer's bell. Any change to what a student sees (text, options,
  key, solution, pictures) takes a verification off, so it is checked again; a
  change of level, chapter, topic or visibility does not.
- The Questions list filters by Verified, Not checked yet and Sent back.
- Admin Settings > "Only checked questions in papers": when on, practice,
  mock, group and class test papers and papers to print draw only verified
  questions. It is off until the admin turns it on.
## 1.33.0 — 21 November 2026

**Migration 061** (run `pn_db_update.php`).

A topic on each question of the bank.

- The question editor has a Topic box with the chapter's own topics. The
  Questions list filters by topic (or "No topic yet") once a chapter is chosen,
  shows each question's topic, and can set the topic of many ticked questions.
- Question bank > Tag topics: a chapter's questions without a topic, twenty at
  a time, to put on their topics. "Suggest with AI" fills in the choices for a
  person to check; nothing is saved until Save.
- Results show "By topic" when a paper's questions have topics, and a
  teacher's batch report lists the weakest topics.
- An approved AI question keeps the topic it was written for; publishing to
  the live site carries the topic by name.
## 1.32.0 — 21 November 2026

**Migration 060** (run `pn_db_update.php`).

Report cards: a batch's term on one page per student.

- Admins (Courses & batches > Report cards) add a term for a batch with its
  first and last day. Each card is worked out from what the app already holds
  in those days: published class tests and offline tests (marks by subject and
  in all, absences shown), rank in the batch, attendance and homework.
- Teachers of the batch write a remark on each card (My batches > Report
  cards). The admin publishes the cards when they are ready.
- Students (Report cards) and parents (their dashboard) then open and print
  their own card, A4, with the institute's name and logo, a note for every
  card and places to sign. Staff print one card or the whole batch.
- The Privacy Policy names report cards (version 2026-11-21.7): every account
  is asked to agree again at its next sign-in.
## 1.31.0 — 21 November 2026

**Migration 059** (run `pn_db_update.php`).

Papers to print: one paper builder for editors, admins and teachers.

- Question bank > Papers to print (editors and admins) and My batches > Papers
  to print (teachers): start a DPP, practice paper or test paper, then add
  questions at random from a chapter (kind, level, how many) or tick them from
  the bank; teachers can add their own questions too. Sections, marks and the
  order are set on the same page.
- Print opens the paper on A4 in two columns with the institute's name and
  logo, the time, maximum marks, instructions and a name line; maths and
  figures print as on screen. Save as PDF from the print window for a file.
- Set B prints the questions and options in another order, with its own answer
  key. The answer key page adds every worked solution.
- Questions fixed in a group test still to come are never offered, so a
  printed paper cannot give it away.
## 1.30.0 — 21 November 2026

**Migration 058** (run `pn_db_update.php`).

Offline tests: marks of tests sat on paper in the classroom.

- Teachers (My batches > Offline tests) and admins (Courses & batches >
  Offline tests) add a test for a batch: subject, the day it was held and
  what it was out of. Marks are typed on one sheet (absent, and a remark the
  student sees) or taken from a list copied from a spreadsheet or a CSV file.
- Students and parents see nothing until the results are published. Then the
  student sees their marks, rank among those who sat it, the class average and
  the remark under Test marks, and the parent on their dashboard.
- A teacher's student page shows the student's tests on paper; the bell tells
  a teacher when typed marks wait to be published.
- The Privacy Policy names these marks (version 2026-11-21.6): every account
  is asked to agree again at its next sign-in.
## 1.29.1 — 21 November 2026

No migration. Fixes found by a whole-site check of every role's pages.

- The admin dashboard no longer waits three to five seconds for the count of
  questions with a problem: the count is worked out once for all staff (by the
  five-minute mail job, or the Questions list) instead of in each admin's own
  session.
- Result page: "Where the marks went" says "not fully right" instead of
  "wrong", since it counts part-right answers (a written answer marked 4 of 5,
  a JEE Advanced multiple with part marks) as well.
- Test screen (Modern): the palette and counts change the moment an answer is
  picked or typed, not only on moving on. On the last question, where Save &
  Next is greyed out, an answered question showed as not answered.
- Posters: no PHP warning in the error log when a save is refused.

## 1.29.0 — 21 November 2026

**Migration 057** (run `pn_db_update.php`).

Outside services, each **off until the owner switches it on** in the Control
Panel, with its details on the super admin's new Integrations page (keys
stored encrypted).

- Recorded lectures (Courses & batches, Recorded lectures): an unlisted
  YouTube link, or a video on Bunny Stream (signed links that run out) or
  VdoCipher (DRM, the student's name drawn on the video). Students of the
  batch watch under Lectures, with their name and roll number over the player.
- Zoom classes: a teacher makes a Zoom meeting for a class from My classes;
  its link goes on the class. When the cloud recording is ready, Zoom tells
  the site and the recording goes straight to Bunny Stream and becomes a
  lecture of the class's batch.
- SMS and WhatsApp to parents: the absent alert also goes to the parent's
  mobile through MSG91 (DLT template) or the WhatsApp Cloud API.
- The Privacy Policy names these providers (version 2026-11-21.5): every
  account is asked to agree again at its next sign-in.
- Not built: GST tax invoices (they need the institute's GSTIN and its
  accountant's rules).

## 1.28.0 — 21 November 2026

**Migration 056** (run `pn_db_update.php`).

- Enquiries, under Students: people who asked about joining, from a walk-in,
  a call, a referral or the Contact page ("Make it an enquiry" on Messages).
- Each enquiry has its story of calls and notes, the next follow-up day, a
  demo class, who looks after it, and "lost" with a reason. Follow-ups due
  today or earlier are listed and counted in the bell.
- Admit: choose the batch and a roll number; the student account is made at
  once (its password shown once) and, with the parent's email, the parent
  account too.
- An enquiry that does not join is deleted 24 months after the last note.
  The Privacy Policy says so (version 2026-11-21.4): every account is asked
  to agree again at its next sign-in.
- Control Panel switch: Enquiries and admission. Control access part:
  Enquiries.

## 1.27.0 — 21 November 2026

**Migration 055** (run `pn_db_update.php`).

- Institute fees, under Plans & money. Fee structures: a batch's fee with its
  instalments and due dates; Apply gives every student now in the batch an
  account.
- A student's fee page: record money received at the office (cash, UPI,
  cheque, bank transfer, card, with the reference), which fills the
  instalments in due-date order and makes a numbered receipt to print, with
  the amount in words. A fee can also be added by hand.
- A payment is never changed or deleted: a mistake is undone by a reversal
  with a reason, a credit note with its own number. Discounts need a reason.
- Fees: every account with what is paid, left and overdue, and the money
  received between two days, each with a CSV.
- Students see their fees and receipts under Fees; parents see them on their
  dashboard. Both get an email three days before an instalment is due and
  the day after, while it is unpaid.
- Control Panel switch: Institute fees. Control access part: Institute fees.
- The Privacy Policy names fee records (version 2026-11-21.3): every account
  is asked to agree again at its next sign-in.
- Not yet: paying fees online, late fees and GST invoices.

## 1.26.0 — 21 November 2026

**Migration 054** (run `pn_db_update.php`).

- Parent accounts. On a student's page, under Parents and guardians, staff add
  a parent: name, email, mobile if wanted, and how they are related. One
  parent can have several children. The parent is emailed how to sign in.
- Parents sign in at the parent sign-in page with a code sent to their email
  (no password). They see only their own children, and of each only what the
  child sees: attendance, the week's classes, homework, results the child may
  see, the teachers' notes the child sees, and notices. Never a teacher's name.
- A parent is emailed when their child is marked absent from a class.
- Parents can download what is kept about them and delete their own account.
  Taking the last child off a parent, or erasing the child's account, deletes
  the parent's account.
- Admins see every parent under People, Parents. Teachers never see parents.
- Control Panel switch: Parent accounts. Control access part: Parents.
- The Privacy Policy names parent accounts (version 2026-11-21.2): every
  account is asked to agree again at its next sign-in.

## 1.25.0 — 21 November 2026

**Migration 053** (run `pn_db_update.php`).

- Written answers in class tests. A teacher writes a "Written answer"
  question with the marks it is worth and a model answer.
- Students type the answer, or add up to three photos of their working; the
  test screen makes each photo smaller before it goes up. A paper with a
  written question is sat on the Modern screen.
- The teacher (or an admin) gives marks and a word for each answer on Check
  written answers; the paper is added up again at once. Results can be
  published only when every written answer has its marks; students then see
  their marks, the word ("From your teacher") and the model answer.
- Photos are kept where only the student, the test's teacher and the admin
  can open them, and are deleted with the account.
- The Privacy Policy names written answers (version 2026-11-21): every
  account is asked to agree again at its next sign-in.

## 1.24.0 — 21 November 2026

**Migration 052** (run `pn_db_update.php`).

- Teachers keep their own questions (My questions): single correct, one or
  more correct and numerical, with maths, a figure and a solution. They stay
  out of the question bank, practice, mock papers, the daily set and other
  teachers' tests.
- Teachers build class tests (Class tests) for their batches from their own
  questions and at random from the bank, with their own marking, and send
  them for a window of time. Times and wording can change until the test
  opens.
- Students of those batches find them under Class tests and sit each once on
  the usual test screen. Their marks, answers and solutions stay hidden until
  the teacher publishes the results after the test closes; each student is
  then emailed. A class test does not count towards the day's test limit.
- Admins see every teacher's class tests under Tests & results, Class tests,
  with papers and results, and can publish results too.
- Control Panel switch: Class tests. Control access parts: Class tests
  (teachers and admins).
- Fixed: a few labels on the staff activity log and Control access showed
  `\x27` in place of an apostrophe.

## 1.23.0 — 20 November 2026

**Migration 051** (run `pn_db_update.php`).

- Teachers ask for leave (Leave): kind, days or half a day, and a reason; they
  can withdraw it until it begins.
- Admins approve or refuse it under Courses & batches, Leave, then put a
  substitute on each of the teacher's classes in those days, or cancel a class
  with a word for the students.
- A substitute sees the class under My classes ("Covering for …"), marks it
  and takes its attendance; its hours count as theirs. Students see the
  substitute's name in their timetable.
- Leave days show on My hours and in the monthly teaching hours sheet.

## 1.22.0 — 20 November 2026

**Migration 050** (run `pn_db_update.php`). The Privacy Policy changes, so
every student account is asked to agree again at its next visit.

- Teachers punch in and out (Punch in / out). The phone is asked for its
  location once, at the press, and the punch is checked against the branch's
  location and radius (set under Branches). A punch away from the branch or
  without a location is still saved, and shown to the admin.
- A forgotten punch is asked for; the admin approves or refuses it.
- Teachers take attendance in each class from My classes (present, absent,
  late, excused), on the day and two days after; later changes go to the
  admin as requests.
- Teachers see their month (My hours): classes taught, teaching hours, time
  at work.
- Admins have Attendance under Courses & batches: punches, corrections,
  teaching hours by month with a sheet to download, and students' attendance
  by batch.
- Students see their mark on each class and their attendance share on their
  Timetable page.
- Punch locations are cleared after 12 months.
- Fix: a class with no teacher named stayed open to every teacher of the
  batch only until one of them marked it.

## 1.21.0 — 20 November 2026

**Migration 049** (run `pn_db_update.php`).

- Timetable: the admin sets each batch's weekly classes (Courses & batches,
  Timetable): day, time, subject, teacher, room and a live class link.
- Teachers see their classes week by week (My classes), mark each taught
  (chapter and topic) or cancelled (with a word for the students), change the
  live link and add extra classes.
- Syllabus progress: teachers mark the chapters of their batches in progress
  or done; students and the admin see how far each batch has got.
- Students get a Timetable page and Today's classes on the dashboard, with a
  Join live class button from 15 minutes before a class.
- The Control Panel has a Timetable switch; Control access has parts for
  teachers' classes and syllabus, and the admin's timetable.

## 1.20.0 — 20 November 2026

**Migration 048** (run `pn_db_update.php`). Upload `uploads/homework/` (with
its `.htaccess` and index.html) too.

- Homework: a teacher sets work for one of their batches (Homework), with a
  due time, optional marks and an optional sheet. The batch's students see it
  under Homework and hand it in as photos or a PDF, or write the answer.
- The teacher checks each one with marks and a word, or sends it back to do
  again. Late work is refused or kept and marked late, as the teacher sets.
- Admins see every batch's homework under Courses & batches, Homework. The
  Control Panel has a Homework switch; Control access has a part for teachers
  and one for admins.
- Homework handed in is in the student's data download and is deleted with
  the account.

## 1.19.0 — 20 November 2026

**Migration 047** (run `pn_db_update.php`).

- The notes library is now the study library: each file has a kind (notes,
  DPP, worksheet, syllabus, answer key, reference), can be for one batch
  only, and can be hidden until a time (an answer key after the test).
- Teachers upload study material for their batches (Study material). An
  upload reaches students only after an admin or an editor approves it on
  Review uploads; sent back, the teacher sees why. A trusted teacher can be
  allowed to publish without review under Control access.
- Students see the kind on each card, and only their own batch's files.

## 1.18.0 — 20 November 2026

**Migration 046** (run `pn_db_update.php`). Upload `uploads/staff/` (with
its index.html) too.

- Substitute teachers: put a teacher on a batch From and Until a date; the
  batch is theirs only on those days.
- A teacher's reports and a student's weakest chapters count only the
  subjects that teacher teaches.
- Needs a look, on the teacher's start page: students with no test for a
  week, marks falling, or a low average.
- Notes on a student: the teacher writes, the admin reads them all on the
  student's page, and the student sees a note only when the teacher ticks
  "Show this to the student", as from their teacher.
- Notices: a teacher posts notices to their own batches' dashboards.
- The start page shows the five latest papers, with See all.
- Teacher profile: photo and qualification. The admin sets the staff ID,
  joining date and employment on the Staff page.

## 1.17.0 — 20 November 2026

**Migration 045** (run `pn_db_update.php`). Nothing changes until the super
admin switches branches on.

- Branches, for an institute with several centres (Super admin menu,
  Branches). Each has a name, short code, address, phone, and optionally its
  location and a radius, used later for the teachers' punch in and out.
- Switched on, the batch, student and staff forms ask for the branch, and
  the Students list can be filtered by it. The student CSV can carry a
  branch column.
- Tick branches for an admin on the Staff page and that admin sees only
  those branches' students, batches, papers and doubts. Admin pages that
  cannot tell branches apart yet are locked for them unless the super admin
  opens one for that admin under Control access.
- Switched off (the default), nothing says "branch" anywhere.

## 1.16.0 — 20 November 2026

**Migration 044** (run `pn_db_update.php`).

- The teacher's panel. My batches opens each batch's students with their
  tests and average; a student's page shows their papers, marks over time
  and weakest chapters; each finished paper opens question by question,
  with the time taken, how sure they were and what they say went wrong.
- Batch report: weakest chapters, the questions most often got wrong, and a
  CSV of each student's line.
- Doubts: a teacher answers the doubts of their own students, in the
  subject they teach in that batch. The admin's Doubts page shows who
  answered each, and how many each staff member answered and how fast.
- Students see a reply as from their teacher; the reply email no longer
  names the staff member who wrote it.
- With "Put students in their batches" open under Control access, a teacher
  adds institute students to their batches by roll number and takes them
  out.
- The teacher's bell shows new doubts and papers from their students.
- A teacher never sees a student's mobile number or email.

## 1.15.0 — 20 November 2026

**Migration 043** (run `pn_db_update.php`). Upload the new `teacher/` folder
and `config/config.php` too.

- Institute teachers. The admin makes a teacher on Staff (role Teacher),
  with an optional mobile and a line about them. A teacher signs in at the
  staff sign-in page, with the same security as other staff (sign-in
  history, lock after wrong tries, email code when switched on).
- A teacher works at `/teacher/`: My batches (each batch, the subjects they
  teach there, and how many students), and My profile (name, mobile, a line
  about them, password). Students, tests and doubts follow in the next
  update.
- Put a teacher on a batch, for one subject or every subject, from the
  batch's Students page.
- Control access has a Teachers column. Teachers start with their own
  students, doubts, attempts and reports open, and putting students in
  batches, the question bank and notes locked; the admin opens what each
  teacher needs. A teacher never sees a student's mobile or email.
- The super admin can limit active teachers (Admins page, Staff limits).

## 1.14.0 — 20 November 2026

No migration. Upload `.htaccess` with the rest: the new addresses live there.

- Each role has its own address. Editors work at `/editor/`, admins at
  `/admin/` with the question bank at `/admin/qbank/`, the super admin at
  `/superadmin/` (`/superadmin/admin/`, `/superadmin/qbank/` too). Student
  pages are `/guest/`, `/user/` or `/student/` as the person signed in is.
- Old links, bookmarks and emails keep working: they open the page at the
  person's own address.
- The super admin signs in at `/superadmin/login.php` (the old
  `/super/login.php` works too), open in maintenance mode as before.
- Nothing about who may open what changes: every page checks it as before.

## 1.13.0 — 20 November 2026

**Migration 042** (run `pn_db_update.php`). Every student's batch is
copied over by it; nothing else changes until staff use the new parts.

- Batches are now classes: each may have a course, a session (2026-27),
  start and end dates and a note for staff.
- A student can be in several batches (a regular batch and a crash course).
  Tick them on the student's Edit page, or open a batch's Students page to
  add students by ticking or by pasting roll numbers, and to take them out.
  The record that a student was in a batch is kept.
- Everything tied to a batch counts every batch a student is in: tests set
  for batches, notices, mock paper emails, result sheets, the leaderboard,
  group test invites, the AI batch summary and the Students list filter
  (which shows "+1 more" for a second batch).
- Courses and subjects are the admin's now (they were the super admin's):
  a new "Courses & batches" group in the menu. The super admin can lock
  them for admins under Control access. The old addresses forward.

## 1.12.0 — 20 November 2026

**Migration 041** (run `pn_db_update.php`).

- Control access (Admin menu): the admin locks and unlocks parts of the
  staff side for editors — the question bank as a whole, or only
  editing, deleting, Word import, chapters, reported questions, history,
  publishing, the demo test, the AI generator, checker and tools, notes.
  The super admin has an Admins column too, for every part of the admin
  side (students, users, guests, batches, doubts, attempts, reports,
  plans, the blog, settings and the rest).
- An admin can give editors only what they can open themselves; a part
  the super admin locks for admins is locked for editors too.
- One person: open or lock any part for a single editor or admin, until
  a date or for ever. "Access" beside each account on Staff and Admins.
- A locked part leaves the menu, the bell and the Questions list's
  buttons; its pages say it is locked. Nothing is deleted.
- Everything is open until someone locks it, so an updated site works as
  before.
- Staff activity (Super admin menu): every change to access, who made
  it, when and from which IP. Never deleted on a schedule.

## 1.11.0 — 18 November 2026

**Migration 040** (run `pn_db_update.php`).

- Email log (Super admin menu, super admin only): every email the site
  sends, sent, waiting or failed with the mail server's reason; filters
  by status, kind, address and dates; View opens one email. Send again
  for a failed email, Cancel for a waiting one, Send waiting now.
- Emails sent at once are recorded too: sign-in codes (only the fact,
  never the code), staff sign-in alerts, test emails and a parent's
  notice. Copies are deleted after 30 days, as before.
- The mail job (cron/mail.php) records when it last started, finished
  and how it last failed. The Email log shows a card when it has never
  run, is failing or has not finished for 15 minutes, with the command
  for hPanel.
- Notification bell in the staff top bar, with a red count; it opens a
  small list in place. Editors see question reports and AI fixes
  waiting; admins also new users, doubts, messages, payments and group
  tests not sent; the super admin also staff sign-ins, locks, unknown
  usernames, failed emails and a stopped mail job. Opening it marks all
  read. "See all" lists the last 14 days.
- Links to the Email log from Sign-in & email and the dashboard.

## 1.10.2 — 17 November 2026

No migration.

- Staff sign-in no longer fails with "Something went wrong" when the
  server still has a `config/config.php` from before 1.10.0. Upload the
  new `config/config.php` all the same.

## 1.10.1 — 17 November 2026

No migration.

- Staff security: when Sign-in & email is set to keep mail on the server
  (logs/mail-outbox), the test email now says it was not sent, instead of
  "check your inbox", and does not count as a test; Settings warns that
  emails are not going out, and sign-in codes cannot be switched on
  until real sending (SMTP) is chosen.

## 1.10.0 — 17 November 2026

**Migration 039** (run `pn_db_update.php`).

- Staff security (Super admin menu, super admin only): every staff
  sign-in and failed try, with when, the IP and the device, a tab per
  account (a new account gets one by itself), Unknown names (usernames
  that are no account) and every try from one IP. Passwords are never
  kept, right or wrong.
- History is never deleted by itself. The super admin deletes one
  account's, the unknown names', or everyone's (all, or older than a
  day), after typing DELETE; each deletion is kept, with who did it.
- Five wrong passwords or codes lock an editor's or admin's account for
  30 minutes, from anywhere, even against the right password; the page
  says to contact the super admin, who can unlock it at once (Staff
  security, or the dashboard). A super admin is locked only from the IP
  that got it wrong. The wait after wrong tries is now 30 minutes.
- Emails to the super admin's own address (Staff security > Settings):
  every staff sign-in, their own too, with the time, IP, device and page,
  and "New IP" the first time from an address; every lock; and usernames
  that are no account, summed up at most once an hour.
- Sign-in code by email: after the password, every staff account types a
  code sent to its own email. Off until switched on, which waits until
  email works, a test has arrived, every active account has an email and
  the super admin has made recovery codes. Recovery codes (ten, shown
  once) sign the super admin in when the code will not come or the IP is
  locked. `'staff_2step' => false` in `config/credentials.php` switches
  codes off from the server.
- Staff accounts have an email (Staff page, Add an admin).
- Admins page: the last sign-in's IP. Dashboard: staff sign-ins, failed
  tries and locked accounts in the last 24 hours.

## 1.9.7 — 17 November 2026

No migration.

- Staff menu on a phone (editor, admin, super admin): the menu opened
  from the top bar now scrolls. It had grown as tall as its items, past
  the foot of the screen, and with the page held still under it the
  lower items could not be reached.

## 1.9.6 — 17 November 2026

No migration.

- Modern test screen: on the last question Save & Next is greyed out,
  since there is no next and every choice is already saved; Submit is
  beside it in the phone bar and in the panel on a computer. In a paper
  timed by section this is the section's last question. The Exam Center
  screen is unchanged: there Save & Next is how an answer is saved.

## 1.9.5 — 17 November 2026

No migration.

- The last question's buttons read Save & Next and Mark for Review &
  Next again, on both screens (1.9.2 had made them Save & Submit and
  Mark for Review). Submit is now always in sight on a phone (1.9.4), so
  the second way was not needed.

## 1.9.4 — 17 November 2026

No migration.

- Test screen on a phone: a Submit button is always in sight in the
  bottom bar, beside Questions; before, it was only inside the Questions
  sheet. It opens the same summary first, so nothing is handed in by
  one tap. In a paper timed by section it reads Next section, as the
  sheet's button does.

## 1.9.3 — 17 November 2026

No migration.

- Test screen on a phone: the Questions sheet was 28px wider than the
  screen and the question numbers sat in a narrow block on the left. The
  sheet now fits the screen, the numbers fill its width, and the name,
  the legend, the numbers and Submit line up on both sides.

## 1.9.2 — 17 November 2026

No migration.

- Test screen: on the last question, Save & Next now reads Save &
  Submit. It saves the answer and opens the summary, so a student on a
  phone sees how to finish (Submit was only inside the Questions sheet).
  Mark for Review & Next reads Mark for Review there. In a paper timed
  by section, the last question of an earlier section reads Save.
- The summary before submitting fits a phone screen (down to 320px)
  without scrolling sideways; each section shows its number of questions
  beside its name.

## 1.9.1 — 17 November 2026

No migration.

- Every page now tells the browser that no other site may show it in a
  frame (against clickjacking), not to guess file types, and to send
  only the site's address as the referrer. Over HTTPS it also tells the
  browser to use HTTPS for a year.
- Pages no longer announce the server's PHP version.
- A leftover diagnostic page (`qbank/chapter_probe.php`) is removed.
  Delete it from the server too.

## 1.9.0 — 16 November 2026

Migration 038 (`pn_db_update.php`).

- The AI fixer finds more:
  - a wrong solution or a wrong option, offered as a proposal to read;
  - a key the AI disagrees with, with "Use the AI's answer as the key"
    (one question at a time, a copy kept first; papers already sat keep
    their marks);
  - a missing or wrong figure. SVG figures are now read too.
- Figures are drawn only when a person presses "Draw new figure", since
  each drawing costs a call. "Use new figure" adds it, and "Remove old
  figure" takes the wrong one out; the AI never removes a figure itself.
  Revert undoes every part of a fix.
- Questions list: tick up to 50 questions, choose "Fix with AI", and add
  what you doubt. Each gets the full check, even if it was checked
  before.
- The AI checker (Question bank → AI → AI checker) is now open to editors
  and admins; it was a super admin page. "Quick check first" reads 8
  questions in one call and gives the full check only to those it doubts
  and to those the free checks flag. A chapter where most questions are
  right costs about a third of a full check.
- AI fixes: "One at a time" shows a single question; deciding it brings up
  the next.

## 1.8.0 — 16 November 2026

No migration.

- Control Panel (super admin): eighteen features, each with an on/off
  switch: daily revision, group tests, notebook, progress map, doubts,
  rank and leaderboard, Exam Center screen, study notes, posters, AI
  teacher, AI generator, AI fixer, plans and payment, offer and redeem
  codes, blog, course pages, pricing page, contact page. Off: gone from
  every menu, its pages and emails, for students, admins and staff; the
  super admin can still open it to prepare it. Nothing is deleted.
  Switching off something in use asks first.
- The admin dashboard in the shadcn style.
- Question figures on the result page and notebook keep their own size
  and shape (a small graph was stretched across the page).
- The guest form, staff sign-in and maintenance page load the newest
  stylesheet after an update (the guest form's day/night switch did
  nothing until the browser's copy was cleared).

## 1.7.0 — 16 November 2026

**Migration 037** (run `pn_db_update.php`). Upload the folder
`assets/vendor/pdfjs/` too (PDF.js, the notes reader; it is not in Git).

- Study notes. Editors and admins upload notes (PDF, Word, PowerPoint,
  Excel or pictures, up to 25 MB) under Notes, filed by section, category
  and chapter; "Import from the question bank" makes the folders in one
  go. The eye opens a PDF or picture in a window.
- The super admin switches notes on for students (App details, Features;
  off until then). Institute students and every plan get them (Feature
  access, Study notes); free users see the chapters locked, with the way
  to a plan.
- Students read PDFs on the site, on a phone too, with their name and roll
  number faintly across each page. A PDF or picture is read-only unless
  staff allow downloads; other files download. Files are never at an
  address anyone can share.
- Covers: a PDF's first page, made in the browser at upload or with
  "Covers from PDFs"; "AI cover" draws one with the title (looked at first,
  kept only on "Use this cover"); otherwise a cover in the section's colour.
- The result page links the notes for the paper's chapters, weakest first;
  a notes chapter joined to the bank offers "Practise this chapter".
- A daily email of new notes (from 6 in the evening), with a Profile switch.
- The Privacy Policy now names the notes a student opens and the Contact
  page; every account is asked to agree to it again at its next visit.
- Feature access shows Daily revision set and Group tests: saving the page
  had quietly switched the daily set off and lifted the group-test limit.
- The student pages (dashboard, practice, notes, result, profile, sign-in)
  wear the homepage's Midnight Pro look, day and night. The test screens
  keep their light exam look.
- For other institutes' copies: the Terms name the courts of the
  institute's own city (Site profile), not Delhi; payment references start
  "OR", not "PN"; the sign-in panel counts the copy's own questions.
- The Error log shows a line repeated within a minute once, with its count.

## 1.6.0 — 16 November 2026

**Migration 036** (run `pn_db_update.php`).

- Signed-in devices: a student or user can be signed in on two devices
  at most (Feature access, Devices). A third sign-in asks which device
  to sign out; nothing is signed out without asking. Each device keeps
  the IP it signed in from and the one it was last seen from, and a
  sign-in without a valid IP is refused.
- Profile > Devices lists the student's own devices and signs one out;
  a new password signs out every other device. A sign-in from a new
  browser can send the optional "new device" email.
- Staff: an eye button on Students and Users opens the account's
  details, its devices with their IPs and its recent sign-ins, and can
  sign a device or all of them out.
- Revenue (super admin): paying users, income, the best-selling plan,
  new users and who paid, for a period of your choice, with charts.
- Super admin overview: a health check (backups, errors, email,
  payments, setup files left on the server) and the work waiting for
  someone.
- Redesigned: every super admin page (forms open in windows), Staff
  accounts (a paged table), Reports overview (charts), Settings, Exam
  patterns and the pattern editor, Group tests, Posters, the blog list
  and editor, and the AI generator (a paged list of runs).
- AI costs are shown in rupees. The Duplicates page's pager fits and
  stays on its page. The blog's pictures can be downloaded on Backup.

## 1.5.0 — 15 November 2026

**Migration 035** (run `pn_db_update.php`).

- Time for each section (Marking, Minutes): give every section of a
  pattern its own minutes and the paper is sat section by section, as in
  IBPS PO prelims. When a section's time is up the next opens at once and
  the last cannot be opened again; the server keeps the clock, so a
  phone that sleeps or loses signal cannot stretch a section.
- Optionally, a student may end a section early with Next section.
- Both test screens show the section's time, lock the other sections,
  and hand the paper in from the last section. The instructions page
  lists each section's minutes.
- Patterns without section minutes, practice papers of another length
  and group tests keep one clock, as before.

## 1.4.0 — 15 November 2026

**Migration 034** (run `pn_db_update.php`).

- Course plans (Plans): tick the courses a plan is for, or none for
  every course. Existing plans are for every course, as before. A user
  whose plan is not for a course gets the free account's limits in that
  course's tests, and is told why. Still one plan at a time.
- Plan cards, checkout, pricing and the course pages say which courses a
  plan is for; the student's Plans page shows plans for their course
  first.
- Reports by course: a course filter on Attempts and Reports, a
  "By course" table (papers, students, average, chapters, questions,
  plan holders) and a Course column in the CSV; Users can be filtered by
  the course their plan is for.
- Renaming a course now also moves the course a student prepares for.

## 1.3.0 — 15 November 2026

**Migration 033** (run `pn_db_update.php`).

- Course pages (Students, Course pages): one public page per course at
  `courses/<slug>`, written by an admin or the super admin: heading,
  summary, text, facts, questions and the official website. A page is
  published only with the date its facts were checked, which it shows.
  The site adds the live counts, the course's chapters and buttons to
  practise that course and sit its mock papers.
- A course with no page starts from a draft made from what the site
  knows; "Write a draft with AI" fills the form and saves nothing.
- `courses/` lists every published page; it joins the menu, the sitemap
  and `llms.txt` once a page is published. A new install's homepage shows
  the course cards where the exam tabs were.
- The practice page opens on the course named in its link.

## 1.2.0 — 15 November 2026

No migration.

- Site profile (Super admin, Site profile): choose the kind of institute
  (JEE/NEET, school, government exams, one subject, other) and it sets up
  the subjects and courses, each course with its own practice marking
  (SSC CGL +2/−0.5, IBPS PO +1/−0.25, RRB NTPC +1/−0.33, classes +1/0).
  Lists exactly what will change before applying; safe to run again;
  never deletes anything a student has used.
- A practice paper for a course uses the practice pattern filed under
  that course.
- AI helpers name the question's own subject and course instead of
  "physics for JEE/NEET". Cached student explanations are made again
  once.
- A new install's public pages are worded from its own subjects and
  courses; the exam-pattern pages, study guide, sample question and
  marks calculator are left out there. An existing site keeps its pages.
- No other institute's name as a fallback anywhere.

## 1.1.0 — 15 November 2026

**Migration 032** (run `pn_db_update.php`).

- Courses: the exams and classes a copy teaches are now a list the
  super admin keeps (Super admin, Courses): name, short name, badge,
  colour, group and the subjects each teaches. Renaming a course changes
  it everywhere at once; one in use is switched off, not deleted. The
  four existing exams are carried over as they were.
- The exam list is no longer written in the code (`CATEGORIES` is gone).
- Staff limits: the super admin can cap active admins and editors
  (Super admin, Admins).
- Course colours are generic (green, blue, purple, orange, rose,
  indigo, gold, grey).

## 1.0.0 — 15 November 2026

The first numbered version: everything built up to migration 031.

- Question bank with four question types, Word import, revisions,
  recycle bin and the AI helpers (generator, fixer, studio).
- Test engine with the Modern and Exam Center screens, resumable
  papers, server-side marking and JEE Advanced part marks.
- Student accounts, guests, sign-in codes, Google sign-in, consent and
  the personal-data rights of the DPDP Act.
- Daily revision set, notebook, doubts, group tests, posters.
- Feature access per kind of student, paid plans, online payment
  (Razorpay, PayU), offer and redeem codes.
- Public site: homepage, feature pages, blog and contact form.
- Install kit: `install.php` sets up a new copy on an empty database;
  `lib/Migrator.php` runs migrations for both install and update.
