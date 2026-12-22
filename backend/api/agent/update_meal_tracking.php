<?php
/**
 * Update meal tracking on behalf of the restaurant (either order-wide kitchen/pickup
 * stage OR an individual meal item's preparation / availability status).
 *
 * PATCH /api/agent/meal-tracking
 * body (order-wide): { order_id, stage: "preparing" | "ready" | "out_for_delivery", note? }
 * body (per-meal):   { order_id, order_item_id, meal_status?: "preparing"|"ready"|"unavailable", is_available?: bool }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/agent_dispatch.php';

$claims = require_auth('agent');
$in = body_input();
$orderId     = trim((string) ($in['order_id'] ?? ''));
$orderItemId = trim((string) ($in['order_item_id'] ?? ''));
$stage       = trim((string) ($in['stage'] ?? ''));
$noteInput   = trim((string) ($in['note'] ?? ''));

if ($orderId === '') {
    json_error('order_id is required');
}

$pdo = get_db();
ensure_agent_dispatch_schema($pdo);

$oStmt = $pdo->prepare(
    "SELECT o.id, o.status, o.delivery_status, o.assigned_agent_id,
            r.name AS restaurant_name, r.firebase_device_token AS rest_token,
            ag.full_name AS agent_name, ag.agent_number
     FROM orders o
     JOIN restaurants r ON r.id = o.restaurant_id
     LEFT JOIN users ag ON ag.id = o.assigned_agent_id
     WHERE o.id = ?
     LIMIT 1"
);
$oStmt->execute([$orderId]);
$order = $oStmt->fetch();
if (!$order) {
    json_error('Order not found', 404);
}
if ($order['assigned_agent_id'] !== $claims['sub']) {
    json_error('This order is not assigned to you.', 403);
}
if (in_array($order['delivery_status'], ['delivered', 'failed'], true)) {
    json_error('Delivery has already been completed for this order.');
}

$agentTag = 'Agent #' . ($order['agent_number'] ?? '?') . ' (' . ($order['agent_name'] ?? 'Agent') . ')';

// Mode 1: Individual meal item tracking / availability update on behalf of restaurant
if ($orderItemId !== '') {
    $itStmt = $pdo->prepare('SELECT id, item_name, meal_status, is_available_at_delivery FROM order_items WHERE id = ? AND order_id = ?');
    $itStmt->execute([$orderItemId, $orderId]);
    $item = $itStmt->fetch();
    if (!$item) {
        json_error('Meal item not found on this order', 404);
    }

    $newAvailable = array_key_exists('is_available', $in)
        ? (bool) $in['is_available']
        : (bool) $item['is_available_at_delivery'];

    $newMealStatus = trim((string) ($in['meal_status'] ?? $item['meal_status']));
    if (!$newAvailable) {
        $newMealStatus = 'unavailable';
    } elseif ($newMealStatus === 'unavailable') {
        $newMealStatus = $order['status'] === 'ready' ? 'ready' : ($order['status'] === 'preparing' ? 'preparing' : 'pending');
    }
    if (!in_array($newMealStatus, ['pending', 'preparing', 'ready', 'unavailable'], true)) {
        json_error('Invalid meal_status');
    }

    $pdo->prepare(
        'UPDATE order_items SET meal_status = ?, is_available_at_delivery = ? WHERE id = ? AND order_id = ?'
    )->execute([$newMealStatus, $newAvailable ? 'true' : 'false', $orderItemId, $orderId]);

    // Auto-sync order kitchen status if all available meals reached preparing or ready
    $allStmt = $pdo->prepare('SELECT meal_status, is_available_at_delivery FROM order_items WHERE order_id = ?');
    $allStmt->execute([$orderId]);
    $allItems = $allStmt->fetchAll();
    $availMeals = array_values(array_filter($allItems, static fn($m) => (bool) $m['is_available_at_delivery']));

    $newOrderStatus = $order['status'];
    if ($availMeals) {
        $allReady = count(array_filter($availMeals, static fn($m) => $m['meal_status'] === 'ready')) === count($availMeals);
        $anyPrepOrReady = count(array_filter($availMeals, static fn($m) => in_array($m['meal_status'], ['preparing', 'ready'], true))) > 0;

        if ($allReady && in_array($order['status'], ['confirmed', 'preparing'], true)) {
            $newOrderStatus = 'ready';
        } elseif ($anyPrepOrReady && $order['status'] === 'confirmed') {
            $newOrderStatus = 'preparing';
        }
    }

    if ($newOrderStatus !== $order['status']) {
        $pdo->prepare('UPDATE orders SET status = ?, updated_at = now() WHERE id = ?')
            ->execute([$newOrderStatus, $orderId]);
        $pdo->prepare('INSERT INTO order_status_history (order_id, status, changed_by, note) VALUES (?, ?, ?, ?)')
            ->execute([$orderId, $newOrderStatus, $claims['sub'], "Meal status updated to {$newOrderStatus} by {$agentTag} on behalf of restaurant"]);
    }

    json_success([
        'order_id'       => $orderId,
        'order_item_id'  => $orderItemId,
        'meal_status'    => $newMealStatus,
        'is_available'   => $newAvailable,
        'order_status'   => $newOrderStatus,
    ], 'Meal tracking updated');
}

// Mode 2: Order-wide meal tracking on behalf of restaurant
if (!in_array($stage, ['preparing', 'ready', 'out_for_delivery'], true)) {
    json_error('stage must be preparing, ready, or out_for_delivery');
}

$pdo->beginTransaction();
try {
    if ($stage === 'preparing') {
        $pdo->prepare("UPDATE orders SET status = 'preparing', updated_at = now() WHERE id = ?")
            ->execute([$orderId]);
        $pdo->prepare("UPDATE order_items SET meal_status = 'preparing' WHERE order_id = ? AND is_available_at_delivery = true")
            ->execute([$orderId]);
        $histNote = "Meal preparation started — updated by {$agentTag} on behalf of {$order['restaurant_name']}";
        if ($noteInput !== '') $histNote .= ' — ' . $noteInput;
        $pdo->prepare("INSERT INTO order_status_history (order_id, status, changed_by, note) VALUES (?, 'preparing', ?, ?)")
            ->execute([$orderId, $claims['sub'], $histNote]);
        $finalOrderStatus = 'preparing';
        $finalDeliveryStatus = $order['delivery_status'];
    } elseif ($stage === 'ready') {
        $pdo->prepare("UPDATE orders SET status = 'ready', updated_at = now() WHERE id = ?")
            ->execute([$orderId]);
        $pdo->prepare("UPDATE order_items SET meal_status = 'ready' WHERE order_id = ? AND is_available_at_delivery = true")
            ->execute([$orderId]);
        $histNote = "Meal marked Ready by {$agentTag} on behalf of {$order['restaurant_name']}";
        if ($noteInput !== '') $histNote .= ' — ' . $noteInput;
        $pdo->prepare("INSERT INTO order_status_history (order_id, status, changed_by, note) VALUES (?, 'ready', ?, ?)")
            ->execute([$orderId, $claims['sub'], $histNote]);
        $finalOrderStatus = 'ready';
        $finalDeliveryStatus = $order['delivery_status'];
    } else {
        // out_for_delivery: agent picked up meal from kitchen and is heading to bus stop
        $nextKitchen = in_array($order['status'], ['confirmed', 'preparing'], true) ? 'ready' : $order['status'];
        $pdo->prepare("UPDATE orders SET status = ?, delivery_status = 'out_for_delivery', updated_at = now() WHERE id = ?")
            ->execute([$nextKitchen, $orderId]);
        $pdo->prepare("UPDATE order_items SET meal_status = 'ready' WHERE order_id = ? AND is_available_at_delivery = true")
            ->execute([$orderId]);
        $histNote = "Collected from {$order['restaurant_name']} by {$agentTag} — out for bus stop delivery";
        if ($noteInput !== '') $histNote .= ' — ' . $noteInput;
        $pdo->prepare("INSERT INTO order_status_history (order_id, status, changed_by, note) VALUES (?, ?, ?, ?)")
            ->execute([$orderId, $nextKitchen, $claims['sub'], $histNote]);
        $finalOrderStatus = $nextKitchen;
        $finalDeliveryStatus = 'out_for_delivery';
    }

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    json_error('Could not update meal tracking: ' . $e->getMessage(), 500);
}

json_success([
    'order_id'        => $orderId,
    'status'          => $finalOrderStatus,
    'delivery_status' => $finalDeliveryStatus,
], 'Meal tracking updated');
