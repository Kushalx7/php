<?php
// appointment-status.php — update status + notify patient, doctor, and admins (UI hides self-actions)
declare(strict_types=1);
if (session_status() === PHP_SESSION_NONE) { session_start(); }

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/guards.php';

require_login();

$user    = $_SESSION['user'] ?? [];
$user_id = (int)($user['id'] ?? 0);
$role    = (string)($user['role'] ?? 'Guest');
$name    = (string)($user['name'] ?? '');

/* ---------- Base path for links ---------- */
$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
if ($BASE === '/') { $BASE = ''; }

/* ---------- Notifications (helpers) ---------- */
if (!function_exists('notif_create')) {
  function notif_create(PDO $pdo, int $user_id, string $type, string $title, string $body, ?string $link = null, $meta = []): int {
    if ($user_id <= 0) return 0;
    $sql = "INSERT INTO notifications (user_id, type, title, body, link, meta, is_read, created_at)
            VALUES (:u, :t, :ti, :b, :l, :m, 0, NOW())";
    $st  = $pdo->prepare($sql);
    $st->execute([
      ':u'  => $user_id,
      ':t'  => $type,
      ':ti' => $title,
      ':b'  => $body,
      ':l'  => $link,
      ':m'  => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
    ]);
    return (int)$pdo->lastInsertId();
  }
}
if (!function_exists('notif_human')) {
  function notif_human(?string $dt): string {
    return $dt ? date('D, M j Y g:i A', strtotime($dt)) : '';
  }
}

/* ---------- CSRF ---------- */
if (
  $_SERVER['REQUEST_METHOD'] !== 'POST' ||
  empty($_POST['csrf']) ||
  empty($_SESSION['csrf']) ||
  !hash_equals($_SESSION['csrf'], (string)$_POST['csrf'])
) {
  $_SESSION['flash_error'] = 'Invalid request.';
  header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'index.php'));
  exit;
}

/* ---------- Inputs ---------- */
$appt_id = (int)($_POST['id'] ?? ($_POST['appointment_id'] ?? 0));
$action  = strtolower(trim((string)($_POST['action'] ?? '')));

$map = [
  'approve'   => 'Approved',
  'approved'  => 'Approved',
  'decline'   => 'Declined',
  'declined'  => 'Declined',
  'cancel'    => 'Canceled',   // exact spelling matches schema
  'canceled'  => 'Canceled',
  'cancelled' => 'Canceled',
  'complete'  => 'Completed',
  'completed' => 'Completed',
];
if (!$appt_id || !isset($map[$action])) {
  $_SESSION['flash_error'] = 'Unknown action.';
  header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'index.php'));
  exit;
}
$target = $map[$action];

/* ---------- Load appointment & authorize ---------- */
$st = $pdo->prepare("
  SELECT a.id, a.doctor_id, a.patient_id, a.booked_by_user_id, a.starts_at, a.status,
         u.name AS doctor_name
  FROM appointments a
  JOIN users u ON u.id = a.doctor_id
  WHERE a.id = :id
  LIMIT 1
");
$st->execute([':id' => $appt_id]);
$app = $st->fetch(PDO::FETCH_ASSOC);

if (!$app) {
  $_SESSION['flash_error'] = 'Appointment not found.';
  header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'index.php'));
  exit;
}

if (!in_array($role, ['Doctor','Admin'], true) ||
    ($role === 'Doctor' && (int)$app['doctor_id'] !== $user_id)) {
  $_SESSION['flash_error'] = 'You do not have permission for that action.';
  header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'index.php'));
  exit;
}

/* ---------- Update + Notify ---------- */
try {
  // 1) Update status
  $up = $pdo->prepare("UPDATE appointments SET status = :s WHERE id = :id");
  $up->execute([':s' => $target, ':id' => $appt_id]);

  // 2) Common display/link bits
  $whenText   = notif_human($app['starts_at'] ?? null);
  $link       = $BASE . '/appointments.php';
  $adminLink  = $BASE . '/admin-appointment-view.php?id=' . $appt_id; // deep link for Admin

  // 3) Resolve patient user id + name
  $patient_user_id = (int)($app['booked_by_user_id'] ?? 0);
  $patient_name    = '';
  if ($patient_user_id <= 0) {
    $q = $pdo->prepare("
      SELECT p.first_name, p.last_name, p.email,
             ue.id  AS user_by_email,
             ul.id  AS user_legacy,
             un.id  AS user_by_name
      FROM appointments a
      LEFT JOIN patients p ON p.id = a.patient_id
      LEFT JOIN users   ue ON ue.email = p.email
      LEFT JOIN users   ul ON ul.id    = a.patient_id
      LEFT JOIN users   un ON un.name  = TRIM(CONCAT(COALESCE(p.first_name,''),' ',COALESCE(p.last_name,'')))
      WHERE a.id = :id
      LIMIT 1
    ");
    $q->execute([':id' => $appt_id]);
    if ($r = $q->fetch(PDO::FETCH_ASSOC)) {
      foreach (['user_by_email','user_legacy','user_by_name'] as $k) {
        if (!$patient_user_id && !empty($r[$k])) $patient_user_id = (int)$r[$k];
      }
      $patient_name = trim((string)($r['first_name'] ?? '') . ' ' . (string)($r['last_name'] ?? ''));
    }
  } else {
    $q = $pdo->prepare("SELECT name FROM users WHERE id = :id LIMIT 1");
    $q->execute([':id' => $patient_user_id]);
    $patient_name = (string)$q->fetchColumn();
  }

  // 4) Doctor ids/names
  $doctor_user_id = (int)$app['doctor_id'];             // users.id
  $doctor_name    = (string)($app['doctor_name'] ?? '');

  // 5) Canonical status + rich meta (used by notifications.php)
  $statusSlug = strtolower($target);
  $baseMeta = [
    'appointment_id'  => (int)$app['id'],
    'status'          => $statusSlug,
    'starts_at'       => $app['starts_at'] ?? null,
    'time_text'       => $whenText,

    // actor
    'actor_id'        => $user_id,
    'actor_role'      => $role,
    'actor_name'      => $name,

    // recipients context
    'doctor_user_id'  => $doctor_user_id,
    'doctor_name'     => $doctor_name,
    'patient_user_id' => $patient_user_id,
    'patient_name'    => $patient_name,
  ];

  // 6) Titles/bodies
  $pt_title = 'Appointment ' . $target;
  $pt_body  = 'Your appointment has been ' . strtolower($target) . ($whenText ? " (Time: {$whenText})." : '.');

  $dr_title = 'Appointment ' . $target;
  $dr_body  = 'The appointment has been ' . strtolower($target) . ($whenText ? " (Time: {$whenText})." : '.');

  // 7) Create notifications (doctor + patient)
  if ($patient_user_id > 0) {
    $metaPt = $baseMeta + ['link' => $link, 'type' => 'appointment'];
    notif_create($pdo, $patient_user_id, 'appointment_status', $pt_title, $pt_body, $link, $metaPt);
  } else {
    error_log("appointment-status: could not resolve patient user id for appt {$appt_id}");
  }

  if ($doctor_user_id > 0) {
    $metaDr = $baseMeta + ['link' => $link, 'type' => 'appointment'];
    notif_create($pdo, $doctor_user_id, 'appointment_status', $dr_title, $dr_body, $link, $metaDr);
  } else {
    error_log("appointment-status: missing doctor user id for appt {$appt_id}");
  }

  // 8) Create ADMIN notifications (only the single appointment, deep link)
  try {
    $adminIds = $pdo->query("SELECT id FROM users WHERE role='Admin'")->fetchAll(PDO::FETCH_COLUMN);
    if ($adminIds) {
      $ad_title = 'Appointment ' . $target;
      // Include who it’s between for quick scanning
      $who = trim(($patient_name ?: 'Patient') . ' ↔ ' . ($doctor_name ?: 'Doctor'));
      $ad_body  = 'Status: ' . $target . ($whenText ? " • {$whenText}" : '') . ' • ' . $who;

      foreach ($adminIds as $aid) {
        $metaAd = $baseMeta + [
          'link' => $adminLink,
          'type' => 'appointment' // IMPORTANT: so Admin view (feedback/appointment) catches it
        ];
        // Use type 'appointment' so it appears under Admin's filtered types
        notif_create($pdo, (int)$aid, 'appointment', $ad_title, $ad_body, $adminLink, $metaAd);
      }
    }
  } catch (Throwable $e) {
    error_log('appointment-status admin notify failed: ' . $e->getMessage());
  }

  $_SESSION['flash_success'] = "Appointment {$target}.";
} catch (Throwable $e) {
  error_log('appointment-status update failed: '.$e->getMessage());
  $_SESSION['flash_error'] = 'Could not update appointment.';
}

header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'doctor-dashboard.php'));
exit;
