<?php
// auth.php — DB-backed login (Admin / Doctor / Patient)
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require __DIR__ . '/config.php';

function fail($msg) {
  $_SESSION['flash_error'] = $msg;
  header('Location: login.php');
  exit;
}

/* CSRF */
if (empty($_POST['csrf']) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
  fail('Invalid request. Please try again.');
}

/* Inputs */
$email = strtolower(trim($_POST['email'] ?? ''));
$pw    = (string)($_POST['password'] ?? '');
if ($email === '' || $pw === '') {
  fail('Please fill in all fields.');
}

/* Simple per-session rate limiting */
$_SESSION['login_attempts'] = ($_SESSION['login_attempts'] ?? 0);
if ($_SESSION['login_attempts'] >= 10) {
  fail('Too many attempts. Please wait and try again.');
}

/* Look up user in DB — include avatar column ✅ */
$stmt = $pdo->prepare("
  SELECT id, name, email, password_hash, role, status, avatar
  FROM users
  WHERE email = :email
  LIMIT 1
");
$stmt->execute([':email' => $email]);
$user = $stmt->fetch();

/* Validate credentials */
if (!$user || $user['status'] !== 'active' || !password_verify($pw, $user['password_hash'])) {
  $_SESSION['login_attempts']++;
  fail('Invalid email or password.');
}

/* Allow only known roles */
if (!in_array($user['role'], ['Admin','Doctor','Patient'], true)) {
  fail('This role is not allowed.');
}

/* Success */
$_SESSION['login_attempts'] = 0;
session_regenerate_id(true);

/* ✅ Store avatar in session */
$_SESSION['user'] = [
  'id'          => (int)$user['id'],
  'email'       => $user['email'],
  'name'        => $user['name'],
  'role'        => $user['role'],
  'avatar'      => $user['avatar'] ?? null,  // <-- Added this line
  'signed_in_at'=> time(),
];

/* Compatibility alias for your header */
$_SESSION['role'] = $user['role'];

/* Optional: redirect back to originally requested page */
$dest = $_SESSION['redirect_to'] ?? null;
unset($_SESSION['redirect_to']);
if ($dest && preg_match('~^/[a-zA-Z0-9/_\-\.]*$~', (string)$dest)) {
  header('Location: ' . $dest);
  exit;
}

/* Redirect by role */
if ($user['role'] === 'Admin') {
  header('Location: admin-dashboard.php');
} elseif ($user['role'] === 'Doctor') {
  header('Location: doctor-dashboard.php');
} else {
  // Patient
  header('Location: index.php');
}
exit;
