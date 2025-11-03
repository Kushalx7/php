<?php
// appointments.php — create + list (upcoming & history) + actions for Doctor/Admin
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) { session_start(); }

// Prevent stale pages from being served from browser cache
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

require_once __DIR__ . '/config.php';     // $pdo
require_once __DIR__ . '/guards.php';     // require_login(), require_role()

require_login();

$user      = $_SESSION['user'];
$user_id   = (int)$user['id'];
$role      = $user['role'] ?? 'Guest';
$pageTitle = 'Appointments';

// Compute $BASE early so redirects can use it
$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
if ($BASE === '/') { $BASE = ''; }

/* Role-aware home for Back button and success redirects */
$roleHome = [
  'Admin'  => $BASE . '/admin-dashboard.php',
  'Doctor' => $BASE . '/doctor-dashboard.php',
  'Patient'=> $BASE . '/index.php',
];
$backHref = $roleHome[$role] ?? ($BASE . '/index.php');

// CSRF
if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf'];

// Helpers
function flash(string $key, string $msg): void { $_SESSION[$key] = $msg; }
function back_to_self(): void { header('Location: appointments.php'); exit; }

/**
 * Ensure there is a patients.id for a logged-in user (Patient role).
 */
function ensure_patient_row_for_user(PDO $pdo, array $user): int {
  $email = strtolower(trim((string)($user['email'] ?? '')));
  $name  = trim((string)($user['name'] ?? ''));

  // Try email first
  if ($email !== '') {
    $s = $pdo->prepare("SELECT id FROM patients WHERE email = :email LIMIT 1");
    $s->execute([':email' => $email]);
    $row = $s->fetch();
    if ($row && isset($row['id'])) return (int)$row['id'];
  }

  // Try name match
  $first = $name; $last = '';
  if (strpos($name, ' ') !== false) {
    $parts = preg_split('/\s+/', $name, 2);
    $first = $parts[0];
    $last  = $parts[1] ?? '';
  }
  $s = $pdo->prepare("SELECT id FROM patients WHERE first_name = :first AND last_name = :last LIMIT 1");
  $s->execute([':first' => $first, ':last' => $last]);
  $row = $s->fetch();
  if ($row && isset($row['id'])) return (int)$row['id'];

  // Create minimal patient record
  $ins = $pdo->prepare("
    INSERT INTO patients (first_name, last_name, email)
    VALUES (:first, :last, :email)
  ");
  $ins->execute([':first' => $first ?: 'Patient', ':last' => $last, ':email' => $email ?: null]);
  return (int)$pdo->lastInsertId();
}

/* ====================================================================
   ===== BEGIN NOTIFICATIONS (inline helpers, no extra files)      =====
   ==================================================================== */
if (!function_exists('notif_create')) {
  /**
   * Insert a notification for a given users.id (force unread + timestamp)
   */
  function notif_create(PDO $pdo, int $user_id, string $type, string $title, string $body, ?string $link = null, $meta = []): int {
    if ($user_id <= 0) return 0;
    $sql = "INSERT INTO notifications (user_id, type, title, body, link, meta, is_read, created_at)
            VALUES (:u, :t, :ti, :b, :l, :m, 0, NOW())";
    $stmt = $pdo->prepare($sql);
    $metaJson = $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : null;
    $stmt->execute([
      ':u'  => $user_id,
      ':t'  => $type,
      ':ti' => $title,
      ':b'  => $body,
      ':l'  => $link,
      ':m'  => $metaJson
    ]);
    return (int)$pdo->lastInsertId();
  }
}
if (!function_exists('notif_human')) {
  function notif_human(string $dt): string {
    return date('D, M j Y g:i A', strtotime($dt));
  }
}
/* ====================================================================
   ===== END NOTIFICATIONS helpers                                  =====
   ==================================================================== */

// --- Read lists for selects (role-aware) ---
$doctors  = [];
$patients = [];

if (in_array($role, ['Admin','Patient'], true)) {
  $doctors = $pdo->query("SELECT id, name FROM users WHERE role='Doctor' ORDER BY name")->fetchAll();
}
if (in_array($role, ['Admin','Doctor'], true)) {
  $patients = $pdo->query("SELECT id, CONCAT_WS(' ', first_name, last_name) AS name FROM patients ORDER BY last_name, first_name")->fetchAll();
}

// --- Handle create (POST) — ONLY patients can book ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
  if ($role !== 'Patient') {
    flash('flash_error', 'Only patients can book appointments.');
    back_to_self();
  }

  // CSRF
  if (empty($_POST['csrf']) || !hash_equals($_SESSION['csrf'], (string)$_POST['csrf'])) {
    flash('flash_error', 'Invalid request. Please try again.');
    back_to_self();
  }

  // Normalize inputs
  $doctor_id  = isset($_POST['doctor_id']) ? (int)$_POST['doctor_id'] : null; // users.id of the doctor
  try {
    $patient_id = ensure_patient_row_for_user($pdo, $user); // map patient login to patients.id
  } catch (Throwable $e) {
    error_log('ensure_patient_row_for_user failed: '.$e->getMessage());
    flash('flash_error', 'Could not link your account to a patient record.');
    back_to_self();
  }

  $reason   = trim((string)($_POST['reason'] ?? ''));
  $startStr = trim((string)($_POST['starts_at'] ?? ''));
  $duration = (int)($_POST['duration_mins'] ?? 30);
  if ($duration < 10) $duration = 10;
  if ($duration > 240) $duration = 240;

  $errors = [];
  if (!$doctor_id)  { $errors['doctor_id']  = 'Select a doctor.'; }
  if (!$patient_id) { $errors['patient_id'] = 'Select a patient.'; }
  if ($reason === '') { $errors['reason'] = 'Please add a reason/short note.'; }

  // Parse datetime-local -> Y-m-d H:i:s
  $starts_at = null; $ends_at = null;
  if ($startStr) {
    $ts = strtotime($startStr);
    if ($ts !== false) {
      $starts_at = date('Y-m-d H:i:00', $ts);
      $ends_at   = date('Y-m-d H:i:00', $ts + $duration * 60);
    }
  }
  if (!$starts_at || !$ends_at) {
    $errors['starts_at'] = 'Pick a valid date & time.';
  }

  // Prevent overlap for the same doctor
  if (!$errors) {
    $sql = "SELECT COUNT(*) AS c
            FROM appointments
            WHERE doctor_id = :doc
              AND (:start < ends_at) AND (:end > starts_at)";
    $st  = $pdo->prepare($sql);
    $st->execute([':doc' => $doctor_id, ':start' => $starts_at, ':end' => $ends_at]);
    $row = $st->fetch();
    if (($row['c'] ?? 0) > 0) {
      $errors['_global'] = 'That time overlaps another appointment for the doctor.';
    }
  }

  if ($errors) {
    $_SESSION['form_errors'] = $errors;
    $_SESSION['form_data']   = $_POST;
    flash('flash_error', 'Please fix the errors below.');
    back_to_self(); // PRG
  }

  try {
    // Save who booked (users.id) so we can notify the correct patient later
    $ins = $pdo->prepare("
      INSERT INTO appointments (patient_id, booked_by_user_id, doctor_id, starts_at, ends_at, reason, status)
      VALUES (:pid, :uid, :did, :start, :end, :reason, 'Scheduled')
    ");
    $ins->execute([
      ':pid'    => $patient_id,
      ':uid'    => $user_id,      // who booked (users.id)
      ':did'    => $doctor_id,
      ':start'  => $starts_at,
      ':end'    => $ends_at,
      ':reason' => $reason,
    ]);

    /* ==============================================================
       ===== NOTIFY DOCTOR ONLY on creation                        =====
       ============================================================== */
    $appointment_id  = (int)$pdo->lastInsertId();
    $doctor_user_id  = (int)$doctor_id; // doctor_id is a users.id
    $whenText        = notif_human($starts_at);
    $link            = $BASE . '/appointments.php';

    if ($doctor_user_id > 0) {
      notif_create(
        $pdo,
        $doctor_user_id,
        'appointment_created',
        'New appointment scheduled',
        "An appointment was scheduled for {$whenText}.",
        $link,
        ['appointment_id' => $appointment_id]
      );
    }

    flash('flash_success', 'Appointment booked.');
    header('Location: ' . $backHref);
    exit;
  } catch (Throwable $e) {
    error_log('Appointment insert failed: '.$e->getMessage());
    flash('flash_error', 'Could not create appointment. Please try again.');
    back_to_self();
  }
}

// --- Fetch Upcoming & History (role-filtered) ---
$now = date('Y-m-d H:i:00');

// Names for joins
$userNameU    = "CONCAT(u.name, ' (Dr)')";
$patientNameP = "COALESCE(CONCAT(p.first_name, ' ', p.last_name), up.name)";

// Build base where clause depending on role
$where = "1=1";
$params = [];

if ($role === 'Admin') {
  // no extra filter
} elseif ($role === 'Doctor') {
  $where = "a.doctor_id = :id";
  $params[':id'] = $user_id;
} else { // Patient
  try {
    $pidForFilter = ensure_patient_row_for_user($pdo, $user);
    $where = "a.patient_id = :id";
    $params[':id'] = $pidForFilter;
  } catch (Throwable $e) {
    $where = "1=0";
  }
}

$baseSelect = "
  SELECT a.*,
         {$patientNameP} AS patient_name,
         u.name AS doctor_name
  FROM appointments a
  LEFT JOIN patients p ON p.id = a.patient_id
  LEFT JOIN users up    ON up.id = a.patient_id   -- legacy safety
  JOIN users u          ON u.id = a.doctor_id
  WHERE {$where}
";

$upcoming = $pdo->prepare($baseSelect . " AND a.starts_at >= :now ORDER BY a.starts_at ASC");
$upParams = array_merge($params, [':now' => $now]);
$upcoming->execute($upParams);
$upcomingRows = $upcoming->fetchAll();

$history = $pdo->prepare($baseSelect . " AND a.starts_at < :now ORDER BY a.starts_at DESC");
$histParams = array_merge($params, [':now' => $now]);
$history->execute($histParams);
$historyRows = $history->fetchAll();

// Form state (after validation error)
$form_errors = $_SESSION['form_errors'] ?? [];
$form_data   = $_SESSION['form_data'] ?? [];
unset($_SESSION['form_errors'], $_SESSION['form_data']);

include __DIR__ . '/partials/header.php';
?>

<style>
  /* ===== Scrollable History (7 visible rows) ===== */
  .history-scroll { overflow: hidden; }                         /* clip card edges */
  .history-scroll .table-wrap {
    max-height: 360px;                                         /* fallback; JS will compute exact height */
    overflow: auto;
    scrollbar-gutter: stable;
  }
  .history-scroll thead th {                                   /* sticky header while scrolling */
    position: sticky;
    top: 0;
    z-index: 1;
  }
  /* Slightly tighter row height so 7 rows fit nicely */
  #historyTable tbody td { padding-top: .60rem; padding-bottom: .60rem; }
</style>

<div class="container" style="max-width: 1100px;">
  <div class="d-flex justify-content-between align-items-center my-4">
    <h3 class="m-0"><i class="ri-calendar-check-fill"></i> Appointments</h3>
    <a class="btn btn-back" href="<?= htmlspecialchars($backHref) ?>">
      <i class="ri-arrow-go-back-line me-1"></i> Back
    </a>
  </div>

  <!-- Flash -->
  <?php if (!empty($_SESSION['flash_success']) || !empty($_SESSION['flash_error'])): ?>
    <div class="mb-3" id="flash-messages">
      <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success alert-dismissible auto-dismiss fade show rounded-3" role="alert" data-timeout="3000">
          <?= htmlspecialchars($_SESSION['flash_success']) ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php unset($_SESSION['flash_success']); endif; ?>
      <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger alert-dismissible auto-dismiss fade show rounded-3" role="alert" data-timeout="5000">
          <?= htmlspecialchars($_SESSION['flash_error']) ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php unset($_SESSION['flash_error']); endif; ?>
    </div>
  <?php endif; ?>

  <script>
    document.addEventListener("DOMContentLoaded", function () {
      const wrap = document.getElementById('flash-messages');
      if (!wrap) return;
      wrap.querySelectorAll('.alert.auto-dismiss').forEach(function (el) {
        const timeout = parseInt(el.getAttribute('data-timeout') || '3000', 10);
        setTimeout(function () {
          try {
            if (window.bootstrap && bootstrap.Alert) {
              bootstrap.Alert.getOrCreateInstance(el).close();
            } else {
              el.classList.remove('show');
              el.addEventListener('transitionend', () => el.remove(), { once: true });
              setTimeout(() => el.remove(), 300);
            }
          } catch (e) { el.remove(); }
        }, timeout);
      });
    });
  </script>

  <!-- ===== Book Appointment ===== (Patients only) -->
  <?php if ($role === 'Patient'): ?>
  <div class="card border-0 rounded-4 mb-4">
    <div class="card-body">
      <h5 class="card-title mb-3"><i class="ri-add-circle-fill"></i> Book an Appointment</h5>

      <?php if (!empty($form_errors['_global'])): ?>
        <div class="alert alert-warning rounded-3 mb-3">
          <?= htmlspecialchars($form_errors['_global']) ?>
        </div>
      <?php endif; ?>

      <form method="post" class="row gy-3 needs-validation" novalidate>
        <input type="hidden" name="action" value="create">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">

        <div class="col-md-6">
          <label class="form-label">Doctor</label>
          <select name="doctor_id" class="form-select" required>
            <option value="">Choose...</option>
            <?php foreach ($doctors as $d): ?>
              <option value="<?= (int)$d['id'] ?>" <?= (isset($form_data['doctor_id']) && (int)$form_data['doctor_id'] === (int)$d['id']) ? 'selected' : '' ?>>
                <?= htmlspecialchars($d['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <?php if (!empty($form_errors['doctor_id'])): ?>
            <div class="invalid-feedback d-block"><?= htmlspecialchars($form_errors['doctor_id']) ?></div>
          <?php endif; ?>
        </div>

        <div class="col-md-6">
          <label class="form-label">Date & Time</label>
          <input type="datetime-local" name="starts_at" class="form-control" required
                 value="<?= htmlspecialchars($form_data['starts_at'] ?? '') ?>">
          <?php if (!empty($form_errors['starts_at'])): ?>
            <div class="invalid-feedback d-block"><?= htmlspecialchars($form_errors['starts_at']) ?></div>
          <?php endif; ?>
        </div>

        <div class="col-md-3">
          <label class="form-label">Duration (mins)</label>
          <input type="number" name="duration_mins" class="form-control" min="10" max="240" step="5"
                 value="<?= htmlspecialchars((string)($form_data['duration_mins'] ?? 30)) ?>" required>
        </div>

        <div class="col-md-9">
          <label class="form-label">Reason / Notes</label>
          <input type="text" name="reason" class="form-control" maxlength="255"
                 value="<?= htmlspecialchars($form_data['reason'] ?? '') ?>" required>
          <?php if (!empty($form_errors['reason'])): ?>
            <div class="invalid-feedback d-block"><?= htmlspecialchars($form_errors['reason']) ?></div>
          <?php endif; ?>
        </div>

        <div class="col-12">
          <button class="btn btn-primary"><i class="ri-calendar-check-fill"></i> Book</button>
        </div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <!-- ===== Existing Appointments ===== -->
  <div class="card border-0 rounded-4">
    <div class="card-body">
      <h5 class="card-title"><i class="ri-file-list-3-fill"></i> Existing Appointments</h5>

      <?php if (!$upcomingRows && !$historyRows): ?>
        <div class="text-center text-muted py-5">
          <div style="font-size:54px;"><i class="ri-calendar-event-fill"></i></div>
          <div>No appointments yet.</div>
        </div>
      <?php else: ?>

        <?php if ($upcomingRows): ?>
          <h6 class="mt-3 mb-2">Upcoming</h6>
          <div class="table-responsive mb-4">
            <table class="table align-middle">
              <thead>
                <tr>
                  <th>When</th>
                  <th>Doctor</th>
                  <th>Patient</th>
                  <th>Status</th>
                  <th>Reason</th>
                  <?php if (in_array($role, ['Doctor','Admin'], true)): ?>
                    <th style="width:260px;">Actions</th>
                  <?php endif; ?>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($upcomingRows as $a): ?>
                  <tr>
                    <td>
                      <?= htmlspecialchars(date('D, M j Y, H:i', strtotime($a['starts_at']))) ?>
                      — <?= htmlspecialchars(date('H:i', strtotime($a['ends_at']))) ?>
                    </td>
                    <td><?= htmlspecialchars($a['doctor_name'] ?? '') ?></td>
                    <td><?= htmlspecialchars($a['patient_name'] ?? '') ?></td>
                    <td><span class="badge bg-info"><?= htmlspecialchars($a['status']) ?></span></td>
                    <td><?= htmlspecialchars($a['reason'] ?? '') ?></td>

                    <?php if (in_array($role, ['Doctor','Admin'], true)): ?>
                      <td>
                        <?php
                          $status = strtolower($a['status']);
                          $id     = (int)$a['id'];
                          // Helper to render a small post form button
                          $btn = function(string $label, string $action, string $class='btn-outline-secondary') use ($csrf, $id) {
                            return '
                              <form method="post" action="appointment-status.php" style="display:inline-block;margin-right:6px;">
                                <input type="hidden" name="csrf" value="'.htmlspecialchars($csrf).'">
                                <input type="hidden" name="id" value="'.$id.'">
                                <input type="hidden" name="action" value="'.$action.'">
                                <button class="btn btn-sm '.$class.'" type="submit">'.$label.'</button>
                              </form>
                            ';
                          };

                          if ($status === 'scheduled') {
                            echo $btn('Approve', 'approve', 'btn-success');
                            echo $btn('Decline', 'decline', 'btn-danger');
                            echo $btn('Cancel',  'cancel');
                          } elseif ($status === 'approved') {
                            echo $btn('Complete', 'complete', 'btn-primary');
                            echo $btn('Cancel',   'cancel');
                          } else {
                            echo '<span class="text-muted">—</span>';
                          }
                        ?>
                      </td>
                    <?php endif; ?>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>

        <?php if ($historyRows): ?>
          <h6 class="mt-3 mb-2">History</h6>

          <!-- ===== Scrollable History wrapper ===== -->
          <div class="history-scroll card border-0">
            <div class="table-wrap table-responsive">
              <table class="table align-middle mb-0" id="historyTable">
                <thead class="table-light">
                  <tr>
                    <th>When</th>
                    <th>Doctor</th>
                    <th>Patient</th>
                    <th>Status</th>
                    <th>Reason</th>
                    <?php if (in_array($role, ['Doctor','Admin'], true)): ?>
                      <th style="width:260px;">Actions</th>
                    <?php endif; ?>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($historyRows as $a): ?>
                    <tr class="text-muted">
                      <td>
                        <?= htmlspecialchars(date('D, M j Y, H:i', strtotime($a['starts_at']))) ?>
                        — <?= htmlspecialchars(date('H:i', strtotime($a['ends_at']))) ?>
                      </td>
                      <td><?= htmlspecialchars($a['doctor_name'] ?? '') ?></td>
                      <td><?= htmlspecialchars($a['patient_name'] ?? '') ?></td>
                      <td><span class="badge bg-secondary"><?= htmlspecialchars($a['status']) ?></span></td>
                      <td><?= htmlspecialchars($a['reason'] ?? '') ?></td>
                      <?php if (in_array($role, ['Doctor','Admin'], true)): ?>
                        <td><span class="text-muted">—</span></td>
                      <?php endif; ?>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
          <!-- ===== End scrollable history ===== -->

        <?php endif; ?>

      <?php endif; ?>
    </div>
  </div>
</div>

<script>
  // Size history container to exactly N rows (sticky header stays visible)
  (function () {
    const tbl  = document.getElementById('historyTable');
    const wrap = tbl?.closest('.history-scroll')?.querySelector('.table-wrap');
    if (!tbl || !wrap) return;

    const thead = tbl.tHead;
    const firstRow = tbl.tBodies[0]?.rows[0];
    if (!firstRow) return;

    const rowH  = firstRow.getBoundingClientRect().height || 48; // fallback
    const headH = thead ? thead.getBoundingClientRect().height : 40;
    const visibleRows = 7; // change to 6 if you want six visible rows

    const maxH = Math.round(headH + rowH * visibleRows);
    wrap.style.maxHeight = maxH + 'px';

    // If there are <= visibleRows, show all without scroll
    const totalRows = tbl.tBodies[0].rows.length;
    if (totalRows <= visibleRows) {
      wrap.style.maxHeight = '';
      wrap.style.overflow = 'visible';
    }
  })();
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
