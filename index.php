<?php
// index.php — role-aware home (routes Doctors/Admins away, renders patient UI otherwise)
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// Base path for safe redirects
$BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
if ($BASE === '/') { $BASE = ''; }

// Prefer role from user object if available (set by auth.php)
$user     = $_SESSION['user'] ?? [];
$role     = $user['role'] ?? ($_SESSION['role'] ?? 'Guest');
$isAuthed = !empty($user);

// If authenticated and NOT a patient, route to the correct dashboard first
$roleLc = strtolower((string)$role);
if ($isAuthed) {
  if ($roleLc === 'doctor') {
    header('Location: ' . $BASE . '/doctor-dashboard.php'); exit;
  } elseif ($roleLc === 'admin') {
    header('Location: ' . $BASE . '/admin-dashboard.php'); exit;
  }
  // Patient (or anything else) continues below.
}

require_once __DIR__ . '/config.php'; // keep if you rely on header/footer helpers

// Friendly display name: name → email → role → Guest
$displayName = trim((string)($user['name'] ?? ''));
if ($displayName === '') {
  $displayName = $user['email'] ?? $role ?? 'Guest';
}

$pageTitle = 'Dashboard';
include __DIR__.'/partials/header.php';
?>

<!-- Flash messages (success & error) -->
<?php if (!empty($_SESSION['flash_success']) || !empty($_SESSION['flash_error'])): ?>
  <div id="flash-messages" class="container" style="max-width: 1100px;">
    <?php if (!empty($_SESSION['flash_success'])): ?>
      <div class="alert alert-success auto-dismiss alert-dismissible fade show mt-3 mx-3 text-center fw-semibold" role="alert" data-timeout="3000">
        <?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
      </div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_error'])): ?>
      <div class="alert alert-danger auto-dismiss alert-dismissible fade show mt-3 mx-3 text-center fw-semibold" role="alert" data-timeout="4000">
        <?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<!-- Welcome bar -->
<?php if ($isAuthed): ?>
  <div class="welcome-bar mb-4">
    <div class="d-flex align-items-center gap-2">
      <i class="ri-user-smile-line text-primary fs-5"></i>
      <span>Welcome, <?= htmlspecialchars($displayName) ?></span>
    </div>
    <div class="welcome-badge">
      <i class="ri-calendar-event-line me-1"></i><?= date('l, F j, Y') ?>
    </div>
  </div>
<?php else: ?>
  <!-- Not signed in notice -->
  <div class="alert alert-info d-flex align-items-center gap-2" role="alert">
    <i class="ri-information-line fs-5"></i>
    <div>
      You’re not signed in. Use a demo account to explore:
      <strong>Admin</strong> (admin@clinicapp.local / admin123),
      <strong>Doctor</strong> (doctor@clinicapp.local / doctor123),
      <strong>Patient</strong> (patient@clinicapp.local / patient123).
    </div>
    <a class="btn btn-sm btn-primary ms-auto" href="<?= htmlspecialchars($BASE) ?>/login.php">
      <i class="ri-login-box-line me-1"></i> Sign in
    </a>
  </div>
<?php endif; ?>

<!-- Hero (image background, no buttons) -->
<section class="hero mb-4" style="background-image: url('<?= htmlspecialchars($BASE) ?>/assets/images/hero.jpg');">
  <div class="hero-overlay"></div>
  <div class="hero-content container">
    <div class="hero-glass">
      <h1 class="hero-title mb-2">Welcome to ClinicApp</h1>
      <p class="hero-subtitle mb-0">
        Manage your patients, appointments, labs, and reports — all in one place.
      </p>
    </div>
  </div>
</section>

<!-- Dashboard Cards (Patient / Guest view) -->
<div class="row g-4 mt-2">
  <!-- My Profile -->
  <div class="col-md-6 col-xl-3">
    <div class="card h-100 border-0 rounded-4 overflow-hidden">
      <img src="<?= htmlspecialchars($BASE) ?>/assets/images/patients.jpg" class="card-img-top" alt="Profile">
      <div class="card-body d-flex flex-column">
        <h5 class="card-title fw-semibold text-primary">
          <i class="ri-user-heart-fill me-1"></i> My Profile
        </h5>
        <p class="text-muted mb-3">Manage your personal details and preferences.</p>
        <div class="card-actions mt-auto">
          <?php if ($isAuthed): ?>
            <a href="<?= htmlspecialchars($BASE) ?>/profile.php" class="btn btn-primary w-100">
              <i class="ri-user-line"></i> Open Profile
            </a>
          <?php else: ?>
            <a href="<?= htmlspecialchars($BASE) ?>/login.php?next=profile.php" class="btn btn-outline-primary w-100">
              <i class="ri-login-box-line"></i> Sign in to view
            </a>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <!-- Appointments -->
  <div class="col-md-6 col-xl-3">
    <div class="card h-100 border-0 rounded-4 overflow-hidden">
      <img src="<?= htmlspecialchars($BASE) ?>/assets/images/appointment.jpg" class="card-img-top" alt="Appointments">
      <div class="card-body d-flex flex-column">
        <h5 class="card-title fw-semibold text-primary">
          <i class="ri-calendar-check-fill me-1"></i> Appointments
        </h5>
        <p class="text-muted mb-3">Book and track your appointments.</p>
        <div class="card-actions mt-auto">
          <?php if ($isAuthed): ?>
            <a href="<?= htmlspecialchars($BASE) ?>/appointments.php" class="btn btn-primary w-100">
              <i class="ri-calendar-check-line"></i> Manage Appointments
            </a>
          <?php else: ?>
            <a href="<?= htmlspecialchars($BASE) ?>/login.php?next=appointments.php" class="btn btn-outline-primary w-100">
              <i class="ri-login-box-line"></i> Sign in to manage
            </a>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <!-- Lab -->
  <div class="col-md-6 col-xl-3">
    <div class="card h-100 border-0 rounded-4 overflow-hidden">
      <img src="<?= htmlspecialchars($BASE) ?>/assets/images/lab.jpg" class="card-img-top" alt="Lab">
      <div class="card-body d-flex flex-column">
        <h5 class="card-title fw-semibold text-primary">
          <i class="ri-flask-fill me-1"></i> Lab
        </h5>
        <p class="text-muted mb-3">View the lab reports your doctors have created for you.</p>
        <div class="card-actions mt-auto">
          <?php if ($isAuthed): ?>
            <a href="<?= htmlspecialchars($BASE) ?>/patient-lab-reports.php" class="btn btn-primary w-100">
              <i class="ri-flask-line"></i> My Lab Reports
            </a>
          <?php else: ?>
            <a href="<?= htmlspecialchars($BASE) ?>/login.php?next=patient-lab-reports.php" class="btn btn-outline-primary w-100">
              <i class="ri-login-box-line"></i> Sign in to view
            </a>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <!-- Reports -->
  <div class="col-md-6 col-xl-3">
    <div class="card h-100 border-0 rounded-4 overflow-hidden">
      <img src="<?= htmlspecialchars($BASE) ?>/assets/images/reports.png" class="card-img-top" alt="Reports">
      <div class="card-body d-flex flex-column">
        <h5 class="card-title fw-semibold text-primary">
          <i class="ri-bar-chart-2-fill me-1"></i> Reports
        </h5>
        <p class="text-muted mb-3">Access reports your doctor securely shared with you.</p>
        <div class="card-actions mt-auto">
          <?php if ($isAuthed): ?>
            <a href="<?= htmlspecialchars($BASE) ?>/patient-reports-inbox.php" class="btn btn-primary w-100">
              <i class="ri-folder-shared-line"></i> Shared Reports
            </a>
          <?php else: ?>
            <a href="<?= htmlspecialchars($BASE) ?>/login.php?next=patient-reports-inbox.php" class="btn btn-outline-primary w-100">
              <i class="ri-login-box-line"></i> Sign in to view
            </a>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Auto-hide ONLY flash alerts inside #flash-messages -->
<script>
  document.addEventListener("DOMContentLoaded", function () {
    const container = document.getElementById('flash-messages');
    if (!container) return;

    container.querySelectorAll('.alert.auto-dismiss').forEach(function (el) {
      const timeout = parseInt(el.getAttribute('data-timeout') || '3000', 10);
      setTimeout(function () {
        try {
          const inst = bootstrap.Alert.getOrCreateInstance(el);
          inst.close();
        } catch (e) {
          el.classList.remove('show');
          el.classList.add('fade');
          setTimeout(() => el.remove(), 300);
        }
      }, timeout);
    });
  });
</script>

<?php include __DIR__.'/partials/footer.php'; ?>
