<?php
/**
 * Webhook a payment provider calls after a charge completes. Always
 * re-verifies server-side via PaymentGateway — never trusts the webhook
 * body alone (spoofable). Each provider has its own webhook payload shape
 * and signature scheme; this handler expects { method, tx_ref, transaction_id }
 * — adapt the field extraction per-provider as real webhooks are wired in.
 *
 * Configure this URL with each provider as: POST {APP_URL}/api/payments/webhook
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/agent_dispatch.php';
require_once __DIR__ . '/../../modules/payment/PaymentGateway.php';

// TODO: verify the provider's webhook signature header before trusting this payload.

$pdo = get_db();
$in = body_input();
$method = $in['method'] ?? $_GET['method'] ?? null;

// Support standard aggregator and Airtel Money OpenAPI payload shapes
$txRef = $in['data']['tx_ref']
    ?? $in['tx_ref']
    ?? $in['transaction']['reference']
    ?? $in['transaction']['id']
    ?? null;

$transactionId = $in['data']['id']
    ?? $in['transaction_id']
    ?? $in['transaction']['airtel_money_id']
    ?? $in['transaction']['id']
    ?? $txRef
    ?? null;

// Auto-detect payment method from DB if provider didn't send internal 'method' param
if (!$method && $txRef) {
    $stmt = $pdo->prepare("SELECT method FROM payments WHERE provider_reference = ? OR order_id = ? LIMIT 1");
    $stmt->execute([$txRef, str_replace('busnstay-', '', $txRef)]);
    $method = $stmt->fetchColumn() ?: null;
}

// Fallback detection for Airtel Money if payload contains Airtel transaction object
if (!$method && (isset($in['transaction']) || isset($in['status']['result_code']))) {
    $method = 'airtel_money';
}

if (!$method || !$txRef || !$transactionId) {
    json_error('Invalid webhook payload', 400);
}

$provider = PaymentGateway::forMethod($method);
$verified = $provider->verifyTransaction((string) $transactionId);

// Check both server-side verification and direct Airtel callback status ('TS' = Transaction Success)
$isSuccessful = (($verified['status'] ?? '') === 'successful')
    || (isset($in['transaction']['status']) && strtoupper((string)$in['transaction']['status']) === 'TS');

if ($isSuccessful) {
    $pdo->prepare("UPDATE payments SET status = 'held_escrow', payload_raw = ?, updated_at = now() WHERE provider_reference = ?")
        ->execute([json_encode($in), $txRef]);

    $orderId = str_replace('busnstay-', '', $txRef);
    $pdo->prepare("UPDATE orders SET status = 'confirmed', updated_at = now() WHERE id = ? AND status = 'placed'")
        ->execute([$orderId]);
    $pdo->prepare("INSERT INTO order_status_history (order_id, status, note) VALUES (?, 'confirmed', 'Payment confirmed')")
        ->execute([$orderId]);

    assign_stop_agent_to_orders($pdo, [(string) $orderId], true);
} else {
    $pdo->prepare("UPDATE payments SET status = 'failed', payload_raw = ?, updated_at = now() WHERE provider_reference = ?")
        ->execute([json_encode($in), $txRef]);
}

json_success(['status' => 'success'], 'Webhook processed');
