<?php
/**
 * Admin-curated "Today's Specials" for the traveler app's Home screen.
 * Set via the admin portal's Menu Items page (is_featured checkbox).
 *
 * GET /api/restaurants/featured
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';

$pdo = get_db();
$stmt = $pdo->query(
    "SELECT m.id, m.name, m.description, m.price, m.category, m.image_url,
            r.id AS restaurant_id, r.name AS restaurant_name, s.id AS stop_id, s.name AS stop_name
     FROM menu_items m
     JOIN restaurants r ON r.id = m.restaurant_id
     JOIN stops s ON s.id = r.stop_id
     WHERE m.is_featured = true AND m.is_available = true AND m.approval_status = 'approved' AND r.is_open = true AND r.approval_status = 'approved'
     ORDER BY m.name"
);

json_success($stmt->fetchAll());
