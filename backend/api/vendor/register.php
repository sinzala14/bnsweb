<?php
/**
 * Public restaurant self-registration — no login required, since the
 * vendor doesn't have an account yet. Creates the vendor's user account
 * and their restaurant in 'pending' status; it won't appear to travelers
 * until an admin approves it (see admin/pending_restaurants.php).
 *
 * POST /api/vendor/register
 * body: { full_name, email, phone, password, restaurant_name, description?, stop_id }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$in = body_input();
$required = ['full_name', 'email', 'phone', 'password', 'restaurant_name', 'stop_id'];
foreach ($required as $f) {
    if (empty($in[$f])) json_error("$f is required");
}
if (!filter_var($in['email'], FILTER_VALIDATE_EMAIL)) json_error('A valid email is required');
if (strlen($in['password']) < 6) json_error('Password must be 6+ characters');

$pdo = get_db();

$exists = $pdo->prepare('SELECT id FROM users WHERE email = ?');
$exists->execute([$in['email']]);
if ($exists->fetch()) json_error('An account with this email already exists', 409);

$pdo->beginTransaction();
try {
    $userStmt = $pdo->prepare(
        "INSERT INTO users (full_name, phone, email, password_hash, role) VALUES (?, ?, ?, ?, 'vendor') RETURNING id"
    );
    $userStmt->execute([$in['full_name'], $in['phone'], $in['email'], password_hash($in['password'], PASSWORD_BCRYPT)]);
    $ownerId = $userStmt->fetchColumn();

    $restStmt = $pdo->prepare(
        "INSERT INTO restaurants (owner_user_id, name, description, stop_id, approval_status)
         VALUES (?, ?, ?, ?, 'pending') RETURNING id"
    );
    $restStmt->execute([$ownerId, $in['restaurant_name'], $in['description'] ?? null, $in['stop_id']]);
    $restaurantId = $restStmt->fetchColumn();

    $pdo->commit();

    $token = issue_jwt(['sub' => $ownerId, 'role' => 'vendor']);
    json_success([
        'token' => $token,
        'restaurant_id' => $restaurantId,
        'approval_status' => 'pending',
    ], 'Registration submitted — an admin will review your restaurant before it goes live.');
} catch (Exception $e) {
    $pdo->rollBack();
    json_error('Could not complete registration: ' . $e->getMessage(), 400);
}
