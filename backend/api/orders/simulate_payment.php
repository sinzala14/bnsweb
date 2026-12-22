<?php
/**
 * DEMO ONLY — stands in for the payment provider webhook (payment_webhook.php)
 * so the traveler app can show a full confirmed-order flow without a live
 * Mobile Money integration. Remove before any real deployment; the real
 * path is the payment provider webhook verifying payment server-side.
 *
 * PATCH /api/orders/simulate-payment   body: { order_id }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/agent_dispatch.php';

$claims = require_auth();
$in = body_input();
$orderId = $in['order_id'] ?? null;
if (!$orderId) json_error('order_id is required');

$pdo = get_db();
$pdo->prepare("UPDATE payments SET status = 'held_escrow', updated_at = now() WHERE order_id = ?")->execute([$orderId]);
$pdo->prepare("UPDATE orders SET status = 'confirmed', updated_at = now() WHERE id = ? AND status = 'placed'")->execute([$orderId]);
$pdo->prepare("INSERT INTO order_status_history (order_id, status, note) VALUES (?, 'confirmed', 'Payment confirmed (demo simulation)')")->execute([$orderId]);

assign_stop_agent_to_orders($pdo, [(string) $orderId], true);

json_success([], 'Payment simulated — order confirmed');
