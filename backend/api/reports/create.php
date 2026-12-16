<?php
/**
 * "Report a problem" — either app can submit one, from the Profile screen.
 * Admin reviews these in the admin portal.
 *
 * POST /api/reports   body: { subject, message }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';

$claims = require_auth();
$in = body_input();
$subject = trim($in['subject'] ?? '');
$message = trim($in['message'] ?? '');

if (!$subject || !$message) json_error('subject and message are required');

$pdo = get_db();
$pdo->prepare('INSERT INTO reports (user_id, role, subject, message) VALUES (?, ?, ?, ?)')
    ->execute([$claims['sub'], $claims['role'], $subject, $message]);

json_success([], 'Report submitted — the BusNstay team will review it.');
