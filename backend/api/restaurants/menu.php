<?php
/** GET /api/restaurants/menu?restaurant_id=... */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';

$restaurantId = $_GET['restaurant_id'] ?? null;
if (!$restaurantId) {
    json_error('restaurant_id is required');
}

$pdo = get_db();
$stmt = $pdo->prepare(
    "SELECT id, name, description, price, category, is_featured, is_available, image_url
     FROM menu_items WHERE restaurant_id = ? AND is_available = true AND approval_status = 'approved' ORDER BY category, name"
);
$stmt->execute([$restaurantId]);

json_success($stmt->fetchAll());
