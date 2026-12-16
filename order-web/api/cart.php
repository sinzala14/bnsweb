<?php
/**
 * AJAX cart endpoint for BusNstay Ordering Web.
 * POST JSON: { action: 'add'|'update'|'remove'|'clear', menu_item_id?, qty?, force_switch? }
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['success' => true, 'cart' => cart_summary()]);
    exit;
}

$raw = file_get_contents('php://input');
$in = json_decode($raw ?: '{}', true) ?: $_POST;
$action = $in['action'] ?? '';
$cart = cart_get();

if ($action === 'clear') {
    cart_clear();
    echo json_encode(['success' => true, 'cart' => cart_summary()]);
    exit;
}

$menuItemId = $in['menu_item_id'] ?? '';
if (!$menuItemId) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'menu_item_id is required']);
    exit;
}

if ($action === 'remove') {
    unset($cart['items'][$menuItemId]);
    cart_save($cart);
    echo json_encode(['success' => true, 'cart' => cart_summary()]);
    exit;
}

if ($action === 'update') {
    $qty = (int) ($in['qty'] ?? 0);
    if ($qty <= 0) {
        unset($cart['items'][$menuItemId]);
    } elseif (isset($cart['items'][$menuItemId])) {
        $cart['items'][$menuItemId]['qty'] = min(25, $qty);
    }
    cart_save($cart);
    echo json_encode(['success' => true, 'cart' => cart_summary()]);
    exit;
}

if ($action === 'add') {
    $pdo = order_db();
    $stmt = $pdo->prepare(
        "SELECT m.id, m.name, m.price, m.image_url, m.restaurant_id,
                r.name AS restaurant_name, r.stop_id, s.name AS stop_name
         FROM menu_items m
         JOIN restaurants r ON r.id = m.restaurant_id
         JOIN stops s ON s.id = r.stop_id
         WHERE m.id = ?
           AND m.approval_status = 'approved'
           AND m.is_available = true
           AND r.approval_status = 'approved'
           AND r.is_open = true"
    );
    $stmt->execute([$menuItemId]);
    $item = $stmt->fetch();

    if (!$item) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Menu item is currently unavailable']);
        exit;
    }

    $forceSwitch = !empty($in['force_switch']);
    if ($cart['restaurant_id'] && $cart['restaurant_id'] !== $item['restaurant_id'] && !empty($cart['items'])) {
        if (!$forceSwitch) {
            echo json_encode([
                'success' => false,
                'conflict' => true,
                'current_restaurant' => $cart['restaurant_name'],
                'new_restaurant' => $item['restaurant_name'],
                'error' => "Your cart has items from {$cart['restaurant_name']}. Clear cart and add from {$item['restaurant_name']}?",
            ]);
            exit;
        }
        $cart['items'] = [];
    }

    $cart['restaurant_id']   = $item['restaurant_id'];
    $cart['restaurant_name'] = $item['restaurant_name'];
    $cart['stop_id']         = $item['stop_id'];
    $cart['stop_name']       = $item['stop_name'];

    $addQty = max(1, (int) ($in['qty'] ?? 1));
    if (isset($cart['items'][$menuItemId])) {
        $cart['items'][$menuItemId]['qty'] = min(25, $cart['items'][$menuItemId]['qty'] + $addQty);
    } else {
        $cart['items'][$menuItemId] = [
            'id'        => $item['id'],
            'name'      => $item['name'],
            'price'     => (float) $item['price'],
            'qty'       => $addQty,
            'image_url' => menu_image_url($item['image_url']),
        ];
    }

    cart_save($cart);
    echo json_encode(['success' => true, 'cart' => cart_summary()]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Unknown action']);
