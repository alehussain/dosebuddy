<?php
declare(strict_types=1);

/**
 * DoseBuddy bootstrap: config, database, security helpers, core business rules.
 * Kept in one file on purpose: one student, 6-8 hours, easy to explain in a viva.
 */

date_default_timezone_set('UTC');

function env(string $key, string $default = ''): string
{
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : $v;
}

// Optional local config file (copy config.example.php to config.php on cPanel).
$localConfig = __DIR__ . '/../config.php';
if (is_file($localConfig)) {
    require $localConfig; // defines DB_DRIVER, DB_HOST, DB_NAME, DB_USER, DB_PASS, APP_URL, MAIL_ENABLED
}

if (!defined('DB_DRIVER')) define('DB_DRIVER', env('DB_DRIVER', 'sqlite')); // sqlite = instant local demo, mysql = cPanel
if (!defined('DB_HOST'))   define('DB_HOST', env('DB_HOST', 'localhost'));
if (!defined('DB_PORT'))   define('DB_PORT', env('DB_PORT', '3306'));
if (!defined('DB_NAME'))   define('DB_NAME', env('DB_NAME', 'dosebuddy'));
if (!defined('DB_USER'))   define('DB_USER', env('DB_USER', 'root'));
if (!defined('DB_PASS'))   define('DB_PASS', env('DB_PASS', ''));
if (!defined('APP_URL'))   define('APP_URL', env('APP_URL', ''));
if (!defined('MAIL_ENABLED')) define('MAIL_ENABLED', env('MAIL_ENABLED', '0') === '1');
if (!defined('MAIL_FROM'))    define('MAIL_FROM', env('MAIL_FROM', 'no-reply@localhost')); // cPanel: no-reply@yourdomain.com

// ---- Secure session -------------------------------------------------------
if (session_status() === PHP_SESSION_NONE) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'secure' => $https,
        'httponly' => true, 'samesite' => 'Lax',
    ]);
    session_start();
}

// ---- Database -------------------------------------------------------------
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    if (DB_DRIVER === 'mysql') {
        $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS);
    } else {
        $dir = __DIR__ . '/../data';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $pdo = new PDO('sqlite:' . $dir . '/dosebuddy.sqlite');
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    create_tables($pdo);
    return $pdo;
}

function create_tables(PDO $pdo): void
{
    $mysql = DB_DRIVER === 'mysql';
    $id  = $mysql ? 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $now = $mysql ? 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP' : "TEXT NOT NULL DEFAULT (datetime('now'))";
    $eng = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';

    $tables = [
        "CREATE TABLE IF NOT EXISTS users (
            id $id, name VARCHAR(120) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(20) NOT NULL DEFAULT 'patient',
            timezone VARCHAR(60) NOT NULL DEFAULT 'Asia/Karachi',
            reminder_sound INT NOT NULL DEFAULT 1,
            created_at $now, updated_at $now)$eng",

        "CREATE TABLE IF NOT EXISTS medicines (
            id $id, patient_id INT NOT NULL, name VARCHAR(160) NOT NULL,
            type VARCHAR(20) NOT NULL DEFAULT 'medicine',
            dosage VARCHAR(120) NOT NULL DEFAULT '', notes VARCHAR(500) NOT NULL DEFAULT '',
            stock_qty INT NOT NULL DEFAULT 0, low_stock_threshold INT NOT NULL DEFAULT 5,
            is_active INT NOT NULL DEFAULT 1,
            created_at $now, updated_at $now,
            FOREIGN KEY (patient_id) REFERENCES users(id) ON DELETE CASCADE)$eng",

        "CREATE TABLE IF NOT EXISTS schedules (
            id $id, medicine_id INT NOT NULL, patient_id INT NOT NULL,
            slot VARCHAR(20) NOT NULL, time_local VARCHAR(5) NOT NULL,
            created_at $now, updated_at $now,
            UNIQUE (medicine_id, slot),
            FOREIGN KEY (medicine_id) REFERENCES medicines(id) ON DELETE CASCADE,
            FOREIGN KEY (patient_id) REFERENCES users(id) ON DELETE CASCADE)$eng",

        // UNIQUE(schedule_id, dose_date) is the duplicate-dose prevention.
        "CREATE TABLE IF NOT EXISTS dose_logs (
            id $id, schedule_id INT NOT NULL, medicine_id INT NOT NULL, patient_id INT NOT NULL,
            dose_date VARCHAR(10) NOT NULL, scheduled_at VARCHAR(25) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            taken_at VARCHAR(25) NULL, reminder_count INT NOT NULL DEFAULT 0,
            client_uuid VARCHAR(64) NULL UNIQUE,
            created_at $now, updated_at $now,
            UNIQUE (schedule_id, dose_date),
            FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE,
            FOREIGN KEY (medicine_id) REFERENCES medicines(id) ON DELETE CASCADE,
            FOREIGN KEY (patient_id) REFERENCES users(id) ON DELETE CASCADE)$eng",

        // One row = one caregiver linked to one patient. UNIQUE(patient_id) = one active caregiver.
        "CREATE TABLE IF NOT EXISTS caregivers (
            id $id, patient_id INT NOT NULL UNIQUE, caregiver_id INT NOT NULL,
            can_view INT NOT NULL DEFAULT 1, can_manage INT NOT NULL DEFAULT 0,
            can_receive_alerts INT NOT NULL DEFAULT 1,
            created_at $now, updated_at $now,
            FOREIGN KEY (patient_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (caregiver_id) REFERENCES users(id) ON DELETE CASCADE)$eng",

        "CREATE TABLE IF NOT EXISTS caregiver_invitations (
            id $id, patient_id INT NOT NULL, email VARCHAR(190) NOT NULL,
            token_hash VARCHAR(255) NOT NULL UNIQUE, status VARCHAR(20) NOT NULL DEFAULT 'pending',
            expires_at VARCHAR(25) NOT NULL, created_at $now, updated_at $now,
            FOREIGN KEY (patient_id) REFERENCES users(id) ON DELETE CASCADE)$eng",

        "CREATE TABLE IF NOT EXISTS stock_records (
            id $id, medicine_id INT NOT NULL, patient_id INT NOT NULL,
            change_qty INT NOT NULL, balance_after INT NOT NULL,
            reason VARCHAR(60) NOT NULL, created_at $now,
            FOREIGN KEY (medicine_id) REFERENCES medicines(id) ON DELETE CASCADE,
            FOREIGN KEY (patient_id) REFERENCES users(id) ON DELETE CASCADE)$eng",

        "CREATE TABLE IF NOT EXISTS notifications (
            id $id, user_id INT NOT NULL, type VARCHAR(40) NOT NULL,
            title VARCHAR(200) NOT NULL, body VARCHAR(500) NOT NULL DEFAULT '',
            dedupe_key VARCHAR(190) NULL UNIQUE, is_read INT NOT NULL DEFAULT 0,
            created_at $now,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE)$eng",

        "CREATE TABLE IF NOT EXISTS password_resets (
            id $id, user_id INT NOT NULL, token_hash VARCHAR(255) NOT NULL UNIQUE,
            expires_at VARCHAR(25) NOT NULL, used_at VARCHAR(25) NULL, created_at $now,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE)$eng",

        "CREATE TABLE IF NOT EXISTS login_attempts (
            id $id, email VARCHAR(190) NOT NULL, ip VARCHAR(64) NOT NULL,
            success INT NOT NULL DEFAULT 0, created_at $now)$eng",
    ];
    foreach ($tables as $sql) $pdo->exec($sql);
    if ($mysql) {
        foreach (['idx_med_patient ON medicines(patient_id)',
                  'idx_dose_patient_date ON dose_logs(patient_id, dose_date)',
                  'idx_notif_user ON notifications(user_id, is_read)'] as $idx) {
            try { $pdo->exec("CREATE INDEX $idx"); } catch (Throwable $e) { /* already exists */ }
        }
    }
}

// ---- Small helpers --------------------------------------------------------
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function redirect(string $url): void { header('Location: ' . $url); exit; }
function flash(string $msg, string $type = 'success'): void { $_SESSION['flash'] = [$type, $msg]; }
function take_flash(): ?array { $f = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $f; }

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'; }
function verify_csrf(): void
{
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!hash_equals(csrf_token(), (string)$sent)) { http_response_code(419); exit('Invalid CSRF token. Go back and try again.'); }
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql); $st->execute($params); return $st;
}
function one(string $sql, array $params = []): ?array { $r = q($sql, $params)->fetch(); return $r ?: null; }
function all_rows(string $sql, array $params = []): array { return q($sql, $params)->fetchAll(); }

// ---- Auth / authorization -------------------------------------------------
function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) return null;
    static $u = null;
    if ($u === null) $u = one('SELECT * FROM users WHERE id = ?', [$_SESSION['user_id']]);
    return $u ?: null;
}
function require_login(): array
{
    $u = current_user();
    if (!$u) redirect('index.php?action=login');
    return $u;
}

/** Permission for a patient record. Never trust a patient_id from the browser. */
function permission_for(array $user, int $patientId): ?array
{
    if ((int)$user['id'] === $patientId && $user['role'] === 'patient') {
        return ['can_view' => 1, 'can_manage' => 1, 'can_receive_alerts' => 1, 'is_owner' => 1];
    }
    $row = one('SELECT * FROM caregivers WHERE patient_id = ? AND caregiver_id = ?', [$patientId, $user['id']]);
    if ($row) { $row['is_owner'] = 0; return $row; }
    return null;
}

/** Which patient is being viewed? Validated against the logged-in user every time. */
function resolve_patient(array $user): array
{
    $requested = (int)($_REQUEST['patient_id'] ?? ($_SESSION['patient_id'] ?? 0));
    if ($requested && permission_for($user, $requested)) {
        $_SESSION['patient_id'] = $requested;
    } elseif ($user['role'] === 'patient') {
        $requested = (int)$user['id']; $_SESSION['patient_id'] = $requested;
    } else {
        $link = one('SELECT patient_id FROM caregivers WHERE caregiver_id = ? ORDER BY id LIMIT 1', [$user['id']]);
        $requested = $link ? (int)$link['patient_id'] : 0;
        $_SESSION['patient_id'] = $requested;
    }
    $patient = $requested ? one('SELECT * FROM users WHERE id = ?', [$requested]) : null;
    return [$patient, $patient ? permission_for($user, (int)$patient['id']) : null];
}

function require_patient(array $user, bool $manage = false): array
{
    [$patient, $perm] = resolve_patient($user);
    if (!$patient || !$perm || empty($perm['can_view'])) { http_response_code(403); exit('You do not have access to this patient record.'); }
    if ($manage && empty($perm['can_manage'])) { http_response_code(403); exit('The patient has not allowed you to manage medicines.'); }
    return [$patient, $perm];
}

// ---- Time (UTC storage, user timezone for display/schedule) ---------------
function patient_today(array $patient): string
{
    return (new DateTimeImmutable('now', new DateTimeZone($patient['timezone'])))->format('Y-m-d');
}
function scheduled_utc(string $date, string $timeLocal, string $tz): string
{
    $timeLocal = substr($timeLocal, 0, 5); // MySQL TIME returns HH:MM:SS
    $dt = new DateTimeImmutable("$date $timeLocal:00", new DateTimeZone($tz));
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function fmt_local(?string $utc, string $tz): string
{
    if (!$utc) return '—';
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone($tz))->format('d M Y, h:i A');
}

// ---- Notifications --------------------------------------------------------
function notify(int $userId, string $type, string $title, string $body = '', ?string $dedupe = null): void
{
    if ($dedupe && one('SELECT id FROM notifications WHERE dedupe_key = ?', [$dedupe])) return;
    q('INSERT INTO notifications (user_id,type,title,body,dedupe_key) VALUES (?,?,?,?,?)',
      [$userId, $type, $title, $body, $dedupe]);
}
function notify_caregiver(int $patientId, string $type, string $title, string $body, ?string $dedupe = null): void
{
    $c = one('SELECT caregiver_id FROM caregivers WHERE patient_id = ? AND can_receive_alerts = 1', [$patientId]);
    if ($c) notify((int)$c['caregiver_id'], $type, $title, $body, $dedupe ? $dedupe . ':cg' : null);
}

// ---- Dose generation + stock ----------------------------------------------
function ensure_dose_logs(array $patient, string $date): void
{
    $schedules = all_rows(
        'SELECT s.*, m.name FROM schedules s JOIN medicines m ON m.id = s.medicine_id
         WHERE s.patient_id = ? AND m.is_active = 1', [$patient['id']]);
    foreach ($schedules as $s) {
        if (one('SELECT id FROM dose_logs WHERE schedule_id = ? AND dose_date = ?', [$s['id'], $date])) continue;
        try {
            q('INSERT INTO dose_logs (schedule_id,medicine_id,patient_id,dose_date,scheduled_at,status)
               VALUES (?,?,?,?,?,?)',
              [$s['id'], $s['medicine_id'], $patient['id'], $date,
               scheduled_utc($date, $s['time_local'], $patient['timezone']), 'pending']);
        } catch (PDOException $e) { /* unique key: another request created it first */ }
    }
    // Yesterday's still-pending doses become missed (never auto-doubled, just labelled).
    $yesterday = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
    q("UPDATE dose_logs SET status='missed' WHERE patient_id=? AND dose_date<? AND status='pending'",
      [$patient['id'], $date]);
}

function doses_per_day(int $medicineId): int
{
    return max(1, (int)(one('SELECT COUNT(*) c FROM schedules WHERE medicine_id = ?', [$medicineId])['c'] ?? 1));
}
function stock_state(array $med): array
{
    $qty = (int)$med['stock_qty'];
    $days = $qty / doses_per_day((int)$med['id']);
    if ($qty <= 0) return ['out', 'Out of stock', $days];
    if ($qty <= (int)$med['low_stock_threshold'] || $days <= 3) return ['low', 'Low stock — refill soon', $days];
    return ['ok', 'Stock OK', $days];
}
function check_stock_alerts(array $med): void
{
    [$state, $label] = stock_state($med);
    if ($state === 'ok') return;
    $day = gmdate('Y-m-d');
    $title = $state === 'out' ? "Out of stock: {$med['name']}" : "Low stock: {$med['name']}";
    $body = "{$med['name']} has {$med['stock_qty']} left. Please arrange a refill.";
    notify((int)$med['patient_id'], 'stock', $title, $body, "stock:{$med['id']}:$state:$day");
    notify_caregiver((int)$med['patient_id'], 'stock', $title, $body, "stock:{$med['id']}:$state:$day");
}

/**
 * Change a dose status safely. Stock moves only on a real transition,
 * so double-taps, retries and offline re-syncs cannot deduct twice.
 */
function transition_dose(array $actor, int $doseId, string $newStatus, ?string $clientUuid = null): array
{
    if (!in_array($newStatus, ['taken', 'missed', 'pending'], true)) return [false, 'Invalid status.'];
    $pdo = db(); $pdo->beginTransaction();
    try {
        $dose = one('SELECT d.*, m.name AS med_name, m.stock_qty FROM dose_logs d
                     JOIN medicines m ON m.id = d.medicine_id WHERE d.id = ?', [$doseId]);
        if (!$dose) { $pdo->rollBack(); return [false, 'Dose not found.']; }
        $perm = permission_for($actor, (int)$dose['patient_id']);
        if (!$perm || empty($perm['can_view'])) { $pdo->rollBack(); return [false, 'No access to this dose.']; }
        // Caregivers may only record doses if the patient allowed managing.
        if (empty($perm['is_owner']) && empty($perm['can_manage'])) {
            $pdo->rollBack(); return [false, 'Caregiver is view-only for this patient.'];
        }
        if ($dose['status'] === $newStatus) { $pdo->commit(); return [true, 'Already recorded as ' . $newStatus . '.']; }

        $delta = 0;
        if ($newStatus === 'taken' && $dose['status'] !== 'taken') $delta = -1;
        if ($newStatus !== 'taken' && $dose['status'] === 'taken') $delta = +1; // undo restores stock

        if ($delta !== 0) {
            $balance = max(0, (int)$dose['stock_qty'] + $delta);
            q('UPDATE medicines SET stock_qty = ? WHERE id = ?', [$balance, $dose['medicine_id']]);
            q('INSERT INTO stock_records (medicine_id,patient_id,change_qty,balance_after,reason) VALUES (?,?,?,?,?)',
              [$dose['medicine_id'], $dose['patient_id'], $delta, $balance, $delta < 0 ? 'dose_taken' : 'dose_undo']);
        }
        q('UPDATE dose_logs SET status = ?, taken_at = ?, client_uuid = COALESCE(?, client_uuid) WHERE id = ?',
          [$newStatus, $newStatus === 'taken' ? gmdate('Y-m-d H:i:s') : null, $clientUuid, $doseId]);
        $pdo->commit();

        $med = one('SELECT * FROM medicines WHERE id = ?', [$dose['medicine_id']]);
        if ($med) check_stock_alerts($med);
        return [true, ucfirst($newStatus) . ' recorded for ' . $dose['med_name'] . '.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return [false, 'Could not save. Please try again.'];
    }
}

function send_email(string $to, string $subject, string $body): bool
{
    if (!MAIL_ENABLED) return false; // local demo: links are shown on screen instead
    $from = filter_var(MAIL_FROM, FILTER_VALIDATE_EMAIL) ? MAIL_FROM : 'no-reply@localhost';
    $headers = implode("\r\n", [
        'From: DoseBuddy <' . $from . '>',
        'Reply-To: ' . $from,
        'Content-Type: text/plain; charset=UTF-8',
        'X-Mailer: DoseBuddy',
    ]);
    // Envelope sender (-f) must match the domain on cPanel, or mail is rejected/spam.
    return @mail($to, $subject, $body, $headers, '-f' . $from);
}
