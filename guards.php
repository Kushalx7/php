<?php
// guards.php — tiny auth helpers

if (session_status() === PHP_SESSION_NONE) { session_start(); }

/** Require the user to be logged in. Redirects to login.php if not. */
function require_login(): void {
  if (empty($_SESSION['user'])) {
    $_SESSION['flash_error'] = 'Please sign in first.';
    header('Location: login.php');
    exit;
  }
}

/** Require the user to have any of the allowed roles. */
function require_role(array $allowed): void {
  require_login();
  $role = $_SESSION['user']['role'] ?? null;
  if (!$role || !in_array($role, $allowed, true)) {
    http_response_code(403);
    echo '<!doctype html><meta charset="utf-8"><title>Forbidden</title>
          <div style="font-family:system-ui;margin:3rem auto;max-width:720px">
          <h1>403 — Forbidden</h1>
          <p>You don’t have access to this page.</p>
          <p><a href="index.php">Go back</a></p></div>';
    exit;
  }
}
