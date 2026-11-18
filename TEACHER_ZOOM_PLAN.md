# Teacher panel, Zoom, Study library — plan aur checkpoints

Shuru kiya: 18 Nov 2026. Abhi tak koi code nahi likha gaya.
Har checkpoint `- [ ]` hai. Kaam poora hone par `- [x]` karna hai.
Aage ke naye checkpoints isi file me sahi jagah jodte jaana hai.

**Kaam ka tareeka (har phase par):**
pehle us phase ka chhota plan → owner ki haan → migration ki manzoori →
build → test → commit + push → upload list.

---

## 0. Owner ke faisle (inke bina build shuru nahi hoga)

- [ ] **F1. Teacher kaun hain?** Bahar ke teachers jo khareedenge (B2B), apne institute ke teachers, ya dono
- [ ] **F2. Video host:** Bunny Stream (sasta) ya VdoCipher (asli DRM). Account owner banayega. Daam unki site se dekhkar batana hai
- [ ] **F3. Zoom plan:** Pro ya upar hai ya nahi (cloud recording ke bina auto-import nahi ho sakta)
- [ ] **F4. Bank ke adhikaar:** kaunse chapters ka content puri tarah apna hai, jo teachers ko bech sakte hain
- [ ] **F5. Students ko class me assign kaun kare:** sirf admin/super admin (sujhaav), ya editor bhi (tab AGENTS.md ka niyam badalna padega)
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

### 3.1 Teacher account
- [ ] Alag tarah ka account: naya table, naya area `teacher/`, apna sign-in, apna panel
- [ ] Student panel aur staff (admin) panel dono se alag
- [ ] Teacher student ka data kabhi nahi dekhega
- [ ] Teacher ka sign-in bhi staff ki tarah record ho (IP, lock) — tay karna hai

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

(Owner aur checkpoints dega; yahan ya sahi section me jodna hai.)

---

## 9. Pehle se khule kaam (is plan se alag)

- [ ] Live par 1.11.0 upload, `pn_db_update.php` se migration 040, phir file delete
- [ ] Hostinger par backup cron (`cron/backup.php`, din me ek baar)
- [ ] `csrf_check()` ka 419 → 403 (Apache 419 ko 500 bana deta hai) — owner ki haan baaki
