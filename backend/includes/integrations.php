<?php
/**
 * Third-party integrations: Google Maps stub + real Firebase Cloud Messaging
 * (FCM HTTP v1 API) push notifications using the Firebase Admin SDK service
 * account JSON (pure PHP OpenSSL + cURL, zero Composer dependencies).
 */
require_once __DIR__ . '/../config/config.php';

// ================== GOOGLE MAPS & BUS ETA ==================

/**
 * Queries Google Maps Distance Matrix API when GOOGLE_MAPS_API_KEY is configured.
 * Returns ['distance_km' => float, 'duration_seconds' => int, 'source' => 'google_maps'] or null.
 */
function google_maps_route_estimate(float $fromLat, float $fromLng, float $toLat, float $toLng): ?array {
    $apiKey = defined('GOOGLE_MAPS_API_KEY') ? GOOGLE_MAPS_API_KEY : (getenv('GOOGLE_MAPS_API_KEY') ?: '');
    if ($apiKey === '' || str_starts_with($apiKey, 'YOUR_')) {
        return null;
    }

    $url = 'https://maps.googleapis.com/maps/api/distancematrix/json?' . http_build_query([
        'origins'      => "{$fromLat},{$fromLng}",
        'destinations' => "{$toLat},{$toLng}",
        'mode'         => 'driving',
        'units'        => 'metric',
        'key'          => $apiKey,
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
    ]);
    $resp = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http < 200 || $http >= 300 || !$resp) {
        return null;
    }
    $data = json_decode((string) $resp, true);
    $elem = $data['rows'][0]['elements'][0] ?? null;
    if (!$elem || ($elem['status'] ?? '') !== 'OK') {
        return null;
    }

    $meters  = (float) ($elem['distance']['value'] ?? 0);
    $seconds = (int) ($elem['duration']['value'] ?? 0);
    if ($meters <= 0 || $seconds <= 0) {
        return null;
    }

    $distanceKm = round($meters / 1000, 1);
    // Respect intercity bus speed limit (90 km/h avg) so buses aren't overestimated as fast cars
    $minBusSeconds = (int) round(($distanceKm / 90.0) * 3600);
    return [
        'distance_km'      => $distanceKm,
        'duration_seconds' => max($seconds, $minBusSeconds),
        'source'           => 'google_maps',
    ];
}

function google_maps_eta_seconds(float $fromLat, float $fromLng, float $toLat, float $toLng): int {
    $est = google_maps_route_estimate($fromLat, $fromLng, $toLat, $toLng);
    return $est ? (int) $est['duration_seconds'] : 0;
}

/**
 * Known towns and highway landmarks along the Livingstone <-> Kafue <-> Lusaka corridor
 * (T1 / Great North Road) used as an instant offline fallback when external geocoding
 * is unavailable or unconfigured.
 *
 * @return array<int, array{name: string, lat: float, lng: float}>
 */
function corridor_known_places(): array {
    return [
        ['name' => 'Livingstone', 'lat' => -17.8419, 'lng' => 25.8543],
        ['name' => 'Simonga',     'lat' => -17.7520, 'lng' => 25.8890],
        ['name' => 'Natebe',      'lat' => -17.6480, 'lng' => 25.9500],
        ['name' => 'Zimba',       'lat' => -17.3167, 'lng' => 26.2000],
        ['name' => 'Kalomo',      'lat' => -17.0333, 'lng' => 26.4833],
        ['name' => 'Tara',        'lat' => -16.9250, 'lng' => 26.7450],
        ['name' => 'Choma',       'lat' => -16.8097, 'lng' => 26.9756],
        ['name' => 'Batoka',      'lat' => -16.7833, 'lng' => 27.2333],
        ['name' => 'Pemba',       'lat' => -16.5333, 'lng' => 27.3667],
        ['name' => 'Muzoka',      'lat' => -16.4333, 'lng' => 27.4167],
        ['name' => 'Chisekesi',   'lat' => -16.3667, 'lng' => 27.4333],
        ['name' => 'Monze',       'lat' => -16.2725, 'lng' => 27.4794],
        ['name' => 'Rusangu',     'lat' => -16.2333, 'lng' => 27.5167],
        ['name' => 'Magoye',      'lat' => -16.0000, 'lng' => 27.6000],
        ['name' => 'Mazabuka',    'lat' => -15.8560, 'lng' => 27.7614],
        ['name' => 'Nakambala',   'lat' => -15.8400, 'lng' => 27.7900],
        ['name' => 'Nega Nega',   'lat' => -15.7950, 'lng' => 27.9500],
        ['name' => 'Munali Hills','lat' => -15.8050, 'lng' => 28.0300],
        ['name' => 'Turnpike',    'lat' => -15.7950, 'lng' => 28.1100],
        ['name' => 'Kafue',       'lat' => -15.7690, 'lng' => 28.1820],
        ['name' => 'Chilanga',    'lat' => -15.5500, 'lng' => 28.2700],
        ['name' => 'Lusaka',      'lat' => -15.3875, 'lng' => 28.3228],
    ];
}

/**
 * Reverse-geocodes GPS coordinates into a human-friendly town/place name.
 * Priority:
 *   1. Google Maps Geocoding API (when GOOGLE_MAPS_API_KEY is configured)
 *   2. OpenStreetMap Nominatim (free fallback)
 *   3. Nearest known Livingstone <-> Kafue <-> Lusaka corridor town
 */
function google_maps_reverse_geocode(float $lat, float $lng): string {
    $apiKey = defined('GOOGLE_MAPS_API_KEY') ? GOOGLE_MAPS_API_KEY : (getenv('GOOGLE_MAPS_API_KEY') ?: '');
    if ($apiKey !== '' && !str_starts_with($apiKey, 'YOUR_')) {
        $url = 'https://maps.googleapis.com/maps/api/geocode/json?' . http_build_query([
            'latlng' => "{$lat},{$lng}",
            'key'    => $apiKey,
        ]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
        ]);
        $resp = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($http >= 200 && $http < 300 && $resp) {
            $data = json_decode((string) $resp, true);
            $results = $data['results'] ?? [];
            $preferredTypes = ['locality', 'sublocality', 'sublocality_level_1', 'administrative_area_level_2', 'administrative_area_level_3', 'neighborhood', 'route'];
            foreach ($preferredTypes as $wantType) {
                foreach ($results as $res) {
                    foreach (($res['address_components'] ?? []) as $comp) {
                        if (in_array($wantType, $comp['types'] ?? [], true) && !empty($comp['long_name'])) {
                            return (string) $comp['long_name'];
                        }
                    }
                }
            }
            if (!empty($results[0]['formatted_address'])) {
                $parts = explode(',', (string) $results[0]['formatted_address']);
                return trim($parts[0]);
            }
        }
    }

    // Fallback 1: OpenStreetMap Nominatim reverse geocoding
    $nomUrl = 'https://nominatim.openstreetmap.org/reverse?' . http_build_query([
        'format' => 'jsonv2',
        'lat'    => $lat,
        'lon'    => $lng,
        'zoom'   => 12,
    ]);
    $ch = curl_init($nomUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 4,
        CURLOPT_USERAGENT      => 'BusNstay/1.0 (https://boigrify.store)',
    ]);
    $nomResp = curl_exec($ch);
    $nomHttp = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($nomHttp >= 200 && $nomHttp < 300 && $nomResp) {
        $nomData = json_decode((string) $nomResp, true);
        $addr = $nomData['address'] ?? [];
        foreach (['town', 'city', 'village', 'suburb', 'hamlet', 'municipality', 'county', 'state_district'] as $key) {
            if (!empty($addr[$key])) {
                return (string) $addr[$key];
            }
        }
        if (!empty($nomData['name'])) {
            return (string) $nomData['name'];
        }
    }

    // Fallback 2: Nearest known corridor town along Livingstone <-> Kafue <-> Lusaka
    $bestName = '';
    $bestKm = PHP_FLOAT_MAX;
    foreach (corridor_known_places() as $place) {
        $d = haversine_km($lat, $lng, $place['lat'], $place['lng']);
        if ($d < $bestKm) {
            $bestKm = $d;
            $bestName = $place['name'];
        }
    }
    if ($bestName !== '' && $bestKm <= 45.0) {
        return $bestKm <= 12.0 ? $bestName : ('Near ' . $bestName);
    }
    return '';
}

/**
 * Forward-geocodes a Zambian town/stop name into ['lat' => float, 'lng' => float].
 * Priority:
 *   1. Built-in Livingstone <-> Kafue <-> Lusaka corridor places (instant)
 *   2. Google Maps Geocoding API (when GOOGLE_MAPS_API_KEY is configured)
 *   3. OpenStreetMap Nominatim search (free fallback)
 */
function geocode_place_in_zambia(string $placeName): ?array {
    $clean = trim($placeName);
    if ($clean === '') {
        return null;
    }

    // 1. Instant lookup in known corridor places
    $lower = strtolower($clean);
    foreach (corridor_known_places() as $p) {
        if (strtolower($p['name']) === $lower) {
            return ['lat' => (float) $p['lat'], 'lng' => (float) $p['lng']];
        }
    }

    // 2. Google Maps Geocoding API
    $apiKey = defined('GOOGLE_MAPS_API_KEY') ? GOOGLE_MAPS_API_KEY : (getenv('GOOGLE_MAPS_API_KEY') ?: '');
    if ($apiKey !== '' && !str_starts_with($apiKey, 'YOUR_')) {
        $url = 'https://maps.googleapis.com/maps/api/geocode/json?' . http_build_query([
            'address'    => $clean . ', Zambia',
            'components' => 'country:ZM',
            'key'        => $apiKey,
        ]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 6,
        ]);
        $resp = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http >= 200 && $http < 300 && $resp) {
            $data = json_decode((string) $resp, true);
            $loc = $data['results'][0]['geometry']['location'] ?? null;
            if ($loc && isset($loc['lat'], $loc['lng'])) {
                return ['lat' => (float) $loc['lat'], 'lng' => (float) $loc['lng']];
            }
        }
    }

    // 3. OpenStreetMap Nominatim search
    $nomUrl = 'https://nominatim.openstreetmap.org/search?' . http_build_query([
        'q'            => $clean . ', Zambia',
        'format'       => 'json',
        'limit'        => 1,
        'countrycodes' => 'zm',
    ]);
    $ch = curl_init($nomUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 6,
        CURLOPT_USERAGENT      => 'BusNstay/1.0 (https://boigrify.store)',
    ]);
    $nomResp = curl_exec($ch);
    $nomHttp = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($nomHttp >= 200 && $nomHttp < 300 && $nomResp) {
        $rows = json_decode((string) $nomResp, true);
        if (is_array($rows) && !empty($rows[0]['lat']) && !empty($rows[0]['lon'])) {
            return ['lat' => (float) $rows[0]['lat'], 'lng' => (float) $rows[0]['lon']];
        }
    }

    return null;
}

/**
 * Haversine distance in km between two GPS coordinates.
 */
function haversine_km(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $earthKm = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $earthKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

// ================== FIREBASE CLOUD MESSAGING (HTTP v1) ==================

function _fcm_base64url(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function _fcm_resolve_service_account(): ?array {
    $configured = defined('FIREBASE_SERVICE_ACCOUNT_JSON') ? FIREBASE_SERVICE_ACCOUNT_JSON : (getenv('FIREBASE_SERVICE_ACCOUNT_JSON') ?: '');
    $candidates = [];
    if ($configured && $configured !== '/path/to/firebase-service-account.json') {
        $candidates[] = $configured;
    }
    // Also check backend/secrets and project-local FIREBASE KEYS folders (both gitignored)
    foreach ([realpath(__DIR__ . '/../secrets'), realpath(__DIR__ . '/../../FIREBASE KEYS')] as $keyDir) {
        if ($keyDir && is_dir($keyDir)) {
            foreach (glob($keyDir . '/*firebase-adminsdk*.json') ?: [] as $f) {
                $candidates[] = $f;
            }
        }
    }

    foreach ($candidates as $path) {
        if ($path && is_file($path)) {
            $json = json_decode((string) file_get_contents($path), true);
            if (is_array($json) && !empty($json['client_email']) && !empty($json['private_key']) && !empty($json['project_id'])) {
                return $json;
            }
        }
    }
    return null;
}

function _fcm_get_access_token(array $sa): ?string {
    $now = time();
    $header  = _fcm_base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $payload = _fcm_base64url(json_encode([
        'iss'   => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud'   => $sa['token_uri'] ?? 'https://oauth2.googleapis.com/token',
        'iat'   => $now,
        'exp'   => $now + 3600,
    ]));

    $signingInput = "{$header}.{$payload}";
    $signature = '';
    $ok = openssl_sign($signingInput, $signature, $sa['private_key'], OPENSSL_ALGO_SHA256);
    if (!$ok) {
        error_log('[FCM] openssl_sign failed');
        return null;
    }

    $jwt = $signingInput . '.' . _fcm_base64url($signature);

    $ch = curl_init($sa['token_uri'] ?? 'https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]),
    ]);
    $resp = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http < 200 || $http >= 300) {
        error_log('[FCM] OAuth token error HTTP ' . $http . ': ' . $resp);
        return null;
    }
    $decoded = json_decode((string) $resp, true);
    return $decoded['access_token'] ?? null;
}

/**
 * Sends a push notification via FCM HTTP v1 API to a device token.
 */
function firebase_send_push(string $deviceToken, string $title, string $body, array $data = []): bool {
    if (trim($deviceToken) === '') {
        return false;
    }
    $sa = _fcm_resolve_service_account();
    if (!$sa) {
        error_log("[FCM] Service account JSON not found — skipped push to {$deviceToken}");
        return false;
    }

    $accessToken = _fcm_get_access_token($sa);
    if (!$accessToken) {
        return false;
    }

    $stringData = [];
    foreach ($data as $k => $v) {
        $stringData[(string) $k] = (string) $v;
    }

    $message = [
        'message' => [
            'token'        => $deviceToken,
            'notification' => [
                'title' => $title,
                'body'  => $body,
            ],
            'android' => [
                'priority'     => 'HIGH',
                'notification' => [
                    'sound'      => 'default',
                    'channel_id' => 'busnstay_orders',
                ],
            ],
        ],
    ];
    if ($stringData) {
        $message['message']['data'] = $stringData;
    }

    $url = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($sa['project_id']) . '/messages:send';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($message),
    ]);
    $resp = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http >= 200 && $http < 300) {
        return true;
    }
    error_log('[FCM] Send failed HTTP ' . $http . ': ' . $resp);
    return false;
}
