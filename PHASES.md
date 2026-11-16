# Making the app ready for any client: Phases 0 to 5A, and 1.6 to 1.9

This file records what was built to turn the Physics Navigator test
portal into one app that can be installed for any institute: a physics
teacher, a school, or a government-exam coaching, and what came after.
It covers November 2026, versions 1.0.0 to 1.9.0, and migrations 032 to
038.

The detailed rules for each feature are in `AGENTS.md`, the per-version
notes are in `CHANGELOG.md`, and installing and updating a client copy is
described in `INSTALL.md`. This file is the overview that ties them
together.

---

## How the app is sold and installed

- **One copy per client.** The owner installs a separate copy of the app
  on each client's own server, by hand ("Model A"). Clients do not share
  a database.
- **Roles stay as they were:**
  - one super admin (the owner, or the person they choose);
  - one admin by default, with more if the super admin adds them;
  - a few editors;
  - many students.
- **What decides what a copy looks like.** The client type is not fixed in
  code. A copy becomes a JEE/NEET site, a school site or an SSC site from
  its Site profile, its courses and its settings.
- **This site.** The original Physics Navigator site is never changed by
  any of this. Its pages, prompts and limits read exactly as before.

---

## The versions at a glance

| Version | Phase | Migration | What it added |
|---|---|---|---|
| 1.0.0 | 0 | — | Numbered app, Migrator, installer, release builder |
| 1.1.0 | 0 and 1 | 032 | Staff limits; courses instead of a fixed exam list |
| 1.2.0 | 2 | — | Site profile wizard; no "physics" in AI or fallbacks; generic public pages |
| 1.3.0 | 3 | 033 | Course pages written by the institute |
| 1.4.0 | 4 | 034 | Plans for chosen courses; reports by course |
| 1.5.0 | 5A | 035 | Time for each section |
| 1.6.0 | — | 036 | Signed-in devices with their IP; Revenue; super admin health check; staff pages redesigned |
| 1.7.0 | — | 037 | Study notes; Midnight Pro student pages; the small items made generic |
| 1.8.0 | — | — | Control Panel: site-wide on/off switches for 18 features; iPhone and iPad layout |
| 1.9.0 | — | 038 | AI checker for editors and admins: wrong solutions, options, keys and figures; ticked questions; a quick check first |

Every phase was planned first and built only after the owner approved it.
Every schema change was approved before it was made. Each task went into
its own commit.

---

## Phase 0: the install kit (1.0.0, 1.1.0)

**Why.** A client copy had to be installable on an empty server and
updatable later, without anyone editing SQL by hand.

### Migrations runner (`lib/Migrator.php`)

- One runner is used by both the installer (every migration, on an empty
  database) and `pn_db_update.php` (only the migrations still missing).
- No table records which migrations have run. A migration counts as done
  when the table or column it creates exists. Every migration therefore
  adds a line to `Migrator::MARKERS`.
- A lock (`GET_LOCK`) stops two runs from overlapping.
- `pn_db_update.php` refuses an empty database and points to the installer
  instead. It supports `--dry`. It travels by hand and is never committed.

### Installer (`install.php`)

- It is standalone: it never loads `config.php`, and its syntax works on
  PHP 7 up to its own PHP 8 check.
- **Steps:**
  1. A server check.
  2. The database login, which is tested, after which an app key is made
     and `config/credentials.php` is written. If the file cannot be
     written, its text is shown for pasting by hand.
  3. The institute and the owner.
- **Safety rules:**
  - It works only on a database with no tables, so it can never touch a
    site in use.
  - The owner step needs proof of owning the server: the same browser
    session that entered the database login, or the database password
    typed in again.
  - The seeded `admin` / `123456` account becomes the owner's super admin.
  - Once installed, it answers 403 to everyone except the browser that
    installed it, which gets a button to delete the file.
- It replaces `setup_check.php`, which was deleted.

### Version and release

- `config/version.php` holds the version. It is shown on the super
  admin's dashboard and in the staff footer.
- `CHANGELOG.md` gets an entry with every release.
- `tools/build_release.php` writes
  `../pn-mcq-releases/pn-mcq-<version>.zip` from an allowlist of folders.
  - Credentials, `tools/`, `.git`, database dumps and Word files are always
    left out.
  - Any new top-level folder is reported until someone adds it to the list.
- `RELEASE.md` goes inside the zip; the server never serves `.md` files.
- `INSTALL.md` has the step lists for a new client and for an update.

### Staff limits (`lib/StaffLimit.php`, Super admin → Admins)

- Settings `staff_max_admins` and `staff_max_editors` (empty means no
  limit) match a client's package, such as "one admin, three editors".
- Only active accounts count, and super admins never count.
- These are refused when the role is full: a new account, a disabled
  account switched back on, or a role change into that role. An account
  already counted can always be edited.
- Lowering a limit switches nobody off.

### Housekeeping

- Uploaded posters and blog pictures are kept out of Git.

**Tests:** `test_migrator.php` (a fresh install matches this machine's
schema column for column), `test_install_http.php`, `test_release.php`
(builds the zip, installs from it and signs in), `test_staff_limits.php`.

---

## Phase 1: courses (1.1.0, migration 032)

**Why.** The four exams (NEET, JEE Mains, JEE Advanced, BITSAT) were
hard-coded in `config.php` as `CATEGORIES`. A school or an SSC coaching
could not use the app without code changes.

- **Tables.** `courses` (name, short name, badge, colour, group,
  description, order, on/off) and `course_subjects` (which subjects each
  course teaches). Only `lib/Course.php` reads and writes them.
- **Course names.** `courses.name` is the same value already stored in
  every `category` column, so no existing row was rewritten. The four
  exams were carried over unchanged.
- **Renaming** (`Course::save()`) moves the name in one transaction in all
  of these places:
  - the nine tables that have a `category` column;
  - the shared-bank setting;
  - since 1.4.0, also `students.course`.
- **Switching off and deleting.** A course in use is switched off, never
  deleted. Students see active courses only; staff see every course, with
  "(off)" next to switched-off ones.
- **`CATEGORIES` removed.** The question bank, chapters, the pattern
  editor, shared banks, and the student practice and mock pages all read
  the list from the database now.
- **Colours.** Course colours became generic tokens (green, blue, purple,
  orange, rose, indigo, gold, grey) instead of one colour per exam.
- **New page: Super admin → Courses.** The super admin adds, edits,
  switches off and deletes courses here, and can see where each course is
  in use.

**Tests:** `test_courses.php`, `test_courses_http.php`, plus the existing
exam, bank and practice tests.

---

## Phase 2: Site profile and removing "physics" (1.2.0)

**Why.** A copy for another institute still talked about physics, JEE and
Delhi: in AI prompts, fallback names and public pages.

### Setup wizard (`lib/SiteProfile.php`, Super admin → Site profile)

- **Kinds of institute:** JEE/NEET coaching, school or tuition, government
  exams, one subject, or something else.
- **Presets.** Each kind ticks its usual subjects and courses. Every
  course a preset adds gets its own practice pattern with that exam's
  marking:

  | Course | Practice marking |
  |---|---|
  | SSC CGL, SSC CHSL | +2 / −0.5 |
  | IBPS PO | +1 / −0.25 |
  | RRB NTPC | +1 / −0.33 |
  | Classes 6 to 12 | +1 / 0 |

- **Review, then apply.** "Review changes" lists exactly what will happen,
  and "Apply" does exactly that.
  - It adds what is missing and switches off what was unticked.
  - It deletes only a course that nobody has used.
  - It can be run again at any time.
- **Settings it writes:** `site_type`, `site_city`, `site_about`,
  `site_setup_at`.
- **When it appears.** A copy made by the installer shows a banner until
  the wizard has been run. An older copy, such as this site, is never
  asked.
- **Practice patterns.** `Pattern::resolvePracticePattern()` now prefers a
  practice pattern filed under the course before the old name rules.

### AI prompts

- Every prompt now names the question's own subject and the exams that use
  its chapters (`Ai::context()`, `Ai::exams()`, `Ai::fill()`). On this site
  that still reads "Physics" and "JEE Mains, NEET and BITSAT"; on an SSC
  copy it reads "Quantitative Aptitude" and "SSC CGL".
- Student helpers use the subjects and course of the paper in hand. The
  plan and blog prompts use the one-line "about" from the Site profile.
- The generator's figure and circuit rules were not touched.
- Cached student explanations are generated again once, because the
  language line changed.

### Fallback names

- `brand_name()` falls back to "Test portal", never to another client's
  name.
- The publish page shows the live site's host from `sync_url`.
- Example text no longer names this institute.

### Public pages

- There are now two sets of words:
  - `includes/home_content.php` is this institute's own text;
  - `includes/home_content_generic.php` builds on it and replaces only what
    belongs to the original institute.
- `SiteProfile::publicContent()` chooses between them. The setting
  `public_content` overrides the choice.

  | Kind of copy | Words used |
  |---|---|
  | This site (older than the installer) | `original` |
  | A copy made by the installer | `generic` |

- **What the generic site leaves out:** the exam-pattern page, the study
  guide, the sample question and the marks calculator. Those pages answer
  404 and are dropped from the menu, sitemap and `llms.txt`.
- **Share image.** On a generic site, the share picture is the logo.
- **Check on this site.** Every public page was compared before and after
  the change. Apart from whitespace, the HTML was identical.

**Tests:** `test_site_profile.php` (runs on its own database),
`test_setup_http.php`, `test_ai_context.php`, `test_public_generic.php`,
and every AI test, run against the mock.

---

## Phase 3: course pages (1.3.0, migration 033)

**Why.** A generic site needed its own public page for each course, to
take the place of the JEE/NEET exam pages and to appear in search
results.

- **Table `course_pages`** holds one page per course, joined by the
  course's id, so a page survives the course being renamed. Each page has:
  - heading, address and summary;
  - body text in the blog's Markdown;
  - up to 8 facts;
  - up to 10 questions and answers;
  - the official website;
  - the date the facts were checked.

  Only `lib/CoursePage.php` reads and writes the table.
- **Who writes them.** The admin and the super admin, at Students →
  Course pages. Editors do not, because the pages are the site's public
  face, like the blog.
- **Checks before a page goes live:**
  - A page is published only with the date its facts were checked, and
    the page prints that date.
  - A starter draft is made from what the site knows. It cannot be
    published until its instruction paragraph has been replaced.
  - "Write a draft with AI" fills the form but saves nothing. It also
    clears the check date and sets the page back to a draft.
- **Public pages:**
  - `courses/` lists every published page.
  - `courses/<slug>` shows one course. The site adds live counts, the
    course's chapters, buttons to practise that course and to sit its mock
    papers, other courses, and Course and FAQPage schema.
  - A draft can be previewed only by staff, and that preview is marked
    noindex.
  - A course that is switched off takes its page off the site.
- **Where they show up.** "Courses" appears in the menu, the sitemap and
  `llms.txt` only while at least one page is published. A generic homepage
  shows the course cards where the exam tabs used to be.
- **Practice link.** The practice page opens on the course named in its
  link.
- **Bug fixed outside this task:** a literal `\x27` was showing in a Help
  tip.

**Tests:** `test_course_pages.php`, `test_course_pages_http.php`,
`test_course_page_ai_http.php` (through the mock).

---

## Phase 4: plans and reports by course (1.4.0, migration 034)

**Why.** A coaching that teaches several exams wants a plan for one exam,
such as an SSC plan, and wants reports split by exam.

### Plans for chosen courses (`plan_courses`, read only through `lib/Plans.php`)

- **Choosing courses.** The admin ticks the courses a plan is for. A plan
  with nothing ticked is for every course. The existing ₹250 and ₹350
  plans are for every course, so nobody holding one was affected.
- **One plan at a time.** The owner's rule is unchanged: buying a new plan
  ends the old one and carries its remaining days over. To cover two
  courses, make one plan with both ticked.
- **Access depends on the course.** `Access` now checks the course of the
  test being started.
  - A user whose plan is not for that course gets the free account's
    limits there, and is told why: "Your plan is for SSC CGL, so in IBPS
    PO tests the free account's limits apply."
  - Features that do not belong to a course (the AI teacher, doubts,
    devices, the daily set) keep the plan's limits.
  - Institute students are never limited by a plan.
- **What students see:**
  - Every plan card starts with its courses, and so do checkout, pricing
    and `llms.txt`.
  - The student's Plans page shows plans for their own course first.
  - A course page lists the plans for that course.

### Reports by course

- Attempts and Reports can be filtered by course.
- Reports has a "By course" table with papers, students, average score,
  chapters, questions and plan holders.
- The CSV export has a Course column.
- The Users page can be filtered by the course their plan is for.
- Revenue stays per plan, because one plan can cover several courses.

**Bug fixed outside this task:** renaming a course now also renames
`students.course`.

**Tests:** `test_plan_courses.php`, `test_plan_courses_http.php`,
`test_course_reports_http.php`, plus the access, plans, payments and
coupons tests.

---

## Phase 5A: time for each section (1.5.0, migration 035)

**Why.** Some exams time each section separately. IBPS PO prelims gives
20 minutes each to English, Quant and Reasoning.

- **Setting it up.** In Marking (the pattern editor), each section has a
  Minutes field.
  - Minutes on every section: the paper is sat section by section, in the
    pattern's order, and the duration becomes their total.
  - Minutes on some sections but not all: refused.
  - Minutes on none: one clock for the whole paper, as before.
- **The server keeps the clock** (`lib/SectionClock.php`, table
  `attempt_sections`):
  - A section ends at its deadline whether or not the phone is awake, and
    the next section opens at that same moment.
  - A closed section never opens again.
  - Answers are saved only in the open section, or in one closed less
    than 30 seconds ago.
  - `quiz_attempts.deadline_at` stays the end of the whole paper.
- **"Next section" (optional, per pattern).** A student may end a section
  early. This only ever shortens the paper. The request names the section
  being left, so tapping twice cannot end the next section as well.
- **Both test screens** (Modern and Exam Center):
  - show the open section's time left;
  - lock the other sections;
  - stop Save & Next at the last question of a section;
  - show a notice when the section changes;
  - allow Submit only from the last section.
  
  The timing lives in the engine (`quiz_engine.js`); the screens only draw
  it.
- **The instructions page** lists each section's minutes and explains the
  rules.
- **Not timed by section:** practice papers of another length, group tests,
  retries and the daily set keep one clock.

**Tests:** `test_section_clock.php`, `test_section_time_http.php`,
`test_section_time_admin_http.php`, and both screens in a real browser
with `test_quiz_ui.php modern --timed` and `exam_center --timed`.

---

## 1.6.0: devices, revenue and the staff pages (migration 036)

**Why.** The owner asked for the IP of every sign-in, at most two devices
per account, a page of who paid, and a cleaner staff side.

- **Signed-in devices** (`student_sessions` gains the sign-in IP, the last
  IP and the way in):
  - a sign-in without a valid IP is refused (`client_ip()`, proxies only
    when listed in the credentials);
  - two devices at most (Feature access, Devices); a third sign-in asks
    which device to sign out, and nothing is signed out without asking;
  - the student sees and signs out their own devices (Profile, Devices);
    a sign-in from a new browser can send an email;
  - staff: an eye button on Students and Users opens the account's
    details, devices with IPs and recent sign-ins.
- **Revenue** (super admin): paying users, income, the best-selling plan,
  new users and who paid, for any period, with charts.
- **Super admin overview:** a health check (backups, errors, email,
  payments, setup files left on the server) and the work waiting.
- **Redesigned:** every super admin page (shadcn look, forms in windows),
  Staff accounts, Reports overview (charts), Settings, Exam patterns and
  the pattern editor, Group tests, Posters, the blog, the AI generator.
  AI costs shown in rupees.

**Tests:** `test_devices.php`, `test_revenue.php`, `test_super_home.php`,
`test_super_pages_http.php`.

---

## 1.7.0: study notes (migration 037)

**Why.** The owner asked for notes that staff upload and only institute
students and paid users read, switched on by the super admin.

- **Staff** (Question bank menu, Notes; editors and admins):
  - their own tree: section (Physics) > category (NEET, Class 11) >
    chapter > note; "Import from the question bank" makes it in one go,
    and a notes chapter can point at a bank chapter;
  - upload PDF, Word, PowerPoint, Excel or pictures (type read from the
    file, at most 25 MB); the eye opens a PDF or picture in a window;
  - covers: a PDF's first page (made in the browser), "AI cover" (looked
    at first, kept only on "Use this cover"), else the section's colour.
- **Who reads:** the super admin's switch (App details, Features; off
  until switched on) and Feature access, Study notes (institute students
  and every plan). Free users see the chapters locked with the way to a
  plan.
- **Students:** Notes in the menu; PDFs read on the site by a self-hosted
  PDF.js (phones too) with their name and roll number faintly across each
  page; read-only unless staff allow downloads; files never at an address
  anyone can share; "Practise this chapter"; "Read the notes" on the
  result page; a daily email of new notes (from 6 in the evening).
- **Privacy Policy** (version 2026-11-16) names the notes a student opens
  and the Contact page; every account agrees once more.
- **Also in 1.7.0:** the student pages wear Midnight Pro day and night
  (the test screens stay light); Feature access shows Daily revision and
  Group tests (saving it had changed both); the small items below.

**Tests:** `test_notes.php`, `test_note_covers_ai_http.php` (mock).

## 1.8.0: Control Panel (no migration)

- **Control Panel** (`super/control.php`, `lib/Features.php`): every feature
  that can be switched off for the whole site, with its switch. A feature
  that is off is gone from every menu, page and email; the super admin can
  still open it.
- **iPhone and iPad:** no page is wider than a phone, and the desktop
  layout starts at 768px, so an iPad held upright gets it. Heights are
  right on iOS, and the staff footer no longer moves while scrolling.

**Tests:** `test_control_panel.php`.

## 1.9.0: the AI checker (migration 038)

The owner asked for these:

- the AI fixer also fixes uploaded questions whose solution, option, key
  or figure is wrong;
- ticked questions are sent in bulk, then accepted one by one;
- whole chapters are checked with as few tokens as possible;
- figures are drawn, but a wrong one is removed only by a person.

What was built:

- **More found:** a wrong solution or option comes as a proposal. A
  doubted key gets "Use the AI's answer as the key": one question, one
  press, a revision first. A missing or wrong figure is marked. SVG
  figures are now read as their source.
- **Figures only on a press** (owner's choice, to save tokens): "Draw new
  figure", "Use new figure" and "Remove old figure". The AI never removes
  a figure. Revert undoes every part of a fix at once.
- **Ticked questions:** up to 50 from the Questions list, with one note
  ("check the solutions"). Each gets the full check, even if it was
  checked before.
- **Quick check first:** a chapter is read 8 questions to a call, and the
  answer is only "fine" or "look closer". The full look goes only to
  those, and to questions the free checks flag. It costs about a third of
  a full check when most questions are right.
- **One at a time:** the review shows one question; deciding it brings up
  the next.
- **Who:** the checker moved from `super/` to `qbank/ai_fix_run.php`, for
  editors and admins (owner's choice). The daily limit still caps it.

**Tests:** `test_aifix_more.php` (mock), `test_aifix_http.php` (mock).

---

## Still to come

### 5B: questions in two languages (migration 039, not yet approved)

- **Database:** `questions` gains `question_alt`, `option1_alt` to
  `option6_alt` and `solution_alt`. `passages` gains `passage_alt`. The
  same columns go into the trash, revisions and publish sync.
- **Editor:** fields for the second language, and "Translate with AI" as a
  proposal that a person saves.
- **Test screen:** an English/हिन्दी switch. The answer key still never
  reaches the browser.
- **Results:** the result page opens in the chosen language.
- **Word import:** a Word import in two languages comes later.

### 5C: written answers (migration 040, not yet approved)

- A new question type, `subjective`, answered in a text box and saved by
  the same engine as other answers.
- A teacher marking page with a rubric.
- A paper stays "Awaiting marks" until every answer is marked, and is not
  ranked while it waits.
- Not used in the daily set or in group tests.

### Open items: all fixed in 1.7.0

- **Terms and jurisdiction.** The Terms name the courts of the institute's
  own city (Site profile, else the public content: Delhi for this site),
  or of the place where it has its office. Part of Privacy version
  2026-11-16, so accounts agree only once. A lawyer should still read the
  legal text once.
- **Payment references** start with "OR"; the earlier "PN" ones are still
  found.
- **Privacy Policy** names the Contact page and its period.
- **Student pages** wear Midnight Pro.
- **"Every log line written twice"** was not so: the repeats were real
  repeated events (a warning per row, test runs). The Error log now shows
  such a run once, with its count; the warning behind most of them (a
  refused form on Sections & chapters) is fixed.
- **The sign-in panel's "1 Lakh+"** stays on this site (the owner's word);
  another client's copy counts its own questions.
- **The leftover test plan** "ZZ Course plan" was deleted from this
  machine's database (it never reached the live site).

---

## Updating the live site to 1.7.0

The live site was last updated at migration 014. One run of
`pn_db_update.php` applies every migration still missing, 015 to 037 (23),
tested on a copy of the live database on 16 Nov 2026.

1. **Back up** the database (phpMyAdmin, Export) and the `uploads/` folder.
2. **Upload the whole app** of 1.7.0: so much has changed since 014 that a
   list of files would miss one. Upload `assets/vendor/pdfjs/` as well
   (`pdf.min.js`, `pdf.worker.min.js`, `LICENSE`): it is not in Git. If the
   live `.htaccess` was ever edited by hand, merge the new rules instead
   of replacing it. Keep the live `config/credentials.php`.
3. **Update the database.** Upload `pn_db_update.php` (it travels by hand),
   open it with `&dry=1` (it should say 23 migrations), then without, then
   delete it.
4. **Clean up.** Do not upload `install.php`, `tools/` or any `.sql` dump.
   Delete `setup_check.php` if it is still there.
5. **Settings.** In App details, check the institute's name; under
   Features, switch Notes on when the staff have uploaded some. On
   Sign-in & email, save the site address, or the emails with links
   (mock papers, new notes, the staff summary) wait.
6. **Leave the Site profile.** This site does not need the wizard. If it
   is ever run, choose JEE/NEET and keep only Physics ticked.
7. **Students** are asked to agree to the new Privacy Policy once, at
   their next visit.

---

## Running the tests

Use XAMPP's PHP (`D:\Program Files\XAMPP\php\php.exe`). Tests that call an
AI provider go through the mock:

```
php tools/scratch/run_with_mock.php tools/test_<name>.php
```

**The tests added in these phases:**

| Phase | Tests |
|---|---|
| 0 | `migrator`, `install_http`, `release`, `staff_limits` |
| 1 | `courses`, `courses_http` |
| 2 | `site_profile`, `setup_http`, `ai_context`, `public_generic` |
| 3 | `course_pages`, `course_pages_http`, `course_page_ai_http` (mock) |
| 4 | `plan_courses`, `plan_courses_http`, `course_reports_http` |
| 5A | `section_clock`, `section_time_http`, `section_time_admin_http`, `quiz_ui --timed` |
| 1.6 | `devices`, `revenue`, `super_home`, `super_pages_http` |
| 1.7 | `notes`, `note_covers_ai_http` (mock) |

**Before a release**, also run these:

- `test_public_pages`, `test_exam_ui_http` and `test_quiz_ui.php` (modern,
  exam_center, exam_center_open);
- `test_access`, `test_plans`, `test_group_tests`, `test_daily_set`;
- `test_payments_http` and `test_coupons_http` (through the mock);
- finally `test_release`, then `php tools/build_release.php`.
