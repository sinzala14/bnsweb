<?php
/** Register a traveler or vendor account. Login is email-based. */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$in = body_input();
$fullName = trim($in['full_name'] ?? '');
$email    = trim($in['email'] ?? '');
$phone    = trim($in['phone'] ?? '');
$password = $in['password'] ?? '';
$role     = in_array($in['role'] ?? '', ['traveler', 'vendor']) ? $in['role'] : 'traveler';

if (!$fullName || !$email || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$phone || strlen($password) < 6) {
    json_error('full_name, a valid email, phone, and a password of 6+ characters are required');
}

$pdo = get_db();

$exists = $pdo->prepare('SELECT id FROM users WHERE email = ?');
$exists->execute([$email]);
if ($exists->fetch()) {
    json_error('An account with this email already exists', 409);
}

$stmt = $pdo->prepare(
    'INSERT INTO users (full_name, phone, email, password_hash, role)
     VALUES (?, ?, ?, ?, ?) RETURNING id, full_name, phone, email, role'
);
$stmt->execute([$fullName, $phone, $email, password_hash($password, PASSWORD_BCRYPT), $role]);
$user = $stmt->fetch();

// 30-day session — see JWT_TTL_SECONDS in config.php. The Flutter app
// stores this token + an explicit expiry locally so the traveler stays
// signed in for a month without re-entering their password.
$token = issue_jwt(['sub' => $user['id'], 'role' => $user['role']]);

json_success(['user' => $user, 'token' => $token], 'Account created');
