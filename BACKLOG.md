# Backlog

Work found or asked for and left for later. Each item says what is
wrong or wanted, where it lives, what is needed before starting, and
how to check it is done. Read AGENTS.md first; its rules apply to all
of this. Strike an item through (or delete it) in the commit that
finishes it.

Order: 1 to 4 can give students wrong results or break a publish;
5 to 7 were started and are waiting on a decision or a file; the rest
are improvements.

Last reviewed: 6 November 2026.

---

## A. Correctness (do these first)

### 1. Broken LaTeX reaches students — fixed here; 30 wait for a person, then publish

- **Found on 12 November 2026:** the mark was mostly wrong. Of 373
  marked, drawn with the students' own KaTeX only 82 were broken; the
  check misread `$a$$b$`. It now reads maths as KaTeX does. It also now
  marks a bare `%` in maths, which KaTeX silently drops with everything
  after it (224 questions; the importer wrote them, now fixed). A fresh
  KaTeX scan of the whole bank found the rest: 357 in all.
- **Done:** 327 fixed by hand (Claude Code) and applied as AI fixes
  (status auto-applied, so they sit under AI fixes → Auto-fixed (verify),
  each with its History entry and the "AI fixed" mark). Every changed
  field was drawn in KaTeX before applying.
- **Left:** 30 pending under AI fixes → Pending, because they move text
  between the question and its options or write out a line Word lost
  at import. Each says why. A person accepts or rejects them. On 13
  November the owner had reviewed them; 3 still showed as Pending.
- **Then:** **publish** the changed chapters so live gets the fixed
  version, and run Super admin → AI fixer → KaTeX scan there too.
- **Known, not fixed:** a question's KaTeX-scan mark stays after the
  question is edited, until the next scan (the scan stores no version).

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

### 3. ~~The JEE Advanced partial-marking ladder is in code~~ — done

Migration 019: `exam_sections.partial_marks_3/2/1` (defaults 3/2/1), set
in a box under each JEE Advanced section in `admin/pattern_edit.php`,
read by `Scorer::ladder()` for marking and the Exam Center section box.
Test: `tools/test_partial_ladder.php`. The original note:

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

### 4. Old published questions that no longer link to anything — none found

- **Checked 13 November 2026** against the copy of live from 28 October
  (loaded into a scratch database, then dropped): all 13,437 active live
  questions match a question here, or an earlier version of one in
  History, in the same chapter, so the next publish of each chapter
  links them. None would stay unlinked. Live changes after 28 October
  are not covered: after the live update, run Publish → Verify on each
  chapter; "not linked" should then be 0.
- **What:** a question published before migration 014 and deleted
  locally afterwards has no origin on live, so the new publish cannot
  hide it. Verify reports them as "not linked to any question here".
- **How:** decide per chapter on live: hide them by hand, or add a
  one-off "hide unlinked" button to Publish (only after showing the list,
  since questions made directly on live look the same).
- **Done when:** Verify reports 0 unlinked on every published chapter.

---

## B. Started, waiting on a decision or a file

### 5. ~~Guest students page (list, delete, block)~~ — done

Built as `admin/guests.php` with `lib/Guest.php` and migration 015
(`guest_blocks`), with the owner's choices: blocks in their own table,
and Delete removes only the name, phone and email, keeping the marks.
See AGENTS.md, migration 015. Run `pn_db_update.php` on live to add the
table; until then nobody is blocked there and the page still lists.

### 6. ~~Word import: a figure plus picture options~~ — done

Fixed against a real file (`26. SEMI CONDUCTORS and ELECTRONIC DEVICES
EASY.docx`, 573 questions): a question's own figure together with
picture options, a table as an option's content, and a mix of picture
and text options in the same question all read correctly now, with
`lib/DocxParser.php`'s position-aware option split
(`splitOptionsByPosition()`, `classifyOption()`). `lib/Question.php`'s
`save()`/`validate()`/`problemIds()` now run options through
`RichText` the same way question/solution already do. Covered by
`tools/test_docx_parser.php` (fixtures q9–q11 in
`tools/fixtures/make_fixtures.php`). No migration was needed.

### 7a. ~~AI split for "Options unreadable" questions in the import preview~~ — done

Built as decided below: "Split options with AI" on each such card,
`AiFixer::splitOptions()` / `splitGuard()`, `qbank/ai_split_preview.php`.
See AGENTS.md (migration 011, AI fixer). Not yet tried against the real
model: run it on one real "Options unreadable" card and read the split
before trusting it widely.

The original note:

- **What was asked:** `qbank/bulk_preview.php` has an "Options
  unreadable" tab (questions where DocxParser could not split (a) to
  (d) out of the text — everything sits in `question`) and a combined
  "Duplicates" tab (within this document, or already in the chapter).
  Both tabs exist and work. An "AI fix" for the unreadable-options case
  was asked for too, and deliberately not built yet.
- **Why it's not a small add-on:** `AiFixer`'s `fixed` is cosmetic only
  (latex/grammar/format) and its `proposal` only covers `question`/
  `solution` — both guarded against inventing content, on purpose
  (AGENTS.md, migration 011's AI fixer section). Splitting raw text
  into `option1`–`option4` is new content placement, not a cosmetic
  fix, so it needs its own guarded path, not a stretch of the existing
  one.
- **Decided approach, not yet built:** a new AiFixer mode that asks the
  model to divide the raw text into a stem and up to six options, then
  a new guard that checks the combined output (stem + every option,
  markers and whitespace aside) against the original text word for
  word — reorganised, nothing added or dropped. Shown as a proposed
  split the staff accepts or rejects, same pattern as "Use these
  fixes"; nothing is written until accepted.
- **Until then:** staff read the raw text in that tab and type the
  options in by hand, as before.

### 7b. Old drafts on the AI review page — checked, nothing to change yet

- **What was asked:** approved and rejected drafts should leave the
  working lists on the AI review page (Needs attention, Drafts, Approved,
  Rejected, Audit, Runs keep showing old data).
- **Found on 12 November 2026:** they already do. Needs attention and
  Drafts list only open drafts (`qbank/ai_review.php`, the `$tabs`
  conditions); a draft leaves them the moment it is approved or
  rejected. Approved (61) and Rejected (13) are history tabs, 20 to a
  page; Runs shows the last 50; Audit shows only today's unchecked
  sample. Nothing was changed.
- **If it still feels cluttered:** say which tab, and what should leave
  it. A date filter on Approved, Rejected and Runs (last 30 days, with
  "show all") is the likely answer. Do not delete rejected rows: the
  duplicate check needs them (AGENTS.md, migration 010).

---

## C. Improvements

### 8. ~~Raw database errors shown to staff~~ — done

`error_text($e)` in `lib/Helpers.php` now stands between every caught
exception and the page (46 places in `qbank/`, `admin/`, `super/`,
`student/`, `sync/`): a database error is logged and replaced with a
sentence (a duplicate or a record in use gets its own), a PHP Error
likewise, and our own messages show as written. Students could see SQL
too, through `student/start.php` and `retry.php`. Test:
`tools/test_error_text.php`.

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

### 11. Phone OTP sign-in for students — email codes and Google done; SMS waits for a provider

- **Done (migration 017):** sign-in codes by email (a second way in, the
  password stays), forgot password, self sign-up, guest email
  confirmation, Sign in with Google. See AGENTS.md, migration 017.
- **Left:** codes by SMS. `lib/Sms.php` is the only file that changes:
  add the chosen provider's request to `sendCode()` and its settings to
  `super/signin.php`; then offer the phone where the pages offer the
  email. Needs the owner to pick a provider (MSG91, 2Factor, Fast2SMS)
  and finish DLT registration (sender id and the OTP template) with it.

### 12. ~~Option-by-option analysis per question~~ — done

`lib/OptionStats.php`. Reports now shows the options chosen for each of
the hardest questions (key ticked) and a panel "Answer key worth
checking": single-answer questions, answered at least five times, where
one other option beat the key. Test: `tools/test_option_stats.php`.

### 13. ~~Batch result sheet~~ — done

`admin/batch_sheet.php` (Results → Result sheets) with
`lib/BatchSheet.php`: a mock paper, a batch, first or best sitting;
rank with ties, score, section marks, time, who did not sit; print or
save as PDF from the browser, or CSV. No phone numbers on it. Staff dark
theme is now screen-only in `tokens.css`, so every printed page is
light. Test: `tools/test_batch_sheet.php`.

### 14. ~~Automatic database backup on live~~ — built; one step left on live

`cron/backup.php` (command line only) with `lib/Backup.php`: a gzipped
dump each night into a folder outside the web root (`BACKUP_DIR`, else
beside the app), the newest 14 kept, a lock against two runs, a deny-all
`.htaccess` in the folder. `super/backup.php` now uses the same writer,
shows when the last nightly copy ran (warns after two days) and the
exact cron command. Test: `tools/test_backup.php`.
**Left to do on live:** add that command under hPanel → Advanced → Cron
Jobs, once a day. Images are not in the nightly copy.

### 15. ~~Students choose the AI teacher's language~~ — done

Migration 016 (`students.ai_language`, NULL = the institute's choice),
set on `student/profile.php`. `Ai::language()` takes the student from
the helper that asks (never from the session, which a staff member's
browser may share), so staff tools keep the site's language. Hindi is
offered only while the site itself answers in Hindi. Guests have no AI
helpers, so nothing is kept for them. Run `pn_db_update.php` on live;
until then everyone gets the institute's language. Test:
`tools/test_ai_language.php`.

The original note:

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

### 16. ~~Words and units inside Word equations lose their spaces~~ — done

`OmmlToLatex`: a space typed between a letter, digit or closing bracket
and a following letter, digit or command becomes `\ `; a run Word marks
plain or normal that holds only letters becomes `\mathrm{}`. On the four
real Word files here, 253 of 2,010 equations changed, all 1,367 distinct
results render in KaTeX without error, and the 573-question chapter and
DPP-10 import to the same questions, options, issues and keys as before.
Questions already in the bank are not touched; re-import to get the new
text. Test: `tools/test_omml.php`.

The original note:

- **What:** a Word equation that holds plain words or units comes out
  of `OmmlToLatex` as, for example, `$700 g wt$`, `$F(r) versus r$`,
  `$11.2 kms^{-1}$`. KaTeX ignores spaces in maths, so a student sees
  "700gwt" and "F(r)versusr" in italics. Seen in `DPP-10.docx`; the old
  Word layout has the same behaviour, so this is not new to the DPP
  import.
- **How:** in `lib/OmmlToLatex.php`, keep the spaces a run's text
  carries (`\ ` or `~`), and set runs Word marks as normal text
  (`m:nor`, or a run with `m:sty` plain) inside `\text{...}`. Units
  after a number (`g`, `wt`, `km`, `s`) are the usual case.
- **Careful:** this changes how existing questions are imported, not
  stored ones. Run `tools/test_docx_parser.php` and compare a real
  chapter's import before and after; nothing that rendered cleanly may
  start rendering differently.

### 17. DPP files with numerical, multiple-correct or passage questions

- **Waiting on:** a real DPP pair holding those question types (the
  owner will send one). `DPP-10.docx` has single-correct questions
  only.
- **Known:** the DPP reader (`DocxParser`, "DPP table layout" section)
  passes its answers through the same `mergeAnswers()` type detection
  as the old layout: letters with four options make a single or
  multiple question, a bare number with no options makes a numerical
  one. How such a DPP lays these out (a numerical answer in the key
  grid, two letters like "A,C" or "AC", a passage spanning several
  rows) has not been seen, so none of it is verified.
- **Done when:** the sample pair imports with every type and key right,
  checked against the file by hand, and a fixture for each layout is in
  `tools/test_docx_parser.php`.

### 18. ~~EMF figures where Imagick cannot read them (pure-PHP EMF → SVG)~~ — done

`lib/EmfToSvg.php`, tried in `ImageExtractor::extract()` when Imagick
gives nothing; the SVG is cleaned by `SvgSanitizer` and staged like any
picture (`ImageExtractor::isDrawable()` in `promoteMarkers()` and
`bulk_commit.php`). All nine DPP-10 figures convert (2 to 16 KB) and
match Imagick's rendering side by side; the bitmap logo and anything it
cannot draw stay flagged as before. With Imagick off, DPP-10 imports
with no question needing a look. The question checker carries both new
files. Test: `tools/test_emf_svg.php`. Only seen EMF files are proven;
an unusual one returns null rather than a guess.

The original note:

- **What:** Word files, DPP ones especially, carry graphs as EMF, which
  no browser draws. `ImageExtractor::extract()` converts them with
  Imagick when it can (`toPng()`); otherwise the figure arrives flagged
  ("Drop a PNG in below"), and an EMF marker inside a solution makes the
  question "needs a look".
- **Where it already works:** this machine. XAMPP's PHP has Imagick
  (ImageMagick 7.1, Windows build, reads EMF) and GD, so imports here
  convert EMF to good PNGs. A chapter imported here and then published
  sends those PNGs, so live never sees the EMF.
- **Where it does not:** the standalone `question-checker` (its bundled
  PHP has no Imagick: DPP-10's Q5 and Q13 show as needing a look), an
  import run on the live server, and any new client server. Live has
  Imagick too (ImageMagick 7.1.2, Linux) and GD, checked with
  `pn_server_check.php` on 7 November 2026, but its Imagick reads WMF,
  SVG and PDF, not EMF. AGENTS.md's "Imagick and GD are not installed"
  matches neither machine.
- **What the EMFs are (DPP-10):** vector "EMF+ dual" drawings — EMF+
  comments plus a full set of plain GDI records: `POLYLINE16`,
  `POLYGON16`, `POLYBEZIER16`, `EXTTEXTOUTW`, `MODIFYWORLDTRANSFORM`,
  `EXTCREATEPEN`, `EXTCREATEFONTINDIRECTW`, `SAVEDC`/`RESTOREDC`. The
  `BITBLT` in each carries no bitmap, and the files are padded to a
  fixed 83,896 bytes. A header logo EMF wraps a 24-bit DIB
  (`STRETCHDIBITS`) instead.
- **How:** a new `lib/EmfToSvg.php` that replays the GDI records into
  SVG (vector stays vector, labels stay text), tried in `extract()` when
  `toPng()` gives nothing; on anything it cannot draw it returns null and
  today's flag stays. Then:
  1. `ImageExtractor::promoteMarkers()` accepts only
     png/jpg/gif/webp — let a staged `.svg` through when
     `SvgSanitizer::clean()` passes it, as the AI figures already are;
  2. check the option-image path in `qbank/bulk_commit.php` keeps an
     `.svg`;
  3. add `EmfToSvg.php` and `SvgSanitizer.php` to the five files
     `tools/build_checker_package.php` copies.
- **Checking it:** Windows can draw an EMF itself (`System.Drawing`
  `Metafile` from PowerShell), which gives a reference picture to set
  beside each converted SVG in a browser. Dev-time only; the app itself
  never shells out (AGENTS.md).
- **Done when:** DPP-10's ten EMF figures (Q9 and Q12 options, Q5 and
  Q13 solutions) come out as SVGs that match the reference renders, in
  the checker and in an import with Imagick switched off; anything the
  converter cannot draw still arrives flagged.

### 19. DPDP Act: built here; three steps left outside the code

Notice, consent (with a parent for under-18s), form limits, CAPTCHA,
download / correct / delete for students, and nightly removal of old
personal data are built (AGENTS.md, migration 018). Left:

- **Live:** run `pn_db_update.php` for 017 and 018 **before** students
  use the new code (every student page reads the new columns), then add
  the nightly cron job if it is not there yet.
- **Owner:** fill the Grievance Officer and postal address in Super admin
  → App details.
- **A lawyer** should read `privacy.php` and `terms.php` once. The text
  says what the app does; whether it is enough under the DPDP Rules is a
  legal question, not a code one.
- **Not done, on purpose:** GPS (refused, see AGENTS.md); location from
  the IP address (needs an outside lookup service; the IP itself is
  kept for the stated period); a CAPTCHA on staff sign-in (staff are
  locked out after failed tries instead).

### 20. Mock test sets for each exam (fixed papers, level mix) — on hold

Owner's request (13 Nov 2026), planned and approved in outline, put on
hold by the owner to build later. Nothing of it is built.

**Why.** A mock paper today has no fixed question list: `Attempt::start()`
draws each section `ORDER BY RAND()` per attempt, so two students sitting
"the same" mock get different questions and a rank between them is not
fair. The sets give every student of a paper the same questions.

**What was agreed.**
- "Mock Test 1, 2, 3 …" for NEET, JEE Main, JEE Advanced and BITSAT,
  ten each to start, listed on the exam pages the sidebar already opens
  (`Exams::mockPapers()`).
- Drawn from all 32 chapters, two or three questions a chapter at most,
  no question repeated across the sets of one exam.
- The level mix, decided by Claude (admin can change it per batch of sets):

  | Exam | Questions | Time | Marking | Easy / Medium / Hard |
  |---|---|---|---|---|
  | NEET | 45 single | 60 min | +4 / −1 | 40 / 40 / 20 % (18 / 18 / 9) |
  | JEE Main | 20 single + 5 numerical | 60 min | +4 / −1 | 30 / 45 / 25 % (7 / 11 / 7) |
  | BITSAT | 30 single | 40 min | +3 / −1 | 35 / 45 / 20 % (10 / 14 / 6) |
  | JEE Advanced | single + one-or-more | 60 min | as patterns 5 and 6 | 15 / 40 / 45 % on the singles |

- An admin page: make more sets (exam, how many, level mix), see each
  paper's questions, swap one, switch a paper on or off; a warning when a
  paper's question has since been deleted.
- Schema: a `pattern_questions` table (pattern, section, question, order);
  a paper with rows there serves them instead of drawing.

**The bank decides what is possible** (13 Nov 2026, local): 24,043 active
questions, all physics, 32 chapters. Single correct 11,707 easy / 8,371
medium / 3,908 hard; one-or-more 43 / 11 / 1; numerical 2; passage 0.
So JEE Main's five numericals fall back to single correct (said on the
paper), and JEE Advanced has no numerical or passage section until such
questions are imported (see item 17). Re-count before building.

---

## Notes for whoever picks these up

- Ask before any schema change (AGENTS.md). Items 2 and 3 need one.
- Live is MariaDB 11.8. `pn_db_update.php` (kept out of git; it carries
  an access key) brings a live database up from 009 by running the
  pending files in `migrations/`. Extend its marker list when a new
  migration is added.
- Tests that cover the areas above: `tools/test_publish.php` (publish,
  against a stand-in live site), `tools/test_docx_parser.php`,
  `tools/test_aifix_*.php`, `tools/test_exam_ui_http.php`,
  `tools/test_quiz_ui.php`.
