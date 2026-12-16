<?php
/** Returns the current user for a valid token — used to restore a saved session. */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$claims = require_auth();

$pdo = get_db();
$stmt = $pdo->prepare('SELECT id, full_name, phone, email, role, created_at FROM users WHERE id = ?');
$stmt->execute([$claims['sub']]);
$user = $stmt->fetch();
if (!$user) json_error('User not found', 404);

json_success($user);
