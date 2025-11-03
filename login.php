<?php
// login.php — backend (DB) login, no role dropdown
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// If already signed in, bounce to home
if (!empty($_SESSION['user'])) {
  header('Location: index.php');
  exit;
}

// CSRF
if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

$pageTitle = 'Sign in';
include __DIR__.'/partials/header.php';
?>
<div class="container" style="max-width: 520px;">
  <?php if (!empty($_SESSION['flash_error'])): ?>
    <div class="alert alert-danger">
      <?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?>
    </div>
  <?php endif; ?>

  <div class="card shadow-sm border-0">
    <div class="card-body p-4">
      <h1 class="h4 mb-3">Sign in</h1>

      <form action="auth.php" method="post" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">

        <div class="mb-3">
          <label class="form-label">Email</label>
          <input type="email" name="email" class="form-control" placeholder="you@example.com" required>
        </div>

        <div class="mb-3">
          <label class="form-label">Password</label>
          <input type="password" name="password" class="form-control" placeholder="••••••••" required>
        </div>

        <button class="btn btn-primary w-100">Sign in</button>

        <div class="mt-3 small text-muted">
          Demo accounts:<br>
          admin@clinicapp.local / <code>admin123</code> (Admin) &nbsp;•&nbsp;
          doctor@clinicapp.local / <code>doctor123</code> (Doctor) &nbsp;•&nbsp;
          patient@clinicapp.local / <code>patient123</code> (Patient)
        </div>
      </form>
    </div>
  </div>
</div>
<?php include __DIR__.'/partials/footer.php'; ?>
