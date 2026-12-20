# DoseBuddy — Elder Care & Family Medicine Dose Tracker

A simple, accessible medicine tracker: patients record doses with one tap,
a family caregiver can monitor adherence, and stock/refill warnings stop
medicines running out silently.

> DoseBuddy only records what the user reports. "Taken" means the button was
> tapped; it does not verify ingestion. It never diagnoses, recommends
> medicines, changes doses, or tells anyone to double a missed dose.

## Run it locally (2 minutes, no MySQL needed)

You need PHP 8+. From this folder:

```bash
php -S localhost:8000 -t public
```

Open http://localhost:8000 — register as a patient, add a medicine, tap
**Taken**. Data is stored in `data/dosebuddy.sqlite` (created automatically).
Use synthetic names for testing, e.g. "Test Tablet 10 mg".

Demo script: register patient → add medicine (morning + evening, stock 6,
warn at 5) → dashboard → Taken (stock drops, Undo restores it) → Caregiver
page → invite a second email → log out, register that email as caregiver →
open the invitation link → view the patient's day.

## What's included (trimmed to the important parts)

Kept: registration/login/logout, password reset, hashed passwords, secure
sessions, login rate-limiting, CSRF + prepared statements, medicine CRUD
(medicines + supplements), Morning/Afternoon/Evening/Bedtime schedules,
one-tap Taken/Missed/Undo, duplicate-dose prevention, history, dashboard
(adherence %, pending/completed/overdue), stock deduction + low/out-of-stock
warnings (~3 days left), refill recording, one caregiver per patient via
secure invitation with view/manage/alert permissions, overdue alerts,
browser reminders with optional sound (max 3 per dose), offline indicator +
queued actions that sync later, per-user timezone with UTC storage,
large-text responsive UI.

Removed / simplified on purpose (not compulsory for a working demo):
- Email/push delivery is optional (`MAIL_ENABLED` + `cron/reminders.php`);
  in-app alerts and browser notifications are the default. In demo mode,
  reset/invitation links are shown on screen instead of emailed.
- No separate admin panel, no multi-caregiver, no reports/PDF export,
  no drug-interaction checks (that would be medical advice — out of scope).

## Deploy to cPanel (PHP + MySQL)

1. Create a MySQL database + user in cPanel; import `database/schema.sql`
   in phpMyAdmin (optional — the app also creates tables itself).
2. Copy `config.example.php` to `config.php`, fill in DB details and
   `APP_URL` (your https URL), set `MAIL_ENABLED` to `true` if mail works.
3. Upload the project; point the domain/subdomain document root at `public/`
   if possible, otherwise upload `public/` contents to `public_html` and keep
   `app/`, `data/`, `config.php` outside the web root.
4. Enable HTTPS (AutoSSL). Add a cron job every 15 minutes:
   `php /home/USER/dosebuddy/cron/reminders.php`
5. Do **not** deploy PHP/MySQL to Vercel directly — it needs PHP hosting.

## Folder structure

```
dosebuddy/
├── public/            <- web root (only this folder should be public)
│   ├── index.php      <- all pages/routes
│   └── assets/        <- app.css, app.js (offline queue + reminders)
├── app/bootstrap.php  <- config, DB, security, dose/stock rules
├── database/schema.sql
├── cron/reminders.php <- optional background reminders (bounded, max 3)
├── docs/              <- architecture/plan, testing & security, deployment
├── data/              <- SQLite file for local demo (not for production)
├── config.example.php
└── tests/smoke_test.py
```

## Test

```bash
php -S localhost:8000 -t public &   # in another terminal:
python3 tests/smoke_test.py
```

See `docs/TESTING_AND_SECURITY.md` for the full checklist.
