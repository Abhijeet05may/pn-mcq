# Teacher panel, Zoom, Study library — plan aur checkpoints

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
- [ ] **F5. Students ko class me assign kaun kare:** owner ka jawab: admin tay karega, "Control access" page se (Sec 9). Baaki faisla: ye hak editor ko bhi diya ja sake ya sirf institute teacher ko (sujhaav: sirf institute teacher, editor content tak) — Sec 9.6 dekho
- [ ] **F7. Teacher user aur student ek hi email se?** Ek email se teacher account aur student account dono ban sakein, ya nahi (sujhaav: alag sign-in, alag account; ek email dono me chal sakta hai)
- [ ] **F8. Institute teacher ko student ka kitna data dikhe?** Sujhaav: naam, roll number, class aur marks; mobile/email kabhi nahi
- [ ] **F9. Admin ki apni seema:** super admin admin ka bhi koi feature band kar sake ya nahi (sujhaav: haan — admin sirf wahi de sake jo uske paas khud hai)
- [ ] **F6. Shuruaat kahan se:** Phase A (sujhaav) ya pehle teacher wala hissa (D/E)

---

## 1. Badi baatein jo poore plan ko tay karti hain

### 1.1 Video Hostinger par nahi rahega
- [ ] Video ek bahar ke **video host** par rahe; app sirf ijazat tay kare aur player dikhaye
- [ ] Wajah likhi rahe: 1 ghante ki recording 300 MB–1 GB, mahine me 20–60 GB; shared hosting ki bandwidth/speed; PHP upload limit aur timeout

### 1.2 "Download na ho sake" — jo sambhav hai
- [ ] Video ka seedha link kabhi na mile, sirf kuch der chalne wale **signed link**
- [ ] Player me download ka button na ho
- [ ] Video par student ka naam aur mobile ka chalta hua **watermark** (notes jaisa)
- [ ] DRM (VdoCipher chuna to) — screen recording ko mushkil banata hai
- [ ] Owner ko saaf bataya ja chuka hai: screen recording ko 100% rokna sambhav nahi

### 1.3 Zoom — shartein
- [ ] Zoom ka paid plan (Pro ya upar), **cloud recording** ke saath
- [ ] Zoom me "Server-to-Server OAuth app" banana
- [ ] Class khatam → Zoom webhook (`recording.completed`) hamari site par
- [ ] Hamari site video host ko bole "Zoom se khud utha lo" — video hamare server se kabhi nahi guzrega
- [ ] Har webhook ka signature jaancha jaaye (payment webhook ki tarah)

### 1.4 Teachers ko bechne se pehle do khatre
- [ ] **Copyright:** teacher ko sirf wahi chapters dikhen jo owner khud chune (doosre publishers ki DPP se aaye sawaal nahi)
- [ ] **Mock test ki chori:** jo sawaal kisi aane wale ya chal rahe mock/group test me hain, wo teacher bank se apne aap chhupe rahein

---

## 2. Feature 1 — Zoom integration

- [ ] Super admin page par Zoom ki keys (encrypted, AI keys ki tarah, `Secret`; credentials file wali key jeete)
- [ ] Timetable me class jodte hi Zoom meeting apne aap bane
- [ ] Students ko class ke saath join link dikhe
- [ ] Recording khatam hone par video host par jaaye aur us class se apne aap jud jaaye
- [ ] Students ko "Recorded lecture" me dikhe (access page ke hisaab se)
- [ ] Webhook signature check + ek recording ek hi baar jude (dobara aaye webhook se duplicate na bane)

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
18 Nov 2026 wale Sec 9, 10 aur 11 me hain; 20 Nov 2026 wala Sec 12 me.)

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
- [ ] Daily class work (homework)
- [ ] DPP
- [ ] Syllabus
- [ ] Timetable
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
- [ ] **F11. Admin jab question bank khole** to address `/admin/qbank/...` ho (sujhaav: haan, kyunki editor ka address ab `/editor/` hai) — owner pakka kare
- [ ] **F12. Teacher user aur institute teacher:** sujhaav: dono ek hi `/teacher/` me, farq sirf unke hak me (Sec 9 ka Control access aur products) — owner pakka kare

---

## 13. Pehle se khule kaam (is plan se alag)

- [ ] Live par 1.11.0 upload, `pn_db_update.php` se migration 040, phir file delete
- [ ] Hostinger par backup cron (`cron/backup.php`, din me ek baar)
- [ ] `csrf_check()` ka 419 → 403 (Apache 419 ko 500 bana deta hai) — owner ki haan baaki
