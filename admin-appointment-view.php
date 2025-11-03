<?php
// admin-appointment-view.php — show ONE appointment to Admins
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/guards.php';
require_login();

$user = $_SESSION['user'] ?? [];
if (($user['role'] ?? '') !== 'Admin') {
  $_SESSION['flash_error'] = 'Admins only.';
  header('Location: index.php'); exit;
}

$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
if ($BASE === '/') $BASE = '';

/* Inputs */
$apptId = (int)($_GET['id'] ?? 0);            // required appointment id
$nid    = (int)($_GET['nid'] ?? 0);           // optional notification id, to mark as read
$filter = trim((string)($_GET['filter'] ?? ''));   // preserve All/Unread context when going back

if ($apptId <= 0) {
  $_SESSION['flash_error'] = 'Missing appointment id.';
  header('Location: '.$BASE.'/notifications.php?type=appointment'); exit;
}

/* Fetch appointment with joined names */
$sql = "
  SELECT a.id, a.patient_id, a.booked_by_user_id, a.doctor_id,
         a.starts_at, a.ends_at, a.duration_minutes, a.reason, a.status, a.created_at,

         CONCAT(p.first_name, ' ', COALESCE(p.last_name,'')) AS patient_name,
         udoc.name AS doctor_name,
         ubook.name AS booked_by_name
  FROM appointments a
  LEFT JOIN patients p    ON p.id   = a.patient_id
  LEFT JOIN users    udoc ON udoc.id = a.doctor_id
  LEFT JOIN users    ubook ON ubook.id = a.booked_by_user_id
  WHERE a.id = :id
  LIMIT 1
";
$st = $pdo->prepare($sql);
$st->execute([':id'=>$apptId]);
$appt = $st->fetch(PDO::FETCH_ASSOC);

if (!$appt) {
  $_SESSION['flash_error'] = 'Appointment not found.';
  header('Location: '.$BASE.'/notifications.php?type=appointment'); exit;
}

/* Optionally mark the related notification as read when navigated from a notif */
if ($nid > 0) {
  $st = $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW()
                       WHERE id = :nid AND user_id = :uid");
  $st->execute([':nid'=>$nid, ':uid'=>(int)($user['id'] ?? 0)]);
}

/* Build Back href: go to notifications; preserve unread/all context if provided */
$backQuery = [];
// If you came from the notifications page using our two-tab design,
// preserve which tab you were on.
if ($filter === 'unread') {
  $backQuery['filter'] = 'unread';
}
// Admin also sees appointment-only by default here, so keep that filter.
$backQuery['type'] = 'appointment';

$backHref = $BASE . '/notifications.php' . ($backQuery ? ('?' . http_build_query($backQuery)) : '');

$pageTitle = 'Appointment #'.$apptId;
include __DIR__ . '/partials/header.php';

function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<style>
  /* Back pill like your screenshot */
  .btn-back{
    display:inline-flex; align-items:center; gap:.35rem;
    padding:.55rem .95rem; border-radius:999px;
    background: var(--bs-body-bg, #fff);
    border:1px solid var(--bs-border-color, #dee2e6);
    color: var(--bs-body-color, #212529); text-decoration:none;
    transition: background .15s ease, color .15s ease, border-color .15s ease, box-shadow .15s ease;
    box-shadow: 0 1px 0 rgba(0,0,0,.02);
    font-weight: 600;
  }
  .btn-back:hover{
    background: var(--bs-light, #f8f9fa);
    color: var(--bs-body-color, #212529);
    border-color: var(--bs-border-color, #dee2e6);
    text-decoration:none;
  }
  .btn-back i{ font-size:1.05rem; }
</style>

<div class="container" style="max-width: 1000px;">
  <div class="d-flex align-items-center justify-content-between my-3">
    <div class="d-flex align-items-center gap-2">
      <a class="btn-back" href="<?= h($backHref) ?>">
        <i class="ri-arrow-go-back-line"></i><span>Back</span>
      </a>
      <h5 class="mb-0 d-flex align-items-center gap-2">
        <i class="ri-calendar-check-line text-primary"></i> Appointment details
      </h5>
    </div>
  </div>

  <div class="card border-0 rounded-4 shadow-sm">
    <div class="card-body">
      <div class="row g-3">
        <div class="col-md-6">
          <div class="small text-muted mb-1">Patient</div>
          <div class="fw-semibold">
            <?= h($appt['patient_name'] ?: ('#'.$appt['patient_id'])) ?>
          </div>
        </div>

        <div class="col-md-6">
          <div class="small text-muted mb-1">Doctor</div>
          <div class="fw-semibold">
            <?= h($appt['doctor_name'] ?: ('#'.$appt['doctor_id'])) ?>
          </div>
        </div>

        <div class="col-md-4">
          <div class="small text-muted mb-1">Starts at</div>
          <div class="fw-semibold">
            <?= $appt['starts_at'] ? h(date('Y-m-d H:i:s', strtotime((string)$appt['starts_at']))) : '—' ?>
          </div>
        </div>
        <div class="col-md-4">
          <div class="small text-muted mb-1">Ends at</div>
          <div class="fw-semibold">
            <?= $appt['ends_at'] ? h(date('Y-m-d H:i:s', strtotime((string)$appt['ends_at']))) : '—' ?>
          </div>
        </div>
        <div class="col-md-4">
          <div class="small text-muted mb-1">Duration</div>
          <div class="fw-semibold"><?= (int)($appt['duration_minutes'] ?? 0) ?> min</div>
        </div>

        <div class="col-md-4">
          <div class="small text-muted mb-1">Status</div>
          <span class="badge text-bg-light"><?= h((string)$appt['status']) ?></span>
        </div>
        <div class="col-md-8">
          <div class="small text-muted mb-1">Booked by</div>
          <div class="fw-semibold">
            <?= $appt['booked_by_user_id']
                ? h(($appt['booked_by_name'] ?: ('user #'.$appt['booked_by_user_id'])))
                : '—' ?>
          </div>
        </div>

        <div class="col-12">
          <div class="small text-muted mb-1">Reason</div>
          <div class="border rounded p-3 bg-light-subtle" style="min-height: 80px;">
            <?= ($reason = trim((string)($appt['reason'] ?? ''))) !== '' ? nl2br(h($reason)) : '<span class="text-muted">No reason provided</span>' ?>
          </div>
        </div>

        <div class="col-12">
          <div class="small text-muted mb-1">Created</div>
          <div class="fw-semibold"><?= h(date('Y-m-d H:i:s', strtotime((string)$appt['created_at']))) ?></div>
        </div>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/partials/footer.php'; ?>
