# Changelog

What changed in each version of the app, newest first. The version
itself is in `config/version.php`; every installed copy shows it on the
super admin's dashboard and in the staff footer.

When updating a client's copy: upload the new files, then open
`pn_db_update.php` if the release lists a migration (see `INSTALL.md`).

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
