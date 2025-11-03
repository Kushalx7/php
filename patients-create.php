<?php
// ---- boot/session ----
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// OPTIONAL: restrict who can access (uncomment if you have guards.php)
// require __DIR__.'/guards.php';
// require_role(['Admin','Doctor']);

// ---- DB connection ----
require __DIR__ . '/config.php'; // sets $pdo

// ---- CSRF token ----
if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf'];

// role-aware dashboard target (Admin/Doctor/else Index)
$role      = $_SESSION['user']['role'] ?? null;
$dashboard = $role === 'Admin'
  ? 'admin-dashboard.php'
  : ($role === 'Doctor' ? 'doctor-dashboard.php' : 'index.php');

// helpers
function old($key, $default = '') {
  return htmlspecialchars($_POST[$key] ?? $default, ENT_QUOTES, 'UTF-8');
}
$errors = [];

// ---- handle POST ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  // CSRF
  if (empty($_POST['csrf']) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
    $errors['_global'] = 'Invalid request. Please try again.';
  }

  // gather
  $first_name = trim($_POST['first_name'] ?? '');
  $last_name  = trim($_POST['last_name']  ?? '');
  $dob_raw    = trim($_POST['dob']        ?? '');
  $sex        = trim($_POST['sex']        ?? '');
  $phone      = trim($_POST['phone']      ?? '');
  $email      = strtolower(trim($_POST['email'] ?? ''));
  $address    = trim($_POST['address']    ?? '');

  // validate
  if ($first_name === '') $errors['first_name'] = 'First name is required.';
  if ($last_name  === '') $errors['last_name']  = 'Last name is required.';

  // date validate (accepts yyyy-mm-dd)
  if ($dob_raw === '') {
    $errors['dob'] = 'Date of birth is required.';
  } else {
    $dt = date_create($dob_raw);
    if (!$dt) {
      $errors['dob'] = 'Enter a valid date.';
    } else {
      $dob = $dt->format('Y-m-d');
      if ($dob > date('Y-m-d')) {
        $errors['dob'] = 'Date of birth cannot be in the future.';
      }
    }
  }

  if (!in_array($sex, ['Male','Female','Other'], true)) {
    $errors['sex'] = 'Please select sex.';
  }

  if ($phone === '') {
    $errors['phone'] = 'Phone is required.';
  } elseif (!preg_match('/^[0-9+\-\s()]{6,}$/', $phone)) {
    $errors['phone'] = 'Enter a valid phone number.';
  }

  if ($email === '') {
    $errors['email'] = 'Email is required.';
  } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors['email'] = 'Enter a valid email address.';
  }

  if ($address === '') $errors['address'] = 'Address is required.';

  // save
  if (!$errors) {
    try {
      $createdBy = $_SESSION['user']['id'] ?? null;

      $stmt = $pdo->prepare("
        INSERT INTO patients
          (first_name, last_name, dob, sex, phone, email, address, created_by)
        VALUES
          (:fn, :ln, :dob, :sex, :phone, :email, :addr, :created_by)
      ");
      $stmt->execute([
        ':fn'         => $first_name,
        ':ln'         => $last_name,
        ':dob'        => $dob,
        ':sex'        => $sex,
        ':phone'      => $phone,
        ':email'      => $email,
        ':addr'       => $address,
        ':created_by' => $createdBy,
      ]);

      // ✅ success: flash + redirect to the right dashboard
      $_SESSION['flash_success'] = 'Patient registered successfully.';

      header('Location: ' . $dashboard);
      exit;

    } catch (Throwable $e) {
      error_log('patients INSERT failed: '.$e->getMessage());
      $errors['_global'] = 'A database error occurred while saving the patient.';
      $_SESSION['flash_error'] = 'Could not save patient. Please try again.';
    }
  } else {
    $_SESSION['flash_error'] = 'Please fix the errors below.';
  }
}

$pageTitle = 'Register Patient';
include __DIR__.'/partials/header.php';

// Safe Back URL: avoid loops with profile/patients-create itself
$ref      = $_SERVER['HTTP_REFERER'] ?? '';
$refPath  = $ref ? parse_url($ref, PHP_URL_PATH) : '';
$refBase  = $refPath ? basename($refPath) : '';
$disallowed = ['profile.php','patients-create.php','patients_create.php','patients-new.php'];
$backUrl  = ($ref && !in_array($refBase, $disallowed, true)) ? $ref : $dashboard;
?>

<?php if (!empty($_SESSION['flash_success'])): ?>
  <div class="container" style="max-width: 1100px;">
    <div class="alert alert-success fade show mt-2" role="alert">
      <?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?>
    </div>
  </div>
<?php endif; ?>

<?php if (!empty($_SESSION['flash_error'])): ?>
  <div class="container" style="max-width: 1100px;">
    <div class="alert alert-danger fade show mt-2">
      <?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?>
    </div>
  </div>
<?php endif; ?>

<div class="row justify-content-center">
  <div class="col-lg-8">
    <div class="card shadow-lg border-0">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="fw-semibold mb-0">
          <i class="ri-user-add-fill me-2"></i> Patient Registration
        </h2>
        <a href="<?= htmlspecialchars($backUrl) ?>" class="btn btn-outline-secondary btn-back d-inline-flex align-items-center gap-2">
          <i class="ri-arrow-go-back-line me-1"></i> Back
        </a>
      </div>

      <div class="card-body p-4">
        <?php if (!empty($errors['_global'])): ?>
          <div class="alert alert-danger"><?= htmlspecialchars($errors['_global']) ?></div>
        <?php endif; ?>

        <form class="needs-validation" method="post" novalidate>
          <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">

          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label">First Name</label>
              <input type="text" name="first_name"
                     class="form-control <?= isset($errors['first_name']) ? 'is-invalid' : '' ?>"
                     placeholder="e.g. John" value="<?= old('first_name') ?>" required>
              <div class="invalid-feedback">
                <?= htmlspecialchars($errors['first_name'] ?? 'Required.') ?>
              </div>
            </div>

            <div class="col-md-6">
              <label class="form-label">Last Name</label>
              <input type="text" name="last_name"
                     class="form-control <?= isset($errors['last_name']) ? 'is-invalid' : '' ?>"
                     placeholder="e.g. Doe" value="<?= old('last_name') ?>" required>
              <div class="invalid-feedback">
                <?= htmlspecialchars($errors['last_name'] ?? 'Required.') ?>
              </div>
            </div>

            <div class="col-md-6">
              <label class="form-label">Date of Birth</label>
              <input type="date" name="dob"
                     class="form-control <?= isset($errors['dob']) ? 'is-invalid' : '' ?>"
                     value="<?= old('dob') ?>" required>
              <div class="invalid-feedback">
                <?= htmlspecialchars($errors['dob'] ?? 'Required.') ?>
              </div>
            </div>

            <div class="col-md-6">
              <label class="form-label">Sex</label>
              <select name="sex"
                      class="form-select <?= isset($errors['sex']) ? 'is-invalid' : '' ?>" required>
                <option value="">Select...</option>
                <?php
                  $sx = $_POST['sex'] ?? '';
                  foreach (['Male','Female','Other'] as $opt) {
                    $sel = ($sx === $opt) ? 'selected' : '';
                    echo "<option $sel>".htmlspecialchars($opt)."</option>";
                  }
                ?>
              </select>
              <div class="invalid-feedback">
                <?= htmlspecialchars($errors['sex'] ?? 'Required.') ?>
              </div>
            </div>

            <div class="col-md-6">
              <label class="form-label">Phone</label>
              <input type="text" name="phone"
                     class="form-control <?= isset($errors['phone']) ? 'is-invalid' : '' ?>"
                     placeholder="e.g. +1 555 123 4567" value="<?= old('phone') ?>" required>
              <div class="invalid-feedback">
                <?= htmlspecialchars($errors['phone'] ?? 'Required.') ?>
              </div>
            </div>

            <div class="col-md-6">
              <label class="form-label">Email</label>
              <input type="email" name="email"
                     class="form-control <?= isset($errors['email']) ? 'is-invalid' : '' ?>"
                     placeholder="e.g. john@example.com" value="<?= old('email') ?>" required>
              <div class="invalid-feedback">
                <?= htmlspecialchars($errors['email'] ?? 'Required.') ?>
              </div>
            </div>

            <div class="col-12">
              <label class="form-label">Address</label>
              <textarea name="address" rows="3"
                        class="form-control <?= isset($errors['address']) ? 'is-invalid' : '' ?>"
                        placeholder="Street, City, Country" required><?= old('address') ?></textarea>
              <div class="invalid-feedback">
                <?= htmlspecialchars($errors['address'] ?? 'Required.') ?>
              </div>
            </div>
          </div>

          <div class="mt-4 text-end">
            <button class="btn btn-primary px-4 py-2" type="submit">
              <i class="ri-save-3-fill me-1"></i> Save Patient
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__.'/partials/footer.php'; ?>

<!-- Client-side Bootstrap validation + auto-hide alerts -->
<script>
(function () {
  const forms = document.querySelectorAll('.needs-validation');
  Array.from(forms).forEach(form => {
    form.addEventListener('submit', function (e) {
      if (!form.checkValidity()) {
        e.preventDefault();
        e.stopPropagation();
      }
      form.classList.add('was-validated');
    }, false);
  });

  // Auto-hide any .alert after 3s
  const alerts = document.querySelectorAll('.alert');
  alerts.forEach(alert => {
    setTimeout(() => {
      alert.classList.remove('show');
      alert.classList.add('fade');
      setTimeout(() => alert.remove(), 500);
    }, 3000);
  });
})();
</script>
