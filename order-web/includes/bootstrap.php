<?php
/**
 * BusNstay Ordering Web — shared bootstrap, DB connection, cart helpers,
 * approval code generator, and WhatsApp order message builder.
 */
if (session_status() === PHP_SESSION_NONE) {
    $ttl = 86400; // 24 hours
    ini_set('session.gc_maxlifetime', (string) $ttl);
    ini_set('session.cookie_lifetime', (string) $ttl);
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    session_set_cookie_params([
        'lifetime' => $ttl,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

if (!headers_sent() && !str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/') && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'image.php') {
    header('Content-Type: text/html; charset=UTF-8');
}

require_once __DIR__ . '/../../backend/includes/env_loader.php';
require_once __DIR__ . '/../../backend/config/config.php';
require_once __DIR__ . '/../../backend/includes/mailer.php';
require_once __DIR__ . '/../../backend/modules/pricing/FeeCalculator.php';
require_once __DIR__ . '/../../backend/modules/eta/EtaCalculator.php';

function order_db(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = getenv('DB_PORT') ?: '5432';
    $name = getenv('DB_NAME') ?: 'busnstay';
    $user = getenv('DB_USER') ?: 'postgres';
    $pass = getenv('DB_PASS') ?: '1234';

    $pdo = new PDO("pgsql:host={$host};port={$port};dbname={$name}", $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("SET timezone = 'Africa/Lusaka'");
    return $pdo;
}

function h(?string $value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function menu_image_url(?string $rawUrl): ?string {
    if (!$rawUrl) {
        return null;
    }
    if (preg_match('#^https?://#i', $rawUrl)) {
        return $rawUrl;
    }
    $base = basename($rawUrl);
    if ($base !== '' && preg_match('/^[a-f0-9]{16,32}\.(jpg|jpeg|png|webp|gif|jfif)$/i', $base)) {
        return 'image.php?file=' . rawurlencode($base);
    }
    return null;
}

/**
 * Cart structure in session:
 * $_SESSION['bn_cart'] = [
 *   'restaurant_id'   => string|null,
 *   'restaurant_name' => string|null,
 *   'stop_id'         => string|null,
 *   'stop_name'       => string|null,
 *   'items'           => [ menu_item_id => ['id', 'name', 'price', 'qty', 'image_url'] ]
 * ];
 */
function cart_get(): array {
    if (empty($_SESSION['bn_cart']) || !is_array($_SESSION['bn_cart'])) {
        $_SESSION['bn_cart'] = [
            'restaurant_id'   => null,
            'restaurant_name' => null,
            'stop_id'         => null,
            'stop_name'       => null,
            'items'           => [],
        ];
    }
    return $_SESSION['bn_cart'];
}

function cart_save(array $cart): void {
    if (empty($cart['items'])) {
        $cart = [
            'restaurant_id'   => null,
            'restaurant_name' => null,
            'stop_id'         => null,
            'stop_name'       => null,
            'items'           => [],
        ];
    }
    $_SESSION['bn_cart'] = $cart;
}

function cart_clear(): void {
    $_SESSION['bn_cart'] = [
        'restaurant_id'   => null,
        'restaurant_name' => null,
        'stop_id'         => null,
        'stop_name'       => null,
        'items'           => [],
    ];
}

function cart_summary(): array {
    $cart = cart_get();
    $count = 0;
    $subtotal = 0.0;
    foreach ($cart['items'] as $item) {
        $qty = (int) $item['qty'];
        $count += $qty;
        $subtotal += ((float) $item['price']) * $qty;
    }
    $fee = $count > 0 ? FeeCalculator::DELIVERY_FEE : 0.0;
    $grandTotal = $count > 0 ? FeeCalculator::grandTotal($subtotal, $fee) : 0.0;

    return [
        'restaurant_id'   => $cart['restaurant_id'],
        'restaurant_name' => $cart['restaurant_name'],
        'stop_id'         => $cart['stop_id'],
        'stop_name'       => $cart['stop_name'],
        'items'           => array_values($cart['items']),
        'count'           => $count,
        'subtotal'        => round($subtotal, 2),
        'delivery_fee'    => round($fee, 2),
        'grand_total'     => round($grandTotal, 2),
    ];
}

/**
 * Generates an unmistakable uppercase approval code like BN-7K4X29.
 */
function generate_approval_code(PDO $pdo): string {
    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $len = strlen($alphabet);
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $code = 'BN-';
        for ($i = 0; $i < 6; $i++) {
            $code .= $alphabet[random_int(0, $len - 1)];
        }
        $stmt = $pdo->prepare('SELECT 1 FROM orders WHERE approval_code = ?');
        $stmt->execute([$code]);
        if (!$stmt->fetchColumn()) {
            return $code;
        }
    }
    return 'BN-' . strtoupper(bin2hex(random_bytes(3)));
}

function admin_approval_link_by_order(string $orderId): string {
    return ADMIN_PORTAL_URL . '/approve_order.php?order_id=' . rawurlencode($orderId);
}

function normalize_whatsapp_digits(string $phone): string {
    return preg_replace('/\D+/', '', $phone);
}

function build_whatsapp_order_message(array $order, array $items): string {
    $orderRef   = strtoupper(substr($order['id'], 0, 8));
    $approveUrl = admin_approval_link_by_order($order['id']);
    $methodLabel = match ($order['payment_channel'] ?? $order['payment_method'] ?? 'whatsapp') {
        'mtn_momo'     => 'MTN Mobile Money',
        'airtel_money' => 'Airtel Money',
        default        => 'WhatsApp Order (Pay via Mobile Money)',
    };

    $lines = [];
    $lines[] = '*BUSNSTAY NEW FOOD ORDER*';
    $lines[] = 'Order Ref: *#' . $orderRef . '*';
    $lines[] = '';
    $lines[] = '*Customer:* ' . $order['traveler_name'];
    $lines[] = '*Phone:* ' . $order['traveler_phone'];
    $lines[] = '*Bus:* ' . ($order['bus_name'] ?: 'Not specified');
    $lines[] = '*Stop:* ' . $order['stop_name'];
    $lines[] = '*Restaurant:* ' . $order['restaurant_name'];
    $lines[] = '*Est. Arrival:* ' . date('H:i, d M Y', strtotime($order['estimated_arrival']));
    $lines[] = '*Payment:* ' . $methodLabel;
    if (!empty($order['payment_phone'])) {
        $lines[] = '*MoMo Number:* ' . $order['payment_phone'];
    }
    $lines[] = '';
    $lines[] = '*Order Items:*';
    foreach ($items as $it) {
        $lines[] = sprintf(
            '- %dx %s (K%s)',
            (int) $it['quantity'],
            $it['item_name'],
            number_format((float) $it['line_total'], 2)
        );
    }
    $lines[] = '';
    $lines[] = 'Subtotal: K' . number_format((float) $order['subtotal'], 2);
    $lines[] = 'Delivery Fee: K' . number_format((float) $order['fee_amount'], 2);
    $lines[] = '*Grand Total: K' . number_format((float) $order['total_amount'], 2) . '*';
    if (!empty($order['special_instructions'])) {
        $lines[] = 'Notes: ' . $order['special_instructions'];
    }
    $lines[] = '';
    $lines[] = 'Admin Approval Link:';
    $lines[] = $approveUrl;

    return implode("\n", $lines);
}

function build_whatsapp_url(string $message): string {
    $digits = normalize_whatsapp_digits(WHATSAPP_ORDER_NUMBER);
    return 'https://wa.me/' . $digits . '?text=' . rawurlencode($message);
}

function customer_user(): ?array {
    if (empty($_SESSION['bn_user']['id'])) {
        return null;
    }
    return $_SESSION['bn_user'];
}

function customer_login(array $user): void {
    $_SESSION['bn_user'] = [
        'id'        => (string) $user['id'],
        'full_name' => (string) $user['full_name'],
        'email'     => (string) ($user['email'] ?? ''),
        'phone'     => (string) ($user['phone'] ?? ''),
    ];
}

function customer_logout(): void {
    unset($_SESSION['bn_user']);
}

function safe_next_page(?string $next, string $fallback = 'index.php'): string {
    $allowed = ['index.php', 'checkout.php', 'track.php'];
    $clean = basename((string) ($next ?? ''));
    return in_array($clean, $allowed, true) ? $clean : $fallback;
}

function get_agent_on_duty_email(PDO $pdo): string {
    try {
        $val = $pdo->query("SELECT value FROM system_settings WHERE key = 'agent_on_duty_email'")->fetchColumn();
        $email = trim((string) ($val ?: ''));
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : '';
    } catch (Exception $e) {
        return '';
    }
}

/**
 * Finds or creates a traveler account by phone/email so web orders plug
 * seamlessly into the existing orders.traveler_id foreign key.
 */
function find_or_create_web_traveler(PDO $pdo, string $fullName, string $phone, ?string $email): string {
    $cleanPhone = trim($phone);
    $cleanEmail = $email ? strtolower(trim($email)) : null;

    $stmt = $pdo->prepare('SELECT id FROM users WHERE phone = ? LIMIT 1');
    $stmt->execute([$cleanPhone]);
    $existingId = $stmt->fetchColumn();
    if ($existingId) {
        return (string) $existingId;
    }

    if ($cleanEmail) {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1');
        $stmt->execute([$cleanEmail]);
        $existingId = $stmt->fetchColumn();
        if ($existingId) {
            return (string) $existingId;
        }
    }

    $randomHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);
    $ins = $pdo->prepare(
        "INSERT INTO users (full_name, phone, email, password_hash, role)
         VALUES (?, ?, ?, ?, 'traveler')
         RETURNING id"
    );
    $ins->execute([$fullName, $cleanPhone, $cleanEmail ?: null, $randomHash]);
    return (string) $ins->fetchColumn();
}
