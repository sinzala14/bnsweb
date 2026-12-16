<?php
/**
 * BusNstay - Global configuration & third-party API keys.
 * In production, load these from environment variables, not hard-coded values.
 */
require_once __DIR__ . '/../includes/env_loader.php';

// ---------- Timezone ----------
// Central Africa Time (C.A.T, UTC+2 / Zambia)
date_default_timezone_set('Africa/Lusaka');

// ---------- App ----------
define('APP_ENV', getenv('APP_ENV') ?: 'development');
$envUrl = getenv('APP_URL');
if ($envUrl) {
    define('APP_URL', $envUrl);
} else {
    $scheme = (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost:8080');
    define('APP_URL', "$scheme://$host");
}
define('JWT_SECRET', getenv('JWT_SECRET') ?: 'change-this-in-production');
define('JWT_TTL_SECONDS', 60 * 60 * 24 * 30); // 30 days — "remember me" session length

// ---------- GOOGLE MAPS PLACEHOLDER ----------
// Used for: reverse geocoding traveler's GPS position, distance/ETA calculations
// between traveler and restaurant, and rendering the stop map in the apps.
// Get a key at https://console.cloud.google.com/ (enable Maps SDK, Geocoding API, Distance Matrix API)
define('GOOGLE_MAPS_API_KEY', getenv('GOOGLE_MAPS_API_KEY') ?: 'YOUR_GOOGLE_MAPS_API_KEY');

// ---------- FIREBASE PLACEHOLDER ----------
// Used for: push notifications to traveler ("Your order is Ready!") and to
// vendor ("New order received"). Uses Firebase Cloud Messaging (FCM) HTTP v1 API.
define('FIREBASE_PROJECT_ID', getenv('FIREBASE_PROJECT_ID') ?: 'YOUR_FIREBASE_PROJECT_ID');
define('FIREBASE_SERVICE_ACCOUNT_JSON', getenv('FIREBASE_SERVICE_ACCOUNT_JSON') ?: '/path/to/firebase-service-account.json');

// ---------- PAYMENT PROVIDERS ----------
// Direct integrations — no aggregator. See backend/modules/payment/ for
// the pluggable interface; add a new provider by adding one class there
// and one line in PaymentGateway::PROVIDERS.
// MTN MoMo: https://momodeveloper.mtn.com/   Airtel: https://developers.airtel.africa/
define('MTN_MOMO_API_KEY', getenv('MTN_MOMO_API_KEY') ?: 'YOUR_MTN_MOMO_API_KEY');
define('MTN_MOMO_API_SECRET', getenv('MTN_MOMO_API_SECRET') ?: 'YOUR_MTN_MOMO_API_SECRET');
define('PLATFORM_COMMISSION_PERCENT', 10); // % commission held back before vendor payout

// ---------- CORS (mobile apps + admin portal call this API) ----------
define('ALLOWED_ORIGINS', ['*']); // tighten in production

// ---------- AIRTEL MONEY ----------
define(
    'AIRTEL_MONEY_BASE_URL',
    getenv('AIRTEL_MONEY_BASE_URL')
    ?: 'https://openapi.airtel.co.zm'
);

define(
    'AIRTEL_MONEY_CLIENT_ID',
    getenv('AIRTEL_MONEY_CLIENT_ID')
    ?: 'YOUR_AIRTEL_CLIENT_ID'
);

define(
    'AIRTEL_MONEY_CLIENT_SECRET',
    getenv('AIRTEL_MONEY_CLIENT_SECRET')
    ?: 'YOUR_AIRTEL_CLIENT_SECRET'
);

// ---------- WEB ORDERING & MANUAL PAYMENT APPROVAL ----------
// Used while Broadpay approval is pending: customers send WhatsApp orders
// or Mobile Money payments to this number, then admin approves via code/link.
define('WHATSAPP_ORDER_NUMBER', getenv('WHATSAPP_ORDER_NUMBER') ?: '+260761540501');
define('ADMIN_MOMO_NUMBER', getenv('ADMIN_MOMO_NUMBER') ?: '+260761540501');
$isLocalHost = isset($_SERVER['HTTP_HOST']) && str_starts_with($_SERVER['HTTP_HOST'], 'localhost');
define('ADMIN_PORTAL_URL', rtrim(getenv('ADMIN_PORTAL_URL') ?: ($isLocalHost ? 'http://localhost:8081' : 'https://boigrify.store/admin-portal'), '/'));
define('ORDER_WEB_URL', rtrim(getenv('ORDER_WEB_URL') ?: ($isLocalHost ? 'http://localhost:8083' : 'https://boigrify.store/order-web'), '/'));

// ---------- EMAIL (RESEND) ----------
define('RESEND_API_KEY', getenv('RESEND_API_KEY') ?: '');
define('MAIL_FROM_EMAIL', getenv('MAIL_FROM_EMAIL') ?: 'no-reply@boigrify.store');
define('MAIL_FROM_NAME', getenv('MAIL_FROM_NAME') ?: 'busNstay');


