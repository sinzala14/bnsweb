<?php
/**
 * AJAX cart endpoint for BusNstay Ordering Web.
 * POST JSON: { action: 'add'|'update'|'remove'|'clear', menu_item_id?, cart_key?, qty?, selected_size?, selected_addons?, force_switch? }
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

$cartKey    = trim((string) ($in['cart_key'] ?? ''));
$menuItemId = trim((string) ($in['menu_item_id'] ?? ''));
$targetKey  = $cartKey !== '' ? $cartKey : $menuItemId;

if ($targetKey === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'menu_item_id is required']);
    exit;
}

if ($action === 'remove') {
    unset($cart['items'][$targetKey]);
    cart_save($cart);
    echo json_encode(['success' => true, 'cart' => cart_summary()]);
    exit;
}

if ($action === 'update') {
    $qty = (int) ($in['qty'] ?? 0);
    if ($qty <= 0) {
        unset($cart['items'][$targetKey]);
    } elseif (isset($cart['items'][$targetKey])) {
        $current = $cart['items'][$targetKey];
        $newQty = min(25, $qty);
        if (FeeCalculator::isFood($current['category'] ?? 'food')) {
            $otherFood = cart_food_count($cart) - (int) $current['qty'];
            if ($otherFood + $newQty > FeeCalculator::MAX_FOOD_ITEMS) {
                echo json_encode([
                    'success' => false,
                    'limit'   => true,
                    'error'   => 'Maximum ' . FeeCalculator::MAX_FOOD_ITEMS . ' food items per order. You can still add drinks and extras.',
                    'cart'    => cart_summary(),
                ]);
                exit;
            }
        }
        $cart['items'][$targetKey]['qty'] = $newQty;
    }
    cart_save($cart);
    echo json_encode(['success' => true, 'cart' => cart_summary()]);
    exit;
}

if ($action === 'add') {
    if ($menuItemId === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'menu_item_id is required']);
        exit;
    }

    $pdo = order_db();
    ensure_menu_options_schema($pdo);
    $stmt = $pdo->prepare(
        "SELECT m.id, m.name, m.price, m.image_url, m.restaurant_id, m.category,
                m.size_options, m.addon_options,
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

    // Items from different restaurants are allowed, but they must be at the
    // same pickup stop (one bus stop = one collection point).
    $forceSwitch = !empty($in['force_switch']);
    if ($cart['stop_id'] && $cart['stop_id'] !== $item['stop_id'] && !empty($cart['items'])) {
        if (!$forceSwitch) {
            echo json_encode([
                'success'  => false,
                'conflict' => true,
                'current_stop' => $cart['stop_name'],
                'new_stop'     => $item['stop_name'],
                'error' => "Your cart has food for pickup at {$cart['stop_name']}. Clear cart and order from {$item['stop_name']} instead?",
            ]);
            exit;
        }
        $cart['items'] = [];
    }

    if (empty($cart['items'])) {
        $cart['restaurant_id']   = $item['restaurant_id'];
        $cart['restaurant_name'] = $item['restaurant_name'];
    }
    $cart['stop_id']   = $item['stop_id'];
    $cart['stop_name'] = $item['stop_name'];

    $category = $item['category'] ?: 'food';
    $addQty = max(1, min(25, (int) ($in['qty'] ?? 1)));

    if (FeeCalculator::isFood($category) && cart_food_count($cart) + $addQty > FeeCalculator::MAX_FOOD_ITEMS) {
        echo json_encode([
            'success' => false,
            'limit'   => true,
            'error'   => 'Maximum ' . FeeCalculator::MAX_FOOD_ITEMS . ' food items per order. You can still add drinks and extras.',
            'cart'    => cart_summary(),
        ]);
        exit;
    }

    $selectedSize   = isset($in['selected_size']) ? (string) $in['selected_size'] : null;
    $selectedAddons = is_array($in['selected_addons'] ?? null) ? $in['selected_addons'] : [];
    $resolved       = resolve_item_customization($item, $selectedSize, $selectedAddons);
    $key            = $resolved['cart_key'];

    if (isset($cart['items'][$key])) {
        $cart['items'][$key]['qty'] = min(25, $cart['items'][$key]['qty'] + $addQty);
    } else {
        $cart['items'][$key] = [
            'cart_key'        => $key,
            'id'              => $item['id'],
            'base_name'       => $item['name'],
            'name'            => $resolved['display_name'],
            'price'           => $resolved['unit_price'],
            'qty'             => $addQty,
            'image_url'       => menu_image_url($item['image_url']),
            'category'        => $category,
            'restaurant_id'   => $item['restaurant_id'],
            'restaurant_name' => $item['restaurant_name'],
            'selected_size'   => $resolved['selected_size']['name'] ?? null,
            'selected_addons' => array_map(static fn($a) => $a['name'], $resolved['selected_addons']),
            'options_label'   => $resolved['options_label'],
        ];
    }

    cart_save($cart);
    echo json_encode(['success' => true, 'cart' => cart_summary()]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Unknown action']);
