<?php
/**
 * Manual "delay update" — traveler (or admin) adjusts the ETA when the bus
 * runs late. MVP approach per project plan; v2 can auto-correct from live
 * bus GPS via the GOOGLE MAPS PLACEHOLDER helpers in integrations.php.
 *
 * PATCH /api/orders/eta   body: { order_id, new_eta (ISO8601), reason? }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/integrations.php';

$claims = require_auth();
$in = body_input();
$orderId = $in['order_id'] ?? null;
$newEta  = $in['new_eta'] ?? null;

if (!$orderId || !$newEta) json_error('order_id and new_eta are required');

$pdo = get_db();
$stmt = $pdo->prepare('SELECT id, estimated_arrival, restaurant_id FROM orders WHERE id = ?');
$stmt->execute([$orderId]);
$order = $stmt->fetch();
if (!$order) json_error('Order not found', 404);

$pdo->prepare(
    'INSERT INTO eta_updates (order_id, previous_eta, new_eta, updated_by, reason) VALUES (?, ?, ?, ?, ?)'
)->execute([$orderId, $order['estimated_arrival'], $newEta, $claims['sub'], $in['reason'] ?? null]);

$pdo->prepare('UPDATE orders SET estimated_arrival = ?, last_eta_update = now(), updated_at = now() WHERE id = ?')
    ->execute([$newEta, $orderId]);

// FIREBASE PLACEHOLDER: notify the vendor's device that the traveler's ETA changed,
// so the kitchen can re-time when to start/pause preparation.
// firebase_send_push($vendorDeviceToken, 'ETA updated', "Order #$orderId new ETA: $newEta");

json_success(['order_id' => $orderId, 'new_eta' => $newEta], 'ETA updated');
