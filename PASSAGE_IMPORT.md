# Passage import — parked

A separate bulk upload for passage-based papers. Not started. This note
holds the design so it can be picked up cold, and records the two
questions that have to be answered before any code is worth writing.

Parked on purpose, not forgotten: the parser cannot be written honestly
without looking inside a real `.docx` first.

---

## What a passage paper looks like

From the JEE Advanced style papers this is for:

```
┌──────────────────────────────────────────────┐
│              PARAGRAPH "X"                   │
│  In electromagnetic theory, the electric and │
│  magnetic phenomena are related …            │
│                                              │
│  (There are two questions based on           │
│   PARAGRAPH "X", the question given below is │
│   one of them)                               │
└──────────────────────────────────────────────┘

*Q.15   The relation between [E] and [B] is
        (A) …                    (B) …
        (C) …                    (D) …
Sol.    C
        E = F/q;  F = qvB
        E = BV;  [E] = [B][L][T]⁻¹

┌──────────────────────────────────────────────┐
│              PARAGRAPH "X"                   │
│  In electromagnetic theory, … (repeated)     │
└──────────────────────────────────────────────┘

*Q.16   The relation between [ε₀] and [μ₀] is
        …
```

**The passage is repeated in full before every question that uses it.**
Two questions on one paragraph means the paragraph appears twice, word
for word. Five questions means five times.

That repetition is what makes this tractable. The parser never has to
understand that a paragraph "owns" the questions below it — it only has
to notice that it has seen the same paragraph before.

---

## How it should work

Stored once, shown every time:

- one row in `passages` per distinct paragraph
- every question that carried that paragraph gets its `passage_id`
- the student sees the passage above each of its questions, so nobody
  scrolls back to find it

That is already how the app behaves. `student/quiz.php` sends the
passage with each question's payload, and `admin/attempt_view.php`
prints it above each one. Nothing on the display side needs building.

### Grouping

1. Parse the paper into blocks as now.
2. When a block is a passage, take `question_fingerprint()` of its
   text. That helper already exists and normalises aggressively —
   lowercase, LaTeX stripped, punctuation dropped, whitespace collapsed
   — which is what makes two typings of the same paragraph collide.
3. Keep a map of fingerprint → passage index for this batch. First
   sighting creates the passage; every later sighting reuses it.
4. The question that follows gets that passage index, and
   `passage_order` in order of appearance.
5. On commit, insert each distinct passage once, then save its
   questions with the real `passage_id`.

### A free consistency check

The line *"There are two questions based on PARAGRAPH X"* states the
expected count. Read the number and compare it with how many questions
ended up attached. A mismatch means a passage was worded slightly
differently in one repeat and the fingerprints did not collide — which
would otherwise show up as two near-identical passages and nobody
noticing.

Show it in the preview as a note, not a blocker.

---

## What is reused, not rebuilt

The whole question side already exists and this importer must go
through it rather than around it:

- four to six options, single or multiple correct
- option text and per-option images
- question image, solution text, solution image
- `options_in_figure` for choices drawn inside one picture
- duplicate fingerprinting
- `Question::validate()` and `Question::save()`

`bulk_commit.php` already routes everything through `Question::save()`.
The passage importer adds passage rows and a `passage_id`; it changes
nothing about how a question is validated or stored.

**No schema change.** `passages`, `questions.passage_id` and
`questions.passage_order` are all in `migrations/001_schema.sql`.

---

## Single-file papers

The sample has the answer and the worked solution in the same document
as the question:

```
Sol.    C
        E = F/q;  F = qvB
```

The existing importer expects two files matched by position. This one
needs a single-file mode where `Sol.` is the marker:

- `/^Sol\.\s*([A-F](?:\s*,\s*[A-F])*)/i` — the letters are the answer
- everything after, until the next question, is the solution
- a comma means multiple correct, exactly as the two-file key does

Options in these papers are uppercase `(A)`–`(D)`. `splitOptions()` is
already case-insensitive, so no change there.

---

## Before writing any of it — two unknowns

Both are answerable in five minutes: copy the `.docx`, rename the copy
to `.zip`, open `word/document.xml`, and look near a question.

**1. Is `Q.15` Word's own list numbering, or typed text?**

`DocxParser` finds questions by `<w:numPr>`. If the numbers are typed,
nothing is found at all — not a few questions, none. On screen the two
look identical.

If typed, the parser needs a second way in: a paragraph matching
`/^\*?\s*Q\.?\s*\d+/`. That is a real change to how blocks are split
and it should be a deliberate one, not a patch bolted on when the first
import returns zero.

**2. Are the two option columns a table, or tab stops?**

`(A)` and `(B)` sit side by side. Word does that either with a tab stop
or with a 2×2 table.

If it is a table, the parser never sees them: it walks `body->p`, and
paragraphs inside `<w:tbl>` are not direct children. Every option would
be silently missing. `AGENTS.md` already lists table-layout questions
as a known limitation.

If it is a table, `readBlocks()` has to walk table cells too, in
document order.

**3. Smaller, but worth knowing.** What marks the passage block —
always a `PARAGRAPH "X"` heading, or the bordered box? Is the box a
one-cell table or a paragraph border? And what does the `*` before
`Q.15` mean? It is on all four passage questions in the sample, so it
may be a passage marker, and if so it is a useful signal.

---

## Why this is parked rather than guessed at

Earlier in this project three versions of a Word macro were written
against an assumption nobody had checked. Each failed the same way. A
two-minute probe eventually showed the data the macro needed was never
on the clipboard at all — no version could have worked.

The same shape of mistake is available here. A passage parser written
against a guess about numbering and tables will run, produce plausible
output, and be wrong in a way that looks like a parsing bug rather than
a wrong premise.

So: get one real passage `.docx`, answer the three questions above,
then write it.

---

## Picking this up later

1. Get a passage `.docx` — two or three passages and their questions is
   enough.
2. Unzip it, answer the three questions above, write the answers in
   this file.
3. Then the brief: `qbank/passage_upload.php` →
   `qbank/passage_preview.php` → the existing `bulk_commit.php` path,
   with passage rows written first and `passage_id` set on each
   question.
4. The preview needs one thing the question preview does not: the
   passage shown once at the top of its group, with its questions
   under it, so the grouping can be checked at a glance.
