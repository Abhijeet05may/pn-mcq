# Phase 8 verification — the publish bridge

The bridge is built. This checks whether it works and whether it is
safe. Fix only what fails.

Three endpoints on a public server write into the live question bank.
That is a bigger surface than anything else in this app, and a mistake
here is not a broken page — it is the wrong data reaching students, or
a stranger writing into the database.

Read `AGENTS.md` first.

Report each line as **pass**, **fail**, or **not checked**. Do not
report a line as pass from reading the code. Every finding in this
project that mattered was found by requesting something, not by reading
a file — including one where the code was correct and the environment
was not.

---

# Part 1 — Security, for the agent

These come first. Until they pass, nothing else is worth testing.

## 1. An unsigned request is refused

Send a POST to each of `sync/preflight.php`, `sync/receive.php` and
`sync/verify.php` with a valid-looking body and **no signature header**.

- [ ] all three refuse, with 401 or 403
- [ ] none of them touch the database first
- [ ] the response says nothing about what a correct request looks like

## 2. A wrong signature is refused

Same three, with a signature computed from a different secret.

- [ ] all three refuse
- [ ] the comparison uses `hash_equals()`, not `==` or `===`

## 3. An old signature is refused

A correctly signed request with a timestamp ten minutes old.

- [ ] refused
- [ ] the same request replayed inside the window is refused the second
      time, or is idempotent by fingerprint so replaying changes
      nothing

## 4. The secret is not in the repository

- [ ] `git log -p -- config/` contains no secret
- [ ] `grep -rn "sync_secret" --include=*.php .` finds it only in
      `config/credentials.sample.php` as null, and in `config.php`
      reading it
- [ ] `sync/` contains no hard-coded fallback secret, and refuses
      outright when `SYNC_SECRET` is null rather than accepting
      everything

That last one matters. A bridge that treats "no secret configured" as
"no check needed" is an open door on a server where the file was not
copied.

## 5. Fetch the endpoints as a stranger

Request each of the three over plain HTTPS with no body at all, the way
a scanner would.

- [ ] no stack trace, no file path, no SQL, no PHP version
- [ ] a GET is refused; these are POST-only

---

# Part 2 — Correctness, for the agent

## 6. It goes through the front door

Read `sync/receive.php` and confirm:

- [ ] every question is written through `Question::validate()` and
      `Question::save()`, not a direct INSERT
- [ ] the chapter is resolved by **name and category**, never by id
- [ ] image filenames are generated server-side and the extension comes
      from `getimagesize()`, never from the submitted name
- [ ] the batch is wrapped in a transaction
- [ ] a question whose fingerprint already exists is skipped and
      reported, not inserted again and not overwritten

## 7. Nothing flows backwards

- [ ] no endpoint returns question text, options, answers or solutions
- [ ] `verify.php` returns only counts and fingerprints
- [ ] nothing on the local side writes to the live database except
      through these three endpoints

## 8. It fails loudly

- [ ] a batch that half succeeds reports which questions went and which
      did not, by position
- [ ] there is no code path that ends in a bare "sync failed"

---

# Part 3 — The real test, for you

Everything above can pass on a bridge that has never moved a question.
This is the part that says whether it works.

## Setup

- [ ] the same `sync_secret` is in `config/credentials.php` on **both**
      machines
- [ ] `sync/` is uploaded to the live server
- [ ] pick a chapter on local that is **not** on live, with figures and
      at least one multiple-correct question

## First publish

- [ ] Run checks passes, and the numbers match what you expect
- [ ] the preview says the chapter will be created, and the question
      count is right
- [ ] publish completes without timing out
- [ ] the final line reports the count you expected, 0 failed

## On live, immediately after

- [ ] the chapter exists, with the same name and category
- [ ] the question count matches
- [ ] open three questions at random: text, options and answer all look
      right
- [ ] the figures display — not broken icons
- [ ] an equation renders as maths
- [ ] a question that was hidden on local is hidden on live

## Publish the same chapter again

- [ ] it reports everything skipped, nothing added
- [ ] the live question count is unchanged
- [ ] no duplicate chapter was created

This is the one that protects you from a timeout. Without it, a retry
inserts everything twice.

## Interrupt it

- [ ] start publishing a large chapter and cut your network partway
- [ ] the screen says what went and what did not
- [ ] reconnect and publish again — it resumes, and the final count on
      live is right, with no duplicates

## Then take a test on live

- [ ] the published chapter appears in the student's list
- [ ] take a test from it, on a phone
- [ ] the figures load
- [ ] the multiple-correct question, answered with one of two correct
      options, scores **+1**

That last line closes the loop: the question was written locally,
travelled over the bridge, and is marked correctly at the other end.

---

## What to report back

The two files I want to see are `sync/receive.php` and
`qbank/publish.php` — the first because it writes to the live database
and verifies the signature, the second because it decides what is sent.

Plus `git log --oneline` for this phase, and the result of Part 3's
"publish the same chapter again", which is the single most useful line
in this document.
