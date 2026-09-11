# Physics Navigator MCQ Portal - Deployment Guide

This guide is written for anyone deploying the Physics Navigator MCQ portal to a shared hosting environment like Hostinger. Follow these instructions carefully to ensure a secure, working installation.

## 1. Before You Upload

- Ensure you have a copy of the **KaTeX** library folder to hand. It is gitignored and needs to be placed at `assets/vendor/katex/`. Without it, math equations will render as raw LaTeX.
- Ensure your repository is clean and all tests are passing.
- **Never** upload `config/credentials.local.php`.

## 2. Database Setup

1. In your hosting control panel (e.g., Hostinger hPanel), create a new MySQL/MariaDB database and a user. Note down the **host**, **database name**, **username**, and **password**.
2. Open phpMyAdmin and import the `migrations/001_schema.sql` file.
3. Confirm that the tables have been created and that the `admin_users` table contains one seeded row (`admin` / `changeme`).

## 3. Uploading Files

Upload the entire repository to your `public_html` (or equivalent document root), **except** for the following:

- `config/credentials.local.php` (never upload this)
- `migrations/` (you already ran the SQL)
- `tools/` (these are local development scripts)
- `.git/` (never expose your version control history)

**Separately**, upload your downloaded KaTeX folder to `assets/vendor/katex/`.

## 4. Credentials Configuration

1. On the server, copy `config/credentials.sample.php` to `config/credentials.php`.
2. Edit `config/credentials.php` and fill in the live database details you created earlier.
3. **Generate a new `app_key`** (a long, random string). Do not reuse your local development key.
4. Leave `sync_secret` as `null` (this is configured in a later phase).

## 5. File Permissions

The `uploads/` directory and its five subfolders must be writable by the web server:
- `uploads/questions`
- `uploads/solutions`
- `uploads/options`
- `uploads/passages`
- `uploads/temp`

Typically, setting permissions to `755` is sufficient on Hostinger. If uploads still fail, try `775`. Nothing else in the application requires write access.

## 6. First-Run Checks and Post-Install

Follow this exact order once files are uploaded:

1. **Run Diagnostics**: Navigate to `https://yourdomain.com/setup_check.php` in your browser. Ensure every check passes (green).
2. **Delete Diagnostics**: Once verified, **delete `setup_check.php` immediately**.
3. **Initial Login**: Sign in at `/admin/` using the seeded credentials: `admin` / `changeme`.
4. **Secure the Admin**: Change the admin password immediately.
5. **Create Accounts**: Create your own permanent admin account and an editor account.
6. **Verify End-to-End Functionality**:
   - Create one chapter and write one question by hand via the editor panel.
   - Take a practice test as a student end-to-end.
   - Confirm the result page matches what is shown in `admin/attempt_view.php`.
   - Print a report sheet from the live server.
   - Import a small `.docx` file and confirm images display correctly.
   - **Crucial**: Open the site on a phone using mobile data and take a test to verify real-world network performance and responsive layout.

## 7. Troubleshooting Common Hostinger Issues

- **PHP Version**: Must be set to **8.0 or later** in hPanel. The code uses modern PHP features and will crash on 7.4.
- **Upload Limits**: If large `.docx` imports silently fail, you need to raise `upload_max_filesize` and `post_max_size` in your PHP configuration. `post_max_size` must be larger than `upload_max_filesize`.
- **Timeouts**: If importing a massive file (e.g., 400+ questions) dies halfway, increase your `max_execution_time`.
- **Images 404ing**: If images upload but return 404 when viewed, it's almost always a strict `.htaccess` rule in `uploads/` blocking them. The bundled `.htaccess` uses LiteSpeed-compatible directives, but server-level security rules can sometimes interfere.
