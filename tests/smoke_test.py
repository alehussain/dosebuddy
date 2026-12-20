#!/usr/bin/env python3
"""DoseBuddy smoke test (synthetic data). Start the app first:
   php -S localhost:8000 -t public
Then: python3 tests/smoke_test.py [base_url]"""
import re, sys, time, urllib.request, urllib.parse, http.cookiejar

BASE = sys.argv[1] if len(sys.argv) > 1 else "http://localhost:8000/index.php"
stamp = str(int(time.time()))

def client():
    jar = http.cookiejar.CookieJar()
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))

def call(op, action, data=None):
    url = f"{BASE}?action={action}"
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    with op.open(url, body) as r:
        return r.read().decode()

def csrf(html):
    return re.search(r'name="csrf" value="([a-f0-9]+)"', html).group(1)

def check(name, cond):
    print(("PASS" if cond else "FAIL"), name)
    if not cond: sys.exit(1)

patient, caregiver, stranger = client(), client(), client()
p_email, c_email = f"patient{stamp}@example.test", f"care{stamp}@example.test"

h = call(patient, "register")
h = call(patient, "register", {"csrf": csrf(h), "name": "Test Patient", "email": p_email,
        "password": "password123", "role": "patient", "timezone": "Asia/Karachi"})
check("patient registers", "Add medicine" in h or "Medicines" in h)

h = call(patient, "medicine_form", {"csrf": csrf(call(patient, "medicine_form")),
        "name": "Test Tablet", "type": "medicine", "dosage": "1 tablet",
        "slot_morning": "1", "time_morning": "08:00", "stock_qty": "6",
        "low_stock_threshold": "5", "notes": "synthetic"})
check("medicine added, stock 6", "Test Tablet" in h and "<strong>6</strong>" in h)

h = call(patient, "dashboard")
dose_id = re.search(r'name="dose_id" value="(\d+)"', h).group(1)
check("today's dose on dashboard", "Test Tablet" in h and "Taken" in h)

h = call(patient, "dose", {"csrf": csrf(h), "dose_id": dose_id, "status": "taken"})
check("taken recorded", "Taken recorded" in h)
h = call(patient, "medicines")
check("stock deducted to 5", "<strong>5</strong>" in h)

h = call(patient, "dashboard")  # undo, then taken again: no double deduction
h = call(patient, "dose", {"csrf": csrf(h), "dose_id": dose_id, "status": "pending"})
h = call(patient, "medicines")
check("undo restores stock to 6", "<strong>6</strong>" in h)
h = call(patient, "dashboard")
call(patient, "dose", {"csrf": csrf(h), "dose_id": dose_id, "status": "taken"})
h = call(patient, "dashboard")
call(patient, "dose", {"csrf": csrf(h), "dose_id": dose_id, "status": "taken"})  # repeat
h = call(patient, "medicines")
check("repeat Taken does not deduct twice (stock 5)", "<strong>5</strong>" in h)

# Caregiver invitation flow
h = call(patient, "caregiver", {"csrf": csrf(call(patient, "caregiver")),
        "op": "invite", "email": c_email})
token = re.search(r"accept_invite&amp;token=([a-f0-9]+)|accept_invite&token=([a-f0-9]+)", h)
token = (token.group(1) or token.group(2)) if token else None
check("invitation link created (demo mode)", bool(token))

h = call(caregiver, "register")
call(caregiver, "register", {"csrf": csrf(h), "name": "Test Caregiver", "email": c_email,
     "password": "password123", "role": "caregiver", "timezone": "Asia/Karachi"})
h = call(caregiver, f"accept_invite&token={token}")
h = call(caregiver, f"accept_invite&token={token}", {"csrf": csrf(h)})
check("caregiver linked and sees patient day", "Test Patient" in h and "Test Tablet" in h)

# Unauthorized access: a stranger must not see the patient's record
s_email = f"stranger{stamp}@example.test"
h = call(stranger, "register")
call(stranger, "register", {"csrf": csrf(h), "name": "Stranger", "email": s_email,
     "password": "password123", "role": "caregiver", "timezone": "UTC"})
try:
    h = call(stranger, "dashboard&patient_id=1")
    check("stranger cannot view patient", "Test Tablet" not in h)
except urllib.error.HTTPError as ex:
    check("stranger cannot view patient", ex.code in (403, 404))

# Wrong password rejected
bad = client()
h = call(bad, "login")
h = call(bad, "login", {"csrf": csrf(h), "email": p_email, "password": "wrong-password"})
check("wrong password rejected", "incorrect" in h)

print("\nAll smoke tests passed.")
