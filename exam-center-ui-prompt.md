# Task: Add an "Exam Center UI" (JEE Advanced CBT style) as a second test interface

You are working in the existing app at `htdocs/pn-mcq` (plain PHP 8 + MariaDB, vanilla JS, no Composer/npm/build, self-hosted KaTeX, Hostinger shared hosting).

The current test screen stays as is and is called **Modern UI**. Add a second interface, **Exam Center UI**, that looks and behaves like the real JEE Advanced computer-based test, so students practise on the same screen they will see on exam day. The student (or the admin, per test) chooses which UI to use.

Reference screenshots of the real interface are in `docs/exam-ui-reference/` (12 PNG files). Open and study every one of them before designing anything. They show: the two instruction pages, MCQ, MSQ and numerical (SA) questions, section tabs, the right-side palette, the legend, the virtual numeric keypad and the bottom action bar.

One git commit per step; keep the app working after every step.

---

## 0. Before writing any code

- Read the current test flow end to end: `student/select.php`, `student/instructions.php`, the test page and its JS (e.g. `assets/js/quiz.js`), every endpoint it calls (start, save answer, mark, time sync, submit, resume), the offline answer queue, the server-deadline timer, the 5-state palette logic, the submit summary, scoring (including `jee_adv_partial`), `exam_patterns` / `exam_sections`, and the student settings/profile page.
- Both UIs must use the **same engine**: same endpoints, same database writes, same offline queue, same server timer, same scoring, same resume, same tab-switch logging, same submit summary data. Only the presentation layer and a few explicitly listed behaviours (§4) differ. If the current JS mixes engine and UI, first refactor it into an engine module (state, API calls, offline queue, timer, palette state) plus a Modern renderer, with no visible change. Commit that refactor on its own, then add the Exam Center renderer on top.
- Reuse the shared rich-text renderer (tables, `[[img:...]]` markers, KaTeX) if it exists. Exam Center must render exactly the same question content as Modern.
- Check which migrations exist (the live DB has not run 006–009 yet). Number the new migration after the last one, make it safe to run twice, and state at the top which migrations must run first.
- If something here conflicts with the existing code, follow the existing code and tell me what you changed and why.

---

## 1. Branding and legal (important)

The screenshots show JEE Advanced, IIT Roorkee, NTA-style logos and names. **Do not copy any of them**: no JEE/IIT/NTA logos, emblems, names, or "Joint Entrance Examination" text, and do not reuse any image from the screenshots. Copy only the layout, colours, spacing and behaviour.

- Top header: our institute logo and name from the existing app settings (the same ones Super admin → App details controls), and the test name.
- The dark bar shows the test name (e.g. "Physics Mock 3").
- Candidate panel: the student's photo if the app has one, otherwise a neutral generic avatar drawn in SVG/CSS, plus the student's name (or the guest name).
- Draw all palette shapes (green pentagon, red shield, grey square, purple circle, purple circle with green tick) with CSS/inline SVG.

---

## 2. Choosing the UI

### Settings and data

Migration (adapt table/column names to the existing schema):

```sql
-- per attempt: which UI was used (for resume and for reports)
ALTER TABLE `quiz_attempts`
  ADD COLUMN `ui_mode` enum('modern','exam_center') NOT NULL DEFAULT 'modern';

-- per test pattern: what is allowed and the default
ALTER TABLE `exam_patterns`
  ADD COLUMN `ui_allowed` enum('both','modern','exam_center') NOT NULL DEFAULT 'both',
  ADD COLUMN `ui_default` enum('modern','exam_center') NOT NULL DEFAULT 'modern';

-- per student account (table from migration 008): their preference
ALTER TABLE `<students table>`
  ADD COLUMN `preferred_ui` enum('modern','exam_center') DEFAULT NULL;
```

Global setting (Admin → Settings): `exam_ui_default` (`modern`), `exam_ui_strict_save` (`1`, see §4), `exam_ui_keypad_only` (`0`, see §4).

### Where the choice happens

- On the test instructions page (before starting), show a clear choice when the pattern allows both: two cards, "Modern UI: phone-friendly, auto-save" and "Exam Center UI: same as the real JEE CBT screen", each with a small thumbnail. Preselect: student's `preferred_ui` → pattern `ui_default` → global default. "Remember my choice" saves `preferred_ui` for logged-in students (guests: localStorage only).
- If the pattern allows only one UI, skip the choice and say which UI will be used.
- The UI is locked for that attempt once started (`quiz_attempts.ui_mode`). Resume opens the same UI.
- Student profile: "Default test screen" setting.
- Admin pattern editor (`admin/pattern_edit.php`): "Test screen allowed" and "Default test screen". Suggest Exam Center as default for `mock` patterns in the UI hint, but don't change existing patterns automatically.
- On a phone-sized screen (< 900 px), if the student picks Exam Center, show a one-line note: "Exam Center UI is made for a computer screen, like the real exam. It works on phones but Modern UI is easier there."

### Exam Center pre-test pages (when Exam Center is chosen)

Rebuild the two instruction pages from the screenshots in Exam Center style (same header, light-blue title band, right candidate panel):
1. **Instructions:** general instructions with our real values (duration from the pattern, server clock, auto-submit at zero, only saved answers count when strict save is on), and the palette symbol table drawn with our own shapes. "Next >" button.
2. **Other Important Instructions:** pattern-specific instructions from `exam_patterns.instructions` (or "No additional instructions"), "Choose your default language" select (only languages we have content for; English only for now), the declaration checkbox (our own wording, without hardware/exam-hall claims), "< Previous" and "I am ready to begin" (disabled until the checkbox is ticked).

Modern UI keeps its current instructions page.

---

## 3. Exam Center test screen: layout

Match the screenshots closely at desktop width (1280–1920 px). Fonts: a sans-serif UI font (Arial/Helvetica stack) for chrome; question and option text in a Times-like serif stack, as in the screenshots. Light theme only for this UI (the real exam has no dark mode); keep text contrast accessible.

**Top dark bar** (`#333`-ish): test name in yellow text on the left; on the right "Instructions" and "Question Paper" links with round icons. Instructions opens a modal with the pre-test instructions; Question Paper opens a modal listing all questions of the current section (read-only, rendered with the shared renderer, no answers).

**Exam tab row:** a blue pill with the test name and an info icon.

**"Sections" row:** label "Sections" on the left; "Time Left : HH:MM:SS" (or MMM:SS like the screenshot) on the right, bold.

**Section tabs:** one tab per `exam_sections` row, labelled with the section name (e.g. "Phy Sec 1"), with an info icon. Active tab filled blue with white text. Hover/focus on a tab shows a tooltip with that section's counts (Answered, Not Answered, Not Visited, Marked, Answered & Marked). Clicking a tab jumps to the first question of that section (subject to the strict-save rule).

**Question header row:** "Question Type: MCQ" / "MSQ" / "SA" (map: single → MCQ, multiple → MSQ, numerical → SA, passage → the type of its child questions) on the left; "Marks for correct answer: 3 | Negative Marks: 1.0" on the right, from the section's marking (negative value in red).

**Blue band:** "View in : [English ▾]" on the right (only available languages; disabled select if only English).

**Question area** (scrollable, with up/down round arrow buttons that scroll to top/bottom):
- "Question No. N" in bold (N is the number within the section).
- The section instructions box (the bordered box with "SECTION 2 (Maximum Marks: 12)", bullet rules and the marking-scheme table) shown above the question, generated from the section settings: question count, type, marks, negative marks, and for `jee_adv_partial` the full partial-marking rules and worked example exactly as in the screenshot. Show it on every question of the section, as the real exam does.
- The question in a bordered box (fixed max width ~700 px), rendered with the shared renderer (KaTeX, images in order, tables). Passage questions: passage above the question inside the box.
- **MCQ:** radio buttons, options without (A)/(B) labels, as in the screenshot.
- **MSQ:** checkboxes.
- **SA (numerical):** a read-only text box plus the virtual numeric keypad exactly as in the screenshot: Backspace; 7 8 9 / 4 5 6 / 1 2 3 / 0 . - ; ← → (move cursor); Clear All. Only valid number input. If `exam_ui_keypad_only` = 1, the physical keyboard is blocked in that box (like the real exam); otherwise digits typed on a keyboard are also accepted and validated. On phones the box never opens the phone keyboard.
- Option images and "options in figure" questions keep working as in Modern UI.

**Bottom action bar** (left side under the question area): "Mark for Review & Next", "Clear Response" on the left, "Save & Next" (blue) on the right.

**Right panel** (fixed width ~250 px, light-blue background):
- Candidate photo/avatar + name at the top.
- Legend with live counts for the current section: Answered (green pentagon), Not Answered (red shield), Not Visited (grey square), Marked for Review (purple circle), Answered & Marked for Review (will also be evaluated) (purple circle with green tick).
- A blue bar with the current section name, then "Choose a Question" and the question palette grid (4 per row) for the current section, using the same shapes with the number inside. Current question highlighted.
- "Submit" button at the bottom of the panel.
- A thin black tab with a chevron on the panel's left edge collapses/expands the panel (question area widens).

**Submit:** clicking Submit shows the existing submit summary (all 5 states per section, sync status), styled to match Exam Center, with "Yes, submit" / "No, go back". At time zero the test submits automatically as today.

**Responsive:** at < 900 px the right panel becomes a slide-over opened by the chevron tab or a "Palette" button; section tabs scroll horizontally; the keypad stays usable. No horizontal page scroll.

---

## 4. Exam Center behaviour (only these differ from Modern)

Follow the real CBT rules:

1. **Visiting:** opening a question makes it "Not Answered" (red) if it was "Not Visited" and has no saved answer. Question 1 of the first section is visited when the test starts.
2. **Strict save** (`exam_ui_strict_save` = 1, default): selecting an option or typing a number does NOT save it. It is saved only by "Save & Next" or "Mark for Review & Next". If the student moves to another question (palette, section tab, Question Paper) without saving, the unsaved change is discarded and the question shows its last saved state. This is how the real exam works, and the instructions page says so. When strict save is 0, behave like Modern (save on change), but keep the Exam Center look.
3. **Save & Next:** saves the current response (empty response ⇒ status Not Answered), moves to the next question; at the end of a section moves to the first question of the next section; at the very last question stays and shows a small note "This is the last question. Use Submit to finish."
4. **Mark for Review & Next:** saves the current response (if any) and marks it: with an answer ⇒ "Answered & Marked for Review" (counts in scoring); without ⇒ "Marked for Review". Moves next.
5. **Clear Response:** clears the current selection; if a saved answer existed, it is removed only when the student then presses Save & Next or Mark for Review & Next (strict save), or immediately (non-strict). Match the existing engine's API for clearing.
6. **Time end:** the server deadline ends the test. With strict save, only saved responses count; an unsaved selection on screen is NOT submitted (unlike Modern UI, which saves the last answer). Show this rule on the instructions page.
7. **Offline:** saved actions go through the existing offline queue and retry exactly as in Modern. Show the existing sync banner in a compact Exam Center style below the blue band. Submit waits for the queue as today.
8. Everything else (timer from server deadline, phone-sleep resync, resume, tab-switch counting, time per question, confidence tags if enabled) works exactly as in Modern. Confidence tags (Sure/50-50/Guess): hide them in Exam Center by default (the real exam has none); setting `exam_ui_show_confidence` default 0.

Record the action that saved each answer if the engine has a field for it; time per question must still be measured per visit.

---

## 5. Where else the UI choice shows

- Result page and admin attempt view: show "Test screen: Exam Center" / "Modern".
- Admin reports: optional filter by UI mode.
- Nothing about scoring or results differs between UIs.

---

## 6. Code organisation

- Engine JS (shared): state, API, offline queue, timer, palette state machine.
- `assets/js/ui_modern.js` (existing behaviour) and `assets/js/ui_exam_center.js` (new), each only rendering and wiring events to engine actions.
- `assets/css/exam_center.css` (scoped under a root class like `.ec`), no CDN, no external fonts required.
- Server: the test page chooses the template by `quiz_attempts.ui_mode`; one shared PHP partial renders question content.
- All new strings in one place so Hindi can be added later.

---

## 7. Rules that must not be broken

- No JEE/IIT/NTA/TCS logos, names or images anywhere. Our branding only.
- The answer key never reaches the browser during the test (same as now).
- Scoring is only on the server and identical for both UIs.
- No regression in Modern UI: run its full test flow after the refactor and after the new UI.
- Works on Hostinger shared hosting: no shell, no Composer/npm, no CDN.

---

## 8. Testing (before telling me it's done)

- Put each screenshot from `docs/exam-ui-reference/` next to a screenshot of our Exam Center screen in the same state (instructions 1, instructions 2, MCQ, MSQ with partial-marking box, SA with keypad, palette with mixed states, submit summary). List the visible differences and fix the important ones.
- Flows with a JEE Advanced style pattern (3 subjects × 3 sections: MCQ +3/−1, MSQ with `jee_adv_partial`, numerical +4/0):
  - strict save on: select without saving and jump via palette ⇒ not saved; Save & Next ⇒ saved; Mark for Review & Next with and without answer ⇒ correct shapes; Clear Response; last question; section switching; time running out with an unsaved selection ⇒ not counted;
  - strict save off ⇒ behaves like Modern;
  - keypad: decimals, negative, cursor arrows, Backspace, Clear All, invalid input blocked, keypad-only mode;
  - offline: turn network off, Save & Next several times, turn on ⇒ all synced; submit waits;
  - resume after closing the tab ⇒ same UI, same states, same time;
  - phone width: slide-over palette, keypad usable, no horizontal scroll;
  - choice screen: pattern allows both / only one; remembered preference; guest.
- Scores for the same answers are identical in both UIs.

Then tell me: what you built (files, migration name and the order to run migrations on the live DB), screenshots of our Exam Center screens, what you could not test, and deploy steps. Commit after each step.
