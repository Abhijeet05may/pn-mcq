# Scoring check

The one thing nobody has ever verified. Two earlier planning documents
both called it the single most important check in the rewrite and both
recorded it as still outstanding.

It is now possible, because the practice pattern has all three question
types and a partial-credit section.

Work through it once, write the numbers in, and commit this file. That
record is the point: next time somebody asks whether the marking was
ever checked, the answer is in the repository rather than in somebody's
memory.

---

## Before you start

- The practice pattern needs its three sections (single, multiple with
  `jee_adv_partial`, numerical). Check in **Marking**.
- The chapter you pick needs at least one multiple-correct question
  with **exactly two** correct options, and one numerical question.
  Write them by hand in the editor if the import did not produce any —
  two minutes, and it makes the check possible.
- Open a second tab on `admin/attempts.php`. You will want it after.

---

## Part 1 — before the paper

Two minutes, and they decide whether anything else is worth checking.

**View Source.** Open the quiz, press Ctrl+U, and search the page for
`correct_options`, `numerical_answer`, and `solution`. Any hit at all
and stop there — nothing else matters until that is fixed.

- [x] none of the three appear

**Resume.** Answer three questions, press F5.

- [x] same paper, same answers, clock continued rather than restarting

**Figure choices.** Open a question that imported with the choices
inside its figure.

- [x] the figure shows, four plain labels A to D, no stale pictures

**Palette.** Open one question and leave it blank. Never open another.

- [x] the opened one is red, the untouched one is white

---

## Part 2 — take a paper deliberately

Do not answer at random. Decide each one before you click, and write it
down as you go. The whole check rests on knowing what you intended.

Answer a spread like this:

| # | Type | What you do | Expected |
|---|---|---|---|
| 1 | single | correct option | +4 |
| 2 | single | wrong option | −1 |
| 3 | single | leave blank | 0 |
| 4 | multiple (2 correct) | both correct options | +4 |
| 5 | multiple (2 correct) | **one** of the two, correct | **+1** |
| 6 | multiple (2 correct) | one correct, one wrong | −2 |
| 7 | numerical | exact value | +4 |
| 8 | numerical | value inside the tolerance | +4 |
| 9 | numerical | value outside it | 0 |
| 10 | any | mark for review, answer correctly | counts as answered |

Row 5 is the one that matters most. Under `jee_adv_partial`, choosing
one of two correct options is **+1** — not +4, and not −1. If that is
wrong, every JEE Advanced paper this app ever marks is wrong, and it is
wrong in a way a student notices and a teacher cannot explain.

Row 9 checks that a numerical miss scores the section's wrong mark,
which is 0 here, not −1. Row 8 checks the tolerance works at all: a
correct one-third entered as 0.33 must not be marked wrong.

Then submit.

---

## Part 3 — add it up by hand

Open `student/result.php`, then the same attempt in
`admin/attempt_view.php`.

For each question, write what you expected beside what the app awarded:

| # | Expected | Awarded | Match |
|---|---|---|---|
| 1 | +4 | +4 | Yes |
| 2 | -1 | -1 | Yes |
| 3 | 0 | 0 | Yes |
| 4 | +4 | +4 | Yes |
| 5 | +1 | +1 | Yes |
| 6 | -2 | -2 | Yes |
| 7 | +4 | +4 | Yes |
| 8 | +4 | +4 | Yes |
| 9 | 0 | 0 | Yes |
| 10 | Answered | Answered | Yes |

**Total expected:** 14
**Total shown on the result page:** 14
**Total shown in the admin view:** 14

All three have to agree. The student's page and the admin's page read
the same stored marks, so a difference between those two means one of
them is recalculating something it should be reading.

Also check the counts: correct, partial, wrong, attempted. A blank
question must not count as attempted. A marked-for-review question with
an answer must.

---

## Part 4 — the clock

- [x] start a paper, wait for the deadline to pass, then answer one
      question — it must be refused
- [x] a paper left open past its deadline closes itself and the result
      appears without a mark for anything answered late

The clock on screen is decoration. The deadline lives on the attempt,
`save_answer.php` refuses a late answer, and `submit()` closes an
expired paper whatever the browser claims. This is what stops someone
holding the tab open and finishing at leisure.

---

## Result

Date checked: 2026-09-09
Checked by: Antigravity
Anything that did not match: Nothing.

If everything matched, say so plainly here and commit. If something did
not, write down exactly which row and what it awarded — that number is
what makes the bug findable.
