# AI credits: students pay for AI use with prepaid credits

**Status:** idea, not built. Proposed 11 Dec 2026, after release 2.5.0 (DPPs
written with the AI). Nothing in this file exists in the code yet. The open
decisions at the end must be settled with the owner (or the client) before
any work starts, and the schema needs approval before it is written.

**Why it exists:** AI work costs money per use (tokens). Students who use the
AI a lot should pay for what they use. The idea is a site currency that is
bought with rupees and spent on AI features. It is written down here so it can
be built for this institute or added when the app is installed for another
client.

This file is not in the client release zip (`tools/build_release.php` ships
only `CHANGELOG.md` and `INSTALL.md` from the root), so it stays a plan for
whoever builds the feature.

---

## 1. The idea in one paragraph

A student buys a pack of credits (for example ₹99 for 110 credits) through
the payment gateways the site already has. Each AI action has a fixed price
in credits that the admin sets, shown on the button before the student
presses it. Credits are held when the action starts and taken only when the
AI answers. If the AI fails, they come back. A small free daily allowance
stays, so new students can still try the AI.

---

## 2. Price per action, never per token

The student is charged a fixed price per action, not by the tokens used.

- Tokens vary from call to call. The same "explain this question" can cost 3
  or 7 units, so the student cannot know the price in advance and stops
  trusting it.
- A fixed price can be shown before the press: *"This costs 20 credits. You
  have 140."*
- Refunding a failed call is simple: give back exactly what was held.

Tokens are still recorded per call, as today (`ai_usage`, `AiClient::logUsage()`).
They are used only for the owner's report on what the AI cost against the
credits sold (section 8).

Example price list. **These are placeholders.** Set the real prices from real
cost data (section 9).

| AI action (existing code)                                   | Credits |
|-------------------------------------------------------------|---------|
| Explain a question (`student/ai.php` explain)               | 1       |
| AI teacher, one typed question (`AiTutor`)                  | 2       |
| AI teacher, a question with a photo                         | 3       |
| AI review of a finished test (summary / coach)              | 3       |
| A student's own DPP, 10 questions with the second check     | 20      |
| A saved explanation given again (`ai_cache` hit)            | 0       |

A saved explanation costs us nothing (`Ai::noteReuse()`), so it should be free.

---

## 3. Name: avoid the word "money"

Call it **Credits** or **Coins**, with the brand in front ("Grit Credits"),
never "money". Each client can name it; the name is a setting, not code.

The word "money" suggests a real currency. In India, a currency that can only
be spent on this site's own services, with no cash withdrawal and no transfer
between users, is a *closed system* prepaid instrument and needs no RBI
licence. Keep it closed:

- spent only on this site's own AI features;
- never paid out in cash;
- never moved from one student to another;
- these three rules written in the Terms.

**Check with a CA before launch:** when GST applies (at sale of the pack or at
use) and what the receipt must show. Decision F15 (GST invoices) is still open
in this app.

---

## 4. Packs

Packs are sold through the existing gateways: Razorpay and PayU through
`Payments`, with the signature check and a single `markPaid()`. Offer codes
(`Coupons`) work on packs too. Do not sell very small packs: the gateway's
charge (about 2%, with a minimum) eats a ₹10 sale.

Example (the admin sets these):

| Pack | Credits | Bonus      |
|------|---------|------------|
| ₹49  | 50      | none       |
| ₹99  | 110     | 10 credits |
| ₹199 | 240     | 40 credits |

1 credit ≈ ₹1 is the easiest rate for students to understand.

---

## 5. Who pays what

- **Guest:** no AI, as now (or only the free allowance).
- **Free user (self sign-up):** keep a small free daily allowance (the
  existing Feature access value `ai_per_day`). Credits are spent only after
  the allowance runs out. With no free AI at all, new students never try it.
- **Institute student:** the client chooses one of two ways:
  - (a) AI free, as now, paid by the institute; or
  - (b) credits given every month (for example 100), by batch or for
    everyone, through a staff grant.
- **Paid plan:** a plan may include credits each month (a plan's own value,
  like the other plan values in `feature_access`).
- **Teachers' AI work** (the DPP writer, the question generator, the AI
  checker) stays the institute's cost and never touches a student's credits.
  Later, teacher users (`tutor/`) could buy and spend credits the same way.

---

## 6. How credits are kept and spent

Credits follow the same rules as fees (`lib/Fees.php`): a ledger that is never
edited.

- **One owner:** a new `lib/Credits.php` is the only reader and writer of the
  credit tables.
- **Ledger:** every change is one row and no row is ever changed or deleted.
  Each row has:
  - kind: `purchase`, `bonus`, `grant` (by staff), `hold`, `spend`,
    `release` (a failed call), `expire`, `adjust` (by staff, with a reason);
  - amount;
  - the reference (payment id, AI action and question or draft id, staff id);
  - time.
- **Balance:** worked out from the ledger, or kept in a balance row updated in
  the same transaction under a row lock. Never two spends on one balance at
  the same time.
- **Hold, then settle.** Before the AI call, hold the price (refused if the
  balance is short). On an answer, turn the hold into a spend. On a failure or
  a timeout, release it. A hold left open (the page died) is released by the
  cron after a few minutes. A student never loses credits without an answer.
- **One place decides an AI action:** `Ai::forStudent()` / `Ai::remaining()`
  first use the free allowance, then credits. Every student AI entry point
  goes through it: explain, the AI teacher, the summary, practice questions,
  own DPPs. Never charge in a page.
- **Expiry:** bought credits last 12 months, bonus credits 3 months, used
  oldest first. Show the dates on the wallet page and in the Terms.
  Expiry is a ledger row written by the nightly cron, never a silent change.
- **Refunds:** no cash refund for credits. Only when money was taken and no
  credits were given (handled like `Fees::recordMissing()`).

---

## 7. Children and parents

Most students are under 18. Before launch:

- Email the parent on every purchase (parent accounts exist: `Guardian`,
  `Notify`).
- A limit on purchases a day per student.
- A parent can switch purchases off for their child (from the parent account).
- The Privacy Policy and Terms name the wallet; move `Privacy::VERSION` so
  every account agrees again.

---

## 8. What the admin and the super admin see

- **Control Panel:** feature `ai_credits`, off until switched on
  (`Features::OWN_SETTING`, like online fees).
- **Admin settings:**
  - the name of the credits;
  - packs (price and credits);
  - the price of each AI action;
  - expiry periods;
  - the monthly credits for institute students and for each plan.
- **Staff actions:**
  - grant credits to a student or a batch (with a reason);
  - adjust a balance (with a reason).
  Each is a line in `staff_audit`.
- **Super admin report:**
  - credits sold (₹), credits spent, credits expired;
  - credits still held by students (money taken for work not yet done: a
    liability to show the accountant);
  - real AI cost from `ai_usage` and `AiGenerator::cost()`, and the margin;
  - per student, reusing `super/ai_students.php`.
- **Student:**
  - a wallet page (balance, packs, history, expiry dates);
  - the balance in the top bar while the feature is on;
  - the price on every AI button.

---

## 9. Setting the prices

Measure before setting the prices:

1. Run 1–2 weeks with the current limits.
2. Read the real cost per action on `super/ai_students.php` (tokens and the
   estimated ₹ per student and per helper).
3. Price each action at about 3–5 times its real cost. The margin pays for:
   - the gateway charge;
   - GST;
   - the free allowance;
   - failed calls;
   - a change in the AI provider's prices.
4. Re-check every few months; the prices are settings, so changing them needs
   no release.

---

## 10. Order of work

1. **Wallet first** (one release, new migration, schema approved first):
   - tables and `lib/Credits.php`;
   - packs through `Payments`;
   - hold/settle around every student AI call;
   - wallet page, admin settings, grants, the report, the cron for holds and
     expiry;
   - Terms and Privacy;
   - test `tools/test_credits.php` (through `tools/scratch/run_with_mock.php`
     and `tools/pay_mock.php`).
2. **Then the student's own DPP** (planned as 2.6.0, migration 098): it
   charges credits from its first day, so nothing needs to be changed later.
   (If the wallet is not wanted for a client, the own DPP falls back to the
   Feature access limit "Own DPPs a day" already planned.)
3. Later, if wanted:
   - credits for teacher users;
   - gift credits from a parent to a child;
   - credits as a reward for streaks or badges (only if the client wants it;
     keep rewards small and never in place of paid packs).

---

## 11. For another client

- Everything a client would change is a setting, never code:
  - the name;
  - the rate;
  - packs;
  - action prices;
  - expiry;
  - who gets free AI.
- A client that does not want paid AI leaves the feature off. The app behaves
  exactly as today (free allowance and plans).
- Each client needs its own gateway keys (`admin/payment_settings.php`), its
  own Terms wording about credits, and its own CA's word on GST.

---

## 12. Decisions still open

1. Name: "Credits" or "Coins" (with the brand in front)?
2. Rate: 1 credit = ₹1?
3. Keep a free daily allowance for free users? How much?
4. Institute students: AI free (institute pays), or monthly credits?
5. Saved explanations free (0 credits)?
6. Expiry: 12 months for bought, 3 for bonus, or never?
7. Build the wallet before the student's own DPP?
8. Purchase limit per day for students under 18, and the parent's switch: yes?
