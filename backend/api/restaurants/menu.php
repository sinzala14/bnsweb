<?php
/** GET /api/restaurants/menu?restaurant_id=... */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/menu_options.php';

$restaurantId = $_GET['restaurant_id'] ?? null;
if (!$restaurantId) {
    json_error('restaurant_id is required');
}

$pdo = get_db();
ensure_menu_options_schema($pdo);
$stmt = $pdo->prepare(
    "SELECT id, name, description, price, category, is_featured, is_available, image_url, size_options, addon_options
     FROM menu_items WHERE restaurant_id = ? AND is_available = true AND approval_status = 'approved' ORDER BY category, name"
);
$stmt->execute([$restaurantId]);
$rows = $stmt->fetchAll();
foreach ($rows as &$r) {
    $r['size_options']  = parse_menu_option_list($r['size_options'] ?? []);
    $r['addon_options'] = parse_menu_option_list($r['addon_options'] ?? []);
}
unset($r);

json_success($rows);
