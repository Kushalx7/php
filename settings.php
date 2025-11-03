<?php
// settings.php — user preferences and account options
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) { session_start(); }
require __DIR__ . '/config.php';
require __DIR__ . '/guards.php';

if (function_exists('require_login')) { require_login(); }

$user = $_SESSION['user'] ?? null;
$pageTitle = 'Settings';

// Generate CSRF token
if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf'];

include __DIR__ . '/partials/header.php';
?>

<?php
  // ---------- Safe Back URL (mirror profile.php behavior) ----------
  $dashboard  = isset($BASE) ? $BASE . '/index.php' : 'index.php';
  $ref        = $_SERVER['HTTP_REFERER'] ?? '';
  $refPath    = $ref ? parse_url($ref, PHP_URL_PATH) : '';
  $refBase    = $refPath ? basename($refPath) : '';
  $disallowed = ['settings.php','profile.php','patients-create.php','patients_create.php','patients-new.php'];
  $backUrl    = ($ref && !in_array($refBase, $disallowed, true)) ? $ref : $dashboard;
  // -----------------------------------------------------------------
?>

<div class="container" style="max-width: 1100px;">
  <div class="card shadow-lg border-0 rounded-4 overflow-hidden">
    <!-- Header styled like profile.php (no blue bar) -->
    <div class="card-header d-flex justify-content-between align-items-center">
      <h2 class="fw-semibold mb-0">
        <i class="ri-settings-3-line me-2"></i> Account Settings
      </h2>

      <!-- Back Button (same classes as profile.php) -->
      <a href="<?= htmlspecialchars($backUrl) ?>"
         class="btn btn-outline-secondary btn-back d-inline-flex align-items-center gap-2 rounded-3 px-3 py-2">
        <i class="ri-arrow-go-back-line"></i>
        <span>Back</span>
      </a>
    </div>

    <div class="card-body p-4">
      <p class="text-muted mb-4">Customize your account preferences below.</p>

      <!-- Theme toggle -->
      <div class="mb-4">
        <h5><i class="ri-moon-line me-2"></i> Theme</h5>
        <p class="text-muted small">Switch between Light and Dark mode.</p>
        <button id="toggleTheme" class="btn btn-outline-primary">
          Toggle Dark / Light
        </button>
      </div>

      <hr>

      <!-- Notification preferences -->
      <div class="mb-4">
        <h5><i class="ri-notification-3-line me-2"></i> Notifications</h5>
        <form method="post" action="save-settings.php">
          <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="email_notifications" id="emailNotif" checked>
            <label class="form-check-label" for="emailNotif">Email me about new appointments</label>
          </div>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="lab_notifications" id="labNotif">
            <label class="form-check-label" for="labNotif">Notify me when lab results are ready</label>
          </div>
          <button class="btn btn-primary mt-3" type="submit">Save Preferences</button>
        </form>
      </div>

      <hr>

      <!-- Security -->
      <div class="mb-4">
        <h5><i class="ri-lock-line me-2"></i> Security</h5>
        <p class="text-muted small mb-2">Want to change your password or update your info?</p>
        <a href="<?= htmlspecialchars($BASE) ?>/profile.php" class="btn btn-outline-secondary">
          <i class="ri-user-settings-line me-1"></i> Go to Profile Settings
        </a>
      </div>
    </div>
  </div>
</div>

<script>
document.getElementById('toggleTheme')?.addEventListener('click', function() {
  const html = document.documentElement;
  const newTheme = html.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
  html.setAttribute('data-bs-theme', newTheme);
  localStorage.setItem('theme', newTheme);
});
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
