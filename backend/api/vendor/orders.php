<?php
/** Vendor's incoming order queue. Defaults to today's orders unless a
 * specific date is requested.
 * GET /api/vendor/orders?restaurant_id=...&date=YYYY-MM-DD
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/eta_alerts.php';

$claims = require_auth('vendor');
$restaurantId = $_GET['restaurant_id'] ?? null;
$date = $_GET['date'] ?? date('Y-m-d');
if (!$restaurantId) json_error('restaurant_id is required');

$pdo = get_db();
try {
    dispatch_due_eta_alerts($pdo, false);
} catch (Throwable $e) {
    error_log('[ETA ALERTS VENDOR POLL] ' . $e->getMessage());
}
// Confirm the vendor owns this restaurant
$owns = $pdo->prepare('SELECT id FROM restaurants WHERE id = ? AND owner_user_id = ?');
$owns->execute([$restaurantId, $claims['sub']]);
if (!$owns->fetch()) json_error('Forbidden', 403);

$stmt = $pdo->prepare(
    "SELECT o.id, o.status, o.estimated_arrival, o.eta_source, o.bus_name, o.customer_time_track,
            o.order_summary, o.subtotal, o.fee_type, o.fee_amount, o.total_amount,
            o.special_instructions, o.created_at,
            u.full_name AS traveler_name, u.phone AS traveler_phone
     FROM orders o
     JOIN users u ON u.id = o.traveler_id
     WHERE o.restaurant_id = ?
       AND o.status NOT IN ('cancelled','refunded')
       AND NOT (o.status = 'placed' AND o.approval_code IS NOT NULL)
       AND o.created_at::date = ?
     ORDER BY o.estimated_arrival ASC"
);
$stmt->execute([$restaurantId, $date]);
$orders = $stmt->fetchAll();

foreach ($orders as &$o) {
    $itemsStmt = $pdo->prepare('SELECT item_name, quantity FROM order_items WHERE order_id = ?');
    $itemsStmt->execute([$o['id']]);
    $o['items'] = $itemsStmt->fetchAll();

    // Safe Zone / Danger Zone — computed here so every client (Flutter,
    // admin portal) shows the same badge without duplicating the rule.
    // Safe: from 30 minutes before ETA up to ETA. Danger: after ETA.
    $etaTimestamp = strtotime($o['estimated_arrival']);
    $secondsUntilEta = $etaTimestamp - time();
    if ($secondsUntilEta < 0) {
        $o['zone'] = 'danger';
    } elseif ($secondsUntilEta <= 1800) {
        $o['zone'] = 'safe';
    } else {
        $o['zone'] = 'none';
    }
    $o['seconds_until_eta'] = $secondsUntilEta;
}

json_success($orders);
