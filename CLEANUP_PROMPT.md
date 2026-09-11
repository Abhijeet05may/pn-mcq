# Cleanup pass — everything outstanding before deployment

Read `AGENTS.md` first. Phases 1 to 6 are done. This is a list of loose
ends, not a new feature. Work through it in order.

Project root: `D:\Program Files\XAMPP\htdocs\pn-mcq`
The path contains a space. Quote it in any script.

**One commit per task.** Report what you changed, not that you changed
it.

---

## Task 1 — Imagick loads in CLI but not in Apache

This is the important one. Everything else here is tidying.

`php.exe` reports `imagick: yes` with EMF and WMF coders both present.
Apache, reading the same `php.ini` with the same `extension_dir`,
reports `imagick: no`.

Config is therefore not the problem. The DLL cannot load inside the
Apache process. `php_imagick.dll` depends on the `CORE_RL_*.dll` files
that sit in `xampp\php\`; the CLI finds them because they are beside
`php.exe`, and Apache — which runs out of `apache\bin` — does not.

Fix it, then prove it:

**First try** adding `D:\Program Files\XAMPP\php` to the machine `Path`.
The Control Panel must be fully closed and reopened afterwards, not
just Apache restarted — a new `Path` only reaches a newly started
process.

**If that does not take**, copy the dependencies next to Apache:

```
xampp\php\CORE_RL_*.dll    -> xampp\apache\bin\
xampp\php\IM_MOD_RL_*.dll  -> xampp\apache\bin\
xampp\php\X11.dll, Xext.dll -> xampp\apache\bin\
```

Untidy — the same DLL in two places — but reliable on XAMPP.

**Proof, in the browser and not the CLI:** `tools/setup_check.php` must
show Imagick loaded and the EMF and WMF coders present. Then import a
`.docx` containing a Word drawing and confirm the note "This is a WMF
drawing, which browsers cannot display" no longer appears and a picture
shows instead.

Do not report this task as done on the strength of a CLI check. The CLI
has been saying yes throughout while the application saw no.

### While Apache is being restarted anyway

- `php.ini`: uncomment `extension=gd`. The setup check reports it
  missing and `AGENTS.md` expects the code to degrade gracefully
  without it, not to be run without it by accident.
- `php.ini`: `post_max_size = 64M`. It is currently equal to
  `upload_max_filesize` at 40M, and a 40M upload also carries the rest
  of the form, so the ceiling is reached slightly before the file is.
- Delete `ini.php` from the project root when finished. It was a probe.

---

## Task 2 — The table header hides the first row

My earlier instruction was wrong and this is the correction.

`.table th` in `assets/css/admin.css` has `top: var(--topbar-h)`. I
asked for that to stop the sticky header sliding under the page header.
It does the opposite of what I expected: `.table-wrap` has
`overflow-x: auto`, which makes it a scroll container, so `position:
sticky` resolves against the wrap rather than the viewport. The offset
pushes the header 56px down inside its own table and swallows the first
row.

On the chapters screen this hid the first chapter entirely, which
looked for a while like a database problem.

```css
.table th {
  position: sticky;
  top: 0;          /* was var(--topbar-h) */
  z-index: 10;
  background: var(--surface-page);
}
```

Check it on a long list: the header stays at the top of the table, and
the first row is visible.

---

## Task 3 — Dead markup in `includes/footer.php`

The footer still carries two things from before the shell was rewritten:

```html
<div class="drawer-overlay" onclick="...">
<script>function toggleSidebar() { ... "sidebar_collapsed=" ... }</script>
```

Both are stale. `.drawer-overlay` no longer exists in the stylesheet —
`.drawer-scrim` replaced it — so that div is an unstyled empty element.
Worse, this `toggleSidebar()` writes a cookie named
`sidebar_collapsed` while `includes/header.php` reads `pnq_sidebar`, so
collapsing the sidebar never survives a reload.

Delete both. The working versions are already in `assets/js/theme.js`
and `includes/header.php`.

---

## Task 4 — Class names that do not exist

Two names drifted, and CSS fails silently: an element with an unknown
class simply renders unstyled, and nobody notices until it looks
slightly wrong.

Grep `admin/` and `qbank/` for each and fix every hit:

- `panel-header` → `panel-head`
- `pill-success` → `pill-ok`
- `notice-warning` → `notice-warn`

Then grep the same two directories for `--s-` and `--cbt-`. Those are
student tokens. The student side is always light, so they do not change
with the theme: used on a staff screen they look correct in light mode
and become unreadable in dark. Every hit becomes a `--text-*`,
`--surface-*`, `--border*` or `--state-*` token.

Also grep both directories for `#` hex values and `rgba(`. Colours live
in `tokens.css`. If a colour is genuinely needed and missing, add a
token with a comment saying what it means.

---

## Task 5 — The quiz screen on a phone

On a phone the two-column layout stacks, which leaves the question in a
fixed box with its options clipped and the palette taking most of the
screen. A student cannot see the fourth option.

Fix: on a phone the right-hand panel becomes a bottom sheet. The
question fills the screen, the three action buttons stay under the
thumb, and the palette is one tap away.

1. Append the supplied `student-mobile.css` to
   `assets/css/student.css`.
2. Apply the two snippets in `MOBILE_QUIZ_SNIPPETS.md` — one button and
   one scrim in `student/quiz.php`, one block in `assets/js/quiz.js`.
3. Call `updatePaletteButton(answered, total)` wherever the palette
   counts are already recalculated, so the button and the sheet never
   disagree.

No markup is moved. The same `.quiz-panel` is repositioned by CSS, and
on a desktop nothing changes at all.

Test at 360px wide with the device toolbar, then confirm on a real
phone. A narrow desktop window does not reproduce the on-screen
keyboard or the safe-area inset.

---

## Task 6 — Check `get_setting()` exists

`admin/attempt_view.php` and `student/quiz.php` both call it. If it is
not in `lib/Helpers.php`, add it: read one key from `app_settings`,
return null when absent, and cache the table in a static so a page
reading five settings runs one query.

Only the five seeded keys are ever read or written. A settings helper
that accepts any key is a way to write anything into that table from a
form.

---

## Task 7 — `PROJECT_STATUS.md`

Part 2 Step 1 says converting old equations is "only needed if the file
was written with the old Equation Editor". Two real chapter files have
now been examined: one held 57 `Equation.3` OLE objects and its answer
key held 122. Before conversion, twelve of forty-one questions failed
to import; after it, one did.

So it is not an exception, it is the normal state of these documents.
Move it into the required checklist:

```
[ ] Ctrl+A → Convert to Office Math, on BOTH the paper and the key
[ ] Verified: no "Equation.3" left in word/document.xml
```

Add the verification too — rename a copy to `.zip`, open
`word/document.xml`, search for `Equation.3`. There should be none.

Add a second note under it: a figure drawn inside Word as grouped
shapes has no image file at all, so no converter can extract it. Those
have to be turned into pictures in Word, or replaced from the import
preview.

---

## Done when

- `tools/setup_check.php`, opened in a browser, shows Imagick with EMF
  and WMF present
- a `.docx` with a Word drawing imports with a visible picture
- the first row of every table is visible
- collapsing the sidebar survives a reload
- `admin/` and `qbank/` contain no `--s-`, no `--cbt-`, no hex, no
  `rgba(`, and none of the three dead class names
- the quiz is usable on a 360px screen: all options visible, actions
  reachable, palette opens and closes
- `git log` shows one commit per task
