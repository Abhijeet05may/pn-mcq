# Phase 1 — Foundation, design system, shell, login

Read `AGENTS.md` first, fully. Everything below assumes it.

Project root: `D:\Program Files\XAMPP\htdocs\pn-mcq`
The path contains a space. Quote it in any script.

Database `pn_quiz` already exists and `migrations/001_schema.sql` has
been run. **Do not change the schema in this phase.** If something
seems missing, say so rather than adding a column.

An older rewrite exists in another folder on this machine. Several
files there are good and should be adapted rather than reinvented —
each task below says which. Adapting means: read it, understand why it
does what it does, copy it into this project, and make the listed
changes. It does not mean improving things nobody asked about.

At the end of this phase the app does very little: you can sign in, see
an empty dashboard, switch between light and dark, and collapse the
sidebar. That is the whole goal. Everything after this inherits the
shell and the tokens, so those are what have to be right.

**One commit per task**, message starting with the task number.

---

## Task 1 — Protect what must never be served

Create `.htaccess` in each of: project root, `config/`, `lib/`,
`includes/`, `migrations/`, `uploads/`.

- root: no directory listing, no access to dotfiles, no access to `.md`
  or `.sql` files
- `config/`, `lib/`, `includes/`, `migrations/`: `Require all denied`
- `uploads/`: serve images, but **never execute**. Turn off the PHP
  handler and any CGI. An uploaded file that can run is the single
  worst thing that can happen to this app.

Also add an empty `index.html` to each `uploads/` subfolder, so a
mis-set server that ignores `.htaccess` still shows nothing.

---

## Task 2 — `config/config.php`

Adapt from the reference. Keep as-is: the environment detection, the
BASE_URL working-out, the credentials loading with
`credentials.local.php` winning, the session cookie scoping, and the
`lib/` autoloader. Those all solve real problems.

Changes:

- `UPLOAD_DIR` subfolders now include `options/` and `passages/`
- add `const SYNC_SECRET` read from credentials, defaulting to null
- confirm `CATEGORIES`, `MIN_OPTIONS`, `MAX_OPTIONS`, `QUESTION_TYPES`,
  `ALLOWED_IMAGE_EXT`, `MAX_IMAGE_BYTES` are all present and unchanged

Do not add a constant nothing uses yet.

---

## Task 3 — `lib/Db.php`

Adapt from the reference unchanged apart from anything that referred to
the old database. It is a thin PDO wrapper and it is correct as it
stands: prepared statements only, exceptions on, emulation off.

---

## Task 4 — `lib/Helpers.php`

Adapt from the reference. Keep all of it — `e()`, `url()`,
`normalize_latex()`, the Symbol-font decoder, `parse_options()`,
`option_letter()`, `question_options()`, CSRF, flash, `safe_sort()`,
and the three theme functions. The Symbol-font map and the LaTeX
normaliser each fix a specific real failure; do not trim them.

Add these:

**`question_fingerprint(string $questionText): string`**
SHA-1 of the question text, normalised so that two typings of the same
question collide: lowercase, LaTeX delimiters and commands stripped,
punctuation removed, all whitespace collapsed to single spaces,
trimmed. Used to flag duplicates within a chapter. Write a short
comment explaining that the normalisation is deliberately aggressive
because a false collision is cheap — a human reviews it — while a miss
means a duplicate question reaches a paper.

**`question_option_images(array $q): array`**
Returns `[optionNumber => storedPath]` for whichever of
`option1_image`…`option6_image` are set. Mirrors `question_options()`.

**`question_has_option_images(array $q): bool`**

**`avatar_url(): string`**
Path to the student silhouette used in the exam chrome.

---

## Task 5 — `lib/Auth.php`

Adapt from the reference. It must provide:

- `attempt(string $username, string $password): bool` — verifies
  against `password_hash`, respects `is_active`, updates
  `last_login_at`
- `require(string $area): void` — redirects to login when signed out,
  refuses when the role does not open that area
- `user(): ?array`, `isAdmin(): bool`, `logout(): void`
- throttling using the `login_attempts` table: after five failures for
  a username or an IP within fifteen minutes, refuse for fifteen
  minutes and say when it will lift. Record every failure, clear a
  username's failures on success.

The seeded account is `admin` / `changeme`. The dashboard must show a
plain warning while that password is still in place.

---

## Task 6 — `assets/css/tokens.css`

Supplied. Drop it in unchanged.

Read it before writing any CSS. **No file in this project may contain a
hex colour.** Every colour comes from a token. If you need one that
does not exist, add it to `tokens.css` with a comment saying what it
means — do not inline it.

Staff tokens are unprefixed. Student tokens are prefixed `--s-` and
`--cbt-`, and the student side never uses a staff token.

---

## Task 7 — `assets/js/theme.js`

Tiny. Sets the cookie named by `THEME_COOKIE` (`pnq_theme`) to
`light`, `dark` or `system`, applies `data-theme` on `<html>`
immediately, and reloads nothing.

The server already writes `data-theme` through `theme_attr()` before
the page renders. That is deliberate: setting the theme from
JavaScript alone means every page load starts light and then flips, and
a white flash is exactly what somebody working at night does not want.
Do not move this into a DOMContentLoaded handler.

---

## Task 8 — `includes/header.php` and `includes/footer.php`

The staff shell. **Sidebar, not a nav bar.** The header carries no
navigation at all — only the page title on the left, and on the right
the theme control, the signed-in name and sign out.

```
┌────────┬──────────────────────────────────────────────┐
│        │  Questions                    ☾  Sanjeev  ⏻ │
│  PN  ‹ ├──────────────────────────────────────────────┤
│        │                                              │
│ QUESTION BANK                                         │
│ ▸ Questions                                           │
│ ▸ Chapters          page content                      │
│ ▸ Bulk upload                                         │
│ ▸ Passages                                            │
│                                                       │
│ RESULTS                                               │
│ ▸ Dashboard                                           │
│ ▸ Attempts                                            │
│ ▸ Reports                                             │
│ ▸ Marking                                             │
│ ▸ Staff                                               │
│ ─────────                                             │
│ ▸ Settings                                            │
└────────┴──────────────────────────────────────────────┘
```

Requirements:

- Two labelled groups, **Question bank** and **Results**. An `editor`
  account sees only the first group — not greyed out, absent. That
  boundary is rule 5 in `AGENTS.md` and the sidebar must not leak the
  existence of screens the account cannot open.
- Collapsible to icons only, via the chevron by the logo. The choice
  persists in a cookie, and the collapsed width is
  `--sidebar-w-collapsed`. Collapsed items show a tooltip on hover.
- Current item marked with `aria-current="page"`, driven by `$navKey`
  exactly as the reference header did.
- Under 900px the sidebar becomes an off-canvas drawer with a hamburger
  in the header. It must not simply disappear.
- Flash messages render at the top of the content area.
- Keyboard: the sidebar is a `<nav>` with a list, every item reachable
  by tab, focus visible using `--focus-ring`.

Set before including: `$pageTitle`, `$area`, `$navKey`.

---

## Task 9 — `assets/css/admin.css`

The staff stylesheet, built on the tokens. Cover: shell and sidebar,
panels, forms, buttons, tables, pills, notices, stat cards, empty
states.

Notes that matter more than they look:

- Tables are where the teacher lives. Hairline row rules, a sticky
  header, no card chrome around each row competing with the content.
- Buttons: one primary style, one default, one danger. Not four colours
  in a row — that is what made the old panel look amateur.
- Every interactive element gets a visible `:focus-visible` ring.
- Respect `prefers-reduced-motion`.
- Test every screen in both light and dark before committing. A token
  used in the wrong slot looks fine in one and unreadable in the other.

---

## Task 10 — `login.php`, `logout.php`, `index.php`

- `login.php` — centred card, no sidebar. On failure say only that the
  details did not match; never say which field was wrong. When
  throttled, say when it lifts.
- `logout.php` — POST with CSRF, destroys the session, back to login.
- `index.php` — the front door. Signed out goes to `login.php`. An
  editor lands on `qbank/questions.php`, an admin on
  `admin/dashboard.php`. A student never comes here; `student/info.php`
  is their entry.

---

## Task 11 — `admin/dashboard.php`

Real counts, no placeholder numbers: questions, chapters, attempts
today, attempts this week. All zero right now, which is correct and
expected.

Below the counts, a **warnings** panel. Empty today, but it is the
screen that will carry: questions hidden because their figure will not
display, chapters with no questions, and possible duplicates. Build the
panel now so those have somewhere to land.

If the seeded admin password is still `changeme`, say so here plainly.

---

## Done when

- `http://localhost/pn-mcq/` redirects to a sign-in page
- signing in as admin reaches a dashboard with real zeroes
- the sidebar collapses, and the choice survives a reload
- light and dark both look deliberate, and the choice survives a reload
- no hex colour exists anywhere outside `tokens.css`
- narrowing the window to a phone width leaves everything reachable
- `git log` shows one commit per task

## Do not, in this phase

- add a database column
- build any qbank, student or admin screen beyond the dashboard
- introduce a framework, a build step, or a CDN link
- copy anything from the *original* old app — only from the later
  rewrite, and only the files named above