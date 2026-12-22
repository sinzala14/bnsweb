<?php
/**
 * Live order status JSON endpoint for order-web/track.php auto-refresh.
 * GET /api/order_status.php?order_id=<UUID>
 * Never returns approval_code.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../../backend/includes/agent_dispatch.php';

header('Content-Type: application/json');

$orderId = trim($_GET['order_id'] ?? '');
if ($orderId === '' || !preg_match('/^[0-9a-f-]{36}$/i', $orderId)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Valid order_id is required']);
    exit;
}

$pdo = order_db();
ensure_agent_dispatch_schema($pdo);
$stmt = $pdo->prepare(
    "SELECT o.id, o.status, o.delivery_status, o.delivery_failure_reason,
            o.estimated_arrival, o.total_amount,
            o.approved_at, o.updated_at, p.status AS payment_status
     FROM orders o
     LEFT JOIN payments p ON p.order_id = o.id
     WHERE o.id = ?
     LIMIT 1"
);
$stmt->execute([$orderId]);
$order = $stmt->fetch();

if (!$order) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Order not found']);
    exit;
}

echo json_encode([
    'success' => true,
    'order'   => $order,
]);
