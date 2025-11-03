<?php
// help-docs.php — Help (FAQ) + Docs with SERVER-SIDE search (no JS needed)
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) { session_start(); }
require __DIR__ . '/config.php';

if (file_exists(__DIR__ . '/guards.php')) {
  require __DIR__ . '/guards.php';
  if (function_exists('require_login')) { require_login(); }
}

$pageTitle = 'Help & Docs';
include __DIR__ . '/partials/header.php';

// ---------- Safe Back URL ----------
$dashboard  = isset($BASE) ? $BASE . '/index.php' : 'index.php';
$ref        = $_SERVER['HTTP_REFERER'] ?? '';
$refPath    = $ref ? parse_url($ref, PHP_URL_PATH) : '';
$refBase    = $refPath ? basename($refPath) : '';
$disallowed = ['help-docs.php','help.php','docs.php','settings.php','profile.php'];
$backUrl    = ($ref && !in_array($refBase, $disallowed, true)) ? $ref : $dashboard;

// ---------- Read search query ----------
$q = trim((string)($_GET['q'] ?? ''));
$q_lc = mb_strtolower($q);

// ---------- Load FAQs (DB first; else fallback) ----------
$faqs = [];
try {
  $stmt = $pdo->query("SELECT id, question, answer FROM faqs WHERE is_public = 1 ORDER BY id ASC");
  $faqs = $stmt->fetchAll() ?: [];
} catch (Throwable $e) {
  $faqs = [];
}

if (!$faqs) {
  $faqs = [
    ['id'=>1,'question'=>'How do I reset my password?','answer'=>'Open Profile → Change Password. Enter your current password, then a new one (min 8 chars).'],
    ['id'=>2,'question'=>'Where can I update my account details?','answer'=>'Go to Settings for preferences, and Profile for name, avatar and password.'],
    ['id'=>3,'question'=>'How do I add a patient?','answer'=>'Use Patients → Add and fill first/last name, date of birth, contact details. Required fields are marked.'],
  ];
}

// ---------- Apply server-side filter if q is present ----------
$filtered = $faqs;
if ($q !== '') {
  $filtered = array_values(array_filter($faqs, function ($row) use ($q_lc) {
    $hay = mb_strtolower(($row['question'] ?? '') . ' ' . ($row['answer'] ?? ''));
    return mb_strpos($hay, $q_lc) !== false;
  }));
}
$shownCount = count($filtered);
$totalCount = count($faqs);
?>
<div class="container" style="max-width: 1100px;">
  <div class="card shadow-lg border-0 rounded-4 overflow-hidden">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h2 class="fw-semibold mb-0">
        <i class="ri-question-line me-2"></i> Help & Documentation
      </h2>
      <a href="<?= htmlspecialchars($backUrl) ?>"
         class="btn btn-outline-secondary btn-back d-inline-flex align-items-center gap-2 rounded-3 px-3 py-2">
        <i class="ri-arrow-go-back-line"></i><span>Back</span>
      </a>
    </div>

    <div class="card-body p-4">

      <!-- Tabs -->
      <ul class="nav nav-pills mb-4" id="helpDocsTabs" role="tablist">
        <li class="nav-item" role="presentation">
          <button class="nav-link active" id="help-tab" data-bs-toggle="pill"
                  data-bs-target="#help" type="button" role="tab" aria-controls="help" aria-selected="true">
            <i class="ri-lifebuoy-line me-1"></i> Help / FAQ
          </button>
        </li>
        <li class="nav-item" role="presentation">
          <button class="nav-link" id="docs-tab" data-bs-toggle="pill"
                  data-bs-target="#docs" type="button" role="tab" aria-controls="docs" aria-selected="false">
            <i class="ri-book-open-line me-1"></i> Docs
          </button>
        </li>
      </ul>

      <div class="tab-content" id="helpDocsContent">

        <!-- HELP / FAQ TAB -->
        <div class="tab-pane fade show active" id="help" role="tabpanel" aria-labelledby="help-tab">
          <form class="mb-3" method="get" action="">
            <label for="helpSearch" class="form-label">Search help</label>
            <div class="input-group">
              <input id="helpSearch"
                     name="q"
                     type="text"
                     class="form-control"
                     placeholder="Type to filter FAQs…"
                     value="<?= htmlspecialchars($q) ?>"
                     aria-label="Filter frequently asked questions">
              <?php if ($q !== ''): ?>
                <a class="btn btn-outline-secondary" href="<?= htmlspecialchars(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: 'help-docs.php') ?>">Clear</a>
              <?php else: ?>
                <button class="btn btn-outline-secondary" type="submit">Search</button>
              <?php endif; ?>
            </div>
            <div class="form-text mt-1">
              <?php if ($q !== ''): ?>
                Showing <?= $shownCount ?> of <?= $totalCount ?> result<?= $totalCount===1?'':'s' ?> for “<?= htmlspecialchars($q) ?>”.
              <?php else: ?>
                Showing all <?= $totalCount ?> FAQs.
              <?php endif; ?>
            </div>
          </form>

          <h5 class="mb-3"><i class="ri-chat-3-line me-2"></i> Frequently Asked Questions</h5>

          <div id="faqList" class="d-flex flex-column gap-3">
            <?php if ($shownCount > 0): ?>
              <?php foreach ($filtered as $row): ?>
                <section class="faq-item card border-0 shadow-sm">
                  <div class="card-body">
                    <h2 class="h6 mb-2"><?= htmlspecialchars($row['question']) ?></h2>
                    <p class="mb-0"><?= nl2br(htmlspecialchars($row['answer'])) ?></p>
                  </div>
                </section>
              <?php endforeach; ?>
            <?php else: ?>
              <div class="text-muted small">No results. Try different keywords.</div>
            <?php endif; ?>
          </div>

          <hr class="my-4">

          <h5 class="mb-2"><i class="ri-customer-service-2-line me-2"></i> Need more help?</h5>
          <p class="text-muted mb-0">Contact your admin or email <a href="mailto:support@clinicapp.local">support@clinicapp.local</a>.</p>
        </div>

        <!-- DOCS TAB -->
        <div class="tab-pane fade" id="docs" role="tabpanel" aria-labelledby="docs-tab">
          <div class="row">
            <div class="col-lg-3 mb-4">
              <div class="list-group position-sticky" id="docsToc" style="top: 1rem;">
                <a class="list-group-item list-group-item-action" href="#getting-started">Getting Started</a>
                <a class="list-group-item list-group-item-action" href="#roles">User Roles</a>
                <a class="list-group-item list-group-item-action" href="#patients">Patients</a>
                <a class="list-group-item list-group-item-action" href="#security">Security</a>
                <a class="list-group-item list-group-item-action" href="#developer">Developer Notes</a>
              </div>
            </div>
            <div class="col-lg-9">
              <section id="getting-started" class="mb-5">
                <h4>Getting Started</h4>
                <ol>
                  <li>Sign in with your email and password.</li>
                  <li>Use the dashboard cards to access Patients, Appointments, and more.</li>
                  <li>Open <strong>Profile</strong> to change your password or avatar. Use <strong>Settings</strong> for preferences.</li>
                </ol>
              </section>

              <section id="roles" class="mb-5">
                <h4>User Roles</h4>
                <ul>
                  <li><b>Admin</b>: full access, manage users and data.</li>
                  <li><b>Doctor</b>: manage patients and clinical data.</li>
                  <li><b>Patient</b>: view personal info and appointments (limited access).</li>
                </ul>
              </section>

              <section id="patients" class="mb-5">
                <h4>Patients</h4>
                <p>Create a patient via <em>Patients → Add</em>. Required fields: first name, last name, date of birth, sex.</p>
                <p>Contact details (phone, email, address) are optional but recommended.</p>
              </section>

              <section id="security" class="mb-5">
                <h4>Security</h4>
                <ul>
                  <li>Passwords are stored using bcrypt hashes.</li>
                  <li>CSRF tokens are used on sensitive forms.</li>
                  <li>Use strong passwords and keep your session private.</li>
                </ul>
              </section>

              <section id="developer" class="mb-2">
                <h4>Developer Notes</h4>
                <p>Stack: PHP + MySQL (PDO). See <code>config.php</code> for DB envs.</p>
                <pre class="bg-dark text-light p-3 rounded-3"><code>
// Example DSN (edit in your shell or web server env)
DB_DSN="mysql:host=127.0.0.1;dbname=clinicapp;charset=utf8mb4"
DB_USER="root"
DB_PASS=""

// Seeding demo users
php seed_users.php
                </code></pre>
                <p>You can later add a <code>notifications</code> table for in-app alerts, and wire email or realtime notifications.</p>
              </section>
            </div>
          </div>
        </div>
      </div> <!-- /tab-content -->

    </div>
  </div>
</div>

<?php include __DIR__ . '/partials/footer.php'; ?>
