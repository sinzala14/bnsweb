<?php
/**
 * Save Firebase Cloud Messaging (FCM) device token for a restaurant so it
 * receives instant background push notifications when admin approves an order.
 *
 * POST /api/vendor/device-token
 * body: { restaurant_id, firebase_device_token }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$claims = require_auth('vendor');
$in = body_input();
$restaurantId = trim($in['restaurant_id'] ?? ($claims['restaurant_id'] ?? ''));
$fcmToken     = trim($in['firebase_device_token'] ?? '');

if ($restaurantId === '' || $fcmToken === '') {
    json_error('restaurant_id and firebase_device_token are required');
}

$pdo = get_db();
$owns = $pdo->prepare('SELECT id FROM restaurants WHERE id = ? AND owner_user_id = ?');
$owns->execute([$restaurantId, $claims['sub']]);
if (!$owns->fetch()) {
    json_error('Forbidden', 403);
}

$pdo->prepare('UPDATE restaurants SET firebase_device_token = ? WHERE id = ?')
    ->execute([$fcmToken, $restaurantId]);
$pdo->prepare('UPDATE users SET firebase_device_token = ? WHERE id = ?')
    ->execute([$fcmToken, $claims['sub']]);

json_success(['saved' => true], 'Device token saved');
