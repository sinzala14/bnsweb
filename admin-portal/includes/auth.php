<?php
/** Session-based auth for Admin & Agent on Duty in the web portal. */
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

function admin_is_agent(): bool {
    return ($_SESSION['admin_role'] ?? 'admin') === 'agent';
}

function admin_require_login(bool $allowAgent = false): void {
    if (empty($_SESSION['admin_id'])) {
        $uri = $_SERVER['REQUEST_URI'] ?? 'dashboard.php';
        if (is_string($uri) && str_starts_with($uri, '/') && !str_starts_with($uri, '//')) {
            $_SESSION['admin_next'] = $uri;
        }
        header('Location: index.php');
        exit;
    }

    if (!$allowAgent && admin_is_agent()) {
        header('Location: approve_order.php');
        exit;
    }
}

function admin_login(array $user): void {
    $_SESSION['admin_id']   = $user['id'];
    $_SESSION['admin_name'] = $user['full_name'];
    $_SESSION['admin_role'] = $user['role'] ?? 'admin';
}

function admin_consume_redirect(): string {
    $fallback = admin_is_agent() ? 'approve_order.php' : 'dashboard.php';
    $next = $_SESSION['admin_next'] ?? $fallback;
    unset($_SESSION['admin_next']);
    if (
        !is_string($next) ||
        !str_starts_with($next, '/') ||
        str_starts_with($next, '//') ||
        $next === '/index.php' ||
        str_ends_with($next, '/admin-portal/index.php')
    ) {
        return $fallback;
    }
    if (admin_is_agent() && !str_contains($next, 'approve_order.php')) {
        return 'approve_order.php';
    }
    return $next;
}

function admin_logout(): void {
    session_destroy();
}
