# Installing and updating a client's copy

Each client (a coaching institute, a school, an exam coaching) gets its
own copy of the app on its own hosting, with its own database. Nothing
is shared between copies. This is the checklist for setting one up and
for updating it later.

Roles on every copy: **one super admin** (you, or whoever you hand it
to), **one admin** for the client by default (the super admin may add
more, up to the staff limit), a few **editors**, and the students.

---

## What the client's hosting needs

- PHP **8.0 or newer** (set it in the hosting panel)
- MariaDB **10.2 or newer** (Hostinger and XAMPP both have it)
- PHP extensions: `pdo_mysql`, `mbstring`, `json`, `openssl`, `zip`,
  `dom`. Wanted: `curl` (AI, Google sign-in, payments), `gd`.
- SSL switched on for the domain (students sign in)
- Cron jobs (most shared hosting has them)

`install.php` checks all of this and says what is missing.

---

## 1. Build the zip (on your computer)

```
php tools/build_release.php
```

It writes `../pn-mcq-releases/pn-mcq-<version>.zip`, with the app and
nothing private (no credentials, no tools, no logs, no uploaded
pictures). KaTeX must be in `assets/vendor/katex/` first; the builder
stops if it is not.

---

## 2. A new client

1. **Database.** In the hosting panel (Hostinger: Databases,
   Management) create a database and a user with a password. Note the
   host, database name, user and password.
2. **Files.** In File Manager open the site's folder (`public_html`,
   or a subfolder such as `public_html/test`), upload the zip, extract
   it there, and delete the zip.
3. **Install.** Open `https://their-domain/install.php` (with the
   subfolder, if any):
   - the server check must show no "Needs fixing";
   - enter the database login: the page tests it and writes
     `config/credentials.php` (if the server will not let it, it shows
     the text to paste into that file yourself);
   - enter the institute's name, a short name, a contact email, and
     the super admin's username and password;
   - press **Install**.
4. **Delete the installer** with the button on the last screen (or
   delete `install.php` in File Manager).
5. **Keep a private copy of `config/credentials.php`.** Its app key
   encrypts stored keys and signs links; it cannot be made again.
6. **Cron jobs** (Hostinger: Advanced, Cron Jobs). The last install
   screen shows the exact paths:
   - every night: `php /home/.../cron/backup.php`
   - every five minutes: `php /home/.../cron/mail.php`
7. **Sign in** at `https://their-domain/super/login.php` and set up:
   - **Site profile** first: the kind of institute (JEE/NEET, school,
     government exams, one subject, other). It sets up the subjects and
     courses, a practice pattern for each course, and the institute's
     name and one line about it, which the AI helpers and the public
     pages use. Review the changes before applying; it can be run again;
   - **App details**: logo, phone, WhatsApp, email, address, Grievance
     Officer;
   - **Sign-in & email**: outgoing email (SMTP), student sign-in mode,
     the site address (filled in by the installer; check it);
   - **Admins**: the client's admin account, and the staff limits if
     the client's package has them;
   - **AI** (optional): provider and key;
   - as admin: exam patterns and marking, feature access, plans and
     payment settings, if the client sells plans.
   - as admin: **Course pages**, one public page per course (check its
     facts against the official notice; a page is published only with
     the date they were checked).
8. **Check it end to end**: make a chapter and one question, sit a
   test as a student, compare the result with `admin/attempt_view.php`,
   import a small `.docx`, and open the site on a phone on mobile data.

Write down for each client: domain, folder, version installed, date,
database name (never the password here).

---

## 3. Updating a client

1. Build the new zip (`php tools/build_release.php`). Read
   `CHANGELOG.md` for that version: does it add a migration, or remove
   a file?
2. **Back up first**: super admin, Backup (download), or Export in
   phpMyAdmin.
3. Upload the zip to the site's folder and extract it **over** the old
   files. Credentials, uploaded pictures and logs are not in the zip, so
   they stay as they are.
4. Delete `install.php` again (it came with the zip; on an installed
   site it does nothing, but it should not sit there), and any file the
   changelog says was removed.
5. If the release has a migration: upload `pn_db_update.php` by hand,
   open `https://their-domain/pn_db_update.php?key=...&dry=1` to see
   what will run, then without `&dry=1` to run it. Delete the file.
6. Check the version on the super admin's dashboard, and sit one test.

---

## When something goes wrong

- **The site shows an error before installing.** Expected: there is no
  `config/credentials.php` yet. Open `install.php`.
- **"The database already has tables."** The installer only fills an
  empty database, so it can never overwrite a site in use. Use a new
  database, or empty this one in phpMyAdmin if it holds nothing needed.
- **The install stopped half way.** Empty the database (phpMyAdmin:
  select every table, Drop), fix what the message said, open
  `install.php` again.
- **Large Word imports fail.** Raise `upload_max_filesize` and
  `post_max_size` (the second larger than the first), and
  `max_execution_time` for very long files.
- **Pictures upload but do not show.** A server-level security rule is
  usually overriding `uploads/.htaccess`; ask the host.
- **A cron job does nothing.** Use the PHP path the hosting panel shows;
  run it once by hand from the panel to see its message.
