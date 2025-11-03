<?php
// CLINICAPP/notifications.php — unified UI + API
// Admin: shows only feedback + appointment notifications; All/Unread filter; auto mark-as-read on open.
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) session_start();

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/guards.php';
require_login();

/* ---------- BASE path ---------- */
$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
if ($BASE === '/') { $BASE = ''; }

/* ---------- CSRF ---------- */
if (empty($_SESSION['csrf']) && empty($_SESSION['csrf_token'])) {
  $_SESSION['csrf'] = $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
} elseif (!empty($_SESSION['csrf']) && empty($_SESSION['csrf_token'])) {
  $_SESSION['csrf_token'] = $_SESSION['csrf'];
} elseif (empty($_SESSION['csrf']) && !empty($_SESSION['csrf_token'])) {
  $_SESSION['csrf'] = $_SESSION['csrf_token'];
}
$csrf = $_SESSION['csrf'];

/* ---------- Current user ---------- */
$user = $_SESSION['user'] ?? [];
$user_id = (int)($user['id'] ?? 0);
if ($user_id <= 0) {
  $_SESSION['flash_error'] = 'Please sign in to view notifications.';
  header('Location: ' . $BASE . '/login.php?next=notifications.php');
  exit;
}

/* ---------- Helpers ---------- */
function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function is_admin(): bool {
  return !empty($_SESSION['user']) && (($_SESSION['user']['role'] ?? '') === 'Admin');
}
function norm_link(?string $raw): string {
  $raw = trim((string)$raw);
  if ($raw === '') return '';
  if (preg_match('#^https?://#i', $raw)) return $raw;
  $appBase = rtrim(dirname($_SERVER['PHP_SELF']), '/');
  if ($appBase === '/') $appBase = '';
  if ($appBase !== '' && str_starts_with($raw, $appBase . '/')) return $raw;
  if (str_starts_with($raw, '/')) return $appBase . $raw;
  return $appBase . '/' . $raw;
}
function is_appointmentish_row(array $r): bool {
  $type  = strtolower((string)($r['type'] ?? ''));
  $title = strtolower((string)($r['title'] ?? ''));
  $body  = strtolower((string)($r['body'] ?? ''));
  if (str_contains($type, 'appointment')) return true;
  foreach (['appointment','scheduled','accepted','approved','completed','declined','canceled','cancelled'] as $kw) {
    if (str_contains($title, $kw) || str_contains($body, $kw)) return true;
  }
  return false;
}
function default_link_for_row(array $r): string {
  $type = strtolower((string)($r['type'] ?? ''));
  $meta = [];
  if (!empty($r['meta']) && is_string($r['meta'])) {
    $j = json_decode($r['meta'], true);
    if (is_array($j)) $meta = $j;
  }
  if ($type === 'feedback' && !empty($meta['feedback_id'])) {
    return norm_link('admin-feedback-view.php?id=' . urlencode((string)$meta['feedback_id']));
  }
  if (is_appointmentish_row($r) && !empty($meta['appointment_id'])) {
    return norm_link('admin-appointment-view.php?id=' . urlencode((string)$meta['appointment_id']));
  }
  if ($type === 'feedback')   return norm_link('doctor-dashboard.php#feedback');
  if (is_appointmentish_row($r)) return norm_link('doctor-dashboard.php#appointments');
  return norm_link('notifications.php');
}
function normalize_row_link(array &$r): void {
  $meta = [];
  if (!empty($r['meta']) && is_string($r['meta'])) {
    $j = json_decode($r['meta'], true);
    if (is_array($j)) $meta = $j;
  }
  $link = trim((string)($r['link'] ?? ''));
  if ($link === '' && isset($meta['link'])) $link = trim((string)$meta['link']);
  if ($link === '') $link = default_link_for_row($r);
  $r['link'] = norm_link($link);
  $r['_meta'] = $meta;
}

/* ---------- Counts ---------- */
function notify_count_unread(PDO $pdo, int $user_id): int {
  $st = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND is_read = 0");
  $st->execute([':u'=>$user_id]);
  return (int)$st->fetchColumn();
}

/* ---------- Admin WHERE builder (feedback + appointment only) ---------- */
function admin_where_and_params(bool $onlyUnread): array {
  $where = ["n.user_id = :uid"];
  $params = [];

  // cover both explicit types and fuzzy matches in title/body/meta
  $whereFeedback = "(n.type LIKE 'feedback%' OR n.title LIKE :kwfb1 OR n.body LIKE :kwfb2 OR n.meta LIKE '%\"feedback_id\"%')";
  $whereAppt     = "(n.type LIKE 'appointment%' OR n.title LIKE :kwap1 OR n.body LIKE :kwap2)";

  $where[] = "($whereFeedback OR $whereAppt)";
  $params[':kwfb1'] = '%feedback%';
  $params[':kwfb2'] = '%feedback%';
  $params[':kwap1'] = '%appointment%';
  $params[':kwap2'] = '%appointment%';

  if ($onlyUnread) $where[] = "n.is_read = 0";
  return [$where, $params];
}

/* ---------- API (mark read/mark all) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
  header('Content-Type: application/json; charset=utf-8');
  if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
    echo json_encode(['ok'=>false,'error'=>'Invalid CSRF token']); exit;
  }

  $action = (string)$_POST['action'];

  try {
    if ($action === 'mark_read') {
      $ids = $_POST['ids'] ?? [];
      if (is_string($ids)) $ids = explode(',', $ids);
      $ids = array_values(array_filter(array_map('intval', $ids)));
      if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $sql = "UPDATE notifications SET is_read = 1, read_at = NOW()
                WHERE user_id = ? AND id IN ($ph)";
        $st = $pdo->prepare($sql);
        $st->execute(array_merge([$user_id], $ids));
      }
      $unread  = notify_count_unread($pdo, $user_id);
      echo json_encode(['ok'=>true,'changed'=>count($ids),'unread'=>$unread]); exit;
    }

    if ($action === 'mark_all_read') {
      $st = $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = :u AND is_read = 0");
      $st->execute([':u'=>$user_id]);
      $unread  = notify_count_unread($pdo, $user_id);
      echo json_encode(['ok'=>true,'unread'=>$unread]); exit;
    }

    echo json_encode(['ok'=>false,'error'=>'Unknown action']);
  } catch (Throwable $e) {
    error_log('notifications api: '.$e->getMessage());
    echo json_encode(['ok'=>false,'error'=>'Server error']);
  }
  exit;
}

/* ---------- Page data ---------- */
$limit   = max(20, (int)($_GET['limit'] ?? 50));
$filter  = (($_GET['filter'] ?? '') === 'unread') ? 'unread' : 'all';
$unreadOnly = ($filter === 'unread');

if (is_admin()) {
  // Admin: fetch feedback+appointment only, with optional unread filter
  [$where, $params] = admin_where_and_params($unreadOnly);
  $sql = "SELECT n.id, n.user_id, n.type, n.title, n.body, n.link, n.meta, n.is_read, n.read_at, n.created_at
          FROM notifications n
          WHERE " . implode(' AND ', $where) . "
          ORDER BY n.created_at DESC, n.id DESC
          LIMIT :lim";
  $st = $pdo->prepare($sql);
  $st->bindValue(':uid', $user_id, PDO::PARAM_INT);
  foreach ($params as $k=>$v) $st->bindValue($k, $v);
  $st->bindValue(':lim', $limit, PDO::PARAM_INT);
  $st->execute();
  $items = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

  // Admin unread badge (feedback+appointment only)
  [$whereBadge, $paramsBadge] = admin_where_and_params(true);
  $sqlB = "SELECT COUNT(*) FROM notifications n WHERE ".implode(' AND ', $whereBadge);
  $sb = $pdo->prepare($sqlB);
  $sb->bindValue(':uid', $user_id, PDO::PARAM_INT);
  foreach ($paramsBadge as $k=>$v) $sb->bindValue($k, $v);
  $sb->execute();
  $unreadCount = (int)$sb->fetchColumn();
} else {
  // Patients/Doctors: full feed with optional unread filter
  $sql = "SELECT id, user_id, type, title, body, link, meta, is_read, read_at, created_at
          FROM notifications
          WHERE user_id = :uid" . ($unreadOnly ? " AND is_read = 0" : "") . "
          ORDER BY COALESCE(read_at, created_at) DESC, id DESC
          LIMIT :lim";
  $st = $pdo->prepare($sql);
  $st->bindValue(':uid', $user_id, PDO::PARAM_INT);
  $st->bindValue(':lim', $limit, PDO::PARAM_INT);
  $st->execute();
  $items = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

  $unreadCount = notify_count_unread($pdo, $user_id);
}

/* Normalize links and add ?nid= for convenience */
foreach ($items as &$r) {
  normalize_row_link($r);
  $link = trim((string)($r['link'] ?? ''));
  if ($link !== '') {
    $sep  = (str_contains($link, '?') ? '&' : '?');
    $r['link'] = $link . $sep . 'nid=' . (int)$r['id'];
  }
}
unset($r);

$pageTitle = 'Notifications';
include __DIR__ . '/partials/header.php';
?>
<style>
  .page-wrap{ margin:1.25rem auto; }
  @media (min-width: 576px)  { .page-wrap{ max-width: 720px; } }
  @media (min-width: 992px)  { .page-wrap{ max-width: 960px; } }
  @media (min-width: 1200px) { .page-wrap{ max-width: 1100px; } }

  .welcome-bar { display:flex; justify-content:space-between; align-items:center; gap:1rem;
    padding:.85rem 1rem; border-radius:.75rem; background: var(--bs-dark-bg-subtle, rgba(255,255,255,.04)); }
  .welcome-badge{ font-size:.875rem; padding:.25rem .6rem; border-radius:.5rem; background: var(--bs-body-bg,#fff); color: var(--bs-secondary-color); }

  .notif-card .list-group-item{ border:0; border-bottom:1px solid var(--bs-border-color,#e9ecef); padding:.9rem 1rem; }
  .notif-card .list-group-item:last-child{ border-bottom:0; }
  .notif-title{ font-weight:600; }
  .notif-body{ color: var(--bs-secondary-color); }
  .notif-type{ text-transform:none; }
  .notif-when{ color: var(--bs-secondary-color); white-space:nowrap; }
  .notif-item[role="button"]{ cursor:pointer; border-radius:.5rem; }
  .notif-item[role="button"]:hover{ background: rgba(0,0,0,.035); }
  .notif-unread{ background: rgba(13,110,253,.08); }
</style>

<div class="container-fluid page-wrap">
  <div class="welcome-bar mb-3">
    <div class="d-flex align-items-center gap-2">
      <i class="ri-notification-3-line text-primary fs-5"></i>
      <span class="fw-semibold">Notifications</span>
    </div>
    <span class="welcome-badge"><i class="ri-calendar-event-line me-1"></i><?= date('l, F j, Y') ?></span>
  </div>

  <div class="card border-0 rounded-4 notif-card">
    <div class="card-header border-0 d-flex flex-wrap align-items-center justify-content-between gap-2">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <?php $unreadOnly = ($filter === 'unread'); ?>
        <a class="btn btn-sm <?= $unreadOnly ? 'btn-outline-primary' : 'btn-primary' ?>"
           href="<?= h($BASE) ?>/notifications.php">All</a>
        <a class="btn btn-sm <?= $unreadOnly ? 'btn-primary' : 'btn-outline-primary' ?>"
           href="<?= h($BASE) ?>/notifications.php?filter=unread">Unread</a>

        <span class="badge text-bg-light ms-1"><?= (int)$unreadCount ?> unread</span>
      </div>
      <div class="d-flex align-items-center gap-2">
        <button id="markAllBtn" class="btn btn-sm btn-outline-danger">Mark all read</button>
      </div>
    </div>

    <div class="card-body p-0">
      <?php if (!$items): ?>
        <div class="text-center text-muted py-5">
          No notifications<?= $unreadOnly ? ' (unread)' : '' ?>.
        </div>
      <?php else: ?>
        <ul class="list-group list-group-flush" id="notifList">
          <?php foreach ($items as $n):
            $when   = date('Y-m-d H:i:s', strtotime((string)$n['created_at']));
            $type   = (string)($n['type'] ?? 'info');
            $unread = empty($n['is_read']);
            $link   = trim((string)($n['link'] ?? ''));
          ?>
          <li class="list-group-item">
            <div class="d-flex align-items-start justify-content-between gap-3">
              <div class="flex-grow-1">
                <div class="notif-item <?= $unread ? 'notif-unread' : '' ?>"
                     <?php if ($link !== ''): ?> role="button" tabindex="0"
                     data-href="<?= h($link) ?>" data-id="<?= (int)$n['id'] ?>"<?php endif; ?>
                     style="padding:.25rem .5rem; border-radius:.35rem;">
                  <div class="d-flex align-items-start justify-content-between w-100">
                    <div class="pe-3">
                      <div class="notif-title"><?= h($n['title'] ?? '(no title)') ?></div>
                      <?php if (!empty($n['body'])): ?>
                        <div class="notif-body small mt-1"><?= nl2br(h($n['body'])) ?></div>
                      <?php endif; ?>
                      <div class="small mt-2"><span class="badge text-bg-light notif-type"><?= h($type) ?></span></div>
                    </div>
                    <div class="notif-when small ms-auto"><?= h($when) ?></div>
                  </div>
                </div>
              </div>
              <div class="ms-1 d-flex flex-column align-items-end gap-2">
                <?php if ($link !== ''): ?>
                  <a class="btn btn-sm btn-outline-secondary openBtn"
                     href="<?= h($link) ?>" data-id="<?= (int)$n['id'] ?>">Open</a>
                <?php endif; ?>
                <?php if ($unread): ?>
                  <button class="btn btn-sm btn-outline-primary markReadBtn" data-id="<?= (int)$n['id'] ?>">Mark read</button>
                <?php else: ?>
                  <span class="badge text-bg-success">Read</span>
                <?php endif; ?>
              </div>
            </div>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php if (count($items) === $limit): ?>
          <div class="text-center py-3">
            <?php
              $q = [];
              if ($unreadOnly) $q['filter'] = 'unread';
              $q['limit'] = $limit + 50;
              $qs = http_build_query($q);
            ?>
            <a class="btn btn-sm btn-outline-secondary" href="<?= h($BASE) ?>/notifications.php?<?= h($qs) ?>">
              Load more
            </a>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</div>

<script>
  const CSRF = <?= json_encode($csrf) ?>;

  async function postAction(action, payload={}) {
    const fd = new FormData();
    fd.append('action', action);
    fd.append('csrf', CSRF);
    for (const [k,v] of Object.entries(payload)) {
      if (Array.isArray(v)) v.forEach(val => fd.append(k+'[]', val));
      else fd.append(k, v);
    }
    const res = await fetch(window.location.pathname, { method: 'POST', body: fd });
    return res.json();
  }

  // Mark one
  document.querySelectorAll('.markReadBtn').forEach(btn => {
    btn.addEventListener('click', async (e) => {
      const id = e.currentTarget.getAttribute('data-id');
      const data = await postAction('mark_read', { ids: [id] });
      if (data.ok) location.reload();
    });
  });

  // Mark all
  const markAllBtn = document.getElementById('markAllBtn');
  markAllBtn?.addEventListener('click', async () => {
    markAllBtn.disabled = true;
    markAllBtn.textContent = 'Marking...';
    const data = await postAction('mark_all_read');
    if (data.ok) location.reload();
    else { markAllBtn.disabled = false; markAllBtn.textContent = 'Mark all read'; }
  });

  // Auto mark-as-read when opening (Open button)
  document.querySelectorAll('.openBtn').forEach(a => {
    a.addEventListener('click', async (e) => {
      e.preventDefault();
      const id = e.currentTarget.getAttribute('data-id');
      const href = e.currentTarget.getAttribute('href');
      try { await postAction('mark_read', { ids: [id] }); } catch(_) {}
      window.location.href = href;
    });
  });

  // Auto mark-as-read when clicking the pill
  document.addEventListener('click', async (e) => {
    const pill = e.target.closest('.notif-item[data-href]');
    if (!pill) return;
    const href = pill.getAttribute('data-href');
    const id   = pill.getAttribute('data-id');
    try { await postAction('mark_read', { ids: [id] }); } catch(_) {}
    window.location.href = href;
  });

  // Keyboard open + mark
  document.addEventListener('keydown', async (e) => {
    const pill = document.activeElement;
    if (!pill?.classList?.contains('notif-item')) return;
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      const href = pill.getAttribute('data-href');
      const id   = pill.getAttribute('data-id');
      try { await postAction('mark_read', { ids: [id] }); } catch(_) {}
      window.location.href = href;
    }
  });
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
