<?php
/**
 * Live agent profile, stop assignment, round-robin circle state, daily stats,
 * and latest off-duty/sick leave request status.
 *
 * GET /api/agent/profile
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/agent_dispatch.php';

$claims = require_auth('agent');
$pdo = get_db();
ensure_agent_dispatch_schema($pdo);

$stmt = $pdo->prepare(
    "SELECT u.id, u.full_name, u.email, u.phone, u.role,
            u.agent_stop_id, u.agent_number, u.is_on_duty,
            u.cycle_handled_count, u.total_assigned_orders,
            s.name AS stop_name
     FROM users u
     LEFT JOIN stops s ON s.id = u.agent_stop_id
     WHERE u.id = ?
     LIMIT 1"
);
$stmt->execute([$claims['sub']]);
$agent = $stmt->fetch();
if (!$agent) {
    json_error('Agent account not found', 404);
}

$stopAgentsOnDuty = 0;
if (!empty($agent['agent_stop_id'])) {
    $cStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM users
         WHERE role = 'agent' AND agent_stop_id = ? AND is_on_duty = true AND is_frozen = false"
    );
    $cStmt->execute([$agent['agent_stop_id']]);
    $stopAgentsOnDuty = (int) $cStmt->fetchColumn();
}

$statsStmt = $pdo->prepare(
    "SELECT
        COUNT(*) FILTER (WHERE delivery_status IN ('pending', 'out_for_delivery') AND status IN ('confirmed', 'preparing', 'ready')) AS active_count,
        COUNT(*) FILTER (WHERE delivery_status = 'delivered' AND COALESCE(delivered_at, updated_at)::date = CURRENT_DATE) AS delivered_today,
        COUNT(*) FILTER (WHERE delivery_status = 'failed' AND COALESCE(delivered_at, updated_at)::date = CURRENT_DATE) AS failed_today
     FROM orders
     WHERE assigned_agent_id = ?"
);
$statsStmt->execute([$agent['id']]);
$stats = $statsStmt->fetch() ?: ['active_count' => 0, 'delivered_today' => 0, 'failed_today' => 0];

$leaveStmt = $pdo->prepare(
    "SELECT lr.id, lr.reason, lr.status, lr.admin_note, lr.created_at, lr.reviewed_at,
            adm.full_name AS reviewed_by_name
     FROM agent_leave_requests lr
     LEFT JOIN users adm ON adm.id = lr.reviewed_by
     WHERE lr.agent_id = ?
     ORDER BY lr.created_at DESC
     LIMIT 5"
);
$leaveStmt->execute([$agent['id']]);
$leaveHistory = $leaveStmt->fetchAll();

json_success([
    'id'                    => $agent['id'],
    'full_name'             => $agent['full_name'],
    'email'                 => $agent['email'],
    'phone'                 => $agent['phone'],
    'stop_id'               => $agent['agent_stop_id'],
    'stop_name'             => $agent['stop_name'] ?? 'Unassigned Stop',
    'agent_number'          => $agent['agent_number'] !== null ? (int) $agent['agent_number'] : null,
    'is_on_duty'            => (bool) $agent['is_on_duty'],
    'cycle_handled_count'   => (int) $agent['cycle_handled_count'],
    'total_assigned_orders' => (int) $agent['total_assigned_orders'],
    'stop_agents_on_duty'   => $stopAgentsOnDuty,
    'active_count'          => (int) ($stats['active_count'] ?? 0),
    'delivered_today'       => (int) ($stats['delivered_today'] ?? 0),
    'failed_today'          => (int) ($stats['failed_today'] ?? 0),
    'latest_leave_request'  => $leaveHistory[0] ?? null,
    'leave_history'         => $leaveHistory,
]);
