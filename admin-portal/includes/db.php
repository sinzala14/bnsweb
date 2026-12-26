<?php
/**
 * Admin portal DB connection (same PostgreSQL database as the API).
 * Reuses the backend's .env loader/file so you only maintain one copy of
 * DB_HOST/DB_USER/etc — see backend/.env.
 */
require_once __DIR__ . '/../../backend/includes/env_loader.php';
require_once __DIR__ . '/../../backend/config/config.php';

function admin_db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = getenv('DB_PORT') ?: '5432';
    $name = getenv('DB_NAME') ?: 'busnstay';
    $user = getenv('DB_USER') ?: 'postgres';
    $pass = getenv('DB_PASS') ?: '1234';
    $pdo = new PDO("pgsql:host={$host};port={$port};dbname={$name}", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("SET timezone = 'Africa/Lusaka'");
    return $pdo;
}
