# Prompt for Claude Code: bulk import of questions with a figure plus picture options

Copy everything below the line into Claude Code, run from the `htdocs/pn-mcq` folder.

---

## Context

This is my MCQ app (plain PHP 8 + MariaDB). Bulk import works like this: `qbank/bulk_upload.php` → `lib/DocxParser.php` → `qbank/bulk_preview.php` → save. Read these files fully before changing anything: `lib/DocxParser.php`, `lib/ImageExtractor.php`, `lib/RichText.php`, `qbank/bulk_upload.php`, `qbank/bulk_preview.php`, the save handler that bulk_preview posts to, the helper `question_options()` (and wherever `MIN_OPTIONS` / `MAX_OPTIONS` are defined), and the exam/test pages that render a question's options to students.

## The problem

Physics papers have many graph questions shaped like this:

```
12. An equilateral loop ADC is pulled out of a magnetic field ... The induced current (i) versus time (t) graph will be
    [figure: the loop in the field]          <- the question's own figure
    (a) [graph]   (b) [graph]                <- every option is a picture
    (c) [graph]   (d) [graph]
```

Today `DocxParser::buildQuestion()` strips every image out of the options text with `takeImages()`. That throws away the information about which picture sat next to which label. Then it hits this branch:

```php
} elseif (count($stemImages) > 0 && count($optImages) > 0) {
    $q['issues'][] = 'This question has a figure of its own as well as picture options. Check which image belongs where before saving.';
```

So every such question arrives broken: the four option pictures are lost, only one image survives, and the key's letter can't be matched ("The key gives a letter but the options could not be read"). In my Electromagnetic Induction chapter, 14 of 469 questions fail this way (315, 318, 322, 323, 326, 327, 329, 331, 332, 361, 394, 399, 436, 465). Questions where every option is a picture but the question has no figure (324, 328, 330, 352) also need checking end to end.

## What to build

Make the parser assign each picture to its exact place by its position relative to the (a)–(d) labels, instead of guessing from counts.

### 1. Position-aware option split (core change)

In `buildQuestion()`, split the options blob into options **while the `IMG_MARK` markers are still in it**, using the existing `sequentialSplit()` / `findLabel()` logic. Do not call `takeImages()` before splitting. Then, for each option segment:
- text = the segment with image markers removed and trimmed
- images = the markers that were inside that segment

Rules, all deterministic:
- **Pictures before the "(a)" label** belong to the question stem. That is the question figure, kept inline as `[[img:...]]` in the question text, as now.
- **A picture between label X and the next label** belongs to option X. If an option has exactly one picture, store it in `optionN_image`. Any text in that segment goes into `optionN` (it may be empty).
- **Labels placed after their picture** (`[img] (a) [img] (b) …`, i.e. a caption under the graph) are also common. Detect it like this: the segment after the last label is empty or has no picture, AND exactly one picture sits immediately before each label. In that case shift the mapping, so the picture just before label X is option X. Apply this only when the pattern holds for all of (a)–(d). Otherwise use the normal rule.
- An option segment with **2+ pictures**, or a mix that fits neither rule, is still flagged for review. Keep every picture, and make the issue name the option letter, e.g. "Option (c) has 2 pictures — keep one."
- An option may be **text only, picture only, or both**. All three are valid.
- Do not break questions that work today. Pure-text options, options on the same line as the stem, `$…$` masking inside `findLabel`, and the `options_in_figure` case must all behave exactly as before.

### 2. Options laid out in a Word table

Option graphs are often placed in a 2×2 or 1×4 table: each cell holds a label `(a)` plus a picture, with the label above, below or beside it. Extend `tableLine()` / `optionsFromTable()` so that a cell containing a label plus a picture comes back as `(a) [IMG_MARK…]`, in reading order (row by row, left to right). It then flows through the same split as in step 1. A cell whose picture is above its label must still produce `(a) [img]`.

### 3. One picture that contains everything

Sometimes the whole question (figure + four graphs + labels) is a single pasted screenshot, with no (a)–(d) text in the document. That is the existing `options_in_figure` path: one image, options set to "(a)" to "(d)", and the student picks against the figure. Keep it, but make sure it still triggers when the stem has text and exactly one picture with no option labels in the text.

### 4. Answer merge and validation

- `question_options($q)` and the `$hasOptions` check in `mergeAnswers()` must count an option as present if it has text **or** `optionN_image`. Then 4 picture options + a letter in the key gives `single`/`multiple`, with no issue.
- Remove the old "figure of its own as well as picture options" issue whenever step 1 mapped every picture unambiguously.

### 5. Preview, save, and exam rendering

- `bulk_preview.php` already shows `option{N}_image` with a replace input. Check that it shows both the question figure (inline in the question) and all four option pictures, and that replacing or removing one works.
- Check that the save handler writes `option1_image` … `option4_image` (and 5/6 if present) to the questions table and moves the files out of the staging folder like the question image. If the columns don't exist, add a migration SQL file (`ALTER TABLE … ADD COLUMN optionN_image VARCHAR(255) NULL`) and tell me to run it. Do not run it on the server yourself.
- In the student test pages (both Modern UI and Exam Center UI) and the result/solution view, render an option picture inside the option button, below the option text if both exist. Use `max-width:100%`, a sensible max height and `loading="lazy"`, and keep the whole option clickable. Check that it works on mobile width.
- Admin `edit_question.php` must show, replace and remove option images too.

### 6. Tests (required before you say it's done)

Create `tools/test_docx_parser.php`, a CLI script that runs `parseQuestions` + `parseAnswers` + `mergeAnswers` on a pair of files and prints: question count, answer count, clean count, type counts, and for every question with issues its number + issues. Also build small fixture .docx files in `tests/fixtures/` (generate them with PHP ZipArchive or python-docx) covering:
1. figure + `(a) [img] (b) [img] (c) [img] (d) [img]` on separate lines
2. figure + labels **after** pictures (`[img] (a)` …)
3. figure + 2×2 table of label+picture cells
4. no figure + 4 picture options
5. picture options mixed with text (`(a) [img]  (b) None of these`)
6. one composite screenshot only (options_in_figure)
7. normal text options with `$(d)$` inside an equation (regression)
8. an option with 2 pictures → must be flagged and name the option

Assert the exact mapping (which image path ended up in `image`/question text vs `option1_image`…`option4_image`). Then run the script on my real files `22. Electromagnetic Induction Easy (parser ready).docx` + `… Ans (parser ready).docx` (I'll put them in `tests/fixtures/real/`). Target: 469 questions and 469 answers, all 14 graph questions listed above clean with 4 option images each, and no question that was clean before becoming unclean. Show me the before/after numbers.

## Constraints

- Plain PHP 8, no new Composer packages. Keep the existing coding style and comments.
- Don't change how images are extracted or stored (`ImageExtractor`), only where each one is assigned.
- Never guess silently. When the mapping is ambiguous, keep all pictures and flag the question with a clear, specific issue.
- At the end, give me a short list of the changed files and the SQL I need to run (if any).
