<?php
// admin-feedback-view.php — show ONE feedback to Admins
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
$fid    = (int)($_GET['id'] ?? 0);          // feedback id
$nid    = (int)($_GET['nid'] ?? 0);         // notification id (to auto mark-read)
$filter = trim((string)($_GET['filter'] ?? ''));  // preserve All/Unread context

if ($fid <= 0) {
  $_SESSION['flash_error'] = 'Missing feedback id.';
  header('Location: ' . $BASE . '/notifications.php?type=feedback'); exit;
}

/* Fetch feedback + joins */
/* Fetch feedback + joins */
/* Fetch feedback + joins */
$sql = "
  SELECT 
    f.id,
    f.patient_id,
    f.doctor_id,
    f.report_id,
    f.rating,
    f.comments,
    f.created_at,
    COALESCE(u_patient.name, CONCAT(p.first_name, ' ', COALESCE(p.last_name,''))) AS patient_name,
    u_doctor.name AS doctor_name
  FROM patient_feedback f
  LEFT JOIN patients p        ON p.id = f.patient_id        -- feedback points to patients.id
  LEFT JOIN users   u_patient ON u_patient.id = p.user_id    -- patient's user (full name lives here)
  LEFT JOIN users   u_doctor  ON u_doctor.id  = f.doctor_id  -- doctor’s user
  WHERE f.id = :id
  LIMIT 1
";


$st = $pdo->prepare($sql);
$st->execute([':id' => $fid]);
$fb = $st->fetch(PDO::FETCH_ASSOC);


$st = $pdo->prepare($sql);
$st->execute([':id' => $fid]);
$fb = $st->fetch(PDO::FETCH_ASSOC);

if (!$fb) {
  $_SESSION['flash_error'] = 'Feedback not found.';
  header('Location: ' . $BASE . '/notifications.php?type=feedback'); exit;
}

/* If opened from a notification, mark it read */
if ($nid > 0) {
  $upd = $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = :nid AND user_id = :uid");
  $upd->execute([':nid' => $nid, ':uid' => (int)($user['id'] ?? 0)]);
}

/* Build Back href (keep your current context) */
$q = ['type' => 'feedback'];
if ($filter === 'unread') $q['filter'] = 'unread';
$backHref = $BASE . '/notifications.php' . ($q ? ('?' . http_build_query($q)) : '');

$pageTitle = 'Feedback #' . $fid;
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

<div class="container" style="max-width: 900px;">
  <div class="d-flex align-items-center justify-content-between my-3">
    <div class="d-flex align-items-center gap-2">
      <a class="btn-back" href="<?= h($backHref) ?>">
        <i class="ri-arrow-go-back-line"></i><span>Back</span>
      </a>
      <h5 class="mb-0 d-flex align-items-center gap-2">
        <i class="ri-feedback-line text-primary"></i> Feedback details
      </h5>
    </div>
  </div>

  <div class="card border-0 rounded-4 shadow-sm">
    <div class="card-body">
      <div class="row g-3">
        <div class="col-12">
          <div class="small text-muted mb-1">Patient</div>
          <div class="fw-semibold"><?= h($fb['patient_name'] ?: ('#'.$fb['patient_id'])) ?></div>
        </div>

        <div class="col-12">
          <div class="small text-muted mb-1">Doctor</div>
          <div class="fw-semibold"><?= h($fb['doctor_name'] ?: ('#'.$fb['doctor_id'])) ?></div>
        </div>

        <div class="col-md-4">
          <div class="small text-muted mb-1">Rating</div>
          <div class="fw-semibold"><?= (int)$fb['rating'] ?>/5</div>
        </div>

        <div class="col-md-4">
          <div class="small text-muted mb-1">Report ID</div>
          <div class="fw-semibold"><?= $fb['report_id'] ? (int)$fb['report_id'] : '—'; ?></div>
        </div>

        <div class="col-md-4">
          <div class="small text-muted mb-1">Submitted</div>
          <div class="fw-semibold"><?= h(date('Y-m-d H:i:s', strtotime((string)$fb['created_at']))) ?></div>
        </div>

        <div class="col-12">
          <div class="small text-muted mb-1">Comments</div>
          <div class="border rounded p-3 bg-light-subtle" style="min-height: 80px;">
            <?= ($c = trim((string)($fb['comments'] ?? ''))) !== '' ? nl2br(h($c)) : '<span class="text-muted">No comments</span>' ?>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/partials/footer.php'; ?>
