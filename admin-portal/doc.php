<?php
/**
 * Authenticated Admin-Only Document Viewer for Restaurant Verification Docs
 * (Business registration & Owner National ID stored in /uploads/docs).
 */
require_once __DIR__ . '/includes/auth.php';
admin_require_login(false);

$name = basename($_GET['file'] ?? '');
if ($name === '' || !preg_match('/^[a-f0-9]{16,32}\.(jpg|jpeg|png|webp|pdf|jfif)$/i', $name)) {
    http_response_code(404);
    exit;
}

$root = realpath(__DIR__ . '/../uploads/docs');
$path = $root ? realpath($root . DIRECTORY_SEPARATOR . $name) : false;
if (!$root || !$path || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) {
    http_response_code(404);
    exit;
}

$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
$mime = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'jfif' => 'image/jpeg',
    'png'  => 'image/png',
    'webp' => 'image/webp',
    'pdf'  => 'application/pdf',
][$ext] ?? 'application/octet-stream';

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="' . $name . '"');
header('X-Content-Type-Options: nosniff');
readfile($path);
