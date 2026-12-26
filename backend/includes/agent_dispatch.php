<?php
/**
 * Stop-Linked Agent Round-Robin Dispatch, Personal Key Lookup & Push Alerts.
 *
 * Rules:
 *  - Every delivery agent is linked to a stop (users.agent_stop_id) and has
 *    a per-stop agent number (users.agent_number: 1, 2, 3, ...).
 *  - Each active on-duty agent at that stop handles ONE order (1 checkout)
 *    before the circle restarts.
 *  - Within each circle, the system always selects the unhandled on-duty agent
 *    with the LOWEST agent_number. Once all on-duty agents at that stop have
 *    handled 1 order in the circle, cycle_handled_count resets to 0 and the
 *    circle restarts from the lowest agent_number again.
 */
require_once __DIR__ . '/integrations.php';

/**
 * Ensures Migration 017 columns/tables exist on the target PostgreSQL database
 * (runs at most once per request and only executes DDL if agent_leave_requests is absent).
 */
function ensure_agent_dispatch_schema(PDO $pdo): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $hasTable = (bool) $pdo->query("SELECT to_regclass('public.agent_leave_requests')")->fetchColumn();
        $hasPinCol = (bool) $pdo->query(
            "SELECT 1 FROM information_schema.columns WHERE table_name = 'users' AND column_name = 'employee_pin_code'"
        )->fetchColumn();
        $hasSeatCol = (bool) $pdo->query(
            "SELECT 1 FROM information_schema.columns WHERE table_name = 'orders' AND column_name = 'seat_number'"
        )->fetchColumn();
        if (!$hasSeatCol) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN IF NOT EXISTS seat_number VARCHAR(20)');
        }
        if ($hasTable && $hasPinCol) {
            return;
        }
        $migrationFile = __DIR__ . '/../../database/migrations/017_agent_app_stop_dispatch_and_delivery.sql';
        if (is_file($migrationFile)) {
            $sql = (string) file_get_contents($migrationFile);
            if ($sql !== '') {
                $pdo->exec($sql);
            }
        }
    } catch (Throwable $e) {
        error_log('[AGENT SCHEMA AUTO-CHECK] ' . $e->getMessage());
    }
}

/**
 * Generates a unique 6-digit numeric Personal Key not currently used by any admin or agent.
 */
function generate_unique_personal_key(PDO $pdo, ?string $excludeUserId = null): string {
    for ($i = 0; $i < 30; $i++) {
        $candidate = (string) random_int(100000, 999999);
        if (!find_conflicting_personal_key($pdo, $candidate, $excludeUserId)) {
            return $candidate;
        }
    }
    return (string) random_int(10000000, 99999999);
}

/**
 * Checks whether a 4-8 digit Personal Key (Employee PIN) is already used by another employee.
 * Returns the conflicting user row if taken, or null if free.
 */
function find_conflicting_personal_key(PDO $pdo, string $pin, ?string $excludeUserId = null): ?array {
    $cleanPin = trim($pin);
    if ($cleanPin === '') {
        return null;
    }
    $stmt = $pdo->query(
        "SELECT id, full_name, email, role, employee_pin_hash
         FROM users
         WHERE role IN ('agent', 'admin')
           AND employee_pin_hash IS NOT NULL"
    );
    foreach ($stmt->fetchAll() as $row) {
        if ($excludeUserId !== null && $row['id'] === $excludeUserId) {
            continue;
        }
        if (password_verify($cleanPin, (string) $row['employee_pin_hash'])) {
            return $row;
        }
    }
    return null;
}

/**
 * Looks up an active employee by their Personal Key (Employee PIN).
 * Used both for order approval and for Agent App login.
 *
 * @return array{employee: ?array, ambiguous: bool}
 */
function lookup_employee_by_personal_key(PDO $pdo, string $pin, bool $preferAgentRole = true, ?string $emailHint = null): array {
    ensure_agent_dispatch_schema($pdo);
    $cleanPin = trim($pin);
    if ($cleanPin === '' || !preg_match('/^[0-9]{4,8}$/', $cleanPin)) {
        return ['employee' => null, 'ambiguous' => false];
    }

    $rows = $pdo->query(
        "SELECT u.id, u.full_name, u.email, u.phone, u.role, u.is_frozen,
                u.employee_pin_hash, u.agent_stop_id, u.agent_number,
                u.is_on_duty, u.cycle_handled_count, u.total_assigned_orders,
                s.name AS stop_name
         FROM users u
         LEFT JOIN stops s ON s.id = u.agent_stop_id
         WHERE u.role IN ('agent', 'admin')
           AND u.is_frozen = false
           AND u.employee_pin_hash IS NOT NULL
         ORDER BY CASE WHEN u.role = 'agent' THEN 0 ELSE 1 END, COALESCE(u.agent_number, 999999) ASC"
    )->fetchAll();

    $matches = [];
    foreach ($rows as $emp) {
        if (password_verify($cleanPin, (string) $emp['employee_pin_hash'])) {
            if ($emailHint !== null && $emailHint !== '' && strtolower((string) $emp['email']) === strtolower($emailHint)) {
                return ['employee' => $emp, 'ambiguous' => false];
            }
            $matches[] = $emp;
        }
    }

    if (!$matches) {
        return ['employee' => null, 'ambiguous' => false];
    }

    if (count($matches) === 1) {
        return ['employee' => $matches[0], 'ambiguous' => false];
    }

    if ($preferAgentRole) {
        $agentMatches = array_values(array_filter($matches, static fn($m) => $m['role'] === 'agent'));
        if (count($agentMatches) === 1) {
            return ['employee' => $agentMatches[0], 'ambiguous' => false];
        }
    }

    return ['employee' => $matches[0], 'ambiguous' => true];
}

/**
 * Computes the lowest unused positive integer agent_number (1, 2, 3, ...) for a stop.
 */
function next_available_agent_number(PDO $pdo, string $stopId, ?string $excludeUserId = null): int {
    ensure_agent_dispatch_schema($pdo);
    $sql = "SELECT agent_number FROM users WHERE role = 'agent' AND agent_stop_id = ? AND agent_number IS NOT NULL";
    $params = [$stopId];
    if ($excludeUserId !== null && $excludeUserId !== '') {
        $sql .= ' AND id <> ?';
        $params[] = $excludeUserId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $used = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $usedSet = array_flip($used);
    $n = 1;
    while (isset($usedSet[$n])) {
        $n++;
    }
    return $n;
}

/**
 * Assigns one customer checkout (single order or multi-restaurant checkout_group
 * at the same stop) to the next on-duty agent at that stop using strict
 * lowest-number round-robin per circle, and sends an FCM push notification.
 *
 * Returns the assigned agent array, or null if no on-duty agent is available at that stop.
 */
function assign_stop_agent_to_orders(PDO $pdo, array $orderIds, bool $sendPush = true, ?string $excludeAgentId = null): ?array {
    ensure_agent_dispatch_schema($pdo);
    $orderIds = array_values(array_unique(array_filter($orderIds)));
    if (!$orderIds) {
        return null;
    }

    $inOuterTx = $pdo->inTransaction();
    if ($inOuterTx) {
        $pdo->exec('SAVEPOINT sp_agent_dispatch');
    } else {
        $pdo->beginTransaction();
    }

    $chosen = null;
    $leadInfo = null;

    try {
        $leadStmt = $pdo->prepare(
            "SELECT o.id, o.stop_id, o.assigned_agent_id, o.status, o.bus_name, o.total_amount,
                    s.name AS stop_name, r.name AS restaurant_name, u.full_name AS customer_name
             FROM orders o
             JOIN stops s ON s.id = o.stop_id
             JOIN restaurants r ON r.id = o.restaurant_id
             JOIN users u ON u.id = o.traveler_id
             WHERE o.id = ?
             FOR UPDATE OF o"
        );
        $leadStmt->execute([$orderIds[0]]);
        $leadInfo = $leadStmt->fetch();
        if (!$leadInfo || empty($leadInfo['stop_id'])) {
            if ($inOuterTx) {
                $pdo->exec('RELEASE SAVEPOINT sp_agent_dispatch');
            } else {
                $pdo->commit();
            }
            return null;
        }

        // Skip if already assigned (unless reassigning away from an excluded agent)
        if (!empty($leadInfo['assigned_agent_id']) && $leadInfo['assigned_agent_id'] !== $excludeAgentId) {
            if ($inOuterTx) {
                $pdo->exec('RELEASE SAVEPOINT sp_agent_dispatch');
            } else {
                $pdo->commit();
            }
            return null;
        }

        $stopId = $leadInfo['stop_id'];

        $agentSql =
            "SELECT id, full_name, email, phone, agent_number, cycle_handled_count, firebase_device_token
             FROM users
             WHERE role = 'agent'
               AND agent_stop_id = ?
               AND is_on_duty = true
               AND is_frozen = false";
        $agentParams = [$stopId];
        if ($excludeAgentId !== null && $excludeAgentId !== '') {
            $agentSql .= ' AND id <> ?';
            $agentParams[] = $excludeAgentId;
        }
        $agentSql .= ' ORDER BY COALESCE(agent_number, 999999) ASC, created_at ASC FOR UPDATE';

        $agStmt = $pdo->prepare($agentSql);
        $agStmt->execute($agentParams);
        $agents = $agStmt->fetchAll();

        if (!$agents) {
            if ($inOuterTx) {
                $pdo->exec('RELEASE SAVEPOINT sp_agent_dispatch');
            } else {
                $pdo->commit();
            }
            return null;
        }

        // Pick agents who have NOT yet handled an order in the current circle
        $unhandled = array_values(array_filter($agents, static fn($a) => (int) $a['cycle_handled_count'] === 0));

        if (!$unhandled) {
            // Every active on-duty agent at this stop handled 1 order -> restart circle!
            $resetSql =
                "UPDATE users
                 SET cycle_handled_count = 0
                 WHERE role = 'agent'
                   AND agent_stop_id = ?
                   AND is_on_duty = true
                   AND is_frozen = false";
            $resetParams = [$stopId];
            if ($excludeAgentId !== null && $excludeAgentId !== '') {
                $resetSql .= ' AND id <> ?';
                $resetParams[] = $excludeAgentId;
            }
            $pdo->prepare($resetSql)->execute($resetParams);
            $unhandled = $agents; // Already sorted by agent_number ASC
        }

        // Always choose the unhandled agent with the LOWEST agent_number
        $chosen = $unhandled[0];

        $pdo->prepare(
            "UPDATE users
             SET cycle_handled_count = 1,
                 total_assigned_orders = total_assigned_orders + 1,
                 updated_at = now()
             WHERE id = ?"
        )->execute([$chosen['id']]);

        $assignStmt = $pdo->prepare(
            "UPDATE orders
             SET assigned_agent_id = ?,
                 assigned_at = now(),
                 updated_at = now()
             WHERE id = ?"
        );
        $histStmt = $pdo->prepare(
            "INSERT INTO order_status_history (order_id, status, changed_by, note)
             VALUES (?, (SELECT status FROM orders WHERE id = ?), ?, ?)"
        );

        $agentLabel = 'Agent #' . ($chosen['agent_number'] ?? '?') . ' (' . $chosen['full_name'] . ')';
        foreach ($orderIds as $oid) {
            $assignStmt->execute([$chosen['id'], $oid]);
            $histStmt->execute([$oid, $oid, $chosen['id'], 'Assigned to ' . $agentLabel . ' at ' . $leadInfo['stop_name']]);
        }

        if ($inOuterTx) {
            $pdo->exec('RELEASE SAVEPOINT sp_agent_dispatch');
        } else {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($inOuterTx) {
            $pdo->exec('ROLLBACK TO SAVEPOINT sp_agent_dispatch');
        } else {
            $pdo->rollBack();
        }
        error_log('[AGENT DISPATCH ERROR] ' . $e->getMessage());
        return null;
    }

    if ($sendPush && $chosen && !empty($chosen['firebase_device_token']) && $leadInfo) {
        $refShort = strtoupper(substr((string) $orderIds[0], 0, 8));
        $restCount = count($orderIds);
        $restLabel = $leadInfo['restaurant_name'] . ($restCount > 1 ? ' (+' . ($restCount - 1) . ' more)' : '');
        $busPart = !empty($leadInfo['bus_name']) ? ' • Bus: ' . $leadInfo['bus_name'] : '';
        firebase_send_push(
            (string) $chosen['firebase_device_token'],
            'New Stop Delivery #' . $refShort,
            $leadInfo['stop_name'] . ' • ' . $restLabel . ' → ' . $leadInfo['customer_name'] . $busPart,
            [
                'order_id' => (string) $orderIds[0],
                'type'     => 'agent_order_assigned',
            ]
        );
    }

    return $chosen;
}

/**
 * Reassigns any active pending orders from an off-duty/sick agent to the next
 * available on-duty agent(s) at their stop. Returns number of orders reassigned.
 */
function reassign_pending_orders_for_agent(PDO $pdo, string $agentId): int {
    ensure_agent_dispatch_schema($pdo);
    $stmt = $pdo->prepare(
        "SELECT id, checkout_group
         FROM orders
         WHERE assigned_agent_id = ?
           AND status IN ('confirmed', 'preparing', 'ready')
           AND delivery_status = 'pending'
         ORDER BY estimated_arrival ASC"
    );
    $stmt->execute([$agentId]);
    $rows = $stmt->fetchAll();
    if (!$rows) {
        return 0;
    }

    $groups = [];
    foreach ($rows as $r) {
        $gKey = !empty($r['checkout_group']) ? 'grp_' . $r['checkout_group'] : 'ord_' . $r['id'];
        $groups[$gKey][] = $r['id'];
    }

    $reassignedCount = 0;
    foreach ($groups as $ids) {
        $newAgent = assign_stop_agent_to_orders($pdo, $ids, true, $agentId);
        if ($newAgent) {
            $reassignedCount += count($ids);
        } else {
            // Unassign so Admin sees it needs an agent once someone comes on duty
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare("UPDATE orders SET assigned_agent_id = NULL, updated_at = now() WHERE id IN ($ph)")
                ->execute($ids);
        }
    }
    return $reassignedCount;
}
