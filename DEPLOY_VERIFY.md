# Deployment verification — physicsnavigator.com

The server is set up. What has not been confirmed is that the
application works on it. This is a verification pass, not new work: fix
only what fails.

Read `AGENTS.md` first.

Report each line as **pass**, **fail**, or **not checked**. Do not
report a line as pass on the strength of reading the code — several of
these have already looked correct in a file and been wrong in the
browser.

---

# Part 1 — For the agent

## 1. Nothing left behind

Fetch each of these on the live site and record the status code:

```
/.git/config
/.git/HEAD
/setup_check.php
/tools/setup_check.php
/dbtest.php
/migrations/001_schema.sql
/config/credentials.php
/config/credentials.local.php
/lib/Db.php
/includes/header.php
```

Every one must be 403 or 404. Anything that returns content is a
finding — `/.git/` in particular exposes the entire source history.

## 2. Errors do not leak

`APP_ENV` is worked out from the hostname, so the live site should be
`production`: errors logged, never printed.

Confirm by reading `config/config.php` that on production
`display_errors` is off and the exception handler prints one sentence
with no trace, no file path, no SQL.

Then request a URL that will throw — an `attempt_view.php?id=999999`
for an attempt that does not exist — and confirm the response is a
plain message and not a stack trace.

## 3. Uploads cannot execute

The file-name rule has already been shown to work: a text file called
`evil.php.jpg` was refused, and a JPEG called `test.php` was stored as
`.jpg`.

What has not been confirmed is the server side. Take the polyglot image
already uploaded — a valid PNG with `<?php echo "EXECUTED"; ?>`
appended — find its stored URL under `uploads/questions/`, and request
it. It must return the image. If the word EXECUTED appears anywhere in
the response, stop and fix `uploads/.htaccess` before anything else.

Hostinger runs LiteSpeed, which reads `.htaccess` but treats some
directives differently from Apache. Do not assume the directive that
works locally holds here — request the file.

## 4. The local and live copies agree

Diff the deployed files against the repository. List anything that
differs, is missing, or exists on the server and not in the
repository — other than `config/credentials.php` and
`assets/vendor/katex/`, which are expected.

A file edited directly on the server and never committed is the next
thing to be silently overwritten.

## 5. KaTeX is really there

Request `assets/vendor/katex/katex.min.js` and
`assets/vendor/katex/katex.min.css` and confirm both return content
rather than a 404 page with a 200 status.

---

# Part 2 — For you, in a browser

These cannot be delegated. Each one has failed at some point in this
project despite the code looking right.

## Scoring

- [ ] take a practice test on the live site: some right, some wrong,
      some blank, one marked for review
- [ ] the result page shows a score
- [ ] `admin/attempt_view.php` for that attempt shows the **same**
      score
- [ ] the per-question marks on that page add up, by hand, to the total
- [ ] if the chapter has a multiple-correct question, choose one of two
      correct options and confirm it scores **+1** — not +4, not −1

The last line is the one that matters. Every JEE Advanced paper this
app marks depends on it.

## Figures and maths

- [ ] a question with a figure shows the figure, not a broken icon
- [ ] an equation renders as maths, not as `$\frac{a}{b}$`
- [ ] the same two on a phone

## Roles

- [ ] sign in as the editor account
- [ ] the Results group is absent from the sidebar
- [ ] typing `/admin/attempts.php` into the address bar is refused
- [ ] as admin, disable that editor account, then reload a page in the
      editor's session — it must sign them out on that page load, not
      whenever the session happens to expire

## Printing

- [ ] open a report sheet and use the browser's print preview
- [ ] the sidebar, buttons and navigation are gone
- [ ] the sheet fits one page

Print preview, not the screen. A sheet that looks right on screen and
breaks across two pages is the usual failure here.

## Phone, on mobile data

- [ ] sign-in and student pages load
- [ ] a full test: every option visible including the last one on a
      question with a large figure
- [ ] the three action buttons stay reachable while the question
      scrolls
- [ ] the palette opens, jumping to a question closes it
- [ ] rotating to landscape strands nothing off screen

## Housekeeping

- [ ] `app_key` in `config/credentials.php` has been changed from the
      one that was shared in chat
- [ ] the database password has been changed, and the new one is in
      `config/credentials.php`
- [ ] the seeded `admin` / `changeme` account is disabled, not just
      renamed

---

## When every line passes

Phase 7 is done and the app is genuinely live. What remains is Phase 8,
the publish bridge, which is what lets a chapter be imported on the
machine that has Imagick and then sent up.