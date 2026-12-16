<?php
/**
 * Third-party integration stubs. Each function is a clearly marked
 * placeholder — replace the body with the real SDK/HTTP call.
 */
require_once __DIR__ . '/../config/config.php';

// ================== GOOGLE MAPS ==================

/**
 * GOOGLE MAPS PLACEHOLDER
 * Call the Distance Matrix API to get driving duration between the traveler's
 * current position and the selected stop, to sanity-check/auto-suggest an ETA.
 *
 * Real implementation:
 *   $url = "https://maps.googleapis.com/maps/api/distancematrix/json?" . http_build_query([
 *       'origins' => "$fromLat,$fromLng",
 *       'destinations' => "$toLat,$toLng",
 *       'key' => GOOGLE_MAPS_API_KEY,
 *   ]);
 *   $resp = json_decode(file_get_contents($url), true);
 *   return $resp['rows'][0]['elements'][0]['duration']['value']; // seconds
 */
function google_maps_eta_seconds(float $fromLat, float $fromLng, float $toLat, float $toLng): int {
    // TODO: replace with real Google Distance Matrix API call
    return 0;
}

/**
 * GOOGLE MAPS PLACEHOLDER
 * Reverse-geocode traveler coordinates into a human-readable location,
 * used when the traveler opts to auto-detect their location instead of
 * typing it in manually.
 */
function google_maps_reverse_geocode(float $lat, float $lng): string {
    // TODO: replace with real Google Geocoding API call
    return '';
}

// ================== FIREBASE ==================

/**
 * FIREBASE PLACEHOLDER
 * Send a push notification via Firebase Cloud Messaging (FCM HTTP v1 API)
 * to a traveler or vendor device token, e.g. order status changes.
 *
 * Real implementation uses an OAuth2 access token minted from the service
 * account JSON at FIREBASE_SERVICE_ACCOUNT_JSON, then POSTs to:
 *   https://fcm.googleapis.com/v1/projects/{FIREBASE_PROJECT_ID}/messages:send
 */
function firebase_send_push(string $deviceToken, string $title, string $body, array $data = []): bool {
    // TODO: replace with real FCM HTTP v1 call
    error_log("[FIREBASE STUB] push to {$deviceToken}: {$title} - {$body}");
    return true;
}

// ================== PAYMENTS ==================
// Payment handling has moved to backend/modules/payment/ — see
// PaymentGateway::forMethod() and PaymentProviderInterface. This keeps
// direct provider integrations (MTN MoMo, Airtel Money, bank APIs)
// swappable behind one interface instead of hard-coded here.
