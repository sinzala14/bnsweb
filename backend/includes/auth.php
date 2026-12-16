<?php
/**
 * Minimal JWT issue/verify (HS256) with no external dependency.
 * Swap for firebase/php-jwt via composer in a real deployment if preferred.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

function base64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}
function base64url_decode(string $data): string {
    return base64_decode(strtr($data, '-_', '+/'));
}

function issue_jwt(array $claims): string {
    $header = base64url_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $claims['exp'] = time() + JWT_TTL_SECONDS;
    $payload = base64url_encode(json_encode($claims));
    $signature = base64url_encode(hash_hmac('sha256', "$header.$payload", JWT_SECRET, true));
    return "$header.$payload.$signature";
}

function verify_jwt(string $token): ?array {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    [$header, $payload, $signature] = $parts;
    $expected = base64url_encode(hash_hmac('sha256', "$header.$payload", JWT_SECRET, true));
    if (!hash_equals($expected, $signature)) return null;
    $claims = json_decode(base64url_decode($payload), true);
    if (!$claims || ($claims['exp'] ?? 0) < time()) return null;
    return $claims;
}

/** Reads Authorization: Bearer <token> and returns claims, or sends 401. */
function require_auth(?string $requiredRole = null): array {
    $authHeader = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';
    if ($authHeader === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower((string) $k) === 'authorization') {
                $authHeader = (string) $v;
                break;
            }
        }
    }
    if ($authHeader === '' && function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $k => $v) {
            if (strtolower((string) $k) === 'authorization') {
                $authHeader = (string) $v;
                break;
            }
        }
    }
    if (!preg_match('/Bearer\s+(.+)/i', $authHeader, $m)) {
        json_error('Missing or invalid Authorization header', 401);
    }
    $claims = verify_jwt($m[1]);
    if (!$claims) {
        json_error('Invalid or expired token', 401);
    }
    if ($requiredRole && ($claims['role'] ?? '') !== $requiredRole) {
        json_error('Forbidden: insufficient role', 403);
    }

    // Check is_frozen live (not just at login) so a freeze takes effect
    // immediately, even for someone already signed in with a valid 30-day token.
    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT is_frozen FROM users WHERE id = ?');
    $stmt->execute([$claims['sub']]);
    $row = $stmt->fetch();
    if (!$row) {
        json_error('Account not found', 401);
    }
    if ($row['is_frozen']) {
        json_error('This account has been frozen. Contact BusNstay support for help.', 403);
    }

    return $claims;
}
