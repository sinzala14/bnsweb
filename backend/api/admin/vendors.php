<?php
/**
 * Admin: onboard vendors/restaurants and list existing ones.
 * GET /api/admin/vendors    POST /api/admin/vendors
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$claims = require_auth('admin');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = $pdo->query(
        "SELECT r.id, r.name, r.is_open, r.avg_prep_minutes, s.name AS stop_name, u.full_name AS owner_name, u.phone AS owner_phone
         FROM restaurants r JOIN stops s ON s.id = r.stop_id JOIN users u ON u.id = r.owner_user_id
         ORDER BY r.name"
    )->fetchAll();
    json_success($rows);
}

// POST: create vendor user + restaurant in one step
$in = body_input();
$required = ['full_name', 'email', 'phone', 'password', 'restaurant_name', 'stop_id'];
foreach ($required as $f) {
    if (empty($in[$f])) json_error("$f is required");
}

$pdo->beginTransaction();
try {
    $userStmt = $pdo->prepare(
        "INSERT INTO users (full_name, phone, email, password_hash, role) VALUES (?, ?, ?, ?, 'vendor') RETURNING id"
    );
    $userStmt->execute([$in['full_name'], $in['phone'], $in['email'], password_hash($in['password'], PASSWORD_BCRYPT)]);
    $ownerId = $userStmt->fetchColumn();

    $restStmt = $pdo->prepare(
        'INSERT INTO restaurants (owner_user_id, name, description, stop_id, latitude, longitude, avg_prep_minutes)
         VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id'
    );
    $restStmt->execute([
        $ownerId, $in['restaurant_name'], $in['description'] ?? null, $in['stop_id'],
        $in['latitude'] ?? null, $in['longitude'] ?? null, $in['avg_prep_minutes'] ?? 15,
    ]);
    $restaurantId = $restStmt->fetchColumn();

    $pdo->commit();
    json_success(['restaurant_id' => $restaurantId, 'owner_id' => $ownerId], 'Vendor onboarded');
} catch (Exception $e) {
    $pdo->rollBack();
    json_error('Could not onboard vendor: ' . $e->getMessage(), 400);
}
