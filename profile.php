<?php
// profile.php — view/update account + avatar (PRG-safe: handle POST before output)
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) { session_start(); }
require __DIR__ . '/config.php';
require __DIR__ . '/guards.php'; // optional if you use it
if (function_exists('require_login')) { require_login(); }

// Compute $BASE without relying on header.php (needed for redirects before output)
$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
if ($BASE === '/') { $BASE = ''; }

// Role-aware home for fallbacks (Back button, etc.)
function home_path_for_role(string $role, string $BASE): string {
  switch ($role) {
    case 'Admin':  return ($BASE ? $BASE : '') . '/admin-dashboard.php';
    case 'Doctor': return ($BASE ? $BASE : '') . '/doctor-dashboard.php';
    default:       return ($BASE ? $BASE : '') . '/index.php';
  }
}

// URLs we’ll use for PRG redirects
$PROFILE_URL = ($BASE ? $BASE : '') . '/profile.php';

// Auth check
$user = $_SESSION['user'] ?? null;
if (!$user) {
  $_SESSION['flash_error'] = 'Please sign in first.';
  header('Location: login.php');
  exit;
}
$HOME_URL = home_path_for_role($user['role'] ?? 'Patient', $BASE);

// CSRF token
if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf'];

$errors = [];

// Helpers
function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function refresh_session_user(PDO $pdo, int $id): void {
  $stmt = $pdo->prepare("SELECT id, name, email, role, avatar FROM users WHERE id = :id");
  $stmt->execute([':id' => $id]);
  if ($row = $stmt->fetch()) {
    $_SESSION['user'] = [
      'id'     => (int)$row['id'],
      'name'   => $row['name'],
      'email'  => $row['email'],
      'role'   => $row['role'],
      'avatar' => $row['avatar'] ?? null,
    ];
  }
}

/* ============================================================
   HANDLE POST (upload/delete/update) BEFORE ANY OUTPUT
   ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  // CSRF check
  if (empty($_POST['csrf']) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
    $_SESSION['flash_error'] = 'Invalid request. Please try again.';
    header('Location: ' . $PROFILE_URL);
    exit;
  }

  $action = $_POST['action'] ?? '';

  // Update profile info
  if ($action === 'update_info') {
    $name  = trim($_POST['name'] ?? '');

    if ($name === '') { $errors['name']  = 'Name is required.'; }

    // Password change (optional)
    $cur_pass = $_POST['current_password'] ?? '';
    $new_pass = $_POST['new_password'] ?? '';
    $new_conf = $_POST['confirm_password'] ?? '';
    $change_pw = ($new_pass !== '' || $new_conf !== '');

    if ($change_pw) {
      if (strlen($new_pass) < 8) { $errors['new_password'] = 'New password must be at least 8 characters.'; }
      if ($new_pass !== $new_conf) { $errors['confirm_password'] = 'Passwords do not match.'; }
      // Verify current password
      $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = :id");
      $stmt->execute([':id' => (int)$user['id']]);
      $row = $stmt->fetch();
      if (!$row || !password_verify($cur_pass, $row['password_hash'])) {
        $errors['current_password'] = 'Current password is incorrect.';
      }
    }

    if (!$errors) {
      try {
        if ($change_pw) {
          $stmt = $pdo->prepare("UPDATE users SET name=:n, password_hash=:ph WHERE id=:id");
          $stmt->execute([
            ':n'  => $name,
            ':ph' => password_hash($new_pass, PASSWORD_DEFAULT),
            ':id' => (int)$user['id'],
          ]);
        } else {
          $stmt = $pdo->prepare("UPDATE users SET name=:n WHERE id=:id");
          $stmt->execute([':n' => $name, ':id' => (int)$user['id']]);
        }
        refresh_session_user($pdo, (int)$user['id']);
        $_SESSION['flash_success'] = 'Profile updated successfully.';
        header('Location: ' . $PROFILE_URL); // PRG redirect to profile (not index.php)
        exit;
      } catch (Throwable $e) {
        error_log('Profile update failed: '.$e->getMessage());
        $_SESSION['flash_error'] = 'Could not update profile. Please try again.';
        header('Location: ' . $PROFILE_URL);
        exit;
      }
    }
    // If there are $errors, fall through to render form with errors (no redirect, no output yet)
  }

  // Upload/replace avatar
  if ($action === 'upload_avatar') {
    if (!isset($_FILES['avatar']) || $_FILES['avatar']['error'] === UPLOAD_ERR_NO_FILE) {
      $_SESSION['flash_error'] = 'Please select an image file.';
      header('Location: ' . $PROFILE_URL);
      exit;
    }
    if ($_FILES['avatar']['error'] !== UPLOAD_ERR_OK) {
      $_SESSION['flash_error'] = 'Upload failed. Please try again.';
      header('Location: ' . $PROFILE_URL);
      exit;
    }

    $tmp  = $_FILES['avatar']['tmp_name'];
    $size = (int)$_FILES['avatar']['size'];

    if ($size > 2 * 1024 * 1024) {
      $_SESSION['flash_error'] = 'Image must be 2 MB or smaller.';
      header('Location: ' . $PROFILE_URL);
      exit;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($tmp) ?: '';
    $allowed = ['image/jpeg'=>'.jpg','image/png'=>'.png','image/webp'=>'.webp'];
    if (!isset($allowed[$mime])) {
      $_SESSION['flash_error'] = 'Only JPG, PNG, or WEBP images are allowed.';
      header('Location: ' . $PROFILE_URL);
      exit;
    }

    $ext    = $allowed[$mime];
    $dirRel = 'uploads/avatars';
    $dirAbs = __DIR__ . '/' . $dirRel;
    if (!is_dir($dirAbs)) { mkdir($dirAbs, 0775, true); }

    $filename = 'u' . (int)$user['id'] . '_' . time() . $ext;
    $absPath  = $dirAbs . '/' . $filename;
    $relPath  = $dirRel . '/' . $filename;

    if (!is_uploaded_file($tmp) || !move_uploaded_file($tmp, $absPath)) {
      $_SESSION['flash_error'] = 'Could not save the file.';
      header('Location: ' . $PROFILE_URL);
      exit;
    }

    // Delete old avatar if exists
    if (!empty($user['avatar'])) {
      $oldAbs = __DIR__ . '/' . $user['avatar'];
      if (is_file($oldAbs)) { @unlink($oldAbs); }
    }

    $stmt = $pdo->prepare("UPDATE users SET avatar = :a WHERE id = :id");
    $stmt->execute([':a' => $relPath, ':id' => (int)$user['id']]);
    refresh_session_user($pdo, (int)$user['id']);

    $_SESSION['flash_success'] = 'Profile photo updated.';
    header('Location: ' . $PROFILE_URL);
    exit;
  }

  // Delete avatar
  if ($action === 'delete_avatar') {
    try {
      if (!empty($user['avatar'])) {
        $oldAbs = __DIR__ . '/' . $user['avatar'];
        if (is_file($oldAbs)) { @unlink($oldAbs); }
      }
      $stmt = $pdo->prepare("UPDATE users SET avatar = NULL WHERE id = :id");
      $stmt->execute([':id' => (int)$user['id']]);
      refresh_session_user($pdo, (int)$user['id']);
      $_SESSION['flash_success'] = 'Profile photo removed.';
      header('Location: ' . $PROFILE_URL);
      exit;
    } catch (Throwable $e) {
      error_log('Avatar delete failed: '.$e->getMessage());
      $_SESSION['flash_error'] = 'Could not remove photo. Please try again.';
      header('Location: ' . $PROFILE_URL);
      exit;
    }
  }
}

// Pull fresh user for rendering (show validation errors if any)
$user = $_SESSION['user'] ?? $user;

/* =========================
   RENDER PAGE (now safe)
   ========================= */
$pageTitle = 'My Profile';
include __DIR__ . '/partials/header.php';
?>

<?php
  // ---------- Safe Back URL ----------
  $ref      = $_SERVER['HTTP_REFERER'] ?? '';
  $refPath  = $ref ? parse_url($ref, PHP_URL_PATH) : '';
  $refBase  = $refPath ? basename($refPath) : '';
  $disallowed = ['profile.php','patients-create.php','patients_create.php','patients-new.php'];
  $backUrl  = ($ref && !in_array($refBase, $disallowed, true)) ? $ref : $HOME_URL;
?>

<div class="container" style="max-width: 1100px;">
  <div class="card shadow-lg border-0 rounded-4 overflow-hidden">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h2 class="fw-semibold mb-0">
        <i class="ri-user-settings-line me-2"></i> My Profile
      </h2>
      <a href="<?= htmlspecialchars($backUrl) ?>"
         class="btn btn-outline-secondary btn-back d-inline-flex align-items-center gap-2 rounded-3 px-3 py-2">
        <i class="ri-arrow-go-back-line"></i><span>Back</span>
      </a>
    </div>

    <div class="card-body p-4">
      <!-- Flash messages -->
      <?php if (!empty($_SESSION['flash_success']) || !empty($_SESSION['flash_error'])): ?>
        <div id="flash-messages">
          <?php if (!empty($_SESSION['flash_success'])): ?>
            <div class="alert alert-success auto-dismiss alert-dismissible fade show mt-1" role="alert" data-timeout="3000">
              <?= e($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?>
              <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
          <?php endif; ?>
          <?php if (!empty($_SESSION['flash_error'])): ?>
            <div class="alert alert-danger auto-dismiss alert-dismissible fade show mt-1" role="alert" data-timeout="4000">
              <?= e($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?>
              <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <div class="row g-4 mt-1">
        <!-- Avatar card -->
        <div class="col-md-4">
          <div class="card h-100 shadow-sm">
            <div class="card-body text-center">
              <h5 class="card-title mb-3">Profile Photo</h5>
              <div class="mb-3">
                <?php if (!empty($user['avatar'])): ?>
                  <img src="<?= e($user['avatar']) ?>" alt="Avatar" class="rounded-circle border"
                       style="width: 140px; height: 140px; object-fit: cover;">
                <?php else: ?>
                  <div class="rounded-circle bg-light d-inline-flex align-items-center justify-content-center border"
                       style="width: 140px; height: 140px; font-size: 48px; color:#888;">
                    <i class="ri-user-line"></i>
                  </div>
                <?php endif; ?>
              </div>

              <form method="post" action="<?= e($PROFILE_URL) ?>" enctype="multipart/form-data" class="d-grid gap-2">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="upload_avatar">
                <input class="form-control" type="file" name="avatar" accept=".jpg,.jpeg,.png,.webp" required>
                <?php if (!empty($errors['avatar'])): ?>
                  <div class="text-danger small mt-1"><?= e($errors['avatar']) ?></div>
                <?php endif; ?>
                <button class="btn btn-primary mt-2" type="submit">
                  <i class="ri-upload-2-line me-1"></i> Upload Photo
                </button>
              </form>

              <?php if (!empty($user['avatar'])): ?>
                <form method="post" action="<?= e($PROFILE_URL) ?>" class="mt-3">
                  <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                  <input type="hidden" name="action" value="delete_avatar">
                  <button class="btn btn-outline-danger" type="submit">
                    <i class="ri-delete-bin-6-line me-1"></i> Remove Photo
                  </button>
                </form>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <!-- Info card -->
        <div class="col-md-8">
          <div class="card h-100 shadow-sm">
            <div class="card-body">
              <h5 class="card-title mb-3">Account Details</h5>

              <form method="post" action="<?= e($PROFILE_URL) ?>" novalidate>
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="update_info">

                <div class="row g-3">
                  <div class="col-md-6">
                    <label class="form-label">Full Name</label>
                    <input type="text" name="name" class="form-control <?= isset($errors['name'])?'is-invalid':'' ?>"
                           value="<?= e($_POST['name'] ?? $user['name']) ?>" required>
                    <div class="invalid-feedback"><?= e($errors['name'] ?? 'Required.') ?></div>
                  </div>

                  <div class="col-md-6">
                    <label class="form-label mb-1">Email</label>
                    <input type="text" readonly class="form-control-plaintext text-body-secondary ps-2"
                           value="<?= e($user['email']) ?>">
                    <div class="form-text">This email is tied to your account and cannot be changed.</div>
                  </div>

                  <div class="col-md-12">
                    <hr class="my-2">
                    <div class="d-flex align-items-center gap-2 mb-2">
                      <i class="ri-lock-2-line"></i><strong>Change Password</strong>
                    </div>
                  </div>

                  <div class="col-md-4">
                    <label class="form-label">Current Password</label>
                    <input type="password" name="current_password"
                           class="form-control <?= isset($errors['current_password'])?'is-invalid':'' ?>"
                           placeholder="••••••••">
                    <div class="invalid-feedback"><?= e($errors['current_password'] ?? '') ?></div>
                  </div>

                  <div class="col-md-4">
                    <label class="form-label">New Password</label>
                    <input type="password" name="new_password"
                           class="form-control <?= isset($errors['new_password'])?'is-invalid':'' ?>"
                           placeholder="Min. 8 chars">
                    <div class="invalid-feedback"><?= e($errors['new_password'] ?? '') ?></div>
                  </div>

                  <div class="col-md-4">
                    <label class="form-label">Confirm New Password</label>
                    <input type="password" name="confirm_password"
                           class="form-control <?= isset($errors['confirm_password'])?'is-invalid':'' ?>"
                           placeholder="Repeat new password">
                    <div class="invalid-feedback"><?= e($errors['confirm_password'] ?? '') ?></div>
                  </div>
                </div>

                <div class="mt-4 text-end">
                  <button class="btn btn-primary px-4" type="submit">
                    <i class="ri-save-3-fill me-1"></i> Save Changes
                  </button>
                </div>
              </form>

            </div>
          </div>
        </div>
      </div> <!-- /row -->
    </div> <!-- /card-body -->
  </div> <!-- /card -->
</div> <!-- /container -->

<!-- Auto-hide ONLY flash alerts inside #flash-messages -->
<script>
  document.addEventListener("DOMContentLoaded", function () {
    const container = document.getElementById('flash-messages');
    if (!container) return;
    container.querySelectorAll('.alert.auto-dismiss').forEach(function (el) {
      const timeout = parseInt(el.getAttribute('data-timeout') || '3000', 10);
      setTimeout(function () {
        try { bootstrap.Alert.getOrCreateInstance(el).close(); }
        catch { el.classList.remove('show'); el.classList.add('fade'); setTimeout(() => el.remove(), 300); }
      }, timeout);
    });
  });
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
