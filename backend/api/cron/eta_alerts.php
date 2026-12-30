<?php
/**
 * Cron / Scheduler endpoint for 40-min and 10-min pre-ETA arrival notifications.
 *
 * GET/POST /backend/api/cron/eta_alerts.php
 * Safe to call every 1–2 minutes; each order's 40m and 10m alerts fire at most once.
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/eta_alerts.php';

$pdo = get_db();
$result = dispatch_due_eta_alerts($pdo, true);
json_success($result, 'ETA arrival alerts processed');
