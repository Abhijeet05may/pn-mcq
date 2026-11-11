# Roadmap — from one institute's app to a sellable multi-subject platform

A planning document, not a binding spec like AGENTS.md and not a list of
discrete fixes like BACKLOG.md. This is the direction: what is being
built, what has been decided, what is still open, and what each
decision costs. Written in the same voice as AGENTS.md — plain English,
the reasoning included, nothing asserted that was not actually checked
against the code.

Last reviewed: 28 October 2026. Nothing in this file has been built yet
— it is a plan to work from once the owner says go.

---

## The vision, in one paragraph

Today the app is one institute's (Physics Navigator's) question bank
and test portal, physics only. The plan is to turn it into a product:
the same app, covering Physics, Chemistry, Biology and Mathematics,
sold to other coaching institutes ("owners") as their own branded
portal. A public homepage a student can reach from Google. A feature
list the platform owner can turn on or off per client. More ways to
get questions in (Word today; CSV, JSON and Excel later). A help
chatbot for students and staff. And a look at running AI locally
(Ollama) instead of paying per API call, where that makes sense.

---

## Decided so far

**One copy per client, not one shared app.** Each client (owner) gets
their own copy of the code and their own database, on their own
domain. Not one app with every client's data in one database.

*Why:* this is what the owner already described ("frontend badlna
hoga"), it needs no change to how any table or query works today (the
whole codebase assumes one tenant), and a mistake in one query can
never show one client's data to another, because there is no shared
database for it to leak across. The cost: there is no single button
that changes every client at once. See the next point.

**Feature control lives in each client's own `super/` area.** Not a
separate secret-key page, not a central server all the clients phone
home to. The platform owner signs in at that client's own
`super/login.php` (exactly as the super admin does today) and a new
page there turns that client's features on and off — the same place
that already holds maintenance mode, AI settings and the backup.

*Cost named out loud:* because of the first decision, this means **one
super admin panel per client**. Turning a feature off for every client
at once means visiting every client's panel and doing it there. There
is no global switch. If that becomes painful once there are many
clients, the alternative is a central license server (a new, separate
small service every deployment checks in with) — real extra
infrastructure, worth it only past some number of clients, not before.

---

## Still open

- Exact feature list (draft below — needs the owner's edits)
- Pricing/tiers, if the feature list is going to map onto what a client
  pays for (not this project's job to decide, but the feature list
  should be shaped so a tier is just "these flags on")
- Whether subjects (Physics/Chemistry/Biology/Maths) are themselves a
  toggle, or something every client can use and simply does not fill
  with questions if they only teach one
- Homepage content and look
- How many clients before "one panel per client" becomes the wrong
  trade (see above)

---

## 1. Feature list — a draft to react to

Not final. The point is to separate what every deployment needs from
what is a genuine on/off choice.

**Core — every deployment has these; turning them off would not leave
a working product:**
- Question bank: chapters, topics, the four question types, Word
  import, recycle bin, revision history
- Student test-taking: practice papers, mock papers, the Modern test
  screen, the server clock, resume, offline saving
- Scoring: server-side marking, including the JEE Advanced partial
  scheme
- Results and reports
- Staff accounts (editor / admin / super admin)
- Branding (name, logo, colours) — not really a toggle, every
  deployment sets its own once

**Candidates for an on/off switch:**
- AI question generator
- AI fixer (checks and corrects existing questions)
- AI review of the bank (flags old questions that may be wrong)
- Student AI helpers (explain this question, review my paper, a daily
  study plan)
- The planned help chatbot
- Exam Center UI (the realistic CBT screen, alongside Modern)
- Student accounts and sign-in (roll number + password, batches) —
  versus guest-only
- Study tools (bookmarks, "I understood this", practising from past
  mistakes, confidence tags)
- Doubts (a student asks staff a question)
- Announcements (staff broadcast a message to students)
- Leaderboard
- Scheduled tests tied to a batch (opens/closes at a set time, an
  attempt limit)
- Extra import formats, once built (CSV / JSON / Excel), perhaps as one
  "bulk import" tier rather than one flag per format

**Specific to this deployment, probably not a feature other clients
want:** publish/sync between a development copy and a live copy. That
is this project's own dev-to-production workflow (see AGENTS.md,
migration 014), not something an owner running a single site would
use, unless they too choose to run a dev and a live copy.

---

## 2. A repeatable way to stand up a new client

The goal: the tenth client should take an afternoon, not a week, and
nothing should be copied by hand from memory.

What this needs, roughly, once it is time to build it:

- **A clean template**: the code with no client's data in it — the
  database schema only (every migration, in order, same as
  `pn_db_update.php` already runs for an existing site, but against an
  empty database), generic placeholder branding, no seeded questions.
- **A first-run setup step**, in the spirit of `pn_check.php` and
  `pn_db_update.php`: takes the database credentials, runs every
  migration once, creates the first super admin account, sets the
  institute's name and logo, and is deleted once it has run — the same
  "delete this when you are done" discipline those two already follow.
- **A written checklist** for the parts that cannot be scripted: buy
  hosting, point the domain, upload the code, fill in
  `config/credentials.php`, run the setup step and delete it, set which
  features start on, check HTTPS, put the domain behind the WAF.
- **A private record of every client** — not a shared database (that
  would undo the first decision above), just something the platform
  owner keeps: each client's domain, super admin login, which features
  are on, and which migration they are up to. Without this, with more
  than a few clients, it becomes easy to lose track of who is on what
  version.
- **An update process**, not only a setup one: a bug fix or a new
  migration has to be pushed to every existing client in turn, the same
  way `pn_db_update.php` is used today, once per client.

---

## 3. Security and data protection

**No user's data leaking, in any way, is the first priority for this
whole project — ahead of any feature.** That is not one setting to turn
on. It has to hold at every point a request passes through, from the
network down to a single database query, for every user of every
client. What follows lists those points: which already hold as a hard
rule in this codebase, which are being added (the WAF), and which still
need checking.

### Every point data could leak from, and what holds it

- **Across clients.** Each client has its own database (the tenancy
  decision above). There is no query that could ever reach past one
  client's own data, because nothing is shared for it to reach. This is
  not a side effect of that decision — it is a big part of why it was
  the right one.
- **Through SQL.** User input never becomes part of a SQL string —
  every query goes through `Db::run/all/one/value/insert/update`, PDO
  prepared statements with bound parameters throughout (AGENTS.md rule
  3). A sort column is checked against a fixed list (`safe_sort()`)
  rather than taken from the request, because that is the one place a
  column name cannot itself be a bound parameter. Followed everywhere,
  this makes SQL injection structurally impossible, not merely
  unlikely — there is no string for an attacker's input to break out
  of. "Add a firewall against SQL injection" is the wrong frame for
  this specific risk; this is already handled, by how the code is
  written, not by a filter in front of it.
- **Through the network.** HTTPS on every client's domain, and — now
  decided, not just worth considering — **a web application firewall in
  front of every client's site** (Cloudflare is the practical default:
  free, works over DNS with shared hosting, forces HTTPS, blocks a
  lot of generic attack and bot traffic before it ever reaches PHP).
  This is a second, outer layer, not a replacement for the point above:
  a WAF cannot fix code that builds SQL by hand, and this codebase's
  rule means it never has to. It earns its place by stopping the
  traffic that never needed to reach the app at all.
- **Across roles within one deployment.** Every staff page starts with
  `Auth::require()` for its area (rule 5), and `qbank/` is kept from
  ever seeing a student's name, phone or marks while `admin/` is kept
  from ever seeing question-authoring (the layout section of AGENTS.md)
  — so one role cannot read what belongs to another, even by mistake.
- **Through another user's browser.** Every value printed into HTML
  goes through `e()` (rule 6), so one user's input can never run as a
  script in another user's session and steal it.
- **Through the AI.** Only question text and numbers are ever sent to
  an AI provider — never a student's name, phone or email (migration
  009's rules). A leak cannot happen through a provider seeing what it
  was never sent.
- **Through credentials.** Two different cases here, worth keeping
  separate because they are protected two different ways:
  - A key a staff member pastes into the app (an AI provider key, via
    `super/ai.php`) is already encrypted at rest — AES-256-GCM, keyed
    from `APP_KEY` (`lib/Ai.php::encrypt()`/`decrypt()`) — and never
    shown again beyond its last four characters (rule 7, migration
    009). This is the right pattern and needs no change.
  - `config/credentials.php` / `credentials.local.php` themselves (the
    database password, `APP_KEY`, `sync_secret`, and an AI key if put
    there instead of pasted in) are plain text in a PHP file, not
    encrypted. This is not an oversight to fix so much as a limit that
    is inherent to this class of file: encrypting it would need a key
    stored somewhere *other* than this same file for the app to
    decrypt it with, and typical shared hosting (Hostinger included)
    gives no OS-level secret store or environment-variable injection to
    hold that key instead. What actually protects it today: it is a
    `.php` file, so a direct request to it runs it and gets back
    nothing (it only `return`s an array, never echoes) rather than
    serving its text; it is never committed; and ordinary file
    permissions on the server. Worth tightening, each a real,
    checkable step rather than "encrypt it": confirm the file is not
    world-readable on live (as restrictive as the hosting account
    allows); confirm no backup under `super/` ever bundles it into a
    downloadable archive (ties into BACKLOG item 14); add the direct
    request to the adversarial test suite below so this is checked
    every time, not just once by hand.
  - One real gap, already named in `lib/Ai.php`'s own comment: there is
    no rotation path. Changing `APP_KEY` after a suspected leak makes
    every already-encrypted key unreadable, with nothing today that
    decrypts under the old key and re-encrypts under the new one. Worth
    a small tool for that before it is ever needed under pressure.
- **Through logs.** The AI code already takes care never to log a key;
  the same discipline should extend to never logging a name, phone or
  email either — worth auditing where it does not fully yet.
- **At the database itself.** The app should connect as a database user
  with only the privileges it needs for its own tables, not a
  full-admin account, so that even the worst case at the application
  layer cannot reach the rest of the server. Worth checking what each
  deployment actually uses. Live checked on 7 November 2026
  (`pn_server_check.php`): its user has all privileges on its own
  database only, and a 120 s statement limit — good. Each new client
  copy should be checked the same way.

None of this is a claim that nothing can ever go wrong — no honest
answer is that. It means the risk is cut down at every one of these
points at once, not just one, and the adversarial test suite below
exists to keep checking all of them, on a schedule, not only when
something is first built. If something does still get through, that is
also where the DPDP breach-notification duty above applies — worth
having a short, written "what we do first" for that day before it is
ever needed, not during it.

Two more worth checking, not yet confirmed either way:
- That `login_attempts` (already a table) actually throttles or locks
  out repeated failed sign-ins.
- The security headers the app sends (Content-Security-Policy,
  X-Frame-Options and the like).

### The DPDP Act

India's Digital Personal Data Protection Act, 2023 is real law and this
app holds real personal data — students' names, phone numbers, emails,
and for many of them, they are minors. Two things need saying plainly:

1. This is partly a **legal** question (what counts as valid consent,
   what a privacy policy must say, how parental consent for a minor is
   obtained and verified, how long data may be kept, what counts as a
   reportable breach) and partly a **technical** one (what the code
   actually does with that data). I can build the technical half. The
   legal half needs a lawyer who knows this Act — I am not one, and
   getting it wrong has real penalties attached, so this should not be
   signed off on my say-so alone.
2. What I can build, once asked: a privacy policy page; a consent step
   where data is first collected (guest sign-up, student account
   creation), including a path for a parent's consent for a minor;
   collecting only what a feature actually needs (already loosely the
   case — AGENTS.md already forbids sending a student's name or phone
   to the AI, for instance); a way for a student (or their guardian) to
   see and ask for their data to be deleted — which is also exactly
   what BACKLOG item 5, the guest-student delete feature, would give a
   first version of; and a retention setting, so data is not kept
   forever by default.

### Testing: periodic and adversarial, not a 24/7 AI agent

Here is the one place the ask needs correcting, not just carrying
forward.

An AI agent "always live", watching the production site in real time
and stepping in to stop an attack as it happens, is not the right tool
for that job, for three reasons: shared PHP hosting does not run a
persistent background process in the way that picture needs (a cron
job runs periodically, nothing on this hosting runs continuously);
real-time defence against a known attack class is exactly the job a
deterministic system (a WAF, prepared statements, a rate limit) already
does, reliably and fast — an LLM asked to judge every request live
would be slower, more expensive, and less reliable at that specific job
than the rule-based tools already doing it; and it would add real
ongoing cost and a new point of failure for a job those tools already
have covered. This is also how real enterprises actually split this
work: a WAF and rate limits do the live defending, and periodic testing
and review — sometimes AI-assisted — catch what slips through.

What I can genuinely commit to, and what "the small bots" should
become: **an adversarial test suite**, in the same shape as the
`tools/test_*_http.php` files already in this project (there are
already a dozen-plus of them, driving the app exactly as a browser
would). A security-focused one would, against a disposable copy of the
database, try: a SQL injection payload in every form field; an XSS
payload in every text field, checking it comes back escaped; a POST
with no CSRF token or a stale one; a staff page requested while signed
out; a `qbank/` page requested as a student; `config/`, `migrations/`
and `AGENTS.md` requested directly over HTTP, including
`config/credentials.php` and `credentials.local.php` by name — the
response must never contain `app_key`, `sync_secret`, a database
password or a provider key; an uploaded file whose
real content does not match its claimed type; and the actual request
sent to an AI provider, confirmed to hold no student name, phone or
email. Run it after any change
to auth, uploads or a form, and on a schedule otherwise. That is
concrete, buildable on what this project already has, and does the job
"small bots testing the app" actually meant, without pretending an
always-on LLM wall is either possible on this hosting or the right tool
even where it is.

---

## 4. AI cost: Ollama / self-hosting (carried over)

Short version, from the earlier conversation: Oracle Cloud's free
tier can genuinely run a small model (7–8B) and save real money, but
not at the quality of Gemini Flash — especially for the AI fixer's
"solve it myself and check against the key" job, or anything with
figures. Try it first on the lowest-stakes task (the planned chatbot),
not on the fixer or generator, which are already tuned against the
real API. "Train it on our data" is most likely better served by
giving it the question bank as context at request time (no training
needed) than by actually fine-tuning, which needs a GPU the free tier
does not have.

---

## 5. Multi-subject

Mostly already built: a chapter already has a `subject_id`
(`lib/Subject.php`, migration 009), and "with one subject every screen
looks as it did before" means the single-subject behaviour was kept on
purpose while the structure for more was put in. The work here is
mostly proving it end to end with a second subject's questions, not
building the mechanism from nothing.

---

## Suggested order

1. **Foundation** — the homepage; make the on/off pattern already used
   for AI (`AiGenerator::enabled()` hiding its own nav items) general,
   so any module can be gated the same way; prove multi-subject works
   with a second subject's worth of real questions; write up the
   theming process so re-branding a copy is a known set of steps.
2. **Multi-tenant** — the repeatable deployment process (section 2); the
   `super/` feature-control page.
3. **Import formats** — CSV and JSON first (no new technique needed),
   Excel after (same approach as the existing Word parser: it is also
   a zip of XML).
4. **AI expansion** — the chatbot; try Ollama there first; the
   adversarial test suite, built once and then run on a schedule from
   here on.

See also: AGENTS.md (the rules that do not change), BACKLOG.md (known,
scoped fixes for the app as it stands today).
