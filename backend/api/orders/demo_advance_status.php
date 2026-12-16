<?php
/**
 * DEMO ONLY — advances an order one step (confirmed -> preparing -> ready ->
 * picked_up) without vendor auth, so a single presenter can drive both the
 * traveler and "kitchen" sides of a live demo. Remove before any real
 * deployment; the real path is PATCH /api/orders/status with vendor auth
 * (see vendor/update_order_status.php).
 *
 * PATCH /api/orders/demo-advance-status   body: { order_id }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';

$in = body_input();
$orderId = $in['order_id'] ?? null;
if (!$orderId) json_error('order_id is required');

$flow = ['confirmed' => 'preparing', 'preparing' => 'ready', 'ready' => 'picked_up'];

$pdo = get_db();
$stmt = $pdo->prepare('SELECT status FROM orders WHERE id = ?');
$stmt->execute([$orderId]);
$order = $stmt->fetch();
if (!$order) json_error('Order not found', 404);

$next = $flow[$order['status']] ?? null;
if (!$next) json_error('Order is already at "' . $order['status'] . '"');

$pdo->prepare('UPDATE orders SET status = ?, updated_at = now() WHERE id = ?')->execute([$next, $orderId]);
$pdo->prepare("INSERT INTO order_status_history (order_id, status, note) VALUES (?, ?, 'Advanced via demo control')")->execute([$orderId, $next]);

json_success(['status' => $next], "Order advanced to $next");
