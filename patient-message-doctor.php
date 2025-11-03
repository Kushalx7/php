<?php
// patient-message-doctor.php — Patient → message your doctor
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) session_start();
require __DIR__ . '/guards.php';
require_login();
require_once __DIR__ . '/config.php';

$user = $_SESSION['user'] ?? [];
if (($user['role'] ?? 'Guest') !== 'Patient') { header('Location: index.php'); exit; }

$pageTitle = 'Message Your Doctor';

/* Map logged-in user → patients.id (create minimal row if missing) */
function ensure_patient_row_for_user(PDO $pdo, array $user): int {
  $email = strtolower(trim((string)($user['email'] ?? '')));
  $name  = trim((string)($user['name'] ?? ''));
  if ($email) {
    $s = $pdo->prepare("SELECT id FROM patients WHERE email=:e LIMIT 1");
    $s->execute([':e'=>$email]);
    if ($r=$s->fetch()) return (int)$r['id'];
  }
  $first=$name; $last='';
  if (strpos($name,' ')!==false) { [$first,$last] = preg_split('/\s+/', $name, 2); }
  $s=$pdo->prepare("SELECT id FROM patients WHERE first_name=:f AND last_name=:l LIMIT 1");
  $s->execute([':f'=>$first, ':l'=>$last]);
  if ($r=$s->fetch()) return (int)$r['id'];
  $ins=$pdo->prepare("INSERT INTO patients (first_name,last_name,email) VALUES (:f,:l,:e)");
  $ins->execute([':f'=>$first?:'Patient', ':l'=>$last, ':e'=>$email?:null]);
  return (int)$pdo->lastInsertId();
}
$patient_id = ensure_patient_row_for_user($pdo, $user);

/* CSRF */
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['csrf'];

/* Base + fixed Back (Dashboard to prevent loops) */
$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/'); if ($BASE === '/') $BASE = '';
$backHref = $BASE . '/index.php';

/* Prefills from querystring (optional) */
$doctor_id = (int)($_GET['doctor_id'] ?? 0);
$report_id = (int)($_GET['report_id'] ?? 0);

/* If a report is referenced, ensure it belongs to this patient & load summary (also doctor_id) */
$report = null;
if ($report_id) {
  $s=$pdo->prepare("
    SELECT id, report_type, report_date, doctor_id
    FROM lab_reports
    WHERE id=:id AND patient_id=:pid
    LIMIT 1
  ");
  $s->execute([':id'=>$report_id, ':pid'=>$patient_id]);
  $report = $s->fetch() ?: null;
  if (!$report) {
    $_SESSION['flash_error'] = 'That report is not available.';
    header('Location: '.$BASE.'/patient-lab-reports.php'); exit;
  }
  if (!$doctor_id && !empty($report['doctor_id'])) {
    $doctor_id = (int)$report['doctor_id']; // preselect the report’s doctor
  }
}

/* Doctors list (fallback if none preselected) */
$doctors = $pdo->query("SELECT id, name FROM users WHERE role='Doctor' ORDER BY name")->fetchAll();

/* ----- SEND ----- */
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action'] ?? '') === 'send') {
  if (empty($_POST['csrf']) || !hash_equals($csrf, (string)$_POST['csrf'])) {
    $_SESSION['flash_error'] = 'Invalid request.';
    header('Location: '.$backHref); exit;
  }

  $doctor_id = (int)($_POST['doctor_id'] ?? 0);
  $report_id = (int)($_POST['report_id'] ?? 0); // may be 0 (no report)
  $subject   = trim((string)($_POST['subject'] ?? ''));
  $body      = trim((string)($_POST['body'] ?? ''));

  if (!$doctor_id || $subject === '' || $body === '') {
    $_SESSION['flash_error'] = 'Please choose a doctor and fill subject/message.';
    header('Location: '.$BASE.'/patient-message-doctor.php?doctor_id='.$doctor_id.'&report_id='.$report_id); exit;
  }

  // Validate doctor exists
  $docChk = $pdo->prepare("SELECT 1 FROM users WHERE id=:id AND role='Doctor'");
  $docChk->execute([':id'=>$doctor_id]);
  if (!$docChk->fetchColumn()) {
    $_SESSION['flash_error'] = 'Selected doctor not found.';
    header('Location: '.$BASE.'/patient-message-doctor.php?report_id='.$report_id); exit;
  }

  // If report_id provided, double-check ownership again on POST
  if ($report_id) {
    $own=$pdo->prepare("SELECT 1 FROM lab_reports WHERE id=:id AND patient_id=:pid");
    $own->execute([':id'=>$report_id, ':pid'=>$patient_id]);
    if (!$own->fetchColumn()) {
      $_SESSION['flash_error']='Invalid report reference.';
      header('Location: '.$BASE.'/patient-lab-reports.php'); exit;
    }
  }

  try {
    $ins = $pdo->prepare("
      INSERT INTO patient_messages (patient_id, doctor_id, report_id, subject, body, created_at)
      VALUES (:pid, :did, :rid, :subj, :body, NOW())
    ");
    $ins->bindValue(':pid',  $patient_id, PDO::PARAM_INT);
    $ins->bindValue(':did',  $doctor_id, PDO::PARAM_INT);
    if ($report_id) {
      $ins->bindValue(':rid', $report_id, PDO::PARAM_INT);
    } else {
      $ins->bindValue(':rid', null, PDO::PARAM_NULL);
    }
    $ins->bindValue(':subj', $subject);
    $ins->bindValue(':body', $body);
    $ins->execute();

    /* ========= Notifications: doctor gets "Message received" ========= */
    try {
      $patientName = trim((string)($user['name'] ?? 'Patient'));
      $actorId     = (int)($user['id'] ?? 0);

      $notifTitle = 'New message from patient';
      $notifBody  = 'You have received a new message from ' . ($patientName !== '' ? $patientName : 'a patient') . ' — Subject: ' . $subject;

      $meta = [
        'actor_id'   => $actorId,
        'type'       => 'message',
        'patient_id' => $patient_id,
        'doctor_id'  => $doctor_id,
        'report_id'  => $report_id ?: null,
        'link'       => '/doctor-dashboard.php#messages' // adjust to your messages view if different
      ];

      // Notify the doctor (recipient is the doctor’s user_id, which here equals $doctor_id in users table)
      add_notification($pdo, $doctor_id, $notifTitle, $notifBody, 'message', $meta);
    } catch (Throwable $e) {
      // Don't block UX if notifications error
      error_log('notification (patient -> doctor) failed: ' . $e->getMessage());
    }
    /* ======= end notifications block ======= */

    // Optional: email notify the doctor
    $d = $pdo->prepare("SELECT email FROM users WHERE id=:id AND role='Doctor' LIMIT 1");
    $d->execute([':id'=>$doctor_id]);
    $email = (string)($d->fetchColumn() ?: '');
    if ($email !== '') {
      @mail($email, "[ClinicApp] Message from patient", $body."\n\nSubject: ".$subject, "From: no-reply@clinicapp.local");
    }

    // ✅ Put success in session and redirect to the Shared Reports page.
    $_SESSION['flash_success'] = 'Message sent to your doctor.';

    // Pass a hint to open message history for this report (if present)
    $qs = '?flash=1';
    if ($report_id) $qs .= '&messages_for='.(int)$report_id;

    header('Location: '.$BASE.'/patient-reports-inbox.php'.$qs);
    exit;

  } catch (Throwable $e) {
    error_log('patient_messages insert: '.$e->getMessage());
    $_SESSION['flash_error'] = 'Could not send your message.';
    header('Location: '.$BASE.'/patient-message-doctor.php?doctor_id='.$doctor_id.'&report_id='.$report_id); exit;
  }
}

include __DIR__ . '/partials/header.php';
?>
<div class="container my-4" style="max-width:900px;">
  <div class="d-flex align-items-center justify-content-between mb-3">
    <h5 class="mb-0 fw-semibold d-flex align-items-center gap-2">
      <i class="ri-chat-1-line text-primary"></i> Message Your Doctor
    </h5>
    <a class="btn btn-back" href="<?= htmlspecialchars($backHref) ?>">
      <i class="ri-arrow-go-back-line"></i><span>Back</span>
    </a>
  </div>

  <?php if (!empty($_SESSION['flash_success']) || !empty($_SESSION['flash_error'])): ?>
    <div id="flash-messages" class="mb-3">
      <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success auto-dismiss alert-dismissible fade show" data-timeout="3000">
          <?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
      <?php endif; if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger auto-dismiss alert-dismissible fade show" data-timeout="4000">
          <?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <div class="card border-0 rounded-4">
    <div class="card-body">
      <form method="post" class="row gy-3">
        <input type="hidden" name="action" value="send">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
        <input type="hidden" name="report_id" value="<?= (int)$report_id ?>">

        <div class="col-12 col-md-6">
          <label class="form-label">Doctor</label>
          <select name="doctor_id" class="form-select" required>
            <option value="">Choose…</option>
            <?php foreach ($doctors as $d): ?>
              <option value="<?= (int)$d['id'] ?>" <?= $doctor_id===(int)$d['id'] ? 'selected' : '' ?>>
                <?= htmlspecialchars($d['name'] ?: '#'.$d['id']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <?php if ($report): ?>
        <div class="col-12 col-md-6">
          <label class="form-label">Regarding Report</label>
          <input class="form-control" value="<?= htmlspecialchars(($report['report_type'] ?? 'Report').' — '.date('M j, Y', strtotime($report['report_date']))) ?>" disabled>
        </div>
        <?php endif; ?>

        <div class="col-12">
          <label class="form-label">Subject</label>
          <input name="subject" class="form-control" placeholder="Question about my report" required>
        </div>

        <div class="col-12">
          <label class="form-label">Message</label>
          <textarea name="body" rows="6" class="form-control" placeholder="Write your message…" required></textarea>
        </div>

        <div class="col-12 d-flex gap-2">
          <button class="btn btn-primary"><i class="ri-send-plane-2-line me-1"></i> Send</button>
          <a class="btn btn-outline-secondary" href="<?= htmlspecialchars($backHref) ?>">
            <i class="ri-close-line"></i> Cancel
          </a>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
document.querySelectorAll('#flash-messages .auto-dismiss').forEach(el=>{
  const t=parseInt(el.getAttribute('data-timeout')||'3000',10);
  setTimeout(()=>{ try{ bootstrap.Alert.getOrCreateInstance(el).close(); } catch(e){ el.remove(); }}, t);
});
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
