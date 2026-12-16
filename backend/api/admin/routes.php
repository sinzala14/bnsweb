<?php
/**
 * Admin: manage routes & stops (e.g. add a new stop along Livingstone-Lusaka,
 * or a whole new route once expanding beyond that corridor).
 * GET /api/admin/routes    POST /api/admin/routes
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$claims = require_auth('admin');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $routes = $pdo->query('SELECT * FROM routes ORDER BY name')->fetchAll();
    foreach ($routes as &$r) {
        $s = $pdo->prepare('SELECT * FROM stops WHERE route_id = ? ORDER BY sequence_no');
        $s->execute([$r['id']]);
        $r['stops'] = $s->fetchAll();
    }
    json_success($routes);
}

$in = body_input();
if (!empty($in['route_id']) && !empty($in['stop_name'])) {
    // Adding a stop to an existing route
    $stmt = $pdo->prepare(
        'INSERT INTO stops (route_id, name, sequence_no, latitude, longitude) VALUES (?, ?, ?, ?, ?) RETURNING id'
    );
    // GOOGLE MAPS PLACEHOLDER: geocode the typed stop name to lat/lng if not supplied directly
    $stmt->execute([$in['route_id'], $in['stop_name'], $in['sequence_no'] ?? 0, $in['latitude'] ?? 0, $in['longitude'] ?? 0]);
    json_success(['stop_id' => $stmt->fetchColumn()], 'Stop added');
} elseif (!empty($in['name']) && !empty($in['origin']) && !empty($in['destination'])) {
    // Adding a whole new route
    $stmt = $pdo->prepare('INSERT INTO routes (name, origin, destination) VALUES (?, ?, ?) RETURNING id');
    $stmt->execute([$in['name'], $in['origin'], $in['destination']]);
    json_success(['route_id' => $stmt->fetchColumn()], 'Route added');
} else {
    json_error('Provide either {route_id, stop_name, sequence_no} or {name, origin, destination}');
}
