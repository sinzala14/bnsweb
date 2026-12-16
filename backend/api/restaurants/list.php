<?php
/**
 * Restaurants serving a given stop, ordered by proximity to the traveler
 * when lat/lng are supplied (GOOGLE MAPS PLACEHOLDER for real distance calc),
 * otherwise just by stop match.
 *
 * GET /api/restaurants?stop_id=...&lat=...&lng=...
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/integrations.php';

$stopId = $_GET['stop_id'] ?? null;
$lat = isset($_GET['lat']) ? (float) $_GET['lat'] : null;
$lng = isset($_GET['lng']) ? (float) $_GET['lng'] : null;

if (!$stopId) {
    json_error('stop_id is required (select a stop, or auto-detect via device location first)');
}

$pdo = get_db();
$stmt = $pdo->prepare(
    "SELECT id, name, description, latitude, longitude, avg_prep_minutes, is_open, station_location, logo_url
     FROM restaurants WHERE stop_id = ? AND is_open = true AND approval_status = 'approved' ORDER BY name"
);
$stmt->execute([$stopId]);
$restaurants = $stmt->fetchAll();

// GOOGLE MAPS PLACEHOLDER: if traveler location supplied, compute live ETA/distance
// from traveler -> stop and attach it, instead of relying only on avg_prep_minutes.
if ($lat !== null && $lng !== null) {
    foreach ($restaurants as &$r) {
        if ($r['latitude'] && $r['longitude']) {
            $r['eta_seconds_to_traveler'] = google_maps_eta_seconds($lat, $lng, $r['latitude'], $r['longitude']);
        }
    }
}

json_success($restaurants);
