<?php
/**
 * GPS Tracking Module entry point — records the traveler's live position
 * while an order is in progress, and dynamically recalculates ETA from it
 * (GpsEtaCalculator) when a position is supplied. This is the "GPS
 * available" path from the spec; when the app has no GPS fix it should
 * simply not call this endpoint, leaving the offline distance-table ETA
 * (computed at order creation) as the stored estimate — the system always
 * has *a* value either way, it just prefers GPS when it's available.
 *
 * POST /api/orders/location-ping   body: { order_id, latitude, longitude }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../modules/gps/GpsEtaCalculator.php';

$claims = require_auth();
$in = body_input();
$orderId = $in['order_id'] ?? null;
$lat = $in['latitude'] ?? null;
$lng = $in['longitude'] ?? null;

if (!$orderId || $lat === null || $lng === null) {
    json_error('order_id, latitude, and longitude are required');
}

$pdo = get_db();
$stmt = $pdo->prepare(
    'SELECT o.stop_id, s.latitude AS stop_lat, s.longitude AS stop_lng
     FROM orders o JOIN stops s ON s.id = o.stop_id WHERE o.id = ?'
);
$stmt->execute([$orderId]);
$order = $stmt->fetch();
if (!$order) json_error('Order not found', 404);

$distanceToStopKm = null;
$etaSeconds = null;
$newEstimatedArrival = null;

if ($order['stop_lat'] !== null && $order['stop_lng'] !== null) {
    $distanceToStopKm = GpsEtaCalculator::distanceKm((float) $lat, (float) $lng, (float) $order['stop_lat'], (float) $order['stop_lng']);
    $newEstimatedArrival = GpsEtaCalculator::estimateArrivalFromPosition((float) $lat, (float) $lng, (float) $order['stop_lat'], (float) $order['stop_lng']);
    $etaSeconds = $newEstimatedArrival->getTimestamp() - time();

    $pdo->prepare("UPDATE orders SET estimated_arrival = ?, eta_source = 'gps', last_eta_update = now(), updated_at = now() WHERE id = ?")
        ->execute([$newEstimatedArrival->format(DateTimeInterface::ATOM), $orderId]);
}

$pdo->prepare(
    'INSERT INTO location_pings (order_id, latitude, longitude, distance_to_stop_meters, eta_seconds) VALUES (?, ?, ?, ?, ?)'
)->execute([$orderId, $lat, $lng, $distanceToStopKm !== null ? (int) round($distanceToStopKm * 1000) : null, $etaSeconds]);

json_success([
    'estimated_arrival' => $newEstimatedArrival?->format(DateTimeInterface::ATOM),
    'eta_source' => $newEstimatedArrival ? 'gps' : null,
], 'Location recorded');
