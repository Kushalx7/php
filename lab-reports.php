<?php
// lab-reports.php — Doctor: manage/create lab reports (DB wired)
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) session_start();
require __DIR__ . '/guards.php';
require_role(['Doctor']);
require_once __DIR__ . '/config.php';

$user       = $_SESSION['user'] ?? [];
$doctor_id  = (int)($user['id'] ?? 0);
$pageTitle  = 'Lab Reports';
$BASE       = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/'); if ($BASE === '/') $BASE = '';

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['csrf'];

/* ----- CREATE ----- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
  if (empty($_POST['csrf']) || !hash_equals($csrf, (string)$_POST['csrf'])) {
    $_SESSION['flash_error'] = 'Invalid request.'; header('Location: lab-reports.php'); exit;
  }
  $patient_id  = (int)($_POST['patient_id'] ?? 0);
  $report_type = trim((string)($_POST['report_type'] ?? ''));
  $report_date = trim((string)($_POST['report_date'] ?? ''));
  $findings    = trim((string)($_POST['findings'] ?? ''));   // <-- use findings

  if (!$patient_id || $report_type === '' || !$report_date) {
    $_SESSION['flash_error'] = 'Please fill all required fields.';
    header('Location: lab-reports.php'); exit;
  }

  try {
    $st = $pdo->prepare("
      INSERT INTO lab_reports (doctor_id, patient_id, report_type, report_date, findings)
      VALUES (:doc,:pat,:type,:rdate,:findings)
    ");
    $st->execute([
      ':doc'      => $doctor_id,
      ':pat'      => $patient_id,
      ':type'     => $report_type,
      ':rdate'    => $report_date,
      ':findings' => $findings,
    ]);
    $_SESSION['flash_success'] = 'Lab report saved.';
  } catch (Throwable $e) {
    error_log('lab_reports insert: '.$e->getMessage());
    $_SESSION['flash_error'] = 'Could not save report.';
  }
  header('Location: lab-reports.php'); exit;
}

/* ----- DATA FOR UI ----- */
$patients = $pdo->query("
  SELECT id, CONCAT_WS(' ', first_name, last_name) AS name
  FROM patients ORDER BY last_name, first_name
")->fetchAll();

$recent = $pdo->prepare("
  SELECT lr.*, CONCAT_WS(' ', p.first_name, p.last_name) AS patient_name
  FROM lab_reports lr
  JOIN patients p ON p.id = lr.patient_id
  WHERE lr.doctor_id = :doc
  ORDER BY lr.report_date DESC, lr.id DESC
  LIMIT 25
");
$recent->execute([':doc' => $doctor_id]);
$rows = $recent->fetchAll();

include __DIR__ . '/partials/header.php';
?>

<div class="container my-4" style="max-width:1100px;">
  <div class="welcome-bar mb-4">
    <div class="d-flex align-items-center gap-2">
      <i class="ri-flask-line text-primary fs-5"></i><span>Lab Reports</span>
    </div>
    <span class="welcome-badge"><i class="ri-calendar-event-line me-1"></i><?= date('l, F j, Y') ?></span>
  </div>

  <?php if (!empty($_SESSION['flash_success']) || !empty($_SESSION['flash_error'])): ?>
    <div id="flash-messages" class="mb-3">
      <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success alert-dismissible auto-dismiss fade show rounded-3" role="alert" data-timeout="3000">
          <?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
      <?php endif; if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger alert-dismissible auto-dismiss fade show rounded-3" role="alert" data-timeout="4000">
          <?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <div class="row g-3">
    <div class="col-12 col-lg-6">
      <div class="card border-0 rounded-4 h-100">
        <div class="card-header border-0 fw-semibold"><i class="ri-add-circle-line me-1"></i> Create Lab Report</div>
        <div class="card-body">
          <form method="post" class="row gy-3">
            <input type="hidden" name="action" value="create">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">

            <div class="col-12">
              <label class="form-label">Patient</label>
              <select name="patient_id" class="form-select" required>
                <option value="">Choose…</option>
                <?php foreach ($patients as $p): ?>
                  <option value="<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['name'] ?: '#'.$p['id']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-6">
              <label class="form-label">Report Type</label>
              <input type="text" name="report_type" class="form-control" placeholder="e.g., CBC" required>
            </div>
            <div class="col-md-6">
              <label class="form-label">Report Date</label>
              <input type="date" name="report_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
            </div>

            <div class="col-12">
              <label class="form-label">Findings / Notes</label>
              <textarea name="findings" rows="6" class="form-control" placeholder="Enter findings…"></textarea>
            </div>

            <div class="col-12 d-flex gap-2">
              <button class="btn btn-primary"><i class="ri-save-3-line me-1"></i> Save</button>
              <a href="<?= htmlspecialchars($BASE) ?>/doctor-dashboard.php" class="btn btn-back">
                <i class="ri-arrow-left-line"></i> Back
              </a>
            </div>
          </form>
        </div>
      </div>
    </div>

    <div class="col-12 col-lg-6">
      <div class="card border-0 rounded-4 h-100">
        <div class="card-header border-0 fw-semibold"><i class="ri-history-line me-1"></i> Recent Reports</div>
        <div class="card-body p-0">
          <?php if (!$rows): ?>
            <div class="text-muted p-4">No reports yet.</div>
          <?php else: ?>
            <div class="table-responsive">
              <table class="table align-middle mb-0">
                <thead class="table-light">
                  <tr>
                    <th>Date</th>
                    <th>Patient</th>
                    <th>Type</th>
                    <th>Preview</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($rows as $r): ?>
                    <tr>
                      <td><?= htmlspecialchars(date('M j, Y', strtotime($r['report_date']))) ?></td>
                      <td><?= htmlspecialchars($r['patient_name'] ?? '') ?></td>
                      <td><?= htmlspecialchars($r['report_type']) ?></td>
                      <td class="small text-muted"><?= htmlspecialchars(mb_strimwidth((string)($r['findings'] ?? ''), 0, 60, '…')) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
  const c = document.getElementById('flash-messages');
  if (!c) return;
  c.querySelectorAll('.alert.auto-dismiss').forEach(el => {
    const t = parseInt(el.getAttribute('data-timeout') || '3000', 10);
    setTimeout(() => { try { bootstrap.Alert.getOrCreateInstance(el).close(); } catch(e){ el.remove(); } }, t);
  });
});
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
