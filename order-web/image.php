<?php
/**
 * Public image proxy for approved restaurant menu photos stored in /uploads/menu.
 */
$name = basename($_GET['file'] ?? '');
if ($name === '' || !preg_match('/^[a-f0-9]{16,32}\.(jpg|jpeg|png|webp|gif|jfif)$/i', $name)) {
    http_response_code(404);
    exit;
}

$root = realpath(__DIR__ . '/../uploads/menu');
$path = $root ? realpath($root . DIRECTORY_SEPARATOR . $name) : false;
if (!$root || !$path || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) {
    http_response_code(404);
    exit;
}

$mime = function_exists('mime_content_type') ? mime_content_type($path) : false;
if (!$mime) {
    $mime = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'jfif' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'gif'  => 'image/gif',
    ][strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? '';
}

$allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
if (!in_array($mime, $allowed, true)) {
    http_response_code(415);
    exit;
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($path);
