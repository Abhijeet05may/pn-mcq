# MCQ Platform: White-label Architecture Blueprint

Oct 19, 2026 · @Abhijeet

## Summary

Ek hi codebase aur ek hi database, jisme har coaching ek alag **tenant** hai. Superadmin naya tenant banata hai aur uski branding set karta hai; coaching ko apna naam, logo aur domain milta hai, par code ek hi rehta hai. Ye 8 faisle poore design ki neev hain:

1. **Multi-tenant SaaS:** har table mein `tenant_id`, aur coaching ki pehchaan subdomain se (jaise `physicsnavigator.tumharaapp.in`) ya unke apne domain se.
2. **4 roles + 1 optional:** Superadmin (tum), Admin (coaching owner), Teacher (admin ke neeche staff), Student, aur baad mein Parent (sirf dekh sake).
3. **Branding sirf Superadmin badlega:** naam, logo, rang, domain, report ka header aur signature. Admin ye nahi chhu sakta.
4. **Server hi boss hai:** timer ki deadline, scoring aur sahi answers sirf server pe. Browser ko kabhi correct answer nahi milta.
5. **Har answer ek row:** `attempt_answers` table mein option, laga time, confidence aur save time. Isi se result, rank, mistake notebook aur saare USP bante hain.
6. **Offline-safe answer queue:** answer phone mein queue hota hai aur tab tak dobara bheja jaata hai jab tak server confirm na kare.
7. **Ek student = ek account:** roll number ya mobile OTP login, attempt limit account pe lagegi, phone number pe nahi.
8. **Exam category har cheez se judi:** test pattern, test aur chapter sab ek category se jude, isliye mock papers galat category mein nahi dikhenge.

Tech stack ki salah: **Laravel (PHP 8.3) + MySQL**, kyunki tum already PHP aur MySQL pe ho, aur Hostinger jaise hosting pe chal jaata hai. Plain PHP mein multi-tenant, roles, queues aur security khud banana bahut risky hai.

## Roles aur hierarchy

Tumhari hierarchy (user → admin → superadmin) sahi hai. Maine do roles aur jode hain: **Teacher**, taaki ek coaching mein kai teachers alag login se kaam kar sakein, aur **Parent**, jo baad mein aayega.

&#91;embedded content: role hierarchy · superadmin, tenants, 4 roles\]

Har role sirf apne neeche wale ka data dekhta hai, aur har query `tenant_id` se filter hoti hai.

| Kaam | Superadmin | Admin | Teacher | Student |
| --- | --- | --- | --- | --- |
| Nayi coaching (tenant) banana / band karna | Haan | Nahi | Nahi | Nahi |
| Branding: naam, logo, rang, domain, signature | Haan | Nahi | Nahi | Nahi |
| Plan limits aur feature flags | Haan | Nahi | Nahi | Nahi |
| Teachers banana, permissions dena | Haan | Haan | Nahi | Nahi |
| Students, batches, roll number | Haan | Haan | Sirf apne batch | Nahi |
| Question bank, bulk upload | Haan | Haan | Haan | Nahi |
| Test banana aur schedule karna | Haan | Haan | Haan (apne batch) | Nahi |
| Answer key badalna + re-score | Haan | Haan | Approval ke saath | Nahi |
| Results, analytics, export | Sab coachings | Apni coaching | Apne batch | Sirf apna |
| Test dena, result, mistake notebook | Nahi | Nahi | Nahi | Haan |
| Kisi admin ki jagah login (support ke liye) | Haan, audit log ke saath | Nahi | Nahi | Nahi |

## System architecture

Har request pehle ye pata karti hai ki kaunsi coaching ki hai, phir baaki sab usi coaching ke data pe chalta hai.

&#91;embedded content: system architecture · resolver, app, data\]

Tenant resolver ek middleware hai: woh domain dekh ke `tenants` table se coaching dhundta hai, aur us request ki har database query pe apne aap `tenant_id` filter laga deta hai (Laravel global scope). Isse galti se bhi ek coaching ka data dusri ko nahi dikhega.

| Layer | Choice | Kyun |
| --- | --- | --- |
| Backend | Laravel (PHP 8.3) | Auth, roles, queues, validation ready; tumhari PHP skill kaam aayegi |
| Database | MySQL 8, ek database, `tenant_id` column | Shared hosting pe aasaan; 1 database mein sab coachings |
| Frontend | Blade + Tailwind + Alpine.js | Tum already Tailwind use karte ho; alag React app ki zaroorat nahi |
| Test screen | Chhota JS module + IndexedDB queue | Offline answer save aur timer sync ke liye |
| Math | MathJax / KaTeX | Physics formulas sahi dikhein |
| Files | `storage/tenants/{id}/` folder (baad mein S3/R2) | Har coaching ki images alag |
| Background jobs | Laravel queue (database driver) + cron | Rank, re-score, reports; shared hosting pe Redis zaroori nahi |
| Login OTP / WhatsApp | MSG91 ya Interakt jaise Indian provider | Har coaching apna sender ID le sake |
| Mobile | PWA (home screen pe install) | Alag Android app ki zaroorat nahi, baad mein bana sakte ho |

## White-label: superadmin kya badal sakta hai

Nayi coaching jodna = Superadmin panel mein ek form bharna; koi code change nahi. Abhi tumhare code mein "Physics Navigator", address, phone, "Sanjeev Kumar" aur signature image hardcoded hain (`view_summary.php`, navbar, footer). Ye sab `tenant_settings` mein chale jaayenge.

| Group | Settings | Kahan dikhega |
| --- | --- | --- |
| Identity | Coaching ka naam, short name, tagline | Header, login page, browser title, emails |
| Logo aur icons | Logo (light + dark), favicon, PWA app icon | Har page, phone home screen |
| Rang aur font | Primary, accent colour, font choice | Buttons, links, highlights (CSS variables se) |
| Domain | Subdomain (`abc.tumharaapp.in`) ya custom domain (`test.abccoaching.in`) | Login URL |
| Contact | Address, phone, email, WhatsApp number | Footer, result PDF |
| Report card | Header text, teacher ka naam, signature image, stamp, footer note | Result PDF / print |
| Exams aur categories | Kaunse exams (NEET, JEE Main, JEE Adv, BITSAT, CBSE...), default marking scheme | Test list, question bank |
| Plan limits | Max students, max admins/teachers, storage (GB), tests per month | Admin ko warning, block on limit |
| Feature flags | Mock tests, confidence tagging, mistake notebook, doubts, parent reports, Hindi toggle, rank/percentile | Feature on/off har coaching ke liye |
| Messaging | SMS/WhatsApp sender ID, API keys (encrypted) | OTP, notifications |
| Legal | Privacy policy aur terms ka text, data retention days | Login aur signup page |
| Status | Active, trial (end date), suspended | Suspended pe login band, data safe |

**Kya Admin badal sakta hai:** sirf apne operational settings, jaise default test duration, batch names, notice board, attempt limits. Branding ka koi option Admin panel mein dikhega hi nahi.

**Superadmin ke extra tools:** naya tenant ek "template" se banana (exams, categories aur sample chapters pehle se bhare), kisi admin ki jagah login karna (support ke liye, har action audit log mein), aur tenant ka poora data export ya delete karna.

## Database design

`tenants` aur platform-level tables ko chhod ke har table mein `tenant_id` hai, aur har unique index `tenant_id` se shuru hota hai (jaise `UNIQUE(tenant_id, roll_no)`). Ek hi student do coachings mein alag accounts rakh sakta hai.

| Table | Main columns | Note |
| --- | --- | --- |
| `tenants` | id, name, slug, domain, status, plan\_id, trial\_ends\_at | Har coaching ek row |
| `tenant_settings` | tenant\_id, branding JSON, report JSON, feature\_flags JSON, limits JSON | Sirf superadmin likhe |
| `users` | id, tenant\_id (superadmin ke liye NULL), role, name, phone, email, roll\_no, password\_hash, status | Role: superadmin, admin, teacher, student, parent |
| `batches` / `batch_user` | batch: id, tenant\_id, name, exam\_id, year; pivot: batch\_id, user\_id | Teacher bhi batch se juda |
| `exams` | id, tenant\_id, name (NEET, JEE Main...), default marking | Category ka asli ghar |
| `subjects` / `chapters` / `subtopics` | id, tenant\_id, exam\_id, parent id, name, order | Chapter ab exam se juda |
| `questions` | id, tenant\_id, subtopic\_id, type (single, multi, integer), difficulty, source (PYQ year), status, created\_by | Content alag table mein |
| `question_contents` | question\_id, lang (en, hi), stem, options JSON, solution, images | Hindi/English isi se |
| `question_keys` | question\_id, correct (JSON), numeric\_tolerance, version | Key change ka history |
| `test_patterns` | id, tenant\_id, exam\_id, name, duration\_min, sections JSON, marking JSON | Mock list ka bug yahan fix: pattern ka exam\_id |
| `tests` | id, tenant\_id, pattern\_id, type (practice, chapter, mock, live), title, start\_at, end\_at, max\_attempts, shuffle, show\_result\_at | Live test ka result baad mein |
| `test_batch` | test\_id, batch\_id | Test sirf assigned batch ko dikhe |
| `test_questions` | test\_id, section, question\_id, position, marks\_override | Fixed paper ke liye; practice mein random |
| `attempts` | id, tenant\_id, test\_id, user\_id, status (in\_progress, submitted, auto\_submitted, abandoned), started\_at, deadline\_at, submitted\_at, question\_order JSON | deadline\_at server ka sach |
| `attempt_answers` | attempt\_id, question\_id, response JSON, is\_marked, visited, time\_spent\_sec, confidence, client\_seq, saved\_at | `UNIQUE(attempt_id, question_id)`; har save upsert |
| `results` | attempt\_id, score, correct, wrong, skipped, section\_scores JSON, chapter\_scores JSON, rank, percentile | Submit ke baad banta, re-score pe dobara |
| `mistake_items` | tenant\_id, user\_id, question\_id, wrong\_count, next\_review\_at, streak, graduated\_at | Mistake notebook |
| `doubts` / `doubt_replies` | question\_id, attempt\_id, user\_id, text, image; reply: user\_id, text, audio\_url, is\_public | Smart doubt box |
| `notifications` | tenant\_id, user\_id, type, payload, read\_at, channel | App + WhatsApp |
| `audit_logs` | tenant\_id, actor\_id, action, target, before/after JSON, ip, at | Key change, impersonation, delete |
| `plans` | id, name, max\_students, max\_staff, storage\_gb, price | Platform-level, tenant\_id nahi |

Purane `student_scores.quiz_data` JSON ko migrate karke `attempts` + `attempt_answers` mein daalna padega, taaki purane results bhi naye result page pe dikh sakein.

## Test engine: chaaron bugs ka permanent fix

Chaaron bugs ki jad ek hi hai: browser ko sach maana gaya hai. Naye design mein server ke paas teen cheezein hain jo browser badal nahi sakta: `deadline_at`, har answer ki row, aur attempt ka status.

&#91;embedded content: attempt states · 1 active, 3 endings\]

**Bug 1: time khatam hone pe aakhri answer kho jaata hai**

- Answer option click hote hi save ho (500 ms debounce), 30 second wait nahi.
- Timer zero pe auto-submit pehle queue mein pade saare answers bhejta hai, phir submit. Submit request mein bhi pending answers saath jaate hain.
- Server deadline ke baad 30 second ki grace window rakhta hai sirf un answers ke liye jinka `client_seq` deadline se pehle ka hai. Uske baad attempt `auto_submitted`.
- Agar browser band hi ho gaya, toh cron job deadline nikalne pe attempt ko apne aap `auto_submitted` karke result bana deta hai.

**Bug 2: adhoora test chhod ke naya test shuru nahi hota**

- `start` pe agar koi `in_progress` attempt hai, toh chupchaap redirect nahi. Ek screen dikhe: "Physics Mock 3 chal raha hai, 1:42:10 baaki. Resume karo / Chhod do aur naya shuru karo."
- "Chhod do" pe confirm dialog, phir attempt `abandoned` aur uske answers ka score bana ke save (practice mein result dikhe, mock mein admin ki setting ke hisaab se attempt count ho).
- Dashboard pe hamesha "Chalu test" card dikhe, taaki student khud wapas aa sake.

**Bug 3: phone sleep hone pe timer galat**

- Timer seconds ginta nahi. Har tick pe `remaining = deadline_at - (Date.now() + serverOffset)` nikalta hai.
- `serverOffset` test start pe aur har save response pe server time se update hota hai.
- `visibilitychange`, `focus` aur `online` events pe turant `/attempt/{id}/time` call karke sync, aur agar deadline nikal chuki ho toh seedha result screen.

**Bug 4: network jaane pe answer gum**

- Har answer pehle IndexedDB queue mein jaata hai (attempt\_id, question\_id, response, client\_seq), phir server ko. Server se OK aane pe hi queue se hatta hai.
- Fail hone pe 2, 4, 8, 16 second ke gap pe dobara try, aur `online` event pe turant.
- Server pe upsert sirf tab jab naya `client_seq` purane se bada ho, toh purana answer naye ko overwrite nahi kar sakta.
- Screen pe sync status: "Sab saved" / "3 answers save nahi hue, net check karo". Palette mein un questions pe chhota cloud icon.
- Submit tab tak block jab tak queue khaali na ho, ya pending answers submit ke saath bhejo. Page reload pe bhi queue phone mein bachi rehti hai.

**Security ke saath:** test start pe browser ko sirf questions aur options milte hain, correct answer ya solution nahi. Score sirf server banata hai. Ek account ek hi device pe test de sakta hai (naye device se login pe purana session test se bahar).

## Missing features: kya jodna hai

Claude Code ki list sahi hai; neeche har point ka design hai, aur "Naya" wale features maine joda hai.

| Feature | Kaise banega | Source | Phase |
| --- | --- | --- | --- |
| Student login | Admin roll number + password banaye (bulk CSV import), ya mobile OTP; attempt limit account pe | Claude Code | 1 |
| Submit se pehle summary | Modal: answered, not answered, marked, answered + marked, not visited, section-wise | Claude Code | 1 |
| Section + chapter breakdown | `results.section_scores` aur `chapter_scores` se student result page pe table | Claude Code | 1 |
| Har question ka time | `attempt_answers.time_spent_sec`, question pe aate-jaate time jodna | Claude Code | 1 |
| Rank aur percentile | Test window band hone pe cron job, batch aur coaching dono level pe | Claude Code | 2 |
| Galat questions dobara practice | "Retry wrong" button: galat + skipped se naya practice attempt | Claude Code | 2 |
| Result download / print | Branded PDF (tenant ka logo, header, signature) | Claude Code | 1 |
| Practice mein count aur time chunna | Practice start screen: chapter, sub-topic, 10/20/30 questions, time ya untimed | Claude Code | 1 |
| Numerical answer check | Input sirf number, decimal, minus allow; galat format pe turant laal message, save nahi | Claude Code | 1 |
| Text size | A- / A / A+ button, setting phone mein yaad rahe | Claude Code | 1 |
| Hindi / English | `question_contents` mein dono language; toggle tabhi dikhe jab question ka Hindi version ho | Claude Code | 3 |
| Mock list category bug | `test_patterns.exam_id`, list exam se filter | Claude Code | 1 |
| NTA ke 5 palette states | Not visited, not answered, answered, marked, answered + marked | Naya | 1 |
| Question types | Single correct, multiple correct (partial marking), integer/numerical (range tolerance) | Naya | 1 |
| Batches + test assign | Test sirf assigned batch ko, start/end window ke saath | Naya | 1 |
| Answer key change + re-score | Teacher key badle, sab affected attempts ka score queue se dobara, students ko notification | Naya | 2 |
| Question/option shuffle | Har student ka alag order (mock mein optional) | Naya | 2 |
| Tab-switch log | Test ke dauran app chhodne ki ginti teacher ko dikhe (block nahi, sirf info) | Naya | 2 |
| Mistake notebook + confidence tag | Pichhli report ke USP features | Naya | 3 |
| Misconception + key-error detector | Teacher analytics mein option-wise data | Naya | 2 |
| Doubt box | Question + student ka answer auto-attach, teacher ka text/voice reply | Naya | 3 |
| Parent access | Parent login ya weekly WhatsApp summary | Naya | 3 |
| Data protection | Minor students ke liye parent consent, data export/delete, privacy policy per tenant | Naya | 1 |
| Backups + audit log | Daily DB backup, key changes aur deletes ka log | Naya | 1 |

Data protection wala point zaroori hai: zyadatar students 18 se kam hain, aur India ke DPDP Act 2023 mein bachchon ke data ke liye parent ki consent ka rule hai. Launch se pehle kisi lawyer se ek baar check karwa lena.

## Screens aur wireframe

16 screens ka wireframe [MCQ Platform Wireframes](https://claude.ai/artifact/XD7ZC5U2Pnm7xhCu7fmCkm) canvas pe hai, teen pages mein: Student, Admin / Teacher, Superadmin. Screens ek dusre se linked hain, Play dabake click karke dekh sakte ho.

| Role | Screen | Kya dikhata hai |
| --- | --- | --- |
| Student | Login | Coaching ka logo aur naam; roll number ya OTP |
| Student | Dashboard | "Chalu test" card (resume / chhodo), stats, upcoming tests |
| Student | Chalu test dialog | Bug 2 ka fix: resume ya chhod ke naya test |
| Student | Practice setup | Chapter, sub-topic, question count, time, difficulty |
| Student | Test screen | NTA palette, A−/A/A+, EN/हिं, confidence tag, offline banner (bug 4) |
| Student | Submit summary | 5 states ki ginti, section-wise, sync status |
| Student | Result | Score, rank, percentile, chapter-wise, marks kahan gaye, har Q ka time, retry wrong, PDF |
| Student | Mistake notebook | Aaj due, streak 2 tak, doubt reply |
| Admin | Dashboard | Plan usage, alerts (key error, misconception), live tests |
| Admin | Students & batches | Batch cards, CSV import, password reset, login slips |
| Admin | Question bank | Exam / chapter / sub-topic / type filters, accuracy, "Key check?" flag |
| Admin | Test builder | Auto rules (chapter × difficulty), schedule, batches, shuffle |
| Admin | Test analytics | Key fix + re-score, option-wise class galtiyan, rank, tab switch |
| Superadmin | Coachings | Sab tenants, plan usage, status, admin ki jagah login |
| Superadmin | Branding | Naam, logo, rang, font, domain, report card + live preview |
| Superadmin | Plan, features, status | Limits, exams, feature flags, suspend, export / delete |

## Build phases

1. **Phase 0: Neev.** Laravel project, `tenants` + `tenant_settings`, tenant resolver, roles, Superadmin panel ka tenant form aur branding. Physics Navigator ko pehla tenant banao aur purana data migrate karo.
2. **Phase 1: Naya test engine.** Login (roll no / OTP), batches, exams, question bank (3 question types, MathJax, bulk upload), test patterns, test assign, NTA-style test screen, offline answer queue, server timer, submit summary, result page + PDF. Chaaron bugs yahin khatam.
3. **Phase 2: Analytics.** Rank/percentile, retry wrong, answer key re-score, misconception aur key-error detector, shuffle, tab-switch log.
4. **Phase 3: USP aur extras.** Mistake notebook, confidence tagging, doubt box, parent access/WhatsApp, Hindi content.
5. **Phase 4: Business.** Plans aur billing (Razorpay), tenant onboarding self-service, custom domain SSL automation.

## Open questions

- Har coaching ko sirf subdomain milega ya custom domain bhi? Custom domain ke liye SSL setup chahiye (Cloudflare se aasaan).
- Kya ek global question bank hoga jo superadmin sab coachings ko de sake, ya har coaching ka apna?
- Mock test chhodne (abandon) pe attempt count hoga ya nahi: har coaching ki setting rakhein?
- Student signup khud karega ya sirf admin account banayega? (Recommended: admin banaye, taaki fees wale students hi login karein.)
