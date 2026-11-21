# Institute ERP + LMS + CRM + Exam platform — plan aur checkpoints

(Pehle ka naam: Teacher panel, Zoom, Study library. 20 Nov 2026 se app
ka roop bada hua — Sec 13 dekho; naya kram Sec 13.6 me.)

Shuru kiya: 18 Nov 2026. Abhi tak koi code nahi likha gaya.
Har checkpoint `- [ ]` hai. Kaam poora hone par `- [x]` karna hai.
Aage ke naye checkpoints isi file me sahi jagah jodte jaana hai.

**Kaam ka tareeka (har phase par):**
pehle us phase ka chhota plan → owner ki haan → migration ki manzoori →
build → test → commit + push → upload list.

---

## 0. Owner ke faisle (inke bina build shuru nahi hoga)

- [x] **F1. Teacher kaun hain?** → **Dono** (owner, 18 Nov 2026):
  - *Teacher user*: bahar ka teacher, khud sign-up karke aata hai, products khareedta hai
  - *Institute teacher*: admin ke neeche, admin hi banata/assign karta hai, jaise editor
  - Dono ka apna profile hoga
- [ ] **F2. Video host:** Bunny Stream (sasta) ya VdoCipher (asli DRM). Account owner banayega. Daam unki site se dekhkar batana hai
- [ ] **F3. Zoom plan:** Pro ya upar hai ya nahi (cloud recording ke bina auto-import nahi ho sakta)
- [ ] **F4. Bank ke adhikaar:** kaunse chapters ka content puri tarah apna hai, jo teachers ko bech sakte hain
- [x] **F5. Students ko batch me kaun jode** → sirf institute teacher, sirf apne batch me, Control access se, default band (admin khole); editor ko kabhi nahi (owner, 20 Nov 2026)
- [ ] **F7. Teacher user aur student ek hi email se?** Ek email se teacher account aur student account dono ban sakein, ya nahi (sujhaav: alag sign-in, alag account; ek email dono me chal sakta hai)
- [x] **F8. Institute teacher ko student ka data** → naam, roll number, batch aur marks; mobile/email kabhi nahi (owner, 20 Nov 2026)
- [x] **F9. Admin ki apni seema:** → Haan: super admin admin ka koi bhi feature band kar sake; admin aage sirf wahi de jo uske paas hai (owner, 20 Nov 2026)
- [x] **F6. Shuruaat kahan se:** → F17 me mil gaya (Phase 0 se)

---

## 1. Badi baatein jo poore plan ko tay karti hain

### 1.1 Video Hostinger par nahi rahega
- [x] (v1.29.0) Video ek bahar ke **video host** par rahe (YouTube unlisted / Bunny Stream / VdoCipher); app sirf ijazat tay kare aur player dikhaye
- [ ] Wajah likhi rahe: 1 ghante ki recording 300 MB–1 GB, mahine me 20–60 GB; shared hosting ki bandwidth/speed; PHP upload limit aur timeout

### 1.2 "Download na ho sake" — jo sambhav hai
- [x] (v1.29.0) Bunny: 2 ghante ka **signed link**; VdoCipher: har view ka one-time code. YouTube unlisted me ye nahi (admin page par likha hai)
- [ ] Player me download ka button na ho
- [x] (v1.29.0) Player ke upar student ka naam aur roll number (notes jaisa); VdoCipher video ke andar hi naam chalata hai
- [x] (v1.29.0) DRM (VdoCipher) ka rasta taiyar — owner ka account aane par
- [ ] Owner ko saaf bataya ja chuka hai: screen recording ko 100% rokna sambhav nahi

### 1.3 Zoom — shartein
- [ ] Zoom ka paid plan (Pro ya upar), **cloud recording** ke saath
- [x] (v1.29.0, code) Zoom "Server-to-Server OAuth app" ki details super admin Integrations page par — app owner banayega
- [x] (v1.29.0) Class khatam → Zoom webhook (`recording.completed`) `hooks/zoom.php` par
- [x] (v1.29.0) Hamari site Bunny ko bole "Zoom se khud utha lo" (fetch API) — video hamare server se kabhi nahi guzrega
- [x] (v1.29.0) Har webhook ka signature (`x-zm-signature`, 5 minute se purana nahi) jaancha jaata hai

### 1.4 Teachers ko bechne se pehle do khatre
- [ ] **Copyright:** teacher ko sirf wahi chapters dikhen jo owner khud chune (doosre publishers ki DPP se aaye sawaal nahi)
- [ ] **Mock test ki chori:** jo sawaal kisi aane wale ya chal rahe mock/group test me hain, wo teacher bank se apne aap chhupe rahein

---

## 2. Feature 1 — Zoom integration

- [x] (v1.29.0) Super admin page par Zoom ki keys (encrypted, `Secret`). Credentials file me sirf test ke address
- [x] (v1.29.0) Teacher "My classes" se class ki Zoom meeting banaye (har class par apne aap nahi: paise wale plan ki meetings bachane ke liye, sujhaya default)
- [x] (v1.29.0) Meeting ka link class ka live link ban jaata hai; students ko class ke saath dikhta hai
- [x] (v1.29.0) Recording khatam hone par Bunny par jaaye aur us class ke batch ka lecture ban jaaye
- [ ] Students ko "Recorded lecture" me dikhe (access page ke hisaab se)
- [x] (v1.29.0) Webhook signature check + ek recording ek hi baar jude (`lectures.source_ref` unique)

---

## 3. Feature 2 — Teacher login aur paper builder

### 3.1 Teacher account (update 18 Nov 2026)
- [ ] Do tarah ke teacher, ek hi teacher table me `kind` se alag:
  - [ ] **Teacher user** — khud sign-up (email code / Google), products khareedta hai, student ka data kabhi nahi dekhta
  - [ ] **Institute teacher** — admin banata hai (jaise editor), admin ke "Control access" se jo khula ho wahi dekhta hai (Sec 9)
- [ ] Har teacher ka **profile**: naam, photo, subject(s), classes, institute ka naam/logo (paper par chhapne ke liye), mobile, email, GSTIN (teacher user ke liye, bill me)
- [ ] Naya area `teacher/`, apna sign-in, apna panel — student panel aur staff panel dono se alag
- [ ] Teacher ka sign-in staff ki tarah record ho: IP, 5 galat par lock, email code (migration 039 jaisa)
- [ ] Admin teacher user ko "institute teacher" bana sake (jaise abhi user → institute student hota hai), aur waapas

### 3.2 Paper builder
- [ ] Class, subject, chapter chunna
- [ ] Sawaal haath se chunna
- [ ] Apne aap chunna ("40 sawaal, easy/medium/hard mix")
- [ ] Sections aur marks
- [ ] Instructions, aur teacher ke institute ka naam/logo
- [ ] Set A / Set B (sawaal aage-peeche)
- [ ] Answer key aur solutions alag page par
- [ ] Paper save karke baad me dobara istemal

### 3.3 PDF
- [ ] Print ke liye bana page: A4, do column, ganit KaTeX se
- [ ] "Download PDF" = browser ka Save as PDF (server par PDF library Hostinger par nahi chal sakti)
- [ ] Phone (Chrome) par bhi chale
- [ ] Figures aur option-pictures sahi chhapen

### 3.4 Bank ki chori se bachaav
- [ ] Limits: mahine me kitne paper, ek paper me kitne sawaal
- [ ] Har PDF par teacher ka naam aur paper number chhupa likha ho

---

## 4. Feature 3 — Super admin ka control (full / partial)

- [ ] Har teacher ka apna set: kaunse class/chapter, kitne paper, kya download
- [ ] Students ke Feature access aur `person:` override jaisa hi pattern
- [ ] Product khareedne par default mile
- [ ] Super admin kisi ek teacher ko zyada ya kam de sake, aakhri tareekh ke saath
- [ ] Super admin kisi teacher ko poora band kar sake

---

## 5. Feature 4 — Classes, timetable, notes, videos, aur Content access page

### 5.1 Study library (notes ka vistaar)
- [ ] Maujooda Notes system hi badhe — doosra system nahi
- [ ] Naye prakaar: worksheet, syllabus, video lecture (video host se)
- [ ] View-only PDF par naam ka watermark aur download ki ijazat wahi rahe
- [ ] Editor, admin aur super admin upload kar sakein

### 5.2 Classes aur timetable
- [ ] Abhi ke batches hi badhkar "class" banen
- [ ] Class ki details
- [ ] Timetable: din, samay, subject, teacher, Zoom link
- [ ] Us class ke notes aur recordings
- [ ] Students ko class me assign — kaun karega, F5 ke hisaab se

### 5.3 Naya page "Content access" (admin panel)
- [ ] Table: content ke prakaar (class details, timetable, notes, recorded lectures, worksheets/syllabus, download ki ijazat) × log
- [ ] Log (stambh): guest, institute student, free user, har paid plan, teacher, har teacher product, editor, admin
- [ ] Admin naya plan ya teacher product banaye to uska stambh apne aap jude
- [ ] Ek vyakti ke liye alag on/off (student, user, teacher), aakhri tareekh ke saath
- [ ] Control Panel me poore feature ka switch (super admin) — band karte hi sabke liye gaayab
- [ ] Har khana owner khud chalu/band kare; koi bhi value code me pakki na ho

### 5.4 AGENTS.md ke niyam se takraav
- [ ] Editor student ka naam/number kabhi nahi dekhta — isliye editor content upload kare, assign sirf admin/super admin (F5 ka faisla)

---

## 6. Feature 5 — Teacher pricing aur bundles (products)

- [ ] Teacher panel user (guest, student, user) panel se alag
- [ ] Teacher product = bundle (jaise "Class 11 Physics – Teacher Kit"): din, daam
- [ ] Product me: kaunsi classes/chapters ka paper builder
- [ ] Product me: kaunse notes/worksheets/videos
- [ ] Product me: limits (paper/mahina, download)
- [ ] Ek se zyada product ho sakte hain, aur ek teacher ke paas ek saath kai — jo khareeda, unka jod mile
- [ ] Payment: maujooda Razorpay/PayU, coupon aur receipt hi istemal hon
- [ ] **GST bill:** invoice me GSTIN ka khaana
- [ ] Privacy Policy aur Terms me teachers ka hissa (`Privacy::VERSION` badhega, sabse dobara manzoori)

---

## 7. Phases (har ek alag se live ho sakta hai)

### Phase A — Study library, Classes + timetable, Content access
- [ ] Detail plan (tables, pages, upload list) owner ko dena
- [ ] Owner ki haan
- [ ] Migration ki manzoori
- [ ] Build
- [ ] Test
- [ ] Commit + push, upload list, version + CHANGELOG + AGENTS.md

### Phase B — Video lectures
- [ ] Video host jodna
- [ ] Staff ka seedha browser se video host par upload (hamare server se hokar nahi)
- [ ] Protected player aur watermark
- [ ] Plan → haan → migration → build → test → commit → upload list

### Phase C — Zoom (Phase B ke baad)
- [ ] Meeting timetable se
- [ ] Recording apne aap video host par
- [ ] Plan → haan → migration → build → test → commit → upload list

### Phase D — Teacher account aur paper builder
- [ ] Teacher account aur alag panel
- [ ] Bank dekhna (read-only, sirf chune hue chapters, mock wale sawaal chhupe)
- [ ] Paper builder + PDF
- [ ] Plan → haan → migration → build → test → commit → upload list

### Phase E — Teacher products, pricing, control (Phase D ke baad)
- [ ] Teacher products/bundles
- [ ] Pricing aur payment
- [ ] Per-teacher full/partial control
- [ ] GST invoice, Privacy/Terms
- [ ] Plan → haan → migration → build → test → commit → upload list

---

## 8. Owner ke jode hue naye checkpoints

(Owner aur checkpoints dega; yahan ya sahi section me jodna hai.
18 Nov 2026 wale Sec 9, 10 aur 11 me hain; 20 Nov 2026 wale Sec 12 aur 13 me.)

---

## 9. Admin ka naya page "Control access" (owner, 18 Nov 2026)

Admin yahan editors aur institute teachers ke features lock/unlock karega.

### 9.1 Kaise kaam karega
- [ ] Ek table: features (rows) × roles (editor, institute teacher) — har khana on/off
- [ ] Ek vyakti ke liye alag on/off (kisi ek editor ya teacher ko zyada/kam), aakhri tareekh ke saath
- [ ] **Teen seedhi:** super admin ka Control Panel band = sabke liye band → super admin admin ki seema tay kare (F9) → admin editor/teacher ko sirf wahi de jo uske paas hai
- [ ] Har badlaav ka record: kisne, kab, kya badla (super admin ko dikhe)
- [ ] Band hua feature menu se gaayab, uska page "not available" — Features::guard() jaisa hi, doosra rasta nahi
- [ ] Har check server par; sirf menu chhupana kaafi nahi

### 9.2 Question bank ka hissa
- [ ] Poora question section dikhe ya nahi (uske saare pages ek switch se)
- [ ] Sujhaav: andar alag-alag bhi — dekhna, jodna/badalna, delete/recycle bin, Word import, AI tools (generator, checker), publish, demo test
- [ ] Teacher ko sirf apne subject/chapters ke sawaal (sujhaav)

### 9.3 Student ko dikhne wali cheezein — har ek alag switch
- [ ] Notes
- [x] Daily class work (homework) — Control Panel ka switch "Homework" (v1.20.0)
- [ ] DPP
- [ ] Syllabus
- [x] Timetable (v1.21.0)
- [ ] Recorded lectures
- [ ] Worksheets
- [ ] Har ek ke liye alag hak: **upload**, **badalna/hatana**, **sirf dekhna**
- [ ] Content ke prakaar ek list me hon (jaise `Notes` sections), taaki naya prakaar (formula sheet, PYQ) bina code ke jud sake

### 9.4 Students ka hissa
- [ ] Students ko class/batch me assign karne ka hak (switch)
- [ ] Sujhaav: institute teacher sirf **apni** classes ke students dekhe/assign kare, poori list nahi
- [ ] Student ka kitna data dikhe — F8 ke hisaab se

### 9.5 Doubts
- [ ] Doubts page ka access (switch)
- [ ] Doubt jis teacher/editor ne hal kiya, uska naam record ho
- [ ] Wo naam **sirf admin ko** dikhe, bachon ko nahi (student ko "Teacher" ya institute ka naam)
- [ ] **Abhi ka bug/takraav:** `doubts.replied_by` sirf naam ka text hai, aur reply wale email me student ko naam jaata hai (`lib/Notify.php:407`, "X wrote:"). Isko badalna hoga: id se record, email me naam nahi
- [ ] Sujhaav: doubt subject/class ke hisaab se sahi teacher ke paas jaaye; teacher ko sirf apni classes ke doubts dikhen
- [ ] Sujhaav: admin ko teacher-wise ginti — kitne hal kiye, kitni der me

### 9.6 AGENTS.md ke niyam se takraav (zaroori)
- [ ] Abhi niyam hai: editor student ka data kabhi nahi dekhta, `qbank/` me koi student data nahi
- [ ] Ab admin ye hak de sakega, isliye niyam badlega: "default band; sirf admin khole; jitna kaam ke liye zaroori utna hi"
- [ ] Student data wale pages `qbank/` me nahi, alag area me rahen (institute teacher ke liye `teacher/`), taaki darwaze ka niyam bana rahe
- [ ] Sujhaav: editor sirf content tak; student wala kaam (assign, doubts, attempts) institute teacher ka — editor ko bhi chahiye to us vyakti ko teacher bhi bana do

---

## 10. Students ke attempts — poori detail (owner, 18 Nov 2026)

- [ ] Control access me switch: editor/teacher students ke attempts dekh sake ya nahi
- [ ] Teacher ko sirf apni classes ke students ke attempts (sujhaav)
- [ ] Har attempt me: har sawaal ka jawab, sahi/galat/chhoda, marks, har sawaal par samay, confidence (Sure/50-50/Guess), tab switches, "kya galat hua" (mistake type), shuru/khatam ka samay
- [ ] Class ki report: chapter-wise kamzori, sabse zyada galat hue sawaal, average, rank
- [ ] Student ki report: samay ke saath progress, kamzor chapters
- [ ] CSV download (sirf jinke paas hak ho)
- [ ] Ye sab marking ko kabhi nahi chhuega — sirf padhna

---

## 11. Mere (Claude ke) sujhaav — owner ki haan baaki

- [ ] Ek hi "permission" system: students ka `feature_access`, staff ka Control access, teacher products — teeno ek jaisa pattern (role default → vyakti ka override → aakhri tareekh), taaki teen alag tarike na banen
- [ ] DPP do roop me: PDF (library me) aur online test (bank ke sawaalon se) — dono class se jude
- [ ] Daily class work par "kiya / nahi kiya" — teacher dekh sake kisne kiya
- [ ] Notification bell me teacher ke liye: naya doubt, apni class ka naya attempt
- [ ] Super admin ke Staff sign-ins page par teachers bhi dikhen

---

## 12. Har role ka apna URL (owner, 20 Nov 2026)

Owner ka udaharan: address dekhkar hi pata chale ki kaun andar hai.

### 12.1 Owner ke maange hue address
- [ ] Institute student → `/student/...`
- [ ] Guest → `/guest/...`
- [ ] User (khud sign-up / plan wala) → `/user/...` (owner ke "and so on" se; pakka karna hai)
- [ ] Teacher → `/teacher/...` (teacher user aur institute teacher dono, ya alag — tay karna hai)
- [x] Editor → `/editor/...` (owner ne sujhaav maana, 20 Nov 2026; pehle `/admin/editor/` socha tha)
- [ ] Admin → `/admin/...`
- [ ] Super admin → `/superadmin/...`

### 12.2 Abhi kya hai (taaki badlaav saaf rahe)
- [ ] Abhi folder kaam ke hisaab se hain, role ke hisaab se nahi: `student/` (guest, user, institute student teeno), `qbank/` (editor aur admin dono), `admin/`, `super/`
- [ ] Yani ek hi page (jaise `student/home.php`) teen tarah ke log kholte hain, aur `qbank/questions.php` editor aur admin dono

### 12.3 Tareeka: file mat hilao, address badlo — owner ne maana (20 Nov 2026)
- [ ] Files apni jagah rahen; `.htaccess` me naye address purane pages par le jaayen (jaise extensionless URLs abhi hote hain)
- [ ] Jo andar hai, uske role ke hisaab se `url()` khud sahi address banaye — har page me alag se likhna na pade
- [ ] Galat address khola (guest ne `/student/...`), to apne aap sahi address par bhej de
- [ ] **Address sirf dikhawa hai, suraksha nahi:** har page par `Auth::require()` / `Student::requireStudent()` wahi rahenge. Koi `/admin/` likh de to bhi andar wahi jaayega jiske paas hak hai
- [ ] Purane address 301 se naye par jaayen, kabhi tootein nahi

### 12.4 Jo cheezein tootne ka khatra hai (inka dhyan)
- [ ] Bheje ja chuke emails ke link: result link (`r.php`), group test link, doubt reply, receipt — purane address chalte rahen
- [ ] Google sign-in ka callback (`student/google_callback.php`) Google Console me darj hai — wahi rahe, ya dono jagah badlo
- [ ] Payment ka return/webhook (`pay/`) Razorpay/PayU me darj hai — ise mat chhuo
- [ ] Publish sync (`sync/`, `qbank/publish_api.php`) aur cron — role ke URL se bahar
- [ ] `super/login.php` maintenance mode me khula rehta hai — `/superadmin/login` bhi khula rahe
- [ ] Staff ka sign-in: editor/admin `login.php`, super admin sirf `super/login.php` — naye address me bhi ye niyam na toote
- [ ] Release builder ki allowlist (`APP_DIRS`) — naya folder bana to jodna hoga
- [ ] Sabhi tests (`tools/test_*_http.php`) jo address seedha likhte hain

### 12.5 Faisle
- [x] **F10. Editor ka address:** → `/editor/` (owner ne sujhaav maana, 20 Nov 2026)
- [x] **F11. Admin jab question bank khole** → `/admin/qbank/...` (owner, 20 Nov 2026)
- [x] **F12. Teacher user aur institute teacher** → dono `/teacher/` me, account alag, farq sirf hak me (owner, 20 Nov 2026)

---

## 13. App ka naya roop: Institute ERP + LMS + Student CRM + Exam platform (owner, 20 Nov 2026)

Ab ye sirf MCQ webapp nahi. Aage ka har sujhaav in chaar hisson ko saath rakhkar diya jaayega.

| Hissa | Kya karta hai | Abhi app me kya pehle se hai |
|---|---|---|
| **Exam & Assessment** | Test, marking, result, report | Poora: bank, patterns, Exam Center, Scorer, reports, group/staff tests |
| **LMS** | Padhai ka saaman, homework, video | Notes (037), doubts, notebook, daily set, AI teacher |
| **ERP** | Batch, teacher, timetable, attendance, fees | Sirf batches ka naam (008), announcements; fees nahi |
| **Student CRM** | Enquiry → admission → student → parent | Contact form (031), student accounts; enquiry/admission nahi |

### 13.1 Owner ke roles — Institute Admin
- [ ] Teachers banana/sambhalna
- [ ] Editors banana/sambhalna (abhi `admin/staff.php` me hai)
- [ ] Student banana aur **admission**
- [ ] Course banana — **abhi super admin ka hai** (`super/courses.php`); admin ko dena AGENTS.md ka niyam badlega
- [ ] Subject aur chapter — **subject abhi sirf super admin banata hai**; chapter editor
- [ ] Batch banana
- [ ] Teacher ko batch/subject me lagana
- [ ] Student ko batch me lagana
- [ ] Fees aur payment
- [ ] Attendance reports
- [ ] Exam scheduling
- [ ] Result publish karna
- [ ] Parent account jodna
- [ ] Institute ki announcements (abhi hain, batch ke hisaab se)
- [ ] Student performance reports

**Sujhaav:**
- [ ] Super admin admin ki koi bhi cheez band kar sake (F9) — client ke package ke hisaab se (jaise abhi `StaffLimit`)
- [ ] Ek "Accountant / Front desk" role (F18): fees aur admission dekhe, padhai aur question bank nahi. Har institute me hota hai
- [ ] Admin ke har bade kaam (fees badalna, result publish, student hatana) ka audit record

### 13.2 Owner ke roles — Editor (sirf academic content)
Question management:
- [ ] Question banana / badalna — *hai*
- [ ] Bulk upload (Word) — *hai*
- [ ] **Excel/CSV import — naya.** Sambhav: CSV seedha; .xlsx bhi (zip ke andar XML, docx jaisa), koi library nahi
- [ ] **PDF import — naya, mushkil.** Hostinger par PDF se text/ganit nikalne wala tool nahi chal sakta. Sujhaav: PDF AI ko bhejo (Gemini/Claude PDF padh lete hain) → sawaal **draft** bante hain → insaan jaanch kar bank me daale (AI generator jaisa). Kabhi seedha bank me nahi
- [ ] Question, option, solution ki picture — *hai*
- [ ] Difficulty — *hai*
- [ ] **Topic mapping — naya.** Abhi sawaal par topic nahi hota (topic sirf AI generator ke liye). Sawaal par topic aayega to topic-wise kamzori report ban sakegi. Schema change
- [ ] **Question verification — naya.** Maker-checker: ek banaye, doosra "verified" kare. Test aur teacher bank me sirf verified (sujhaav). AI checker isme madad kare
- [ ] Duplicate pakadna — *AI ke sawaalon me hai*; Word/CSV import aur haath se bane sawaalon par bhi lagana
- [ ] Version history — *hai* (`question_history.php`)

Content management:
- [ ] Notes upload — *hai*
- [ ] DPP banana
- [ ] Worksheet upload
- [ ] Practice paper banana
- [ ] Answer key upload — answer key student ko sirf tay samay ke baad dikhe (niyam 1 ki tarah)
- [ ] Video resource jodna (video host / YouTube unlisted link)

**Sujhaav:**
- [ ] DPP, practice paper aur teacher ka paper — **teeno ek hi "Paper builder"** se bane (Sec 3.2). Ek engine, teen log
- [ ] Editor ki list me student ka data kahin nahi — ye AGENTS.md ke niyam se mel khata hai. Isliye editor = sirf content, pakka (Sec 9.6 ka sujhaav owner ki list se sahi nikla)

### 13.3 Owner ke roles — Institute Teacher (padhane wala dashboard)
- [ ] Apne batches dekhna
- [ ] Apne students dekhna
- [ ] Students assign karna, admin ke niyam ke andar
- [ ] Notes upload
- [ ] DPP assign
- [ ] Worksheet assign
- [x] Homework banana (v1.20.0)
- [ ] Test assign (batch ko — `pattern_batches` aur staff group tests pehle se hain)
- [ ] Test performance dekhna (Sec 10)
- [x] Attendance lagana (v1.22.0)
- [ ] Har student ko feedback
- [ ] Doubts hal karna (Sec 9.5)
- [ ] Parent se baat
- [x] Extra class schedule karna (v1.21.0)
- [ ] Student progress report

**Sujhaav:**
- [ ] Teacher ka har hak **scope** ke saath: sirf apne batch + apne subject. "Students dekh sakta hai" ka matlab apne batch ke, sabke nahi
- [ ] Parent se baat app ke andar (message + email), teacher ko parent ka number seedha na dikhe; sab record rahe
- [x] Homework me: student photo/PDF jama kare (F19) → teacher check kare → marks/feedback (v1.20.0; har file 10 MB tak, ek baar me 3 file. Phone me photo chhoti karna abhi baaki — Sec 17)
- [ ] Zoom class ki attendance Zoom ki participant list se apne aap (Phase C ke baad) — teacher sirf theek kare

### 13.4 Owner ke roles — Parent / Guardian
- [x] (v1.26.0) Bachche ki attendance
- [x] (v1.26.0) Test scores (wahi jo bachcha dekh sakta hai; class test publish ke baad)
- [x] (v1.26.0) Homework status
- [ ] Fees aur baaki rakam (Phase 6 me)
- [x] (v1.26.0) Teacher ka feedback (sirf jo bachche ko dikhaya gaya, teacher ka naam nahi)
- [ ] Padhai ki progress (syllabus progress parent ko abhi nahi) — baad me
- [ ] PTM booking — baad me
- [x] (v1.26.0) Institute ke notifications (bachche ke batch ke notices)
- [x] (v1.26.0) Absent hone par alert (email, ek class par ek baar; SMS/WhatsApp F16 ke baad)

**Sujhaav:**
- [x] (v1.26.0) Ek parent ke kai bachche (bhai-behen) — ek account (email se), bachcha chunne ka switch
- [x] (v1.26.0) Parent ka sign-in: email code (password nahi); mobile OTP ke liye SMS provider chahiye (DLT registration) — abhi `lib/Sms.php` khaali hai
- [x] (v1.26.0) Under-18 consent me diya parent ka email/mobile student page par sujhaav ke roop me bhara aata hai; staff "Add parent" dabaye tab invite jaata hai
- [ ] DPDP: parent account bachchon ke data ke liye "verifiable parental consent" ko aur mazboot karta hai — fayda
- [x] (v1.29.0, code) Absent alert: email ke saath SMS (MSG91, DLT template) ya WhatsApp (Cloud API) — owner ka account aane par switch on

### 13.5 Sabko jodkar — bade sujhaav

**A. Ek "academic reedh" (spine) pehle banao.**
- [ ] Course → Batch (session/saal ke saath) → Subject → Teacher; Student batch me
- [ ] Timetable, attendance, content, homework, tests, fees, announcements, parent — sab batch se jude
- [ ] **Abhi student ka ek hi `batch_id` hai** (008). ERP me ek student kai batch me ho sakta hai (regular + crash course) — student ↔ batch ka alag jod-table chahiye. Schema change
- [ ] Batch ka session/saal, shuru/khatam tareekh, aur purana batch "archive"

**B. Ek hi permission engine (sabse zaroori neenv).**
- [ ] Abhi 3 alag tarike hain aur 2 naye aane wale: Control Panel (site), Feature access (students), plans, + Control access (staff, Sec 9), Content access (Sec 5.3), teacher products
- [ ] Sab ek model me: **role ka default → vyakti ka override → aakhri tareekh → scope (kaunse batch/subject)**
- [ ] Super admin → admin → editor/teacher ki seedhi (Sec 9.1)
- [ ] Sec 5.3 ka "Content access" aur Sec 9 ka "Control access" ek hi page ke do tab ban sakte hain

**C. Accounts — kaun kis table me.**
- [ ] Roles ab: super admin, admin, editor, institute teacher, (accountant), teacher user, parent, institute student, user, guest
- [ ] Sujhaav (F12 ka sudhaar): **institute teacher = staff account** (`admin_users` me naya role) — staff security (IP, lock, email code, sign-in history, bell) muft mil jaati hai. **Teacher user** (bahar ka, khareedne wala) = alag account, khud sign-up. Dono `/teacher/` me, hak alag
- [x] (v1.26.0) Parent = naya alag account (`parents`, `parent_students`), bachchon se juda

**D. Bahar ka teacher kya hai (F13).**
- [ ] Sujhaav: sirf content aur paper builder khareedne wala. Agar wo apne students bhi chalaye to app "har teacher ka apna chhota institute" (multi-tenant) ban jaata hai — bahut bada kaam, alag product. Abhi nahi

**E. Har client ke liye modules on/off.**
- [ ] App har client ke server par alag lagta hai. School ko B2C plans nahi chahiye, kisi coaching ko fees nahi
- [ ] Control Panel me module switch: Exam, LMS, ERP (fees, attendance), CRM (enquiry/admission), Parent, Student store (plans), Teacher store
- [ ] Site profile (`super/setup.php`) ka preset modules bhi chune

**F. CRM — enquiry se admission tak (naya).**
- [x] (v1.28.0) Enquiry (contact form, walk-in, phone, referral) → follow-up → demo class → admission → student account → parent account. Homepage par alag enquiry form abhi nahi (Contact page hi)
- [x] (v1.28.0) Enquiry kahan se aayi (source), kisne follow-up kiya (har note par naam), agla follow-up kab (bell me ginti)
- [x] (v1.28.0) Contact form ke messages (031) enquiry ban sakein (ek message se ek hi)

**G. Personal data bahut badhega (DPDP).**
- [ ] Parent, pata, janm tithi, fees, attendance — zyadatar bachchon ka data
- [ ] Har role ko utna hi jitna kaam ke liye zaroori (teacher ko mobile/email nahi — F8)
- [ ] Student ka data kisne dekha, iska record (ERP ke liye zaroori)
- [ ] **Aadhaar number na rakhen** (kanoon sakht hai); documents rakhne hon to `uploads/` me deny-all, Notes jaisa
- [ ] Privacy Policy aur Terms ka bada update; `Privacy::VERSION` badhega
- [ ] Backup me sab kuch hota hai — backup ki jagah aur bhi surakshit

**H. Hostinger ki seemayein (ERP me zyada chubhengi).**
- [ ] Live chat ke liye real-time nahi; har kuch second me poochna (bell jaisa) chalega
- [ ] Jagah: homework photos aur documents — seema rakho, chhoti karke upload; zyada ho to baad me bahar ki storage
- [ ] Email ki din ki seema: sab parents ko roz absent alert → Hostinger SMTP ki seema aa sakti hai; tab transactional email service (Brevo/SES jaisi) chahiye
- [ ] Cron har 5 minute — reminders aur alerts ke liye kaafi

**I. Fees (sabse savdhani wala hissa).**
- [x] (v1.27.0) Fee structure batch ke hisaab se, kishtein (installments), chhoot/scholarship (wajah ke saath). Late fee abhi nahi — baad me
- [x] (v1.27.0, offline) Offline (cash/UPI/cheque/bank/card — admin darj kare, reference ke saath). Online (Razorpay/PayU se fees) abhi nahi — baad me
- [x] (v1.27.0) Receipt number lagatar (lock ke saath, prefix setting `fee_receipt_prefix`), kabhi delete nahi — galti ho to ulti entry (credit note, apna number), record rahe
- [ ] GST invoice agar institute GST me darj hai (F15)
- [x] (v1.27.0) Baaki fees ki yaad (email: due se 3 din pehle aur due ke agle din; student aur parent dono)
- [x] (v1.27.0) B2C plans (users) aur institute fees alag (`lib/Plans.php` / `lib/Fees.php`) — dono paise `paise` me hi

**J. Exam hissa jo badhana hai.**
- [ ] Offline (pen-paper) test ke marks teacher darj kare — coaching me bahut chalta hai
- [x] (v1.24.0, class tests ke liye) Har test ka result alag se publish: teacher (ya admin) test band hone ke baad publish kare; tab tak student ko marks/jawab kahin nahi dikhte (`quiz_attempts.result_hidden`). Poori site ka `show_result_to_student` upar se waisa hi
- [ ] Report card (term-wise, batch-wise)
- [ ] OMR scan — Hostinger par image processing nahi; abhi nahi

### 13.6 Naya kram (Sec 7 ko badalta hai — owner ne maana, 20 Nov 2026)

| # | Phase | Kya | Kyun is jagah |
|---|---|---|---|
| 0 | **Neenv** | Permission engine (Sec 13.5 B), role ke URL (Sec 12), admin ka Control access, audit record, academic reedh (batch ↔ student ↔ teacher ↔ subject) | Baaki sab isi par tika hai |
| 1 | **Institute teacher** | Staff role, teacher dashboard, apne batch/students, doubts (naam sirf admin ko), attempts poori detail | Owner ka sabse pehla maanga hua |
| 2 | **LMS** | Library (DPP, worksheet, syllabus, answer key), Paper builder (editor + teacher), homework, timetable | Teacher ka roz ka kaam |
| 3 | **Attendance** | Teacher lagaye, reports, absent alert (email) | Parent hisse ki neenv |
| 4 | **Exam badhao** | Offline marks, test-wise result publish, report card, topic mapping, verification | |
| 5 | **Parent** | Account, bachchon se jodna, dashboard, feedback, PTM | 3 aur 4 ke data par |
| 6 | **Fees** | Structure, kishtein, online + offline, receipt, baaki, GST | Sabse savdhani, alag release |
| 7 | **CRM** | Enquiry → admission | |
| 8 | **Video + Zoom** | Purane Phase B, C | Zaroorat ho to pehle bhi la sakte hain |
| 9 | **Bahar ke teacher** | Teacher user, products, pricing (purane D, E ka bechne wala hissa) | Sabse aakhir: apna institute pehle |

- [ ] Har phase alag version, alag release, live par alag upload — ek saath sab nahi

### 13.7 Naye faisle
- [ ] **F13. Bahar ka teacher** sirf content/paper builder khareede (sujhaav), ya apne students bhi chalaye
- [x] **F14. Institute teacher ka account** → staff account (`admin_users` me role `teacher`) (owner, 20 Nov 2026)
- [ ] **F15. Fees:** institute GST me darj hai? Offline paisa kaun darj kare — admin, ya accountant role
  - Sujhaya default liya (v1.27.0): GST invoice band; offline paisa admin darj kare (part `money.fees`). Owner GST number de to invoice baad me
- [ ] **F16. Parent ko sandesh:** abhi sirf email; WhatsApp/SMS provider baad me (kharcha + DLT)
- [x] **F17. Sabse pehle kaunsa hissa** → Phase 0 (neenv), phir Phase 1 (owner, 20 Nov 2026)
- [ ] **F18. Accountant / front desk role** chahiye?
  - Sujhaya default liya (v1.27.0): alag role abhi nahi; Control access me kisi admin ko sirf fees de sakte hain
- [x] **F19. Homework:** → student photo/PDF jama kare, ya likh kar jawab de; teacher marks + feedback ya "dobara karo" (sujhaya default, owner ki 20 Nov 2026 wali ijaazat se; v1.20.0)
- [x] **F20. Course aur subject banana** → admin ko bhi milega; super admin F9 se rok sake; AGENTS.md ka niyam badlega (owner, 20 Nov 2026)
- [x] **F21. Ek student kai batch me** → Haan, alag jod-table (owner, 20 Nov 2026)

### 13.8 Saare faisle phase ke hisaab se (20 Nov 2026)

Har faisla us phase me hai jiska kaam shuru karne se **pehle** wo chahiye.
Yahi `PLAN_DECISIONS.html` me cards ke roop me hai.

| Phase | Faisle | Baaki |
|---|---|---|
| Shuruaat se pehle | F17 ✓ (F6 isme mil gaya) | 0 |
| 0 — Neenv | F10 ✓, F11 ✓, F12 ✓, F9 ✓, F20 ✓, F21 ✓ | 0 |
| 1 — Institute teacher | F1 ✓, F14, F5, F8 | 3 |
| 2 — LMS | F19 | 1 |
| 3 — Attendance | F16 (Phase 5 me bhi kaam aayega) | 1 |
| 4 — Exam badhao | — | 0 |
| 5 — Parent | — (F16 Phase 3 me) | 0 |
| 6 — Fees | F15, F18 | 2 |
| 7 — CRM | — | 0 |
| 8 — Video + Zoom | F2, F3 | 2 |
| 9 — Bahar ke teacher | F13, F7, F4 | 3 |

- [x] Phase 0 ke saare faisle ho gaye (20 Nov 2026) — ab Phase 0 ka detail plan

---

## 14. Phase 0 (Neenv) — detail plan (20 Nov 2026, owner ne maana)

Teen alag release, is kram me. Har ek ke baad live par upload ho sakta hai.

**Sabse zaroori niyam:** update ke baad site bilkul pehle jaisi dikhe aur chale.
Har naya hak default me **khula** rahega (aaj jaisa); admin/super admin khud band karenge.

### 14.1 Release 0.1 — Staff ka permission engine + admin ka "Control access" (v1.12.0) — bana, 20 Nov 2026

**Abhi kya hai:** staff ke hak sirf teen darwazon se tay hote hain (`Auth::require(AREA_QBANK / AREA_ADMIN / AREA_SUPER)`, `lib/Auth.php:31`), aur Control Panel (`lib/Features.php`) poori site ka switch hai. Kisi ek editor ka sirf "delete" band karna abhi sambhav nahi.

Schema — **migration 041** (manzoori chahiye):
- [x] `staff_permissions`: audience (`role:editor`, `role:admin`, `person:<staff id>`), perm_key, value (1/0), ends_at (sirf person ke liye), set_by, updated_at
- [x] `staff_audit`: kisne, kab, kya kiya, kis par, purana → naya, IP. Kabhi apne aap delete nahi (staff sign-ins jaisa). Aage fees, result publish, student hatana bhi isi me likhe jaayenge
- [x] `Migrator::MARKERS` me 041

Code:
- [x] `lib/StaffAccess.php` — ek hi jagah: hakon ki list (key, naam, group, kaun se pages), `can($key)`, `guard($key)`, `set()`, `ceiling()`
- [x] Kram: Control Panel band → sabke liye band → super admin ki admin par seema (F9) → admin ki editor par setting → vyakti ka override (aakhri tareekh tak). Super admin ke paas hamesha sab
- [x] Admin kisi ko wo hak nahi de sakta jo uske paas khud nahi (server par jaanch, sirf form me chhupana nahi)
- [x] Har staff page me `Auth::require()` ke baad `StaffAccess::guard('...')`; menu (`includes/header.php`) bhi isi se chhanta jaaye
- [x] Band hak wala page "not available" (Features jaisa), bell (`Notices`) me us hisse ki khabar bhi band

Pehli hakon ki list (sirf jo aaj bana hua hai; teacher wale Phase 1 me judenge):
- [x] **Question bank:** poora section dikhe · sawaal jodna/badalna · delete aur recycle bin · Word import · chapters/topics/levels · passages · question reports · publish · demo test · history se restore
- [x] **AI:** generator · checker/fixer · AI tools
- [x] **Notes:** notes upload · folders
- [x] **Admin ke hisse (super admin admin par seema lagaye):** students · users · guests · batches · attempts · reports · doubts · messages · announcements · patterns · group tests · plans/payments/coupons · posters · blog · course pages · student feature access · editors banana

Page:
- [x] `admin/control_access.php` — table: hak × (Editor, aur super admin ko Admin column bhi); neeche "ek vyakti ke liye" (editor/admin chuno, on/off, aakhri tareekh)
- [x] Super admin ke liye `staff_audit` padhne ka page (Staff sign-ins ke paas)
- [x] `lib/Help.php` me tip, AGENTS.md me naya hissa, CHANGELOG
- [x] Test: `tools/test_staff_access.php` (seema, override, aakhri tareekh, admin se zyada na de paana, har guarded page ka 404)

### 14.2 Release 0.2 — Academic reedh: batch ↔ student, course/subject admin ko (v1.13.0) — bana, 20 Nov 2026

**Abhi kya hai:** `batches` me sirf naam aur on/off (008); student ka ek hi `students.batch_id`; course aur subject sirf `super/` me.

Schema — **migration 042** (manzoori chahiye):
- [x] `batches` me naye khaane: course (`category`, courses ke naam jaisa), session (jaise "2026-27"), shuru aur khatam tareekh, description
- [x] Naya `student_batches` (student_id, batch_id, joined_at, left_at, added_by) — ek student kai batch me (F21)
- [x] Migration har student ka maujooda `batch_id` naye table me copy kare; `students.batch_id` "mukhya batch" ke roop me bana rahe, taaki purana code na toote
- [x] `batches` ko `Course::CATEGORY_TABLES` me jodna (course ka naam badle to batch bhi saath)
- [x] `Migrator::MARKERS` me 042

Code:
- [x] `lib/Batch.php` — batch aur uske students ka akela reader/writer
- [x] Jo cheezein batch se judi hain, ab "student ke kisi bhi batch" ko maanein: test ka batch (`Pattern::closedReason()`), announcements, group test invite, batch sheet, Notify, MyData (download/erase), StudentStats
- [x] `admin/batches.php`: course, session, tareekh, students jodna/hatana (ek-ek aur CSV se), purana batch archive
- [x] Student edit page par kai batch
- [x] **F20:** `super/courses.php` aur `super/subjects.php` admin ke liye khulen (StaffAccess hak "courses aur subjects", super admin rok sake); purane address naye par jaayein. AGENTS.md ka niyam badlega
- [x] Test: `tools/test_batches.php` (kai batch, copy wala migration, pattern ka batch check, erase)

### 14.3 Release 0.3 — Har role ka apna address (v1.14.0) — bana, 20 Nov 2026

Schema: **koi nahi.**

- [x] `.htaccess` me naye address purane folders par (andar hi, redirect nahi, taaki POST na toote):
  - `editor/...` → `qbank/`
  - `admin/qbank/...` → `qbank/`
  - `superadmin/...` → `super/`
  - `guest/...` aur `user/...` → `student/`
- [x] `url()` (`lib/Helpers.php:16`) andar kaun hai dekhkar address banaye: editor ka `qbank/` → `editor/`; admin ka `qbank/` → `admin/qbank/`; super admin ka `super/` → `superadmin/`; student pages guest → `guest/`, user → `user/`, institute student → `student/`
- [x] Galat ya purana address (jaise editor ne `qbank/questions.php` khola) → sahi address par 301, **sirf** GET aur sirf poore page ke liye (`Sec-Fetch-Dest: document`), taaki fetch/JSON/file downloads kabhi redirect na hon
- [x] Sign-in se pehle wale pages (login, sign-up, guest form, code) ka address nahi badlega — tab tak role pata nahi
- [x] Kabhi nahi chhuna: `pay/` (Razorpay/PayU me darj), `student/google_callback.php` (Google me darj), `sync/`, `cron/`, `r.php`, `unsubscribe.php`
- [x] `super/login.php` maintenance me khula — `SCRIPT_FILENAME` se jaancha jaata hai, isliye `/superadmin/login` bhi khula rahega (test se pakka)
- [x] Jo tests HTML me `qbank/...` jaise address dhoondhte hain, unhe theek karna
- [x] Test: `tools/test_role_urls.php` (har role ka address, purane address ka 301, POST ka na tootna, fetch ka redirect na hona, maintenance)

### 14.4 Phase 0 ke chhote faisle
- [x] **F22. Super admin ka address** → `/superadmin/admin/...` aur `/superadmin/qbank/...` bhi (owner, 20 Nov 2026)
- [x] **Manzoori:** migration 041 (staff_permissions, staff_audit) aur 042 (batches ke khaane, student_batches) — owner, 20 Nov 2026
- [x] **Manzoori:** release ka kram 0.1 → 0.2 → 0.3 — owner, 20 Nov 2026

**Phase 0 poora hua (20 Nov 2026): v1.12.0, v1.13.0, v1.14.0.**

---

## 15. Phase 1 (Institute teacher) — detail plan (20 Nov 2026, owner ne maana)

Do release, is kram me. Phase 0 ki neenv (Control access, batches, role ke address) par.

**Niyam jo pehle se tay hain:** teacher student ka mobile/email kabhi nahi dekhta (F8 sujhaav);
teacher sirf **apne** batch ke students tak (scope); naya role hai, isliye uske hak default me
"teacher ke liye sahi" honge — question bank band, padhane wale hisse khule.

### 15.1 Release 1.1 — Teacher ka account, profile, batch se jodna (v1.15.0) — bana, 20 Nov 2026

**Abhi kya hai:** `admin_users.role` me sirf editor, admin, superadmin (004). Batch ka koi teacher nahi.

Schema — **migration 043** (manzoori chahiye):
- [x] `admin_users.role` me naya `teacher` (ENUM badlega)
- [x] `admin_users.phone` (teacher ka apna mobile, staff ke liye) aur `admin_users.about` (ek line: subject, anubhav)
- [x] Naya `batch_teachers` (batch_id, admin_user_id, subject_id NULL, added_at, added_by) — kaun teacher kis batch me kaunsa subject padhata hai
- [x] `Migrator::MARKERS` me 043

Code:
- [x] **Teacher = staff account (F14):** `login.php` se sign-in; staff security apne aap — IP record, 5 galat par lock, email code, Staff sign-ins page, bell
- [x] Naya area `teacher/` (`AREA_TEACHER`, `Auth::require(AREA_TEACHER)`); address `/teacher/` (RoleUrl me teacher)
- [x] **Admin teacher banaye (owner):** `admin/staff.php` me role "Teacher", editor jaisa; `StaffLimit` me `staff_max_teachers` (client package)
- [x] **Control access me "Teachers" column:** naye hak —
  - [x] Apne batch ke students dekhna (default khula)
  - [x] Students ko apne batch me jodna/hatana (**F5**, default band — admin khole)
  - [x] Doubts hal karna (default khula)
  - [x] Attempts poori detail me (default khula)
  - [x] Question bank ke hisse (default band; admin khole to `/teacher/qbank/` se)
  - [x] Notes upload (default band)
- [x] `StaffAccess` me har role ke apne default (naya role pehle din se sahi rahe)
- [x] **Batch par teacher lagana:** batch ke Students page par "Teachers" hissa — teacher + subject chuno
- [x] **Teacher ka profile** `teacher/profile.php`: naam, mobile, ek line, password badalna; batch aur subject (sirf dekhna)
- [x] Super admin ke Staff activity me: teacher banana, batch me lagana
- [x] Help tips, AGENTS.md (editor wala niyam: student data `teacher/` me, scope ke saath), CHANGELOG
- [x] Test: `tools/test_teachers.php`

### 15.2 Release 1.2 — Teacher panel: batches, students, attempts, doubts (v1.16.0) — bana, 20 Nov 2026

Schema — **migration 044** (manzoori chahiye):
- [x] `doubts.replied_by_id` (kisne hal kiya, id se; abhi sirf naam ka text hai)

Pages (`teacher/`):
- [x] **Dashboard:** mere batch (students ki ginti), mere batch ke khule doubts, haal ke attempts
- [x] **Mera batch:** students — naam, roll number, tests, average, aakhri test; mobile/email kabhi nahi (F8)
- [x] **Student ki progress:** uske tests, chapter-wise kamzori, samay ke saath marks (sirf apne batch ka student)
- [x] **Attempt poori detail me (Sec 10):** har sawaal — jawab, sahi/galat/chhoda, marks, samay, confidence, mistake type; tab switches; shuru/khatam. Sirf band ho chuke paper (niyam 1: chalte test ka jawab kabhi nahi)
- [x] **Batch report:** chapter-wise kamzori, sabse zyada galat hue sawaal, average; CSV (hak ho to)
- [x] **Doubts:** apne batch ke students ke doubts (subject mile to wahi), jawab dena
- [x] **Students jodna/hatana** apne batch me (sirf hak ho to; sirf institute students)

Doubts ka naam (Sec 9.5):
- [x] Jawab dene wale ka id record (`replied_by_id`), naam admin ke Doubts page par
- [x] **Bug theek:** reply wale email me student ko teacher ka naam jaata hai (`lib/Notify.php:407`) — ab "Your teacher replied", naam nahi
- [x] Admin Doubts page par teacher-wise ginti: kitne hal kiye, average kitni der me

Baaki:
- [x] Teacher ki bell: naya doubt, apne student ka naya attempt
- [x] Har page par scope ki jaanch server par (doosre batch ke student ka id daalne par "not found")
- [x] Test: `tools/test_teacher_panel.php`

### 15.3 Phase 1 ke faisle
- [x] **F14:** teacher staff account ho (sujhaav: haan) — upar isi par bana hai — owner ne maana
- [x] **F5:** students jodne ka hak — sujhaav: sirf teacher ko, Control access se, default band; editor ko kabhi nahi — owner ne maana
- [x] **F8:** teacher ko naam, roll number, batch aur marks; mobile/email nahi (sujhaav) — owner ne maana
- [x] **Manzoori:** migration 043 aur 044 — owner, 20 Nov 2026
- [x] **Manzoori:** kram 1.1 → 1.2 — owner, 20 Nov 2026

**Phase 1 poora hua (20 Nov 2026): v1.15.0, v1.16.0.**

---

## 16. Institute teacher — poora roop (owner, 20 Nov 2026)

Aadhaar: owner ki file `institute_teacher_role.md` (16 hisse). Owner ke faisle neeche.
**Build tabhi shuru hoga jab owner kahega.** Har hisse se pehle chhota plan, schema ki manzoori, phir build.

### 16.1 Owner ke faisle
- [x] **F23. Branches:** banenge. Control **super admin** ke paas. Ek branch wale institute par bhi chale (tab dikhe hi nahi), kai branch wale par bhi
- [x] **F24. Punch ki location:** GPS
- [x] **F25. Teacher ke likhe sawaal:** alag pool me (main bank me nahi)
- [x] **F26. Content approval:** teacher ka content admin ya editor approve karega, tab students ko dikhega
- [x] **F27. Subjective sawaal:** banenge
- [x] **F28. Leave / substitute:** banenge

### 16.2 Build ke waqt dhyan (mere sujhaav)

**F23 Branches** — bana, v1.17.0 (20 Nov 2026). Fees aur attendance aane par unme bhi branch judegi.
- [x] Control Panel me "Branches" switch (super admin), default band — ek branch wala institute pehle jaisa dikhe, koi "branch" shabd nahi
- [x] Super admin branch banaye: naam, pata, aur **location + radius** (F24 ke GPS punch ke liye)
- [x] Batch, student, teacher, admin — har ek kisi branch me (ya "sab branch")
- [x] Admin ko ek ya kai branch tak seemit kar sakein (super admin); teacher ka daayra uski branch ke batch
- [x] Students, batches, attempts, doubts me branch (list, filter, daayra)
- [ ] Reports, users, guests, plans jaise pages abhi branch me farq nahi karte: seemit admin ke liye band (BRANCH_BLIND); inhe branch-aware banana baad me; fees aur attendance shuru se branch ke saath
- [x] Ye **neenv** hai — baaki teacher kaam se pehle banna chahiye, warna har table baad me badalni padegi

**F24 GPS punch** (DPDP ka dhyan)
- [x] (v1.22.0) Location **sirf Punch In/Out ke pal**, lagatar kabhi nahi; browser khud permission maangta hai (live HTTPS par chalega)
- [x] (v1.22.0) Branch ki location + radius se jaancha jaaye: andar to "OK", bahar to "Bahar se punch" likh kar admin ko dikhe (seedha mana nahi — GPS kabhi galat bhi hota hai)
- [x] (v1.22.0) Teacher location na de to punch "bina location" darj ho aur admin ko dikhe — sujhaya default liya: darj karein, flag ke saath
- [x] (v1.22.0, punch page par) Staff ke liye privacy notice: kya, kyun (sirf attendance), kitne din rakhenge; Privacy Policy me staff ka hissa
- [x] (v1.22.0) Rakhne ki muddat 12 mahine (`Privacy::PUNCH_LOCATION_MONTHS`) — `Retention` location mita deta hai, punch rehta hai
- [x] (v1.22.0) Timestamp aur location kabhi badle nahi; sudhaar sirf request se, admin ki haan se, purana record bana rahe

**F25 Teacher ka sawaal pool**
- [x] (v1.24.0) Alag table `teacher_questions` (main bank nahi) — teacher ke apne tests me hi chalein. Test bhejne par us paper ki ek jammi hui copy `questions` me rehti hai (`source` teacher, `is_active` 0) taaki test screen, marking, result, doubts sab wahi chalein; bank ki list, ginti, publish, AI checker/generator `Question::bankSql()` se use nahi dekhte (sujhaya default)
- [x] (v1.24.0) Practice, mock, daily set, retry, notebook practice aur doosre teachers me kabhi nahi (copy `is_active` 0; retry mana)
- [x] (v1.24.0) Wahi editor (KaTeX preview, sawaal aur hal ki picture, options, "choices figure me") — single, multiple, numerical. Passage, har option ki alag picture aur text ke beech picture abhi nahi (baad me)
- [ ] Baad me vikalp: editor/admin kisi achhe sawaal ko main bank me "le" sake (copy, verify karke)
- [x] (v1.24.0) Teacher hatne par sawaal mitein nahi (niyam C), institute ke rahein; pool se sawaal mitane par bheje gaye paper ki copy bani rehti hai

**F26 Content approval** — bana, v1.19.0 (20 Nov 2026)
- [x] Teacher ka upload "Review me" rahe; admin **ya editor** approve/reject kare (reject par wajah)
- [x] Editor sirf content dekhta hai, student ka data nahi — niyam bana rehta hai
- [x] Vikalp: bharosemand teacher ko "seedha publish" ka hak (Control access)
- [x] Bell me "review ke liye content"; approve/reject ka record Staff activity me

**F27 Subjective sawaal** (sabse bada kaam)
- [x] (v1.25.0) Naya prakaar "Written answer": jawab likhkar ya **kaagaz ki photo** se (phone me hi 1600px JPEG banakar, 3 tak)
- [x] (v1.25.0) Marking haath se: teacher (ya admin) marks aur feedback deta hai (Check written answers); tab tak jawab `pending`
- [x] (v1.25.0) Sirf class tests me (teacher ka pool); practice, mock, group aur daily me nahi. Aise paper sirf Modern screen par (sujhaya default)
- [x] (v1.25.0) Result publish tabhi jab har likhit jawab ke marks ho jaayein; rank uske baad
- [x] (v1.25.0) `Scorer` me naya rasta (`PENDING`, `manual()`); MCQ ki marking bilkul nahi badli
- [x] (v1.25.0) Photos ki jagah: 3 photo/jawab, 6 MB tak aate hain (phone par chhoti hokar ~200-400 KB), `uploads/answers/` deny-all; account mitane par photo aur likha jawab mit jaata hai

**F28 Leave / substitute**
- [x] (v1.23.0) Teacher leave maange (tareekh, kaaran, prakaar, aadha din); admin haan/na kare (na ke saath wajah)
- [x] (v1.23.0) Us din ki classes ke liye substitute: admin har class par substitute lagaye (`class_sessions.cover_id`) ya class cancel kare; poore batch ke liye tareekh tak lagana pehle se hai (`batch_teachers` shuru/khatam tareekh, v1.18.0)
- [x] (v1.23.0) Leave ka itihaas, aur monthly report (My hours, admin ki sheet) me chhuti ke din
- [x] Timetable (Phase 2) ke baad bana

### 16.3 Sujhaya kram (owner kahe tab)

| # | Kya | Kyun is jagah |
|---|---|---|
| 1 | ✅ (v1.17.0) **Branches (F23)** | Neenv — har table aur report par asar |
| 2 | ✅ (v1.18.0) Phase 1.3: teacher profile extras, batch par shuru/khatam tareekh, apne subject ki report, student feedback, "dhyan dena hai" list, batch announcement | Chhota, turant kaam ka |
| 3 | ✅ (2.1 v1.19.0: material + approval; 2.2 v1.20.0 homework; 2.3 v1.21.0 timetable, live link, syllabus, class taught/cancelled) Phase 2: notes/DPP/worksheet/homework + **approval (F26)**, timetable, live class link, syllabus progress | Teacher ka roz ka kaam |
| 4 | ✅ (v1.22.0) Phase 3: class session — **GPS punch (F24)** + students ki haazri, sudhaar request, teaching hours | Timetable par tika |
| 5 | ✅ (v1.23.0) **Leave / substitute (F28)** | Timetable aur punch par tika |
| 6 | ✅ (v1.24.0) Phase 4: teacher ka test builder, **alag pool (F25)**, batch ko test, test-wise result | |
| 7 | ✅ (v1.25.0) **Subjective (F27)** | Test builder ke baad; sabse bada |
| 8 | ✅ Phase 5 parent (v1.26.0), Phase 6 fees (v1.27.0, offline), Phase 7 CRM (v1.28.0), Phase 8 video/Zoom/SMS (v1.29.0, switch band; owner ke accounts baaki) | Pehle ke kram jaise |

- [x] **Owner ne manzoori di (20 Nov 2026, 09:25):** saare 8 hisse is kram me, bina dobara pooche, aaj 10:01 se shuru. Plan aur schema ki manzoori isi me shamil; AGENTS.md ke baaki niyam waise hi. Pehla kadam: Branches

---

## 18. Phase 4 (baaki) — offline marks, paper builder, report card (owner ne maana, 21 Nov 2026)

Owner ki haan: plan aur migration 058, 059, 060, isi kram me; chhote faisle sujhaye default (offline marks teacher aur admin dono, paper builder me teacher bank se le sake par passage nahi, report card me abhi grade nahi).

### 18.1 Release 1.30.0 — Offline test ke marks (migration 058) — bana, 21 Nov 2026
- [x] `offline_tests`, `offline_marks`; `lib/OfflineTest.php` akela reader/writer
- [x] Teacher apne batch ke liye test banaye; admin apni branch ke kisi bhi batch ke liye
- [x] Ek sheet par marks, absent, remark; galat value par poori sheet mana; CSV/spreadsheet list (galat line par kuch save nahi)
- [x] Publish se pehle student/parent ko kuch nahi; publish ek baar, `staff_audit` me; baad ka sudhaar bhi log
- [x] Student ka "Test marks" page (marks, rank, class average, remark); parent dashboard; teacher ke student page par
- [x] Teacher ki bell: publish karne layak marks; Control Panel feature `offline_tests`; hak `teach.offline`, `academic.offline`
- [x] Download me marks; account mitane par marks rahen, remark mite; Privacy `2026-11-21.6`
- [x] Test: `tools/test_offline_tests.php`

### 18.2 Release 1.31.0 — Paper builder + print/PDF (migration 059) — bana, 21 Nov 2026
- [x] `print_papers`, `print_paper_items` (naam `papers` nahi: `teacher/papers.php` pehle se students ke papers ka page hai); `lib/PrintPaper.php` akela reader/writer
- [x] Bank se random (chapter, kind, level, kitne) aur haath se chun kar; teacher ke apne pool se; passage, chhupe, class test ki copy aur aane wale group test ke jame sawaal kabhi nahi
- [x] Print page: A4 do column, KaTeX, figures, naam aur logo, samay, poore marks, instructions, naam ki line; section ka heading apne sawaalon ke saath
- [x] Set B (sawaal aur options aage-peeche, hamesha ek jaisa; figure wale options kabhi nahi); uski answer key; solutions ka page
- [x] Editor/admin (`qbank/`, hak `bank.papers`) aur teacher (`teacher/`, hak `teach.papers`); admin sabke paper dekh/print kar sake, badal nahi
- [x] Asli bank ke sawaalon se Chrome ka PDF bana kar dekha; Control Panel feature `paper_builder`
- [x] Test: `tools/test_print_papers.php`
- [ ] Baad me: passage wale sawaal; teacher users (Phase 9) ke liye maheene ki seema aur PDF par chhupa naam

### 18.3 Release 1.32.0 — Report card (migration 060) — bana, 21 Nov 2026
- [x] `report_terms`, `report_remarks`; `lib/ReportCard.php` akela reader/writer; card kabhi save nahi, padhte waqt joda jaata hai
- [x] Card me: term ke published class tests aur offline tests (subject-wise aur kul pratishat, absent/not sat dikhte hain par ginte nahi), batch me rank, haazri, homework
- [x] Admin term banaye aur publish kare (ek baar, `staff_audit`); teacher apne batch ke cards par remark likhe
- [x] Student aur parent publish ke baad apna card dekhen aur print karen (A4, naam, logo, signature ki jagah); staff ek ya poore batch ke card print kare
- [x] Download me remark; account mitane par remark mite; Privacy `2026-11-21.7`; Control Panel feature `report_cards`
- [x] Test: `tools/test_report_cards.php`
- [ ] Baad me: grade (A/B/C) ke niyam owner de to; batch chhod chuke student ka purana card

**Phase 4 ka baaki (offline marks, paper builder, report card) poora hua: v1.30.0, v1.31.0, v1.32.0.**

### 18.4 Phase 4 ka aakhri hissa — owner ki haan (21 Nov 2026)
- [x] Kram: 1.33.0 topic mapping (migration 061), phir 1.34.0 question verification (migration 062); dono migration ki manzoori
- [x] AI se topic sujhana: haan (sirf sujhav; editor Save dabaye tab lage)
- [x] "Only verified questions in papers" setting default **band**

### 18.5 Release 1.33.0 — Sawaal par topic (migration 061) — bana, 21 Nov 2026
- [x] `questions.topic_id` (aur `questions_trash`); `Question::save()` topic tabhi likhe jab bheja gaya ho, apne chapter ka hi; chapter badle to hat jaaye
- [x] Editor me topic (chapter ke hisaab se); Questions list me topic filter, "No topic yet", har row me topic, bulk "Set the topic"; move par topic hate
- [x] Naya page Tag topics: 20-20 sawaal, "Suggest with AI" sirf choices bhare (galat topic ya bina pooche sawaal chhode jaayen)
- [x] Result page "By topic", teacher ki batch report "Weakest topics"; AI draft approve par topic saath
- [x] Live par publish: topic naam se (bina topic wale sawaalon ka hash nahi badla); live naam se dhoondhe ya banaye
- [x] Test: `tools/test_question_topics.php`; `test_aigen_types` me approve ka topic

### 18.6 Release 1.34.0 — Sawaal ki jaanch, maker-checker (migration 062) — bana, 21 Nov 2026
- [x] `edited_by`, `verified_at`, `verified_by`, `verify_note` (aur `questions_trash`); `edited_by` isliye joda ki pehle sawaal par likhne wale ka naam hi nahi tha
- [x] Hak `bank.verify`; page Check questions: ek-ek sawaal, key aur solution ke saath; Verified / note ke saath Send back / Skip
- [x] Jisne aakhri baar badla wo khud verify na kare; content badle (editor, import, publish, AI fixer, restore) to verification aur note hatein; level/chapter/topic/chhupana se nahi
- [x] List me Checked filter aur Verified/Sent back pill; editor me note ka banner; likhne wale ki bell
- [x] Setting "Only checked questions in papers" (admin Settings, default band): practice, mock, group, class test ka bank aur papers to print
- [x] Test: `tools/test_question_verification.php`

**Phase 4 poora hua (21 Nov 2026): v1.30.0 se v1.34.0.**

---

## 19. Phase 9 — bahar ke teacher (owner ne maana, 21 Nov 2026)

### 19.1 Owner ke faisle
- [x] **F13:** teacher user sirf khareede (paper builder aur content); apne students app par nahi chalayega
- [x] **F7:** ek email se teacher user aur student dono account, alag sign-in
- [x] **F4:** bechne wale chapters owner khud chunega (har chapter par switch, default band)
- [x] Manzoori: teen release 1.35.0 → 1.36.0 → 1.37.0, migration 063, 064, 065

### 19.2 Release 1.35.0 — Teacher user ka account (migration 063) — bana, 21 Nov 2026
- [x] `tutors`; `lib/Tutor.php` akela reader/writer; naya darwaza `tutor/` (staff nahi)
- [x] Email code se sign-in/sign-up ek hi page par, CAPTCHA, Privacy/Terms ki manzoori; usi email ka student account alag
- [x] Profile (naam, institute, mobile, kya padhate hain, logo); data download aur account delete
- [x] Super admin: Teacher users page, note ke saath band / dobara chalu (staff log me)
- [x] Control Panel feature `tutors` (default band); Privacy `2026-11-21.8`
- [x] Test: `tools/test_tutors.php`
- [ ] Baad me: teachers ke liye Google sign-in; sign-in page ka baayan panel teachers ki baaton ke saath

### 19.3 Release 1.36.0 — Bechne layak bank aur paper builder (migration 064) — bana, 21 Nov 2026
- [x] `chapters.tutor_open` (default band); super admin Teacher users page par chapters chune (log me)
- [x] Ek hi paper engine, `print_papers.owner_kind` staff/tutor; staff aur teacher user ek doosre ke papers kabhi nahi dekhte
- [x] Access: super admin har teacher ko "kab tak" + maheene ke papers + ek paper ke sawaal de (apne ya site ke); 1.37 me khareed yahi tareekh badhayegi (sujhaya default)
- [x] Teacher user ke pages: My papers, builder (random/haath se, section, marks), print, Set B, answer key; aane wale group test ke sawaal chhupe
- [x] PDF par teacher ka institute aur logo; neeche "Licensed to naam (email)" line
- [x] Access khatam: naye paper aur sawaal band, bane papers print hote rahen; account delete par papers bhi
- [x] 1.35.0 aur 1.36.0 ek saath commit (1.36 ka kaam 1.35 ke suite ke dauraan shuru hua aur files mil gayi)
- [x] Test: `tools/test_tutor_papers.php`

### 19.4 Release 1.37.0 — Teacher products, pricing, payment (migration 065) — bana, 21 Nov 2026
- [x] Product: daam, din, maheene ke papers, ek paper ke sawaal, chune chapters (koi nahi = saare khule); super admin ka page `super/tutor_products.php` (log me); bika hua product delete nahi, sirf sale se hatega
- [x] Kai product ek saath: papers jud jaate hain, sawaal sabse bade wale ke, chapters sabke; wahi product dobara = pehle wale ke khatam hone ke agle din se
- [x] Razorpay/PayU wahi jo students ke plans ke liye; product sirf gateway ke signature aur sahi rakam par shuru; receipt email
- [x] Super admin haath se product de (wajah ke saath) ya aaj khatam kare (log me); apna diya access aur seemaayein pehle jaisi chalti hain, apni seema jeetti hai
- [x] Teachers ka paisa Revenue, admin ke Payments aur admin ki ghanti me nahi; super admin ke products page par alag
- [x] Terms me "Teacher accounts" (papers apne students ke liye, sawaal bechna mana); Privacy me khareed (`Privacy::VERSION` 2026-11-21.9)
- [ ] Baad me: products par offer code; product me notes (teacher user ke liye notes reader chahiye)
- [x] Test: `tools/test_tutor_products.php` (mock ke saath)

---

## 17. Pehle se khule kaam (is plan se alag)

- [ ] Live par 1.11.0 upload, `pn_db_update.php` se migration 040, phir file delete
- [ ] Hostinger par backup cron (`cron/backup.php`, din me ek baar)
- [ ] `csrf_check()` ka 419 → 403 (Apache 419 ko 500 bana deta hai) — owner ki haan baaki
- [ ] Class cancel hone par batch ke students ko email/notice apne aap (abhi timetable aur dashboard par dikhta hai) — baad me
- [ ] Class test: naya test bhejne par students ko email (abhi Class tests page aur menu ki ginti); teacher ka galat answer key publish se pehle theek karke dobara marking; section-wise time — baad me
- [ ] Teacher ka achha sawaal editor/admin main bank me "le" sake (copy, jaanch kar) — F25 ka vikalp, baad me
- [ ] Homework ki photo phone me hi chhoti karke upload (abhi 10 MB tak seedha jaati hai) — Hostinger ki jagah bachane ke liye, baad me
- [x] Privacy Policy me homework, teacher ke notes aur haazri likhi (v1.22.0, `Privacy::VERSION` 2026-11-20; har account agle sign-in par dobara agree karega). Staff ka GPS notice punch page par
