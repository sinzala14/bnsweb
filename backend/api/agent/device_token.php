<?php
/**
 * Save Firebase Cloud Messaging (FCM) device token for an agent so they receive
 * instant push alerts when orders are assigned or off-duty requests are reviewed.
 *
 * POST /api/agent/device-token
 * body: { firebase_device_token }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/agent_dispatch.php';

$claims = require_auth('agent');
$in = body_input();
$fcmToken = trim((string) ($in['firebase_device_token'] ?? ''));

if ($fcmToken === '') {
    json_error('firebase_device_token is required');
}

$pdo = get_db();
ensure_agent_dispatch_schema($pdo);
$pdo->prepare('UPDATE users SET firebase_device_token = ?, updated_at = now() WHERE id = ?')
    ->execute([$fcmToken, $claims['sub']]);

json_success(['saved' => true], 'Agent device token saved');
