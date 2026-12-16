<?php
/**
 * Vendor's sales history for their restaurant — who bought what, and how
 * much. Shows today's most recent 20 orders by default; for anything
 * further back (e.g. a full month), the vendor is expected to request it
 * from the BusNstay admin team rather than querying it here directly.
 *
 * GET /api/vendor/history?restaurant_id=...
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$claims = require_auth('vendor');
$restaurantId = $_GET['restaurant_id'] ?? null;
if (!$restaurantId) json_error('restaurant_id is required');

$pdo = get_db();
$owns = $pdo->prepare('SELECT id FROM restaurants WHERE id = ? AND owner_user_id = ?');
$owns->execute([$restaurantId, $claims['sub']]);
if (!$owns->fetch()) json_error('Forbidden', 403);

$stmt = $pdo->prepare(
    "SELECT o.id AS order_id, o.status, o.total_amount, o.created_at,
            u.full_name AS traveler_name, u.email AS traveler_email,
            p.provider_reference AS transaction_number
     FROM orders o
     JOIN users u ON u.id = o.traveler_id
     LEFT JOIN payments p ON p.order_id = o.id
     WHERE o.restaurant_id = ? AND o.created_at::date = CURRENT_DATE
     ORDER BY o.created_at DESC
     LIMIT 20"
);
$stmt->execute([$restaurantId]);
$orders = $stmt->fetchAll();

$totalStmt = $pdo->prepare(
    "SELECT COUNT(*) AS order_count, COALESCE(SUM(total_amount), 0) AS total_revenue
     FROM orders WHERE restaurant_id = ? AND created_at::date = CURRENT_DATE AND status NOT IN ('cancelled', 'refunded')"
);
$totalStmt->execute([$restaurantId]);
$totals = $totalStmt->fetch();

json_success(['orders' => $orders, 'today_order_count' => (int) $totals['order_count'], 'today_revenue' => (float) $totals['total_revenue']]);
