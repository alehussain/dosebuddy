<?php
declare(strict_types=1);
/**
 * Optional background reminders. Run every 15 minutes from cPanel cron:
 *   php /home/USER/dosebuddy/cron/reminders.php
 * Bounded: at most 3 reminders per dose, then it stops and alerts the caregiver.
 * The app works without this (browser reminders cover the demo).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require __DIR__ . '/../app/bootstrap.php';

$now = gmdate('Y-m-d H:i:s');
$overdue = all_rows(
    "SELECT d.*, m.name, p.name AS patient_name, p.email AS patient_email
     FROM dose_logs d
     JOIN medicines m ON m.id = d.medicine_id
     JOIN users p ON p.id = d.patient_id
     WHERE d.status = 'pending' AND d.scheduled_at < ? AND d.reminder_count < 3",
    [$now]);

foreach ($overdue as $d) {
    $n = (int)$d['reminder_count'] + 1;
    // Only send reminder n once the dose is (n-1)*30 minutes overdue.
    if (strtotime($d['scheduled_at'] . ' UTC') + ($n - 1) * 1800 > time()) continue;
    q('UPDATE dose_logs SET reminder_count = ? WHERE id = ?', [$n, $d['id']]);
    $title = "Dose reminder ($n of 3): {$d['name']}";
    $body = "{$d['name']} was due and is not recorded yet. Open DoseBuddy to record it.";
    notify((int)$d['patient_id'], 'reminder', $title, $body, "reminder:{$d['id']}:$n");
    send_email($d['patient_email'], $title, $body);
    if ($n === 3) { // final escalation to caregiver, then silence
        notify_caregiver((int)$d['patient_id'], 'overdue',
            "Overdue dose: {$d['name']}",
            "{$d['patient_name']}'s {$d['name']} dose is overdue and unrecorded after 3 reminders.",
            "overdue:{$d['id']}");
    }
    echo "Reminder $n for dose {$d['id']} ({$d['name']})\n";
}
echo 'Done. ' . count($overdue) . " overdue dose(s) checked.\n";
