# DoseBuddy — Architecture & 6–8 Hour Plan (1 developer, trimmed scope)

## Architecture (simplest thing that works)

```
Browser (HTML/CSS/JS, 19px text, big buttons)
   │  normal form posts + small JSON calls (reminders, offline sync)
   ▼
public/index.php        routes/pages: auth, dashboard, medicines,
                        history, caregiver, alerts, settings
app/bootstrap.php       PDO database, CSRF, sessions, authorization,
                        dose transitions + stock rules (single source)
   ▼
MySQL on cPanel  (SQLite file for instant local demo — same code, PDO)
cron/reminders.php      optional, every 15 min, max 3 reminders/dose
```

Why this shape: no framework to learn, one entry point to explain, every
security rule in one file, and it runs on cheap PHP hosting. A framework
(Laravel etc.) is the production-hardening step, not a demo requirement.

## Key decisions to explain in a viva

- **Duplicate doses:** `UNIQUE(schedule_id, dose_date)` in the database,
  plus stock only moves on a real status transition — double-taps, retries
  and offline re-syncs cannot deduct stock twice.
- **Authorization:** every request re-checks `permission_for()` server-side.
  A `patient_id` from the browser is never trusted on its own.
- **Caregivers:** separate accounts + hashed, expiring invitation tokens.
  Passwords are never shared. One active caregiver = `UNIQUE(patient_id)`.
- **Time:** stored in UTC, shown/scheduled in the user's timezone.
- **Reminders:** bounded — due time, +30 min, +60 min, then caregiver alert
  and silence. Never endless, never claimed delivered while offline.
- **Offline:** Taken/Missed/Undo queue in `localStorage` with a UUID and
  sync on reconnect; the server transition rules make re-sync idempotent.

## Realistic plan (trimmed scope ≈ 4–5 hours to rebuild; 6–8 with polish)

| Time | Task | File(s) |
|---|---|---|
| 0:00–0:30 | Setup, schema, base CSS/layout | `database/schema.sql`, `public/assets/app.css` |
| 0:30–1:15 | Register/login/logout/reset, sessions, CSRF | `app/bootstrap.php`, `public/index.php` |
| 1:15–2:15 | Medicine CRUD + 4 daily slots | `public/index.php` |
| 2:15–3:00 | Dose generation, Taken/Missed/Undo, history | `app/bootstrap.php` |
| 3:00–3:45 | Dashboard, adherence, stock + refill alerts | `public/index.php` |
| 3:45–4:30 | Caregiver invitation + permissions | `public/index.php` |
| 4:30–5:15 | Browser reminders + offline queue/sync | `public/assets/app.js` |
| 5:15–6:00 | Security checks, smoke test, mobile pass | `tests/smoke_test.py` |
| 6:00–8:00 | Buffer: deployment to cPanel, demo data, docs/slides | `docs/` |

## Needs production hardening later

Real email/SMS/push provider, HTTPS everywhere, DB backups, audit log,
password breach checks, accessibility audit with real elderly users,
framework + automated test suite, privacy policy / data-retention rules.
