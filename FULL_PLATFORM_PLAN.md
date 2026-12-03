# Institute ERP + LMS + Student CRM + Exam platform — poori jaanch aur naya plan

Banaya: 22 Nov 2026 (version 1.37.0 par). Purana plan `TEACHER_ZOOM_PLAN.md`
ke Phase 0–9 bane hue hain; ye file aage ka kaam batati hai (Phase 10 se).

**Aakhri update: 3 Dec 2026 (version 1.66.0, migration 086).** Phase 10 se 17
tak sab ban gaye; jo owner ne chhoda wo "—" hai. Section 1–8 aaj ki haalat
batate hain; section 11 se aage har phase ka detail plan jaisa bana tha.

**Kaise jaancha:** ek poore institute platform me jo hona chahiye, uski list
banakar har cheez code aur database (110 tables) me dekhi.
✅ bana hai · 🟡 adhoora / alag roop me · ❌ nahi bana · ⛔ Hostinger par nahi ho sakta · — owner ne chhoda / hataya

**Is file se koi build shuru nahi hota.** Har phase se pehle detail plan,
owner ki haan, schema ki manzoori — jaise ab tak.

---

## 1. Ek nazar me

3 Dec 2026 (1.66.0) ki ginti:

| Hissa | ✅ | 🟡 | ❌ | ⛔ | — | Haalat |
|---|---|---|---|---|---|---|
| A. ERP (institute chalana) | 30 | 1 | 4 | – | – | poora; baaki: certificate, GST, accountant role, transport/hostel |
| B. LMS (padhai) | 15 | 1 | 1 | – | 3 | poora; course structure owner ne chhoda |
| C. Student CRM | 10 | – | 2 | – | 3 | poora; baaki: renewal, toppers page |
| D. Exam & Assessment | 23 | – | 1 | 2 | 1 | poora; baaki: admit card |
| E. Portals | 7 | 1 | – | – | – | parent ki taraf se bachche ki chhutti ki arzi baaki |
| F. Platform | 7 | – | 4 | – | 2 | **live deploy baaki**; native app, API, Brevo/SES nahi |

(Ginti cheezon ki hai, unke wazan ki nahi: exam ka ek ✅ — jaise test screen —
ERP ke ek ❌ — jaise ID card — se kai guna bada kaam hai.)

22 Nov 2026 (1.37.0) ko ginti thi: ERP 14/6/15, LMS 9/2/9, CRM 5/2/8, Exam
13/3/9 (⛔ 2), Portals 5/3/0, Platform 6/1/6 (✅/🟡/❌). Tab sabse badi kami
student ka record, paisa, baat-cheet aur admission me thi; Phase 10–17 ne
ye sab bhar diye. **Ab sabse bada baaki kaam live deploy hai.**

---

## 2. A — ERP (institute chalana)

| Cheez | Haalat | Kya hai / kya kam |
|---|---|---|
| Branches, location, radius | ✅ | 1.17.0 |
| Course, subject, chapter, batch | ✅ | batch me session, tareekh, band (archive) |
| Ek student kai batch me | ✅ | `student_batches` |
| Staff roles aur hak (Control access) | ✅ | super admin → admin → editor/teacher |
| Staff ka profile | ✅ | photo, qualification, staff code, joining |
| Staff ka punch (GPS) | ✅ | din ka punch, har class ka start/end punch, late/jaldi (1.38.0) |
| Leave aur substitute | ✅ | teacher maange, admin haan kare (1.23.0); class ke liye substitute request (1.38.0) |
| Timetable | ✅ | teacher, room, batch ka clash pakadta hai (1.38.0) |
| Chhutti / event calendar | ✅ | 1.46.0; chhutti ke din classes apne aap band |
| Students ki haazri | ✅ | absent alert parent ko |
| Student ka record (SIS) | ✅ | 1.41.0: janm tithi, ling, pata, school/class, photo, admission number/tareekh, emergency contact |
| Student ke documents | ✅ | 1.42.0; Aadhaar number kabhi nahi |
| ID card print | ✅ | 1.42.0 |
| Certificate (bonafide, character) | ❌ | F30 me abhi sirf ID card; course certificate owner ne chhoda |
| Saal badalna / promotion | ✅ | 1.43.0 |
| Fees structure, kishtein, chhoot | ✅ | 1.27.0 |
| Receipt, ulti entry, day book, baaki | ✅ | |
| Fees ki yaad (email) | ✅ | |
| Online fees (parent/student khud bhare) | ✅ | 1.47.0; switch band, gateway chahiye |
| Late fee | ✅ | 1.48.0 |
| GST invoice | ❌ | F15 — GST number chahiye |
| Kharcha / aamdani ka khata | ✅ | 1.49.0 |
| Staff salary (payroll) | ✅ | 1.50.0; PF, ESI, TDS nahi |
| Accountant / front desk role | ❌ | F18 — abhi admin ko sirf fees ka hak dekar chalta hai |
| Announcements | ✅ | batch-wise |
| Email | ✅ | queue, log, cron |
| SMS / WhatsApp | 🟡 | sirf absent alert, switch band, owner ka account chahiye |
| App ke andar message (inbox) | ✅ | 1.44.0, number dikhaye bina; student/parent inbox 1.45.0 |
| Bulk sandesh (batch/parents/leads ko ek saath) | ✅ | 1.45.0 |
| Owner ka ek dashboard (admission, paisa, baaki, haazri, result) | ✅ | 1.60.0: "Institute at a glance" |
| Har bade kaam ka audit | ✅ | `staff_audit` |
| Student ka data kisne dekha | ✅ | 1.41.0 |
| Har page branch ke hisaab se | ✅ | 1.59.0: Reports, notices, group test bhi; Users, Guests, Contact messages aur site ki settings `WHOLE_INSTITUTE` (poori institute wale admin ke) |
| Backup, installer, update | ✅ | |
| Transport / hostel / library ki kitaabein | ❌ | sirf school client ke liye — F36 |

## 3. B — LMS (padhai)

| Cheez | Haalat | Kya hai / kya kam |
|---|---|---|
| Notes, DPP, worksheet, syllabus, answer key | ✅ | approval ke saath, batch, release time |
| View-only PDF + naam ka watermark | ✅ | |
| Recorded lectures (YouTube/Bunny/VdoCipher) | ✅ | bana; switch band, account chahiye; teacher bhi jode, admin ki manzoori se (1.57.0) |
| Video kitna dekha (progress) | ✅ | 1.57.0; YouTube aur Bunny par; VdoCipher par sirf "khola" |
| Live class link, Zoom meeting | ✅ | Zoom account chahiye |
| Zoom se haazri apne aap | — | owner ne chhoda (24 Nov 2026) |
| Class ka reminder | ✅ | aaj ki classes ka email, class badalne ka email (1.38.0) |
| Homework, jama, check, late | ✅ | |
| Homework ek student ko | ✅ | 1.39.0, reminder ke saath |
| Syllabus progress (batch) | ✅ | |
| Student ki apni progress (kitna content poora) | 🟡 | lecture kitna dekha (1.57.0); course structure ke bina "poora %" nahi |
| Course structure: module → lesson → quiz, ek ke baad ek khule | — | owner ne chhoda (24 Nov 2026) |
| Course poora hone ka certificate | — | owner ne chhoda (24 Nov 2026) |
| Doubts | ✅ | photo/PDF, aam doubt, teacher ka file/video jawab, "clear ho gaya" (1.39.0) |
| AI teacher (explain, practice, plan) | ✅ | |
| Notebook (galtiyan, bookmark), daily set | ✅ | |
| Streak, daily goal | ✅ | |
| Badge / inaam | ✅ | 1.58.0; sirf badge (F78) |
| Discussion / class Q&A | ❌ | (zaroori nahi — sujhaav: baad me) |
| Report card, progress map | ✅ | |

## 4. C — Student CRM

| Cheez | Haalat | Kya hai / kya kam |
|---|---|---|
| Enquiry, source, follow-up, demo, lost | ✅ | 1.28.0 |
| Counsellor ko enquiry dena (`assigned_to`) | ✅ | |
| Funnel report (mahine ka) | ✅ | |
| Contact message → enquiry | ✅ | |
| Admission → student + parent account | ✅ | |
| Website par enquiry form (homepage, course page) | — | owner ne hataya (1 Dec 2026); sirf Contact page |
| Admission desk + public admission form | ✅ | 1.64.0, migration 085 (section 17.2) |
| Leads ka CSV import (Facebook/Google ads se) | — | owner ne hataya (1 Dec 2026) |
| Campaign / bulk sandesh leads ko | ✅ | 1.45.0 (enquiries ko bulk sandesh) |
| Referral (dost laao) | — | owner ne hataya (1 Dec 2026) |
| "Khatre me student" — haazri + marks + baaki fees milaakar | ✅ | 1.65.0 (section 17.3) |
| Feedback / survey (teacher rating, NPS) | ✅ | 1.66.0, gumnaam (section 17.4) |
| Shikayat / ticket | ✅ | 1.66.0 (section 17.4) |
| Agle saal dobara admission (renewal) | ❌ | |
| Toppers / results ka showcase | ❌ | (public page par sach wale numbers hi) |

## 5. D — Exam & Assessment

| Cheez | Haalat | Kya hai / kya kam |
|---|---|---|
| Question bank: single, multiple, numerical, passage, subjective | ✅ | |
| Matrix-match (JEE Advanced) | — | F54: naya type nahi; List match ka template (single), 1.55.0 |
| Topic, level, verification, history, recycle bin | ✅ | |
| AI generator, AI checker | ✅ | |
| Word import (DPP table bhi) | ✅ | exact duplicate pakadta hai; ek .docx me sawaal + key wala import owner ke sample ka intezaar |
| Excel / CSV import | ✅ | 1.51.0, CSV 1.52.0 |
| PDF import (AI se draft, insaan jaanche) | ✅ | 1.56.0 |
| Milte-julte (near) duplicate — import aur haath wale | ✅ | 1.52.0, har jagah |
| Sawaal ke aankde (kitne sahi, kitna samay, achha/bura sawaal) | ✅ | 1.53.0 |
| Pattern, section, marking, JEE Adv ladder | ✅ | |
| Section-wise samay | ✅ | |
| Do test screen (Modern, Exam Center), resume, offline queue | ✅ | |
| Tab switch ginti | ✅ | |
| Full screen zabardasti (strict mode) | ✅ | 1.55.0; ginti aur chetavni, submit nahi (F60) |
| Webcam proctoring | ⛔ | |
| Schedule, batch, attempt limit | ✅ | |
| Group tests (student aur staff) | ✅ | |
| Class tests (teacher), written answer, publish | ✅ | |
| Class test ek student ko / topic-wise | ✅ | 1.39.0 |
| Class test me galat key theek karke dobara marking | ✅ | 1.54.0 (mock paper bhi) |
| Result, rank, topic-wise analysis | ✅ | |
| Answer key par aapatti (challenge window) | ✅ | 1.54.0; scheduled mock aur class test |
| Offline test marks | ✅ | |
| OMR scan | ⛔ | |
| Report card | ✅ | grade niyam 1.55.0 |
| Paper print, Set A/B, key | ✅ | passage 1.55.0 |
| Admit card / hall ticket | ❌ | (bade exam ke liye, optional) |

## 6. E — Portals

| Portal | Haalat | Kya kam |
|---|---|---|
| Student | ✅ | inbox 1.45.0, surveys aur tickets 1.66.0 |
| Parent | 🟡 | online fees, teacher se baat, PTM, inbox, ticket bane; **bachche ki chhutti ki arzi nahi** |
| Institute teacher | ✅ | Phase 10 (1.38.0–1.40.0) ke baad `institute_teacher_role.md` ke hisse bane |
| Teacher user (bahar ka) | ✅ | 1.61.0: offer code, product me notes, Google sign-in |
| Staff (admin, editor) | ✅ | |
| Super admin | ✅ | |
| Public site, blog, course pages | ✅ | |
| Bell (staff) | ✅ | |

## 7. F — Platform

| Cheez | Haalat | Kya kam |
|---|---|---|
| Phone par chalna (responsive) | ✅ | |
| Install hone wala app (PWA) + push notification | — | owner ne chhoda (24 Nov 2026, F34) |
| Native Android app | ❌ | abhi nahi ("Jo nahi banana") |
| Hindi / doosri bhasha ka UI | — | owner ne chhoda (24 Nov 2026, F35) |
| Mobile app ke liye API | ❌ | |
| Suraksha (CSRF, headers, 2-step, lock) | ✅ | |
| DPDP (consent, data download, mitana, retention) | ✅ | |
| Control Panel (feature on/off) | ✅ | |
| Client ke hisaab se module preset | ✅ | 1.59.0: Coaching, School, Govt exam |
| Bade email ke liye service (Brevo/SES) | ❌ | Hostinger SMTP ki din ki seema (F33) |
| Live par deploy | ❌ | **aakhri jaankari me live 1.11.0 par; 1.12.0 – 1.66.0 aur migration 040 – 086 baaki** |
| Release zip, installer, migrator | ✅ | |
| Test suite | ✅ | 156 files |

---

## 8. Naye phase (sujhaya kram)

Har phase alag version, alag release, alag upload. Number purane plan ke aage.

### Phase 10 — Teacher ke adhoore hisse (`institute_teacher_role.md`) — bana (1.38.0–1.40.0), 22 Nov 2026; detail section 11
- [x] 10.1: har class ka punch (din ke punch ke saath — F38), late aana / jaldi jaana timetable se; teacher ki reschedule aur substitute request (admin haan kare); class, test, homework ke reminder — 1.38.0, 1.39.0
- [x] 10.2: test aur homework ek student ko; topic-wise class test; doubts me photo/PDF, aam doubt, teacher ka photo wala jawab; teacher ki activity report; export ka alag hak; teacher ke upload/edit/delete/marks ka audit — 1.39.0, 1.40.0
- [x] Timetable me clash pakadna (teacher, room, batch) — 1.38.0

### Phase 11 — Student ka poora record (SIS) — bana (1.41.0–1.43.0), 22 Nov 2026; detail section 12
- [x] Student ke naye khaane: janm tithi, ling, pata, school/class, admission number aur tareekh, emergency contact, photo (F29) — 1.41.0
- [x] Documents (deny-all folder, Notes jaisa), Aadhaar number kabhi nahi — 1.42.0
- [x] ID card print (A4 par kai card) — 1.42.0. Certificate (bonafide, character) nahi bana (F30: abhi sirf ID card) — **baaki, owner maange tab**
- [x] Saal badalna: batch ke students ko agle batch me le jaana, purana band, itihaas bana rahe — 1.43.0
- [x] "Student ka data kisne dekha" ka record — 1.41.0
- [x] Privacy Policy update (`Privacy::VERSION`)

### Phase 12 — Baat-cheet (Communication hub) — bana (1.44.0–1.46.0), 22 Nov 2026; detail section 13
- [x] App ke andar message: teacher ↔ student, teacher ↔ parent, admin ↔ koi bhi; number/email kabhi nahi dikhe; sab record (F32) — 1.44.0
- [x] Student aur parent ka inbox / notification page (bell jaisa) — 1.45.0
- [x] Bulk sandesh: batch, parents, leads — email, din ki seema, opt-out — 1.45.0
- [x] Chhutti / event / exam calendar (students, parents, teachers ko) — 1.46.0
- [x] PTM booking (teacher ke slot, parent chune) — 1.46.0
- [ ] Transactional email service ka vikalp (Brevo/SES) — F33, **baaki**

### Phase 13 — Paisa poora — bana (1.47.0–1.50.0), 22 Nov 2026; detail section 14
- [x] Online fees: student/parent Razorpay/PayU se kisht bhare (plans wala signature-check rasta), receipt wahi number series — 1.47.0
- [x] Late fee (niyam admin set kare) — 1.48.0
- [ ] GST invoice (F15 — GST number mile tab) — **baaki**
- [x] Kharcha / aamdani khata, mahine ka hisaab, CSV — 1.49.0
- [x] Staff salary: fixed ya ghante ke hisaab se, slip print (F31) — 1.50.0

### Phase 14 — Exam badhao (2) — bana (1.51.0–1.56.0), 23–24 Nov 2026; detail section 15, 16
- [x] Excel/CSV se sawaal import (.xlsx bina library — zip ke andar XML, docx jaisa) — 1.51.0, 1.52.0
- [x] PDF → AI draft → insaan jaanche → bank (AI generator ki tarah, kabhi seedha bank nahi) — 1.56.0
- [x] Near-duplicate har import aur haath wale sawaal par (`QuestionMatch`) — 1.52.0
- [x] Sawaal ke aankde (item analysis): kitno ne sahi kiya, samay, kaun sa option zyada chuna — 1.53.0
- ~~Matrix-match type~~ — F54: naya type nahi, List match ka template — 1.55.0
- [x] Answer key par aapatti ka window (result final hone se pehle) — 1.54.0
- [x] Class test: galat key theek karke dobara marking; naya test aane par email — 1.39.0, 1.54.0
- [x] Strict mode: full screen se bahar jaane par ginti/chetavni — 1.55.0
- [x] Report card me grade niyam; print paper me passage — 1.55.0
- [ ] Ek .docx me sawaal aur key saath wala import — **owner ke sample ka intezaar**

### Phase 15 — CRM (2) — bana (1.64.0–1.66.0), 3 Dec 2026; detail section 17
- ~~Website par enquiry form, leads CSV, referral~~ — owner ne hataya (1 Dec 2026)
- [x] Admission: admin ka admission desk, aur public form jo admin Control access se khole (section 17.2) — 1.64.0, 3 Dec 2026
- [x] "Khatre me student": haazri + marks + baaki fees ek list me, admin aur teacher ko — 1.65.0, 3 Dec 2026
- [x] Feedback survey (class/teacher rating, NPS) — gumnaam (F71) — 1.66.0, 3 Dec 2026
- [x] Shikayat / ticket (student, parent) — kisne hal kiya, kitni der me — 1.66.0, 3 Dec 2026

### Baaki (3 Dec 2026) — kisi phase me nahi, owner ke faisle ya bahar ke account par
- [ ] **Live deploy** — sabse pehle (section 10)
- [ ] GST invoice (F15), accountant / front desk role (F18), Brevo/SES (F33)
- [ ] Asli Zoom, video host, SMS/WhatsApp account se dobara test (F2, F3, F16); Bunny par "kitna dekha" sirf documentation se jaancha
- [ ] Ek .docx me sawaal + key ka import (owner ka sample)
- [ ] Certificate (bonafide, character), parent se bachche ki chhutti ki arzi, agle saal ka admission (renewal), toppers ka public page, admit card — owner ne na maange na mana kiye
- [ ] Import preview ka "Cancel Import" button phone par 13px zyada chauda (report kiya, theek nahi)

### Phase 16 — LMS (2) — detail plan section 18 me — bana (1.57.0, 1.58.0), 24 Nov 2026
- [x] Teacher lecture upload kare (approval ke saath, materials jaisa) — 1.57.0
- [x] Video kitna dekha — student aur teacher ko dikhe — 1.57.0
- ~~Course structure: module → lesson → quiz, progress %~~ — chhoda (owner, 24 Nov 2026: zaroorat nahi)
- ~~Course poora hone ka certificate~~ — chhoda (owner, 24 Nov 2026)
- ~~Zoom ki participant list se haazri~~ — chhoda (owner, 24 Nov 2026)
- [x] Badge / inaam (streak, 100 sawaal, pehla rank) — 1.58.0

### Phase 17 — Platform — detail plan section 18 me — bana (1.59.0–1.61.0), 24 Nov 2026
- ~~PWA: install, offline shell, web push (F34)~~ — chhoda (owner, 24 Nov 2026: zaroorat nahi)
- ~~Hindi UI (F35)~~ — chhoda (owner, 24 Nov 2026)
- [x] Module preset (School / Coaching / Govt exam) — Control Panel ke features ko group karke — 1.59.0
- [x] Baaki pages branch-aware (`BRANCH_BLIND` khaali ho) — 1.59.0, ab `WHOLE_INSTITUTE`
- [x] Owner ka ek dashboard: admission, paisa, baaki, haazri, result — 1.60.0
- [x] Teacher user ke baaki: offer code, product me notes, Google sign-in — 1.61.0

### Jo nahi banana (abhi)
- ⛔ OMR scan, webcam proctoring — Hostinger par image/video processing nahi
- Native app — PWA pehle; API baad me
- Biometric haazri — machine aur uska software chahiye
- Har teacher ka apna institute (multi-tenant) — alag product (F13)
- Transport, hostel, library kitaabein — sirf school client maange tab (F36)

---

## 9. Owner ke naye faisle (har phase se pehle)

| Faisla | Sawaal | Mera sujhaav |
|---|---|---|
| F29 (Phase 11) | Student ke kaun se khaane chahiye? | janm tithi, ling, pata, school/class, admission no./tareekh, emergency contact, photo. Aadhaar nahi |
| F30 (Phase 11) | ID card aur certificate chahiye? | haan, A4 par print (PDF library nahi) |
| F31 (Phase 13) | Salary/payroll chahiye ya sirf kharcha khata? | pehle kharcha khata; salary baad me |
| F32 (Phase 12) | Teacher seedha parent ko message kare? | haan, app ke andar, number dikhe bina, admin sab padh sake |
| F33 (Phase 12) | Email service (Brevo/SES) lenge? | bulk sandesh se pehle haan |
| F34 (Phase 17) | PWA + push? | haan, native app se pehle |
| F35 (Phase 17) | Hindi UI? | student pages pehle, staff baad me |
| F36 | Transport/hostel/library? | sirf school client ke liye, abhi nahi |
| F37 (Phase 15) | Online admission me pehli fees online? | owner (1 Dec 2026): abhi nahi, admin desk par le (F67) |
| F38 (Phase 10) | Har class ka punch din ke punch ki jagah ya saath me? | saath me: din ka punch rahe, class ka punch hours ke liye |
| F15, F18 | GST number; accountant role | purane, abhi bhi baaki |
| F2, F3 | Video host aur Zoom account | purane, abhi bhi baaki |

(3 Dec 2026: F29–F32, F37, F38 maane ja chuke, phase bane. F34, F35 owner ne
chhode. F33, F15, F18, F2, F3, F36 abhi bhi baaki.)

## 10. Mera sujhaya kram

Phase 10 se 17 is kram se (aur beech me 16, 17 pehle) ban chuke. **3 Dec 2026
ko:**

| # | Kya | Kyun |
|---|---|---|
| 0 | **Live deploy (1.66.0 tak, migration 040–086)** | 55 release bina live gaye — jitna der, utna khatra |
| 1 | Asli Zoom / video host / SMS account se test | code bana hai, asli account se nahi jaancha |
| 2 | Section 8 ki "Baaki" list | owner jo maange, pehle detail plan |

(Purana kram, 22 Nov 2026: 0 live deploy 1.37.0 tak · 1 Phase 10 · 2 Phase 14 ka
CSV + near-duplicate · 3 Phase 11 · 4 Phase 12 · 5 Phase 13 · 6 Phase 15 · 7
Phase 16, 14 ka baaki, 17.)

---

## 11. Phase 10 — detail plan (22 Nov 2026) — BANA (1.38.0–1.40.0)

Aadhaar: `institute_teacher_role.md` ke adhoore hisse (3, 4, 5, 6, 8, 9, 10, 11,
12, 17). Teen release, do migration. Har release apne aap me poora, alag upload.

### 11.1 Release 1.38.0 — Class ka punch, late/jaldi, reschedule/substitute request, clash, class ke email (migration 066) — bana, 22 Nov 2026

**Class ka punch (Sec 5)** — din ka punch waisa hi rahega (F38 sujhaav: saath me)
- [x] `teacher/classes.php` par har class ke saath "Class shuru" / "Class khatam" — phone ki location sirf us pal (punch jaisa, `Attendance::place()`), bina location bhi darj, flag ke saath
- [x] Wahi daba sake jo class chalata hai (`Timetable::mayRun()`, substitute bhi); sirf class ke din, shuru se 30 min pehle se khatam ke 2 ghante baad tak
- [x] Galat kram mana: ek class do baar shuru nahi, bina shuru khatam nahi, ek saath do class shuru nahi (pehli khatam karo)
- [x] Data: `staff_punches.session_id` (naya khaana) — class ka punch usi table me, isliye retention (location 12 mahine), admin ki list aur sudhaar request (`attendance_requests` me session pehle se hai) wahi rahenge
- [x] **Late / jaldi:** shuru ka punch class ke samay se `class_late_minutes` (setting, default 5) baad = Late; khatam `class_early_minutes` (default 5) pehle = Jaldi. Admin ki punch list aur teacher ke hours me dikhe
- [x] **Teaching hours:** class ke punch ho to asli minute, warna timetable ki lambai (pehle jaisa) aur "punch nahi" ka nishaan — kabhi roka nahi jaayega (class "padhaya" mark karna punch ke bina bhi chalega)
- [x] Timestamp kabhi nahi badlega; bhoola hua class punch sudhaar request se (admin haan kare, `correction` place), audit me

**Reschedule aur substitute request (Sec 4, 11)**
- [x] Naya table `class_requests`: kind `reschedule` (nayi tareekh, samay, kamra) ya `substitute` (sujhaya teacher, khaali bhi chalega), wajah, status, kisne/kab decide kiya
- [x] Teacher apni hi aane wali class ke liye maange (`teacher/classes.php`); ek class par ek hi request khuli; waapas le sake jab tak decide na ho
- [x] Admin `admin/timetable.php` par haan/na (na ke saath wajah; branches tak seemit):
  - reschedule haan = purani class cancel (wajah "Moved to …"), nayi extra class usi teacher ke naam (`Timetable` hi likhega), clash check ke saath
  - substitute haan = `Timetable::setCover()` (admin teacher badal bhi sake)
- [x] Har faisla `staff_audit` me; teacher ki bell me jawab, admin ki bell me khuli requests

**Timetable me clash (Sec 4)**
- [x] Slot save, extra class, reschedule aur substitute par mana: ek teacher, ek batch, ya ek kamra (usi branch me) ek samay par do jagah
- [x] Pehle se bane clash `admin/timetable.php` par chetavni ki list me (mitaye nahi jaayenge)

**Class ke email (Sec 4, 10)**
- [x] `class_today` (optional, Profile switch): subah 7:00 par student ko aaj ki classes ek email me — har class ke liye alag nahi (Hostinger ki email seema)
- [x] `class_changed` (optional): class cancel ya reschedule hote hi batch ke students ko (ref me class aur nayi tareekh, ek baar)
- [x] Parent ko nahi (F16 ke baad; parent dashboard par class pehle se dikhti hai)

- [x] Test: `tools/test_class_punch.php`, `tools/test_class_requests.php`; Help, AGENTS, CHANGELOG

### 11.2 Release 1.39.0 — Ek student ko test/homework, topic-wise test, reminders, doubts me photo (migration 067) — bana, 22 Nov 2026

**Ek student ko (Sec 6, 9)**
- [x] Naye table `homework_students` aur `teacher_test_students`: koi row nahi = poora batch (pehle jaisa); row ho = sirf wahi students (batch ke andar hi)
- [x] Teacher form me "Poora batch / Chune hue students" (sirf naam aur roll — F8)
- [x] Kaun dekh/sit/jama kar sakta hai: `Homework::canSubmit()` / `forStudent()` aur `TeacherTest::startBlock()` / student ki list — sirf yahin, nayi jagah nahi
- [x] Roster, report card aur result ki rank sirf un students par jinhe diya gaya

**Topic-wise class test (Sec 6)**
- [x] `TeacherTest::addBank()` me topic chunna (1.33.0 ka `questions.topic_id`); schema nahi

**Test aur homework ke reminder (Sec 10)**
- [x] `class_test_new` jab test bheja jaaye; `class_test_due` band hone se ek din pehle, jinhone shuru nahi kiya
- [x] `homework_new` jab diya jaaye; `homework_due` due se ek din pehle, jinhone jama nahi kiya
- [x] Sab optional, Profile switch; cron se; chune hue students ho to sirf unko

**Doubts (Sec 8)**
- [x] Student 3 tak photo/PDF lagaye (`uploads/doubts/` deny-all, type content se, apna naam, phone me hi chhoti photo — homework jaisa)
- [x] **Aam doubt** (kisi test ke sawaal ke bina): subject (aur chapter) chunkar — `doubts.question_id` NULL ho sakega, naye `subject_id`, `chapter_id`. Sirf batch wale institute student (sujhaav)
- [x] Teacher ke daayre ka niyam: sawaal wala doubt — sawaal ka subject (pehle jaisa); aam doubt — `doubts.subject_id`
- [x] Teacher ka jawab photo/PDF ke saath aur ek video link (YouTube unlisted / http(s)) — video file server par nahi
- [x] Student "hal ho gaya" kar sake (`closed`); teacher apna khula/hal/jawab ka samay dekhe
- [x] File sirf `student/`, `teacher/`, `admin/doubt_file.php` se, apne check ke baad; account mitane par photo mitein; data download me
- [x] Privacy Policy me doubt ki photo (`Privacy::VERSION` badhega)

- [x] Test: `tools/test_assign_students.php`, `tools/test_doubt_files.php`, reminders `test_notify` me

### 11.3 Release 1.40.0 — Teacher ki report, export ka hak, poora audit (migration nahi) — bana, 22 Nov 2026

**Teacher ki apni report (Sec 12)**
- [x] `teacher/my_report.php` (apna data, isliye har teacher ke liye khula): mahine ki classes (tay / padhayi / cancel / chhooti hui), late aur jaldi, asli ghante, leave, notes upload, homework diya aur check kiya, doubts hal aur ausat samay, feedback, tests bheje
- [x] Admin wahi report har teacher ki (`admin/attendance.php` me ek tab, branches ke hisaab se)

**Export ka alag hak (Sec 12, 15B)**
- [x] Naya part `teach.export` (default chalu, taaki aaj jaisa rahe; admin band kar sake): teacher ke saare CSV (batch report, offline marks, hours) isi se

**Poora audit (Sec 17)**
- [x] `staff_audit` me naye kaam: material upload/hatana, homework banana/badalna/hatana, homework ke marks badalna, class padhaya/cancel/extra, student ki haazri badalna, feedback likhna/hatana, class test bhejna/cancel, likhit jawab ke marks badalna
- [x] Super admin ke Staff activity aur Control access ki list me dikhe

- [x] Test: `tools/test_teacher_report.php`, `test_staff_access` (naya part), audit checks

### 11.4 Is phase ke faisle (build se pehle)

| Faisla | Sawaal | Sujhaav |
|---|---|---|
| F38 | Class ka punch din ke punch ke saath ya uski jagah? | saath |
| F39 | Late / jaldi kitne minute baad? | 5 / 5, admin setting se badle |
| F40 | Class ka punch zaroori ho (bina punch "padhaya" mana)? | nahi — sirf nishaan, admin dekhe |
| F41 | Reschedule: hamesha admin ki haan, ya bina clash ke teacher khud? | hamesha admin |
| F42 | Class ka reminder: subah ek email ya har class se pehle? | subah ek email |
| F43 | Aam doubt kaun pooch sake? | sirf batch wale institute student |
| F44 | Teacher ka video jawab: sirf link? | haan, sirf link |
| F45 | Export ka hak default? | chalu (aaj jaisa) |

**Schema (manzoori chahiye):**
- 066: `staff_punches.session_id`; naya `class_requests`
- 067: naye `homework_students`, `teacher_test_students`; `doubts`: `question_id` NULL, naye `subject_id`, `chapter_id`, `files`, `reply_files`, `reply_link`

---

## 12. Phase 11 — detail plan (22 Nov 2026, owner ne maana)

Faisle: **F29** saare khaane; **F30** sirf ID card (certificate abhi nahi);
teacher ko sirf photo; documents sirf staff upload kare. Admission prefix admin
setting me; "data kisne dekha" sirf super admin, 24 mahine; promotion par fees
apne aap nahi.

### 12.1 Release 1.41.0 — Student ki details, photo, "data kisne dekha" (migration 068) — bana, 22 Nov 2026
- [x] Naye khaane: janm tithi, ling ("nahi batana" bhi), pata, school, class, admission number (unique) aur tareekh, emergency contact, photo — `lib/StudentRecord.php`
- [x] Admission number: prefix (Settings) + saal + kram, lock ke saath; enquiry se admission par apne aap
- [x] Photo: content se type, apna naam, 2 MB, `uploads/students/` deny-all; admin, us batch ka teacher aur student hi dekhe
- [x] Student Profile par details; pata, school, class khud sudhaare
- [x] CSV import me details (galat detail wali line poori chhoot jaaye)
- [x] "Data kisne dekha": admin ka student page/window, paper, teacher ka student page; super admin ka page; 24 mahine baad mite
- [x] Data download, account mitana, Privacy Policy (`Privacy::VERSION` 2026-11-22.2)
- [x] Test: `tools/test_student_record.php`

### 12.2 Release 1.42.0 — Documents aur ID card (migration 069) — bana, 22 Nov 2026
- [x] `student_documents`: prakaar (photo ID, marksheet, birth certificate, TC, anya), file deny-all, staff upload, "verified"; student aur parent apne dekhen; Aadhaar number kabhi nahi
- [x] ID card: batch ke students, A4 par 8 card, photo, naam, roll, batch, course, valid tak, logo, emergency number; browser se print/PDF

### 12.3 Release 1.43.0 — Naya saal / promotion (migration 070) — bana, 22 Nov 2026
- [x] Batch se naye batch me students le jaana (sab ya chune hue), purane se `left_at`, purana batch band karne ka vikalp; itihaas waisa hi
- [x] `batch_promotions` record aur staff activity; fees apne aap nahi
---

## 13. Phase 12 — detail plan (22 Nov 2026, owner ne maana)

Faisle: **F32** teacher ↔ student aur teacher ↔ parent app ke andar, admin har thread padh sake (Privacy me likha); student/parent teacher aur office se baat shuru kar sakein (din ki seema); chhutti ke din classes apne aap band; message me 3 tak photo/PDF; bulk = app notice + email (SMS/WhatsApp nahi, DLT template chahiye); PTM aamne-saamne ya online link; **F33** code nahi — Brevo/SES ka SMTP "Sign-in & email" me.

### 13.1 Release 1.44.0 — App ke andar message (migration 071) — bana, 22 Nov 2026
- [x] `chat_threads`, `chat_members`, `chat_messages` — `lib/Chat.php` hi akela likhe/padhe
- [x] Kaun kisse: teacher ↔ apne batch ke student aur unke parent; student/parent ↔ apne teacher aur office; admin ↔ koi bhi (branch ke andar); number/email kabhi nahi
- [x] 3 tak photo/PDF (deny-all), admin thread band kare (log), admin har thread padhe (data-view log)
- [x] Ghanti/menu me ginti, har 30 second dekhna; na padhe message par ghante me ek email (optional)
- [x] Hak `teach.messages`, `people.chat`; feature `chat`; data download, mitana, Privacy

### 13.2 Release 1.45.0 — Inbox aur bulk sandesh (migration 072) — bana, 22 Nov 2026
- [x] Student/parent ka Inbox (ghanti): homework, class badli, result, doubt ka jawab, fees, notice, message — tables se padha
- [x] Bulk (admin): batch ke students/parents, saare students, leads; app notice + email; ginti dikhe, pakka karo; din ki seema; band karne ka link; record

### 13.3 Release 1.46.0 — Calendar aur PTM (migration 073) — bana, 22 Nov 2026
- [x] Calendar: chhutti, exam, event — sab/branch/course/batch; mahina aur list; chhutti ke din classes band (timetable, email, report)
- [x] PTM: admin din aur teachers ka samay, slot apne aap; parent har teacher ke liye ek slot, cancel tay samay tak; reminder; teacher ki list (number nahi); online link vikalp

---

## 14. Phase 13 — detail plan (22 Nov 2026, owner ne maana) — bana, 22 Nov 2026 (GST invoice F15 ka intezaar)

Faisle (22 Nov 2026): **F46** teen vikalp (agli kisht / sab baaki / poora); **F47** gateway ka charge institute uthaye; **F48** X din baad ek baar fixed late fee, account par max, admin wajah ke saath maaf kare; **F31** salary isi phase me, khate ke baad (1.50.0); F49, F15, F18 sujhaav ke hisaab se.

Aadhaar: section 8 ka "Phase 13 — Paisa poora". Aaj fees office me cash/UPI
likh kar darj hoti hai (1.27.0), aur Razorpay/PayU sirf users ke plans ke liye
laga hai (`lib/Payments.php`). Is phase me: parent/student khud online fees
bhare, late fee, institute ka kharcha/aamdani khata, aur (F31 haan ho to)
staff salary. Chaar release, chaar migration; GST invoice F15 ka intezaar.
Har release apne aap me poora, alag upload.

### 14.1 Release 1.47.0 — Online fees (migration 074) — bana, 22 Nov 2026

**Bharna**
- [x] Student (`student/fees.php`) aur parent (dashboard ke fee card se) "Online bharein": agli kisht / sab baaki (overdue) / poora baaki (F46). Rakam shuru me hi tay, baaki se zyada kabhi nahi
- [x] `Payments::startFee()`: plans wala hi rasta (`openGateway()`, `OR…` order number, Razorpay Payment Link / PayU hosted form); hamare page par gateway ki script nahi, card ka koi detail yahan nahi
- [x] Parent sirf apne bachche ki fees (`Guardian::child()`); band (closed) account par nahi

**Paisa milna — sirf ek jagah**
- [x] `Payments::markPaid()` ki nayi shaakh: gateway ka signature aur rakam jaanch ke baad hi `Fees::payOnline()` — `fee_payments` me wahi receipt number series (`fee_counters`), method `online`, reference gateway payment id, `recorded_by` khaali ("online")
- [x] Ek hi baar: return aur webhook dono aayein to bhi ek receipt (row ka status ek UPDATE se claim, jaise plans)
- [x] Beech me office ne cash le liya aur online rakam baaki se zyada ho gayi: paisa phir bhi darj, account par "zyada mila — lautana hai", admin ki ghanti me
- [x] Receipt: wahi `includes/fee_receipt.php` (print/PDF), aur bharne wale ko aur student ko essential `receipt` email

**Office ke liye**
- [x] `admin/fees.php` me tab "Online": intezaar, mila, fail; day book me online wali entry gateway ke reference ke saath
- [x] Plans ka Payments page aur Revenue fee wali rows nahi ginenge (jaise teacher users ki)
- [x] Refund: gateway ke dashboard se haath se, phir `Fees::reverse()` wajah ke saath (pehle se hai); payment row `refunded`
- [x] Control Panel `fees_online` (apni setting, band jab tak chalu na karein); payment settings poori hon tabhi button dikhe
- [x] Privacy Policy: fees bhi gateway se (`Privacy::VERSION`)
- [x] Test: `tools/test_fees_online.php` (`tools/pay_mock.php` se): galat signature, rakam mismatch, do baar webhook = ek receipt, doosre bachche ki fees mana, band account mana, zyada rakam ka flag

### 14.2 Release 1.48.0 — Late fee (migration 075) — bana, 22 Nov 2026
- [x] Niyam fee structure par (F48): kisht ki tareekh ke X din baad ek baar fixed rakam, poore account par adhik se adhik Y; apply karte waqt account me copy (structure badalne se purane account nahi badlte — aaj ka niyam)
- [x] Naya `fee_charges`: account, kisht, rakam, kind `late` / `waiver`, wajah; har kisht par late fee ek hi baar (unique)
- [x] `Fees::applyLateFees()` roz `cron/mail.php` se; koi row kabhi mitegi nahi — admin maaf kare to ulti (minus) row, wajah ke saath, `staff_audit` me
- [x] Account ka hisaab (`Fees::work()`) charges ke saath: kisht, phir uski late fee, tareekh ke kram me; online "poora baaki" isme apne aap aa jaata hai
- [x] Student/parent ko dikhe, receipt par line, reminder email me "is tareekh ke baad ₹X late fee"
- [x] Test: `tools/test_late_fee.php`

### 14.3 Release 1.49.0 — Kharcha / aamdani khata (migration 076) — bana, 22 Nov 2026
- [x] `ledger_categories` (aamdani/kharcha; shuru me kiraya, bijli, salary, stationery, marketing, internet, marammat, anya) — admin badle
- [x] `ledger_entries`: tareekh, kharcha/aamdani, category, rakam (paise), tareeka (cash/UPI/bank/cheque/card), kisko diya / kisse mila, reference, note, branch, bill ki photo/PDF (`uploads/ledger/` deny-all, content se type)
- [x] Entry kabhi badlegi nahi (F49): galat ho to wajah ke saath cancel, nayi entry; dono `staff_audit` me
- [x] Mahine ka hisaab: aamdani = fees mili (`fee_payments`, ulti entry ghata kar) + plans/products (`Revenue`) + anya aamdani; kharcha category-wise; bachat; branch-wise; pichhle mahine se tulna; CSV. Fees aur plans ki rakam padhi jaayegi, copy nahi
- [x] Hak `money.ledger` (admin), branch wala admin apni branch; teacher kabhi nahi
- [x] Test: `tools/test_ledger.php`

### 14.4 Release 1.50.0 — Staff salary (migration 077) — bana, 22 Nov 2026
- [x] `salary_profiles`: staff, prakaar (mahina fixed / ghante ke hisaab / har class), rakam, bhatte aur katauti; kab se — itihaas bana rahe
- [x] Mahine ka run: draft slip apne aap — ghante `Attendance::hours()` se, class "padhaya" wali, bina vetan chhutti `Leave` se; admin bonus/advance/anya note ke saath jode → final (lock) → "diya" (tareekh, tareeka, reference) → khate me Salary kharcha apne aap
- [x] Slip A4 print (report card jaisa); staff apni slip apne profile par dekhe
- [x] Salary staff ka niji data: hak `money.payroll` (super admin de), har kaam `staff_audit` me, doosre staff ko kabhi nahi
- [x] Nahi banega: PF/ESI/TDS/professional tax, bank transfer file — CA karega
- [x] Test: `tools/test_payroll.php`

### 14.5 GST invoice — F15 ka intezaar
- Sirf tab jab institute ke paas GSTIN ho: GSTIN, naam, state, SAC 999293, 18%, rakam GST ke saath ya alag; har payment (fees aur plans) par tax invoice, financial year ki apni series; state ke hisaab se CGST+SGST ya IGST (student ke pate me state chahiye)
- CA se pakka karke hi banega; is phase ki ginti me nahi

### 14.6 Is phase ke faisle (build se pehle)

| Faisla | Sawaal | Sujhaav |
|---|---|---|
| F46 | Online fees me kitna bhar sakein? | agli kisht / sab baaki / poora — apni marzi ki rakam nahi |
| F47 | Gateway ka charge (~2%) kaun de? | institute khud uthaye (convenience fee nahi) |
| F48 | Late fee ka niyam? | X din baad ek baar fixed rakam, account par max Y; roz cron; admin wajah ke saath maaf kare |
| F49 | Khate ki entry badal sakein? | nahi — cancel (wajah) + nayi entry |
| F31 | Salary isi phase me? | haan, khate ke baad (1.50.0); warna baad me |
| F15 | GST number hai? | nahi hai to GST invoice chhod do; receipt hi chalegi |
| F18 | Accountant ka alag role? | nahi — admin account, Control access me sirf paise wale hak |

**Pehle se chahiye:** Razorpay ya PayU ka live account aur keys (admin ki Payment settings). Test mock se honge; live par pehle ₹1 ka asli test.

**Schema (manzoori chahiye):**
- 074: `payments` me `student_fee_id`, `payer_kind`, `payer_id`; `fee_payments` me `payment_id`
- 075: `fee_structures` aur `student_fees` me `late_grace_days`, `late_fee_paise`, `late_cap_paise`; naya `fee_charges`
- 076: naye `ledger_categories`, `ledger_entries`
- 077 (F31 haan ho to): naye `salary_profiles`, `salary_runs`, `salary_slips`

---

## 15. Single-file import (Excel) — owner ne maana, 23 Nov 2026 — bana, 1.51.0

Phase 14 ka "Excel/CSV se sawaal import" (sirf .xlsx hissa).

| Faisla | Sawaal | Owner ne maana |
|---|---|---|
| F50 | AI label? | haan, tick pehle se laga |
| F51 | Commit ke baad turant dikhein? | nahi, hidden; jaanch ke baad ek saath show |
| F52 | Kaun se format? | abhi sirf .xlsx; single .docx sample milne par |
| F53 | Duplicate me +/−/decimal ka bug | preview me theek; fingerprint wahi |

- [x] Excel reader, upload ka doosra vikalp, AI ke liye format
- [x] Hidden import ko ek saath show
- [x] Preview ki duplicate jaanch
- [ ] Single .docx (sample ka intezaar)
- [x] CSV (1.52.0)
- [x] Duplicates page, editor ki chetavni aur "Has problem" me wahi duplicate fix (1.52.0)

---

## 16. Phase 14 — detail plan (24 Nov 2026, owner ne maana)

Faisle: F54–F63 sab sujhaav ke hisaab se (neeche). Paanch release, teen
migration. Har release apne aap me poora, alag upload.

Pehle se bana: Excel import (1.51.0, section 15), naya class test aane par
email (1.39.0, `class_test_new`).

**Mili kami (1.54.0 me theek):** result page key aaj ki dikhata hai
(`questions` se), marks submit ke waqt ki key se jude hain. Staff baad me key
badle to purana result galat key dikhata hai.

### 16.1 Release 1.52.0 — Duplicate har jagah, milte-julte, CSV (migration nahi) — bana, 24 Nov 2026
- [x] Duplicates page, editor, "Has problem": fingerprint + `QuestionMatch::signature()`; sirf bank (`Question::bankSql()`)
- [x] Milte-julte: wahi shabd aur doosre number (`skeleton_fingerprint`), ya shabd zyada tar wahi (`similarity()`, generator ki chetavni wali seema). Editor me save ke baad note, import preview me note (file ke andar wale ek line me — owner ki 500 me se 430 pattern wale the), Duplicates page par "Alike" tab. Kabhi rokna ya apne aap mitana nahi
- [x] CSV: Excel wale columns, UTF-8 (BOM theek), comma/semicolon/tab; usi `SheetImport` raste se
- [ ] Single .docx: sample ka intezaar

### 16.2 Release 1.53.0 — Sawaal ke aankde (migration 078) — bana, 24 Nov 2026
- [x] `question_stats`: kitno ne kiya, sahi/aadha/galat/chhoda, ausat samay, har option ki ginti, discrimination; raat ko cron se
- [x] Questions list me column/filter, sawaal ke preview me option-wise bar, mock paper ki report aur class test me us paper ke aankde
- [x] "Key par shak" (20+ students, upar wale doosra option) → "Has problem" aur AI checker; level ka sujhaav; kuch apne aap nahi badle
- [x] Editor ko ginti hi, naam kabhi nahi (student ki pehli baithak hi ginti me: retry, notebook, daily ki purani galti nahi)

### 16.3 Release 1.54.0 — Key theek, dobara marking, aapatti window (migration 079) — bana, 24 Nov 2026
- [x] `attempt_answers.marked_key`: paper kis key se jancha; result wahi dikhaye
- [x] Key badli: kin band papers me, test-wise; staff tick kare → `Scorer` se dobara, `recount()`; purane marks `attempt_rescores` me; `staff_audit`; result aur inbox me note
- [x] Nayi key / "dono option sahi" (single me bhi) / bonus (sabko poore marks)
- [x] Class test: copy ki key theek → us test ke papers dobara (publish ke baad bhi, log ke saath)
- [x] Aapatti window (`challenge_hours`, 0 = band): scheduled mock aur class test; "Provisional" → "Final"; paper par 10 aapatti, sirf likh kar; staff ko naam nahi

### 16.4 Release 1.55.0 — Strict mode, grade, print me passage, list-match (migration 080) — bana, 24 Nov 2026
- [x] Strict mode: full screen, bahar jaane par chetavni aur `fullscreen_exits`, right-click/copy band; marking kabhi nahi padhe; apne aap submit nahi
- [x] Report card grade: ek site scale (CBSE 9-point / A–F / apna), default band, padhte waqt nikle
- [x] Print paper me passage: ek block, text ek baar, Set B me saath ghoome
- [x] List match template (single type), matrix-match ka naya type nahi

### 16.5 Release 1.56.0 — PDF → AI → preview (migration nahi) — bana, 24 Nov 2026
- [x] Bulk upload ka teesra tab; PDF browser me PDF.js se, server PDF na rakhe na khole
- [x] Har page ek request, ek model call; figure browser kaate, upload niyam se
- [x] Usi import preview me (AI label + hidden), page ki photo saath; commit insaan kare
- [x] Key sirf PDF me chhapi; doosra model sirf milaan (preview ka "AI check this batch"); pehle kharche ka andaaza; din me 100 page

### 16.6 Faisle (owner ne maana, 24 Nov 2026)

| Faisla | Sawaal | Maana |
|---|---|---|
| F54 | Matrix-match ka naya type? | Nahi — List match template (single) |
| F55 | Aankde kin papers se? | Sab band papers; retry aur notebook practice nahi; 20 se kam par shak/level nahi |
| F56 | Key badli to purane papers? | Sab tick hokar aayein, staff hata sake; purane marks hamesha record |
| F57 | Bonus kisko? | Sabko, chhoda ho tab bhi |
| F58 | Aapatti window kahan? | Scheduled mock aur class test; practice par nahi |
| F59 | Aapatti me photo? | Abhi nahi |
| F60 | Full screen se baar-baar bahar = submit? | Nahi; sirf ginti aur chetavni |
| F61 | Grade scale? | Ek site ka, CBSE 9-point preset, default band |
| F62 | PDF me key na ho? | Khaali + flag; AI ki key kabhi nahi |
| F63 | PDF kaun chalaye? | Bulk upload ka hak; din me 100 page |

**Schema (manzoor):** 078 `question_stats`; 079 `attempt_answers.marked_key`,
`attempt_rescores`, `key_challenges`, `exam_patterns.challenge_hours`,
`teacher_tests.challenge_hours`; 080 `exam_patterns.strict_mode`,
`quiz_attempts.fullscreen_exits`.

---

## 17. Phase 15 — detail plan (24 Nov 2026) — BANA (1.64.0–1.66.0, 3 Dec 2026)

Owner ne 24 Nov 2026 ko ise roka tha; 1 Dec ko list chhoti ki, aur 3 Dec ko
"shuru kro" / "dono shuru kar do" kehkar banwaya. Faisle neeche (17.5) jaise
liye gaye. Lead/enquiry ko bulk sandesh pehle se bana hai
(1.45.0), isliye is phase me nahi.

### 17.1 Website enquiry form, leads CSV, referral — HATAYA (owner, 1 Dec 2026)
Owner ne list se hata diya. Faisle F64–F66 ab nahi poochhne.

### 17.2 Release 1.64.0 — Admission: admin ka admission desk, aur public form jo admin khole (migration 085) — BANA (3 Dec 2026)
Owner (1 Dec 2026): abhi admission admin khud karega; saath me admin
apne Control access page se form ko public ke liye khol sake.
- [x] **Admission desk** (`admin/admission.php`, naya part `people.admission`, branch-aware): ek form me student ki details (naam, mobile, email, janm tithi, ling, pata, school, class), photo, documents, batch, parent (naam, email, mobile, rishta), batch ka fee structure aur pehli fees (cash/UPI/cheque, reference; chhod bhi sakein). Ek dabane par: student account, admission number, parent ka account, fee account, receipt; password ek baar dikhe. Sab purane rasto se (`Student::save()`, `StudentRecord`, `StudentDocs`, `Guardian::link()`, `Fees`), ek `admission.make` line Staff activity me
- [x] **Public form ka switch** admin ke Control access page par ("Admission form public ke liye khula"), aur kaunse batch dikhein (sirf admin ki apni branch ke). Upar super admin ke Control Panel me feature `admission`, chalu hone tak band
- [x] **Public form** (`admission`, public page, sirf khula ho tab; menu/sitemap me bhi tabhi): student + parent details, khule batch me se ek, photo zaroori, marksheet vikalp, email code se pakka (F68), sahmati (18 se kam par parent ka email), CAPTCHA, honeypot, seema. Application intezaar me; staff ko email + bell
- [x] Admin application kholkar desk ka hi form bhari hui details ke saath paaye → Admit (upar wala hi rasta), ya Mana (wajah zaroori, applicant ko email)
- [x] Fees form me online nahi (F67 badla): pehli fees admin desk par le. Admission ke baad student/parent online fees pehle jaise bhar sakte hain (agar chalu ho)
- [x] Files `uploads/applications/` (deny-all); mana/purani applications F86 ke mahine baad `Retention` mitaye; Privacy Policy naya version
- Bante waqt mila: Control access poore institute ka page hai (`admin.control`), branch wala admin use khol nahi sakta. Isliye form ki settings Control access ke saath Admission ke "Forms from the website" tab par bhi hain (`includes/admission_public.php`); switch sirf sab branches wale admin ka.

### 17.3 Release 1.65.0 — "Khatre me student" (migration nahi) — BANA (3 Dec 2026)
- [x] Haazri <75% (30 din), marks girna/ausat <40%, 14 din test nahi, homework baaki, kisht 7+ din overdue — kaaranon ke saath
- [x] Admin apni branch; teacher apne students, fees ka kaaran kabhi nahi (F8); seemayein setting; hafte ka optional email
- Bante waqt: fees ka kaaran admin ko bhi tabhi jab uske paas Institute fees ka hak ho; email me sirf ginti, naam kabhi nahi; naya student apne batch me 14 din se pehle "test nahi" me nahi aata; teacher ki "Needs a look" ab isi list se

### 17.4 Release 1.66.0 — Feedback survey, ticket (migration 086) — BANA (3 Dec 2026)
- [x] Survey: teacher rating 1–5, NPS 0–10, raay; batch ke students/parents; teacher ko apni rating 5+ jawab par hi
- [x] Ticket: category, likh kar + photo/PDF; assign, jawab, status; pehle jawab aur hal ka samay
- Bante waqt: gumnaami ke liye ek aur table `survey_takers` (kisne jawab diya, bina samay ke), jawab `survey_responses` me bina naam aur samay ke; koi bhi nateeja 5 jawab se pehle nahi; likhe jawab bina kram ke. Ticket par office ka jawab "The office" naam se; parent ka ticket bachche ko nahi dikhta; hal hua ticket 12 mahine baad `Retention` mitaye

### 17.5 Faisle (jaise liye gaye, 1–3 Dec 2026)

| # | Sawaal | Sujhaav |
|---|---|---|
| F64–F66 | (enquiry form, referral) | hataya, 1 Dec 2026 |
| F67 | Pehli fees kab? | Owner: admin desk par leta hai (online pehli fees abhi nahi) |
| F68 | Applicant email code se verify? | Haan |
| F69 | Application me documents? | Photo zaroori, marksheet vikalp |
| F85 | Public form ka switch kahan? | Owner: admin ka Control access page; super admin ke Control Panel me feature `admission` upar |
| F86 | Mana/purani application kab mitein? | 6 mahine baad |
| F70 | Khatre ki seemayein | 75% / 40% ya 10 point / 14 din / 7 din overdue, admin badle |
| F71 | Survey gumnaam? | Haan; naam staff ko kabhi nahi |
| F72 | Ticket alag ya office chat? | Alag |

**Schema (jaisa bana):** 085 `admission_applications`,
`application_files` (khule batch aur switch settings me: `admission_public`,
`admission_batches`; `batches` me koi column nahi); 086 `surveys`,
`survey_questions`, `survey_responses`, `survey_takers`, `tickets`, `ticket_messages`.

**Sujhaya kram:** 1.64 admission → 1.65 khatre me student → 1.66 survey/ticket
(admission me ab online paisa nahi, isliye pehle).

**Number:** Phase 16 aur 17 pehle bane (section 18), isliye 1.57–1.61 aur
migration 081–083 unke hue, aur 1.62 / 084 student ke diye parent ke account
(30 Nov 2026) ka hua, aur 1.63 ek sign-in page ka (bina migration). Phase 15 shuru hone par apne naye number lega
(release 1.64 se, migration 085 se).

---

## 18. Phase 16 + 17 — detail plan (24 Nov 2026, owner ne maana)

Owner ne chhoda: course structure, certificate, Zoom se haazri, PWA, Hindi UI.
Baaki ke paanch release, teen migration. Har release apne aap me poora, alag
upload.

### 18.1 Release 1.57.0 — Teacher ke lecture, review, kitna dekha (migration 081) — bana, 24 Nov 2026
- [x] Teacher apne batch ke liye lecture jode (`teacher/lectures.php`, part `teach.lectures`): YouTube unlisted link ya host ka video id, admin jaisa; video kabhi is server se nahi guzre
- [x] `pending` me rahe jab tak admin (part `academic.lectures`) manzoor na kare; wapas bhejne par wajah zaroori; part `teach.lectures_publish` (default band) ho to seedha; `staff_audit`; bell dono taraf
- [x] Kitna dekha: player se 10-10 second ke tukde (`lecture_views`); aage koodna gina nahi; 90% = "dekha"; "Continue from 12:30"; ek request me utne hi tukde jitna samay beeta
- [x] YouTube aur Bunny player ke postMessage se (koi bahar ki script nahi); VdoCipher par sirf "khola" (asli account ke saath dobara jaanchna)
- [x] Student: list me bar; teacher: apne batch ke har student ka %; admin: har lecture ka; download me, account mitne par mite; Privacy version

### 18.2 Release 1.58.0 — Badge (migration 082) — bana, 24 Nov 2026
- [x] `student_badges` (ek badge ek baar): pehla test; 7 aur 30 din lagaataar; 100 / 500 / 1000 sawaal; poore marks (10+ sawaal); pehla rank (5+ baithe, result dikhne ke baad); 10 lecture dekhe
- [x] Paper band hone par jaanch (`Attempt::submit()` ke baad, kabhi paper band hona na roke); rank wale raat ko cron se
- [x] Student: dashboard par patti, `student/badges.php` (mile + "64 / 100"); inbox me "Naya badge"; teacher aur parent ko bachche ke badge; mehmaan ko nahi
- [x] Control Panel feature `badges`; marking kabhi na padhe

### 18.3 Release 1.59.0 — Module preset, branch wale baaki page (migration nahi) — bana, 24 Nov 2026
- [x] Control Panel par preset: Coaching (sab), School (institute ke hisse; plan, code, pricing, rank, group test, Exam Center band), Govt exam test series (test, notes, plan; ERP ke hisse band). Pehle "kya badlega" dikhe, phir lagu; bahar ki sevayein (video, Zoom, SMS, teacher user, online fees, branches) kabhi apne aap chalu nahi; `staff_audit`
- [x] Branch-aware: Reports (overview, batch sheet, AI summary), staff group test (sirf apni branch ke students), notices (apne batch)
- [x] Users, guests, contact messages (inki branch nahi) aur poori site ki settings: "poori institute" wale hisse — branch wale admin ko band, super admin chahe to khole. `BRANCH_BLIND` khatam, naam `WHOLE_INSTITUTE`

### 18.4 Release 1.60.0 — Owner ka dashboard (migration nahi) — bana, 24 Nov 2026
- [x] `admin/institute.php` "Institute at a glance": admission (naye student, enquiry, admission %), paisa (fees aayi, baaki, overdue, plans, kharcha, bacha), haazri (students 30 din, aaj teacher punch, aaj ki class), result (is mahine ke test, ausat, batch-wise, 6 mahine)
- [x] Super admin aur admin (part `admin.overview`); branch wala admin apni branch; paisa sirf `money.*` hak ke saath; har aankda apne page se link; kuch nahi likhe

### 18.5 Release 1.61.0 — Teacher user: offer code, notes, Google (migration 083) — bana, 24 Nov 2026
- [x] Product ke offer code: super admin products page par; wahi `coupons` (plan ya product); checkout par, gateway ke baad hi ginti; muft ho jaye to seedha `TutorShop::grant()`
- [x] Product me notes: product notes ke section chune (koi nahi = sab); `tutor/notes.php` reader, teacher ka naam aur email page par; download sirf jahan note allow kare; sirf khule, kisi batch ke nahi
- [x] Google se sign-in: wahi Google app aur callback; `tutors.google_sub`; student account kabhi nahi (F7); naya ho to signup (consent)
- [x] Privacy version

### 18.6 Faisle (owner ne maana, 24 Nov 2026)

| # | Sawaal | Sujhaav |
|---|---|---|
| F73 | Teacher ka lecture | Review ke baad; "bina review" ka alag hak, default band |
| F74 | Teacher video kaise de | Admin jaisa: YouTube link / host id; file upload nahi |
| F75 | "Dekha" kab | 90% tukde; koodna nahi gina |
| F76 | Kitna dekha kisko dikhe | Student, uske teacher, admin; parent ko nahi |
| F77 | Badge list | Upar wali 9; aage admin ki list nahi |
| F78 | Inaam | Sirf badge; points, paisa, plan ke din nahi |
| F79 | Preset | 3 (Coaching / School / Govt exam); review ke baad; bahar ki seva kabhi chalu nahi |
| F80 | Users, guests, contact messages | Sirf poori-institute wala admin |
| F81 | Owner dashboard kisko | Super admin + admin (branch ke hisaab se, paisa hak se) |
| F82 | Product offer code kaun banaye | Super admin (products uske) |
| F83 | Product me notes | Section chune; sirf padhna, naam ke saath |
| F84 | Teacher user ka Google | Wahi app; student account se alag |

**Schema (manzoor):** 081 `lectures.status` me `pending`/`rejected`,
`review_note`, `reviewed_by`, `reviewed_at`, `duration_sec`; `lecture_views`
(student, lecture, tukde, %, jagah, kab). 082 `student_badges`. 083
`coupons.for_kind`, `coupons.product_ids`, `coupon_uses.tutor_id` (aur
`student_id` NULL), `tutor_purchases.source` me `coupon`, `tutor_products.notes`,
`tutor_product_note_sections`, `tutors.google_sub`.
