<?php
/** List active routes and their stops, e.g. Livingstone -> Lusaka. */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';

$pdo = get_db();
$routes = $pdo->query('SELECT id, name, origin, destination FROM routes WHERE is_active = true ORDER BY name')->fetchAll();

foreach ($routes as &$route) {
    $stmt = $pdo->prepare('SELECT id, name, sequence_no, latitude, longitude FROM stops WHERE route_id = ? ORDER BY sequence_no');
    $stmt->execute([$route['id']]);
    $route['stops'] = $stmt->fetchAll();
}

json_success($routes);
