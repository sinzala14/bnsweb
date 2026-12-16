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

function google_maps_reverse_geocode(float $lat, float $lng): string {
    return '';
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
