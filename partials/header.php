<?php
  // Page title can be set by each page: $pageTitle = '...';
  $pageTitle = $pageTitle ?? 'ClinicApp';

  // Determine current file for active navigation highlight
  $current = basename($_SERVER['SCRIPT_NAME']);

  // Base path helper (auto-detects your app folder)
  $BASE = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
  if ($BASE === '/') { $BASE = ''; }

  // ---- Session / Role ----
  if (session_status() === PHP_SESSION_NONE) { session_start(); }
  $role     = $_SESSION['user']['role'] ?? ($_SESSION['role'] ?? 'Patient');
  $isAuthed = !empty($_SESSION['user']);
  $hideMenuOnLogin = (basename($_SERVER['SCRIPT_NAME']) === 'login.php');

  // ---- Role-aware brand target ----
  $roleLc = strtolower((string)$role);
  $roleToHome = [
    'admin'  => $BASE . '/admin-dashboard.php',
    'doctor' => $BASE . '/doctor-dashboard.php',
    'patient'=> $BASE . '/index.php',
  ];
  $brandHref = $roleToHome[$roleLc] ?? ($BASE . '/index.php');

  // ---- Logo auto-detect + cache-bust ----
  $logoCandidates = [
    '/assets/images/logo.png',
    '/assets/images/logo.jpg',
    '/assets/images/logo.jpeg',
    '/assets/images/logo.svg',
  ];
  $logoRel = null;
  foreach ($logoCandidates as $rel) {
    $abs = __DIR__ . '/..' . $rel; // header.php is in /partials
    if (is_file($abs)) { $logoRel = $rel; break; }
  }
  if ($logoRel === null) { $logoRel = '/assets/images/logo.png'; }
  $logoAbs = __DIR__ . '/..' . $logoRel;
  $logoVer = is_file($logoAbs) ? filemtime($logoAbs) : time();

  // ---- Cache-bust assets ----
  $cssPath = __DIR__ . '/../assets/styles.css';
  $jsPath  = __DIR__ . '/../assets/app.js';
  $cssVer  = @filemtime($cssPath) ?: time();
  $jsVer   = @filemtime($jsPath)  ?: time();
?>
<!doctype html>
<html lang="en">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="color-scheme" content="light dark">
    <title><?= htmlspecialchars($pageTitle) ?></title>

    <!-- Set theme early to avoid flash -->
    <script>
      (function () {
        try {
          var saved = localStorage.getItem('theme');
          document.documentElement.setAttribute(
            'data-bs-theme',
            (saved === 'light' || saved === 'dark') ? saved : 'light'
          );
        } catch (e) {}
      })();
    </script>

    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- Tailwind CSS (optional) -->
    <script>
      window.tailwind = { config: { corePlugins: { preflight: false } } };
    </script>
    <script src="https://cdn.tailwindcss.com"></script>

    <!-- Remix Icons -->
    <link href="https://cdn.jsdelivr.net/npm/remixicon@4.3.0/fonts/remixicon.css" rel="stylesheet">

    <!-- Custom Styles -->
    <link rel="stylesheet" href="<?= htmlspecialchars($BASE) ?>/assets/styles.css?v=<?= $cssVer ?>" />
  </head>

  <body class="bg-body">
    <div class="d-flex flex-column min-vh-100">

      <!-- Navbar -->
      <nav class="navbar navbar-expand-lg navbar-dark bg-primary shadow-sm sticky-top py-2" style="min-height:64px;">
        <div class="container d-flex align-items-center justify-content-between">

          <!-- Brand (role-aware) -->
          <a class="navbar-brand d-flex align-items-center fw-semibold"
             href="<?= htmlspecialchars($brandHref) ?>"
             style="text-decoration:none; gap:12px;">
            <img src="<?= htmlspecialchars($BASE . $logoRel) ?>?v=<?= $logoVer ?>"
                 alt="ClinicApp Logo"
                 height="34" width="34"
                 class="rounded-circle border border-white shadow-sm"
                 style="object-fit:cover;">
            <span class="text-white fw-semibold fs-5" style="letter-spacing:0.3px;">Port Arthur ClinicApp</span>
          </a>

          <!-- RIGHT: Account / Menu -->
          <?php if (!$hideMenuOnLogin): ?>
            <div class="ms-auto">
              <?php if ($isAuthed): ?>
                <!-- Authenticated: show Dashboard dropdown -->
                <div class="dropdown">
                  <button class="btn btn-light d-flex align-items-center gap-2 rounded-pill px-3 py-2 fw-semibold"
                          type="button" data-bs-toggle="dropdown" aria-expanded="false" title="Dashboard Menu">
                    <i class="ri-dashboard-fill text-primary fs-5"></i>
                    Dashboard
                  </button>

                  <ul class="dropdown-menu dropdown-menu-end shadow">
                    <li class="dropdown-header small text-muted px-3">
                      Signed in as <strong><?= htmlspecialchars($role) ?></strong>
                    </li>

                    <!-- Admin Dashboard item removed -->

                    <!-- Common items -->
                    <li>
                      <a class="dropdown-item" href="<?= htmlspecialchars($BASE) ?>/profile.php">
                        <i class="ri-user-line me-2"></i> Profile
                      </a>
                    </li>
                    <li>
                      <a class="dropdown-item" href="<?= htmlspecialchars($BASE) ?>/settings.php">
                        <i class="ri-settings-3-line me-2"></i> Settings
                      </a>
                    </li>
                    <li>
                      <a class="dropdown-item" href="<?= htmlspecialchars($BASE) ?>/notifications.php">
                        <i class="ri-notification-3-line me-2"></i> Notifications
                      </a>
                    </li>
                    <li>
                      <a class="dropdown-item" href="<?= htmlspecialchars($BASE) ?>/help-docs.php">
                        <i class="ri-question-line me-2"></i> Help &amp; Docs
                      </a>
                    </li>

                    <li>
                      <button class="dropdown-item" id="toggleThemeBtn">
                        <i class="ri-moon-line me-2"></i> Toggle Dark Mode
                      </button>
                    </li>

                    <li><hr class="dropdown-divider"></li>
                    <li>
                      <a class="dropdown-item text-danger" href="<?= htmlspecialchars($BASE) ?>/logout.php">
                        <i class="ri-logout-box-r-line me-2"></i> Sign out
                      </a>
                    </li>
                  </ul>
                </div>
              <?php else: ?>
                <!-- Not signed in: show only Sign in button -->
                <a class="btn btn-light d-flex align-items-center gap-2 rounded-pill px-3 py-2 fw-semibold"
                   href="<?= htmlspecialchars($BASE) ?>/login.php" title="Sign in">
                  <i class="ri-login-box-line fs-5"></i>
                  Sign in
                </a>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
      </nav>

      <!-- Page Content -->
      <main class="flex-fill py-4">
        <div class="container">
