<?php
/**
 * Restaurant Code Login — lets an admin-created restaurant sign into the
 * Flutter Restaurant App using ONLY its unique Restaurant Code (e.g. RST-4K8P2M).
 *
 * POST /api/vendor/login-code
 * body: { restaurant_code: "RST-4K8P2M", firebase_device_token?: "..." }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$in = body_input();
$code = strtoupper(trim($in['restaurant_code'] ?? $in['code'] ?? ''));
$fcmToken = trim($in['firebase_device_token'] ?? '');

if ($code === '') {
    json_error('Restaurant code is required');
}

$pdo = get_db();
$stmt = $pdo->prepare(
    "SELECT r.id AS restaurant_id, r.name AS restaurant_name, r.approval_status, r.owner_user_id,
            r.login_code, u.id AS user_id, u.full_name, u.email, u.phone, u.role, u.is_frozen
     FROM restaurants r
     JOIN users u ON u.id = r.owner_user_id
     WHERE UPPER(r.login_code) = ?
     LIMIT 1"
);
$stmt->execute([$code]);
$row = $stmt->fetch();

if (!$row) {
    json_error('Invalid restaurant code. Check the code sent by BusNstay | Admin.', 401);
}

if (!empty($row['is_frozen'])) {
    json_error('This restaurant account is currently frozen. Contact BusNstay support.', 403);
}

if ($fcmToken !== '') {
    $pdo->prepare('UPDATE restaurants SET firebase_device_token = ? WHERE id = ?')
        ->execute([$fcmToken, $row['restaurant_id']]);
}

// Issue a 30-day vendor JWT tied to the restaurant's owner_user_id & restaurant_id
$token = issue_jwt([
    'sub'           => $row['user_id'],
    'role'          => 'vendor',
    'restaurant_id' => $row['restaurant_id'],
]);

json_success([
    'token' => $token,
    'user'  => [
        'id'              => $row['user_id'],
        'full_name'       => $row['restaurant_name'],
        'email'           => $row['email'],
        'phone'           => $row['phone'],
        'role'            => 'vendor',
        'restaurant_id'   => $row['restaurant_id'],
        'restaurant_name' => $row['restaurant_name'],
        'login_code'      => $row['login_code'],
    ],
], 'Signed in with restaurant code');
