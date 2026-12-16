<?php
/**
 * One-tap vendor status update: placed/confirmed -> preparing -> ready -> picked_up.
 * On picked_up, marks payment paid_out (and triggers automated payout only for
 * automated gateway charges; manual WhatsApp / admin-approved orders are settled directly).
 *
 * PATCH /api/orders/status   body: { order_id, status, note? }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../modules/payment/PaymentGateway.php';

$claims = require_auth('vendor');
$in = body_input();
$orderId = $in['order_id'] ?? null;
$newStatus = $in['status'] ?? null;

$allowed = ['confirmed', 'preparing', 'ready', 'picked_up', 'cancelled'];
if (!$orderId || !in_array($newStatus, $allowed, true)) {
    json_error('order_id and a valid status are required');
}

$pdo = get_db();
$stmt = $pdo->prepare(
    'SELECT o.id, o.total_amount, o.commission_amount, o.approval_code, r.owner_user_id, p.method AS payment_method
     FROM orders o
     JOIN restaurants r ON r.id = o.restaurant_id
     LEFT JOIN payments p ON p.order_id = o.id
     WHERE o.id = ?'
);
$stmt->execute([$orderId]);
$order = $stmt->fetch();
if (!$order) json_error('Order not found', 404);
if ($order['owner_user_id'] !== $claims['sub']) json_error('Forbidden', 403);

$pdo->prepare('UPDATE orders SET status = ?, updated_at = now() WHERE id = ?')->execute([$newStatus, $orderId]);
$pdo->prepare('INSERT INTO order_status_history (order_id, status, changed_by, note) VALUES (?, ?, ?, ?)')
    ->execute([$orderId, $newStatus, $claims['sub'], $in['note'] ?? null]);

if ($newStatus === 'picked_up') {
    $payout = (float) $order['total_amount'] - (float) $order['commission_amount'];
    $method = (string) ($order['payment_method'] ?? 'whatsapp');

    // Only attempt automated provider payout if not a manual admin-approved web order
    if (empty($order['approval_code']) && $method !== 'whatsapp') {
        try {
            $provider = PaymentGateway::forMethod($method);
            $provider->payoutVendor($claims['sub'], $payout);
        } catch (Throwable $e) {
            error_log('[PAYOUT WARNING] Order ' . $orderId . ': ' . $e->getMessage());
        }
    }

    $pdo->prepare("UPDATE payments SET status = 'paid_out', updated_at = now() WHERE order_id = ?")->execute([$orderId]);
}

json_success(['order_id' => $orderId, 'status' => $newStatus], 'Status updated');
