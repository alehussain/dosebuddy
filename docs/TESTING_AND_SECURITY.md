# DoseBuddy — Testing & Security

## Automated smoke test

```bash
php -S localhost:8000 -t public
python3 tests/smoke_test.py   # synthetic data only
```

Covers: register, add medicine, dashboard dose appears, Taken deducts
stock, repeat Taken does not deduct again, Undo restores stock, caregiver
invitation + acceptance, caregiver view, unauthorized patient access denied,
wrong-password login rejected.

## Manual checklist

- [ ] Register patient; log out; log in; wrong password 5× → rate-limited.
- [ ] Forgot password → reset link → old password fails, new one works.
- [ ] Add medicine with 2 slots; edit time; delete; supplement type works.
- [ ] Taken → timestamp shown, stock −1; Undo → pending, stock restored.
- [ ] Tap Taken twice quickly / refresh → still one record, stock −1 total.
- [ ] History shows today + past days; yesterday's pending becomes Missed.
- [ ] Stock at threshold / ≤3 days → low warning; stock 0 → out-of-stock
      alert for patient and caregiver; Add stock clears it.
- [ ] Invite caregiver → accept with invited email only; view-only
      caregiver cannot record doses; enabling "can manage" allows it;
      removing caregiver revokes access immediately.
- [ ] Change `patient_id` in the URL to someone else's → access denied.
- [ ] Go offline (DevTools → Network → Offline): banner shows, Taken queues,
      back online → syncs once, stock correct.
- [ ] Reminder: set a dose 1 minute ahead, enable notifications + sound;
      max 3 reminders, 30 minutes apart.
- [ ] Timezone: change it in Settings; scheduled/recorded times shift,
      stored UTC values do not.
- [ ] Mobile width: buttons still large, no horizontal scrolling.

## Security implemented

`password_hash()`/`password_verify()`, PDO prepared statements everywhere,
CSRF token on every form + sync API, output escaping with `e()`, HttpOnly +
SameSite session cookie (Secure on HTTPS), session ID regeneration on
login/register, login rate limiting (5 failures / 15 min), hashed expiring
tokens for password reset (1 h) and caregiver invitations (7 days),
server-side ownership/permission checks on every protected operation,
least-privilege caregiver permissions, deduped alerts, bounded reminders.

## Healthcare safety

Tracking only: no diagnosis, no medicine recommendations, no dose
calculation or changes, no "double the missed dose" advice. "Taken" is
labelled user-reported in the footer. Test with synthetic data only.
