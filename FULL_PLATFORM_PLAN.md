# Institute ERP + LMS + Student CRM + Exam platform — poori jaanch aur naya plan

Banaya: 22 Nov 2026 (version 1.37.0 par). Purana plan `TEACHER_ZOOM_PLAN.md`
ke Phase 0–9 bane hue hain; ye file aage ka kaam batati hai (Phase 10 se).

**Kaise jaancha:** ek poore institute platform me jo hona chahiye, uski list
banakar har cheez code aur database (110 tables) me dekhi.
✅ bana hai · 🟡 adhoora / alag roop me · ❌ nahi bana · ⛔ Hostinger par nahi ho sakta

**Is file se koi build shuru nahi hota.** Har phase se pehle detail plan,
owner ki haan, schema ki manzoori — jaise ab tak.

---

## 1. Ek nazar me

| Hissa | ✅ | 🟡 | ❌ | ⛔ | Haalat |
|---|---|---|---|---|---|
| A. ERP (institute chalana) | 14 | 6 | 15 | – | neenv mazboot, record aur paisa adhoora |
| B. LMS (padhai) | 9 | 2 | 9 | – | content aur homework mazboot, course structure aur progress nahi |
| C. Student CRM | 5 | 2 | 8 | – | enquiry → admission bana, uske aage kuch nahi |
| D. Exam & Assessment | 13 | 3 | 9 | 2 | sabse mazboot; jo kam hai wo chhota-chhota hai |
| E. Portals | 5 | 3 | 0 | – | parent aur teacher me kami |
| F. Platform | 6 | 1 | 6 | – | PWA, Hindi, live deploy baaki |

(Ginti cheezon ki hai, unke wazan ki nahi: exam ka ek ✅ — jaise test screen —
ERP ke ek ❌ — jaise ID card — se kai guna bada kaam hai.)

Exam sabse mazboot hai (app wahi se shuru hua). ERP aur CRM me sabse zyada kami
hai: **student ka poora record, paise ka hisaab (kharcha, salary, online fees),
baat-cheet (message, broadcast), aur online admission.**

---

## 2. A — ERP (institute chalana)

| Cheez | Haalat | Kya hai / kya kam |
|---|---|---|
| Branches, location, radius | ✅ | 1.17.0 |
| Course, subject, chapter, batch | ✅ | batch me session, tareekh, band (archive) |
| Ek student kai batch me | ✅ | `student_batches` |
| Staff roles aur hak (Control access) | ✅ | super admin → admin → editor/teacher |
| Staff ka profile | ✅ | photo, qualification, staff code, joining |
| Staff ka punch (GPS) | 🟡 | din ka punch hai; **har class ka punch, late aana / jaldi jaana nahi** |
| Leave aur substitute | ✅ | admin lagata hai; teacher ki taraf se request nahi |
| Timetable | 🟡 | bana hai; **ek teacher/room ka ek samay par do class (clash) nahi pakadta** |
| Chhutti / event calendar | ❌ | holiday list, exam calendar, institute events |
| Students ki haazri | ✅ | absent alert parent ko |
| Student ka record (SIS) | 🟡 | sirf naam, mobile, email, roll, batch. **Janm tithi, ling, pata, school/class, photo, admission number/tareekh, emergency contact nahi** |
| Student ke documents | ❌ | photo, marksheet, ID (Aadhaar number nahi rakhna — DPDP) |
| ID card print | ❌ | |
| Certificate (bonafide, course poora, character) | ❌ | |
| Saal badalna / promotion | ❌ | saal ke ant me students ko agle batch/class me le jaana, purana batch band |
| Fees structure, kishtein, chhoot | ✅ | 1.27.0 |
| Receipt, ulti entry, day book, baaki | ✅ | |
| Fees ki yaad (email) | ✅ | |
| Online fees (parent/student khud bhare) | ❌ | Razorpay/PayU pehle se laga hai, sirf plans ke liye |
| Late fee | ❌ | |
| GST invoice | ❌ | F15 — GST number chahiye |
| Kharcha / aamdani ka khata | ❌ | kiraya, bijli, kharcha; fees ke alawa paisa |
| Staff salary (payroll) | ❌ | teaching hours pehle se ginte hain — salary ka aadhaar ban sakta hai |
| Accountant / front desk role | ❌ | F18 — abhi admin ko sirf fees ka hak dekar chalta hai |
| Announcements | ✅ | batch-wise |
| Email | ✅ | queue, log, cron |
| SMS / WhatsApp | 🟡 | sirf absent alert, switch band, owner ka account chahiye |
| App ke andar message (inbox) | ❌ | teacher ↔ student, teacher ↔ parent (number dikhaye bina) |
| Bulk sandesh (batch/parents/leads ko ek saath) | ❌ | |
| Owner ka ek dashboard (admission, paisa, baaki, haazri, result) | 🟡 | sab alag pages par hai, ek jagah nahi |
| Har bade kaam ka audit | ✅ | `staff_audit` |
| Student ka data kisne dekha | ❌ | DPDP ke liye achha |
| Har page branch ke hisaab se | 🟡 | Reports, Users, Guests, Plans `BRANCH_BLIND` |
| Backup, installer, update | ✅ | |
| Transport / hostel / library ki kitaabein | ❌ | sirf school client ke liye — F36 |

## 3. B — LMS (padhai)

| Cheez | Haalat | Kya hai / kya kam |
|---|---|---|
| Notes, DPP, worksheet, syllabus, answer key | ✅ | approval ke saath, batch, release time |
| View-only PDF + naam ka watermark | ✅ | |
| Recorded lectures (YouTube/Bunny/VdoCipher) | 🟡 | bana; switch band, account chahiye; **teacher upload nahi kar sakta** |
| Video kitna dekha (progress) | ❌ | |
| Live class link, Zoom meeting | ✅ | Zoom account chahiye |
| Zoom se haazri apne aap | ❌ | |
| Class ka reminder | ❌ | |
| Homework, jama, check, late | ✅ | |
| Homework ek student ko | ❌ | sirf poore batch ko |
| Syllabus progress (batch) | ✅ | |
| Student ki apni progress (kitna content poora) | ❌ | |
| Course structure: module → lesson → quiz, ek ke baad ek khule | ❌ | |
| Course poora hone ka certificate | ❌ | |
| Doubts | 🟡 | sirf test ke sawaal par, sirf likh kar; **photo/PDF nahi, aam doubt nahi, teacher photo se jawab nahi** |
| AI teacher (explain, practice, plan) | ✅ | |
| Notebook (galtiyan, bookmark), daily set | ✅ | |
| Streak, daily goal | ✅ | |
| Badge / inaam | ❌ | |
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
| Website par enquiry form (homepage, course page) | 🟡 | sirf Contact page |
| Online admission form (documents + pehli fees) | ❌ | |
| Leads ka CSV import (Facebook/Google ads se) | ❌ | |
| Campaign / bulk sandesh leads ko | ❌ | |
| Referral (dost laao) | ❌ | |
| "Khatre me student" — haazri + marks + baaki fees milaakar | 🟡 | teacher ki "dhyan dena hai" sirf marks par |
| Feedback / survey (teacher rating, NPS) | ❌ | |
| Shikayat / ticket | ❌ | sirf Contact message |
| Agle saal dobara admission (renewal) | ❌ | |
| Toppers / results ka showcase | ❌ | (public page par sach wale numbers hi) |

## 5. D — Exam & Assessment

| Cheez | Haalat | Kya hai / kya kam |
|---|---|---|
| Question bank: single, multiple, numerical, passage, subjective | ✅ | |
| Matrix-match (JEE Advanced) | ❌ | |
| Topic, level, verification, history, recycle bin | ✅ | |
| AI generator, AI checker | ✅ | |
| Word import (DPP table bhi) | ✅ | exact duplicate pakadta hai |
| Excel / CSV import | ❌ | |
| PDF import (AI se draft, insaan jaanche) | ❌ | |
| Milte-julte (near) duplicate — import aur haath wale | 🟡 | sirf AI sawaalon par |
| Sawaal ke aankde (kitne sahi, kitna samay, achha/bura sawaal) | ❌ | item analysis |
| Pattern, section, marking, JEE Adv ladder | ✅ | |
| Section-wise samay | ✅ | |
| Do test screen (Modern, Exam Center), resume, offline queue | ✅ | |
| Tab switch ginti | ✅ | |
| Full screen zabardasti (strict mode) | ❌ | |
| Webcam proctoring | ⛔ | |
| Schedule, batch, attempt limit | ✅ | |
| Group tests (student aur staff) | ✅ | |
| Class tests (teacher), written answer, publish | ✅ | |
| Class test ek student ko / topic-wise | ❌ | |
| Class test me galat key theek karke dobara marking | ❌ | |
| Result, rank, topic-wise analysis | ✅ | |
| Answer key par aapatti (challenge window) | ❌ | "report question" hai, par result se pehle ka window nahi |
| Offline test marks | ✅ | |
| OMR scan | ⛔ | |
| Report card | 🟡 | grade (A/B/C) ke niyam nahi |
| Paper print, Set A/B, key | 🟡 | passage wale sawaal nahi |
| Admit card / hall ticket | ❌ | (bade exam ke liye, optional) |

## 6. E — Portals

| Portal | Haalat | Kya kam |
|---|---|---|
| Student | ✅ | inbox / notification page nahi (sirf email aur dashboard) |
| Parent | 🟡 | online fees, teacher se baat, PTM booking, bachche ki chhutti ki arzi nahi |
| Institute teacher | 🟡 | `institute_teacher_role.md` ke 9 adhoore hisse (Sec 7, Phase 10) |
| Teacher user (bahar ka) | 🟡 | offer code, product me notes, Google sign-in nahi |
| Staff (admin, editor) | ✅ | |
| Super admin | ✅ | |
| Public site, blog, course pages | ✅ | |
| Bell (staff) | ✅ | |

## 7. F — Platform

| Cheez | Haalat | Kya kam |
|---|---|---|
| Phone par chalna (responsive) | ✅ | |
| Install hone wala app (PWA) + push notification | ❌ | manifest, service worker nahi |
| Native Android app | ❌ | baad me; PWA pehle |
| Hindi / doosri bhasha ka UI | ❌ | sirf Exam Center ke shabd ek file me |
| Mobile app ke liye API | ❌ | |
| Suraksha (CSRF, headers, 2-step, lock) | ✅ | |
| DPDP (consent, data download, mitana, retention) | ✅ | |
| Control Panel (feature on/off) | ✅ | |
| Client ke hisaab se module preset | 🟡 | features alag-alag band hote hain, "School / Coaching" preset me module nahi |
| Bade email ke liye service (Brevo/SES) | ❌ | Hostinger SMTP ki din ki seema |
| Live par deploy | ❌ | **live 1.11.0 par; 1.12.0 – 1.37.0 aur migration 040 – 065 baaki** |
| Release zip, installer, migrator | ✅ | |
| Test suite | ✅ | 122 files, ~3470 checks |

---

## 8. Naye phase (sujhaya kram)

Har phase alag version, alag release, alag upload. Number purane plan ke aage.

### Phase 10 — Teacher ke adhoore hisse (`institute_teacher_role.md`)
- [ ] 10.1: har class ka punch (din ke punch ke saath ya uski jagah — F38), late aana / jaldi jaana timetable se; teacher ki reschedule aur substitute request (admin haan kare); class, test, homework ke reminder
- [ ] 10.2: test aur homework ek student ko; topic-wise class test; doubts me photo/PDF, aam doubt, teacher ka photo wala jawab; teacher ki activity report (notes, homework, doubts, feedback, ghante); export ka alag hak; teacher ke upload/edit/delete/marks ka audit
- [ ] Timetable me clash pakadna (teacher, room, batch)

### Phase 11 — Student ka poora record (SIS)
- [ ] Student ke naye khaane: janm tithi, ling, pata, school/class, admission number aur tareekh, emergency contact, photo (F29 — kaun se)
- [ ] Documents (deny-all folder, Notes jaisa), Aadhaar number kabhi nahi
- [ ] ID card print (A4 par kai card), certificate (bonafide, course poora) — F30
- [ ] Saal badalna: batch ke students ko agle batch me le jaana, purana band, itihaas bana rahe
- [ ] "Student ka data kisne dekha" ka record
- [ ] Privacy Policy update (`Privacy::VERSION`)

### Phase 12 — Baat-cheet (Communication hub)
- [ ] App ke andar message: teacher ↔ student, teacher ↔ parent, admin ↔ koi bhi; number/email kabhi nahi dikhe; sab record (F32)
- [ ] Student aur parent ka inbox / notification page (bell jaisa)
- [ ] Bulk sandesh: batch, parents, leads — email (aur SMS/WhatsApp switch ke saath), din ki seema, opt-out
- [ ] Chhutti / event / exam calendar (students, parents, teachers ko)
- [ ] PTM booking (teacher ke slot, parent chune)
- [ ] Transactional email service ka vikalp (Brevo/SES) — F33

### Phase 13 — Paisa poora
- [ ] Online fees: student/parent Razorpay/PayU se kisht bhare (plans wala signature-check rasta), receipt wahi number series
- [ ] Late fee (niyam admin set kare)
- [ ] GST invoice (F15 — GST number mile tab)
- [ ] Kharcha / aamdani khata, mahine ka hisaab, CSV
- [ ] Staff salary: fixed ya ghante ke hisaab se, slip print (F31 — chahiye ya nahi)

### Phase 14 — Exam badhao (2)
- [ ] Excel/CSV se sawaal import (.xlsx bina library — zip ke andar XML, docx jaisa)
- [ ] PDF → AI draft → insaan jaanche → bank (AI generator ki tarah, kabhi seedha bank nahi)
- [ ] Near-duplicate har import aur haath wale sawaal par (`QuestionMatch`)
- [ ] Sawaal ke aankde (item analysis): kitno ne sahi kiya, samay, kaun sa option zyada chuna
- [ ] Matrix-match type
- [ ] Answer key par aapatti ka window (result final hone se pehle)
- [ ] Class test: galat key theek karke dobara marking; naya test aane par email
- [ ] Strict mode: full screen se bahar jaane par ginti/chetavni
- [ ] Report card me grade niyam; print paper me passage

### Phase 15 — CRM (2)
- [ ] Website par enquiry form (homepage, course page) → seedha enquiry
- [ ] Online admission form: details, documents, pehli fees online (F37)
- [ ] Leads ka CSV import; campaign (bulk sandesh leads ko)
- [ ] Referral (kisne bheja, inaam admin tay kare)
- [ ] "Khatre me student": haazri + marks + baaki fees ek list me, admin aur teacher ko
- [ ] Feedback survey (class/teacher rating, NPS) — gumnaam ya naam ke saath (faisla)
- [ ] Shikayat / ticket (student, parent) — kisne hal kiya, kitni der me

### Phase 16 — LMS (2)
- [ ] Teacher lecture upload kare (approval ke saath, materials jaisa)
- [ ] Video kitna dekha — student aur teacher ko dikhe
- [ ] Course structure: module → lesson (video/notes) → quiz, poora hone par agla; student ki progress %
- [ ] Course poora hone ka certificate
- [ ] Zoom ki participant list se haazri (teacher sirf theek kare) — Zoom account ke baad
- [ ] Badge / inaam (streak, 100 sawaal, pehla rank)

### Phase 17 — Platform
- [ ] PWA: phone par install, offline shell, web push notification (F34)
- [ ] Hindi UI (shabd ek file me, jaise `ExamCenterText`) — F35
- [ ] Module preset (School / Coaching / Govt exam) — Control Panel ke features ko group karke
- [ ] Baaki pages branch-aware (`BRANCH_BLIND` khaali ho)
- [ ] Owner ka ek dashboard: admission, paisa, baaki, haazri, result
- [ ] Teacher user ke baaki: offer code, product me notes, Google sign-in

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
| F37 (Phase 15) | Online admission me pehli fees online? | haan, Phase 13 ke baad |
| F38 (Phase 10) | Har class ka punch din ke punch ki jagah ya saath me? | saath me: din ka punch rahe, class ka punch hours ke liye |
| F15, F18 | GST number; accountant role | purane, abhi bhi baaki |
| F2, F3 | Video host aur Zoom account | purane, abhi bhi baaki |

## 10. Mera sujhaya kram

| # | Kya | Kyun |
|---|---|---|
| 0 | **Live deploy (1.37.0 tak)** | 26 release bina live gaye — jitna der, utna khatra |
| 1 | Phase 10 | owner ka maanga hua, teacher roz istemal karega |
| 2 | Phase 14 ka CSV import + near-duplicate | editor ka roz ka kaam, bank tez bharega |
| 3 | Phase 11 | ERP ki neenv — ID card, certificate, documents, saal badalna isi par |
| 4 | Phase 12 | parent/teacher ki baat, calendar |
| 5 | Phase 13 | online fees — sabse savdhani, alag release |
| 6 | Phase 15 | online admission (13 ke baad) |
| 7 | Phase 16, 14 ka baaki, 17 | |
