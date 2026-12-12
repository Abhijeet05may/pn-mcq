<?php
/**
 * The words of the super admin's Access guide (super/access_guide.php), in
 * Hinglish ('hi', the owner's request of 4 Dec 2026) and English ('en').
 *
 * Data only. Names, groups, pages and today's values come from the code
 * (StaffAccess, Features, Access), so only the explanation lives here:
 *   perms    StaffAccess::PERMS key   => [what it opens, what "off" does]
 *   features Features::LIST key       => [what it is,   what "off" does]
 *   access   Access::FEATURES key     => [what it gives, how its value reads]
 * tools/test_access_guide.php fails on a key missing here, or left here
 * after the code dropped it, in either language. Change a part, change its
 * words here.
 */

return [

    // ---- the page's own words ------------------------------------------------------
    'ui' => [
        'hi' => [
            'title'      => 'Access guide',
            'lead'       => 'Control access, Control Panel aur Feature access ka har ek switch kya karta hai, band karne par kya hota hai, aur abhi kya laga hai. Yeh page sirf samjhata hai, kuch badalta nahi.',
            'search'     => 'Dhoondhiye: naam, key ya kaam (jaise lecture, notes, fees)',
            'none_found' => 'Is shabd se kuch nahi mila.',
            'toc'        => 'Is page par',
            'how'        => 'Yeh sab kaise kaam karta hai',
            'perms'      => 'Control access: staff kya khol sakta hai',
            'perms_lead' => 'Page: Settings > Staff > Control access. Super admin ko yahan ek "Admins" column zyada dikhta hai; admin ko sirf Editors aur Teachers.',
            'features'   => 'Control Panel: poori site ke features',
            'features_lead' => 'Page: Super admin > Control Panel. Yahan band = sabke liye band (students, admins, staff). Sirf super admin us feature ke pages khol sakta hai, taiyaari ke liye.',
            'access'     => 'Feature access: students ko kya milta hai',
            'access_lead' => 'Page: Settings > Feature access. Guest, free user, institute student aur har plan ke liye alag value. Khaali = koi seema nahi, 0 = nahi milta.',
            'what'       => 'Kya karta hai',
            'off'        => 'Band karne par',
            'tip'        => 'Value kaise padhein',
            'who_holds'  => 'Kisko mil sakta hai',
            'now'        => 'Abhi',
            'needs'      => 'Pehle yeh chahiye',
            'feature'    => 'Control Panel feature',
            'pages'      => 'Pages',
            'parts'      => 'Control access ke parts',
            'access_vals' => 'Feature access ki value',
            'who'        => 'Kiske liye',
            'admins'     => 'Admins',
            'editors'    => 'Editors',
            'teachers'   => 'Teachers',
            'on'         => 'On',
            'off_short'  => 'Off',
            'cannot'     => 'nahi mil sakta',
            'feat_off'   => 'Control Panel me band, isliye sabke liye band',
            'admin_off'  => 'Admins ke liye tab tak band jab tak super admin khud na khole.',
            'whole'      => 'Poore institute ka part: kisi branch tak seemit admin ke liye band, jab tak super admin us admin ko alag se na de.',
            'no_limit'   => 'Koi seema nahi',
            'yes'        => 'Haan',
            'no'         => 'Nahi',
            'edit_perms' => 'Control access kholein',
            'edit_features' => 'Control Panel kholein',
            'edit_access' => 'Feature access kholein',
            'audience'   => 'Kaun',
            'guest'      => 'Guest',
            'user'       => 'Free user',
            'student'    => 'Institute student',
            'plan'       => 'Plan',
            'plan_off'   => '(sale par nahi)',
            'number'     => 'Ginti',
            'bool'       => 'Haan / Nahi',
            'print'      => 'Print',
        ],
        'en' => [
            'title'      => 'Access guide',
            'lead'       => 'What every switch of Control access, the Control Panel and Feature access does, what switching it off does, and how each is set today. This page only explains; it changes nothing.',
            'search'     => 'Search: a name, a key or a task (lecture, notes, fees)',
            'none_found' => 'Nothing matches that.',
            'toc'        => 'On this page',
            'how'        => 'How it all works',
            'perms'      => 'Control access: what staff may open',
            'perms_lead' => 'Page: Settings > Staff > Control access. The super admin sees one more column there, Admins; an admin sees Editors and Teachers only.',
            'features'   => 'Control Panel: features of the whole site',
            'features_lead' => 'Page: Super admin > Control Panel. Off here is off for everyone (students, admins, staff). Only the super admin still opens its pages, to prepare them.',
            'access'     => 'Feature access: what students get',
            'access_lead' => 'Page: Settings > Feature access. A value for guests, free users, institute students and each plan. Empty means no limit, 0 means none.',
            'what'       => 'What it does',
            'off'        => 'Switched off',
            'tip'        => 'How to read the value',
            'who_holds'  => 'Who may hold it',
            'now'        => 'Now',
            'needs'      => 'Needs first',
            'feature'    => 'Control Panel feature',
            'pages'      => 'Pages',
            'parts'      => 'Control access parts',
            'access_vals' => 'Feature access value',
            'who'        => 'For',
            'admins'     => 'Admins',
            'editors'    => 'Editors',
            'teachers'   => 'Teachers',
            'on'         => 'On',
            'off_short'  => 'Off',
            'cannot'     => 'cannot hold',
            'feat_off'   => 'Off in the Control Panel, so off for everyone',
            'admin_off'  => 'Shut for admins until the super admin opens it.',
            'whole'      => 'Belongs to the whole institute: locked for an admin kept to some branches, unless the super admin gives that admin their own value.',
            'no_limit'   => 'No limit',
            'yes'        => 'Yes',
            'no'         => 'No',
            'edit_perms' => 'Open Control access',
            'edit_features' => 'Open the Control Panel',
            'edit_access' => 'Open Feature access',
            'audience'   => 'Who',
            'guest'      => 'Guest',
            'user'       => 'Free user',
            'student'    => 'Institute student',
            'plan'       => 'Plan',
            'plan_off'   => '(not on sale)',
            'number'     => 'Number',
            'bool'       => 'Yes / No',
            'print'      => 'Print',
        ],
    ],

    // ---- how it works: [heading, [paragraphs]] ------------------------------------
    'how' => [
        'hi' => [
            ['Teen taale, upar se neeche', [
                '1. Control Panel (sirf super admin): koi feature yahan band kiya to woh poori site se gayab: menu, pages, emails, sab. Neeche ka koi switch use wapas on nahi kar sakta.',
                '2. Control access: super admin "Admins" column set karta hai. Wahi editors ke liye chhat (ceiling) bhi hai: jo admins ke paas nahi, woh admin editors ko nahi de sakta. Admin "Editors" aur "Teachers" column set karta hai.',
                '3. Ek vyakti ki apni value (Control access ke neeche "One person"): kisi ek editor, teacher ya admin ko uske role se alag value, chahein to ek taareekh tak. Phir bhi chhat ke neeche hi.',
                'Har kadam sirf band kar sakta hai, upar wale ka band khol nahi sakta. Super admin par koi taala nahi lagta.',
            ]],
            ['Shuru me kya khula hota hai', [
                'Admins aur editors ke liye: jab tak kisi ne kuch save nahi kiya, sab khula hai (purani site jaisi chalti rahe). Sirf "Salaries" admins ke liye band rehta hai jab tak super admin na khole.',
                'Teachers ke liye: padhane ke parts khule, question bank aur notes band. Teacher ke apne parts (Teaching group) par admin ki chhat nahi hoti; baaki parts (jaise bank) admins ki chhat ke neeche.',
            ]],
            ['Kuch parts doosre par tike hain', [
                'Jaise "Add and edit questions" ke liye pehle "Question bank" chahiye. Upar wala band to neeche wala bhi apne aap band, chahe uska switch on dikhe. Har part ke saath "Pehle yeh chahiye" likha hai.',
                'Kuch parts ek Control Panel feature par tike hain (jaise "Recorded lectures" part Control Panel ke "Recorded lectures" par). Feature band to part bhi sabke liye band.',
            ]],
            ['Students ke liye: Feature access', [
                'Ek student ki value is kram se padhi jaati hai: pehle us student ki apni value (agar admin ne di), phir uske chalu plan ki (sirf user ke liye, aur sirf us course ke test me jo plan me hai), phir uske type ki (guest, free user ya institute student).',
                'Institute student par plan kabhi lagu nahi hota; use plan ki zaroorat nahi. User (jisne khud account banaya) ko free limits milti hain jab tak plan na khareede.',
                'Control Panel me feature band ho to Feature access ki value sabke liye "nahi" padhi jaati hai.',
            ]],
            ['Lecture aur notes kaun approve karta hai', [
                'Teacher ka recorded lecture: sirf admin ya super admin approve karta hai (part "Recorded lectures" admin side ka hai; editor ko yeh kabhi nahi mil sakta). Teacher ko "Publish lectures without review" diya ho to review nahi hota.',
                'Teacher ke notes, DPP, worksheet: admin ya editor, jiske paas "Review teachers\' uploads" ho. Teacher ko "Publish without review" diya ho to seedhe students ko.',
            ]],
        ],
        'en' => [
            ['Three locks, top to bottom', [
                '1. The Control Panel (super admin only): a feature off there is gone from the whole site: menus, pages, emails. No switch below can bring it back.',
                '2. Control access: the super admin sets the Admins column. It is also the ceiling for editors: what admins lack, an admin cannot give an editor. The admin sets the Editors and Teachers columns.',
                '3. One person\'s own value (under "One person" on Control access): a value for one editor, teacher or admin in place of their role\'s, until a date if wanted. Still under the ceiling.',
                'Each step can only take away; none opens what a step above shut. The super admin is never limited.',
            ]],
            ['What is open to begin with', [
                'For admins and editors, everything is open until someone saves a value, so an updated site works as before. Only "Salaries" stays shut for admins until the super admin opens it.',
                'For teachers, the teaching parts are open and the question bank and notes are shut. A teacher\'s own parts (the Teaching group) have no admin ceiling; their other parts (the bank) sit under the admins\' ceiling.',
            ]],
            ['Some parts rest on others', [
                'For example "Add and edit questions" needs "Question bank" first. A part whose parent is locked is locked too, even if its own switch shows on. Each part says what it needs first.',
                'Some parts rest on a Control Panel feature (the "Recorded lectures" part on the "Recorded lectures" feature). Feature off, part off for everyone.',
            ]],
            ['For students: Feature access', [
                'A student\'s value is read in this order: their own value (if an admin gave one), then their active plan (users only, and only for a test in a course the plan covers), then their kind (guest, free user or institute student).',
                'An institute student is never limited by a plan and needs none. A user (who made their own account) has the free limits until they buy a plan.',
                'A feature off in the Control Panel reads as "none" in Feature access for everyone.',
            ]],
            ['Who approves lectures and notes', [
                'A teacher\'s recorded lecture: only an admin or the super admin approves it (the "Recorded lectures" part is on the admin side; an editor can never hold it). With "Publish lectures without review" a teacher\'s lectures skip review.',
                'A teacher\'s notes, DPPs and worksheets: an admin or an editor holding "Review teachers\' uploads". With "Publish without review" they reach students at once.',
            ]],
        ],
    ],

    // ---- Control access parts: [what, off] ------------------------------------------
    'perms' => [
        'bank.view' => [
            'hi' => ['Question bank kholta hai: Questions list, passages aur AI questions. Bank ka har doosra part iske bina nahi chalta.', 'Bank menu se gayab; edit, delete, import, chapters jaise saare bank parts bhi band.'],
            'en' => ['Opens the question bank: the Questions list, passages and AI questions. Every other bank part needs it.', 'The bank leaves the menu, and every bank part (edit, delete, import, chapters) is locked too.'],
        ],
        'bank.edit' => [
            'hi' => ['Naye sawaal likhna aur purane badalna: passage, sawaal me tasveer aur table, topic lagana, duplicate sambhalna.', 'List dekh sakte hain par koi sawaal likh ya badal nahi sakte.'],
            'en' => ['Write and change questions and passages, pictures and tables in them, topics, and handle duplicates.', 'The list can be read but no question written or changed.'],
        ],
        'bank.delete' => [
            'hi' => ['Sawaal delete karna (woh recycle bin me jaata hai), bin se wapas laana aur bin khaali karna.', 'Delete button aur recycle bin nahi dikhte; galti se sawaal mitne ka dar nahi.'],
            'en' => ['Delete questions (they go to the recycle bin), restore them and empty the bin.', 'No delete button and no recycle bin: no question can be lost by mistake.'],
        ],
        'bank.import' => [
            'hi' => ['Word, Excel, CSV ya PDF file se bahut saare sawaal ek saath daalna (bulk upload), preview ke baad.', 'Sawaal sirf ek-ek karke editor me likhe ja sakte hain.'],
            'en' => ['Bring many questions in at once from a Word, Excel, CSV or PDF file (bulk upload), after a preview.', 'Questions can only be written one by one in the editor.'],
        ],
        'bank.chapters' => [
            'hi' => ['Chapters jodna, naam badalna, chhupana; unke level aur topics.', 'Chapter list nahi badal sakti; sawaal maujooda chapters me hi jaate hain.'],
            'en' => ['Add, rename and hide chapters, and their levels and topics.', 'The chapter list cannot change; questions go into the chapters already there.'],
        ],
        'bank.reports' => [
            'hi' => ['Students ne jin sawaalon me galti batayi (report kiya), unki list. Kisi student ka naam nahi dikhta.', 'Reported questions ka page band; reports jama hote rahte hain.'],
            'en' => ['The questions students reported as wrong. No student is shown.', 'The reported questions page is locked; reports still collect.'],
        ],
        'bank.history' => [
            'hi' => ['Sawaal ke purane versions dekhna aur koi purana version wapas lagana.', 'History aur restore band.'],
            'en' => ['See earlier versions of a question and put one back.', 'History and restore are locked.'],
        ],
        'bank.publish' => [
            'hi' => ['Is copy ke chapters live site par bhejna (Chapters page se), isliye "Chapters" part bhi chahiye. Sirf us copy par kaam ka jahan se live ko bheja jaata hai.', 'Publish ka button nahi dikhta.'],
            'en' => ['Send chapters from this copy to the live site (from the Chapters page, so it needs Chapters too). Useful only on the copy that publishes to live.', 'No publish button.'],
        ],
        'bank.verify' => [
            'hi' => ['Doosre ka likha sawaal jaanch kar "verified" karna, ya note ke saath wapas bhejna. Jisne sawaal aakhri baar badla, woh khud verify nahi kar sakta.', 'Verify page band. Settings me "sirf jaanche hue sawaal" on ho to naye sawaal papers me nahi aayenge jab tak koi aur jaanche.'],
            'en' => ['Verify a question someone else wrote, or send it back with a note. Nobody verifies a question they changed last.', 'The verify page is locked. With "only checked questions in papers" on, new questions stay out of papers until someone else checks them.'],
        ],
        'bank.mocks' => [
            'hi' => ['Excel ya CSV file se poora mock test upload karna: kisi course (NEET, JEE Mains...) ka tay paper, har student ko wahi sawaal usi kram mein. Draft banta hai, publish karne par us course ke students ko dikhta hai. Iske sawaal bank aur practice mein kabhi nahi aate.', 'Mock tests from a file ka page band: na naya paper, na publish.'],
            'en' => ['Upload a full mock test from an Excel or CSV file: a fixed paper for one course (NEET, JEE Mains...), the same questions in the same order for everyone. It is a draft until published, then its course\'s students see it. Its questions never join the bank or practice.', 'The Mock tests from a file page is locked: no new paper and no publishing.'],
        ],
        'bank.papers' => [
            'hi' => ['Bank se DPP ya practice paper banana aur print / PDF karna, answer key aur Set B ke saath. Control Panel ka "Papers to print" bhi on hona chahiye.', 'Papers to print ka page band.'],
            'en' => ['Build a DPP or practice paper from the bank and print it or save it as PDF, with its key and a Set B. Needs "Papers to print" on in the Control Panel.', 'The Papers to print page is locked.'],
        ],
        'bank.demo' => [
            'hi' => ['Student ki tarah test dekar dekhna; kuch save nahi hota, marking server par hoti hai.', 'Demo test band.'],
            'en' => ['Sit a test as a student would; nothing is saved, marking is on the server.', 'The demo test is locked.'],
        ],
        'ai.generator' => [
            'hi' => ['AI se naye draft sawaal likhwana (generator, AI studio, review). Draft bank me tabhi jaata hai jab koi insaan approve kare. AI key aur Control Panel ka "AI generator" chahiye.', 'Generator aur studio band.'],
            'en' => ['AI writes draft questions (generator, AI studio, review); a draft reaches the bank only when a person approves it. Needs an AI key and "AI generator" on in the Control Panel.', 'The generator and studio are locked.'],
        ],
        'ai.checker' => [
            'hi' => ['AI se bank ke sawaal jaanchna (wording, LaTeX, solution, answer key, figure) aur fix ka prastaav. Import me "Split options with AI" aur PDF se sawaal padhna bhi isi par chalta hai.', 'AI checker, AI fixes, options split aur PDF import band.'],
            'en' => ['AI checks bank questions (wording, LaTeX, solutions, keys, figures) and proposes fixes. "Split options with AI" in the import and questions from a PDF rest on it too.', 'The AI checker, its fixes, the options split and the PDF import are locked.'],
        ],
        'ai.tools' => [
            'hi' => ['Question bank ka "AI tools" page.', 'AI tools page band.'],
            'en' => ['The question bank\'s AI tools page.', 'The AI tools page is locked.'],
        ],
        'notes.upload' => [
            'hi' => ['Notes, DPP, worksheet (answer key ke saath), syllabus, reference upload karna, badalna, chhupana; kis class/subject/chapter mein aur kab khule. Control Panel ka "Study notes" on hona chahiye.', 'Study material ka page band; jo files pehle se hain woh students ko dikhti rehti hain.'],
            'en' => ['Upload, change and hide notes, DPPs, worksheets with their answer keys, syllabus and references; in which class, subject and chapter, and from when. Needs "Study notes" on in the Control Panel.', 'The study material page is locked; files already up stay with students.'],
        ],
        'notes.folders' => [
            'hi' => ['Study material ka ped banana: class ya exam (jaise Class 8, NEET) > subject (Physics) > chapter, aur har class ke batches tick karna.', 'Folders nahi badal sakte; files maujooda folders me hi jaati hain.'],
            'en' => ['Shape the study material tree: class or exam (Class 8, NEET) > subject (Physics) > chapter, and tick the batches each class is for.', 'The folders cannot change; files go into the ones there.'],
        ],
        'notes.review' => [
            'hi' => ['Teachers ke upload kiye notes, DPP, worksheet approve karna, ya wajah likh kar wapas bhejna. Editor bhi le sakta hai.', 'Teachers ke upload ruke rahenge jab tak "Review" wala koi aur approve na kare.'],
            'en' => ['Approve the notes, DPPs and worksheets teachers upload, or send one back with a reason. Editors may hold it.', 'Teachers\' uploads wait until someone else with review approves them.'],
        ],
        'people.students' => [
            'hi' => ['Institute students ke account: banana, badalna, CSV import, devices, poora record, documents, ID cards.', 'Students ka page band; admin kisi student ka account nahi dekh sakta.'],
            'en' => ['Institute student accounts: make, change, CSV import, devices, the full record, documents and ID cards.', 'The students page is locked; the admin sees no student account.'],
        ],
        'people.users' => [
            'hi' => ['Users ki list: jinhone khud account banaya (sign-up ya Google), unka plan, aaj ke tests, "institute student banao".', 'Users ka page band.'],
            'en' => ['The users: accounts people made themselves (sign-up or Google), their plan, today\'s tests, "make institute student".', 'The users page is locked.'],
        ],
        'people.guests' => [
            'hi' => ['Guests (bina account test dene wale) ki details, unki details mitana, block karna.', 'Guests ka page band.'],
            'en' => ['Guests (tests sat without an account): their details, deleting details, blocking.', 'The guests page is locked.'],
        ],
        'people.batches' => [
            'hi' => ['Batch banana, unka course, session aur dates; students ko batch me daalna aur nikalna; naye saal me batch aage badhana (promote).', 'Batches ka page band; students jis batch me hain wahin rehte hain.'],
            'en' => ['Make batches, their course, session and dates; put students in and take them out; move a batch on at a new year.', 'The batches page is locked; students stay where they are.'],
        ],
        'academic.courses' => [
            'hi' => ['Courses (jaise JEE Main, NEET) aur subjects jodna, naam badalna, band karna. Har student page inhi se banta hai.', 'Courses aur subjects ke pages band.'],
            'en' => ['Add, rename and switch off courses (JEE Main, NEET) and subjects. They shape every student page.', 'The courses and subjects pages are locked.'],
        ],
        'academic.leave' => [
            'hi' => ['Teachers ki chhutti approve ya mana karna, aur chhutti ke dino ki classes par substitute lagana. Control Panel ka "Leave" chahiye.', 'Chhutti ki arziyan rukti hain; koi approve nahi kar sakta.'],
            'en' => ['Approve or refuse teachers\' leave and put a substitute on their classes. Needs "Leave" in the Control Panel.', 'Leave requests wait; nobody can decide them.'],
        ],
        'academic.lectures' => [
            'hi' => ['Recorded lecture batch ke liye jodna (YouTube unlisted link ya video host); teachers ke lecture approve karna ya wajah ke saath wapas bhejna; chhupana, delete; kisne kitna dekha. Sirf admin side: editor ko kabhi nahi milta. Control Panel ka "Recorded lectures" chahiye.', 'Lectures ka page band, aur teachers ke lecture approve nahi ho sakte (jab tak super admin ya doosra admin na kare).'],
            'en' => ['Add recorded lectures for a batch (unlisted YouTube or a video host); approve teachers\' lectures or send them back with a reason; hide, delete; who watched how much. Admin side only: an editor never holds it. Needs "Recorded lectures" in the Control Panel.', 'The lectures page is locked, and teachers\' lectures wait (unless the super admin or another admin approves them).'],
        ],
        'people.enquiries' => [
            'hi' => ['Enquiries (walk-in, call, Contact page), follow-up ki taareekh, demo class, aur enquiry se admission.', 'Enquiries ka page band.'],
            'en' => ['Enquiries (walk-ins, calls, the Contact page), follow-up days, demo classes, and admitting from an enquiry.', 'The enquiries page is locked.'],
        ],
        'people.admission' => [
            'hi' => ['Admission desk (ek form se student, record, photo, documents, parent, fees) aur website ke admission form ki applications.', 'Admission desk aur applications band.'],
            'en' => ['The admission desk (one form: account, record, photo, documents, parent, fees) and the applications from the public admission form.', 'The desk and the applications are locked.'],
        ],
        'people.parents' => [
            'hi' => ['Students ke parents aur guardians jodna, unki details dekhna, hatana.', 'Parents ka page aur student page par parent wala hissa band.'],
            'en' => ['Add parents and guardians to students, see their details, take them off.', 'The parents page and the parent part of a student\'s page are locked.'],
        ],
        'people.tutors' => [
            'hi' => ['Bahar ke teachers (teacher users): unke account band/chalu karna, access dena, devices aur sign-in IP dekhna, kaun se chapters aur exam patterns unhe milein, aur aam limits (papers, free plan, devices).', 'Teacher users ka page aur unke devices wala page band; teacher users apna kaam karte rehte hain.'],
            'en' => ['Outside teachers (teacher users): closing or opening an account, giving access, their devices and sign-in IPs, the chapters and exam patterns they may use, and the usual limits (papers, free plan, devices).', 'The teacher users page and their devices page are locked; teacher users carry on as before.'],
        ],
        'academic.tests' => [
            'hi' => ['Har teacher ke class tests, unke papers aur result, result publish karna, written answers jaanchna.', 'Class tests ka admin page band; teacher apne test khud chalate rehte hain.'],
            'en' => ['Every teacher\'s class tests, their papers and results, publishing results, checking written answers.', 'The admin\'s class tests page is locked; teachers still run their own.'],
        ],
        'academic.cards' => [
            'hi' => ['Batch ka term, tests, haazri aur homework se bane report cards, remark, publish aur print.', 'Report cards ka admin page band.'],
            'en' => ['A batch\'s terms, the report cards worked out from tests, attendance and homework, remarks, publishing and printing.', 'The admin\'s report cards page is locked.'],
        ],
        'academic.offline' => [
            'hi' => ['Kaagaz par diye test: kisi bhi batch ke liye jodna, marks bharna (list se bhi), publish karna.', 'Offline tests ka admin page band.'],
            'en' => ['Tests sat on paper: add one for any batch, type its marks (from a list too), publish them.', 'The admin\'s offline tests page is locked.'],
        ],
        'academic.attendance' => [
            'hi' => ['Teachers ke punch aur unki location, chhute punch ki arzi, teaching hours, aur students ki haazri.', 'Attendance ka admin page band.'],
            'en' => ['Teachers\' punches and their places, corrections, teaching hours, and students\' attendance.', 'The admin\'s attendance page is locked.'],
        ],
        'academic.calendar' => [
            'hi' => ['Chhuttiyan, exam aur events: sabke liye, ek branch, course ya batch ke liye. Chhutti ke din us batch ki classes band.', 'Calendar ka admin page band; jo events hain woh dikhte rehte hain.'],
            'en' => ['Holidays, exams and events for everyone, a branch, a course or a batch; on a holiday the batch\'s classes are off.', 'The admin\'s calendar page is locked; events already there stay.'],
        ],
        'people.ptm' => [
            'hi' => ['Parent-teacher meeting ke din, har teacher ke ghante, aur saari bookings.', 'PTM ka admin page band.'],
            'en' => ['Parent-teacher meeting days, each teacher\'s hours, and every booking.', 'The admin\'s meetings page is locked.'],
        ],
        'academic.timetable' => [
            'hi' => ['Har batch ka weekly timetable: din, samay, teacher, room aur online class ka live link. Teachers ki class shift ya substitute ki arziyan bhi yahin.', 'Timetable ka admin page band; classes waise hi chalti hain.'],
            'en' => ['Each batch\'s weekly timetable: days, times, teachers, rooms and the live class link. Teachers\' requests to move a class or have a substitute are decided here.', 'The admin\'s timetable page is locked; classes go on as set.'],
        ],
        'academic.homework' => [
            'hi' => ['Teachers ne batch ko kya homework diya aur students ne kya jama kiya, sirf padhna.', 'Homework ka admin page band.'],
            'en' => ['What teachers set each batch and what students handed in (reading only).', 'The admin\'s homework page is locked.'],
        ],
        'people.at_risk' => [
            'hi' => ['Jin students par dhyan dena hai unki list, wajah ke saath (haazri kam, marks gire, test nahi diya, homework nahi, fees baaki), aur uski seemayein.', 'Students at risk ka admin page band.'],
            'en' => ['Students who need a look, with the reasons (attendance low, marks falling, no test, homework missed, fees overdue), and the limits.', 'The admin\'s at-risk page is locked.'],
        ],
        'people.surveys' => [
            'hi' => ['Batch ke students ya parents ke liye anonymous survey banana, kholna, band karna, aur sabke jawab ek saath padhna.', 'Surveys ka page band.'],
            'en' => ['Make anonymous surveys for a batch\'s students or parents, open and close them, read what everyone said together.', 'The surveys page is locked.'],
        ],
        'people.tickets' => [
            'hi' => ['Students aur parents ki shikayat ya request (tickets): jawab dena, kisi admin ko dena, resolve karna.', 'Tickets ka page band; tickets jama hote rahte hain.'],
            'en' => ['Students\' and parents\' tickets: answer, give one to an admin, mark resolved.', 'The tickets page is locked; tickets still come in.'],
        ],
        'people.doubts' => [
            'hi' => ['Students ke doubts padhna aur jawab dena; kaun kitne jawab de raha hai.', 'Admin ka doubts page band; teachers apne batch ke doubts ka jawab dete rehte hain.'],
            'en' => ['Read and answer students\' doubts; who answers how many.', 'The admin\'s doubts page is locked; teachers still answer their batches\'.'],
        ],
        'people.bulk' => [
            'hi' => ['Ek notice ya email bahut logon ko: batch ke students ya parents, sab students, ya enquiries.', 'Message to many band.'],
            'en' => ['One notice or email to many: a batch\'s students or parents, every student, or enquiries.', 'Message to many is locked.'],
        ],
        'people.chat' => [
            'hi' => ['App ke andar baat-cheet: students, parents aur teachers se; kisi student ke baare me har conversation padhna.', 'Admin ke messages band.'],
            'en' => ['Conversations inside the app with students, parents and teachers; reading every conversation about a student.', 'The admin\'s messages are locked.'],
        ],
        'people.ai_chats' => [
            'hi' => ['Students ne AI teacher page par kya poocha aur AI ne kya jawab diya, padhna (sirf padhna). Admin ki branches tak; har khulna super admin ke liye note hota hai.', 'AI teacher chats ka page band; students AI se poochte rehte hain.'],
            'en' => ['Reading what students asked the AI teacher on its page and what it answered (reading only). Kept to the admin\'s branches; each opening is noted for the super admin.', 'The AI teacher chats page is locked; students can still ask the AI.'],
        ],
        'people.messages' => [
            'hi' => ['Public Contact page aur teacher accounts ke Help & support page se aaye sandesh (inbox).', 'Contact messages ka inbox band.'],
            'en' => ['The inbox of the public Contact page and of teacher accounts\' Help & support page.', 'The Contact inbox is locked.'],
        ],
        'people.notices' => [
            'hi' => ['Student dashboard par dikhne wale notices (announcements).', 'Notices ka page band; jo notice lage hain woh dikhte rehte hain.'],
            'en' => ['Announcements on the student dashboard.', 'The notices page is locked; notices already up stay.'],
        ],
        'tests.patterns' => [
            'hi' => ['Exam patterns: sections, marking (+4/−1, part marks), mock paper ke khulne aur band hone ka samay, aur paper analysis.', 'Patterns ka page band; marking waisi hi chalti hai.'],
            'en' => ['Exam patterns: sections, marking (+4/−1, part marks), mock paper opening and closing times, and paper analysis.', 'The patterns page is locked; marking goes on as set.'],
        ],
        'tests.attempts' => [
            'hi' => ['Har diya gaya paper dekhna aur delete karna; answer key badalne par dobara marking; students ke key challenges.', 'Attempts ka page band.'],
            'en' => ['Every paper sat: open and delete one; mark papers again after a key changes; students\' key challenges.', 'The attempts page is locked.'],
        ],
        'tests.group' => [
            'hi' => ['Staff ke group tests (ek samay par sab ek paper) aur students ke banaye group tests.', 'Group tests ka admin page band.'],
            'en' => ['Staff group tests (one paper sat together) and the students\' own.', 'The admin\'s group tests page is locked.'],
        ],
        'tests.reports' => [
            'hi' => ['Reports: overview, batch ki result sheet, aur AI summary.', 'Reports band.'],
            'en' => ['Reports: the overview, batch result sheets and the AI summary.', 'Reports are locked.'],
        ],
        'site.posters' => [
            'hi' => ['Student dashboard aur test lists ke upar ghoomti tasveerein (posters).', 'Posters ka page band.'],
            'en' => ['The pictures that turn at the top of the student dashboard and test lists.', 'The posters page is locked.'],
        ],
        'site.blog' => [
            'hi' => ['Public site ke blog articles likhna aur publish karna.', 'Blog ka page band.'],
            'en' => ['Write and publish articles on the public site.', 'The blog page is locked.'],
        ],
        'site.course_pages' => [
            'hi' => ['Har course ka public page likhna.', 'Course pages ka page band.'],
            'en' => ['Write the public page of each course.', 'The course pages page is locked.'],
        ],
        'money.plans' => [
            'hi' => ['Paid plans (jo users khareedte hain), payments ki list, payment settings (Razorpay/PayU), offer aur redeem codes.', 'Plans, payments aur codes ke pages band.'],
            'en' => ['Paid plans (what users buy), the payments, payment settings (Razorpay/PayU), offer and redeem codes.', 'The plans, payments and codes pages are locked.'],
        ],
        'money.payroll' => [
            'hi' => ['Staff ki salary: profile, har mahine ki slip, aur payment record karna. Admins ke liye band jab tak super admin na khole.', 'Salaries ka page band.'],
            'en' => ['Staff salaries: profiles, each month\'s slips, and paying them. Shut for admins until the super admin opens it.', 'The salaries page is locked.'],
        ],
        'money.ledger' => [
            'hi' => ['Fees aur plans ke alawa aamdani aur kharcha (kiraya, bill, salary), bill ke saath, aur mahine ka statement.', 'Income and expenses ka page band.'],
            'en' => ['Money in and out besides fees and plans (rent, bills, salaries), with bills, and the month\'s statement.', 'The income and expense book is locked.'],
        ],
        'money.fees' => [
            'hi' => ['Institute ki fees: batch ka fee structure, student ka fee account, office me payment record karna, receipt, reversal.', 'Fees ke pages band.'],
            'en' => ['Institute fees: fee structures, students\' fee accounts, recording payments at the office, receipts, reversals.', 'The fees pages are locked.'],
        ],
        'money.access' => [
            'hi' => ['Feature access page: guest, free user, institute student aur har plan ko kya milega (neeche section dekhiye).', 'Feature access page band.'],
            'en' => ['The Feature access page: what guests, users, institute students and each plan get (see the section below).', 'The Feature access page is locked.'],
        ],
        'money.tutor_products' => [
            'hi' => ['Teacher users kya khareedte hain: products aur daam, free trial, offer codes, kisi ko product dena ya khatam karna, aur unke payments.', 'Teacher products ka page band; jo khareeda ja chuka hai wo chalta rehta hai.'],
            'en' => ['What teacher users buy: products and prices, the free trial, offer codes, giving or ending a purchase, and their payments.', 'The teacher products page is locked; what was bought keeps running.'],
        ],
        'admin.staff' => [
            'hi' => ['Editors aur teachers ke account banana aur badalna. Admins ke account sirf super admin badalta hai.', 'Staff page band; admin naya editor ya teacher nahi bana sakta.'],
            'en' => ['Make and change editor and teacher accounts. Admin accounts are the super admin\'s alone.', 'The staff page is locked; the admin cannot make an editor or teacher.'],
        ],
        'admin.control' => [
            'hi' => ['Control access page: editors aur teachers ke parts on/off. Admin sirf wahi de sakta hai jo khud ke paas ho.', 'Admin Control access nahi khol sakta; editors aur teachers ki value wahi rehti hai jo hai.'],
            'en' => ['The Control access page: switching editors\' and teachers\' parts. An admin gives only what they hold.', 'The admin cannot open Control access; editors\' and teachers\' values stay as they are.'],
        ],
        'admin.settings' => [
            'hi' => ['Settings: result students ko dikhe ya nahi, exam banks, test screen, sirf jaanche sawaal, aur baaki.', 'Settings page band.'],
            'en' => ['Settings: results shown to students, exam banks, test screens, only checked questions, and the rest.', 'The settings page is locked.'],
        ],
        'admin.overview' => [
            'hi' => ['"Institute at a glance": mahine ke admission, paisa, haazri, result. Har hissa tabhi dikhta hai jab woh page bhi khul sake.', 'Institute at a glance band.'],
            'en' => ['"Institute at a glance": the month\'s admissions, money, attendance and results, each part only as far as its own page is open.', 'Institute at a glance is locked.'],
        ],
        'admin.teach' => [
            'hi' => ['Admin khud ko batch ka teacher bana sakta hai ("Ye batch main padhaunga") aur top bar ke "Teacher panel" se teacher ki tarah kaam kar sakta hai: classes, haazri, homework, class test, DPP. Teacher panel mein admin ke paas teacher ke saare parts on rehte hain, chahe teachers ke liye band hon (Leave chhod kar). Question bank aur study material admin panel mein hi rehte hain.', 'Admin batch par khud ko nahi jod sakta aur Teacher panel nahi khulta; admin ke baaki pages waise hi.'],
            'en' => ['An admin may put themselves on a batch as its teacher ("I will teach this batch") and work as a teacher from "Teacher panel" in the top bar: classes, attendance, homework, class tests, DPPs. There the admin holds every teacher part, even those switched off for teachers (Leave aside). The question bank and study material stay in the admin panel.', 'The admin cannot put themselves on a batch and the Teacher panel does not open; their admin pages stay as they are.'],
        ],
        'teach.students' => [
            'hi' => ['Apne batches aur students: naam, roll number, marks. Mobile ya email kabhi nahi. Students at risk ki teacher list bhi isi par.', 'Teacher apne students nahi dekh sakta; iske neeche ke parts (attempts, reports, feedback, assign) bhi band.'],
            'en' => ['Their own batches and students: name, roll number, marks. Never a mobile or email. Their at-risk list rests on it too.', 'The teacher sees no student; the parts under it (attempts, reports, feedback, assign) are locked too.'],
        ],
        'teach.assign' => [
            'hi' => ['Institute students ko roll number se apne batch me daalna aur nikalna.', 'Sirf admin students ko batch me daalta hai.'],
            'en' => ['Add institute students to their own batches by roll number, and take them out.', 'Only the admin puts students in batches.'],
        ],
        'teach.doubts' => [
            'hi' => ['Apne batch ke students ke doubts (apne subject ke) ka jawab, photo ya video link ke saath.', 'Teacher doubts nahi dekhta; admin jawab deta hai.'],
            'en' => ['Answer doubts from the students of their batches (in their subject), with photos or a video link.', 'The teacher sees no doubts; the admin answers them.'],
        ],
        'teach.attempts' => [
            'hi' => ['Apne student ka har poora hua paper, sawaal-dar-sawaal.', 'Sirf marks dikhte hain, paper ke andar nahi.'],
            'en' => ['Each finished paper of their students, question by question.', 'Only the marks show, not inside the paper.'],
        ],
        'teach.reports' => [
            'hi' => ['Batch report: kamzor chapters, sabse zyada galat sawaal, aur sheet download.', 'Batch report band.'],
            'en' => ['Batch reports: weak chapters, most missed questions, and the sheet.', 'Batch reports are locked.'],
        ],
        'teach.feedback' => [
            'hi' => ['Student par note likhna: staff ke liye, chahein to student ko bhi ("From your teacher").', 'Teacher notes nahi likh sakta.'],
            'en' => ['A note on a student for staff, and if they choose for the student too ("From your teacher").', 'The teacher writes no notes.'],
        ],
        'teach.materials' => [
            'hi' => ['Apne batch ke liye notes, DPP, worksheet, syllabus, answer key upload karna. Review (admin ya editor) ke baad students ko dikhte hain.', 'Teacher kuch upload nahi karta; notes aur DPP staff (editor) daalta hai.'],
            'en' => ['Upload notes, DPPs, worksheets, syllabus and answer keys for their batches; students see them once reviewed (admin or editor).', 'The teacher uploads nothing; staff (editors) put up notes and DPPs.'],
        ],
        'teach.publish' => [
            'hi' => ['Teacher ke upload bina review seedhe students ko.', 'Har upload review ke liye rukta hai (yahi surakshit hai).'],
            'en' => ['The teacher\'s uploads reach students at once, without review.', 'Every upload waits for review (the safe setting).'],
        ],
        'teach.lectures' => [
            'hi' => ['Apne batch ke liye recorded lecture jodna: YouTube unlisted link ya video host ka id (video file is server par nahi aati). Admin approve kare tab students ko; kisne kitna dekha.', 'Teacher lecture nahi jod sakta; sirf admin jodta hai.'],
            'en' => ['Add recorded lectures for their batches: an unlisted YouTube link or a host\'s video id (no video file passes through this server). Students see one once the admin approves it; who watched how much.', 'The teacher adds no lectures; only the admin does.'],
        ],
        'teach.lectures_publish' => [
            'hi' => ['Teacher ke lecture bina admin review ke seedhe students ko.', 'Har lecture admin ke approve karne tak rukta hai.'],
            'en' => ['The teacher\'s lectures reach students at once, with no admin review.', 'Every lecture waits for the admin to approve it.'],
        ],
        'teach.notices' => [
            'hi' => ['Apne batch ke students ke dashboard par notice lagana.', 'Teacher notice nahi laga sakta.'],
            'en' => ['Announcements on the dashboards of their own batches\' students.', 'The teacher posts no notices.'],
        ],
        'teach.homework' => [
            'hi' => ['Batch ko homework dena, kisne jama kiya dekhna, marks aur ek line ke saath jaanchna.', 'Teacher homework nahi de sakta.'],
            'en' => ['Set work for their batches, see who handed it in, check it with marks and a word.', 'The teacher sets no homework.'],
        ],
        'teach.class_notes' => [
            'hi' => ['Jo class li, uske baad batch ke students ke liye chhota note aur photo ya PDF (board, sheet, aage kya karna hai). Students ko turant dikhta hai, parents ko kabhi nahi.', 'Teacher class notes nahi daal sakta; class marking waise hi.'],
            'en' => ['After a class they took: a short note and photos or PDFs for the batch\'s students (the board, a sheet, what to do next). Students see them at once; parents never do.', 'The teacher leaves no class notes; marking classes goes on as before.'],
        ],
        'teach.classes' => [
            'hi' => ['Apni classes: online class ka live link lagana, class "taught" ya "cancelled" mark karna, extra class, class shift ya substitute ki arzi. Zoom on ho to Zoom meeting banana.', 'Teacher apni classes nahi dekh ya chala sakta; live link sirf admin timetable me lagata hai.'],
            'en' => ['Their classes: the live class link, marking a class taught or cancelled, extra classes, asking to move a class or for a substitute. With Zoom on, making the Zoom meeting.', 'The teacher cannot see or run their classes; only the admin sets the live link in the timetable.'],
        ],
        'teach.syllabus' => [
            'hi' => ['Apne batch ke chapters "chal raha" ya "poora" mark karna; students ko progress bar dikhta hai.', 'Syllabus progress teacher nahi badal sakta.'],
            'en' => ['Mark their batches\' chapters in progress or done; students see a progress bar.', 'The teacher cannot change syllabus progress.'],
        ],
        'teach.punch' => [
            'hi' => ['Phone ki location ke saath punch in/out aur class start/end; chhute punch ki arzi; apne ghante.', 'Teacher punch nahi karta.'],
            'en' => ['Punch in and out, and class start and end, with the phone\'s location; ask for a forgotten punch; their hours.', 'The teacher does not punch.'],
        ],
        'teach.attendance' => [
            'hi' => ['Apni class me students ki haazri lena; purani haazri badalne ki arzi.', 'Teacher haazri nahi leta.'],
            'en' => ['Take attendance in their classes; ask the admin to correct an old one.', 'The teacher takes no attendance.'],
        ],
        'teach.leave' => [
            'hi' => ['Chhutti maangna aur jawab dekhna.', 'Teacher app se chhutti nahi maang sakta.'],
            'en' => ['Ask for leave and see the answer.', 'The teacher cannot ask for leave in the app.'],
        ],
        'teach.tests' => [
            'hi' => ['Apna question pool (bank nahi), apne batch ke class tests, result publish.', 'Teacher class test nahi bana sakta.'],
            'en' => ['Their own question pool (never the bank), tests for their batches, publishing results.', 'The teacher makes no class tests.'],
        ],
        'teach.dpp' => [
            'hi' => ['Apne batch ke liye DPP: apne sawaal aur bank se, ya AI se jo padhaya uske notes se likhwa kar (doosra AI har sawaal check karta hai); print bhi.', 'Teacher DPP nahi bana sakta.'],
            'en' => ['DPPs for their batches from their own questions and the bank, or written by the AI from what they taught (a second AI checks each question); printable too.', 'The teacher makes no DPPs.'],
        ],
        'teach.cards' => [
            'hi' => ['Apne batch ke report cards dekhna aur remark likhna.', 'Teacher report card par remark nahi likhta.'],
            'en' => ['Their batches\' report cards, and writing the remark.', 'The teacher writes no remark.'],
        ],
        'teach.export' => [
            'hi' => ['Apne students ke marks ki CSV sheet download karna.', 'Teacher sheet download nahi kar sakta, sirf screen par dekhta hai.'],
            'en' => ['Download CSV sheets of their students\' marks.', 'The teacher sees marks on screen only, no download.'],
        ],
        'teach.ptm' => [
            'hi' => ['PTM me apni list: samay aur booked students. Parent ki details nahi.', 'Teacher PTM list nahi dekhta.'],
            'en' => ['Their list for a parent-teacher meeting: times and the students booked, no parent\'s details.', 'The teacher sees no meeting list.'],
        ],
        'teach.messages' => [
            'hi' => ['Apne batch ke students aur unke parents se baat-cheet; mobile ya email nahi dikhta.', 'Teacher messages nahi bhej sakta.'],
            'en' => ['Conversations with their batches\' students and their parents; no mobile or email shown.', 'The teacher has no messages.'],
        ],
        'teach.papers' => [
            'hi' => ['Bank (apne subjects) aur apne sawaalon se paper banana aur answer key ke saath print karna.', 'Teacher paper print nahi bana sakta.'],
            'en' => ['Build a paper from the bank (their subjects) and their own questions, and print it with its key.', 'The teacher builds no printed papers.'],
        ],
        'teach.offline' => [
            'hi' => ['Apne batch ke kaagaz wale test: marks bharna (list se bhi) aur publish.', 'Teacher offline marks nahi bharta.'],
            'en' => ['Tests sat on paper in their batches: type the marks (from a list too) and publish them.', 'The teacher types no offline marks.'],
        ],
    ],

    // ---- Control Panel features: [what, off] -------------------------------------------
    'features' => [
        'leave' => [
            'hi' => ['Teacher chhutti maangte hain, admin approve karke classes par substitute lagata hai.', 'Chhutti ke pages aur arziyan gayab.'],
            'en' => ['Teachers ask for leave; the admin approves and puts a substitute on each class.', 'The leave pages and requests are gone.'],
        ],
        'payroll' => [
            'hi' => ['Staff ki salary: monthly, ghante ya class ke hisaab se, mahine ki slip, payment record. Har staff apni slip dekhta hai.', 'Salary pages aur slips gayab; salary app ke bahar di jaati hai.'],
            'en' => ['Staff salaries: monthly, by hours or by classes; each month\'s slips; paying them. Each staff member sees their own slips.', 'Salary pages and slips are gone; salaries are paid outside the app.'],
        ],
        'ledger' => [
            'hi' => ['Fees aur plans ke alawa aamdani-kharche ki kitaab, bill ke saath, aur mahine ka statement.', 'Income and expenses ki kitaab gayab.'],
            'en' => ['The book of money in and out besides fees and plans, with bills, and the month\'s statement.', 'The income and expense book is gone.'],
        ],
        'fees_online' => [
            'hi' => ['Students aur parents fees ki kisht online (gateway se) bharte hain, receipt email par. "Institute fees" aur payment settings chahiye.', 'Fees sirf office me li jaati hai.'],
            'en' => ['Students and parents pay fee instalments online through the gateway; the receipt comes by email. Needs Institute fees and payment settings.', 'Fees are taken at the office only.'],
        ],
        'fees' => [
            'hi' => ['Batch ka fee structure, kisht, office me li fees ki receipt, email reminder, late fee.', 'Fees ke saare pages gayab; record pehle jaise rehte hain.'],
            'en' => ['Fee structures for batches, instalments, payments recorded at the office with receipts, reminders, late fees.', 'Every fees page is gone; records are kept.'],
        ],
        'videos' => [
            'hi' => ['Recorded lectures: YouTube unlisted ya video host (Bunny, VdoCipher) par, batch ke liye, player par student ka naam. Shuru me band.', 'Lectures students, teachers aur admins sabke liye gayab.'],
            'en' => ['Recorded lectures on unlisted YouTube or a video host (Bunny, VdoCipher), for a batch, with the student\'s name over the player. Off until switched on.', 'Lectures are gone for students, teachers and admins.'],
        ],
        'zoom' => [
            'hi' => ['Class ke liye Zoom meeting apne aap banti hai, aur uski recording video host par lecture ban jaati hai. Institute ka Zoom account chahiye. Shuru me band.', 'Zoom nahi; teacher class par Meet ya Zoom ka link khud laga sakta hai.'],
            'en' => ['A Zoom meeting made for a class, and its recording sent to the video host as a lecture. Needs the institute\'s Zoom account. Off until switched on.', 'No Zoom; a teacher can still paste a Meet or Zoom link on a class.'],
        ],
        'messaging' => [
            'hi' => ['Absent alert parent ke mobile par SMS (MSG91) ya WhatsApp se. Account aur DLT template chahiye. Shuru me band.', 'Alert sirf email se.'],
            'en' => ['Absent alerts to a parent\'s mobile by SMS (MSG91) or WhatsApp. Needs the account and DLT templates. Off until switched on.', 'Alerts go by email only.'],
        ],
        'crm' => [
            'hi' => ['Enquiries: walk-in, call, Contact page; follow-up, demo class, admission.', 'Enquiries ke pages gayab.'],
            'en' => ['Enquiries from walk-ins, calls and the Contact page; follow-ups, demo classes, admission.', 'The enquiries pages are gone.'],
        ],
        'admission' => [
            'hi' => ['Admission desk: ek form se account, record, photo, documents, parent, fee aur pehli payment. Chahein to website par public form. Shuru me band.', 'Desk aur public form gayab.'],
            'en' => ['The admission desk: one form for account, record, photo, documents, parent, fees and first payment; a public form if wanted. Off until switched on.', 'The desk and the public form are gone.'],
        ],
        'tutors' => [
            'hi' => ['Bahar ke teachers (teacher users) email code se sign up karke paper builder aur content khareedte hain. Students kabhi nahi dekhte. Shuru me band.', 'Teacher sign-in tab aur unke pages gayab.'],
            'en' => ['Outside teachers sign up with an email code to buy the paper builder and content; they never see students. Off until switched on.', 'The teacher sign-in tab and their pages are gone.'],
        ],
        'parents' => [
            'hi' => ['Parents email code se sign in karke bachche ki haazri, homework, result, teacher ke notes dekhte hain; absent alert.', 'Parent sign-in aur unke pages gayab.'],
            'en' => ['Parents sign in with an email code and follow their child: attendance, homework, results, teachers\' notes; absent alerts.', 'Parent sign-in and their pages are gone.'],
        ],
        'class_tests' => [
            'hi' => ['Teacher apne sawaal rakhte hain, batch ke liye test banate hain, result publish karte hain.', 'Class tests teachers, students aur admins sabke liye gayab.'],
            'en' => ['Teachers keep their own questions, build tests for their batches and publish results.', 'Class tests are gone for teachers, students and admins.'],
        ],
        'dpp' => [
            'hi' => ['Teacher batch ke liye DPP dete hain (khud ya AI se likhwa kar); student online karte hain, timer optional, result turant; print bhi. Report card me nahi.', 'DPP teachers aur students dono ke liye gayab; DPP ki files (study material) waise hi rehti hain.'],
            'en' => ['Teachers set DPPs for their batches (their own or written by the AI); students do them online, a timer optional, the result at once; printable. Never on a report card.', 'DPPs are gone for teachers and students; DPP files in the study material stay.'],
        ],
        'report_cards' => [
            'hi' => ['Batch ke term ka report card: tests, haazri, homework se; teacher ka remark; print.', 'Report cards gayab.'],
            'en' => ['A batch term\'s report card from tests, attendance and homework, with a teacher\'s remark, printed.', 'Report cards are gone.'],
        ],
        'offline_tests' => [
            'hi' => ['Kaagaz par diye test ke marks; publish ke baad students aur parents dekhte hain.', 'Offline tests gayab.'],
            'en' => ['Marks of tests sat on paper; students and parents see them once published.', 'Offline tests are gone.'],
        ],
        'attendance' => [
            'hi' => ['Teacher phone location se punch karte hain, class me students ki haazri lete hain, apne ghante dekhte hain.', 'Punch, haazri aur ghante gayab.'],
            'en' => ['Teachers punch with their phone\'s location, take students\' attendance in class and see their hours.', 'Punches, attendance and hours are gone.'],
        ],
        'class_notes' => [
            'hi' => ['Class ke baad teacher ka note aur photo/PDF, batch ke students ko Classes page par turant. Parents ko nahi. Timetable on hona chahiye.', 'Class notes gayab; jo daale gaye the woh rakhe rehte hain.'],
            'en' => ['After a class, its teacher\'s note and photos or PDFs, on the batch\'s students\' Classes page at once. Never parents. Needs the timetable.', 'Class notes are gone; those left are kept.'],
        ],
        'timetable' => [
            'hi' => ['Batch ka weekly timetable, online class ka live link, class taught/cancelled, syllabus progress. Online classes ke liye yahi chahiye.', 'Timetable, classes aur live link gayab.'],
            'en' => ['Each batch\'s weekly timetable, the live class link, classes taught or cancelled, syllabus progress. Online classes need it.', 'The timetable, classes and live links are gone.'],
        ],
        'at_risk' => [
            'hi' => ['Dhyan dene wale students ki list wajah ke saath; chahein to weekly email.', 'List aur email gayab.'],
            'en' => ['Students who need a look, with reasons; an optional weekly email.', 'The list and the email are gone.'],
        ],
        'surveys' => [
            'hi' => ['Batch ke students ya parents ke anonymous feedback survey.', 'Surveys gayab.'],
            'en' => ['Anonymous feedback surveys for a batch\'s students or parents.', 'Surveys are gone.'],
        ],
        'tickets' => [
            'hi' => ['Student ya parent shikayat/request uthate hain; office jawab deta hai.', 'Tickets gayab.'],
            'en' => ['A student or parent raises a complaint or request; the office answers.', 'Tickets are gone.'],
        ],
        'homework' => [
            'hi' => ['Teacher homework dete hain; students photo ya PDF jama karte hain aur marks dekhte hain.', 'Homework gayab.'],
            'en' => ['Teachers set work; students hand in photos or a PDF and see the marks.', 'Homework is gone.'],
        ],
        'branches' => [
            'hi' => ['Kai centre: har batch, student aur staff ek branch ka; admin ko apni branch tak seemit kar sakte hain. Shuru me band.', 'Ek hi centre; "branch" shabd kahin nahi dikhta.'],
            'en' => ['Several centres: each batch, student and staff member belongs to one; an admin can be kept to their own. Off until switched on.', 'One centre; the word never shows.'],
        ],
        'daily_set' => [
            'hi' => ['Roz 10 sawaal: student ki galtiyon aur kamzor chapters se.', 'Daily revision gayab.'],
            'en' => ['Ten questions a day from each student\'s mistakes and weak chapters.', 'Daily revision is gone.'],
        ],
        'group_tests' => [
            'hi' => ['Ek paper sab ek samay par: students ya staff banate hain.', 'Group tests gayab.'],
            'en' => ['One paper sat together at a set time, made by students or staff.', 'Group tests are gone.'],
        ],
        'notebook' => [
            'hi' => ['Bookmark, "samajh gaya", galat sawaal dobara, notebook se practice.', 'Notebook aur retry gayab.'],
            'en' => ['Bookmarks, "understood", retrying the questions missed, practice from the notebook.', 'The notebook and retries are gone.'],
        ],
        'progress' => [
            'hi' => ['Chapter map, speed aur accuracy, dashboard par "revise karne wale chapters".', 'Progress map gayab.'],
            'en' => ['The chapter map, speed and accuracy, and "Chapters to revise" on the dashboard.', 'The progress map is gone.'],
        ],
        'doubts' => [
            'hi' => ['Students sawaal par teacher se doubt poochte hain; staff jawab dete hain.', 'Doubts gayab.'],
            'en' => ['Students ask a teacher about a question; staff answer.', 'Doubts are gone.'],
        ],
        'chat' => [
            'hi' => ['App ke andar baat-cheet: teacher, student, parent, office. Mobile/email nahi dikhta.', 'Messages gayab.'],
            'en' => ['Conversations inside the app between teachers, students, parents and the office. No mobile or email shown.', 'Messages are gone.'],
        ],
        'badges' => [
            'hi' => ['Niyam se milne wale badge: pehla test, lagataar din, full marks, pehla rank, lectures dekhe.', 'Badges gayab; jo mile the woh rehte hain.'],
            'en' => ['Badges earned by rule: first test, days in a row, full marks, first place, lectures watched.', 'Badges are gone; those earned are kept.'],
        ],
        'signin_news' => [
            'hi' => ['Login karte hi ek window jisme pichhli baar dekhne ke baad ki nayi khabar: student/parent ka inbox, staff ki bell. Har login par ek baar, sirf jab kuch naya ho. Test ke beech kabhi nahi.', 'Login par window nahi aati; inbox aur bell waise hi.'],
            'en' => ['A window at sign-in with what came since the person last looked: a student\'s or parent\'s inbox, a staff member\'s bell. Once per sign-in, only when there is news. Never during a test.', 'No window at sign-in; the inbox and the bell are as before.'],
        ],
        'demo' => [
            'hi' => ['Website par "Try the app": koi bhi bina sign-up, bina code, bina kuch bhare student side dekh sakta hai aur ek chhota demo test de sakta hai. Uska kuch save nahi hota. Sawaal admin Settings > Demo mein chunta hai.', 'Demo gayab; homepage par "Try the app" nahi dikhta.'],
            'en' => ['"Try the app" on the website: anyone looks round the student side and sits a short demo test with no sign-up, no code and nothing typed. Nothing about them is kept. The admin chooses the questions under Settings > Demo.', 'The demo is gone; the homepage offers no "Try the app".'],
        ],
        'result_stats' => [
            'hi' => ['Result me har question par uska level, aur jitne students ne diya unme se kitne % ne attempt kiya aur kitne % ne sahi kiya. Sirf ginti, naam kabhi nahi.', 'Result par level aur doosron ke percentages gayab.'],
            'en' => ['On a result, each question\'s level and, of the students who sat it, the share who attempted it and who got it right. Counts only, never a name.', 'Levels and other students\' shares are gone from results.'],
        ],
        'leaderboard' => [
            'hi' => ['Result par rank aur percentile, mock leaderboard, group standings.', 'Rank aur leaderboard gayab.'],
            'en' => ['Rank and percentile on results, the mock leaderboard and group standings.', 'Ranks and leaderboards are gone.'],
        ],
        'exam_center' => [
            'hi' => ['Computer-based exam jaisi test screen (desktop par).', 'Har paper Modern screen par.'],
            'en' => ['The computer-based exam\'s own test screen (on a computer).', 'Every paper uses the Modern screen.'],
        ],
        'paper_builder' => [
            'hi' => ['Editor, admin aur teacher bank se DPP ya paper banakar print / PDF karte hain, key aur Set B ke saath.', 'Papers to print gayab.'],
            'en' => ['Editors, admins and teachers build a DPP or paper from the bank and print it or save it as PDF, with a key and a Set B.', 'Papers to print are gone.'],
        ],
        'notes' => [
            'hi' => ['Staff ke upload kiye notes, DPP, worksheet jo students site par padhte hain.', 'Notes students aur staff sabke liye gayab.'],
            'en' => ['Notes, DPPs and worksheets staff upload and students read on the site.', 'Notes are gone for students and staff.'],
        ],
        'posters' => [
            'hi' => ['Dashboard aur test lists ke upar ghoomti tasveerein.', 'Posters gayab.'],
            'en' => ['Pictures that turn at the top of the dashboard and test lists.', 'Posters are gone.'],
        ],
        'ai_teacher' => [
            'hi' => ['Students ke liye AI: "Explain with AI", milta-julta sawaal, test review, weekly plan. AI helpers me key chahiye.', 'AI teacher gayab.'],
            'en' => ['AI for students: Explain with AI, a similar question, the test review, the weekly plan. Needs a key under AI helpers.', 'The AI teacher is gone.'],
        ],
        'own_dpp' => [
            'hi' => ['Student AI se kisi chapter ka apna DPP banwata hai (level, kitne sawaal, kis tarah ke); doosra AI har sawaal khud hal karta hai, sirf jin par dono sahmat hon wahi rehte hain; student turant karta hai aur result dekhta hai. Question bank me kabhi nahi jaata. Din me kitne, ye Feature access me.', 'Students ka "Make new" aur "My DPPs" gayab; teacher ke DPP aur DPP files waise hi.'],
            'en' => ['A student asks the AI for their own DPP of a chapter (level, length, kinds); a second AI solves each question and only those both agree on are kept; the student does it at once and sees the result. Never in the question bank. How many a day is under Feature access.', 'Students\' "Make new" and "My DPPs" are gone; teachers\' DPPs and DPP files stay.'],
        ],
        'ai_ask' => [
            'hi' => ['AI teacher ka apna page: student koi bhi padhai ka sawaal likh kar ya photo se pooche, AI step by step samjhaye; jawab teacher ko doubt bana kar bhej sake. Baatcheet 6 mahine rehti hai, office padh sakta hai. Test chalte waqt band. AI teacher (students) on hona chahiye.', 'AI teacher page aur admin ka AI teacher chats gayab; Explain with AI jaise helpers chalte rehte hain.'],
            'en' => ['The AI teacher\'s own page: a student asks any study question, typed or as a photo, and the AI explains step by step; an answer can go on to a teacher as a doubt. Conversations are kept six months and the office can read them. Closed while a test is running. Needs AI teacher (students) on.', 'The AI teacher page and the admin\'s AI teacher chats are gone; Explain with AI and the other helpers stay.'],
        ],
        'ai_generator' => [
            'hi' => ['AI draft sawaal likhta hai; staff review karke bank me daalte hain.', 'AI generator gayab.'],
            'en' => ['AI writes draft questions for staff to review before they reach the bank.', 'The AI generator is gone.'],
        ],
        'ai_fixer' => [
            'hi' => ['AI bank jaanchta hai (wording, LaTeX, solution, key, figure) aur fix sujhata hai; PDF import bhi isi par.', 'AI checker aur PDF import gayab.'],
            'en' => ['AI checks the bank (wording, LaTeX, solutions, keys, figures) and proposes fixes; the PDF import rests on it.', 'The AI checker and the PDF import are gone.'],
        ],
        'plans' => [
            'hi' => ['Paid plans, checkout aur receipt: users test khareedte hain.', 'Kuch nahi bikta; jo plan khareede ja chuke woh khatam hone tak chalte hain.'],
            'en' => ['Paid plans, checkout and receipts: users buy tests.', 'Nothing is on sale; plans already bought run until they end.'],
        ],
        'coupons' => [
            'hi' => ['Checkout par discount code, aur plan shuru karne wale redeem code. Plans on hone chahiye.', 'Codes nahi chalte.'],
            'en' => ['Discount codes at checkout and codes that start a plan. Needs plans on.', 'Codes are refused.'],
        ],
        'blog' => [
            'hi' => ['Public site par articles.', 'Blog gayab.'],
            'en' => ['Articles on the public site.', 'The blog is gone.'],
        ],
        'course_pages' => [
            'hi' => ['Har course ka public page.', 'Course pages gayab.'],
            'en' => ['A public page for each course.', 'Course pages are gone.'],
        ],
        'pricing' => [
            'hi' => ['Plans aur daam ka public page (plans on hone chahiye).', 'Pricing page gayab.'],
            'en' => ['The public page of plans and prices (needs plans on).', 'The pricing page is gone.'],
        ],
        'calendar' => [
            'hi' => ['Chhuttiyan, exam, events; chhutti ke din classes band.', 'Calendar gayab.'],
            'en' => ['Holidays, exams and events; on a holiday the classes are off.', 'The calendar is gone.'],
        ],
        'ptm' => [
            'hi' => ['Parent-teacher meeting: parents har teacher ke saath samay book karte hain; ek din pehle reminder. Parents bhi on hone chahiye.', 'PTM gayab.'],
            'en' => ['Parent-teacher meetings: parents book a time with each teacher; a reminder the day before. Needs parents on.', 'Meetings are gone.'],
        ],
        'bulk' => [
            'hi' => ['Admin ek notice ya email bahut logon ko bhejta hai.', 'Message to many gayab.'],
            'en' => ['Admins send one notice or email to many.', 'Message to many is gone.'],
        ],
        'contact' => [
            'hi' => ['Public Contact form, teacher accounts ka Help & support form, aur unka inbox.', 'Contact page, teachers ka support form aur inbox gayab; call aur WhatsApp ke number dikhte rehte hain.'],
            'en' => ['The public Contact form, the teacher accounts\' Help & support form, and their inbox.', 'The Contact page, the teachers\' support form and the inbox are gone; the call and WhatsApp numbers still show.'],
        ],
    ],

    // ---- Feature access values: [what, how the value reads] ---------------------------
    'access' => [
        'tests' => [
            'hi' => ['Kitne test de sakta hai: account ke liye roz, guest ke liye kul milakar. Daily set aur class test nahi gine jaate.', 'Ginti. Khaali = jitne chahe.'],
            'en' => ['How many tests: a day for an account, in all for a guest. The daily set and class tests do not count.', 'A number. Empty means as many as wanted.'],
        ],
        'first_chapter_only' => [
            'hi' => ['Sirf exam ka pehla chapter khula (chakhne ke liye).', 'Haan = sirf pehla chapter.'],
            'en' => ['Only the exam\'s first chapter is open (a taste).', 'Yes means the first chapter only.'],
        ],
        'multi_chapter' => [
            'hi' => ['Ek practice test me kai chapter chunna.', 'Nahi = ek test me ek chapter.'],
            'en' => ['Several chapters in one practice test.', 'No means one chapter a test.'],
        ],
        'max_questions' => [
            'hi' => ['Practice test me sabse zyada kitne sawaal.', 'Ginti. Khaali = pattern jitne.'],
            'en' => ['The most questions in a practice test.', 'A number. Empty means as the pattern sets.'],
        ],
        'mock_papers' => [
            'hi' => ['Full mock papers de sakta hai.', 'Nahi = sirf practice.'],
            'en' => ['May sit full mock papers.', 'No means practice only.'],
        ],
        'retry_practice' => [
            'hi' => ['Galat sawaal dobara karna aur notebook se practice (Control Panel ka Notebook bhi on ho).', 'Haan / Nahi.'],
            'en' => ['Retry the questions missed and practise from the notebook (Notebook must be on in the Control Panel).', 'Yes or no.'],
        ],
        'solutions' => [
            'hi' => ['Answer review me har sawaal ka hal dikhe.', 'Nahi = sirf sahi jawab, hal nahi.'],
            'en' => ['Solutions in the answer review.', 'No means the right answer without the solution.'],
        ],
        'leaderboard' => [
            'hi' => ['Rank, percentile aur leaderboard.', 'Haan / Nahi.'],
            'en' => ['Rank, percentile and the leaderboard.', 'Yes or no.'],
        ],
        'exam_center' => [
            'hi' => ['Exam Center test screen chun sakta hai.', 'Nahi = sirf Modern screen.'],
            'en' => ['May choose the Exam Center screen.', 'No means the Modern screen only.'],
        ],
        'ai_per_day' => [
            'hi' => ['AI teacher se roz kitne jawab (AI key aur Control Panel ka AI teacher chahiye).', 'Ginti. 0 = nahi. Khaali = koi seema nahi (kharcha badh sakta hai).'],
            'en' => ['AI teacher answers a day (needs an AI key and the AI teacher on).', 'A number. 0 means none. Empty means no limit (cost can grow).'],
        ],
        'doubts_per_day' => [
            'hi' => ['Roz teacher se kitne doubt pooch sakta hai.', 'Ginti. 0 = nahi.'],
            'en' => ['Doubts to a teacher a day.', 'A number. 0 means none.'],
        ],
        'progress' => [
            'hi' => ['Progress map aur kamzor chapters.', 'Haan / Nahi.'],
            'en' => ['The progress map and weak chapters.', 'Yes or no.'],
        ],
        'daily_set' => [
            'hi' => ['Roz ka 10 sawaal wala revision set.', 'Haan / Nahi.'],
            'en' => ['The daily revision set of ten questions.', 'Yes or no.'],
        ],
        'group_tests' => [
            'hi' => ['Roz kitne group test bana sakta hai (group test me baithna ek test gina jaata hai).', 'Ginti. 0 = nahi bana sakta. Khaali = koi seema nahi.'],
            'en' => ['Group tests made a day (sitting one counts as a test).', 'A number. 0 means none. Empty means no limit.'],
        ],
        'devices' => [
            'hi' => ['Ek saath kitne devices par sign in. Seema par naye sign-in par poochha jaata hai kaunsa device hataye.', 'Ginti. Khaali = koi seema nahi.'],
            'en' => ['Devices signed in at once. At the limit a new sign-in asks which device to sign out.', 'A number. Empty means no limit.'],
        ],
        'notes' => [
            'hi' => ['Study notes, DPP aur worksheets padhna (Control Panel ka Study notes bhi on ho). Batch ke notes ke liye batch me hona bhi zaroori.', 'Nahi = notes band dikhte hain aur plan ka raasta.'],
            'en' => ['Read study notes, DPPs and worksheets (Study notes on in the Control Panel). A batch\'s notes also need the batch.', 'No means the notes show locked, with the way to a plan.'],
        ],
        'own_dpp' => [
            'hi' => ['Din me kitne apne DPP AI se bana sakta hai. Ye AI teacher ke jawabon me nahi ginte. Guest 0, free user 1, institute student 5, plan 5.', 'Ek ginti; 0 matlab nahi. Naya plan shuru me 5.'],
            'en' => ['How many own DPPs a day the AI may write for them. They do not use AI teacher answers. Guest 0, free user 1, institute student 5, a plan 5.', 'A count; 0 is none. A new plan starts at 5.'],
        ],
        'lectures' => [
            'hi' => ['Woh recorded lectures jo "sab students ke liye" hain (kisi batch ke nahi). Batch ke lecture us batch ke students ko waise bhi milte hain.', 'Haan / Nahi. Naya plan shuru me Nahi.'],
            'en' => ['Recorded lectures put up for every student (not for one batch). A batch\'s lectures reach its students anyway.', 'Yes or no. A new plan starts at no.'],
        ],
    ],
];
