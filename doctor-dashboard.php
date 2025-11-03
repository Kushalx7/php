<?php 
// doctor-dashboard.php — Doctor home
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) session_start();
require __DIR__ . '/guards.php';
require_role(['Doctor']);
require_once __DIR__ . '/config.php'; // $pdo

// Logged-in doctor
$user      = $_SESSION['user'] ?? [];
$doctor_id = (int)($user['id'] ?? 0);
$pageTitle = 'Doctor Dashboard';

/* ---------- BASE used for links ---------- */
$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
if ($BASE === '/') { $BASE = ''; }

/* ---------- CSRF seed ---------- */
if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf'];

/* ---------- Helpers ---------- */
function appt_badge(string $s): string {
  $s = strtolower(trim($s));
  $map = [
    'scheduled' => 'primary',
    'approved'  => 'info',
    'declined'  => 'danger',
    'completed' => 'success',
    'cancelled' => 'secondary',
    'no_show'   => 'warning',
    'canceled'  => 'secondary',
  ];
  $cls = $map[$s] ?? 'primary';
  return '<span class="badge bg-' . $cls . ' text-uppercase">' . htmlspecialchars($s) . '</span>';
}
function tableColumns(PDO $pdo, string $table): array {
  $st = $pdo->prepare("SHOW COLUMNS FROM `$table`");
  $st->execute();
  return array_map(fn($r) => $r['Field'], $st->fetchAll(PDO::FETCH_ASSOC));
}
function displayExprFor(PDO $pdo, string $table, string $alias): string {
  $cols = tableColumns($pdo, $table);
  $a = $alias ? ($alias . '.') : '';
  if (in_array('name', $cols, true))          return "{$a}`name`";
  if (in_array('first_name', $cols, true) && in_array('last_name', $cols, true))
                                              return "CONCAT_WS(' ', {$a}`first_name`, {$a}`last_name`)";
  if (in_array('email', $cols, true))         return "{$a}`email`";
  return "CAST({$a}`id` AS CHAR)";
}
$PATIENT_NAME = displayExprFor($pdo, 'patients', 'p');

/* Prefer USERS.name first (reflects profile edits), then patients first+last */
$PATIENT_NAME_FROM_USER = "
  COALESCE(
    NULLIF(u.name, ''),
    NULLIF(CONCAT_WS(' ', NULLIF(p.first_name,''), NULLIF(p.last_name,'')), ''),
    'Patient'
  )
";

/** Normalize any app-relative link to include the app base (e.g. /clinicapp/...) */
function norm_link(string $raw): string {
  $raw = trim($raw);
  if ($raw === '') return '';
  if (preg_match('#^https?://#i', $raw)) return $raw; // full URL

  $appBase = rtrim(dirname($_SERVER['PHP_SELF']), '/');
  if ($appBase === '/') $appBase = '';

  if ($appBase !== '' && str_starts_with($raw, $appBase . '/')) return $raw;
  if (str_starts_with($raw, '/')) return $appBase . $raw;
  return $appBase . '/' . $raw;
}

/** Lightweight “is this about appointments?” */
function looks_appointmentish(string $text): bool {
  $t = strtolower($text);
  foreach (['appointment','scheduled','accepted','completed','declined','canceled','cancelled'] as $kw) {
    if (str_contains($t, $kw)) return true;
  }
  return false;
}

/** Lightweight “is this about messages/inbox?” */
function looks_messageish(string $text): bool {
  $t = strtolower($text);
  foreach (['message','inbox','patient message'] as $kw) {
    if (str_contains($t, $kw)) return true;
  }
  return false;
}

/** Fallback location for notifications shown *inside* the doctor dashboard */
function default_link_from_text(string $title, string $body): string {
  if (stripos($title, 'feedback') !== false || stripos($body, 'feedback') !== false) {
    return norm_link('doctor-dashboard.php#feedback');
  }
  if (looks_messageish($title) || looks_messageish($body)) {
    return norm_link('doctor-dashboard.php#messages');
  }
  if (looks_appointmentish($title) || looks_appointmentish($body)) {
    return norm_link('doctor-dashboard.php#appointments');
  }
  return norm_link('doctor-dashboard.php');
}

$todayStart = date('Y-m-d 00:00:00');
$todayEnd   = date('Y-m-d 23:59:59');

/* ---------- Approve / Decline ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['id'])) {
  $action = strtolower((string)$_POST['action']);
  $id     = (int)$_POST['id'];

  if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
    $_SESSION['flash_error'] = 'Invalid request. Please try again.';
    header('Location: doctor-dashboard.php'); exit;
  }

  if (in_array($action, ['approve','decline'], true) && $id > 0) {
    $newStatus = $action === 'approve' ? 'Approved' : 'Declined';
    $st = $pdo->prepare("UPDATE appointments SET status = :s WHERE id = :id AND doctor_id = :doc");
    $st->execute([':s' => $newStatus, ':id' => $id, ':doc' => $doctor_id]);
    $_SESSION['flash_success'] = "Appointment " . strtolower($newStatus) . ".";
    header('Location: doctor-dashboard.php#appointments');
    exit;
  }
}

/* ---------- Queries ---------- */
$JOIN_USERS_ON_EMAIL = "LEFT JOIN users u ON u.email = p.email";

/* Today’s appointments */
$sqlToday = "
  SELECT a.id, a.starts_at, a.ends_at, a.duration_minutes, a.reason, a.status,
         p.id AS patient_id, {$PATIENT_NAME_FROM_USER} AS patient_name
  FROM appointments a
  JOIN patients p ON p.id = a.patient_id
  $JOIN_USERS_ON_EMAIL
  WHERE a.doctor_id = :doc AND a.starts_at BETWEEN :start AND :end
  ORDER BY a.starts_at ASC
";
$st = $pdo->prepare($sqlToday);
$st->execute([':doc' => $doctor_id, ':start' => $todayStart, ':end' => $todayEnd]);
$todays = $st->fetchAll(PDO::FETCH_ASSOC);

/* Recent appointments */
$sqlRecent = "
  SELECT a.id, a.starts_at, a.ends_at, a.status,
         {$PATIENT_NAME_FROM_USER} AS patient_name
  FROM appointments a
  JOIN patients p ON p.id = a.patient_id
  $JOIN_USERS_ON_EMAIL
  WHERE a.doctor_id = :doc
  ORDER BY a.starts_at DESC
  LIMIT 10
";
$st = $pdo->prepare($sqlRecent);
$st->execute([':doc' => $doctor_id]);
$recent = $st->fetchAll(PDO::FETCH_ASSOC);

/* Patient Messages (latest) */
$msgStmt = $pdo->prepare("
  SELECT pm.id, pm.created_at, pm.subject, pm.body,
         u.name AS user_name,
         p.first_name, p.last_name,
         lr.id AS report_id, lr.report_type, lr.report_date
  FROM patient_messages pm
  JOIN patients p ON p.id = pm.patient_id
  LEFT JOIN users u ON u.email = p.email
  LEFT JOIN lab_reports lr ON lr.id = pm.report_id
  WHERE pm.doctor_id = :did
  ORDER BY pm.created_at DESC
  LIMIT 100
");
$msgStmt->execute([':did' => $doctor_id]);
$recentMessages = $msgStmt->fetchAll(PDO::FETCH_ASSOC);

/* Patient Feedback (latest) */
$fbStmt = $pdo->prepare("
  SELECT pf.id, pf.created_at, pf.rating, pf.comments,
         u.name AS user_name,
         p.first_name, p.last_name,
         lr.id AS report_id, lr.report_type, lr.report_date
  FROM patient_feedback pf
  JOIN patients p ON p.id = pf.patient_id
  LEFT JOIN users u ON u.email = p.email
  LEFT JOIN lab_reports lr ON lr.id = pf.report_id
  WHERE pf.doctor_id = :did
  ORDER BY pf.id DESC
  LIMIT 100
");
$fbStmt->execute([':did' => $doctor_id]);
$recentFeedback = $fbStmt->fetchAll(PDO::FETCH_ASSOC);

/* ---------- Doctor Notifications (compact) — EXCLUDE appointment_* ---------- */
$notifLimit = 5;

$notifSql = "
  SELECT id, type, title, body, link, meta, read_at, created_at
  FROM notifications
  WHERE user_id = ?
    AND NOT (LOWER(type) LIKE 'appointment_%')
  ORDER BY COALESCE(read_at, created_at) DESC, id DESC
  LIMIT ?
";
$notifStmt = $pdo->prepare($notifSql);
$notifStmt->execute([$doctor_id, $notifLimit]);
$notifications = $notifStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

/* Resolve meta + link fallback and attach _link/_meta fields */
foreach ($notifications as &$n) {
  $metaArr = [];
  if (!empty($n['meta']) && is_string($n['meta'])) {
    $j = json_decode($n['meta'], true);
    if (is_array($j)) $metaArr = $j;
  }
  $resolvedLink = trim((string)($n['link'] ?? ''));
  if ($resolvedLink === '' && isset($metaArr['link'])) {
    $resolvedLink = (string)$metaArr['link'];
  }
  if ($resolvedLink === '') {
    $resolvedLink = default_link_from_text((string)($n['title'] ?? ''), (string)($n['body'] ?? ''));
  }
  $n['_meta'] = $metaArr;
  $n['_link'] = norm_link($resolvedLink);
}
unset($n);

/* Unread count (same exclusion) */
$unreadSql = "
  SELECT COUNT(*)
  FROM notifications
  WHERE user_id = ?
    AND read_at IS NULL
    AND NOT (LOWER(type) LIKE 'appointment_%')
";
$unreadStmt = $pdo->prepare($unreadSql);
$unreadStmt->execute([$doctor_id]);
$unreadCount = (int)$unreadStmt->fetchColumn();

/* ---------- Filters + Grouping ---------- */
$msgs_limit = max(1, (int)($_GET['msgs_limit'] ?? 5));
$msgs_days  = (int)($_GET['msgs_days'] ?? 0);
$fdbk_limit = max(1, (int)($_GET['fdbk_limit'] ?? 5));
$fdbk_days  = (int)($_GET['fdbk_days'] ?? 0);

$filteredMessages = array_values(array_filter($recentMessages, function($m) use ($msgs_days){
  if ($msgs_days <= 0) return true;
  return strtotime($m['created_at']) >= strtotime("-{$msgs_days} days");
}));
$filteredFeedback = array_values(array_filter($recentFeedback, function($f) use ($fdbk_days){
  if ($fdbk_days <= 0) return true;
  return strtotime($f['created_at']) >= strtotime("-{$fdbk_days} days");
}));

/* group messages by (patient × report) */
$msgThreads = [];
foreach ($filteredMessages as $m) {
  $pName = trim((string)($m['user_name'] ?? ''));
  if ($pName === '') {
    $pName = trim(($m['first_name'] ?? '').' '.($m['last_name'] ?? '')) ?: 'Patient';
  }
  $rid   = (int)($m['report_id'] ?? 0);
  $key   = $pName.'|'.$rid;
  if (!isset($msgThreads[$key])) {
    $msgThreads[$key] = [
      'patient'      => $pName,
      'report_id'    => $rid,
      'report_label' => $rid ? (($m['report_type'] ?: 'Report').' • '.date('M j, Y', strtotime((string)$m['report_date']))) : 'No report',
      'latest_at'    => $m['created_at'],
      'items'        => []
    ];
  }
  $msgThreads[$key]['items'][] = $m;
  if (strtotime($m['created_at']) > strtotime($msgThreads[$key]['latest_at'])) {
    $msgThreads[$key]['latest_at'] = $m['created_at'];
  }
}
usort($msgThreads, fn($a,$b)=> strtotime($b['latest_at']) <=> strtotime($a['latest_at']));
$msgThreads = array_slice($msgThreads, 0, $msgs_limit);

/* group feedback per report */
$fdbkGroups = [];
foreach ($filteredFeedback as $f) {
  $rid = (int)($f['report_id'] ?? 0);
  if (!isset($fdbkGroups[$rid])) {
    $fdbkGroups[$rid] = [
      'report_id'    => $rid,
      'report_label' => $rid ? (($f['report_type'] ?: 'Report').' • '.date('M j, Y', strtotime((string)$f['report_date']))) : 'General (no report)',
      'latest_at'    => $f['created_at'],
      'items'        => [],
    ];
  }
  $fdbkGroups[$rid]['items'][] = $f;
  if (strtotime($f['created_at']) > strtotime($fdbkGroups[$rid]['latest_at'])) {
    $fdbkGroups[$rid]['latest_at'] = $f['created_at'];
  }
}
usort($fdbkGroups, fn($a,$b)=> strtotime($b['latest_at']) <=> strtotime($a['latest_at']));
$fdbkGroups = array_slice($fdbkGroups, 0, $fdbk_limit);

/* counters */
$todayCount = count($todays);
$recentScheduledCount = count(array_filter($recent, fn($r) => strtolower((string)$r['status']) === 'scheduled'));

include __DIR__ . '/partials/header.php';
?>
<style>
  /* Scroll offset for hash jumps (header height) */
  .hash-target { scroll-margin-top: 90px; }

  /* ===== Generic scrollable sections ===== */
  .scroll-section { overflow: hidden; border-radius: 14px; }
  .scroll-section .scroll-body {
    max-height: 360px;                    /* JS will set exact heights */
    overflow: auto;
    scrollbar-gutter: stable;
  }
  .scroll-section.sticky-head thead th {
    position: sticky; top: 0; z-index: 1;
  }
  .dense-rows tbody td { padding-top: .58rem; padding-bottom: .58rem; }

  /* ========== ACCORDIONS (Scoped, Neutral Headers, No Clipping) ========== */
  .native-acc { position: relative; }
  .native-acc details{
    position: relative;
    margin: .25rem 0;
    border: 1px solid var(--bs-border-color, #e9ecef);
    border-radius: .5rem;
    background: var(--bs-card-bg, #fff);
    overflow: visible;
    contain: content;
  }
  .native-acc details > summary{
    list-style: none;
    cursor: pointer;
    padding: .85rem 1rem;
    display: flex; align-items: start;
    justify-content: space-between; gap: .75rem;
    background: var(--bs-card-bg, #fff);
  }
  .native-acc details > summary::-webkit-details-marker{ display:none; }
  .card[data-acc] .native-acc details > summary,
  .card[data-acc] .native-acc details[open] > summary{
    background: var(--bs-card-bg, #fff) !important;
    box-shadow: none !important;
  }
  .native-acc .acc-body{
    padding: .5rem 1rem 3rem;
    max-height: 50vh;                      /* inner scrolling if a thread is huge */
    overflow-y: auto;
    overscroll-behavior: contain;
    scrollbar-gutter: stable both-edges;
    background: var(--bs-card-bg, #fff);
    border-top: 1px solid var(--bs-border-color, #e9ecef);
  }
  .native-acc .acc-body::after{ content: ""; display: block; height: 1rem; }
  .native-acc .acc-meta{ font-size:.875rem; color: var(--bs-secondary-color); }
  .native-acc i.ri-arrow-down-s-line{ transition: transform .2s ease; pointer-events:none; }
  .native-acc details[open] i.ri-arrow-down-s-line{ transform: rotate(180deg); }
  .card[data-acc]{ position: relative; z-index: 0; overflow: visible; margin-bottom: .5rem; }
  .card[data-acc].is-open{ z-index: 5; margin-bottom: 1.25rem; }
  .native-acc .acc-body .border.rounded-3{ line-height: 1.45; white-space: pre-wrap; word-break: break-word; overflow-x: auto; font-size: .95rem; }
  .native-acc .acc-body > .mb-3.pb-3.border-bottom:last-child{ border-bottom: 0 !important; margin-bottom: 0 !important; padding-bottom: 0 !important; }

  /* === Compact, scrollable notifications === */
  .notif-scroll { max-height: 300px; overflow-y: auto; }
  .notif-scroll::-webkit-scrollbar { width: 6px; }
  .notif-scroll::-webkit-scrollbar-thumb { background-color: rgba(120,120,120,.35); border-radius: 3px; }
  .notif-list .list-group-item { padding: .75rem 1rem; border: 0; border-bottom: 1px solid rgba(0,0,0,.05); }
  .notif-list .list-group-item:last-child { border-bottom: 0; }
  .notif-title { display:block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .notif-body  { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
  .notif-item { cursor: pointer; transition: background-color .15s ease; }
  .notif-item:hover { background: rgba(0,0,0,.04); }

  @media (max-width: 576px) {
    .hide-sm { display:none !important; }
    .notif-scroll { max-height: none; }
  }
</style>

<div class="container-fluid my-4">

  <div class="welcome-bar mb-4 d-flex justify-content-between align-items-center">
    <div><i class="ri-stethoscope-line text-primary fs-5"></i>
      Welcome, Dr. <?= htmlspecialchars($user['name'] ?? 'Doctor') ?>
    </div>
    <span class="welcome-badge"><i class="ri-calendar-event-line me-1"></i><?= date('l, F j, Y') ?></span>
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
        <div class="alert alert-danger auto-dismiss alert-dismissible fade show" data-timeout="4000">
          <?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <div class="row g-3 align-items-start">
    <div class="col-12 col-lg-8">
      <div class="card border-0 rounded-4 h-100">
        <div class="card-header border-0 d-flex justify-content-between align-items-center">
          <span class="fw-semibold d-flex align-items-center gap-2">
            <i class="ri-calendar-check-line text-info"></i> Today’s Appointments
            <span class="badge text-bg-light"><?= (int)$todayCount ?></span>
          </span>
          <a href="<?= htmlspecialchars($BASE) ?>/appointments.php" class="small text-decoration-none">View all</a>
        </div>
        <div class="card-body p-0">
          <?php if (!$todays): ?>
            <div class="text-center text-muted py-5">
              <i class="ri-calendar-event-line display-6 mb-2"></i>No appointments today.
            </div>
          <?php else: ?>
          <div class="table-responsive">
            <table class="table align-middle mb-0">
              <thead class="table-light">
                <tr>
                  <th>Time</th>
                  <th>Patient</th>
                  <th class="hide-sm">Reason</th>
                  <th>Status</th>
                  <th class="text-end">Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($todays as $r): 
                  $status  = strtolower((string)($r['status'] ?? ''));
                  $isSched = ($status === 'scheduled');
                ?>
                <tr>
                  <td><?= date('H:i', strtotime($r['starts_at'])) ?><div class="small text-muted"><?= (int)($r['duration_minutes'] ?? 30) ?> min</div></td>
                  <td><?= htmlspecialchars($r['patient_name']) ?></td>
                  <td class="hide-sm"><?= htmlspecialchars($r['reason'] ?? '') ?></td>
                  <td><?= appt_badge($r['status'] ?? '') ?></td>
                  <td class="text-end">
                    <?php if ($isSched): ?>
                      <form method="post" class="d-inline-flex gap-1">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                        <input type="hidden" name="id"   value="<?= (int)$r['id'] ?>">
                        <button type="submit" name="action" value="approve" class="btn btn-sm btn-success">
                          <i class="ri-check-line"></i> Approve
                        </button>
                        <button type="submit" name="action" value="decline" class="btn btn-sm btn-outline-danger">
                          <i class="ri-close-line"></i> Decline
                        </button>
                      </form>
                    <?php else: ?>
                      <span class="text-muted small">No actions</span>
                    <?php endif; ?>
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

    <div class="col-12 col-lg-4">
      <!-- Notifications Card -->
      <div class="card border-0 rounded-4 mb-3">
        <div class="card-header border-0 fw-semibold d-flex align-items-center justify-content-between">
          <span><i class="ri-notification-3-line me-1 text-primary"></i> Notifications</span>
          <span class="badge rounded-pill <?= $unreadCount>0 ? 'text-bg-primary' : 'text-bg-light' ?>">
            <?= (int)$unreadCount ?> unread
          </span>
        </div>
        <div class="card-body p-0 notif-scroll">
          <?php if (!$notifications): ?>
            <div class="text-muted p-4">No notifications yet.</div>
          <?php else: ?>
            <ul class="list-group list-group-flush notif-list">
              <?php foreach ($notifications as $n): 
                $link    = trim((string)($n['_link'] ?? ''));
                $title   = (string)($n['title'] ?? '(no title)');
                $body    = (string)($n['body'] ?? '');
                $when    = date('M j, H:i', strtotime((string)$n['created_at']));
                $type    = strtolower((string)($n['type'] ?? 'info'));
                $click   = $link !== '' ? " data-href=\"".htmlspecialchars($link)."\"" : "";
                $roleA11y= $link !== '' ? " role=\"button\" tabindex=\"0\"" : "";
              ?>
                <li class="list-group-item notif-item<?= $link!==''?' notif-click':''; ?>"<?= $roleA11y.$click; ?>>
                  <div class="d-flex justify-content-between align-items-start">
                    <div class="me-2">
                      <span class="fw-semibold notif-title"><?= htmlspecialchars($title) ?></span>
                      <?php if ($body !== ''): ?>
                        <div class="small text-muted notif-body"><?= nl2br(htmlspecialchars($body)) ?></div>
                      <?php endif; ?>
                      <div class="small text-secondary mt-1"><?= $when ?></div>
                    </div>
                    <span class="badge text-bg-light text-capitalize"><?= htmlspecialchars($type) ?></span>
                  </div>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      </div>

      <!-- Quick Actions -->
      <div class="card border-0 rounded-4">
        <div class="card-header border-0 fw-semibold"><i class="ri-flashlight-line text-info me-1"></i> Quick Actions</div>
        <div class="card-body">
          <div class="d-grid gap-2">
            <a class="btn btn-primary fw-semibold" href="<?= htmlspecialchars($BASE) ?>/appointments.php"><i class="ri-file-list-3-line me-1"></i> View Appointment History</a>
            <a class="btn btn-outline-primary fw-semibold" href="<?= htmlspecialchars($BASE) ?>/lab-reports.php"><i class="ri-flask-line"></i> Manage Lab Reports</a>
            <a class="btn btn-outline-primary fw-semibold" href="<?= htmlspecialchars($BASE) ?>/send-report.php"><i class="ri-send-plane-line"></i> Send Report to Patient</a>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Recent Appointments (hash target) + Doctor Inbox -->
  <div class="row g-3 mt-1">
    <div class="col-12 col-lg-6">
      <div id="appointments" class="hash-target card border-0 rounded-4 h-100">
        <div class="card-header border-0 d-flex justify-content-between align-items-center">
          <span class="fw-semibold d-flex align-items-center gap-2">
            <i class="ri-time-line text-info"></i> Recent Appointments
            <span class="badge rounded-pill text-bg-light"><?= (int)$recentScheduledCount ?> scheduled</span>
          </span>
          <a class="small text-decoration-none" href="<?= htmlspecialchars($BASE) ?>/appointments.php">History</a>
        </div>
        <div class="card-body p-0">
          <?php if (!$recent): ?>
            <div class="text-center text-muted py-4">No recent appointments.</div>
          <?php else: ?>
          <!-- Scrollable recent appointments -->
          <div class="scroll-section sticky-head">
            <div class="scroll-body table-responsive">
              <table class="table align-middle dense-rows mb-0" id="recentAppointmentsTable">
                <thead class="table-light">
                  <tr><th>When</th><th>Patient</th><th>Status</th><th class="text-end">Actions</th></tr>
                </thead>
                <tbody>
                  <?php foreach ($recent as $r): 
                    $status  = strtolower((string)($r['status'] ?? ''));
                    $isSched = ($status === 'scheduled');
                  ?>
                  <tr>
                    <td><?= date('M j, H:i', strtotime($r['starts_at'])) ?></td>
                    <td><?= htmlspecialchars($r['patient_name']) ?></td>
                    <td><?= appt_badge($r['status']) ?></td>
                    <td class="text-end">
                      <?php if ($isSched): ?>
                        <form method="post" class="d-inline-flex gap-1">
                          <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                          <input type="hidden" name="id"   value="<?= (int)$r['id'] ?>">
                          <button type="submit" name="action" value="approve" class="btn btn-sm btn-success">
                            <i class="ri-check-line"></i> Approve
                          </button>
                          <button type="submit" name="action" value="decline" class="btn btn-sm btn-outline-danger">
                            <i class="ri-close-line"></i> Decline
                          </button>
                        </form>
                      <?php else: ?>
                        <span class="text-muted small">No actions</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="col-12 col-lg-6">
      <div class="d-flex flex-column gap-3 h-100">

        <!-- Patient Messages (hash target) -->
        <div id="messages" class="hash-target card border-0 rounded-4 flex-grow-1" data-acc="messages">
          <div class="card-header border-0 d-flex justify-content-between align-items-center">
            <div class="fw-semibold d-flex align-items-center gap-2">
              <i class="ri-mail-unread-line text-primary"></i> Patient Messages
            </div>
            <form method="get" class="d-flex align-items-center gap-2 small">
              <label class="text-muted">Last</label>
              <select name="msgs_days" class="form-select form-select-sm" style="width:auto">
                <?php foreach ([0=>'All',7=>'7d',30=>'30d',90=>'90d'] as $k=>$v): ?>
                  <option value="<?= $k ?>" <?= $msgs_days===$k?'selected':'' ?>><?= $v ?></option>
                <?php endforeach; ?>
              </select>
              <label class="text-muted">Limit</label>
              <select name="msgs_limit" class="form-select form-select-sm" style="width:auto">
                <?php foreach ([5,10,20] as $n): ?>
                  <option value="<?= $n ?>" <?= $msgs_limit===$n?'selected':'' ?>><?= $n ?></option>
                <?php endforeach; ?>
              </select>
              <input type="hidden" name="fdbk_days" value="<?= (int)$fdbk_days ?>">
              <input type="hidden" name="fdbk_limit" value="<?= (int)$fdbk_limit ?>">
              <button class="btn btn-sm btn-outline-secondary">Apply</button>
            </form>
          </div>

          <!-- Scrollable messages list (collapsed threads) -->
          <div class="card-body p-0">
            <div class="scroll-section">
              <div class="scroll-body native-acc" id="patientMessagesList">
                <?php if (!$msgThreads): ?>
                  <div class="text-center text-muted py-3">No messages for the selected range.</div>
                <?php else: ?>
                  <?php foreach ($msgThreads as $i => $t):
                    $count    = count($t['items']);
                    $threadKey= $t['patient'] . '|' . (int)$t['report_id'];
                  ?>
                    <details data-key="<?= htmlspecialchars($threadKey) ?>" class="item">
                      <summary>
                        <div>
                          <div class="fw-semibold"><?= htmlspecialchars($t['patient']) ?></div>
                          <div class="acc-meta">
                            <?= htmlspecialchars($t['report_label']) ?> • <?= $count ?> message<?= $count>1?'s':'' ?>
                          </div>
                        </div>
                        <i class="ri-arrow-down-s-line fs-5"></i>
                      </summary>

                      <div class="acc-body">
                        <?php
                          usort($t['items'], fn($a,$b)=> strtotime($a['created_at']) <=> strtotime($b['created_at']));
                          if (empty($t['items'])):
                        ?>
                          <div class="text-muted">No messages in this thread.</div>
                        <?php else:
                          foreach ($t['items'] as $m):
                            $subj = trim((string)($m['subject'] ?? ''));
                            $body = (string)($m['body'] ?? '');
                        ?>
                          <div class="mb-3 pb-3 border-bottom">
                            <div class="d-flex justify-content-between small text-muted">
                              <span>Subject: <strong><?= htmlspecialchars($subj !== '' ? $subj : '(no subject)') ?></strong></span>
                              <span><?= date('M j, H:i', strtotime($m['created_at'])) ?></span>
                            </div>
                            <div class="border rounded-3 p-2 bg-body-tertiary mt-1">
                              <?= nl2br(htmlspecialchars($body !== '' ? $body : '(empty message)')) ?>
                            </div>
                          </div>
                        <?php endforeach; endif; ?>
                      </div>
                    </details>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>
            </div>
          </div>
        </div>

        <!-- Patient Feedback (hash target) -->
        <div id="feedback" class="hash-target card border-0 rounded-4 flex-grow-1" data-acc="feedback">
          <div class="card-header border-0 d-flex justify-content-between align-items-center">
            <div class="fw-semibold d-flex align-items-center gap-2">
              <i class="ri-star-smile-line text-warning"></i> Patient Feedback
            </div>
            <form method="get" class="d-flex align-items-center gap-2 small">
              <label class="text-muted">Last</label>
              <select name="fdbk_days" class="form-select form-select-sm" style="width:auto">
                <?php foreach ([0=>'All',7=>'7d',30=>'30d',90=>'90d'] as $k=>$v): ?>
                  <option value="<?= $k ?>" <?= $fdbk_days===$k?'selected':'' ?>><?= $v ?></option>
                <?php endforeach; ?>
              </select>
              <label class="text-muted">Limit</label>
              <select name="fdbk_limit" class="form-select form-select-sm" style="width:auto">
                <?php foreach ([5,10,20] as $n): ?>
                  <option value="<?= $n ?>" <?= $fdbk_limit===$n?'selected':'' ?>><?= $n ?></option>
                <?php endforeach; ?>
              </select>
              <input type="hidden" name="msgs_days" value="<?= (int)$msgs_days ?>">
              <input type="hidden" name="msgs_limit" value="<?= (int)$msgs_limit ?>">
              <button class="btn btn-sm btn-outline-secondary">Apply</button>
            </form>
          </div>

          <!-- Scrollable feedback list (collapsed groups) -->
          <div class="card-body p-0">
            <div class="scroll-section">
              <div class="scroll-body native-acc" id="patientFeedbackList">
                <?php if (!$fdbkGroups): ?>
                  <div class="text-center text-muted py-3">No feedback for the selected range.</div>
                <?php else: ?>
                  <?php foreach ($fdbkGroups as $i => $g):
                    $cnt   = count($g['items']);
                    $avg   = round(array_sum(array_map(fn($x)=>(int)$x['rating'],$g['items'])) / max(1,$cnt), 1);
                    $stars = str_repeat('★', (int)round($avg)).str_repeat('☆', 5-(int)round($avg));
                  ?>
                    <details class="item">
                      <summary>
                        <div>
                          <div class="fw-semibold"><?= htmlspecialchars($g['report_label']) ?></div>
                          <div class="acc-meta"><?= $cnt ?> feedback • Avg:
                            <span class="text-warning"><?= $stars ?></span> (<?= $avg ?>)
                          </div>
                        </div>
                        <i class="ri-arrow-down-s-line fs-5"></i>
                      </summary>

                      <div class="acc-body">
                        <?php
                          usort($g['items'], fn($a,$b)=> strtotime($b['created_at']) <=> strtotime($a['created_at']));
                          foreach ($g['items'] as $f):
                            $pName = trim((string)($f['user_name'] ?? ''));
                            if ($pName === '') {
                              $pName = trim(($f['first_name'] ?? '').' '.($f['last_name'] ?? '')) ?: 'Patient';
                            }
                            $starsItem = str_repeat('★', (int)$f['rating']).str_repeat('☆', 5-(int)$f['rating']);
                        ?>
                          <div class="mb-3 pb-3 border-bottom">
                            <div class="d-flex justify-content-between small">
                              <strong><?= htmlspecialchars($pName) ?></strong>
                              <span class="text-muted"><?= date('M j, H:i', strtotime($f['created_at'])) ?></span>
                            </div>
                            <div class="text-warning"><?= $starsItem ?></div>
                            <?php if (trim((string)$f['comments']) !== ''): ?>
                              <div class="small text-secondary mt-1"><?= nl2br(htmlspecialchars($f['comments'])) ?></div>
                            <?php endif; ?>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    </details>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>
            </div>
          </div>
        </div>

      </div>
    </div>
  </div>
</div>

<script>
  // Auto-dismiss flash
  document.querySelectorAll('#flash-messages .auto-dismiss').forEach(el => {
    const t = parseInt(el.getAttribute('data-timeout') || '3000', 10);
    setTimeout(() => { try { bootstrap.Alert.getOrCreateInstance(el).close() } catch (e) { el.remove() } }, t);
  });

  // Scoped accordion toggling — each wrapper is independent
  document.addEventListener('click', (e) => {
    const summary = e.target.closest('summary');
    if (!summary) return;
    const scope = summary.closest('[data-acc]'); if (!scope) return;
    const block = summary.closest('.native-acc'); if (!block) return;

    e.preventDefault(); e.stopPropagation();
    const details = summary.parentElement;
    const wasOpen = details.hasAttribute('open');

    block.querySelectorAll('details[open]').forEach(d => { if (d !== details) d.removeAttribute('open'); });
    if (!wasOpen) details.setAttribute('open', ''); else details.removeAttribute('open');

    if (block.querySelector('details[open]')) scope.classList.add('is-open');
    else scope.classList.remove('is-open');
  });

  // Prevent Enter/Space double toggle
  document.addEventListener('keydown', (e) => {
    if ((e.key === 'Enter' || e.key === ' ') && e.target.closest('.native-acc summary')) {
      e.preventDefault();
    }
  });

  // Make entire notification rows clickable (mouse + keyboard)
  document.addEventListener('click', (e) => {
    const li = e.target.closest('.notif-item[data-href]');
    if (li) window.location.href = li.getAttribute('data-href');
  });
  document.addEventListener('keydown', (e) => {
    if ((e.key === 'Enter' || e.key === ' ') ) {
      const li = document.activeElement && document.activeElement.classList.contains('notif-item') ? document.activeElement : null;
      if (li && li.hasAttribute('data-href')) {
        e.preventDefault();
        window.location.href = li.getAttribute('data-href');
      }
    }
  });

  // ===== Scrollable sizing helpers =====
  function sizeTableByRows(tableEl, containerEl, visibleRows) {
    if (!tableEl || !containerEl) return;
    const body = tableEl.tBodies[0];
    const head = tableEl.tHead;
    const firstRow = body?.rows?.[0];
    if (!firstRow) { containerEl.style.maxHeight=''; containerEl.style.overflow='visible'; return; }
    const rowH  = firstRow.getBoundingClientRect().height || 48;
    const headH = head ? head.getBoundingClientRect().height : 40;

    if (body.rows.length <= visibleRows) {
      containerEl.style.maxHeight = '';
      containerEl.style.overflow  = 'visible';
    } else {
      containerEl.style.maxHeight = Math.round(headH + rowH * visibleRows) + 'px';
      containerEl.style.overflow  = 'auto';
    }
  }
  function sizeListByItems(listEl, visibleItems) {
    if (!listEl) return;
    const items = listEl.querySelectorAll(':scope > details.item');
    const first = items[0];
    if (!first) { listEl.style.maxHeight=''; listEl.style.overflow='visible'; return; }
    const h = first.getBoundingClientRect().height || 64; // collapsed height
    if (items.length <= visibleItems) {
      listEl.style.maxHeight=''; listEl.style.overflow='visible';
    } else {
      listEl.style.maxHeight = Math.round(h * visibleItems + 6) + 'px';
      listEl.style.overflow = 'auto';
    }
  }

  (function initScrollSizing(){
    // Recent appointments (7 rows)
    const apTable = document.getElementById('recentAppointmentsTable');
    const apWrap  = apTable?.closest('.scroll-section')?.querySelector('.scroll-body');
    sizeTableByRows(apTable, apWrap, 7);

    // Messages & Feedback (6 collapsed items each)
    const msgList = document.getElementById('patientMessagesList');
    const fdbkList= document.getElementById('patientFeedbackList');
    sizeListByItems(msgList, 6);
    sizeListByItems(fdbkList, 6);

    // Recompute on resize
    let t;
    window.addEventListener('resize', () => {
      clearTimeout(t);
      t = setTimeout(() => {
        sizeTableByRows(apTable, apWrap, 7);
        sizeListByItems(msgList, 6);
        sizeListByItems(fdbkList, 6);
      }, 120);
    }, {passive:true});
  })();

  // Smooth-jump to hash targets (#feedback / #appointments / #messages) with offset
  window.addEventListener('DOMContentLoaded', () => {
    const raw = decodeURIComponent(location.hash || '').replace('#','').trim();
    if (!raw) return;
    const el = document.getElementById(raw);
    if (!el) return;
    if (raw === 'feedback' || raw === 'messages') {
      const first = el.querySelector('.native-acc details');
      if (first && !first.hasAttribute('open')) first.setAttribute('open','');
    }
    el.scrollIntoView({behavior:'smooth', block:'start'});
  });
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
