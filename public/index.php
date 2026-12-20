<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$action = $_GET['action'] ?? 'dashboard';
$slots = ['morning' => 'Morning', 'afternoon' => 'Afternoon', 'evening' => 'Evening', 'bedtime' => 'Bedtime'];
$defaultTimes = ['morning' => '08:00', 'afternoon' => '13:00', 'evening' => '18:00', 'bedtime' => '22:00'];
$timezones = ['Asia/Karachi','Asia/Dubai','Asia/Kolkata','Europe/London','America/New_York','UTC'];

function layout(string $title, callable $body): void
{
    $user = current_user();
    $flash = take_flash();
    $unread = $user ? (int)(one('SELECT COUNT(*) c FROM notifications WHERE user_id=? AND is_read=0', [$user['id']])['c'] ?? 0) : 0;
    // Patient switcher: caregivers supporting 2+ patients can switch from the top menu.
    $supported = ($user && $user['role'] === 'caregiver')
        ? all_rows('SELECT u.id,u.name FROM caregivers c JOIN users u ON u.id=c.patient_id WHERE c.caregiver_id=? AND c.can_view=1 ORDER BY u.name', [$user['id']])
        : [];
    $currentPatientId = (int)($_SESSION['patient_id'] ?? 0);
    ?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · DoseBuddy</title>
<link rel="stylesheet" href="assets/app.css">
<script>try{if(localStorage.dosebuddy_theme==='dark')document.documentElement.classList.add('dark');
if(localStorage.dosebuddy_bigtext==='1')document.documentElement.classList.add('bigtext');}catch(e){}</script></head><body>
<header class="topbar"><a class="brand" href="index.php">💊 DoseBuddy</a>
<span id="offlineBadge" class="badge offline" hidden>Offline — actions will sync later</span>
<span id="syncBadge" class="badge sync" hidden></span>
<span class="viewtools"><button type="button" id="bigTextBtn" class="toolbtn" title="Bigger text">A+</button>
<button type="button" id="themeBtn" class="toolbtn" title="Dark mode">🌙</button></span>
<?php if ($user): ?><nav aria-label="Main">
<a href="index.php?action=dashboard">Today</a><a href="index.php?action=medicines">Medicines</a>
<a href="index.php?action=history">History</a><a href="index.php?action=caregiver">Caregiver</a>
<a href="index.php?action=notifications">Alerts<?= $unread ? " ($unread)" : '' ?></a>
<a href="index.php?action=settings">Settings</a>
<?php if (count($supported) > 1): ?><form method="get" action="index.php" class="switcher">
<input type="hidden" name="action" value="dashboard">
<label class="sr" for="patientSwitch">Switch patient</label>
<select id="patientSwitch" name="patient_id" onchange="this.form.submit()">
<?php foreach ($supported as $sp): ?><option value="<?= (int)$sp['id'] ?>"<?= (int)$sp['id'] === $currentPatientId ? ' selected' : '' ?>>👤 <?= e($sp['name']) ?></option><?php endforeach; ?>
</select></form><?php endif; ?>
<form method="post" action="index.php?action=logout" class="inline"><?= csrf_field() ?>
<button class="linkbtn" type="submit">Logout (<?= e($user['name']) ?>)</button></form>
</nav><?php endif; ?></header>
<main class="wrap">
<?php if ($flash): ?><div class="alert <?= e($flash[0]) ?>" role="status"><?= e($flash[1]) ?></div><?php endif; ?>
<?php $body(); ?>
<footer class="foot">DoseBuddy only records what you report. “Taken” means you tapped the button —
it does not verify the medicine was actually taken. Never double a missed dose unless your doctor told you to.</footer>
</main>
<script>window.DOSEBUDDY={csrf:<?= json_encode(csrf_token()) ?>,sound:<?= $user ? (int)$user['reminder_sound'] : 1 ?>};</script>
<script src="assets/app.js"></script></body></html>
<?php }

/* ---------------- Auth ---------------- */
if ($action === 'register') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $name = trim($_POST['name'] ?? ''); $email = strtolower(trim($_POST['email'] ?? ''));
        $pass = $_POST['password'] ?? ''; $role = ($_POST['role'] ?? 'patient') === 'caregiver' ? 'caregiver' : 'patient';
        $tz = in_array($_POST['timezone'] ?? '', $timezones, true) ? $_POST['timezone'] : 'Asia/Karachi';
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 8) {
            flash('Enter your name, a valid email, and a password of at least 8 characters.', 'error');
        } elseif (one('SELECT id FROM users WHERE email=?', [$email])) {
            flash('An account with this email already exists. Please log in.', 'error');
        } else {
            q('INSERT INTO users (name,email,password_hash,role,timezone) VALUES (?,?,?,?,?)',
              [$name, $email, password_hash($pass, PASSWORD_DEFAULT), $role, $tz]);
            $_SESSION['user_id'] = (int)db()->lastInsertId(); session_regenerate_id(true);
            flash('Welcome to DoseBuddy, ' . $name . '.');
            redirect('index.php?action=' . ($role === 'caregiver' ? 'caregiver' : 'medicines'));
        }
    }
    layout('Register', function () use ($timezones) { ?>
      <section class="card narrow"><h1>Create account</h1>
      <form method="post"><?= csrf_field() ?>
      <label>Full name <input name="name" required autocomplete="name"></label>
      <label>Email <input type="email" name="email" required autocomplete="email"></label>
      <label>Password (8+ characters) <input type="password" name="password" required minlength="8" autocomplete="new-password"></label>
      <label>I am a <select name="role"><option value="patient">Patient</option><option value="caregiver">Caregiver / family member</option></select></label>
      <label>Timezone <select name="timezone"><?php foreach ($timezones as $tz): ?><option><?= e($tz) ?></option><?php endforeach; ?></select></label>
      <button class="btn primary big" type="submit">Register</button></form>
      <p>Already registered? <a href="index.php?action=login">Log in</a></p></section>
    <?php }); exit;
}

if ($action === 'login') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $email = strtolower(trim($_POST['email'] ?? '')); $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
        $recentSql = DB_DRIVER === 'mysql'
            ? "SELECT COUNT(*) c FROM login_attempts WHERE email=? AND success=0 AND created_at >= NOW() - INTERVAL 15 MINUTE"
            : "SELECT COUNT(*) c FROM login_attempts WHERE email=? AND success=0 AND created_at >= datetime('now','-15 minutes')";
        $recent = (int)(one($recentSql, [$email])['c'] ?? 0);
        $user = one('SELECT * FROM users WHERE email=?', [$email]);
        $ok = $recent < 5 && $user && password_verify($_POST['password'] ?? '', $user['password_hash']);
        q('INSERT INTO login_attempts (email,ip,success) VALUES (?,?,?)', [$email, $ip, $ok ? 1 : 0]);
        if ($recent >= 5) flash('Too many failed attempts. Wait 15 minutes and try again.', 'error');
        elseif (!$ok) flash('Email or password is incorrect.', 'error');
        else {
            $_SESSION['user_id'] = (int)$user['id']; session_regenerate_id(true);
            redirect('index.php?action=dashboard');
        }
    }
    layout('Login', function () { ?>
      <section class="card narrow"><h1>Welcome back</h1>
      <form method="post"><?= csrf_field() ?>
      <label>Email <input type="email" name="email" required autocomplete="email"></label>
      <label>Password <input type="password" name="password" required autocomplete="current-password"></label>
      <button class="btn primary big" type="submit">Log in</button></form>
      <p><a href="index.php?action=forgot">Forgot password?</a> · <a href="index.php?action=register">Create account</a></p></section>
    <?php }); exit;
}

if ($action === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf(); session_destroy(); redirect('index.php?action=login');
}

if ($action === 'forgot') {
    $devLink = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $user = one('SELECT * FROM users WHERE email=?', [strtolower(trim($_POST['email'] ?? ''))]);
        if ($user) {
            $token = bin2hex(random_bytes(32));
            q('INSERT INTO password_resets (user_id,token_hash,expires_at) VALUES (?,?,?)',
              [$user['id'], hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + 3600)]);
            $link = (APP_URL ?: 'index.php') . '?action=reset&token=' . $token;
            send_email($user['email'], 'DoseBuddy password reset', "Reset your password (valid 1 hour): $link");
            if (!MAIL_ENABLED) $devLink = $link; // local demo only; enable mail in production
        }
        flash('If that email is registered, a reset link has been sent.');
    }
    layout('Forgot password', function () use ($devLink) { ?>
      <section class="card narrow"><h1>Reset password</h1>
      <?php if ($devLink): ?><div class="alert">Demo mode (email off): <a href="<?= e($devLink) ?>">open reset link</a></div><?php endif; ?>
      <form method="post"><?= csrf_field() ?><label>Email <input type="email" name="email" required></label>
      <button class="btn primary big">Send reset link</button></form></section>
    <?php }); exit;
}

if ($action === 'reset') {
    $token = $_GET['token'] ?? ($_POST['token'] ?? '');
    $row = $token ? one('SELECT * FROM password_resets WHERE token_hash=? AND used_at IS NULL', [hash('sha256', $token)]) : null;
    if (!$row || strtotime($row['expires_at'] . ' UTC') < time()) { flash('This reset link is invalid or expired.', 'error'); redirect('index.php?action=forgot'); }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        if (strlen($_POST['password'] ?? '') < 8) flash('Password must be at least 8 characters.', 'error');
        else {
            q('UPDATE users SET password_hash=? WHERE id=?', [password_hash($_POST['password'], PASSWORD_DEFAULT), $row['user_id']]);
            q('UPDATE password_resets SET used_at=? WHERE id=?', [gmdate('Y-m-d H:i:s'), $row['id']]);
            flash('Password changed. Please log in.'); redirect('index.php?action=login');
        }
    }
    layout('New password', function () use ($token) { ?>
      <section class="card narrow"><h1>Choose a new password</h1>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="token" value="<?= e($token) ?>">
      <label>New password <input type="password" name="password" required minlength="8"></label>
      <button class="btn primary big">Save password</button></form></section>
    <?php }); exit;
}

/* ---------------- Everything below needs login ---------------- */
$user = require_login();

if ($action === 'sync' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf(); header('Content-Type: application/json');
    $items = json_decode(file_get_contents('php://input'), true)['actions'] ?? [];
    $results = [];
    foreach (array_slice($items, 0, 100) as $it) {
        [$ok, $msg] = transition_dose($user, (int)($it['dose_id'] ?? 0), (string)($it['status'] ?? ''),
                                      isset($it['client_uuid']) ? substr((string)$it['client_uuid'], 0, 64) : null);
        $results[] = ['client_uuid' => $it['client_uuid'] ?? null, 'ok' => $ok, 'message' => $msg];
    }
    echo json_encode(['results' => $results]); exit;
}

if ($action === 'api_today') {
    header('Content-Type: application/json');
    [$patient] = require_patient($user);
    ensure_dose_logs($patient, patient_today($patient));
    $rows = all_rows("SELECT d.id, d.status, d.scheduled_at, m.name FROM dose_logs d
                      JOIN medicines m ON m.id=d.medicine_id
                      WHERE d.patient_id=? AND d.dose_date=? AND d.status='pending'",
                     [$patient['id'], patient_today($patient)]);
    echo json_encode(['now_utc' => gmdate('Y-m-d H:i:s'), 'pending' => $rows]); exit;
}

if ($action === 'dose' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    [$ok, $msg] = transition_dose($user, (int)$_POST['dose_id'], (string)$_POST['status']);
    flash($msg, $ok ? 'success' : 'error');
    redirect('index.php?action=dashboard');
}

if ($action === 'dashboard') {
    [$patient, $perm] = resolve_patient($user);
    layout('Today', function () use ($user, $patient, $perm, $slots) {
        if (!$patient) { echo '<section class="card"><h1>No patient linked yet</h1><p>Ask the patient to invite your email from their Caregiver page, then open the invitation link.</p></section>'; return; }
        $today = patient_today($patient); ensure_dose_logs($patient, $today);
        $doses = all_rows('SELECT d.*, m.name, m.dosage, m.type, s.slot, s.time_local FROM dose_logs d
                           JOIN medicines m ON m.id=d.medicine_id JOIN schedules s ON s.id=d.schedule_id
                           WHERE d.patient_id=? AND d.dose_date=? ORDER BY s.time_local', [$patient['id'], $today]);
        $total = count($doses); $taken = count(array_filter($doses, fn($d) => $d['status'] === 'taken'));
        $missed = count(array_filter($doses, fn($d) => $d['status'] === 'missed'));
        $overdue = array_filter($doses, fn($d) => $d['status'] === 'pending' && strtotime($d['scheduled_at'] . ' UTC') < time());
        $pct = $total ? round($taken / $total * 100) : 100;
        $meds = all_rows('SELECT * FROM medicines WHERE patient_id=? AND is_active=1 ORDER BY name', [$patient['id']]);
        $caregiver = one('SELECT u.name,u.email,c.* FROM caregivers c JOIN users u ON u.id=c.caregiver_id WHERE c.patient_id=?', [$patient['id']]);
        $next = null;
        foreach ($doses as $d) if ($d['status'] === 'pending' && strtotime($d['scheduled_at'] . ' UTC') >= time()) { $next = $d; break; }
        $week = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime($today . " -$i days"));
            $r = one("SELECT COUNT(*) total, SUM(status='taken') taken FROM dose_logs WHERE patient_id=? AND dose_date=?", [$patient['id'], $day]);
            $week[] = ['day' => date('D', strtotime($day)), 'pct' => ($r && $r['total']) ? round($r['taken'] / $r['total'] * 100) : null];
        }
        ?>
        <h1>Today — <?= e($patient['name']) ?></h1>
        <?php if ($overdue): ?><div class="alert error" role="alert">⚠️ <?= count($overdue) ?> dose(s) overdue. Please check below.</div><?php endif; ?>
        <section class="stats">
          <div class="stat"><strong><?= $pct ?>%</strong><span>adherence today</span></div>
          <div class="stat"><strong><?= $taken ?>/<?= $total ?></strong><span>completed</span></div>
          <div class="stat"><strong><?= $total - $taken - $missed ?></strong><span>pending</span></div>
          <div class="stat"><strong><?= $missed + count($overdue) ?></strong><span>missed / overdue</span></div>
        </section>
        <div class="progress" data-adherence="<?= $pct ?>" aria-label="Adherence <?= $pct ?> percent"><div style="width:<?= $pct ?>%"></div></div>
        <?php if ($next): ?><section class="card nextdose">⏰ Next dose: <strong><?= e($next['name']) ?></strong>
          at <?= e(date('h:i A', strtotime($next['time_local']))) ?>
          <span class="pill pending" data-countdown="<?= e(str_replace(' ', 'T', $next['scheduled_at'])) ?>Z">soon</span></section><?php endif; ?>
        <section class="card"><h2 style="margin-top:0">Last 7 days</h2><div class="weekchart">
        <?php foreach ($week as $w): ?><div class="wday"><div class="wbar"><div style="height:<?= $w['pct'] === null ? 0 : max(4, $w['pct']) ?>%"></div></div>
          <span><?= e($w['day']) ?></span><strong><?= $w['pct'] === null ? '–' : $w['pct'] . '%' ?></strong></div><?php endforeach; ?>
        </div></section>
        <?php if (!$doses): ?><section class="card"><p>No medicines scheduled today.</p>
          <?php if (!empty($perm['can_manage'])): ?><a class="btn primary" href="index.php?action=medicine_form">Add a medicine</a><?php endif; ?></section><?php endif; ?>
        <?php foreach ($slots as $slot => $label): $group = array_filter($doses, fn($d) => $d['slot'] === $slot); if (!$group) continue; ?>
          <h2><?= e($label) ?></h2>
          <?php foreach ($group as $d): $isOver = $d['status'] === 'pending' && strtotime($d['scheduled_at'] . ' UTC') < time(); ?>
          <article class="card dose <?= e($d['status']) ?><?= $isOver ? ' overdue' : '' ?>">
            <div><strong class="medname"><?= e($d['name']) ?></strong> <span class="muted"><?= e($d['dosage']) ?> · <?= e($d['type']) ?></span><br>
            <span>🕐 <?= e(date('h:i A', strtotime($d['time_local']))) ?></span>
            <span class="pill <?= e($d['status']) ?>"><?= $isOver ? 'Overdue' : ucfirst(e($d['status'])) ?></span>
            <?php if ($d['taken_at']): ?><span class="muted">recorded <?= e(fmt_local($d['taken_at'], $patient['timezone'])) ?></span><?php endif; ?></div>
            <?php if (!empty($perm['can_manage'])): ?><div class="actions">
              <?php if ($d['status'] !== 'taken'): ?>
              <form method="post" action="index.php?action=dose" data-offline-dose="<?= (int)$d['id'] ?>" data-status="taken"><?= csrf_field() ?>
                <input type="hidden" name="dose_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="status" value="taken">
                <button class="btn primary big">✓ Taken</button></form>
              <form method="post" action="index.php?action=dose" data-offline-dose="<?= (int)$d['id'] ?>" data-status="missed"><?= csrf_field() ?>
                <input type="hidden" name="dose_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="status" value="missed">
                <button class="btn danger">Missed</button></form>
              <?php else: ?>
              <form method="post" action="index.php?action=dose" data-offline-dose="<?= (int)$d['id'] ?>" data-status="pending"><?= csrf_field() ?>
                <input type="hidden" name="dose_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="status" value="pending">
                <button class="btn">↩ Undo</button></form>
              <?php endif; ?></div><?php endif; ?>
          </article><?php endforeach; endforeach; ?>
        <h2>Stock &amp; refills</h2><section class="card">
        <?php if (!$meds): ?><p>No medicines yet.</p><?php endif; ?>
        <?php foreach ($meds as $m): [$state, $label, $days] = stock_state($m); ?>
          <p><strong><?= e($m['name']) ?></strong> — <?= (int)$m['stock_qty'] ?> left
          <span class="pill <?= e($state) ?>"><?= e($label) ?></span>
          <span class="muted">(about <?= floor($days) ?> day(s))</span></p>
        <?php endforeach; ?>
        <p class="muted">Caregiver: <?= $caregiver ? e($caregiver['name']) . ' (' . e($caregiver['email']) . ')' : 'none linked yet' ?></p>
        </section>
        <?php
    }); exit;
}

if ($action === 'medicines') {
    [$patient, $perm] = require_patient($user);
    $meds = all_rows('SELECT * FROM medicines WHERE patient_id=? ORDER BY is_active DESC, name', [$patient['id']]);
    layout('Medicines', function () use ($meds, $patient, $perm, $slots) { ?>
      <h1>Medicines — <?= e($patient['name']) ?></h1>
      <?php if (!empty($perm['can_manage'])): ?><p><a class="btn primary big" href="index.php?action=medicine_form">+ Add medicine</a></p><?php endif; ?>
      <?php if ($meds): ?><label class="sr" for="medSearch">Search medicines</label>
      <input id="medSearch" type="search" placeholder="🔍 Search medicines…" autocomplete="off"><?php endif; ?>
      <?php if (!$meds): ?><section class="card"><p>No medicines added yet.</p></section><?php endif; ?>
      <?php foreach ($meds as $m): $sch = all_rows('SELECT * FROM schedules WHERE medicine_id=? ORDER BY time_local', [$m['id']]);
        [$state, $label] = stock_state($m); ?>
      <article class="card med-card" data-name="<?= e(strtolower($m['name'] . ' ' . $m['type'])) ?>"><strong class="medname"><?= e($m['name']) ?></strong>
        <span class="muted"><?= e($m['dosage']) ?> · <?= e($m['type']) ?><?= $m['is_active'] ? '' : ' · inactive' ?></span>
        <p><?= e(implode(' · ', array_map(fn($s) => $slots[$s['slot']] . ' ' . date('h:i A', strtotime($s['time_local'])), $sch))) ?></p>
        <p>Stock: <strong><?= (int)$m['stock_qty'] ?></strong> <span class="pill <?= e($state) ?>"><?= e($label) ?></span></p>
        <?php if ($m['notes']): ?><p class="muted"><?= e($m['notes']) ?></p><?php endif; ?>
        <?php if (!empty($perm['can_manage'])): ?><div class="actions">
          <a class="btn" href="index.php?action=medicine_form&id=<?= (int)$m['id'] ?>">Edit</a>
          <form method="post" action="index.php?action=stock_add" class="inline-form"><?= csrf_field() ?>
            <input type="hidden" name="medicine_id" value="<?= (int)$m['id'] ?>">
            <label class="sr" for="qty<?= (int)$m['id'] ?>">Add stock quantity</label>
            <input id="qty<?= (int)$m['id'] ?>" type="number" name="qty" min="1" max="10000" value="30" required>
            <button class="btn">Add stock</button></form>
          <form method="post" action="index.php?action=medicine_delete" onsubmit="return confirm('Delete this medicine and its history?')"><?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int)$m['id'] ?>"><button class="btn danger">Delete</button></form>
        </div><?php endif; ?></article>
      <?php endforeach; ?>
    <?php }); exit;
}

if ($action === 'medicine_form') {
    [$patient, $perm] = require_patient($user, true);
    $id = (int)($_GET['id'] ?? 0);
    $med = $id ? one('SELECT * FROM medicines WHERE id=? AND patient_id=?', [$id, $patient['id']]) : null;
    if ($id && !$med) { http_response_code(404); exit('Medicine not found.'); }
    $existing = [];
    if ($med) foreach (all_rows('SELECT * FROM schedules WHERE medicine_id=?', [$id]) as $s) $existing[$s['slot']] = $s['time_local'];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $name = trim($_POST['name'] ?? ''); $dosage = trim($_POST['dosage'] ?? '');
        $type = ($_POST['type'] ?? '') === 'supplement' ? 'supplement' : 'medicine';
        $stock = max(0, min(100000, (int)($_POST['stock_qty'] ?? 0)));
        $threshold = max(0, min(10000, (int)($_POST['low_stock_threshold'] ?? 5)));
        $chosen = [];
        foreach ($slots as $slot => $label) {
            if (!empty($_POST['slot_' . $slot])) {
                $t = $_POST['time_' . $slot] ?? $defaultTimes[$slot];
                if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) $chosen[$slot] = $t;
            }
        }
        if ($name === '' || !$chosen) flash('Enter a medicine name and choose at least one time of day.', 'error');
        else {
            if ($med) {
                q('UPDATE medicines SET name=?,type=?,dosage=?,notes=?,stock_qty=?,low_stock_threshold=?,is_active=? WHERE id=? AND patient_id=?',
                  [$name, $type, $dosage, trim($_POST['notes'] ?? ''), $stock, $threshold, isset($_POST['is_active']) ? 1 : 0, $id, $patient['id']]);
                // Keep schedules (and their history) where the slot still exists; update its time.
                foreach ($existing as $slot => $old) if (!isset($chosen[$slot]))
                    q('DELETE FROM schedules WHERE medicine_id=? AND slot=?', [$id, $slot]);
                foreach ($chosen as $slot => $t) {
                    if (isset($existing[$slot])) q('UPDATE schedules SET time_local=? WHERE medicine_id=? AND slot=?', [$t, $id, $slot]);
                    else q('INSERT INTO schedules (medicine_id,patient_id,slot,time_local) VALUES (?,?,?,?)', [$id, $patient['id'], $slot, $t]);
                }
                flash('Medicine updated.');
            } else {
                q('INSERT INTO medicines (patient_id,name,type,dosage,notes,stock_qty,low_stock_threshold) VALUES (?,?,?,?,?,?,?)',
                  [$patient['id'], $name, $type, $dosage, trim($_POST['notes'] ?? ''), $stock, $threshold]);
                $id = (int)db()->lastInsertId();
                foreach ($chosen as $slot => $t)
                    q('INSERT INTO schedules (medicine_id,patient_id,slot,time_local) VALUES (?,?,?,?)', [$id, $patient['id'], $slot, $t]);
                q('INSERT INTO stock_records (medicine_id,patient_id,change_qty,balance_after,reason) VALUES (?,?,?,?,?)',
                  [$id, $patient['id'], $stock, $stock, 'initial']);
                flash('Medicine added.');
            }
            check_stock_alerts(one('SELECT * FROM medicines WHERE id=?', [$id]));
            redirect('index.php?action=medicines');
        }
    }
    layout($med ? 'Edit medicine' : 'Add medicine', function () use ($med, $existing, $slots, $defaultTimes) { ?>
      <section class="card"><h1><?= $med ? 'Edit' : 'Add' ?> medicine</h1>
      <form method="post"><?= csrf_field() ?>
      <label>Name <input name="name" required value="<?= e($med['name'] ?? '') ?>" placeholder="e.g. Paracetamol (synthetic example)"></label>
      <label>Type <select name="type"><option value="medicine"<?= ($med['type'] ?? '') === 'medicine' ? ' selected' : '' ?>>Medicine</option>
        <option value="supplement"<?= ($med['type'] ?? '') === 'supplement' ? ' selected' : '' ?>>Supplement</option></select></label>
      <label>Dosage (exactly as prescribed / on the label) <input name="dosage" value="<?= e($med['dosage'] ?? '') ?>" placeholder="e.g. 1 tablet, 500 mg"></label>
      <fieldset><legend>When is it taken?</legend>
      <?php foreach ($slots as $slot => $label): ?>
        <label class="slot"><input type="checkbox" name="slot_<?= e($slot) ?>" value="1"<?= isset($existing[$slot]) || (!$med && $slot === 'morning') ? ' checked' : '' ?>> <?= e($label) ?>
        <input type="time" name="time_<?= e($slot) ?>" value="<?= e($existing[$slot] ?? $defaultTimes[$slot]) ?>"></label>
      <?php endforeach; ?></fieldset>
      <label>Stock available now <input type="number" name="stock_qty" min="0" value="<?= (int)($med['stock_qty'] ?? 30) ?>"></label>
      <label>Warn me when stock falls to <input type="number" name="low_stock_threshold" min="0" value="<?= (int)($med['low_stock_threshold'] ?? 5) ?>"></label>
      <label>Notes <input name="notes" value="<?= e($med['notes'] ?? '') ?>" placeholder="e.g. after food"></label>
      <?php if ($med): ?><label class="slot"><input type="checkbox" name="is_active" value="1"<?= $med['is_active'] ? ' checked' : '' ?>> Active</label><?php endif; ?>
      <button class="btn primary big">Save medicine</button></form></section>
    <?php }); exit;
}

if ($action === 'medicine_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf(); [$patient] = require_patient($user, true);
    q('DELETE FROM medicines WHERE id=? AND patient_id=?', [(int)$_POST['id'], $patient['id']]);
    flash('Medicine deleted.'); redirect('index.php?action=medicines');
}

if ($action === 'stock_add' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf(); [$patient] = require_patient($user, true);
    $med = one('SELECT * FROM medicines WHERE id=? AND patient_id=?', [(int)$_POST['medicine_id'], $patient['id']]);
    $qty = max(1, min(10000, (int)$_POST['qty']));
    if ($med) {
        $balance = (int)$med['stock_qty'] + $qty;
        q('UPDATE medicines SET stock_qty=? WHERE id=?', [$balance, $med['id']]);
        q('INSERT INTO stock_records (medicine_id,patient_id,change_qty,balance_after,reason) VALUES (?,?,?,?,?)',
          [$med['id'], $patient['id'], $qty, $balance, 'refill']);
        flash("Added $qty to {$med['name']}. Stock is now $balance.");
    }
    redirect('index.php?action=medicines');
}

if ($action === 'history') {
    [$patient] = require_patient($user);
    ensure_dose_logs($patient, patient_today($patient));
    $rows = all_rows('SELECT d.*, m.name, m.dosage, s.slot, s.time_local FROM dose_logs d
                      JOIN medicines m ON m.id=d.medicine_id JOIN schedules s ON s.id=d.schedule_id
                      WHERE d.patient_id=? ORDER BY d.dose_date DESC, s.time_local DESC LIMIT 200', [$patient['id']]);
    layout('History', function () use ($rows, $patient, $slots) { ?>
      <h1>Dose history — <?= e($patient['name']) ?></h1><section class="card">
      <?php if (!$rows): ?><p>No history yet.</p><?php endif; ?>
      <?php foreach ($rows as $r): ?><p><strong><?= e($r['dose_date']) ?></strong> · <?= e($slots[$r['slot']] ?? $r['slot']) ?>
        <?= e(date('h:i A', strtotime($r['time_local']))) ?> — <?= e($r['name']) ?> <?= e($r['dosage']) ?>
        <span class="pill <?= e($r['status']) ?>"><?= ucfirst(e($r['status'])) ?></span>
        <?php if ($r['taken_at']): ?><span class="muted">recorded <?= e(fmt_local($r['taken_at'], $patient['timezone'])) ?></span><?php endif; ?></p>
      <?php endforeach; ?></section>
    <?php }); exit;
}

if ($action === 'caregiver') {
    $devLink = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $user['role'] === 'patient') {
        verify_csrf();
        $op = $_POST['op'] ?? '';
        if ($op === 'invite') {
            $email = strtolower(trim($_POST['email'] ?? ''));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) flash('Enter a valid caregiver email.', 'error');
            elseif (one('SELECT id FROM caregivers WHERE patient_id=?', [$user['id']]))
                flash('You already have an active caregiver. Remove them before inviting another.', 'error');
            else {
                $token = bin2hex(random_bytes(32));
                q("UPDATE caregiver_invitations SET status='revoked' WHERE patient_id=? AND status='pending'", [$user['id']]);
                q('INSERT INTO caregiver_invitations (patient_id,email,token_hash,expires_at) VALUES (?,?,?,?)',
                  [$user['id'], $email, hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + 7 * 86400)]);
                $link = (APP_URL ?: 'index.php') . '?action=accept_invite&token=' . $token;
                send_email($email, 'DoseBuddy caregiver invitation',
                    "{$user['name']} invited you as their caregiver. Register/login with this email, then open: $link (valid 7 days)");
                if (!MAIL_ENABLED) $devLink = $link;
                flash('Invitation created for ' . $email . '.');
            }
        } elseif ($op === 'permissions') {
            q('UPDATE caregivers SET can_view=?,can_manage=?,can_receive_alerts=? WHERE patient_id=?',
              [isset($_POST['can_view']) ? 1 : 0, isset($_POST['can_manage']) ? 1 : 0,
               isset($_POST['can_receive_alerts']) ? 1 : 0, $user['id']]);
            flash('Caregiver permissions updated.');
        } elseif ($op === 'revoke') {
            q('DELETE FROM caregivers WHERE patient_id=?', [$user['id']]);
            flash('Caregiver access removed.');
        }
    }
    layout('Caregiver', function () use ($user, $devLink) {
        if ($user['role'] === 'caregiver') {
            $links = all_rows('SELECT u.name,u.email,c.* FROM caregivers c JOIN users u ON u.id=c.patient_id WHERE c.caregiver_id=?', [$user['id']]);
            echo '<h1>Patients you support</h1><section class="card">';
            if (!$links) echo '<p>No patient linked yet. Open the invitation link the patient sent you (log in with the invited email first).</p>';
            foreach ($links as $l) echo '<p><strong>' . e($l['name']) . '</strong> (' . e($l['email']) . ') — '
                . ($l['can_manage'] ? 'can manage medicines' : 'view only')
                . ' · <a href="index.php?action=dashboard&patient_id=' . (int)$l['patient_id'] . '">View today</a></p>';
            echo '</section>'; return;
        }
        $cg = one('SELECT u.name,u.email,c.* FROM caregivers c JOIN users u ON u.id=c.caregiver_id WHERE c.patient_id=?', [$user['id']]);
        ?>
        <h1>Your caregiver</h1>
        <?php if ($devLink): ?><div class="alert">Demo mode (email off) — share this invitation link with your caregiver:<br>
          <a href="<?= e($devLink) ?>"><?= e($devLink) ?></a></div><?php endif; ?>
        <?php if (!$cg): ?><section class="card"><p>Invite one family member or caregiver. They get their own account — never share your password.</p>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="invite">
          <label>Caregiver email <input type="email" name="email" required></label>
          <button class="btn primary big">Send invitation</button></form></section>
        <?php else: ?><section class="card"><p><strong><?= e($cg['name']) ?></strong> (<?= e($cg['email']) ?>)</p>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="permissions">
          <label class="slot"><input type="checkbox" name="can_view" value="1"<?= $cg['can_view'] ? ' checked' : '' ?>> Can view medicines &amp; adherence</label>
          <label class="slot"><input type="checkbox" name="can_manage" value="1"<?= $cg['can_manage'] ? ' checked' : '' ?>> Can add/edit medicines and record doses</label>
          <label class="slot"><input type="checkbox" name="can_receive_alerts" value="1"<?= $cg['can_receive_alerts'] ? ' checked' : '' ?>> Receives overdue &amp; low-stock alerts</label>
          <button class="btn primary">Save permissions</button></form>
          <form method="post" onsubmit="return confirm('Remove caregiver access?')"><?= csrf_field() ?>
          <input type="hidden" name="op" value="revoke"><button class="btn danger">Remove caregiver</button></form></section>
        <?php endif; ?>
    <?php }); exit;
}

if ($action === 'accept_invite') {
    $token = $_GET['token'] ?? '';
    $inv = $token ? one("SELECT i.*, u.name AS patient_name FROM caregiver_invitations i JOIN users u ON u.id=i.patient_id
                         WHERE i.token_hash=? AND i.status='pending'", [hash('sha256', $token)]) : null;
    if (!$inv || strtotime($inv['expires_at'] . ' UTC') < time()) { flash('Invitation is invalid or expired.', 'error'); redirect('index.php?action=caregiver'); }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        if (strtolower($user['email']) !== strtolower($inv['email']))
            flash('This invitation was sent to ' . $inv['email'] . '. Log in with that email to accept.', 'error');
        elseif ((int)$inv['patient_id'] === (int)$user['id']) flash('You cannot be your own caregiver.', 'error');
        elseif (one('SELECT id FROM caregivers WHERE patient_id=?', [$inv['patient_id']]))
            flash('This patient already has an active caregiver.', 'error');
        else {
            q('INSERT INTO caregivers (patient_id,caregiver_id) VALUES (?,?)', [$inv['patient_id'], $user['id']]);
            q("UPDATE caregiver_invitations SET status='accepted' WHERE id=?", [$inv['id']]);
            if ($user['role'] !== 'caregiver') q("UPDATE users SET role='caregiver' WHERE id=?", [$user['id']]);
            $_SESSION['patient_id'] = (int)$inv['patient_id'];
            flash('You are now linked as caregiver for ' . $inv['patient_name'] . '.');
            redirect('index.php?action=dashboard');
        }
    }
    layout('Accept invitation', function () use ($inv, $token) { ?>
      <section class="card narrow"><h1>Caregiver invitation</h1>
      <p><?= e($inv['patient_name']) ?> invited <strong><?= e($inv['email']) ?></strong> to monitor their medicines on DoseBuddy.</p>
      <form method="post"><?= csrf_field() ?><button class="btn primary big">Accept invitation</button></form></section>
    <?php }); exit;
}

if ($action === 'notifications') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf(); q('UPDATE notifications SET is_read=1 WHERE user_id=?', [$user['id']]);
        redirect('index.php?action=notifications');
    }
    $rows = all_rows('SELECT * FROM notifications WHERE user_id=? ORDER BY id DESC LIMIT 100', [$user['id']]);
    layout('Alerts', function () use ($rows, $user) { ?>
      <h1>Alerts</h1><section class="card">
      <?php if (!$rows): ?><p>No alerts yet.</p><?php endif; ?>
      <?php foreach ($rows as $n): ?><p><?= $n['is_read'] ? '' : '🔔 ' ?><strong><?= e($n['title']) ?></strong><br>
        <?= e($n['body']) ?> <span class="muted"><?= e(fmt_local($n['created_at'], $user['timezone'])) ?></span></p><?php endforeach; ?>
      <form method="post"><?= csrf_field() ?><button class="btn">Mark all as read</button></form></section>
    <?php }); exit;
}

if ($action === 'settings') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $tz = in_array($_POST['timezone'] ?? '', $timezones, true) ? $_POST['timezone'] : $user['timezone'];
        if (($_POST['op'] ?? '') === 'test_email') {
            $ok = send_email($user['email'], 'DoseBuddy test email',
                "Hello {$user['name']},\n\nEmail sending works on your DoseBuddy site.\nCaregiver invitations, password resets and reminders will arrive like this.");
            flash($ok ? 'Test email sent to ' . $user['email'] . '. Check inbox and spam folder.'
                      : 'Email is off or sending failed. On cPanel set MAIL_ENABLED true and MAIL_FROM to your domain mailbox.',
                  $ok ? 'success' : 'error');
            redirect('index.php?action=settings');
        }
        q('UPDATE users SET name=?,timezone=?,reminder_sound=? WHERE id=?',
          [trim($_POST['name'] ?? $user['name']), $tz, isset($_POST['reminder_sound']) ? 1 : 0, $user['id']]);
        flash('Settings saved.'); redirect('index.php?action=settings');
    }
    layout('Settings', function () use ($user, $timezones) { ?>
      <section class="card narrow"><h1>Settings</h1><form method="post"><?= csrf_field() ?>
      <label>Name <input name="name" value="<?= e($user['name']) ?>" required></label>
      <label>Timezone <select name="timezone"><?php foreach ($timezones as $tz): ?>
        <option<?= $tz === $user['timezone'] ? ' selected' : '' ?>><?= e($tz) ?></option><?php endforeach; ?></select></label>
      <label class="slot"><input type="checkbox" name="reminder_sound" value="1"<?= $user['reminder_sound'] ? ' checked' : '' ?>> Reminder sound</label>
      <p><button type="button" class="btn" id="enableNotifications">Enable browser notifications</button></p>
      <button class="btn primary big">Save settings</button></form>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="test_email">
      <button class="btn big">📧 Send test email to <?= e($user['email']) ?></button></form></section>
    <?php }); exit;
}

http_response_code(404);
layout('Not found', fn() => print('<section class="card"><h1>Page not found</h1></section>'));
