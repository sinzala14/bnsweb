<?php
/**
 * Pre-ETA Arrival Reminder Engine (40 minutes & 10 minutes before ETA).
 *
 * Sends push notifications to BOTH the Restaurant and the Stop Agent(s) when
 * an approved active order enters the 40-minute and 10-minute pre-ETA windows.
 * Uses atomic UPDATE guards so each reminder fires at most once per order.
 */
require_once __DIR__ . '/integrations.php';

function ensure_eta_alerts_schema(PDO $pdo): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $cnt = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_name = 'orders'
               AND column_name IN ('eta_alert_40m_sent_at', 'eta_alert_10m_sent_at')"
        )->fetchColumn();
        if ($cnt < 2) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN IF NOT EXISTS eta_alert_40m_sent_at TIMESTAMPTZ');
            $pdo->exec('ALTER TABLE orders ADD COLUMN IF NOT EXISTS eta_alert_10m_sent_at TIMESTAMPTZ');
        }
    } catch (Throwable $e) {
        error_log('[ETA ALERTS SCHEMA] ' . $e->getMessage());
    }
}

/**
 * Checks due orders and dispatches 40-min and 10-min pre-ETA push alerts
 * to both the Restaurant and Stop Agent(s).
 *
 * @return array{skipped?: bool, sent_40m: int, sent_10m: int}
 */
function dispatch_due_eta_alerts(PDO $pdo, bool $force = false): array {
    ensure_eta_alerts_schema($pdo);

    if (!$force) {
        try {
            $lastRun = (int) ($pdo->query("SELECT value FROM system_settings WHERE key = 'eta_alerts_last_run'")->fetchColumn() ?: 0);
            if ($lastRun > 0 && (time() - $lastRun) < 45) {
                return ['skipped' => true, 'sent_40m' => 0, 'sent_10m' => 0];
            }
            $pdo->prepare(
                "INSERT INTO system_settings (key, value, updated_at)
                 VALUES ('eta_alerts_last_run', ?, now())
                 ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()"
            )->execute([(string) time()]);
        } catch (Throwable $e) {
            // Continue even if system_settings isn't writable
        }
    }

    $sent40 = 0;
    $sent10 = 0;

    $sql =
        "SELECT o.id, o.estimated_arrival, o.bus_name, o.stop_id, o.assigned_agent_id,
                o.eta_alert_40m_sent_at, o.eta_alert_10m_sent_at,
                r.name AS restaurant_name,
                r.firebase_device_token AS rest_token,
                owner.firebase_device_token AS owner_token,
                s.name AS stop_name,
                cust.full_name AS customer_name,
                ag.firebase_device_token AS agent_token
         FROM orders o
         JOIN restaurants r ON r.id = o.restaurant_id
         JOIN users owner ON owner.id = r.owner_user_id
         JOIN stops s ON s.id = o.stop_id
         JOIN users cust ON cust.id = o.traveler_id
         LEFT JOIN users ag ON ag.id = o.assigned_agent_id
         WHERE o.status IN ('confirmed', 'preparing', 'ready')
           AND COALESCE(o.delivery_status, 'pending') IN ('pending', 'out_for_delivery')
           AND o.estimated_arrival >= now() - INTERVAL '15 minutes'
           AND o.estimated_arrival <= now() + INTERVAL '40 minutes'
           AND (
             (o.estimated_arrival <= now() + INTERVAL '10 minutes' AND o.eta_alert_10m_sent_at IS NULL)
             OR (o.estimated_arrival > now() + INTERVAL '10 minutes' AND o.eta_alert_40m_sent_at IS NULL)
           )
         ORDER BY o.estimated_arrival ASC
         LIMIT 50";

    $rows = $pdo->query($sql)->fetchAll();
    if (!$rows) {
        return ['sent_40m' => 0, 'sent_10m' => 0];
    }

    $claim10 = $pdo->prepare('UPDATE orders SET eta_alert_10m_sent_at = now() WHERE id = ? AND eta_alert_10m_sent_at IS NULL');
    $claim40 = $pdo->prepare('UPDATE orders SET eta_alert_40m_sent_at = now() WHERE id = ? AND eta_alert_40m_sent_at IS NULL');
    $stopAgentsStmt = $pdo->prepare(
        "SELECT firebase_device_token
         FROM users
         WHERE role = 'agent'
           AND agent_stop_id = ?
           AND is_frozen = false
           AND is_on_duty = true
           AND firebase_device_token IS NOT NULL
           AND firebase_device_token <> ''"
    );

    $nowTs = time();
    foreach ($rows as $row) {
        $etaTs = strtotime((string) $row['estimated_arrival']);
        $minsLeft = (int) round(($etaTs - $nowTs) / 60);
        $is10Window = ($etaTs <= ($nowTs + 600));

        if ($is10Window && empty($row['eta_alert_10m_sent_at'])) {
            $claim10->execute([$row['id']]);
            if ($claim10->rowCount() === 0) {
                continue;
            }
            $windowLabel = '10 min';
            $alertType   = 'eta_10m';
            $sent10++;
        } elseif (!$is10Window && empty($row['eta_alert_40m_sent_at'])) {
            $claim40->execute([$row['id']]);
            if ($claim40->rowCount() === 0) {
                continue;
            }
            $windowLabel = '40 min';
            $alertType   = 'eta_40m';
            $sent40++;
        } else {
            continue;
        }

        $refShort = strtoupper(substr((string) $row['id'], 0, 8));
        $etaClock = date('H:i', $etaTs);
        $busLabel = trim((string) ($row['bus_name'] ?: 'Customer bus'));
        $stopName = (string) $row['stop_name'];
        $restName = (string) $row['restaurant_name'];
        $custName = (string) ($row['customer_name'] ?: 'Traveler');
        $displayMins = max(1, $minsLeft);

        // 1. Notify Restaurant
        $restToken = trim((string) ($row['rest_token'] ?: ($row['owner_token'] ?? '')));
        if ($restToken !== '') {
            $restTitle = $alertType === 'eta_10m'
                ? "10-Min Alert: Order #{$refShort} arriving!"
                : "40-Min Alert: Order #{$refShort} arriving soon";
            $restBody = $alertType === 'eta_10m'
                ? "{$busLabel} arrives at {$stopName} in ~{$displayMins} min ({$etaClock}) — Have {$custName}'s meal ready for handoff!"
                : "{$busLabel} arrives at {$stopName} in ~{$displayMins} min ({$etaClock}) — Prepare {$custName}'s order.";
            firebase_send_push($restToken, $restTitle, $restBody, [
                'order_id' => (string) $row['id'],
                'type'     => $alertType,
                'window'   => $windowLabel,
            ]);
        }

        // 2. Notify Assigned Stop Agent (or all on-duty agents at that stop if unassigned)
        $agentTokens = [];
        $assignedToken = trim((string) ($row['agent_token'] ?? ''));
        if ($assignedToken !== '') {
            $agentTokens[] = $assignedToken;
        } elseif (!empty($row['stop_id'])) {
            $stopAgentsStmt->execute([$row['stop_id']]);
            foreach ($stopAgentsStmt->fetchAll(PDO::FETCH_COLUMN) as $tk) {
                $tk = trim((string) $tk);
                if ($tk !== '') {
                    $agentTokens[] = $tk;
                }
            }
        }

        $agentTitle = $alertType === 'eta_10m'
            ? "10-Min Alert: Order #{$refShort} at {$stopName}!"
            : "40-Min Alert: Order #{$refShort} at {$stopName}";
        $agentBody = $alertType === 'eta_10m'
            ? "{$busLabel} arriving in ~{$displayMins} min ({$etaClock}) — Pick up from {$restName} & head to the bus!"
            : "{$busLabel} arriving in ~{$displayMins} min ({$etaClock}) — Order at {$restName} for {$custName}.";

        foreach (array_unique($agentTokens) as $aToken) {
            firebase_send_push($aToken, $agentTitle, $agentBody, [
                'order_id' => (string) $row['id'],
                'type'     => $alertType,
                'window'   => $windowLabel,
            ]);
        }
    }

    return ['sent_40m' => $sent40, 'sent_10m' => $sent10];
}
