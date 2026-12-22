<?php
/**
 * Agent Personal Key Login — signs an agent into the Flutter Agent App using
 * the EXACT same Personal Key (Employee PIN) they use for order approval.
 *
 * POST /api/agent/login-key
 * body: { personal_key: "4829", email?: "...", firebase_device_token?: "..." }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/agent_dispatch.php';

$in = body_input();
$personalKey = trim((string) ($in['personal_key'] ?? $in['employee_pin'] ?? $in['pin'] ?? ''));
$emailHint   = trim((string) ($in['email'] ?? ''));
$fcmToken    = trim((string) ($in['firebase_device_token'] ?? ''));

if ($personalKey === '' || !preg_match('/^[0-9]{4,8}$/', $personalKey)) {
    json_error('Enter your 4 to 8 digit Personal Key (Employee PIN).');
}

$pdo = get_db();
$lookup = lookup_employee_by_personal_key($pdo, $personalKey, true, $emailHint ?: null);

if ($lookup['ambiguous']) {
    json_error(
        'More than one account shares this default key. Enter your email as well, or ask Admin to assign your unique Personal Key in Agent on Duty.',
        409
    );
}

$agent = $lookup['employee'];
if (!$agent) {
    json_error('Invalid Personal Key. Check your assigned approval key with BusNstay Admin.', 401);
}

if ($fcmToken !== '') {
    $pdo->prepare('UPDATE users SET firebase_device_token = ?, updated_at = now() WHERE id = ?')
        ->execute([$fcmToken, $agent['id']]);
}

// Fetch any pending leave request so UI reflects it immediately upon login
$leaveStmt = $pdo->prepare(
    "SELECT id, reason, status, admin_note, created_at, reviewed_at
     FROM agent_leave_requests
     WHERE agent_id = ?
     ORDER BY created_at DESC
     LIMIT 1"
);
$leaveStmt->execute([$agent['id']]);
$latestLeave = $leaveStmt->fetch() ?: null;

$token = issue_jwt([
    'sub'         => $agent['id'],
    'role'        => 'agent',
    'actual_role' => $agent['role'],
    'stop_id'     => $agent['agent_stop_id'] ?? null,
]);

json_success([
    'token' => $token,
    'agent' => [
        'id'                    => $agent['id'],
        'full_name'             => $agent['full_name'],
        'email'                 => $agent['email'],
        'phone'                 => $agent['phone'],
        'role'                  => 'agent',
        'stop_id'               => $agent['agent_stop_id'],
        'stop_name'             => $agent['stop_name'] ?? 'Unassigned Stop',
        'agent_number'          => $agent['agent_number'] !== null ? (int) $agent['agent_number'] : null,
        'is_on_duty'            => (bool) $agent['is_on_duty'],
        'cycle_handled_count'   => (int) ($agent['cycle_handled_count'] ?? 0),
        'total_assigned_orders' => (int) ($agent['total_assigned_orders'] ?? 0),
        'latest_leave_request'  => $latestLeave,
    ],
], 'Signed in with Personal Key');
