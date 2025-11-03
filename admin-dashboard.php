<?php
// Admin Dashboard (simplified) — clickable KPI cards + scrollable Recent Activity + Feedback Summary
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) { session_start(); }

require __DIR__ . '/guards.php';
require_role(['Admin']);

require_once __DIR__ . '/config.php'; // $pdo

/* ---------- BASE path + helpers ---------- */
$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
if ($BASE === '/') { $BASE = ''; }

function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function db_val(PDO $pdo, string $sql, array $args = [], $default = 0) {
  try { $st = $pdo->prepare($sql); $st->execute($args); $v = $st->fetchColumn(); return ($v === false || $v === null) ? $default : $v; }
  catch (Throwable $e) { error_log("admin-dashboard db_val error: ".$e->getMessage()); return $default; }
}
function table_exists(PDO $pdo, string $table): bool {
  try { $st = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table)); return (bool)$st->fetchColumn(); }
  catch (Throwable $e) { return false; }
}
function time_ago(string $ts): string {
  $t = strtotime($ts); if (!$t) return '';
  $d = time() - $t; if ($d < 60) return $d.'s'; if ($d < 3600) return floor($d/60).'m'; if ($d < 86400) return floor($d/3600).'h';
  return date('M j', $t);
}

/* Resolve first existing page from a list of candidates */
function resolve_page_href(array $candidates, string $query = ''): string {
  foreach ($candidates as $file) {
    if (file_exists(__DIR__ . '/' . $file)) {
      $href = rtrim((string)(rtrim(dirname($_SERVER['SCRIPT_NAME']), '/')), '/'); if ($href === '/') $href = '';
      $href .= '/' . $file; if ($query !== '') $href .= (str_contains($href, '?') ? '&' : '?') . ltrim($query, '?'); return $href;
    }
  }
  $href = rtrim((string)(rtrim(dirname($_SERVER['SCRIPT_NAME']), '/')), '/'); if ($href === '/') $href = '';
  return $href . '/notifications.php';
}

/* ---------- badge/icon helpers ---------- */
function type_badge_class(string $type): string {
  return match ($type) {
    'appointment_created'   => 'text-bg-primary',
    'appointment_accepted'  => 'text-bg-success',
    'appointment_cancelled' => 'text-bg-danger',
    'feedback', 'feedback_sent', 'feedback_ack' => 'text-bg-warning',
    default                 => 'text-bg-secondary',
  };
}
function type_icon_class(string $type): string {
  return [
    'appointment'            => 'ri-calendar-line',
    'appointment_created'    => 'ri-calendar-event-line',
    'appointment_accepted'   => 'ri-calendar-check-line',
    'appointment_cancelled'  => 'ri-calendar-close-line',
    'feedback'               => 'ri-feedback-line',
    'feedback_sent'          => 'ri-feedback-line',
    'feedback_ack'           => 'ri-feedback-line',
    'alert'                  => 'ri-alert-line',
    'info'                   => 'ri-notification-3-line',
  ][$type] ?? 'ri-notification-3-line';
}

/* ---------- KPIs ---------- */
$totalPatients = (int) db_val($pdo, "SELECT COUNT(*) FROM users WHERE role = 'Patient'");

$tz        = new DateTimeZone(date_default_timezone_get());
$now       = new DateTime('now', $tz);
$weekStart = (clone $now)->modify('monday this week')->setTime(0,0,0);
$weekEnd   = (clone $weekStart)->modify('+7 days');

$appointmentsThisWeek = (int) db_val(
  $pdo,
  "SELECT COUNT(*) FROM appointments WHERE starts_at >= :s AND starts_at < :e",
  [':s' => $weekStart->format('Y-m-d H:i:s'), ':e' => $weekEnd->format('Y-m-d H:i:s')]
);

$activeDoctors = (int) db_val(
  $pdo,
  "SELECT COUNT(*) FROM users WHERE role = 'Doctor' AND (status IS NULL OR status = 'active')"
);

/* ---------- Recent Activity (robust) ---------- */
$recent = [];
try {
  $adminId = (int)($_SESSION['user']['id'] ?? 0);
  $types = ['appointment','appointment_created','appointment_accepted','appointment_cancelled',
            'feedback','feedback_sent','feedback_ack','alert','info'];
  $ph    = implode(',', array_fill(0, count($types), '?'));

  $collect = function(array $rows) use (&$recent, $BASE) {
    foreach ($rows as $r) {
      $meta = [];
      if (!empty($r['meta'])) { $j = json_decode((string)$r['meta'], true); if (is_array($j)) $meta = $j; }
      $url = trim((string)($meta['link'] ?? '')); if ($url === '') $url = trim((string)($r['link'] ?? ''));
      if ($url === '') $url = $BASE . '/notifications.php#n' . (int)$r['id'];
      $type  = (string)($r['type'] ?? 'info');
      $title = (string)($r['title'] ?? '');
      if ($title === '') {
        $title = match ($type) {
          'appointment_created'   => 'Appointment Completed',
          'appointment_accepted'  => 'Appointment accepted',
          'appointment_cancelled' => 'Appointment cancelled',
          'appointment'           => 'Appointment update',
          'feedback', 'feedback_sent' => 'New feedback submitted',
          'feedback_ack'          => 'Feedback recorded',
          'alert'                 => 'Alert',
          'info'                  => 'Update',
          default                 => ucfirst(str_replace('_',' ', $type)),
        };
      }
      $recent[] = [
        'id'         => (int)$r['id'],
        'type'       => $type,
        'title'      => $title,
        'body'       => (string)($r['body'] ?? ''),
        'created_at' => (string)$r['created_at'],
        'url'        => $url,
        'is_read'    => (int)($r['is_read'] ?? 0),
      ];
    }
  };

  $sql1 = "
    SELECT id, type, title, body, link, meta, is_read, created_at
    FROM notifications
    WHERE (user_id = ? OR user_id IS NULL)
      AND type IN ($ph)
    ORDER BY is_read ASC, created_at DESC
    LIMIT 12
  ";
  $st1 = $pdo->prepare($sql1);
  $st1->execute(array_merge([$adminId], $types));
  $rows1 = $st1->fetchAll(PDO::FETCH_ASSOC) ?: [];
  $collect($rows1);

  if (!$recent) {
    $sql2 = "
      SELECT id, type, title, body, link, meta, is_read, created_at
      FROM notifications
      WHERE (user_id = ? OR user_id IS NULL)
      ORDER BY is_read ASC, created_at DESC
      LIMIT 12
    ";
    $st2 = $pdo->prepare($sql2);
    $st2->execute([$adminId]);
    $rows2 = $st2->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $collect($rows2);
  }
} catch (Throwable $e) { error_log('admin-dashboard recent error: '.$e->getMessage()); $recent = []; }

/* ---------- Feedback metrics for "Feedback Summary" ---------- */
$feedbackCount = (int) db_val($pdo, "SELECT COUNT(*) FROM patient_feedback", [], 0);
$avgRating     = (float) db_val($pdo, "SELECT AVG(rating) FROM patient_feedback", [], 0);

$dist = ['five' => 0, 'low' => 0];
try {
  $st = $pdo->query("
    SELECT
      SUM(CASE WHEN rating = 5 THEN 1 ELSE 0 END) AS five,
      SUM(CASE WHEN rating <= 2 THEN 1 ELSE 0 END) AS low
    FROM patient_feedback
  ");
  if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
    $dist['five'] = (int)($row['five'] ?? 0);
    $dist['low']  = (int)($row['low']  ?? 0);
  }
} catch (Throwable $e) { error_log('feedback dist: '.$e->getMessage()); }

$feedbackThisWeek = 0;
try {
  $weekStart2 = (new DateTime('monday this week', $tz))->setTime(0,0,0);
  $weekEnd2   = (clone $weekStart2)->modify('+7 days');
  $feedbackThisWeek = (int) db_val(
    $pdo,
    "SELECT COUNT(*) FROM patient_feedback WHERE created_at >= :s AND created_at < :e",
    [':s'=>$weekStart2->format('Y-m-d H:i:s'), ':e'=>$weekEnd2->format('Y-m-d H:i:s')],
    0
  );
} catch (Throwable $e) { error_log('feedback this week: '.$e->getMessage()); }

$recentFeedback = [];
try {
  $st = $pdo->query("
    SELECT f.id, f.rating, f.comments, f.created_at,
           up.name AS patient_name, ud.name AS doctor_name
    FROM patient_feedback f
    LEFT JOIN users up ON up.id = f.patient_id
    LEFT JOIN users ud ON ud.id = f.doctor_id
    ORDER BY f.created_at DESC
    LIMIT 8
  ");
  $recentFeedback = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) { error_log('recent feedback: '.$e->getMessage()); }

/* ---------- Build safe HREFs ---------- */
$manageUsersHrefPatients = resolve_page_href(
  ['admin-manage-users.php', 'manage-users.php', 'users.php'],
  'role=Patient'
);
$manageUsersHrefDoctors = resolve_page_href(
  ['admin-manage-users.php', 'manage-users.php', 'users.php'],
  'role=Doctor'
);
$appointmentsHref = resolve_page_href(
  ['admin-appointments.php', 'appointments.php', 'admin-appointments-list.php', 'admin-appointments-index.php'],
  'range=thisweek'
);

/* ---------- Page meta & header include ---------- */
$pageTitle = 'Admin Dashboard';
$HIDE_ADMIN_MENU_ITEM = true;

include __DIR__ . '/partials/header.php';

/* ---------- FLASH (unified) ---------- */
if (!isset($_SESSION['flash']) && isset($_SESSION['flash_success'])) {
  $_SESSION['flash'] = ['type'=>'success','msg'=> (string)$_SESSION['flash_success']];
  unset($_SESSION['flash_success']);
}
if (!isset($_SESSION['flash']) && isset($_SESSION['flash_error'])) {
  $_SESSION['flash'] = ['type'=>'danger','msg'=> (string)$_SESSION['flash_error']];
  unset($_SESSION['flash_error']);
}
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>
<style>
  .dropdown-menu a[href$="admin-dashboard.php"] { display: none !important; }

  .kpi-card { border-radius: 16px; border: 1px solid rgba(255,255,255,.08); }
  .kpi-badge { font-size: .75rem; padding: .2rem .5rem; border-radius: .5rem; }
  .section-card { border-radius: 16px; border: 1px solid rgba(255,255,255,.08); background: rgba(255,255,255,.03); }

  .list-link { display:flex; align-items:flex-start; justify-content:space-between; gap:.75rem; padding:.9rem 1rem; color:var(--bs-body-color); text-decoration:none; }
  .list-link:hover { background: rgba(255,255,255,.05); text-decoration:none; }
  .activity-head { display:flex; gap:.55rem; align-items:flex-start; }
  .activity-icon { font-size:1.05rem; margin-top:.15rem; }
  .pill { display:inline-flex; gap:.4rem; align-items:center; }

  .kpi-link { text-decoration:none; color:inherit; display:block; transition:transform .08s ease, box-shadow .12s ease, border-color .12s ease; border:1px solid rgba(255,255,255,.08); border-radius:16px; }
  .kpi-link:hover { transform:translateY(-2px); box-shadow:0 10px 24px rgba(0,0,0,.12); border-color:rgba(39,110,241,.35); }
  .kpi-link:focus-visible { outline:2px solid var(--bs-primary); outline-offset:2px; }

  .alert.auto-dismiss { transition: opacity .35s ease; }
  .alert.auto-dismiss.is-hiding { opacity:0; }

  .cta-wrap{ display:flex; gap:.6rem; flex-wrap:wrap; }
  .btn-cta{ display:inline-flex; align-items:center; gap:.55rem; padding:.68rem 1.05rem; border-radius:999px; font-weight:600; border:1px solid transparent; text-decoration:none; line-height:1; box-shadow:0 6px 16px rgba(0,0,0,.08); transition:.16s ease; }
  .btn-cta:hover{ transform:translateY(-1px); box-shadow:0 10px 24px rgba(0,0,0,.12); }
  .btn-cta__icon{ display:inline-flex; width:28px; height:28px; border-radius:999px; align-items:center; justify-content:center; font-size:18px; background:rgba(0,0,0,.06); }
  .btn-cta--white{ background:#fff; color:#111; border-color:rgba(0,0,0,.06); }
  .btn-cta--white:hover{ background:#f8f9fa; border-color:rgba(0,0,0,.12); }
  .btn-cta--primary{ color:#fff; background:linear-gradient(180deg,#276EF1 0%,#1e5dd4 100%); border-color:rgba(39,110,241,.25); }
  .btn-cta--primary .btn-cta__icon{ background:rgba(255,255,255,.18); }
  .btn-cta--primary:hover{ filter:saturate(1.05); }
  [data-bs-theme="dark"] .btn-cta--white{ background:#212529; color:#e9ecef; border-color:rgba(255,255,255,.12); }
  [data-bs-theme="dark"] .btn-cta__icon{ background:rgba(255,255,255,.10); }
  @media (max-width:480px){ .cta-wrap{ width:100%; } .cta-wrap .btn-cta{ flex:1 1 100%; justify-content:center; } }

  /* Scroll areas */
  .recent-scroll{ max-height:285px; overflow-y:auto; overscroll-behavior:contain; scrollbar-width:thin; }
  .recent-scroll::-webkit-scrollbar{ width:8px; }
  .recent-scroll::-webkit-scrollbar-track{ background:rgba(0,0,0,.05); border-radius:8px; }
  .recent-scroll::-webkit-scrollbar-thumb{ background:rgba(0,0,0,.25); border-radius:8px; }

  /* NEW: limit Feedback "Most recent" to ~3 items and scroll */
  .feedback-scroll{ max-height: 260px; overflow-y: auto; overscroll-behavior: contain; scrollbar-width: thin; }
  .feedback-scroll::-webkit-scrollbar{ width:8px; }
  .feedback-scroll::-webkit-scrollbar-track{ background:rgba(0,0,0,.05); border-radius:8px; }
  .feedback-scroll::-webkit-scrollbar-thumb{ background:rgba(0,0,0,.25); border-radius:8px; }

  [data-bs-theme="dark"] .recent-scroll::-webkit-scrollbar-track,
  [data-bs-theme="dark"] .feedback-scroll::-webkit-scrollbar-track{ background:rgba(255,255,255,.06); }
  [data-bs-theme="dark"] .recent-scroll::-webkit-scrollbar-thumb,
  [data-bs-theme="dark"] .feedback-scroll::-webkit-scrollbar-thumb{ background:rgba(255,255,255,.25); }
  @media (max-width:576px){ .recent-scroll{ max-height:240px; } .feedback-scroll{ max-height:220px; } }
</style>

<div class="container my-4">

  <?php if ($flash): ?>
    <div class="alert alert-<?= h($flash['type'] ?? 'info') ?> alert-dismissible fade show auto-dismiss" role="alert" id="flash" data-autohide="3000">
      <?= $flash['msg'] ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <script>
      (function(){const f=document.getElementById('flash'); if(!f) return; const d=parseInt(f.getAttribute('data-autohide')||'3000',10);
        setTimeout(()=>{ try{ if(window.bootstrap&&bootstrap.Alert){ bootstrap.Alert.getOrCreateInstance(f).close(); return; } }catch(_){}
          f.classList.add('is-hiding'); setTimeout(()=>{ f?.parentNode?.removeChild(f); },400);
        }, d);
      })();
    </script>
  <?php endif; ?>

  <div class="d-flex align-items-center justify-content-between mb-3">
    <div class="d-flex align-items-center gap-3 flex-wrap">
      <h1 class="h3 mb-0">Welcome, Admin</h1>

      <div class="cta-wrap">
        <a class="btn-cta btn-cta--white" href="<?= h($manageUsersHrefDoctors) ?>" title="Manage Users">
          <span class="btn-cta__icon"><i class="ri-team-line"></i></span>
          <span>Manage Users</span>
        </a>
        <a class="btn-cta btn-cta--primary" href="<?= h($BASE) ?>/admin-user-create.php" title="Create a new user">
          <span class="btn-cta__icon"><i class="ri-user-add-line"></i></span>
          <span>Create User</span>
        </a>
      </div>
    </div>
    <div class="text-muted small">Today is <?= date('l, F j, Y') ?></div>
  </div>

  <!-- KPI Cards -->
  <div class="row g-3">
    <div class="col-12 col-md-4">
      <a class="kpi-link h-100" href="<?= h($manageUsersHrefPatients) ?>" aria-label="View Patients">
        <div class="card kpi-card h-100 border-0">
          <div class="card-body">
            <div class="text-uppercase small text-muted mb-1">Total Patients</div>
            <div class="d-flex justify-content-between align-items-center">
              <div class="h4 mb-0"><?= (int)$totalPatients ?></div>
              <span class="badge kpi-badge text-bg-success">+4.8%</span>
            </div>
          </div>
        </div>
      </a>
    </div>

    <div class="col-12 col-md-4">
      <a class="kpi-link h-100" href="<?= h($appointmentsHref) ?>" aria-label="View Appointments">
        <div class="card kpi-card h-100 border-0">
          <div class="card-body">
            <div class="text-uppercase small text-muted mb-1">Appointments</div>
            <div class="d-flex justify-content-between align-items-center">
              <div class="h4 mb-0"><?= (int)$appointmentsThisWeek ?></div>
              <span class="badge kpi-badge text-bg-primary">This week</span>
            </div>
          </div>
        </div>
      </a>
    </div>

    <div class="col-12 col-md-4">
      <a class="kpi-link h-100" href="<?= h($manageUsersHrefDoctors) ?>" aria-label="View Doctors">
        <div class="card kpi-card h-100 border-0">
          <div class="card-body">
            <div class="text-uppercase small text-muted mb-1">Doctors</div>
            <div class="d-flex justify-content-between align-items-center">
              <div class="h4 mb-0"><?= (int)$activeDoctors ?></div>
              <span class="badge kpi-badge text-bg-secondary">Active</span>
            </div>
          </div>
        </div>
      </a>
    </div>
  </div>

  <!-- Recent Activity -->
  <div class="row g-3 mt-3">
    <div class="col-12">
      <div class="card section-card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <span class="fw-semibold">Recent Activity <span class="badge text-bg-secondary ms-2">Admin</span></span>
          <a href="<?= h($BASE) ?>/notifications.php" class="small">View all</a>
        </div>
        <div class="card-body p-0">
          <?php if (!$recent): ?>
            <div class="text-muted text-center py-4">No recent activity.</div>
          <?php else: ?>
            <div class="recent-scroll">
              <ul class="list-group list-group-flush">
                <?php foreach ($recent as $r): ?>
                  <li class="list-group-item p-0">
                    <a class="list-link" href="<?= h($r['url']) ?>">
                      <div class="activity-head">
                        <i class="activity-icon <?= h(type_icon_class($r['type'])) ?> text-primary"></i>
                        <div>
                          <div class="fw-semibold"><?= h($r['title']) ?></div>
                          <?php if (!empty($r['body'])): ?>
                            <div class="text-muted small"><?= h($r['body']) ?></div>
                          <?php endif; ?>
                        </div>
                      </div>
                      <span class="pill">
                        <?php if (!(int)$r['is_read']): ?>
                          <span class="badge rounded-pill bg-primary-subtle text-primary-emphasis">New</span>
                        <?php endif; ?>
                        <span class="badge <?= type_badge_class($r['type']) ?>"><?= h(time_ago($r['created_at'])) ?></span>
                      </span>
                    </a>
                  </li>
                <?php endforeach; ?>
              </ul>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <!-- Feedback Summary -->
  <div class="row g-3 mt-3">
    <div class="col-12">
      <div class="card section-card">
        <div class="card-header d-flex justify-content-between align-items-center">
          <span class="fw-semibold">Feedback Summary</span>
          <?php if ($feedbackCount > 0): ?><span class="small text-muted">Total: <?= (int)$feedbackCount ?></span><?php endif; ?>
        </div>

        <div class="card-body">
          <?php if ($feedbackCount === 0): ?>
            <div class="text-muted text-center py-4">No feedback yet.</div>
          <?php else: ?>
            <div class="row g-3 align-items-stretch">
              <!-- Stats tiles -->
              <div class="col-12 col-lg-5">
                <div class="row g-3">
                  <div class="col-6">
                    <div class="p-3 rounded border h-100 d-flex flex-column justify-content-center">
                      <div class="small text-muted mb-1">Average Rating</div>
                      <div class="h4 mb-0 d-flex align-items-center gap-2">
                        <?= number_format($avgRating, 1) ?>/5
                        <i class="ri-star-fill text-warning"></i>
                      </div>
                    </div>
                  </div>
                  <div class="col-6">
                    <div class="p-3 rounded border h-100 d-flex flex-column justify-content-center">
                      <div class="small text-muted mb-1">This Week</div>
                      <div class="h4 mb-0"><span class="badge text-bg-primary"><?= (int)$feedbackThisWeek ?></span></div>
                    </div>
                  </div>
                  <div class="col-6">
                    <div class="p-3 rounded border h-100 d-flex flex-column justify-content-center">
                      <div class="small text-muted mb-1">5★ Feedback</div>
                      <div class="h4 mb-0"><span class="badge text-bg-success"><?= (int)$dist['five'] ?></span></div>
                    </div>
                  </div>
                  <div class="col-6">
                    <div class="p-3 rounded border h-100 d-flex flex-column justify-content-center">
                      <div class="small text-muted mb-1">1–2★ Feedback</div>
                      <div class="h4 mb-0"><span class="badge text-bg-danger"><?= (int)$dist['low'] ?></span></div>
                    </div>
                  </div>
                </div>
              </div>

              <!-- Most recent (scrollable ~3 items) -->
              <div class="col-12 col-lg-7">
                <div class="small text-muted px-2 mb-2">Most recent</div>
                <div class="feedback-scroll">
                  <ul class="list-group list-group-flush">
                    <?php foreach ($recentFeedback as $rf): ?>
                      <li class="list-group-item">
                        <div class="d-flex justify-content-between align-items-start gap-3">
                          <div class="flex-grow-1">
                            <div class="fw-semibold">
                              <?= h($rf['patient_name'] ?: 'Patient') ?>
                              <span class="text-muted">→</span>
                              <?= h($rf['doctor_name'] ?: 'Doctor') ?>
                            </div>
                            <?php if (trim((string)$rf['comments']) !== ''): ?>
                              <div class="text-muted small mt-1">
                                “<?= h(mb_strimwidth((string)$rf['comments'], 0, 120, '…')) ?>”
                              </div>
                            <?php endif; ?>
                            <div class="small text-muted mt-1">
                              <?= date('D, M j Y g:i A', strtotime((string)$rf['created_at'])) ?>
                            </div>
                          </div>
                          <div class="text-nowrap">
                            <span class="badge text-bg-warning"><?= (int)$rf['rating'] ?>/5</span>
                          </div>
                        </div>
                      </li>
                    <?php endforeach; ?>
                  </ul>
                </div>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

</div>

<?php include __DIR__ . '/partials/footer.php'; ?>
