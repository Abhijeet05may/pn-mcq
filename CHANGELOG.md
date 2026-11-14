# Changelog

What changed in each version of the app, newest first. The version
itself is in `config/version.php`; every installed copy shows it on the
super admin's dashboard and in the staff footer.

When updating a client's copy: upload the new files, then open
`pn_db_update.php` if the release lists a migration (see `INSTALL.md`).

## 1.1.0 — 15 November 2026

**Migration 032** (run `pn_db_update.php`).

- Courses: the exams and classes a copy teaches are now a list the
  super admin keeps (Super admin, Courses): name, short name, badge,
  colour, group and the subjects each teaches. Renaming a course changes
  it everywhere at once; one in use is switched off, not deleted. The
  four existing exams are carried over as they were.
- The exam list is no longer written in the code (`CATEGORIES` is gone).
- Staff limits: the super admin can cap active admins and editors
  (Super admin, Admins).
- Course colours are generic (green, blue, purple, orange, rose,
  indigo, gold, grey).

## 1.0.0 — 15 November 2026

The first numbered version: everything built up to migration 031.

- Question bank with four question types, Word import, revisions,
  recycle bin and the AI helpers (generator, fixer, studio).
- Test engine with the Modern and Exam Center screens, resumable
  papers, server-side marking and JEE Advanced part marks.
- Student accounts, guests, sign-in codes, Google sign-in, consent and
  the personal-data rights of the DPDP Act.
- Daily revision set, notebook, doubts, group tests, posters.
- Feature access per kind of student, paid plans, online payment
  (Razorpay, PayU), offer and redeem codes.
- Public site: homepage, feature pages, blog and contact form.
- Install kit: `install.php` sets up a new copy on an empty database;
  `lib/Migrator.php` runs migrations for both install and update.
