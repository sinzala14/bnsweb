<?php
/**
 * Vendor's own menu management — add items to their own restaurant, or
 * list what they've already added. Photo upload works the same way as
 * the admin portal's (multipart/form-data), saved to the shared /uploads
 * folder. Prices are set once here and are never editable afterwards —
 * there is no "update price" action anywhere in this system by design.
 * Featured/"Today's Specials" status is admin-only, not settable here.
 *
 * GET  /api/vendor/menu-items?restaurant_id=...
 * POST /api/vendor/menu-items   (multipart/form-data: restaurant_id, name, description, price, category, image)
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$claims = require_auth('vendor');

function vendor_owns_restaurant(PDO $pdo, string $restaurantId, string $userId): bool {
    $stmt = $pdo->prepare('SELECT id FROM restaurants WHERE id = ? AND owner_user_id = ?');
    $stmt->execute([$restaurantId, $userId]);
    return (bool) $stmt->fetch();
}

$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $restaurantId = $_GET['restaurant_id'] ?? null;
    if (!$restaurantId || !vendor_owns_restaurant($pdo, $restaurantId, $claims['sub'])) {
        json_error('Forbidden', 403);
    }
    $stmt = $pdo->prepare('SELECT * FROM menu_items WHERE restaurant_id = ? ORDER BY created_at DESC');
    $stmt->execute([$restaurantId]);
    json_success($stmt->fetchAll());
}

// POST — add a new item
$restaurantId = $_POST['restaurant_id'] ?? null;
$name = trim($_POST['name'] ?? '');
$price = $_POST['price'] ?? null;
$category = in_array($_POST['category'] ?? '', ['food', 'drink', 'extra']) ? $_POST['category'] : 'food';
$description = $_POST['description'] ?? null;

if (!$restaurantId || !vendor_owns_restaurant($pdo, $restaurantId, $claims['sub'])) {
    json_error('Forbidden', 403);
}
if (!$name || $price === null || !is_numeric($price) || (float)$price <= 0) {
    json_error('name and a positive numeric price are required');
}

$uploadsDir = realpath(__DIR__ . '/../../..') . '/uploads/menu';
if (!is_dir($uploadsDir)) mkdir($uploadsDir, 0755, true);

$imageUrl = null;
if (empty($_FILES['image']['name'])) {
    json_error('A menu photo is required for review');
} else {
    if ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
        json_error('Photo upload failed');
    } else {
        $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['heic', 'heif'])) {
            json_error('HEIC photos are not supported — upload JPG, PNG, WEBP, or GIF');
        } elseif (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'jfif'])) {
            json_error('Unsupported photo type — use JPG, PNG, WEBP, or GIF');
        } else {
            $filename = bin2hex(random_bytes(8)) . '.' . $ext;
            if (move_uploaded_file($_FILES['image']['tmp_name'], "$uploadsDir/$filename")) {
                $imageUrl = '/uploads/menu/' . $filename;
            } else {
                json_error('Photo upload failed');
            }
        }
    }
}

$stmt = $pdo->prepare(
    "INSERT INTO menu_items (restaurant_id, name, description, price, category, image_url, approval_status) VALUES (?, ?, ?, ?, ?, ?, 'pending') RETURNING id"
);
$stmt->execute([$restaurantId, $name, $description, $price, $category, $imageUrl]);

json_success(['id' => $stmt->fetchColumn(), 'approval_status' => 'pending'], 'Menu item submitted for admin review');
