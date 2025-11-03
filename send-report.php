<?php
// send-report.php — Doctor: send a report via secure token link (DB wired)
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) session_start();
require __DIR__ . '/guards.php';
require_role(['Doctor']);
require_once __DIR__ . '/config.php';

$user       = $_SESSION['user'] ?? [];
$doctor_id  = (int)($user['id'] ?? 0);
$pageTitle  = 'Send Report to Patient';

$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/'); if ($BASE === '/') $BASE = '';
$ORIGIN = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['csrf'];

/* ===================== Notifications helpers (inline) ===================== */
if (!function_exists('notif_create')) {
  /**
   * Insert a notification for a given users.id
   */
  function notif_create(PDO $pdo, int $user_id, string $type, string $title, string $body, ?string $link = null, $meta = []): int {
    if ($user_id <= 0) return 0;
    $sql = "INSERT INTO notifications (user_id, type, title, body, link, meta, is_read, created_at)
            VALUES (:u, :t, :ti, :b, :l, :m, 0, NOW())";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
      ':u'  => $user_id,
      ':t'  => $type,
      ':ti' => $title,
      ':b'  => $body,
      ':l'  => $link,
      ':m'  => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : null,
    ]);
    return (int)$pdo->lastInsertId();
  }
}

if (!function_exists('resolve_patient_user_id')) {
  /**
   * Map patients.id -> users.id (tries email, legacy id link, then full name)
   */
  function resolve_patient_user_id(PDO $pdo, int $patient_id): int {
    $q = $pdo->prepare("
      SELECT ue.id AS user_by_email, ul.id AS user_legacy, un.id AS user_by_name,
             p.first_name, p.last_name, p.email
      FROM patients p
      LEFT JOIN users ue ON ue.email = p.email
      LEFT JOIN users ul ON ul.id    = p.id
      LEFT JOIN users un ON un.name  = TRIM(CONCAT(COALESCE(p.first_name,''),' ',COALESCE(p.last_name,'')))
      WHERE p.id = :pid
      LIMIT 1
    ");
    $q->execute([':pid' => $patient_id]);
    $m = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    $uid = (int)($m['user_by_email'] ?? 0);
    if ($uid <= 0) $uid = (int)($m['user_legacy'] ?? 0);
    if ($uid <= 0) $uid = (int)($m['user_by_name'] ?? 0);
    return $uid;
  }
}
/* ======================================================================== */

/* ---------- Patients list ---------- */
$patients = $pdo->query("
  SELECT id, CONCAT_WS(' ', first_name, last_name) AS name, email
  FROM patients ORDER BY last_name, first_name
")->fetchAll();

/* ---------- Reports for a chosen patient (AJAX-less simple reload) ---------- */
$patient_id = (int)($_GET['patient_id'] ?? 0);
$reports = [];
if ($patient_id) {
  $st = $pdo->prepare("
    SELECT lr.id, lr.report_type, lr.report_date
    FROM lab_reports lr
    WHERE lr.patient_id = :pid AND lr.doctor_id = :doc
    ORDER BY lr.report_date DESC, lr.id DESC
    LIMIT 50
  ");
  $st->execute([':pid' => $patient_id, ':doc' => $doctor_id]);
  $reports = $st->fetchAll();
}

/* ---------- SEND ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send') {
  if (empty($_POST['csrf']) || !hash_equals($csrf, (string)$_POST['csrf'])) {
    $_SESSION['flash_error'] = 'Invalid request.'; header('Location: send-report.php'); exit;
  }
  $patient_id = (int)($_POST['patient_id'] ?? 0);
  $report_id  = (int)($_POST['report_id'] ?? 0);
  $subject    = trim((string)($_POST['subject'] ?? ''));
  $message    = trim((string)($_POST['message'] ?? ''));

  if (!$patient_id || !$report_id || $subject === '' || $message === '') {
    $_SESSION['flash_error'] = 'Please select patient & report and fill subject/message.';
    header('Location: send-report.php?patient_id='.(int)$patient_id); exit;
  }

  // patient email
  $st = $pdo->prepare("SELECT email FROM patients WHERE id = :id");
  $st->execute([':id' => $patient_id]);
  $email = (string)($st->fetchColumn() ?: '');

  if ($email === '') {
    $_SESSION['flash_error'] = 'Patient has no email on file.';
    header('Location: send-report.php?patient_id='.(int)$patient_id); exit;
  }

  // token & store
  $token = bin2hex(random_bytes(32));
  $expires = date('Y-m-d H:i:00', time() + 60*60*24*7); // 7 days

  try {
    $ins = $pdo->prepare("
      INSERT INTO report_deliveries (report_id, patient_id, doctor_id, emailed_to, subject, message, token, expires_at)
      VALUES (:rid,:pid,:doc,:email,:subj,:msg,:tok,:exp)
    ");
    $ins->execute([
      ':rid'   => $report_id,
      ':pid'   => $patient_id,
      ':doc'   => $doctor_id,
      ':email' => $email,
      ':subj'  => $subject,
      ':msg'   => $message,
      ':tok'   => $token,
      ':exp'   => $expires,
    ]);

    $link = $ORIGIN . $BASE . '/report-share.php?token=' . urlencode($token);

    // --- send email (simple mail(); replace with PHPMailer when ready) ---
    $body = $message . "\n\nView your report:\n" . $link . "\n\nThis link expires on " . date('M j, Y H:i', strtotime($expires)) . ".";
    @mail($email, $subject, $body, "From: no-reply@clinicapp.local");

    /* ================== PATIENT NOTIFICATION (new lab report) ================== */
    // Optional: fetch report meta for nicer text
    $rm = $pdo->prepare("SELECT report_type, report_date FROM lab_reports WHERE id = :rid LIMIT 1");
    $rm->execute([':rid' => $report_id]);
    $rmeta = $rm->fetch(PDO::FETCH_ASSOC) ?: [];
    $when  = !empty($rmeta['report_date']) ? date('D, M j Y', strtotime((string)$rmeta['report_date'])) : date('D, M j Y');

    // Map patient -> users.id
    $patient_user_id = resolve_patient_user_id($pdo, (int)$patient_id);

    if ($patient_user_id > 0) {
      $notifLink = $BASE . '/patient-lab-reports.php'; // change to your preferred page
      $title = 'Your lab report is ready';
      $text  = 'A new lab report is available' . (!empty($rmeta['report_type']) ? " ({$rmeta['report_type']})" : '') . ". Date: {$when}.";
      notif_create(
        $pdo,
        $patient_user_id,
        'lab_report_shared',
        $title,
        $text,
        $notifLink,
        ['report_id' => (int)$report_id, 'patient_id' => (int)$patient_id, 'doctor_id' => (int)$doctor_id]
      );
    } else {
      // helpful during setup; remove later if you want
      error_log("send-report: could not resolve user_id for patient {$patient_id}");
    }
    /* ========================================================================== */

    $_SESSION['flash_success'] = 'Report shared with patient.';
    header('Location: send-report.php?patient_id='.$patient_id); exit;
  } catch (Throwable $e) {
    error_log('report_deliveries insert: '.$e->getMessage());
    $_SESSION['flash_error'] = 'Could not send report.';
    header('Location: send-report.php?patient_id='.$patient_id); exit;
  }
}

include __DIR__ . '/partials/header.php';

/* Always go back to the Doctor Dashboard */
$backHref = $BASE . '/doctor-dashboard.php';
?>

<div class="container my-4" style="max-width:1100px;">

  <!-- Header: Title (left) • Back + Date (right) -->
  <div class="d-flex align-items-center justify-content-between mb-3">
    <h5 class="mb-0 fw-semibold d-flex align-items-center gap-2">
      <i class="ri-send-plane-line text-primary"></i>
      Send Report to Patient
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

  <!-- Patient picker -->
  <div class="card border-0 rounded-4 mb-3">
    <div class="card-body">
      <form method="get" class="row gy-2">
        <div class="col-md-6">
          <label class="form-label">Select Patient</label>
          <select name="patient_id" class="form-select" onchange="this.form.submit()">
            <option value="">Choose…</option>
            <?php foreach ($patients as $p): ?>
              <option value="<?= (int)$p['id'] ?>" <?= $patient_id===(int)$p['id']?'selected':'' ?>>
                <?= htmlspecialchars(($p['name'] ?: '#'.$p['id']) . ($p['email'] ? " — {$p['email']}" : '')) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
      </form>
    </div>
  </div>

  <?php if ($patient_id): ?>
  <div class="row g-3">
    <div class="col-12 col-lg-7">
      <div class="card border-0 rounded-4 h-100">
        <div class="card-header border-0 fw-semibold"><i class="ri-mail-send-line me-1"></i> Compose &amp; Send</div>
        <div class="card-body">
          <form method="post" class="row gy-3">
            <input type="hidden" name="action" value="send">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="patient_id" value="<?= (int)$patient_id ?>">

            <div class="col-12">
              <label class="form-label">Choose Report</label>
              <select name="report_id" class="form-select" required>
                <option value="">Choose…</option>
                <?php foreach ($reports as $r): ?>
                  <option value="<?= (int)$r['id'] ?>">
                    <?= htmlspecialchars(date('M j, Y', strtotime($r['report_date'])) . ' — ' . $r['report_type']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-12">
              <label class="form-label">Subject</label>
              <input type="text" name="subject" class="form-control" placeholder="Your Lab Report" required>
            </div>

            <div class="col-12">
              <label class="form-label">Message</label>
              <textarea name="message" rows="6" class="form-control" placeholder="Short message to the patient…" required></textarea>
            </div>

            <div class="col-12 d-flex gap-2">
              <button class="btn btn-primary"><i class="ri-send-plane-2-line me-1"></i> Send</button>
              <!-- No inner Back button needed; global Back is in the header -->
            </div>
          </form>
        </div>
      </div>
    </div>

    <!-- Delivery history -->
    <div class="col-12 col-lg-5">
      <div class="card border-0 rounded-4 h-100">
        <div class="card-header border-0 fw-semibold"><i class="ri-history-line me-1"></i> Recent Deliveries</div>
        <div class="card-body p-0">
          <?php
            $hist = $pdo->prepare("
              SELECT rd.*, lr.report_type, lr.report_date
              FROM report_deliveries rd
              JOIN lab_reports lr ON lr.id = rd.report_id
              WHERE rd.patient_id = :pid AND rd.doctor_id = :doc
              ORDER BY rd.id DESC LIMIT 15
            ");
            $hist->execute([':pid'=>$patient_id, ':doc'=>$doctor_id]);
            $dels = $hist->fetchAll();
          ?>
          <?php if (!$dels): ?>
            <div class="text-muted p-4">Nothing shared yet.</div>
          <?php else: ?>
            <ul class="list-group list-group-flush">
              <?php foreach ($dels as $d): ?>
                <li class="list-group-item d-flex justify-content-between align-items-center">
                  <span>
                    <?= htmlspecialchars($d['subject']) ?><br>
                    <small class="text-muted">
                      <?= htmlspecialchars($d['report_type']) ?> (<?= htmlspecialchars(date('M j, Y', strtotime($d['report_date']))) ?>)
                    </small>
                  </span>
                  <span class="badge text-bg-light"><?= htmlspecialchars(date('M j, H:i', strtotime($d['created_at']))) ?></span>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
  <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
  const c = document.getElementById('flash-messages'); if(!c) return;
  c.querySelectorAll('.alert.auto-dismiss').forEach(el=>{
    const t=parseInt(el.getAttribute('data-timeout')||'3000',10);
    setTimeout(()=>{ try{bootstrap.Alert.getOrCreateInstance(el).close()}catch(e){el.remove()} }, t);
  });
});
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
