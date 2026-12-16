<?php
/** Simple session-based admin auth for the web portal (separate from the mobile JWT API). */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function admin_require_login(): void {
    if (empty($_SESSION['admin_id'])) {
        $uri = $_SERVER['REQUEST_URI'] ?? 'dashboard.php';
        if (is_string($uri) && str_starts_with($uri, '/') && !str_starts_with($uri, '//')) {
            $_SESSION['admin_next'] = $uri;
        }
        header('Location: index.php');
        exit;
    }
}

function admin_login(array $user): void {
    $_SESSION['admin_id'] = $user['id'];
    $_SESSION['admin_name'] = $user['full_name'];
}

function admin_consume_redirect(): string {
    $next = $_SESSION['admin_next'] ?? 'dashboard.php';
    unset($_SESSION['admin_next']);
    if (
        !is_string($next) ||
        !str_starts_with($next, '/') ||
        str_starts_with($next, '//') ||
        $next === '/index.php' ||
        str_ends_with($next, '/admin-portal/index.php')
    ) {
        return 'dashboard.php';
    }
    return $next;
}

function admin_logout(): void {
    session_destroy();
}
