<?php
/**
 * Assigned orders queue & delivery history for the signed-in Stop Agent.
 *
 * GET /api/agent/orders?filter=active|completed|all&date=YYYY-MM-DD
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/agent_dispatch.php';
require_once __DIR__ . '/../../includes/eta_alerts.php';

$claims = require_auth('agent');
$filter = strtolower(trim($_GET['filter'] ?? 'active'));
$date   = trim($_GET['date'] ?? date('Y-m-d'));

$pdo = get_db();
ensure_agent_dispatch_schema($pdo);
try {
    dispatch_due_eta_alerts($pdo, false);
} catch (Throwable $e) {
    error_log('[ETA ALERTS AGENT POLL] ' . $e->getMessage());
}

$sql =
    "SELECT o.id, o.checkout_group, o.status, o.delivery_status,
            o.delivery_failure_reason, o.customer_complaint,
            o.assigned_at, o.delivered_at, o.estimated_arrival, o.eta_source,
            o.bus_name, o.seat_number, o.order_summary,
            o.subtotal, o.fee_amount, o.platform_fee, o.bag_fee, o.bag_count, o.total_amount,
            o.special_instructions, o.created_at,
            r.id AS restaurant_id, r.name AS restaurant_name,
            s.id AS stop_id, s.name AS stop_name,
            u.full_name AS traveler_name, u.phone AS traveler_phone
     FROM orders o
     JOIN restaurants r ON r.id = o.restaurant_id
     JOIN stops s ON s.id = o.stop_id
     JOIN users u ON u.id = o.traveler_id
     WHERE o.assigned_agent_id = ?
       AND o.status NOT IN ('placed', 'cancelled', 'refunded')";

$params = [$claims['sub']];

if ($filter === 'active') {
    $sql .= " AND o.delivery_status IN ('pending', 'out_for_delivery')
              AND o.status IN ('confirmed', 'preparing', 'ready')
              ORDER BY o.estimated_arrival ASC, o.created_at ASC";
} elseif ($filter === 'completed') {
    $sql .= " AND o.delivery_status IN ('delivered', 'failed')
              AND COALESCE(o.delivered_at, o.updated_at, o.created_at)::date = ?
              ORDER BY COALESCE(o.delivered_at, o.updated_at) DESC";
    $params[] = $date;
} else {
    $sql .= " AND (
                o.delivery_status IN ('pending', 'out_for_delivery')
                OR COALESCE(o.delivered_at, o.created_at)::date = ?
              )
              ORDER BY
                CASE WHEN o.delivery_status IN ('pending', 'out_for_delivery') THEN 0 ELSE 1 END,
                o.estimated_arrival ASC";
    $params[] = $date;
}

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll();

$itemsStmt = $pdo->prepare(
    "SELECT id, menu_item_id, item_name, unit_price, quantity, line_total,
            meal_status, is_available_at_delivery, customer_complaint
     FROM order_items
     WHERE order_id = ?
     ORDER BY item_name ASC"
);

foreach ($orders as &$o) {
    $itemsStmt->execute([$o['id']]);
    $items = $itemsStmt->fetchAll();
    foreach ($items as &$it) {
        $it['quantity'] = (int) $it['quantity'];
        $it['unit_price'] = (float) $it['unit_price'];
        $it['line_total'] = (float) $it['line_total'];
        $it['is_available_at_delivery'] = (bool) $it['is_available_at_delivery'];
    }
    unset($it);
    $o['items'] = $items;

    $etaTimestamp = strtotime((string) $o['estimated_arrival']);
    $secondsUntilEta = $etaTimestamp - time();
    if ($secondsUntilEta < 0) {
        $o['zone'] = 'danger';
    } elseif ($secondsUntilEta <= 1800) {
        $o['zone'] = 'safe';
    } else {
        $o['zone'] = 'none';
    }
    $o['seconds_until_eta'] = $secondsUntilEta;
    $o['total_amount'] = (float) $o['total_amount'];
    $o['subtotal'] = (float) ($o['subtotal'] ?? 0);
    $o['fee_amount'] = (float) ($o['fee_amount'] ?? 0);
}
unset($o);

json_success($orders);
