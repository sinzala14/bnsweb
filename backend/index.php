<?php
/**
 * BusNstay API entrypoint / router.
 * Simple front-controller so every request goes through CORS + routing.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/response.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

// Serve uploaded menu item images directly — they live in the shared
// /uploads folder at the project root (written to by the admin portal's
// image upload) so both the traveler app and the web demo can load them
// from this same API origin.
$rawPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($rawPath, '/uploads/')) {
    $filePath = realpath(__DIR__ . '/../uploads' . substr($rawPath, strlen('/uploads')));
    $uploadsRoot = realpath(__DIR__ . '/../uploads');
    if ($filePath && $uploadsRoot && str_starts_with($filePath, $uploadsRoot) && is_file($filePath)) {
        if (function_exists('mime_content_type')) {
            $mime = mime_content_type($filePath) ?: 'application/octet-stream';
        } else {
            $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            $mimes = [
                'jpg'  => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'jfif' => 'image/jpeg',
                'png'  => 'image/png',
                'gif'  => 'image/gif',
                'webp' => 'image/webp',
            ];
            $mime = $mimes[$ext] ?? 'application/octet-stream';
        }
        header('Content-Type: ' . $mime);
        readfile($filePath);
        exit;
    }
    http_response_code(404);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Allow the API to run at the domain root (/api/...) or inside a
// subdirectory such as /backend/api/... without changing route matching.
$path = preg_replace('#^.*?/api(?=/|$)#', '', $path, 1);

$routes = [
    'POST /auth/register'              => 'api/auth/register.php',
    'POST /auth/login'                 => 'api/auth/login.php',
    'GET /auth/me'                     => 'api/auth/me.php',

    'GET /routes/stops'                => 'api/routes/stops.php',

    'GET /restaurants'                 => 'api/restaurants/list.php',
    'GET /restaurants/menu'            => 'api/restaurants/menu.php',
    'GET /restaurants/featured'        => 'api/restaurants/featured.php',

    'POST /orders'                     => 'api/orders/create.php',
    'GET /orders/track'                => 'api/orders/status.php',
    'GET /orders/history'              => 'api/orders/history.php',
    'PATCH /orders/eta'                => 'api/orders/eta.php',
    'PATCH /orders/status'             => 'api/vendor/update_order_status.php',
    'PATCH /orders/simulate-payment'   => 'api/orders/simulate_payment.php',
    'PATCH /orders/demo-advance-status' => 'api/orders/demo_advance_status.php',
    'POST /orders/location-ping'       => 'api/orders/location_ping.php',

    'GET /vendor/orders'               => 'api/vendor/orders.php',
    'GET /vendor/history'              => 'api/vendor/history.php',
    'POST /vendor/register'            => 'api/vendor/register.php',
    'POST /vendor/login-code'          => 'api/vendor/login_code.php',
    'POST /vendor/device-token'        => 'api/vendor/device_token.php',
    'GET /vendor/restaurant'           => 'api/vendor/restaurant.php',
    'GET /vendor/menu-items'           => 'api/vendor/menu_items.php',
    'POST /vendor/menu-items'          => 'api/vendor/menu_items.php',

    'POST /agent/login-key'            => 'api/agent/login_key.php',
    'POST /agent/device-token'         => 'api/agent/device_token.php',
    'GET /agent/profile'               => 'api/agent/profile.php',
    'POST /agent/leave-request'        => 'api/agent/leave_request.php',
    'GET /agent/orders'                => 'api/agent/orders.php',
    'PATCH /agent/meal-tracking'       => 'api/agent/update_meal_tracking.php',
    'POST /agent/complete-delivery'    => 'api/agent/complete_delivery.php',

    'POST /reports'                    => 'api/reports/create.php',

    'POST /payments/webhook'           => 'api/orders/payment_webhook.php',

    'GET /admin/vendors'               => 'api/admin/vendors.php',
    'POST /admin/vendors'              => 'api/admin/vendors.php',
    'GET /admin/menu-submissions'      => 'api/admin/menu_submissions.php',
    'PATCH /admin/menu-submissions'    => 'api/admin/menu_submissions.php',
    'GET /admin/routes'                => 'api/admin/routes.php',
    'POST /admin/routes'               => 'api/admin/routes.php',
];

$key = $_SERVER['REQUEST_METHOD'] . ' ' . rtrim($path, '/');
if (isset($routes[$key])) {
    require __DIR__ . '/' . $routes[$key];
} else {
    json_error('Not found: ' . $key, 404);
}
