<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) session_start();
if (ob_get_level() === 0) ob_start();

require __DIR__ . '/guards.php';
require_role(['Admin']);
require_once __DIR__ . '/config.php';

$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
if ($BASE === '/') $BASE = '';

/* -------------------- helpers -------------------- */
function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function csrf_token(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(16)); return $_SESSION['csrf']; }
function check_csrf(?string $t): bool { return is_string($t) && hash_equals($_SESSION['csrf'] ?? '', $t); }
function build_query(array $merge, array $remove = []): string {
  $q = array_merge($_GET, $merge);
  foreach ($remove as $k) unset($q[$k]);
  return http_build_query($q);
}
function redirect_here(array $merge = [], array $remove = []){
  $qs = build_query($merge, $remove);
  $loc = strtok($_SERVER['REQUEST_URI'],'?') . ($qs ? ('?'.$qs) : '');
  header('Location: ' . $loc);
  exit;
}
function db_has_table(PDO $pdo, string $name): bool {
  try {
    $st = $pdo->prepare(
      "SELECT COUNT(*) FROM information_schema.tables
       WHERE table_schema = DATABASE() AND LOWER(table_name)=LOWER(?)"
    );
    $st->execute([$name]);
    return (int)$st->fetchColumn() > 0;
  } catch (Throwable $e) { return false; }
}
/** check if a column exists on a table (case-insensitive) */
function table_has_column(PDO $pdo, string $table, string $column): bool {
  try {
    $sql = "SELECT COUNT(*) FROM information_schema.columns
            WHERE table_schema = DATABASE()
              AND LOWER(table_name)=LOWER(?)
              AND LOWER(column_name)=LOWER(?)";
    $st = $pdo->prepare($sql);
    $st->execute([$table, $column]);
    return (int)$st->fetchColumn() > 0;
  } catch (Throwable $e) { return false; }
}
/** escape % and _ for LIKE; keep backslashes consistent */
function like_escape(string $s): string {
  return strtr($s, ['\\'=>'\\\\','%'=>'\\%','_'=>'\\_']);
}

/* ---- table & schema ---- */
$USERS_TABLE_EXISTS = db_has_table($pdo, 'users');

$TBL         = 'users';
$COL_ID      = 'id';
$COL_NAME    = 'name';
$COL_EMAIL   = 'email';
$COL_ROLE    = 'role';
$COL_STATUS  = 'status';
$COL_CREATED = 'created_at';

$meId = (int)($_SESSION['user']['id'] ?? 0);

/* -------------------- filters -------------------- */
$qRaw    = trim((string)($_GET['q'] ?? ''));
$role    = strtolower(trim((string)($_GET['role'] ?? '')));
$status  = strtolower(trim((string)($_GET['status'] ?? '')));
$sort    = trim((string)($_GET['sort'] ?? 'created_desc'));
$perPage = max(5, min(100, (int)($_GET['pp'] ?? 10)));
$page    = max(1, (int)($_GET['page'] ?? 1));

/* -------------------- actions (PRG + JSON for reset/toggle) -------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = $_POST['_action'] ?? '';
  $wantsJson = isset($_POST['ajax']) && $_POST['ajax'] === '1';

  if (!check_csrf($_POST['_csrf'] ?? '')) {
    if ($wantsJson) {
      header('Content-Type: application/json'); echo json_encode(['ok'=>false,'error'=>'Invalid CSRF token']); exit;
    }
    $_SESSION['flash'] = ['type'=>'danger','msg'=>'Invalid CSRF token. Try again.'];
    redirect_here();
  }

  try {
    if ($action === 'toggle_status') {
      $id = (int)($_POST['id'] ?? 0);
      if ($id === $meId) throw new RuntimeException("You can't change your own status.");

      $cur = $pdo->prepare("SELECT `$COL_STATUS` FROM `$TBL` WHERE `$COL_ID`=?");
      $cur->execute([$id]);
      $c = $cur->fetchColumn();
      if ($c===false) throw new RuntimeException('User not found.');

      $currNorm = strtolower(trim((string)$c));
      $new = ($currNorm === 'active') ? 'inactive' : 'active';

      $u = $pdo->prepare("UPDATE `$TBL` SET `$COL_STATUS`=? WHERE `$COL_ID`=?");
      $u->execute([$new,$id]);

      $_SESSION['flash'] = ['type'=>'success','msg'=>"User #$id set to $new."];

      if ($wantsJson) {
        header('Content-Type: application/json');
        echo json_encode(['ok'=>true,'id'=>$id,'new'=>$new]);
        exit;
      }
      redirect_here(['status'=>$new,'role'=>'','q'=>'','page'=>1]);
    }

    if ($action === 'delete_user') {
      $id = (int)($_POST['id'] ?? 0);
      if ($id === $meId) throw new RuntimeException("You can't delete your own account.");
      if ($id === 1) throw new RuntimeException("Protected account cannot be deleted.");
      $d = $pdo->prepare("DELETE FROM `$TBL` WHERE `$COL_ID`=?");
      $d->execute([$id]);
      $_SESSION['flash'] = ['type'=>'success','msg'=>"User #$id deleted."];
      if ($wantsJson) { header('Content-Type: application/json'); echo json_encode(['ok'=>true]); exit; }
      redirect_here(['page'=>1]);
    }

    if ($action === 'reset_password') {
      $id = (int)($_POST['id'] ?? 0);
      $st = $pdo->prepare("SELECT `$COL_ROLE` FROM `$TBL` WHERE `$COL_ID`=?");
      $st->execute([$id]);
      $r = strtolower((string)$st->fetchColumn());
      if (!in_array($r, ['doctor','patient'], true)) {
        throw new RuntimeException('Password reset allowed only for Doctors and Patients.');
      }

      $temp = bin2hex(random_bytes(3)) . rand(10,99);
      $hash = password_hash($temp, PASSWORD_DEFAULT);
      $upd  = $pdo->prepare("UPDATE `$TBL` SET password_hash=? WHERE `$COL_ID`=?");
      $upd->execute([$hash, $id]);

      if ($wantsJson) {
        header('Content-Type: application/json');
        echo json_encode(['ok'=>true,'temp'=>$temp,'id'=>$id]);
        exit;
      }

      $_SESSION['flash'] = [
        'type'=>'success',
        'msg'=>"Temporary password for user #$id: <strong>$temp</strong> (ask them to change it after logging in)"
      ];
      redirect_here();
    }

  } catch (Throwable $e) {
    if ($wantsJson) { header('Content-Type: application/json'); echo json_encode(['ok'=>false,'error'=>$e->getMessage()]); exit; }
    $_SESSION['flash'] = ['type'=>'danger','msg'=>$e->getMessage()];
    redirect_here();
  }
}

/* -------------------- pick up flash -------------------- */
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

/* -------------------- discover actual name/email columns -------------------- */
$NAME_CANDIDATES  = ['name','full_name','first_name','last_name','username'];
$EMAIL_CANDIDATES = ['email','email_address'];
$NAME_COLS  = [];
$EMAIL_COLS = [];

foreach ($NAME_CANDIDATES as $c)  if (table_has_column($pdo, $TBL, $c))  $NAME_COLS[]  = $c;
foreach ($EMAIL_CANDIDATES as $c) if (table_has_column($pdo, $TBL, $c)) $EMAIL_COLS[] = $c;

/* -------------------- query building (UNIQUE params for LIKEs) -------------------- */
$where = [];
$args  = [];

if ($qRaw !== '') {
  $qTrim = trim($qRaw);
  $parts = [];

  if (ctype_digit($qTrim)) {
    $parts[]      = "`$COL_ID` = :qid";
    $args[':qid'] = (int)$qTrim;
  }

  $like = '%' . like_escape($qTrim) . '%';
  $i = 0;
  $colsToSearch = array_merge($NAME_COLS, $EMAIL_COLS);
  if ($colsToSearch) {
    foreach ($colsToSearch as $c) {
      $i++;
      $p = ":q$i";
      $parts[]  = "`$c` LIKE $p ESCAPE '\\\\'";
      $args[$p] = $like;
    }
  } else {
    $parts[]            = "`$COL_NAME`  LIKE :q_name  ESCAPE '\\\\'";
    $args[':q_name']    = $like;
    $parts[]            = "`$COL_EMAIL` LIKE :q_email ESCAPE '\\\\'";
    $args[':q_email']   = $like;
  }

  $where[] = '(' . implode(' OR ', $parts) . ')';
}

if ($role !== '' && in_array($role, ['admin','doctor','patient'], true)) {
  $where[] = "`$COL_ROLE` = :role";
  $args[':role'] = $role;
}
if ($status !== '' && in_array($status, ['active','inactive'], true)) {
  $where[] = "`$COL_STATUS` = :status";
  $args[':status'] = $status;
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

/* -------------------- sorting -------------------- */
$sortSql = match ($sort) {
  'created_asc' => "`$COL_CREATED` ASC",
  'name_az'     => "`$COL_NAME` ASC, `$COL_ID` ASC",
  'role_az'     => "`$COL_ROLE` ASC, `$COL_NAME` ASC",
  default       => "`$COL_CREATED` DESC",
};

/* -------------------- counts (chips) -------------------- */
$counts = ['total'=>0,'admin'=>0,'doctor'=>0,'patient'=>0,'active'=>0,'inactive'=>0];
try {
  $counts['total']   = (int)$pdo->query("SELECT COUNT(*) FROM `$TBL`")->fetchColumn();
  $counts['admin']   = (int)$pdo->query("SELECT COUNT(*) FROM `$TBL` WHERE `$COL_ROLE`='admin'")->fetchColumn();
  $counts['doctor']  = (int)$pdo->query("SELECT COUNT(*) FROM `$TBL` WHERE `$COL_ROLE`='doctor'")->fetchColumn();
  $counts['patient'] = (int)$pdo->query("SELECT COUNT(*) FROM `$TBL` WHERE `$COL_ROLE`='patient'")->fetchColumn();
  $counts['active']  = (int)$pdo->query("SELECT COUNT(*) FROM `$TBL` WHERE `$COL_STATUS`='active'")->fetchColumn();
  $counts['inactive']= (int)$pdo->query("SELECT COUNT(*) FROM `$TBL` WHERE `$COL_STATUS`='inactive'")->fetchColumn();
} catch (Throwable $e) {}

/* -------------------- total & page -------------------- */
$totalRows = 0;
try {
  $st = $pdo->prepare("SELECT COUNT(*) FROM `$TBL` $whereSql");
  foreach ($args as $k=>$v) {
    if ($k === ':qid') $st->bindValue($k, (int)$v, PDO::PARAM_INT);
    else               $st->bindValue($k, (string)$v, PDO::PARAM_STR);
  }
  $st->execute();
  $totalRows = (int)$st->fetchColumn();
} catch(Throwable $e){}

$pages  = max(1,(int)ceil($totalRows/$perPage));
$page   = min($page,$pages);
$offset = ($page-1)*$perPage;

/* -------------------- fetch users -------------------- */
$users = [];
try {
  $limit = (int)$perPage; $off=(int)$offset;
  $sql = "SELECT `$COL_ID` AS id,
                 " . (table_has_column($pdo,$TBL,$COL_NAME)  ? "`$COL_NAME` AS full_name" : "COALESCE(`full_name`, CONCAT_WS(' ', COALESCE(`first_name`,''), COALESCE(`last_name`,''))) AS full_name") . ",
                 " . (table_has_column($pdo,$TBL,$COL_EMAIL) ? "`$COL_EMAIL` AS email"   : "COALESCE(`email_address`,'') AS email") . ",
                 `$COL_ROLE` AS role, `$COL_STATUS` AS status, `$COL_CREATED` AS created_at
          FROM `$TBL`
          $whereSql
          ORDER BY $sortSql
          LIMIT $limit OFFSET $off";
  $st=$pdo->prepare($sql);
  foreach ($args as $k=>$v) {
    if ($k === ':qid') $st->bindValue($k, (int)$v, PDO::PARAM_INT);
    else               $st->bindValue($k, (string)$v, PDO::PARAM_STR);
  }
  $st->execute();
  $users = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch(Throwable $e){
  $users = [];
}

/* -------------------- page chrome -------------------- */
$pageTitle = 'Manage Users';
$HIDE_ADMIN_MENU_ITEM = true;
include __DIR__ . '/partials/header.php';
?>
<style>
  .chip{border-radius:999px;padding:.40rem .75rem;font-size:.82rem}
  .avatar{width:36px;height:36px;display:inline-flex;align-items:center;justify-content:center;border-radius:50%;font-weight:600;background:rgba(0,0,0,.08)}
  [data-bs-theme="dark"] .avatar{background:rgba(255,255,255,.08)}
  .toolbar .btn{border-radius:999px}
  .table>tbody>tr>td{vertical-align:middle}
  .btn-oval{border-radius:999px}
  .alert.auto-dismiss { transition: opacity .35s ease; }
  .alert.auto-dismiss.is-hiding { opacity: 0; }

  /* ===== New pretty button styles ===== */
  .btn-pill{border-radius:999px}
  .btn-icon{display:inline-flex;gap:.4rem;align-items:center}

  .btn-white{background:#fff;color:#111;border:1px solid rgba(0,0,0,.06);box-shadow:0 4px 14px rgba(0,0,0,.08)}
  .btn-white:hover{background:#f8f9fa;border-color:rgba(0,0,0,.12)}

  .btn-soft-secondary{background:rgba(108,117,125,.12);color:#495057;border:1px solid rgba(108,117,125,.2)}
  .btn-soft-secondary:hover{background:rgba(108,117,125,.18);color:#343a40;border-color:rgba(108,117,125,.3)}

  .btn-soft-success{background:rgba(25,135,84,.12);color:#198754;border:1px solid rgba(25,135,84,.2)}
  .btn-soft-success:hover{background:rgba(25,135,84,.18);color:#146c43;border-color:rgba(25,135,84,.3)}

  .btn-soft-warning{background:rgba(255,193,7,.15);color:#a07900;border:1px solid rgba(255,193,7,.25)}
  .btn-soft-warning:hover{background:rgba(255,193,7,.22);color:#7a5d00;border-color:rgba(255,193,7,.35)}

  .btn-soft-danger{background:rgba(220,53,69,.12);color:#dc3545;border:1px solid rgba(220,53,69,.2)}
  .btn-soft-danger:hover{background:rgba(220,53,69,.18);color:#bb2d3b;border-color:rgba(220,53,69,.3)}

  .actions-toolbar{display:flex;flex-wrap:wrap;gap:.5rem}

  /* Bigger Back button */
  .btn-back{
    padding:.62rem 1.1rem;
    font-size:.95rem;
    font-weight:600;
  }

  /* Confirm Delete modal polish */
  #confirmDeleteModal .modal-content{ border:0; border-radius:16px; box-shadow:0 18px 60px rgba(0,0,0,.15); }

  /* === Dark mode contrast fixes for action buttons ===
     The reset button uses .btn-soft-secondary. Make it pop on dark UI. */
  [data-bs-theme="dark"] .btn-soft-secondary{
    color:#fff !important;
    background:rgba(108,117,125,.42) !important;   /* stronger background */
    border-color:rgba(173,181,189,.55) !important;
  }
  [data-bs-theme="dark"] .btn-soft-secondary:hover{
    color:#fff !important;
    background:rgba(108,117,125,.60) !important;
    border-color:rgba(206,212,218,.70) !important;
  }
</style>

<div class="container my-4">
  <div class="d-flex justify-content-between align-items-center mb-3">
    <h1 class="h4 mb-0">Manage Users</h1>
    <div class="d-flex gap-2 toolbar">
      <!-- Back button - slightly bigger -->
      <button type="button" class="btn btn-white btn-pill btn-icon btn-back" onclick="history.back()">
        <i class="ri-arrow-go-back-line"></i><span>Back</span>
      </button>
      <a href="<?= h($BASE) ?>/admin-user-create.php" class="btn btn-primary btn-sm btn-pill btn-icon">
        <i class="ri-user-add-line"></i><span>Add User</span>
      </a>
    </div>
  </div>

  <?php if ($flash): ?>
    <div
      class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show auto-dismiss"
      role="alert"
      id="flash"
      data-autohide="3000"
    >
      <?= $flash['msg'] ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <script>
      (function () {
        const flash = document.getElementById('flash');
        if (!flash) return;
        const delay = parseInt(flash.getAttribute('data-autohide') || '3000', 10);
        window.setTimeout(() => {
          try { if (window.bootstrap && bootstrap.Alert) { bootstrap.Alert.getOrCreateInstance(flash).close(); return; } } catch (_) {}
          flash.classList.add('is-hiding');
          window.setTimeout(() => { flash?.parentNode?.removeChild(flash); }, 400);
        }, delay);
      })();
    </script>
  <?php endif; ?>

  <!-- Chips -->
  <div class="d-flex flex-wrap gap-2 mb-3">
    <a class="chip bg-secondary text-white text-decoration-none" href="?">Total: <?= (int)$counts['total'] ?></a>
    <a class="chip bg-info text-white text-decoration-none"     href="?<?= build_query(['q'=>'','role'=>'admin','status'=>'','page'=>1]) ?>">Admins: <?= (int)$counts['admin'] ?></a>
    <a class="chip bg-primary text-white text-decoration-none"  href="?<?= build_query(['q'=>'','role'=>'doctor','status'=>'','page'=>1]) ?>">Doctors: <?= (int)$counts['doctor'] ?></a>
    <a class="chip bg-success text-white text-decoration-none"  href="?<?= build_query(['q'=>'','role'=>'patient','status'=>'','page'=>1]) ?>">Patients: <?= (int)$counts['patient'] ?></a>
    <a class="chip bg-success-subtle text-success-emphasis text-decoration-none"
       href="?<?= build_query(['q'=>'','status'=>'active','role'=>'','page'=>1]) ?>">Active: <?= (int)$counts['active'] ?></a>
    <?php if ((int)$counts['inactive'] > 0): ?>
      <a class="chip bg-secondary-subtle text-secondary-emphasis text-decoration-none"
         href="?<?= build_query(['q'=>'','status'=>'inactive','role'=>'','page'=>1]) ?>">Inactive: <?= (int)$counts['inactive'] ?></a>
    <?php endif; ?>
  </div>

  <!-- Filters -->
  <form method="get" class="card mb-3" id="filters">
    <div class="card-body">
      <div class="row g-3">
        <div class="col-12 col-lg-4">
          <label class="form-label">Search</label>
          <input type="text" name="q" value="<?= h($qRaw) ?>" class="form-control" placeholder="Name, email, or ID">
        </div>
        <div class="col-6 col-lg-2">
          <label class="form-label">Role</label>
          <select name="role" class="form-select">
            <option value=""        <?= $role===''?'selected':'' ?>>All</option>
            <option value="admin"   <?= $role==='admin'?'selected':'' ?>>Admin</option>
            <option value="doctor"  <?= $role==='doctor'?'selected':'' ?>>Doctor</option>
            <option value="patient" <?= $role==='patient'?'selected':'' ?>>Patient</option>
          </select>
        </div>
        <div class="col-6 col-lg-2">
          <label class="form-label">Status</label>
          <select name="status" class="form-select">
            <option value=""         <?= $status===''?'selected':'' ?>>All</option>
            <option value="active"   <?= $status==='active'?'selected':'' ?>>Active</option>
            <?php if ((int)$counts['inactive'] > 0): ?>
              <option value="inactive" <?= $status==='inactive'?'selected':'' ?>>Inactive</option>
            <?php endif; ?>
          </select>
        </div>
        <div class="col-6 col-lg-2">
          <label class="form-label">Sort</label>
          <select name="sort" class="form-select">
            <option value="created_desc" <?= $sort==='created_desc'?'selected':'' ?>>Newest first</option>
            <option value="created_asc"  <?= $sort==='created_asc'?'selected':''  ?>>Oldest first</option>
            <option value="name_az"      <?= $sort==='name_az'?'selected':''      ?>>Name A–Z</option>
            <option value="role_az"      <?= $sort==='role_az'?'selected':''      ?>>Role</option>
          </select>
        </div>
        <div class="col-6 col-lg-2">
          <label class="form-label">Per page</label>
          <select name="pp" class="form-select">
            <?php foreach([10,15,25,50,100] as $opt): ?>
              <option value="<?= $opt ?>" <?= $perPage===$opt?'selected':'' ?>><?= $opt ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <input type="hidden" name="page" value="1">
        <div class="col-12 d-flex gap-2">
          <button class="btn btn-primary btn-pill btn-icon"><i class="ri-search-line"></i><span>Apply</span></button>
          <a class="btn btn-outline-secondary btn-pill btn-icon" href="<?= h($BASE) ?>/admin-manage-users.php">
            <i class="ri-filter-2-line"></i><span>Clear filters</span>
          </a>
        </div>
      </div>
    </div>
  </form>

  <!-- Table / Empty -->
  <div class="card">
    <div class="card-body p-0">
      <?php if (!$users): ?>
        <div class="text-center py-5">
          <div class="mb-2 fs-5">No users found.</div>
          <div class="text-muted mb-3">Try clearing filters or searching by a different term.</div>
          <a class="btn btn-outline-primary btn-pill btn-icon" href="<?= h($BASE) ?>/admin-manage-users.php">
            <i class="ri-filter-2-line"></i><span>Clear filters</span>
          </a>
        </div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-hover table-striped align-middle mb-0">
            <thead class="table-light">
              <tr>
                <th style="width:72px;">ID</th>
                <th>Name & Email</th>
                <th style="width:120px;">Role</th>
                <th style="width:120px;">Status</th>
                <th style="width:160px;">Created</th>
                <th style="width:300px;">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($users as $u): ?>
                <?php
                  $uid   = (int)$u['id'];
                  $name  = (string)$u['full_name'];
                  $email = (string)$u['email'];
                  $urole = strtolower(trim((string)$u['role']));
                  $ustat = strtolower(trim((string)($u['status'] ?? 'inactive')));
                  $initials=''; foreach(preg_split('/\s+/',trim($name)) as $p){ if($p!=='') $initials.=mb_strtoupper(mb_substr($p,0,1)); }
                  if($initials==='' && $email) $initials=strtoupper($email[0]);
                  $canDelete = ($uid !== $meId && $uid !== 1);
                  $roleBadge = $urole==='admin' ? 'text-bg-info' : ($urole==='doctor' ? 'text-bg-primary' : 'text-bg-success');
                  $canReset  = in_array($urole, ['doctor','patient'], true);
                ?>
                <tr>
                  <td class="text-muted">#<?= $uid ?></td>
                  <td>
                    <div class="d-flex align-items-center gap-2">
                      <div class="avatar"><?= h(mb_substr($initials,0,2)) ?></div>
                      <div>
                        <div class="fw-semibold"><?= h($name ?: '(no name)') ?></div>
                        <div class="text-muted small"><?= h($email) ?></div>
                      </div>
                    </div>
                  </td>
                  <td><span class="badge <?= $roleBadge ?>"><?= h(ucfirst($urole)) ?></span></td>
                  <td><span class="badge <?= $ustat==='active'?'text-bg-success':'text-bg-secondary' ?>"><?= h(ucfirst($ustat)) ?></span></td>
                  <td><?= h(date('M j, Y', strtotime((string)$u['created_at']))) ?></td>
                  <td>
                    <div class="actions-toolbar">
                      <?php if ($canReset): ?>
                        <!-- Reset password (AJAX) -->
                        <form method="post" class="d-inline js-reset-form" title="Reset password">
                          <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
                          <input type="hidden" name="_action" value="reset_password">
                          <input type="hidden" name="ajax" value="1">
                          <input type="hidden" name="id" value="<?= $uid ?>">
                          <button type="submit" class="btn btn-soft-secondary btn-sm btn-pill btn-icon">
                            <i class="ri-key-2-line"></i><span>Reset password</span>
                          </button>
                        </form>
                      <?php endif; ?>

                      <!-- Activate/Deactivate -->
                      <form method="post" class="d-inline js-toggle-form" title="<?= $ustat==='active' ? 'Deactivate' : 'Activate' ?>">
                        <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
                        <input type="hidden" name="_action" value="toggle_status">
                        <input type="hidden" name="id" value="<?= $uid ?>">
                        <button class="btn <?= $ustat==='active' ? 'btn-soft-warning' : 'btn-soft-success' ?> btn-sm btn-pill btn-icon"
                                <?= $uid===$meId?'disabled':'' ?>>
                          <?php if ($ustat==='active'): ?>
                            <i class="ri-pause-circle-line"></i><span>Deactivate</span>
                          <?php else: ?>
                            <i class="ri-play-circle-line"></i><span>Activate</span>
                          <?php endif; ?>
                        </button>
                      </form>

                      <!-- Delete (pretty confirm modal) -->
                      <form method="post"
                            class="d-inline js-delete-form"
                            data-user-id="<?= $uid ?>"
                            data-user-name="<?= h($name ?: '(no name)') ?>"
                            data-user-email="<?= h($email) ?>"
                            title="Delete user">
                        <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
                        <input type="hidden" name="_action" value="delete_user">
                        <input type="hidden" name="id" value="<?= $uid ?>">
                        <button class="btn btn-soft-danger btn-sm btn-pill btn-icon" <?= !$canDelete?'disabled':'' ?>>
                          <i class="ri-delete-bin-6-line"></i><span>Delete</span>
                        </button>
                      </form>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <div class="d-flex justify-content-between align-items-center p-3">
          <div class="text-muted small">
            Showing <?= ($totalRows===0?0:($offset+1)) ?>–<?= min($offset+$perPage, $totalRows) ?> of <?= $totalRows ?>
          </div>
          <?php $prev=max(1,$page-1); $next=min($pages,$page+1); ?>
          <nav>
            <ul class="pagination pagination-sm mb-0">
              <li class="page-item <?= $page<=1?'disabled':'' ?>"><a class="page-link" href="?<?= build_query(['page'=>1]) ?>">«</a></li>
              <li class="page-item <?= $page<=1?'disabled':'' ?>"><a class="page-link" href="?<?= build_query(['page'=>$prev]) ?>">‹</a></li>
              <?php $start=max(1,$page-2); $end=min($pages,$page+2); for($i=$start;$i<=$end;$i++): ?>
                <li class="page-item <?= $i===$page?'active':'' ?>"><a class="page-link" href="?<?= build_query(['page'=>$i]) ?>"><?= $i ?></a></li>
              <?php endfor; ?>
              <li class="page-item <?= $page>=$pages?'disabled':'' ?>"><a class="page-link" href="?<?= build_query(['page'=>$next]) ?>">›</a></li>
              <li class="page-item <?= $page>= $pages?'disabled':'' ?>"><a class="page-link" href="?<?= build_query(['page'=>$pages]) ?>">»</a></li>
            </ul>
          </nav>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- Password Reset Modal -->
<div class="modal fade" id="resetModal" tabindex="-1" aria-labelledby="resetModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-primary text-white">
        <h5 class="modal-title" id="resetModalLabel">Password Reset</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <p class="mb-1">The new temporary password is:</p>
        <div class="d-flex align-items-center justify-content-center gap-2">
          <code class="fw-bold fs-5 px-2" id="resetPasswordValue"></code>
          <button type="button" class="btn btn-sm btn-outline-secondary btn-pill btn-icon" id="copyPwBtn">
            <i class="ri-file-copy-line"></i><span>Copy</span>
          </button>
        </div>
        <p class="text-muted small mt-3 mb-0">Share securely with the user and ask them to change it after login.</p>
      </div>
    </div>
  </div>
</div>

<!-- Confirm Delete Modal -->
<div class="modal fade" id="confirmDeleteModal" tabindex="-1" aria-labelledby="confirmDeleteLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header border-0">
        <div class="d-flex align-items-center gap-2">
          <span class="rounded-circle d-inline-flex align-items-center justify-content-center"
                style="width:36px;height:36px;background:rgba(220,53,69,.12);">
            <i class="ri-alert-line" style="color:#dc3545;font-size:18px;"></i>
          </span>
          <h5 class="modal-title fw-semibold mb-0" id="confirmDeleteLabel">Delete this account?</h5>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body pt-0">
        <p class="mb-2">You’re about to permanently delete:</p>
        <div class="p-3 rounded-3 border bg-body-tertiary mb-2">
          <div class="fw-semibold" id="delUserName">—</div>
          <div class="text-muted small" id="delUserEmail">—</div>
        </div>
        <p class="text-muted small mb-0">
          This action cannot be undone. All associated data may be removed.
        </p>
      </div>

      <div class="modal-footer border-0">
        <button type="button" class="btn btn-light btn-pill" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-danger btn-pill" id="confirmDeleteBtn">
          <i class="ri-delete-bin-6-line me-1"></i>Delete account
        </button>
      </div>
    </div>
  </div>
</div>

<script>
  document.addEventListener('DOMContentLoaded', () => {
    // AJAX reset password -> show modal with returned password
    document.querySelectorAll('.js-reset-form').forEach(form => {
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(form);
        try {
          const res = await fetch(location.pathname + location.search, { method: 'POST', body: fd });
          const data = await res.json();
          if (data && data.ok) {
            document.getElementById('resetPasswordValue').textContent = data.temp;
            new bootstrap.Modal(document.getElementById('resetModal')).show();
          } else {
            alert(data && data.error ? data.error : 'Password reset failed.');
          }
        } catch (err) {
          alert('Network error while resetting password.');
        }
      });
    });

    // Toggle (activate/deactivate) with AJAX if JS is working
    document.querySelectorAll('.js-toggle-form').forEach(form => {
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(form);
        fd.append('ajax','1'); // only add when JS intercepts successfully

        try {
          const res = await fetch(location.pathname + location.search, { method: 'POST', body: fd });
          let data;
          try { data = await res.json(); } catch (_) { window.location.reload(); return; }

          if (data && data.ok && (data.new === 'active' || data.new === 'inactive')) {
            const qs = new URLSearchParams({ q:'', role:'', status:data.new, page:'1' });
            window.location.href = location.pathname + '?' + qs.toString();
          } else {
            window.location.reload();
          }
        } catch (err) {
          const ajaxField = form.querySelector('input[name="ajax"]');
          if (ajaxField) ajaxField.remove();
          form.submit();
        }
      });
    });

    // Ensure Apply resets to page 1 even if someone removes the hidden input
    document.getElementById('filters')?.addEventListener('submit', (e) => {
      let pageHidden = e.target.querySelector('input[name="page"]');
      if (!pageHidden) {
        pageHidden = document.createElement('input');
        pageHidden.type = 'hidden'; pageHidden.name = 'page';
        e.target.appendChild(pageHidden);
      }
      pageHidden.value = '1';
    });

    // Copy to clipboard for reset modal
    document.getElementById('copyPwBtn')?.addEventListener('click', async () => {
      const val = document.getElementById('resetPasswordValue').textContent.trim();
      if (!val) return;
      try { await navigator.clipboard.writeText(val); } catch (e) {}
    });

    /* ===== Pretty Delete Confirm ===== */
    const deleteModalEl = document.getElementById('confirmDeleteModal');
    const deleteModal   = new bootstrap.Modal(deleteModalEl);
    let pendingDeleteForm = null;

    function fillDeleteModal(form) {
      const name  = form.getAttribute('data-user-name')  || '(no name)';
      const email = form.getAttribute('data-user-email') || '';
      document.getElementById('delUserName').textContent  = name;
      document.getElementById('delUserEmail').textContent = email || '—';
    }

    document.querySelectorAll('.js-delete-form').forEach(form => {
      form.addEventListener('submit', (e) => {
        e.preventDefault();
        const btn = form.querySelector('button[disabled]');
        if (btn) return; // protected user / self
        pendingDeleteForm = form;
        fillDeleteModal(form);
        deleteModal.show();
      });
    });

    document.getElementById('confirmDeleteBtn')?.addEventListener('click', () => {
      if (!pendingDeleteForm) return;
      pendingDeleteForm.submit(); // normal POST with CSRF
      pendingDeleteForm = null;
      deleteModal.hide();
    });

    deleteModalEl.addEventListener('hidden.bs.modal', () => { pendingDeleteForm = null; });
  });
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
