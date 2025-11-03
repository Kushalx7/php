<?php
// file-download.php — secure download for patient report attachments
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) session_start();
require __DIR__ . '/guards.php';
require_login();
require_once __DIR__ . '/config.php';

$user = $_SESSION['user'] ?? [];
if (($user['role'] ?? 'Guest') !== 'Patient') { http_response_code(403); exit('Forbidden'); }

$rid = (int)($_GET['id'] ?? 0);
if ($rid <= 0) { http_response_code(400); exit('Bad request'); }

// Map logged-in user -> patients.id
function ensure_patient_row_for_user(PDO $pdo, array $user): int {
  $email = strtolower(trim((string)($user['email'] ?? '')));
  $name  = trim((string)($user['name'] ?? ''));
  if ($email) {
    $s = $pdo->prepare("SELECT id FROM patients WHERE email=:e LIMIT 1");
    $s->execute([':e'=>$email]);
    if ($row=$s->fetch()) return (int)$row['id'];
  }
  $first = $name; $last = '';
  if (strpos($name, ' ') !== false) { [$first,$last] = preg_split('/\s+/', $name, 2); }
  $s = $pdo->prepare("SELECT id FROM patients WHERE first_name=:f AND last_name=:l LIMIT 1");
  $s->execute([':f'=>$first, ':l'=>$last]);
  if ($row=$s->fetch()) return (int)$row['id'];
  $ins = $pdo->prepare("INSERT INTO patients (first_name,last_name,email) VALUES (:f,:l,:e)");
  $ins->execute([':f'=>$first?:'Patient', ':l'=>$last, ':e'=>$email?:null]);
  return (int)$pdo->lastInsertId();
}

$pdo = $pdo ?? (function(){ require __DIR__.'/config.php'; return $pdo; })(); // in case
$pid = ensure_patient_row_for_user($pdo, $user);

// Find report and verify ownership
$st = $pdo->prepare("SELECT attachment_path, attachment_mime, patient_id FROM lab_reports WHERE id=:id LIMIT 1");
$st->execute([':id'=>$rid]);
$rep = $st->fetch(PDO::FETCH_ASSOC);
if (!$rep || (int)$rep['patient_id'] !== $pid) {
  http_response_code(404); exit('Not found');
}
$rel = ltrim((string)$rep['attachment_path'], '/');
if ($rel === '') { http_response_code(404); exit('No file'); }

$abs = rtrim(UPLOAD_DIR, '/').'/'.$rel;
if (!is_file($abs)) { http_response_code(404); exit('Missing file'); }

$mime = $rep['attachment_mime'] ?: (mime_content_type($abs) ?: 'application/octet-stream');
header('Content-Type: '.$mime);
header('Content-Length: '.filesize($abs));
header('Content-Disposition: attachment; filename="'.basename($abs).'"');
readfile($abs);
