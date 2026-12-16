<?php
/** Live order tracking for the traveler app. GET /api/orders/track?order_id=... */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$claims = require_auth();
$orderId = $_GET['order_id'] ?? null;
if (!$orderId) json_error('order_id is required');

$pdo = get_db();
$stmt = $pdo->prepare(
    'SELECT o.*, r.name AS restaurant_name, r.avg_prep_minutes, s.name AS stop_name
     FROM orders o
     JOIN restaurants r ON r.id = o.restaurant_id
     JOIN stops s ON s.id = o.stop_id
     WHERE o.id = ?'
);
$stmt->execute([$orderId]);
$order = $stmt->fetch();
if (!$order) json_error('Order not found', 404);

$itemsStmt = $pdo->prepare('SELECT item_name, unit_price, quantity, line_total FROM order_items WHERE order_id = ?');
$itemsStmt->execute([$orderId]);
$order['items'] = $itemsStmt->fetchAll();

$historyStmt = $pdo->prepare('SELECT status, note, created_at FROM order_status_history WHERE order_id = ? ORDER BY created_at');
$historyStmt->execute([$orderId]);
$order['status_history'] = $historyStmt->fetchAll();

json_success($order);
