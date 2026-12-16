<?php
/**
 * Traveler's own order history — order number + transaction (payment)
 * reference for each past order, for the Transaction History screen.
 *
 * GET /api/orders/history
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$claims = require_auth();

$pdo = get_db();
$stmt = $pdo->prepare(
    "SELECT o.id AS order_id, o.status, o.total_amount, o.estimated_arrival, o.created_at,
            r.name AS restaurant_name, s.name AS stop_name,
            p.provider_reference AS transaction_number, p.method AS payment_method, p.status AS payment_status
     FROM orders o
     JOIN restaurants r ON r.id = o.restaurant_id
     JOIN stops s ON s.id = o.stop_id
     LEFT JOIN payments p ON p.order_id = o.id
     WHERE o.traveler_id = ?
     ORDER BY o.created_at DESC"
);
$stmt->execute([$claims['sub']]);

json_success($stmt->fetchAll());
