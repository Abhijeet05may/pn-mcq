# Backlog

Work found or asked for and left for later. Each item says what is
wrong or wanted, where it lives, what is needed before starting, and
how to check it is done. Read AGENTS.md first; its rules apply to all
of this. Strike an item through (or delete it) in the commit that
finishes it.

Order: 1 to 4 can give students wrong results or break a publish;
5 to 7 were started and are waiting on a decision or a file; the rest
are improvements.

Last reviewed: 28 October 2026.

---

## A. Correctness (do these first)

### 1. Broken LaTeX reaches students

- **What:** 218 active questions (292 counting hidden ones) carry the red
  "LaTeX error" mark: a `$` never closed, braces that do not match, or a
  command outside `$ … $`. Staff see the mark; students see the raw
  text, e.g. `$\frac{1}{2$`.
- **Where:** list them with Questions → Has problem → **LaTeX error**
  (`AiFixer::latexIssueIds()`).
- **How:** fix each through **Fix with AI** in its Preview, or run the
  AI fixer in "Errors only" mode per chapter, then accept the fixes in
  AI fixes. Then **publish** each chapter so live gets the fixed version
  (publishing now updates live, see AGENTS.md, migration 014).
- **Done when:** the LaTeX error filter shows 0 active questions, and
  Verify on each published chapter reports nothing out of date.

### 2. Passage questions are published with the wrong passage

- **What:** `qbank/publish_api.php` sends a passage question's local
  `passage_id` and never the passage itself. On live that id points at
  another passage or at none. No passage questions exist today, so it
  has not bitten yet, but the AI generator can make them
  (`AiGenerator::approve()` creates the bank passage).
- **Where:** `qbank/publish_api.php` (payload), `sync/receive.php`,
  `Question::save()` (`passage_id`), table `passages`.
- **How:** send each passage once with the batch (content, image as a
  file) under an origin like questions have; on live find or create it
  by origin and set the question's `passage_id` to the live id. Likely
  needs `passages.origin_id` (a migration; ask first).
- **Done when:** `tools/test_publish.php` has a passage case (two
  questions sharing one passage with a picture) that arrives on the
  stand-in live site with one passage, the right text and picture, and
  survives a second publish without a copy.

### 3. The JEE Advanced partial-marking ladder is in code

- **What:** AGENTS.md promises that a change to JEE's scheme is "a
  number in an admin screen", but +3 / +2 / +1 live in
  `Scorer::PARTIAL_LADDER` (`lib/Scorer.php`). Only full and wrong marks
  are per section.
- **How:** store the three part marks per section in `exam_sections`
  (migration; ask first), edit them in `admin/pattern_edit.php`, read
  them in `Scorer::jeeAdvancedLadder()` and in the Exam Center section
  box (`QuizScreen::sections()` → `rules`). Keep 3 / 2 / 1 as defaults
  so nothing already marked changes.
- **Done when:** changing a section's ladder changes marks on new papers
  only; submitted papers keep theirs (marks are stored per answer).

### 4. Old published questions that no longer link to anything

- **What:** a question published before migration 014 and deleted
  locally afterwards has no origin on live, so the new publish cannot
  hide it. Verify reports them as "not linked to any question here".
- **How:** decide per chapter on live: hide them by hand, or add a
  one-off "hide unlinked" button to Publish (only after showing the list,
  since questions made directly on live look the same).
- **Done when:** Verify reports 0 unlinked on every published chapter.

---

## B. Started, waiting on a decision or a file

### 5. Guest students page (list, delete, block)

- **What was asked:** a staff page in the sidebar listing students who
  sat tests as guests, with Delete and Block.
- **Known:** guests are not stored anywhere but their attempts
  (`quiz_attempts` with `student_id` NULL: name, phone, email). List and
  delete can come from there. Guest data is personal: the page belongs in
  `admin/`, never `qbank/` (AGENTS.md).
- **Decisions needed:**
  1. Where a block is kept: a new table `guest_blocks` (migration 015,
     recommended) or a list in `app_settings`.
  2. What Delete removes: all of that guest's attempts, answers and
     marks (gone from reports), or only their name, phone and email.
- **Then:** block by phone (last ten digits, as `Pattern::phoneKey()`)
  and email; check it in `student/info.php` and `student/start.php`.

### 6. Word import: a figure plus picture options

- **Spec:** `image-options-parser-prompt.md` (read it whole).
- **Corrections to the spec, from the code:** the test already exists as
  `tools/test_docx_parser.php` with fixtures in `tools/fixtures/`
  (`make_fixtures.php`), not `tests/fixtures/`; the editor is
  `qbank/question_edit.php`; the save handler is `qbank/bulk_commit.php`;
  the `option1_image`…`option6_image` columns already exist, so no
  migration should be needed.
- **Waiting on:** the real files
  `22. Electromagnetic Induction Easy (parser ready).docx` and its answer
  file, in `tools/fixtures/real/`. A sample screenshot of the layout is in
  `docs/question format/`. Look at the files' XML before writing code:
  the order of labels and pictures decides the approach.
- **Done when:** the spec's target holds: 469 questions and 469 answers,
  the 14 listed graph questions clean with four option pictures each, no
  question that was clean before becoming unclean.

### 7. AI review tabs keep finished drafts

- **What was asked:** approved and rejected drafts should leave the
  working lists on the AI review page (Needs attention, Drafts, Approved,
  Rejected, Audit, Runs keep showing old data).
- **Decision needed:** hide them after approval or rejection (kept for
  the duplicate check, which needs rejected drafts so the generator does
  not write the same question again), or archive after N days. Do not
  delete rejected rows: see AGENTS.md, migration 010.

---

## C. Improvements

### 8. Raw database errors shown to staff

- **What:** some JSON endpoints catch `RuntimeException`, which a
  `PDOException` is too, and print its text. A staff member saw
  "SQLSTATE[HY000]: General error: 2006 …" on `qbank/ai_figure.php`.
- **How:** in such endpoints catch `PDOException` first, log it, and
  answer "The server had a problem saving this. Try again." Search
  `catch (RuntimeException` in `qbank/`, `super/`, `admin/`.

### 9. Hindi on the Exam Center screen

- **Known:** every Exam Center word is in `lib/ExamCenterText.php`;
  `LANGUAGES` lists only English. Adding Hindi text is one more array.
- **But:** "View in: Hindi" means little without Hindi question content,
  which the bank does not have. Decide whether the goal is Hindi
  instructions only, or bilingual questions (a much larger change).

### 10. AI features are switched off on live

- Migrations 010 and 011 left `aigen_enabled` and `aifix_enabled` at 0 on
  live. Fine if AI work is done on this machine and published. If staff
  should use AI on live, add the key under Super admin → AI helpers
  there and switch them on.

### 11. Phone OTP sign-in for students

- AGENTS.md (migration 008) lists it as planned. Needs an SMS provider
  (cost per message, sender registration in India), and a decision on
  whether OTP replaces the password or is a second way in.

### 12. Option-by-option analysis per question

- Reports list the hardest questions. Add, for each question, how many
  students picked each option. A wrong key shows up as most students
  picking one "wrong" option. Read only from `attempt_answers`; no
  schema change.

### 13. Batch result sheet

- After a mock: one sheet per batch with every student's score, rank and
  section marks, printable or as PDF for parents. Students and batches
  exist (migration 008); results are in `quiz_attempts` /
  `attempt_answers`.

### 14. Automatic database backup on live

- Check what the backup under `super/` does today (manual download?).
  Hostinger may already keep daily backups; confirm before building
  anything. If not, a cron job that dumps the database to a dated file
  outside the web root, keeping the last N.

### 15. Students choose the AI teacher's language

- **What is wanted:** a student sets "AI teacher language" in their
  profile, Hinglish (today's default) or English, and from then on every
  AI answer they get comes in that language: the paper review on the
  result page, "explain this question", and the study plan on the
  profile/dashboard.
- **Known (from the code):** the language is one setting for the whole
  site, `ai_language` (hinglish / english / hindi), chosen by the super
  admin in `super/ai.php` and read only in `Ai::language()`
  (`lib/Ai.php`), which every student helper adds to its prompt. The
  language is already part of each cache key (`explain`, `summary`,
  `plan` in `Ai::cached()`), so English and Hinglish answers are kept
  apart and nobody is served the other language from the cache.
- **How:**
  1. Keep `ai_language` as the default for anyone who has not chosen.
  2. A signed-in student's choice in `students` (a new column such as
     `ai_language`, NULL meaning "the site default": a migration, ask
     first); set it on `student/profile.php` next to "Default test
     screen".
  3. A guest: keep it in `$_SESSION['student']` for the visit (no
     account to store it in), offered where the AI helpers appear.
  4. `Ai::language()` reads the student's choice first, then the setting.
     Nothing else should decide the language.
  5. Offer only what the site supports: Hinglish and English (and Hindi
     if the super admin keeps it on).
- **Leave alone:** staff AI tools (fixer, generator, reviewer) write
  question content and keep their own fixed language; this is for the
  student helpers only. The daily AI limit is unchanged: an answer in a
  new language is a new call, a cached one is free.
- **Done when:** with the site on Hinglish, a student who picks English
  gets the paper review, a question explanation and the study plan in
  English; another student on Hinglish still gets Hinglish for the same
  question; switching back shows the Hinglish answer from the cache
  without a new call.

---

## Notes for whoever picks these up

- Ask before any schema change (AGENTS.md). Items 2, 3, 5 and 15 need one.
- Live is MariaDB 11.8. `pn_db_update.php` (kept out of git; it carries
  an access key) brings a live database up from 009 by running the
  pending files in `migrations/`. Extend its marker list when a new
  migration is added.
- Tests that cover the areas above: `tools/test_publish.php` (publish,
  against a stand-in live site), `tools/test_docx_parser.php`,
  `tools/test_aifix_*.php`, `tools/test_exam_ui_http.php`,
  `tools/test_quiz_ui.php`.
