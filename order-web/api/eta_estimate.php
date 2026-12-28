<?php
/**
 * Live Bus ETA & Same-Stop Prep-Time Estimator API.
 *
 * Accepts either:
 *   - Live GPS: ?dest_stop_id=<UUID>&lat=<float>&lng=<float>&prep_minutes=<int>
 *   - Stop-to-stop: ?dest_stop_id=<UUID>&origin_stop_id=<UUID>&departure=<ISO>&prep_minutes=<int>
 *
 * Uses Google Maps Distance Matrix when GOOGLE_MAPS_API_KEY is configured,
 * otherwise uses Haversine road-adjusted distance (1.18x) or bidirectional
 * corridor distances at Zambia's intercity bus average speed limit (90 km/h).
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../../backend/includes/integrations.php';

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

const BUS_SPEED_LIMIT_KMH = 90.0;

$pdo = order_db();
$destStopId   = strtolower(trim($_GET['dest_stop_id'] ?? ''));
$originStopId = strtolower(trim($_GET['origin_stop_id'] ?? ''));
$latRaw       = $_GET['lat'] ?? null;
$lngRaw       = $_GET['lng'] ?? null;
$departureRaw = trim($_GET['departure'] ?? '');
$prepMinutes  = max(5, (int) ($_GET['prep_minutes'] ?? 15));

if ($destStopId === '' || !preg_match('/^[0-9a-f-]{36}$/i', $destStopId)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Valid dest_stop_id is required']);
    exit;
}

// Fetch all stops + corridor distances from Livingstone
$stops = $pdo->query(
    "SELECT s.id, s.name, s.sequence_no, s.latitude, s.longitude,
            COALESCE(rd.distance_km, CASE WHEN LOWER(s.name) = 'livingstone' THEN 0 ELSE NULL END) AS corridor_km
     FROM stops s
     LEFT JOIN route_distances rd ON rd.stop_id = s.id
     ORDER BY s.sequence_no ASC, s.name ASC"
)->fetchAll();

$stopsById = [];
foreach ($stops as $s) {
    $stopsById[strtolower((string) $s['id'])] = $s;
}

if (!isset($stopsById[$destStopId])) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Destination stop not found']);
    exit;
}

$destStop = $stopsById[$destStopId];
$baseTime = new DateTimeImmutable('now');
if ($departureRaw !== '' && ($latRaw === null || $lngRaw === null)) {
    try {
        $baseTime = new DateTimeImmutable($departureRaw);
    } catch (Exception $e) {
        $baseTime = new DateTimeImmutable('now');
    }
}

$distanceKm      = 0.0;
$durationSeconds = 0;
$source          = 'distance_table';
$originLabel     = '';
$currentPlace    = null;
$nextStopName    = null;
$nextStopKm      = null;
$sameStop        = false;
$nearestStop     = null;

if ($latRaw !== null && $lngRaw !== null && is_numeric($latRaw) && is_numeric($lngRaw)) {
    $lat = (float) $latRaw;
    $lng = (float) $lngRaw;

    // Find closest bus stop to user's live GPS
    $bestDist = PHP_FLOAT_MAX;
    foreach ($stops as $s) {
        $d = haversine_km($lat, $lng, (float) $s['latitude'], (float) $s['longitude']);
        if ($d < $bestDist) {
            $bestDist = $d;
            $nearestStop = $s;
        }
    }

    // Reverse-geocode actual town/place name (Google Maps -> Nominatim -> corridor towns)
    $resolvedPlace = google_maps_reverse_geocode($lat, $lng);
    $currentPlace  = $resolvedPlace !== '' ? $resolvedPlace : ($nearestStop ? ('Near ' . $nearestStop['name']) : 'Current GPS Location');

    // Determine the next bus stop along the corridor toward the destination stop
    $distToDestDirect = haversine_km($lat, $lng, (float) $destStop['latitude'], (float) $destStop['longitude']);
    $bestNextStop = null;
    $bestNextDist = PHP_FLOAT_MAX;
    foreach ($stops as $s) {
        $dUserToStop = haversine_km($lat, $lng, (float) $s['latitude'], (float) $s['longitude']);
        $dStopToDest = haversine_km((float) $s['latitude'], (float) $s['longitude'], (float) $destStop['latitude'], (float) $destStop['longitude']);
        // A stop is "ahead" toward destination if it is closer to dest than the user is (or IS the dest stop)
        // and is at least 3 km away from the user's current position.
        $isDest = strtolower((string) $s['id']) === $destStopId;
        if (($isDest || $dStopToDest < $distToDestDirect) && $dUserToStop >= 3.0) {
            if ($dUserToStop < $bestNextDist) {
                $bestNextDist = $dUserToStop;
                $bestNextStop = $s;
            }
        }
    }
    if (!$bestNextStop && $nearestStop) {
        $bestNextStop = $nearestStop;
        $bestNextDist = $bestDist;
    }
    if ($bestNextStop) {
        $nextStopName = $bestNextStop['name'];
        $nextStopKm   = round($bestNextDist * 1.18, 1);
    }

    // Try Google Maps Distance Matrix first
    $gEst = google_maps_route_estimate($lat, $lng, (float) $destStop['latitude'], (float) $destStop['longitude']);
    if ($gEst) {
        $distanceKm      = $gEst['distance_km'];
        $durationSeconds = $gEst['duration_seconds'];
        $source          = 'google_maps';
    } else {
        $straightKm      = $distToDestDirect;
        $distanceKm      = round($straightKm * 1.18, 1); // highway road factor
        $durationSeconds = (int) round(($distanceKm / BUS_SPEED_LIMIT_KMH) * 3600);
        $source          = 'gps';
    }

    $originLabel = $currentPlace;
    if ($distanceKm <= 12.0 || ($nearestStop && strtolower((string) $nearestStop['id']) === $destStopId && $bestDist <= 15.0)) {
        $sameStop = true;
    }
} elseif ($originStopId !== '' && isset($stopsById[$originStopId])) {
    $originStop  = $stopsById[$originStopId];
    $originLabel = $originStop['name'];

    if ($originStopId === $destStopId) {
        $sameStop        = true;
        $distanceKm      = 0.0;
        $durationSeconds = 0;
    } else {
        // Bidirectional corridor distance (works Livingstone->Lusaka AND Lusaka->Livingstone)
        if ($originStop['corridor_km'] !== null && $destStop['corridor_km'] !== null) {
            $distanceKm = round(abs((float) $destStop['corridor_km'] - (float) $originStop['corridor_km']), 1);
        } else {
            $distanceKm = round(haversine_km(
                (float) $originStop['latitude'],
                (float) $originStop['longitude'],
                (float) $destStop['latitude'],
                (float) $destStop['longitude']
            ) * 1.18, 1);
        }
        $durationSeconds = (int) round(($distanceKm / BUS_SPEED_LIMIT_KMH) * 3600);
        $source = 'distance_table';
    }
} else {
    // Fallback if no origin chosen yet
    $distanceKm      = (float) ($destStop['corridor_km'] ?? 60.0);
    $durationSeconds = (int) round(($distanceKm / BUS_SPEED_LIMIT_KMH) * 3600);
    $originLabel     = 'Livingstone';
}

$travelMinutes = (int) round($durationSeconds / 60);
$etaTime       = $baseTime->modify("+{$durationSeconds} seconds");
$outsideHours  = !eta_within_operating_hours($etaTime);
$closedMessage = $outsideHours ? eta_closed_message($etaTime) : null;

// Suggest upcoming / alternative stops if user is at the same stop (or too close for prep time)
$tooClose = $sameStop || ($travelMinutes < $prepMinutes);
$warning  = null;
$suggestedStops = [];

if ($tooClose) {
    $warning = "You are at or very close to {$destStop['name']}. Due to kitchen prep time (~{$prepMinutes} min), you can choose a restaurant at an upcoming stop ahead, or pick a location within your area if you're staying here.";
    foreach ($stops as $s) {
        if ($s['id'] !== $destStopId) {
            $suggestedStops[] = ['id' => $s['id'], 'name' => $s['name']];
        }
    }
}

echo json_encode([
    'success'          => true,
    'origin_label'     => $originLabel,
    'current_place'    => $currentPlace,
    'next_stop_name'   => $nextStopName,
    'next_stop_km'     => $nextStopKm,
    'nearest_stop_id'  => $nearestStop ? $nearestStop['id'] : null,
    'dest_stop_name'   => $destStop['name'],
    'distance_km'      => $distanceKm,
    'speed_limit_kmh'  => BUS_SPEED_LIMIT_KMH,
    'travel_minutes'   => $travelMinutes,
    'prep_minutes'     => $prepMinutes,
    'eta_iso'          => $etaTime->format(DateTimeInterface::ATOM),
    'eta_display'      => $etaTime->format('H:i, d M'),
    'source'           => $source,
    'same_stop'        => $sameStop,
    'too_close'        => $tooClose,
    'warning'          => $warning,
    'outside_hours'    => $outsideHours,
    'closed_message'   => $closedMessage,
    'suggested_stops'  => array_slice($suggestedStops, 0, 5),
]);
