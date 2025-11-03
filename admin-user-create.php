<?php
// admin-user-create.php — Admin creates users (Doctor / Patient)
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) session_start();

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/guards.php';
require_login();

// Only Admins allowed
$user = $_SESSION['user'] ?? [];
$role = (string)($user['role'] ?? 'Guest');
if (strcasecmp($role, 'Admin') !== 0) {
  $_SESSION['flash_error'] = 'Admins only.';
  header('Location: ' . ('/index.php'));
  exit;
}

/* ---------- BASE path for safe links ---------- */
$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
if ($BASE === '/') { $BASE = ''; }

/* ---------- CSRF setup ---------- */
if (empty($_SESSION['csrf']) && empty($_SESSION['csrf_token'])) {
  $_SESSION['csrf'] = $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
} elseif (!empty($_SESSION['csrf']) && empty($_SESSION['csrf_token'])) {
  $_SESSION['csrf_token'] = $_SESSION['csrf'];
} elseif (empty($_SESSION['csrf']) && !empty($_SESSION['csrf_token'])) {
  $_SESSION['csrf'] = $_SESSION['csrf_token'];
}
$csrf = $_SESSION['csrf'];

/* ---------- Helpers ---------- */
function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function val($arr, $k, $d=''){ return isset($arr[$k]) ? trim((string)$arr[$k]) : $d; }

$errors = [];
$success = false;

// Form values
$name  = '';
$email = '';
$phone = '';
$urole = 'Doctor'; // default
$notes = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  // CSRF check
  if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
    $errors[] = 'Invalid CSRF token.';
  } else {
    $name  = val($_POST, 'name');
    $email = strtolower(val($_POST, 'email'));
    $phone = val($_POST, 'phone');
    $urole = val($_POST, 'role', 'Doctor');
    $notes = val($_POST, 'notes');
    $pass1 = (string)($_POST['password'] ?? '');
    $pass2 = (string)($_POST['password2'] ?? '');

    // Validation
    if ($name === '')   $errors[] = 'Name is required.';
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Valid email is required.';
    if (!in_array($urole, ['Doctor','Patient'], true)) $errors[] = 'Role must be Doctor or Patient.';
    if ($pass1 === '' || strlen($pass1) < 8) $errors[] = 'Password must be at least 8 characters.';
    if ($pass1 !== $pass2) $errors[] = 'Passwords do not match.';

    if (!$errors) {
      try {
        // Unique email?
        $st = $pdo->prepare("SELECT id FROM users WHERE email = :e LIMIT 1");
        $st->execute([':e'=>$email]);
        if ($st->fetchColumn()) {
          $errors[] = 'Email already exists.';
        } else {
          // Create user
          $hash = password_hash($pass1, PASSWORD_DEFAULT);
          $ins = $pdo->prepare("
            INSERT INTO users (name, email, password_hash, role, created_at)
            VALUES (:n, :e, :ph, :r, NOW())
          ");
          $ins->execute([
            ':n'  => $name,
            ':e'  => $email,
            ':ph' => $hash,
            ':r'  => $urole,
          ]);
          $newUserId = (int)$pdo->lastInsertId();

          // If role = Patient, optionally create record in patients
          if ($urole === 'Patient') {
            try {
              $first = $name; $last = '';
              if (strpos($name, ' ') !== false) {
                [$first, $last] = array_pad(explode(' ', $name, 2), 2, '');
              }
              $pin = $pdo->prepare("
                INSERT INTO patients (user_id, first_name, last_name, email, phone, created_at)
                VALUES (:uid, :fn, :ln, :em, :ph, NOW())
              ");
              $pin->execute([
                ':uid' => $newUserId,
                ':fn'  => $first,
                ':ln'  => $last,
                ':em'  => $email,
                ':ph'  => $phone ?: null,
              ]);
            } catch (Throwable $ignore) {}
          }

          // Redirect to dashboard with unified flash message
          $_SESSION['flash'] = [
            'type' => 'success',
            'msg'  => "User <strong>".h($name)."</strong> (".h($urole).") created successfully."
          ];
          header('Location: ' . $BASE . '/admin-dashboard.php');
          exit;
        }
      } catch (Throwable $e) {
        error_log('admin-user-create: '.$e->getMessage());
        $errors[] = 'Server error creating user.';
      }
    }
  }
}

$pageTitle = 'Admin · Create User';
include __DIR__ . '/partials/header.php';
?>
<style>
/* ---------- Light & Dark mode variables (auto) ---------- */
:root,
[data-bs-theme="light"]{
  --bg-0:#f8fafc;
  --bg-1:#ffffff;
  --bg-2:#f1f5f9;
  --border:#d0d5dd;
  --muted:#6b7280;
  --text:#111827;
  --input-bg:#ffffff;
  --input-text:#111827;
  --input-placeholder:#9ca3af;
  --focus:#2563eb;
  --primary:#2563eb;
  --primary-hover:#1d4ed8;
}
[data-bs-theme="dark"]{
  --bg-0:#0f1418;
  --bg-1:#121a21;
  --bg-2:#16202a;
  --border:#26313b;
  --muted:#9aa4af;
  --text:#e6edf3;
  --input-bg:#1a2430;
  --input-text:#e6edf3;
  --input-placeholder:#7d8894;
  --focus:#3b82f6;
  --primary:#2563eb;
  --primary-hover:#1d4ed8;
}

/* ---------- Layout ---------- */
body{
  background:var(--bg-0);
  color:var(--text);
  transition:background-color .3s ease,color .3s ease;
}
.page-wrap { margin: 1.25rem auto; }
@media (min-width: 576px)  { .page-wrap{ max-width: 720px; } }
@media (min-width: 992px)  { .page-wrap{ max-width: 960px; } }
@media (min-width: 1200px) { .page-wrap{ max-width: 1100px; } }

/* ---------- Top header bar (theme-aware) ---------- */
.topbar {
  background: var(--bg-1);
  border: 1px solid var(--border);
  border-radius: 16px;
  padding: .85rem 1.1rem;
  display: flex; align-items: center; justify-content: space-between;
  box-shadow: 0 6px 18px rgba(0,0,0,.08);
  margin-bottom: .75rem;
  transition: background-color .3s ease, border-color .3s ease, box-shadow .3s ease;
}
.title-wrap { display:flex; align-items:center; gap:.6rem; }
.title-wrap i { font-size: 1.15rem; color: var(--text); }
.page-title { font-size: 1.05rem; font-weight: 700; color: var(--text); margin: 0; }
.page-subtitle { color: var(--muted); font-size: .9rem; margin: .3rem 0 1rem; }

/* Stronger depth in dark mode */
[data-bs-theme="dark"] .topbar { box-shadow: 0 10px 28px rgba(0,0,0,.35); }

/* ---------- Card & Form ---------- */
.card{
  background:var(--bg-1);
  border:1px solid var(--border);
  box-shadow: 0 4px 20px rgba(0,0,0,.12);
  border-radius:1.25rem;
  transition: background-color .3s ease, border-color .3s ease, box-shadow .3s ease;
}
[data-bs-theme="dark"] .card{ box-shadow: 0 14px 34px rgba(0,0,0,.45); }

label.form-label{ color:var(--muted); font-weight:600; }

.form-control,
.form-select,
textarea.form-control{
  background:var(--input-bg);
  color:var(--input-text);
  border:1px solid var(--border);
  border-radius:.9rem;
  padding:.85rem 1rem;
  transition: background-color .3s ease, border-color .3s ease, color .3s ease;
}
.form-control::placeholder{ color:var(--input-placeholder); }

.form-control:focus,
.form-select:focus,
textarea.form-control:focus{
  background:var(--input-bg);
  color:var(--input-text);
  border-color:var(--focus);
  box-shadow:0 0 0 .2rem rgba(37,99,235,.28);
}

/* Select caret visible in dark */
.form-select{
  background-image:
    var(--bs-form-select-bg-img),
    linear-gradient(to bottom, transparent, transparent);
  background-repeat:no-repeat;
  background-position:right .9rem center, 0 0;
  background-size:16px 12px, 100% 100%;
}
[data-bs-theme="dark"] .form-select{
  background-image:
    url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" width="16" height="12" viewBox="0 0 16 12" fill="none"><path d="M2 4l6 6 6-6" stroke="%23e6edf3" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>'),
    linear-gradient(to bottom, transparent, transparent);
}

/* Chrome autofill fix in dark */
@supports (-webkit-appearance: none) {
  [data-bs-theme="dark"] input.form-control:-webkit-autofill,
  [data-bs-theme="dark"] textarea.form-control:-webkit-autofill,
  [data-bs-theme="dark"] select.form-select:-webkit-autofill{
    -webkit-text-fill-color: var(--input-text);
    -webkit-box-shadow: 0 0 0 1000px var(--input-bg) inset;
    transition: background-color 9999s ease-in-out 0s;
  }
}

/* ---------- Buttons ---------- */
.btn-primary{
  background:var(--primary);
  border-color:var(--primary);
  border-radius:.9rem;
  font-weight:600;
  transition: background-color .2s ease, border-color .2s ease;
}
.btn-primary:hover{ background:var(--primary-hover); border-color:var(--primary-hover); }

.btn-back{
  background:var(--bg-2);
  color:var(--text);
  border:1px solid var(--border);
  border-radius:999px;
  transition: background-color .2s ease, border-color .2s ease;
}
.btn-back:hover{ background:var(--bg-1); border-color:var(--focus); }

.btn-outline-secondary{ border-radius:999px; }
</style>

<div class="container-fluid page-wrap">
  <div class="topbar">
    <div class="title-wrap">
      <i class="ri-user-settings-line"></i>
      <span class="page-title">Create User</span>
    </div>
    <a href="<?= h($BASE) ?>/admin-dashboard.php" class="btn-back">
      <i class="ri-arrow-go-back-line"></i> Back
    </a>
  </div>
  <p class="page-subtitle">Add a new doctor or patient account</p>

  <div class="card border-0 rounded-4">
    <div class="card-body">
      <?php if ($errors): ?>
        <div class="alert alert-danger rounded-3">
          <ul class="mb-0"><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
        </div>
      <?php endif; ?>

      <form method="post" autocomplete="off" novalidate>
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">

        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label">Full Name</label>
            <input type="text" name="name" class="form-control" placeholder="Full name (e.g., Jane Doe)" value="<?= h($name) ?>" required autofocus>
          </div>
          <div class="col-md-6">
            <label class="form-label">Email</label>
            <input type="email" name="email" class="form-control" placeholder="name@example.com" value="<?= h($email) ?>" required autocomplete="email">
          </div>

          <div class="col-md-6">
            <label class="form-label">Role</label>
            <select name="role" class="form-select" required>
              <option value="Doctor" <?= $urole==='Doctor'?'selected':'' ?>>Doctor</option>
              <option value="Patient" <?= $urole==='Patient'?'selected':'' ?>>Patient</option>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label">Phone (optional)</label>
            <input type="text" name="phone" class="form-control" placeholder="Phone number" value="<?= h($phone) ?>" autocomplete="tel">
          </div>

          <div class="col-md-6">
            <label class="form-label">Password</label>
            <input type="password" name="password" class="form-control" placeholder="At least 8 characters" minlength="8" required autocomplete="new-password">
          </div>
          <div class="col-md-6">
            <label class="form-label">Confirm Password</label>
            <input type="password" name="password2" class="form-control" placeholder="Repeat password" minlength="8" required autocomplete="new-password">
          </div>

          <div class="col-12">
            <label class="form-label">Notes (optional)</label>
            <textarea name="notes" class="form-control" rows="2" placeholder="Notes about this user (optional)"><?= h($notes) ?></textarea>
          </div>
        </div>

        <div class="mt-3 d-flex gap-2">
          <button type="submit" class="btn btn-primary px-4">
            <i class="ri-check-line me-1"></i>Create User
          </button>
          <a class="btn btn-outline-secondary px-4" href="<?= h($BASE) ?>/admin-dashboard.php">
            <i class="ri-close-line me-1"></i>Cancel
          </a>
        </div>
      </form>
    </div>
  </div>
</div>

<?php include __DIR__ . '/partials/footer.php'; ?>
