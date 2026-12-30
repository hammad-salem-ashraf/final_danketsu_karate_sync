# Danketsu Karatedo Management System

Native PHP 8.2+ and MySQL 8+ dojo management application. The responsive design uses navy, blue, sky blue, white, and cool gray. Exactly four primary roles are seeded: Super Administrator, Dojo Administrator, Instructor, and Student / Parent / Guardian.

## Requirements

- PHP 8.2+ with PDO MySQL, `mbstring`, and `fileinfo`
- MySQL 8+
- Apache (XAMPP, WAMP, Laragon, or Linux hosting)

## UI framework

The interface uses the official Bootstrap 5.3.9 CSS and JavaScript bundle from jsDelivr, with custom navy, blue, sky-blue, white, and cool-gray theme styling. Bootstrap 6.0 documentation currently returns 404, so this project uses the published 5.3 release instead. CDN access is required for the framework assets and Chart.js.

## Install locally

1. Copy this directory into the local web root (for XAMPP, `htdocs`).
2. Start Apache and MySQL.
3. Import the consolidated `database/danketsu_karatedo.sql` using phpMyAdmin or the MySQL client. It includes all tables, account usernames, and student documents.
4. Copy `config/settings.example.php` to `config/settings.php` and set the local database host, port, database, username, and password. The local file is excluded from version control.
5. Create the first Super Administrator from PowerShell. Enter the password through a secure prompt (not in command history):

   ```powershell
   $env:DANKETSU_ADMIN_NAME = 'Dojo Owner'
   $env:DANKETSU_ADMIN_USERNAME = 'dojo-owner'
   $env:DANKETSU_ADMIN_EMAIL = 'owner@example.org'
   $secure = Read-Host 'Initial password (6+ characters)' -AsSecureString
   $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
   try {
     $env:DANKETSU_ADMIN_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)
     php scripts\create-super-admin.php
   } finally {
     [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)
     Remove-Item Env:DANKETSU_ADMIN_PASSWORD,Env:DANKETSU_ADMIN_NAME,Env:DANKETSU_ADMIN_USERNAME,Env:DANKETSU_ADMIN_EMAIL -ErrorAction SilentlyContinue
   }
   ```

   If PHP is not on `PATH`, run the XAMPP PHP executable (for example, `C:\xampp\php\php.exe`) instead. The setup command refuses to create an administrator if any user already exists, uses a database lock to prevent concurrent first-account creation, stores only a password hash, and requires a password change at first login.
6. Open the project URL in a browser and sign in with the new account.

## Implemented workflows

- Role-confirmed sign-in using a unique username or email plus password, CSRF-protected state changes, session ID rotation, 30-minute inactivity timeout, secure logout, and forced initial password change. The selected role must match the stored account role.
- Four-role account creation, suspension/reactivation, one-time temporary-password reset, and branch-scoped user management.
- Unique usernames are required when an administrator creates an account; use 3–20 letters, numbers, dots, underscores, or hyphens. Existing accounts can sign in with their email.
- Passwords must be at least 6 characters and contain a letter and a number.
- Database-backed, role/branch-scoped dashboard counts, belt distribution, student registrations, monthly revenue, expenses, and outstanding dues.
- Student registration with generated `DKK-YYYY-NNNN` IDs, student search and filters, profile/history view, demographic editing, and membership status changes.
- Optional karateka profile-photo upload during registration and from the student profile; private student document upload, viewing/downloading, replacement, and deletion for membership cards, certificates, identity, medical, consent, competition, and other records.
- Create/list flows for instructors with generated IDs, dojo classes with roster enrollment, branches, competitions, and audience/branch-targeted announcements.
- Attendance recording with class enrollment checks, duplicate prevention/update, and class/instructor/branch-scoped views.
- Grading examination scheduling, result recording, and transactional belt promotion approval with belt-history and audit-log updates.
- RWF fee records with due amounts, partial payments, transaction-generated receipts, outstanding balance tracking, and branch-restricted expense recording.
- Responsive Bootstrap UI with themed navigation, breadcrumbs, cards, buttons, alerts, badges, form controls, tables, mobile layout, and dashboard charts.

## Security and operations

- Database access uses PDO prepared statements. Do not commit `config/settings.php`; configure HTTPS in production so session cookies use the secure flag.
- Student uploads accept JPEG, PNG, WebP, and PDF files with server-side MIME validation and size limits. Files are stored under `uploads/students`, blocked from direct web access, and streamed only through authenticated, student/branch-scoped routes. Student/guardian users can manage their own uploads; administrators can manage records in their authorized scope. Public self-sign-up is not enabled.
- `database/danketsu_karatedo.sql` is the single complete schema for fresh installs. Do not import it over an existing populated database; back up existing data before any schema upgrade.
- Pin and review frontend CDN versions during deployment; for offline hosting, vendor Bootstrap and Chart.js locally and adjust the asset references.
- Keep PHP, MySQL, and the host OS patched. Back up the database before upgrades.
- Notification delivery, password-reset email, certificate generation, spreadsheet exports, QR scanning, and database backup/restore are not implemented yet. Student document uploads store user-provided files; they do not generate official certificates or membership cards.
- Parent/guardian accounts currently link to one student record; multi-child parent linking, class calendars, competition participant/result workflows, and general reporting exports remain unfinished.

## Verification status

Changed PHP files pass PHP syntax checks and PHP language-server diagnostics. The configured local database contains the consolidated username and student-document schema. Local HTTP smoke tests passed for role-validated sign-in and for registration photos and document upload, private view/download, replacement, and deletion. Test records were removed afterward; complete application workflows should still be verified in the deployment environment before production use.
