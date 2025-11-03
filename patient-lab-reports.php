<?php
// patient-lab-reports.php — Patient: view own lab reports (enhanced, no print/csv)
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) session_start();
require __DIR__ . '/guards.php';
require_login();
require_once __DIR__ . '/config.php';

$user = $_SESSION['user'] ?? [];
if (($user['role'] ?? 'Guest') !== 'Patient') { header('Location: index.php'); exit; }

$pageTitle = 'My Lab Reports';

/* Map logged-in patient → patients.id (create minimal row if missing) */
function ensure_patient_row_for_user(PDO $pdo, array $user): int {
  $email = strtolower(trim((string)($user['email'] ?? '')));
  $name  = trim((string)($user['name'] ?? ''));
  if ($email) {
    $s = $pdo->prepare("SELECT id FROM patients WHERE email=:e LIMIT 1");
    $s->execute([':e' => $email]);
    if ($row = $s->fetch()) return (int)$row['id'];
  }
  $first = $name; $last = '';
  if (strpos($name, ' ') !== false) { [$first, $last] = preg_split('/\s+/', $name, 2); }
  $s = $pdo->prepare("SELECT id FROM patients WHERE first_name=:f AND last_name=:l LIMIT 1");
  $s->execute([':f' => $first, ':l' => $last]);
  if ($row = $s->fetch()) return (int)$row['id'];
  $ins = $pdo->prepare("INSERT INTO patients (first_name,last_name,email) VALUES (:f,:l,:e)");
  $ins->execute([':f' => $first ?: 'Patient', ':l' => $last, ':e' => $email ?: null]);
  return (int)$pdo->lastInsertId();
}

$patient_id = ensure_patient_row_for_user($pdo, $user);

include __DIR__ . '/partials/header.php';

/* Base + fixed Back target (Dashboard) */
$BASE = $BASE ?? (function () { $b = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/'); return $b === '/' ? '' : $b; })();
$backHref = $BASE . '/index.php';

/* -------- Filters / Sorting / Pagination -------- */
$q        = trim((string)($_GET['q'] ?? ''));
$type     = trim((string)($_GET['type'] ?? ''));
$from     = trim((string)($_GET['from'] ?? ''));
$to       = trim((string)($_GET['to'] ?? ''));
$onlyAtt  = (int)($_GET['att'] ?? 0);
$sort     = $_GET['sort'] ?? 'date_desc';
$page     = max(1, (int)($_GET['page'] ?? 1));
$per      = 10;
$offset   = ($page - 1) * $per;

$where  = ["lr.patient_id = :pid"];
$params = [':pid' => $patient_id];

/* Search in report_type, findings, and doctor name — distinct placeholders (HY093 safe) */
if ($q !== '') {
  $where[] = "(lr.report_type LIKE :q1 OR COALESCE(lr.findings,'') LIKE :q2 OR u.name LIKE :q3)";
  $like = "%{$q}%";
  $params[':q1'] = $like;
  $params[':q2'] = $like;
  $params[':q3'] = $like;
}
if ($type !== '') {
  $where[] = "lr.report_type = :type";
  $params[':type'] = $type;
}
if ($from !== '') {
  $where[] = "lr.report_date >= :from";
  $params[':from'] = $from;
}
if ($to !== '') {
  $where[] = "lr.report_date <= :to";
  $params[':to'] = $to;
}
if ($onlyAtt) {
  $where[] = "COALESCE(lr.attachment_path,'') <> ''";
}

$sortSql = match ($sort) {
  'date_asc'  => "lr.report_date ASC, lr.id ASC",
  'type'      => "lr.report_type ASC, lr.report_date DESC",
  'doctor'    => "u.name ASC, lr.report_date DESC",
  default     => "lr.report_date DESC, lr.id DESC",
};

/* Count total */
$sqlCount = "
  SELECT COUNT(*) FROM lab_reports lr
  JOIN users u ON u.id = lr.doctor_id
  WHERE ".implode(' AND ', $where);
$stC = $pdo->prepare($sqlCount);
$stC->execute($params);
$total = (int)$stC->fetchColumn();

/* Fetch page (include findings) */
$sqlList = "
  SELECT lr.id, lr.report_type, lr.report_date, lr.findings, lr.attachment_path,
         u.name AS doctor_name
  FROM lab_reports lr
  JOIN users u ON u.id = lr.doctor_id
  WHERE ".implode(' AND ', $where)."
  ORDER BY {$sortSql}
  LIMIT :lim OFFSET :off
";
$st = $pdo->prepare($sqlList);
foreach ($params as $k => $v) { $st->bindValue($k, $v); }
$st->bindValue(':lim', $per, PDO::PARAM_INT);
$st->bindValue(':off', $offset, PDO::PARAM_INT);
$st->execute();
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$pages = max(1, (int)ceil($total / $per));
?>
<div class="container my-4" style="max-width:1100px;">

  <!-- Header -->
  <div class="d-flex align-items-center justify-content-between mb-3">
    <h5 class="mb-0 fw-semibold d-flex align-items-center gap-2">
      <i class="ri-flask-line text-primary"></i> My Lab Reports
    </h5>
    <div class="d-flex align-items-center gap-2">
      <a href="<?= htmlspecialchars($backHref) ?>" class="btn btn-back">
        <i class="ri-arrow-go-back-line"></i> <span>Back</span>
      </a>
      <span class="welcome-badge"><i class="ri-calendar-event-line me-1"></i><?= date('l, F j, Y') ?></span>
    </div>
  </div>

  <!-- Filters (no print/csv) -->
  <div class="card border-0 rounded-4 mb-3">
    <div class="card-body">
      <form class="row g-2 align-items-end" method="get">
        <div class="col-md-4">
          <label class="form-label">Search</label>
          <input name="q" value="<?= htmlspecialchars($q) ?>" class="form-control" placeholder="Type, doctor, findings…">
        </div>
        <div class="col-md-2">
          <label class="form-label">Type</label>
          <input name="type" value="<?= htmlspecialchars($type) ?>" class="form-control" placeholder="e.g. CBC">
        </div>
        <div class="col-md-2">
          <label class="form-label">From</label>
          <input type="date" name="from" value="<?= htmlspecialchars($from) ?>" class="form-control">
        </div>
        <div class="col-md-2">
          <label class="form-label">To</label>
          <input type="date" name="to" value="<?= htmlspecialchars($to) ?>" class="form-control">
        </div>
        <div class="col-md-2">
          <label class="form-label">Sort</label>
          <select name="sort" class="form-select">
            <option value="date_desc" <?= $sort==='date_desc'?'selected':'' ?>>Newest first</option>
            <option value="date_asc"  <?= $sort==='date_asc'?'selected':''  ?>>Oldest first</option>
            <option value="type"      <?= $sort==='type'?'selected':''      ?>>Type</option>
            <option value="doctor"    <?= $sort==='doctor'?'selected':''    ?>>Doctor</option>
          </select>
        </div>
        <div class="col-12 d-flex align-items-center gap-3">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" id="att" name="att" value="1" <?= $onlyAtt ? 'checked':'' ?>>
            <label class="form-check-label" for="att">Only with attachments</label>
          </div>
          <button class="btn btn-primary"><i class="ri-search-line me-1"></i> Filter</button>
          <a class="btn btn-outline-secondary" href="<?= htmlspecialchars($_SERVER['PHP_SELF']) ?>">
            <i class="ri-eraser-line me-1"></i> Clear
          </a>
        </div>
      </form>
    </div>
  </div>

  <!-- Results -->
  <div class="card border-0 rounded-4 shadow-sm">
    <div class="card-body p-0">
      <?php if (!$rows): ?>
        <div class="p-5 text-center text-muted">
          <div class="display-6 mb-2"><i class="ri-flask-line"></i></div>
          No lab reports found.
        </div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table align-middle mb-0">
            <thead class="table-light">
              <tr>
                <th>Date</th>
                <th>Type</th>
                <th>Doctor</th>
                <th>Findings</th>
                <th class="text-end">Actions</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r):
              $hasAtt = !empty($r['attachment_path']);
              $isNew  = (strtotime($r['report_date']) >= strtotime('-7 days'));
              $findings = trim((string)($r['findings'] ?? ''));
            ?>
              <tr>
                <td class="text-nowrap">
                  <?= htmlspecialchars(date('M j, Y', strtotime($r['report_date']))) ?>
                  <?php if ($isNew): ?><span class="badge text-bg-info ms-1">NEW</span><?php endif; ?>
                </td>
                <td>
                  <?= htmlspecialchars($r['report_type'] ?? 'Lab Report') ?>
                  <?php if ($hasAtt): ?><span class="badge text-bg-secondary ms-1">PDF</span><?php endif; ?>
                </td>
                <td><?= htmlspecialchars($r['doctor_name'] ?? 'Doctor') ?></td>
                <td class="text-truncate" style="max-width:380px;" title="<?= htmlspecialchars($findings) ?>">
                  <?= $findings !== '' ? htmlspecialchars(mb_strimwidth($findings, 0, 80, '…')) : '—' ?>
                </td>
                <td class="text-end">
                  <a class="btn btn-sm btn-primary"
                     href="<?= htmlspecialchars($BASE) ?>/patient-lab-view.php?id=<?= (int)$r['id'] ?>">
                    <i class="ri-eye-line"></i> View
                  </a>
                  <?php if ($hasAtt): ?>
                    <button class="btn btn-sm btn-outline-secondary"
                            data-bs-toggle="modal"
                            data-bs-target="#previewModal"
                            data-src="<?= htmlspecialchars($BASE) ?>/file-preview.php?id=<?= (int)$r['id'] ?>">
                      <i class="ri-file-search-line"></i> Preview
                    </button>
                    <a class="btn btn-sm btn-outline-secondary"
                       href="<?= htmlspecialchars($BASE) ?>/file-download.php?id=<?= (int)$r['id'] ?>">
                      <i class="ri-download-2-line"></i> Download
                    </a>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <?php if ($pages > 1):
          $qs = $_GET; unset($qs['page']);
          $baseUrl = $_SERVER['PHP_SELF'].'?'.http_build_query($qs);
        ?>
        <nav class="mt-3">
          <ul class="pagination justify-content-end">
            <li class="page-item <?= $page<=1?'disabled':'' ?>">
              <a class="page-link" href="<?= htmlspecialchars($baseUrl.'&page='.($page-1)) ?>">Prev</a>
            </li>
            <?php for ($i=max(1,$page-2); $i<=min($pages,$page+2); $i++): ?>
              <li class="page-item <?= $i===$page?'active':'' ?>">
                <a class="page-link" href="<?= htmlspecialchars($baseUrl.'&page='.$i) ?>"><?= $i ?></a>
              </li>
            <?php endfor; ?>
            <li class="page-item <?= $page>=$pages?'disabled':'' ?>">
              <a class="page-link" href="<?= htmlspecialchars($baseUrl.'&page='.($page+1)) ?>">Next</a>
            </li>
          </ul>
        </nav>
        <?php endif; ?>

      <?php endif; ?>
    </div>
  </div>
</div>

<!-- Attachment preview modal -->
<div class="modal fade" id="previewModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h6 class="modal-title"><i class="ri-file-search-line me-2"></i>Attachment Preview</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body" style="min-height:70vh;">
        <iframe id="previewFrame" src="" style="width:100%;height:100%;border:0;"></iframe>
      </div>
    </div>
  </div>
</div>

<script>
// Modal preview
document.getElementById('previewModal')?.addEventListener('show.bs.modal', function (e) {
  const trigger = e.relatedTarget;
  document.getElementById('previewFrame').src = trigger?.getAttribute('data-src') || '';
});
document.getElementById('previewModal')?.addEventListener('hidden.bs.modal', () => {
  const frame = document.getElementById('previewFrame');
  if (frame) frame.src = '';
});
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
