<?php
// report-share.php — public read via secure token
declare(strict_types=1);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/config.php';

$token = trim((string)($_GET['token'] ?? ''));
$valid = false; $row = null;

if ($token !== '') {
  $st = $pdo->prepare("
    SELECT rd.*, lr.report_type, lr.report_date, lr.notes,
           CONCAT_WS(' ', p.first_name, p.last_name) AS patient_name,
           u.name AS doctor_name
    FROM report_deliveries rd
    JOIN lab_reports lr ON lr.id = rd.report_id
    JOIN patients p     ON p.id = rd.patient_id
    JOIN users u        ON u.id = rd.doctor_id
    WHERE rd.token = :tok AND rd.expires_at >= NOW()
    LIMIT 1
  ");
  $st->execute([':tok' => $token]);
  $row = $st->fetch();
  $valid = (bool)$row;
}

$pageTitle = $valid ? 'Your Lab Report' : 'Link expired';
include __DIR__ . '/partials/header.php';
?>

<div class="container my-5" style="max-width:900px;">
  <?php if (!$valid): ?>
    <div class="alert alert-danger">This link is invalid or has expired.</div>
  <?php else: ?>
    <div class="surface p-4">
      <h3 class="mb-1"><?= htmlspecialchars($row['report_type']) ?></h3>
      <div class="text-muted mb-3">
        Patient: <?= htmlspecialchars($row['patient_name']) ?> ·
        Doctor: <?= htmlspecialchars($row['doctor_name']) ?> ·
        Date: <?= htmlspecialchars(date('M j, Y', strtotime($row['report_date']))) ?>
      </div>
      <hr>
      <div class="mb-3" style="white-space:pre-wrap;"><?= htmlspecialchars($row['notes'] ?? '') ?></div>
      <div class="small text-muted">Shared on <?= htmlspecialchars(date('M j, Y H:i', strtotime($row['created_at']))) ?> · Expires <?= htmlspecialchars(date('M j, Y H:i', strtotime($row['expires_at']))) ?></div>
    </div>
  <?php endif; ?>
</div>

<?php include __DIR__ . '/partials/footer.php'; ?>
