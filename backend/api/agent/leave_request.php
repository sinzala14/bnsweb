<?php
/**
 * Submit an Off-Duty / Sick Request from the Agent App.
 * The agent stays in their current duty state until Admin reviews & approves
 * the off-duty request in Admin Portal -> Agent on Duty.
 *
 * POST /api/agent/leave-request
 * body: { reason: "Feeling sick / fever" }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/agent_dispatch.php';

$claims = require_auth('agent');
$in = body_input();
$reason = trim((string) ($in['reason'] ?? ''));

if ($reason === '' || strlen($reason) < 3) {
    json_error('Please enter a brief reason for going off duty (e.g. feeling sick).');
}

$pdo = get_db();
ensure_agent_dispatch_schema($pdo);

$uStmt = $pdo->prepare('SELECT id, full_name, agent_stop_id, agent_number, is_on_duty FROM users WHERE id = ? LIMIT 1');
$uStmt->execute([$claims['sub']]);
$agent = $uStmt->fetch();
if (!$agent) {
    json_error('Agent not found', 404);
}

if (empty($agent['is_on_duty'])) {
    json_error('You are already marked Off Duty by Admin.');
}

// Check if a pending request already exists; update it instead of creating duplicates
$existingStmt = $pdo->prepare(
    "SELECT id FROM agent_leave_requests WHERE agent_id = ? AND status = 'pending' ORDER BY created_at DESC LIMIT 1"
);
$existingStmt->execute([$agent['id']]);
$existingId = $existingStmt->fetchColumn();

if ($existingId) {
    $pdo->prepare('UPDATE agent_leave_requests SET reason = ?, created_at = now() WHERE id = ?')
        ->execute([$reason, $existingId]);
    $reqId = (string) $existingId;
} else {
    $ins = $pdo->prepare(
        "INSERT INTO agent_leave_requests (agent_id, stop_id, reason, status)
         VALUES (?, ?, ?, 'pending')
         RETURNING id"
    );
    $ins->execute([$agent['id'], $agent['agent_stop_id'], $reason]);
    $reqId = (string) $ins->fetchColumn();
}

$outStmt = $pdo->prepare(
    'SELECT id, reason, status, admin_note, created_at, reviewed_at FROM agent_leave_requests WHERE id = ?'
);
$outStmt->execute([$reqId]);

json_success([
    'leave_request' => $outStmt->fetch(),
], 'Off-duty request sent to Admin for approval.');
