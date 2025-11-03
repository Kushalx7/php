<?php
// patient-feedback.php — Patient: give feedback
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) session_start();
require __DIR__ . '/guards.php';
require_login();
require_once __DIR__ . '/config.php';

$user = $_SESSION['user'] ?? [];
if (($user['role'] ?? 'Guest') !== 'Patient') { header('Location: index.php'); exit; }
$pageTitle = 'Feedback';

/* Base (needed for redirects below) */
$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/'); if ($BASE === '/') $BASE = '';

/* -------- Notifications helper (needed by the calls below) -------- */
if (!function_exists('add_notification')) {
  /**
   * Insert one notification row.
   * @param PDO         $pdo
   * @param int         $userId  recipient users.id
   * @param string      $title
   * @param string      $body
   * @param string      $type    e.g. 'feedback','appointment'
   * @param array       $meta    arbitrary metadata (encoded as JSON)
   * @param string|null $link    absolute URL or app-relative
   * @return int inserted notifications.id or 0
   */
  function add_notification(PDO $pdo, int $userId, string $title, string $body, string $type='info', array $meta=[], ?string $link=null): int {
    if ($userId <= 0) return 0;
    $st = $pdo->prepare("
      INSERT INTO notifications (user_id, type, title, body, link, meta, is_read, created_at)
      VALUES (:u, :t, :ti, :bo, :ln, :me, 0, NOW())
    ");
    $st->execute([
      ':u'  => $userId,
      ':t'  => $type,
      ':ti' => $title,
      ':bo' => $body,
      ':ln' => $link,
      ':me' => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
    ]);
    return (int)$pdo->lastInsertId();
  }
}

/* -------- Ensure we have a patients row for this user (LINKED to users.id) -------- */

function split_first_last_from_full(string $name): array {
  $name = trim($name);
  if ($name === '') return ['Patient',''];
  if (strpos($name, ' ') === false) return [$name,''];
  // split into at most 2 parts (first + the rest)
  [$first, $rest] = preg_split('/\s+/', $name, 2);
  return [trim($first), trim($rest)];
}

/**
 * Finds or creates a patients row for the current user, and keeps names in sync.
 * Priority:
 *   1) by user_id
 *   2) by email
 *   3) by first_name/last_name
 * On match, backfills user_id and updates blank/mismatched names with users.name.
 */
function ensure_patient_row_for_user(PDO $pdo, array $user): int {
  $uid   = (int)($user['id'] ?? 0);
  $email = strtolower(trim((string)($user['email'] ?? '')));
  $uname = trim((string)($user['name'] ?? ''));
  [$first,$last] = split_first_last_from_full($uname);

  // 1) Try by user_id (strongest link)
  if ($uid > 0) {
    $s = $pdo->prepare("SELECT id, user_id, first_name, last_name, email FROM patients WHERE user_id = :u LIMIT 1");
    $s->execute([':u' => $uid]);
    if ($r = $s->fetch(PDO::FETCH_ASSOC)) {
      // Optionally refresh blank names from users.name
      $needNameUpdate = (trim((string)$r['first_name']) === '' && $first !== '') ||
                        (trim((string)$r['last_name'])  === '' && $last  !== '');
      $needEmailUpdate = $email !== '' && strtolower((string)$r['email']) !== $email;
      if ($needNameUpdate || $needEmailUpdate) {
        $pdo->prepare("UPDATE patients SET first_name = :f, last_name = :l, email = :e WHERE id = :id")
            ->execute([':f'=>$first?:'Patient', ':l'=>$last, ':e'=>$email?:null, ':id'=>(int)$r['id']]);
      }
      return (int)$r['id'];
    }
  }

  // 2) Try by email
  if ($email !== '') {
    $s = $pdo->prepare("SELECT id, user_id, first_name, last_name FROM patients WHERE email = :e LIMIT 1");
    $s->execute([':e' => $email]);
    if ($r = $s->fetch(PDO::FETCH_ASSOC)) {
      // Backfill user_id if missing
      if ($uid > 0 && (int)($r['user_id'] ?? 0) === 0) {
        $pdo->prepare("UPDATE patients SET user_id = :u WHERE id = :id")
            ->execute([':u'=>$uid, ':id'=>(int)$r['id']]);
      }
      // Refresh blank names from users.name
      $needNameUpdate = (trim((string)$r['first_name']) === '' && $first !== '') ||
                        (trim((string)$r['last_name'])  === '' && $last  !== '');
      if ($needNameUpdate) {
        $pdo->prepare("UPDATE patients SET first_name = :f, last_name = :l WHERE id = :id")
            ->execute([':f'=>$first?:'Patient', ':l'=>$last, ':id'=>(int)$r['id']]);
      }
      return (int)$r['id'];
    }
  }

  // 3) Try by first/last
  $s = $pdo->prepare("SELECT id, user_id FROM patients WHERE first_name = :f AND last_name = :l LIMIT 1");
  $s->execute([':f' => $first, ':l' => $last]);
  if ($r = $s->fetch(PDO::FETCH_ASSOC)) {
    if ($uid > 0 && (int)($r['user_id'] ?? 0) === 0) {
      $pdo->prepare("UPDATE patients SET user_id = :u, email = :e WHERE id = :id")
          ->execute([':u'=>$uid, ':e'=>$email?:null, ':id'=>(int)$r['id']]);
    }
    return (int)$r['id'];
  }

  // 4) Insert new patients row (linked to user)
  $ins = $pdo->prepare("
    INSERT INTO patients (user_id, first_name, last_name, email)
    VALUES (:u, :f, :l, :e)
  ");
  $ins->execute([
    ':u' => $uid ?: null,
    ':f' => $first ?: 'Patient',
    ':l' => $last,
    ':e' => $email ?: null
  ]);
  return (int)$pdo->lastInsertId();
}

$patient_id = ensure_patient_row_for_user($pdo, $user);

/* CSRF */
if (empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(16));
$csrf=$_SESSION['csrf'];

/* Prefill context */
$doctor_id = (int)($_GET['doctor_id'] ?? 0);
$report_id = (int)($_GET['report_id'] ?? 0);

/* Load doctor/report summaries (optional) */
$doctor = null;
if ($doctor_id) { $s=$pdo->prepare("SELECT id,name FROM users WHERE id=:id LIMIT 1"); $s->execute([':id'=>$doctor_id]); $doctor=$s->fetch(); }
$report = null;
if ($report_id) {
  // Note: lab_reports.patient_id is expected to reference patients.id
  $s=$pdo->prepare("SELECT id,report_type,report_date FROM lab_reports WHERE id=:id AND patient_id=:pid LIMIT 1");
  $s->execute([':id'=>$report_id, ':pid'=>$patient_id]);
  $report=$s->fetch();
}

/* ----- SAVE FEEDBACK ----- */
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='save') {
  if (empty($_SESSION['csrf']) || !hash_equals($csrf, (string)$_POST['csrf'])) {
    $_SESSION['flash_error']='Invalid request.';
    header('Location: '.$BASE.'/patient-feedback.php'); exit;
  }

  $doctor_id=(int)($_POST['doctor_id']??0);
  $report_id=(int)($_POST['report_id']??0);
  $rating=(int)($_POST['rating']??0);
  $comments=trim((string)($_POST['comments']??''));

  if (!$doctor_id || $rating<1 || $rating>5) {
    $_SESSION['flash_error']='Choose a doctor and rating 1–5.';
    header('Location: '.$BASE.'/patient-feedback.php?doctor_id='.$doctor_id.'&report_id='.$report_id); exit;
  }

  try{
    $ins=$pdo->prepare("INSERT INTO patient_feedback (patient_id,doctor_id,report_id,rating,comments) VALUES (:pid,:did,:rid,:r,:c)");
    $ins->execute([':pid'=>$patient_id, ':did'=>$doctor_id, ':rid'=>$report_id?:null, ':r'=>$rating, ':c'=>$comments]);

    // Get the new feedback PK for deep linking
    $feedbackId = (int)$pdo->lastInsertId();

    /* ========= Notifications ========= */
    try {
      $patientName = trim((string)($user['name'] ?? 'Patient'));
      $actorId     = (int)($user['id'] ?? 0);

      // 1) Notify the DOCTOR
      $notifTitleD = 'Feedback received';
      $snippet     = $comments !== '' ? (' — "' . $comments . '"') : '';
      $notifBodyD  = 'You received new feedback from ' . ($patientName ?: 'a patient') .
                     ' — Rating: ' . $rating . '/5' . $snippet;

      $metaD = [
        'actor_id'    => $actorId,
        'type'        => 'feedback',
        'feedback_id' => $feedbackId,
        'doctor_id'   => $doctor_id,
        'patient_id'  => $patient_id,
        'report_id'   => $report_id ?: null,
        'link'        => $BASE . '/doctor-dashboard.php#feedback'
      ];
      add_notification($pdo, $doctor_id, $notifTitleD, $notifBodyD, 'feedback', $metaD, $metaD['link']);

      // 2) Notify the PATIENT (ack)
      $patientUserId = (int)($user['id'] ?? 0);
      if ($patientUserId > 0) {
        $notifTitleP = 'Thank you for your feedback';
        $notifBodyP  = 'We’ve recorded your ' . $rating . '/5 feedback for your doctor.';
        $metaP = [
          'actor_id'    => $actorId,
          'type'        => 'feedback_ack',
          'feedback_id' => $feedbackId,
          'doctor_id'   => $doctor_id,
          'patient_id'  => $patient_id,
          'report_id'   => $report_id ?: null,
          'link'        => $BASE . '/patient-reports-inbox.php#feedback'
        ];
        add_notification($pdo, $patientUserId, $notifTitleP, $notifBodyP, 'feedback', $metaP, $metaP['link']);
      }

      // 3) Notify all ADMINS about this single feedback
      $adminIds = $pdo->query("SELECT id FROM users WHERE role='Admin'")->fetchAll(PDO::FETCH_COLUMN);
      if ($adminIds) {
        $notifTitleA = 'New feedback submitted';
        $notifBodyA  = 'A patient submitted feedback for a doctor (Rating: '.$rating.'/5). Click to review.';
        foreach ($adminIds as $aid) {
          $metaA = [
            'actor_id'    => $actorId,
            'type'        => 'feedback',
            'feedback_id' => $feedbackId,
            'doctor_id'   => $doctor_id,
            'patient_id'  => $patient_id,
            'report_id'   => $report_id ?: null,
            // Deep link to the SINGLE feedback item for Admin review:
            'link'        => $BASE . '/admin-feedback-view.php?id=' . $feedbackId
          ];
          add_notification($pdo, (int)$aid, $notifTitleA, $notifBodyA, 'feedback', $metaA, $metaA['link']);
        }
      }
    } catch (Throwable $e) {
      // do not block UX on notification failures
      error_log('notification (feedback) failed: ' . $e->getMessage());
    }
    /* ======= end notifications block ======= */

    // ✅ Show the success flash on the Shared Reports page
    $_SESSION['flash_success']='Thanks for your feedback!';
    $anchor = $report_id ? ('#r-'.$report_id) : '';
    header('Location: '.$BASE.'/patient-reports-inbox.php?flash=1'.$anchor);
    exit;

  }catch(Throwable $e){
    error_log('feedback insert: '.$e->getMessage());
    $_SESSION['flash_error']='Could not save feedback.';
    header('Location: '.$BASE.'/patient-feedback.php?doctor_id='.$doctor_id.'&report_id='.$report_id); exit;
  }
}

include __DIR__ . '/partials/header.php';

/* Back goes to Shared Reports to keep UX consistent with flashes */
$backHref = $BASE.'/patient-reports-inbox.php';
$doctors = $pdo->query("SELECT id,name FROM users WHERE role='Doctor' ORDER BY name")->fetchAll();
?>
<div class="container my-4" style="max-width:900px;">
  <div class="d-flex align-items-center justify-content-between mb-3">
    <h5 class="mb-0 fw-semibold d-flex align-items-center gap-2"><i class="ri-feedback-line text-primary"></i> Feedback</h5>
    <a class="btn btn-back" href="<?= htmlspecialchars($backHref) ?>"><i class="ri-arrow-go-back-line"></i><span>Back</span></a>
  </div>

  <?php if (!empty($_SESSION['flash_success']) || !empty($_SESSION['flash_error'])): ?>
    <div id="flash-messages" class="mb-3">
      <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success auto-dismiss alert-dismissible fade show" data-timeout="3000">
          <?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
      <?php endif; ?>
      <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger  auto-dismiss alert-dismissible fade show" data-timeout="4000">
          <?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <div class="card border-0 rounded-4">
    <div class="card-body">
      <form method="post" class="row gy-3">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
        <input type="hidden" name="report_id" value="<?= (int)$report_id ?>">

        <div class="col-12 col-md-6">
          <label class="form-label">Doctor</label>
          <select name="doctor_id" class="form-select" required>
            <option value="">Choose…</option>
            <?php foreach ($doctors as $d): ?>
              <option value="<?= (int)$d['id'] ?>" <?= $doctor_id===(int)$d['id']?'selected':'' ?>><?= htmlspecialchars($d['name'] ?: '#'.$d['id']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <?php if ($report): ?>
        <div class="col-12 col-md-6">
          <label class="form-label">About Report</label>
          <input class="form-control" value="<?= htmlspecialchars(($report['report_type'] ?? 'Report').' — '.date('M j, Y', strtotime($report['report_date']))) ?>" disabled>
        </div>
        <?php endif; ?>

        <div class="col-12 col-md-6">
          <label class="form-label">Rating</label>
          <select name="rating" class="form-select" required>
            <option value="">Select…</option>
            <?php for($i=5;$i>=1;$i--): ?>
              <option value="<?= $i ?>"><?= $i ?> — <?= ['','Poor','Fair','Good','Very Good','Excellent'][$i] ?></option>
            <?php endfor; ?>
          </select>
        </div>

        <div class="col-12">
          <label class="form-label">Comments (optional)</label>
          <textarea name="comments" rows="5" class="form-control" placeholder="What went well? What could be better?"></textarea>
        </div>

        <div class="col-12 d-flex gap-2">
          <button class="btn btn-primary"><i class="ri-check-line me-1"></i> Submit</button>
          <a class="btn btn-back" href="<?= htmlspecialchars($backHref) ?>"><i class="ri-arrow-left-line"></i> Cancel</a>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
document.querySelectorAll('#flash-messages .auto-dismiss').forEach(el=>{
  const t=parseInt(el.getAttribute('data-timeout')||'3000',10);
  setTimeout(()=>{ try{bootstrap.Alert.getOrCreateInstance(el).close()}catch(e){el.remove()} }, t);
});
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
