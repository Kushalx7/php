<?php
// patient-lab-view.php — Patient: view single lab report (with shared-message support)
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) session_start();
require __DIR__ . '/guards.php';
require_login();
require_once __DIR__ . '/config.php';

$user = $_SESSION['user'] ?? [];
if (($user['role'] ?? 'Guest') !== 'Patient') { header('Location: index.php'); exit; }

$report_id   = (int)($_GET['id'] ?? 0);
$delivery_id = (int)($_GET['delivery_id'] ?? 0);

if (!$report_id) {
  $_SESSION['flash_error'] = 'No report selected.';
  header('Location: patient-lab-reports.php');
  exit;
}

/* Map logged-in user -> patients.id (email → legacy id → name) */
function ensure_patient_row_for_user(PDO $pdo, array $user): int {
  $email = strtolower(trim((string)($user['email'] ?? '')));
  $name  = trim((string)($user['name'] ?? ''));
  if ($email) {
    $s=$pdo->prepare("SELECT id FROM patients WHERE email=:e LIMIT 1");
    $s->execute([':e'=>$email]);
    if ($row=$s->fetch()) return (int)$row['id'];
  }
  $first=$name; $last='';
  if (strpos($name,' ')!==false) { [$first,$last] = preg_split('/\s+/', $name, 2); }
  $s=$pdo->prepare("SELECT id FROM patients WHERE first_name=:f AND last_name=:l LIMIT 1");
  $s->execute([':f'=>$first, ':l'=>$last]);
  if ($row=$s->fetch()) return (int)$row['id'];
  $ins=$pdo->prepare("INSERT INTO patients (first_name,last_name,email) VALUES (:f,:l,:e)");
  $ins->execute([':f'=>$first?:'Patient', ':l'=>$last, ':e'=>$email?:null]);
  return (int)$pdo->lastInsertId();
}
$patient_id = ensure_patient_row_for_user($pdo, $user);

/* Fetch report — IMPORTANT: select lr.findings */
$st = $pdo->prepare("
  SELECT lr.id,
         lr.report_type,
         lr.report_date,
         lr.findings,           -- ← use findings, not notes
         lr.attachment_path,
         lr.doctor_id,
         u.name AS doctor_name
  FROM lab_reports lr
  JOIN users u ON u.id = lr.doctor_id
  WHERE lr.id = :rid AND lr.patient_id = :pid
  LIMIT 1
");
$st->execute([':rid'=>$report_id, ':pid'=>$patient_id]);
$report = $st->fetch();

if (!$report) {
  $_SESSION['flash_error'] = 'Report not found or not accessible.';
  header('Location: patient-lab-reports.php');
  exit;
}

/* If coming from Shared Reports, fetch the delivery message (subject/body/timestamp) */
$delivery = null;
if ($delivery_id > 0) {
  $sd = $pdo->prepare("
    SELECT id, subject, message, created_at, doctor_id
    FROM report_deliveries
    WHERE id = :id AND patient_id = :pid AND report_id = :rid
    LIMIT 1
  ");
  $sd->execute([':id'=>$delivery_id, ':pid'=>$patient_id, ':rid'=>$report_id]);
  $delivery = $sd->fetch() ?: null;
}

$pageTitle = 'View Report';
include __DIR__ . '/partials/header.php';

/* Smart Back Target */
$BASE = $BASE ?? (function () { $b = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/'); return $b === '/' ? '' : $b; })();
if ($delivery) {
  $backHref = $BASE . '/patient-reports-inbox.php';
} else {
  $backHref = (!empty($_SERVER['HTTP_REFERER']) && strpos($_SERVER['HTTP_REFERER'], $_SERVER['HTTP_HOST']) !== false)
    ? $_SERVER['HTTP_REFERER']
    : ($BASE . '/patient-lab-reports.php');
}

/* Print helpers */
$autoPrint = isset($_GET['print']) && $_GET['print'] === '1';
?>
<style>
  @media print {
    .no-print { display: none !important; }
    .card { box-shadow: none !important; border: 0 !important; }
    body { background: #fff !important; }
  }
</style>

<div class="container my-4" style="max-width:900px;">

  <!-- Header: Title • Back • Date • Print -->
  <div class="d-flex align-items-center justify-content-between mb-3 no-print">
    <h5 class="mb-0 fw-semibold d-flex align-items-center gap-2">
      <i class="ri-flask-line text-primary"></i>
      <?= htmlspecialchars($report['report_type'] ?? 'Lab Report') ?>
    </h5>
    <div class="d-flex align-items-center gap-2">
      <button type="button" class="btn btn-outline-primary" onclick="window.print()">
        <i class="ri-printer-line"></i><span class="ms-1">Print</span>
      </button>
      <a class="btn btn-back" href="<?= htmlspecialchars($backHref) ?>">
        <i class="ri-arrow-go-back-line"></i><span>Back</span>
      </a>
      <span class="welcome-badge">
        <i class="ri-calendar-event-line me-1"></i><?= date('l, F j, Y') ?>
      </span>
    </div>
  </div>

  <?php if ($delivery): ?>
    <!-- Doctor's message shared with this report -->
    <div class="alert alert-info d-flex align-items-start gap-2 no-print">
      <i class="ri-mail-send-line fs-5"></i>
      <div>
        <div class="fw-semibold"><?= htmlspecialchars($delivery['subject'] ?: 'Message from your doctor') ?></div>
        <div style="white-space: pre-line;"><?= htmlspecialchars($delivery['message'] ?? '') ?></div>
        <div class="small text-muted mt-1">
          Shared on <?= htmlspecialchars(date('M j, Y H:i', strtotime($delivery['created_at']))) ?>
        </div>
        <div class="mt-2 d-flex gap-2">
          <a class="btn btn-sm btn-outline-primary"
             href="<?= htmlspecialchars($BASE) ?>/patient-message-doctor.php?doctor_id=<?= (int)$report['doctor_id'] ?>&report_id=<?= (int)$report['id'] ?>">
            <i class="ri-chat-1-line"></i> Message Doctor
          </a>
          <a class="btn btn-sm btn-outline-success"
             href="<?= htmlspecialchars($BASE) ?>/patient-feedback.php?doctor_id=<?= (int)$report['doctor_id'] ?>&report_id=<?= (int)$report['id'] ?>">
            <i class="ri-feedback-line"></i> Leave Feedback
          </a>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <div class="card border-0 rounded-4 shadow-sm">
    <div class="card-body">
      <div class="mb-3">
        <strong>Date:</strong> <?= htmlspecialchars(date('M j, Y', strtotime($report['report_date']))) ?><br>
        <strong>Doctor:</strong> <?= htmlspecialchars($report['doctor_name'] ?? 'Unknown') ?>
      </div>

      <h6 class="fw-semibold mb-2">Findings</h6>
      <?php $findings = trim((string)($report['findings'] ?? '')); ?>
      <?php if ($findings !== ''): ?>
        <div class="border rounded-3 p-3 bg-body-tertiary" style="white-space: pre-wrap;">
          <?= nl2br(htmlspecialchars($findings, ENT_QUOTES, 'UTF-8')) ?>
        </div>
      <?php else: ?>
        <div class="text-muted">No findings recorded for this report.</div>
      <?php endif; ?>

      <?php if (!empty($report['attachment_path'])): ?>
        <div class="mt-4 no-print">
          <a class="btn btn-outline-primary"
             href="<?= htmlspecialchars($BASE . '/' . ltrim((string)$report['attachment_path'], '/')) ?>"
             target="_blank" rel="noopener">
            <i class="ri-download-2-line"></i> Download Attachment
          </a>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php if ($autoPrint): ?>
<script>
  // Auto-open print dialog when ?print=1
  window.addEventListener('load', function () { window.print(); });
</script>
<?php endif; ?>

<?php include __DIR__ . '/partials/footer.php'; ?>
