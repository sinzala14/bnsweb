<?php
/** Admin review queue for vendor-submitted menu items. */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

require_auth('admin');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->query(
        "SELECT m.id, m.name, m.description, m.price, m.category, m.image_url,
                m.approval_status, m.rejection_reason, m.created_at,
                r.id AS restaurant_id, r.name AS restaurant_name,
                u.full_name AS owner_name, u.email AS owner_email, u.phone AS owner_phone
         FROM menu_items m JOIN restaurants r ON r.id = m.restaurant_id
         JOIN users u ON u.id = r.owner_user_id
         WHERE m.approval_status = 'pending' ORDER BY m.created_at ASC"
    );
    json_success($stmt->fetchAll());
}

$in = body_input();
$itemId = $in['menu_item_id'] ?? null;
$action = $in['action'] ?? '';
if (!$itemId || !in_array($action, ['approve', 'reject'], true)) {
    json_error('menu_item_id and action (approve or reject) are required');
}
$status = $action === 'approve' ? 'approved' : 'rejected';
$stmt = $pdo->prepare("UPDATE menu_items SET approval_status = ?, rejection_reason = ? WHERE id = ? AND approval_status = 'pending'");
$stmt->execute([$status, $action === 'reject' ? ($in['reason'] ?? null) : null, $itemId]);
if (!$stmt->rowCount()) json_error('Pending menu item not found', 404);
json_success(['menu_item_id' => $itemId, 'approval_status' => $status], 'Menu submission reviewed');
