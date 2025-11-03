<?php
require __DIR__ . '/config.php';

$users = [
  ['name' => 'Admin User',   'email' => 'admin@clinicapp.local',   'pass' => 'admin123',  'role' => 'Admin'],
  ['name' => 'Dr. Demo',     'email' => 'doctor@clinicapp.local',  'pass' => 'doctor123', 'role' => 'Doctor'],
  ['name' => 'Patient Demo', 'email' => 'patient@clinicapp.local', 'pass' => 'patient123','role' => 'Patient'],
];

$sql = "INSERT INTO users (name, email, password_hash, role)
        VALUES (:name, :email, :password_hash, :role)
        ON DUPLICATE KEY UPDATE name=VALUES(name), role=VALUES(role)";
$stmt = $pdo->prepare($sql);

foreach ($users as $u) {
  $stmt->execute([
    ':name' => $u['name'],
    ':email' => strtolower($u['email']),
    ':password_hash' => password_hash($u['pass'], PASSWORD_DEFAULT),
    ':role' => $u['role'],
  ]);
}

echo "Seeded Admin, Doctor & Patient.";
