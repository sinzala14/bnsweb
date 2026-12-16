<?php
/** Log in with email + password, returns a 30-day JWT for subsequent requests. */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$in = body_input();
$email    = trim($in['email'] ?? '');
$password = $in['password'] ?? '';

if (!$email || !$password) {
    json_error('email and password are required');
}

$pdo = get_db();
$stmt = $pdo->prepare('SELECT * FROM users WHERE email = ?');
$stmt->execute([$email]);
$user = $stmt->fetch();

if (!$user || !password_verify($password, $user['password_hash'])) {
    json_error('Invalid email or password', 401);
}

if ($user['is_frozen']) {
    json_error('This account has been frozen. Contact BusNstay support for help.', 403);
}

$token = issue_jwt(['sub' => $user['id'], 'role' => $user['role']]);
unset($user['password_hash']);

// Vendors need their restaurant_id to fetch their order queue — a vendor
// user has exactly one restaurant in this build (one owner per restaurant).
if ($user['role'] === 'vendor') {
    $restStmt = $pdo->prepare('SELECT id FROM restaurants WHERE owner_user_id = ? LIMIT 1');
    $restStmt->execute([$user['id']]);
    $user['restaurant_id'] = $restStmt->fetchColumn() ?: null;
}

json_success(['user' => $user, 'token' => $token], 'Logged in');
