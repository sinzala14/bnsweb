<?php
/**
 * The vendor's own restaurant details, including approval status — the
 * vendor app uses this to show a "pending review" screen until an admin
 * approves it.
 *
 * GET /api/vendor/restaurant?restaurant_id=...
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$claims = require_auth('vendor');
$restaurantId = $_GET['restaurant_id'] ?? null;
if (!$restaurantId) json_error('restaurant_id is required');

$pdo = get_db();
$stmt = $pdo->prepare(
    'SELECT r.*, s.name AS stop_name FROM restaurants r JOIN stops s ON s.id = r.stop_id
     WHERE r.id = ? AND r.owner_user_id = ?'
);
$stmt->execute([$restaurantId, $claims['sub']]);
$restaurant = $stmt->fetch();
if (!$restaurant) json_error('Not found', 404);

json_success($restaurant);
