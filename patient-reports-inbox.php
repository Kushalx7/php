<?php
// patient-reports-inbox.php — Patient: reports shared by doctors
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) session_start();
require __DIR__ . '/guards.php';
require_login();
require_once __DIR__ . '/config.php';

$user = $_SESSION['user'] ?? [];
if (($user['role'] ?? 'Guest') !== 'Patient') {
  header('Location: index.php'); exit;
}
$pageTitle = 'Shared Reports';

/* Map logged-in patient → patients.id (create minimal row if missing) */
function ensure_patient_row_for_user(PDO $pdo, array $user): int {
  $email = strtolower(trim((string)($user['email'] ?? '')));
  $name  = trim((string)($user['name'] ?? ''));
  if ($email) {
    $s = $pdo->prepare("SELECT id FROM patients WHERE email=:e LIMIT 1");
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

/* Base + FIXED Back (Dashboard) */
$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/'); if ($BASE === '/') $BASE = '';
$backHref = $BASE . '/index.php';   // always go to Dashboard

/* Fetch deliveries shared with this patient */
$st = $pdo->prepare("
  SELECT rd.id AS delivery_id,
         rd.subject, rd.message, rd.created_at, rd.doctor_id,
         lr.id AS report_id, lr.report_type, lr.report_date,
         u.name AS doctor_name
  FROM report_deliveries rd
  JOIN lab_reports lr ON lr.id = rd.report_id
  JOIN users u        ON u.id = rd.doctor_id
  WHERE rd.patient_id = :pid
  ORDER BY rd.id DESC
  LIMIT 150
");
$st->execute([':pid'=>$patient_id]);
$rows = $st->fetchAll();

include __DIR__ . '/partials/header.php';
?>

<div class="container my-4" style="max-width:1100px;">

  <!-- Header: Title • Back • Date -->
  <div class="d-flex align-items-center justify-content-between mb-3">
    <h5 class="mb-0 fw-semibold d-flex align-items-center gap-2">
      <i class="ri-folder-shared-line text-primary"></i>
      Shared Reports
    </h5>
    <div class="d-flex align-items-center gap-2">
      <a class="btn btn-back" href="<?= htmlspecialchars($backHref) ?>">
        <i class="ri-arrow-go-back-line"></i><span>Back</span>
      </a>
      <span class="welcome-badge">
        <i class="ri-calendar-event-line me-1"></i><?= date('l, F j, Y') ?>
      </span>
    </div>
  </div>

  <!-- ✅ Flash messages (success/error) show here on the inbox page -->
  <?php if (!empty($_SESSION['flash_success']) || !empty($_SESSION['flash_error'])): ?>
    <div id="flash-messages" class="mb-3">
      <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success alert-dismissible fade show auto-dismiss" data-timeout="3000">
          <?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
      <?php endif; ?>
      <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show auto-dismiss" data-timeout="4000">
          <?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
      <?php endif; ?>
    </div>
    <script>
    document.querySelectorAll('#flash-messages .auto-dismiss').forEach(el=>{
      const t=parseInt(el.getAttribute('data-timeout')||'3000',10);
      setTimeout(()=>{ try{ bootstrap.Alert.getOrCreateInstance(el).close(); }catch(e){ el.remove(); }}, t);
    });
    </script>
  <?php endif; ?>

  <div class="card border-0 rounded-4">
    <div class="card-body p-0">
      <?php if (!$rows): ?>
        <div class="p-5 text-center text-muted">
          <div class="display-6 mb-2"><i class="ri-inbox-archive-line"></i></div>
          Nothing shared with you yet.
        </div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table align-middle mb-0">
            <thead class="table-light">
              <tr>
                <th>Shared</th>
                <th>Subject</th>
                <th>Report</th>
                <th>Doctor</th>
                <th class="text-end">Actions</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
              <tr id="r-<?= (int)$r['report_id'] ?>">
                <td class="text-nowrap"><?= htmlspecialchars(date('M j, H:i', strtotime($r['created_at']))) ?></td>
                <td title="<?= htmlspecialchars($r['subject'] ?? '') ?>">
                  <?= htmlspecialchars(mb_strimwidth($r['subject'] ?? 'Report', 0, 45, '…')) ?>
                </td>
                <td class="text-nowrap">
                  <?= htmlspecialchars(($r['report_type'] ?: 'Lab Report') . ' — ' . date('M j, Y', strtotime($r['report_date']))) ?>
                </td>
                <td><?= htmlspecialchars($r['doctor_name'] ?? 'Doctor') ?></td>
                <td class="text-end">
                  <a class="btn btn-sm btn-primary me-1"
                     href="<?= htmlspecialchars($BASE) ?>/patient-lab-view.php?id=<?= (int)$r['report_id'] ?>&delivery_id=<?= (int)$r['delivery_id'] ?>">
                    <i class="ri-eye-line"></i> View
                  </a>
                  <a class="btn btn-sm btn-outline-primary me-1"
                     href="<?= htmlspecialchars($BASE) ?>/patient-message-doctor.php?doctor_id=<?= (int)$r['doctor_id'] ?>&report_id=<?= (int)$r['report_id'] ?>"
                     title="Message your doctor">
                    <i class="ri-chat-1-line"></i>
                  </a>
                  <a class="btn btn-sm btn-outline-success"
                     href="<?= htmlspecialchars($BASE) ?>/patient-feedback.php?doctor_id=<?= (int)$r['doctor_id'] ?>&report_id=<?= (int)$r['report_id'] ?>"
                     title="Leave feedback">
                    <i class="ri-feedback-line"></i>
                  </a>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php include __DIR__ . '/partials/footer.php'; ?>
