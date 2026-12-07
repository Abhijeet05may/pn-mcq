# LMS features: app mein kya hai, kya missing hai

`LMS_Features_List.md` ke har point ko app (version 1.93.0, 8 December 2026) se milaya gaya hai.
Jo pakka nahi tha, wo code mein dekh kar likha hai.

**Seedhi baat:** list ka zyaadatar hissa app mein pehle se hai, aur app is list se aage bhi hai
(fees, payroll, CRM, admission jaise ERP hisse list mein hain hi nahi).

> **Nishaan:** ✅ hai · 🟡 missing, banana chahiye · ❌ missing, zarurat nahi

---

## ✅ Pehle se hai

| Section | App mein |
|---|---|
| 1. Roles | Super admin, admin, editor, teacher, student, parent, teacher-user (bahar ke teacher). Har page aur action par permission check. Har vyakti ke liye alag permission (Control access). |
| 2. Login | Email + password, email code, Google, password reset, email verification, CAPTCHA, galat koshish par lock, device limit (2), devices ki list aur sab devices se sign out, staff ke liye email code (2FA), account delete. |
| 3. Profile | Naam, mobile, batch, course, password badalna, AI ki bhasha (Hindi), email ki pasand, dark mode. Photo institute lagata hai. |
| 4. Course | Course (exam ya class), subject, chapter, topic. Release time, plan ke din (expiry), ek batch mein kai teacher. |
| 5. Content | Video (YouTube, Bunny, VdoCipher), PDF notes, DPP, worksheet aur answer key, syllabus, reference, picture, KaTeX. |
| 6. Video | Aakhri jagah se dekhna ("Continue from"), naam ka watermark, signed link, VdoCipher DRM. Speed, quality, fullscreen video host ka player deta hai. |
| 7. Test: sawaal | Single, multiple, numerical, passage, likha hua jawab (class test), List match. |
| 7. Question bank | Subject, chapter, topic, level, picture aur equation, hal (text + picture), bulk upload: Word, Excel, CSV, PDF (AI se). |
| 7. Test settings | Time, section ka time, negative marking aur JEE Advanced part marks, khulne aur band hone ki tareekh, attempt ki seema, result baad mein dikhana, random sawaal. |
| 7. Test screen | NTA jaisi screen (Modern + Exam Center), palette ke 5 rang, Mark for review, Clear response, timer, time khatam par submit, offline mein bhi auto-save, submit se pehle poochhna. |
| 7. Nakal rokna | Strict mode: copy band, full screen, tab badalna gina jaata hai. |
| 7. Result | Score, rank, percentile, sahi/galat/chhoda, hal, har sawaal ka time, topic ke hisaab se kamzori, sirf galat sawaal dobara. |
| 7. Practice | Practice mode, daily set (roz 10 sawaal), mock papers. |
| 8. Assignment | Homework: aakhri tareekh, photo ya PDF, teacher ke marks aur raay, late jama karne ki ijaazat, dobara jama karna. |
| 9. Live class | Zoom (recording apne-aap lecture banti hai), Meet ya koi bhi link, class ke waqt Join, timetable aur calendar. |
| 10. Dashboard | Aaj ki classes, tests, homework, results, notices, aaj ka goal, streak. |
| 11. Progress | Results ka graph, lecture kitna dekha, chapter ke hisaab se sahi jawab. |
| 12. Doubts | Photo ke saath, open/clear, subject ke teacher tak jaata hai, 1-to-1 chat, AI teacher. |
| 13. Gamification | Badges, rank, group test ki standings, streak. |
| 15. Payments | Razorpay, PayU (UPI, card, netbanking), sale price, offer code, redeem code, plan ki history, staff se plan dena, fees online, plan kai courses ke liye. |
| 16. Batches | Batch, students jodna aur nikalna, batch ke liye test aur content, timetable, attendance, fees ki kisht. |
| 17. Notifications | Staff ki bell, student aur parent ka inbox, emails (test, result, homework, fees), ek saath kai logon ko message, absent alert SMS/WhatsApp par (provider jodne par). |
| 18. Navigation | Menu search, notes search, page ka raasta (breadcrumb). |
| 20. Admin panel | Dashboard, users, CSV import, payments, codes, logo aur naam, posters (banner), CSV download, teacher ke upload ki approval, activity log. |
| 21. Reports | Revenue, test analysis, har sawaal ke aankde, teacher report, report card (print/PDF), at-risk students. |
| 22. Website | Homepage, course pages, About, Contact, Privacy, Terms, enquiry form, WhatsApp button, SEO (meta, sitemap, schema, saaf URL), blog, FAQ. |
| 24. Security | HTTPS par HSTS, password hash, role ke hisaab se rok, signed video link, rate limit, roz backup, XSS/CSRF/SQL se bachav, files ka seedha link band. |
| 25. Technical | Video hosting (Bunny, VdoCipher), apna error log, kuch caching. |
| 27. Integrations | Zoom, payment gateway, apna SMTP email, SMS/WhatsApp (MSG91, WhatsApp Cloud API), apna CRM. |
| 28. AI | AI teacher (doubt), sawaal banana, study plan, kamzor chapter ka daily set, AI se sawaal jaanchna. |

---

## 🟡 Missing, banana chahiye

### Pehle (zaroori)
| # | Feature | Kyun | Kaam |
|---|---|---|---|
| 1 | Refund & Cancellation Policy page | Razorpay/PayU merchant approval ke liye ye page chahiye. Abhi sirf Terms mein ek line hai. | Chhota |
| 2 | GST invoice | Agar institute GST mein registered hai. Faisla (F15) baaki hai. | Madhyam |
| 3 | Mobile OTP login aur phone verification | Code taiyaar hai (`lib/Sms.php`); SMS provider ka DLT account chahiye. | Account milne par chhota |
| 4 | Course path (lesson ke kram mein) | Har chapter ka lecture, notes, DPP, test ek kram mein, progress bar aur "Continue learning" ke saath. LMS ki sabse badi kami. | Bada |
| 5 | PWA (home screen par install) | Phone par app jaisa. | Chhota |
| 6 | Live class se 15 minute pehle reminder | Abhi sirf subah ki email jaati hai. | Chhota |

### Phir (achha rahega)
| # | Feature | Kaam |
|---|---|---|
| 7 | Certificate, verification ID ke saath (decision F30 ruka hai) | Madhyam |
| 8 | Result par "aap vs topper vs average" | Chhota |
| 9 | Har sawaal ke hal ke saath video link | Chhota (migration) |
| 10 | QR se attendance | Madhyam |
| 11 | True/False aur Assertion-Reason ke editor button (List match jaise) | Chhota |
| 12 | Mock papers par "PYQ" (previous year) label aur filter | Chhota |
| 13 | Padhai ke time ka hafte/din ka graph | Madhyam |
| 14 | Browser push notification (PWA ke saath) | Madhyam |
| 15 | "Remember me": 30 din sign in rehna | Chhota |
| 16 | Homework ki photo par teacher ka nishaan (annotation) | Bada |
| 17 | Lecture kahan chhoda gaya, uska graph (data pehle se jama ho raha hai) | Chhota |
| 18 | Referral program (users ke liye) | Madhyam |
| 19 | Poori app Hindi mein | Bada |
| 20 | Asli testimonials, admin daale aur student ki ijaazat ke saath | Chhota |

---

## ❌ Missing, zarurat nahi

| Feature | Kyun nahi |
|---|---|
| Custom roles | Control access mein har vyakti ki alag permission pehle se hai. |
| Admin ka "user ki tarah login" | Privacy (DPDP) ke liye khatra. Dekhne ke liye eye view (sirf padhna) hai. |
| Course duplicate, prerequisites, drip, drag-drop, course ki version history | App batch aur exam par chalta hai; release time pehle se hai. |
| Apna video player (HLS, quality, PiP, subtitles, shortcuts) | YouTube, Bunny, VdoCipher ke player ye sab dete hain. Hostinger par video chalana sambhav nahi. |
| Screen recording rokna, offline encrypted download | Iske liye mobile app chahiye. |
| Options shuffle | Jawab option number se save hote hain (jaan-boojh kar). Sawaal practice aur group test mein shuffle hote hain. |
| Calculator | JEE/NEET ki CBT mein nahi milta. Kisi GATE ya SSC client ke liye hi. |
| Webcam proctoring | Abhi hold par (plan bana hua hai). |
| Apni live class (WebRTC, whiteboard, poll, hand raise, live chat) | Zoom ye sab deta hai; Hostinger par chalega nahi. |
| Lesson ke neeche comment, upvote, forum | Doubts, chat aur tickets ye kaam karte hain; forum ko roz moderate karna padta hai. |
| Points/XP, toppers ko inaam | Pehle tay hua tha ki nahi (F78). Badges hain. |
| Cashfree/PhonePe, EMI, auto-renew, abandoned cart, affiliate | Razorpay ke page par UPI, card, EMI khud milte hain; abhi itna scale nahi. |
| Public reviews aur ratings | Nakli ya galat reviews ka khatra. Teacher ki rating surveys mein hoti hai. |
| Course marketplace ka search, filter, sort | Kuch hi courses hain, ye marketplace nahi. |
| Email template editor | Har client ke liye ek jaise shabd code mein rehte hain. |
| CDN, S3, REST API, Sentry, scalable hosting | Hostinger shared hosting par apna error log hai. API tabhi jab mobile app banana ho. |
| Android/iOS app | Pehle PWA. |
| Google Analytics, Meta Pixel | Cookie consent (DPDP) lagega. Client maange tab hi. |
| Audio lesson, SCORM/xAPI, flashcards, mind maps | JEE/NEET coaching ke liye abhi kaam ke nahi. |
| Plagiarism check, AI transcript/summary, AI support chatbot, Google Calendar sync | Coaching ke liye kam kaam ke, ya mehange. |
| Uptime monitoring | UptimeRobot jaisi free service, code nahi chahiye. |
| Font size, screen reader | Browser zoom chalta hai; picture ka alt text hai. |

---

## ➕ List mein nahi, par app mein hai

- **Paisa aur staff:** fees (online, late fee, receipt), salaries, income-expense ki kitaab, teacher ka GPS punch, leave aur substitute, timetable ke clash.
- **Students aur parents:** enquiry CRM, admission desk aur website form, parent meetings, report card aur grades, at-risk students, surveys aur tickets, parent ka apna login.
- **Tests:** class test mein likha hua jawab, offline test ke marks, print paper (Set A/B), mock test file se, group test, key challenge aur dobara marking, har sawaal ke aankde, "check questions" (ek likhe, doosra jaanche).
- **AI aur bikri:** AI se sawaal banana aur jaanchna, PDF se sawaal, teacher users ko paper builder bechna (trial, free plan, products).
- **Baaki:** branches, DPDP ke saare adhikaar (consent, data download, delete), notes library watermark ke saath, Exam Center screen, posters, blog, course pages.
