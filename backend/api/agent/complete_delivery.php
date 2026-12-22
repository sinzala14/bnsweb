<?php
/**
 * Finalize delivery outcome for an assigned order:
 *   - Mark as "delivered" OR "failed" (with required failure_reason)
 *   - Record optional overall customer complaint at delivery
 *   - Record per-meal availability (is_available) and optional per-meal complaint
 *   - Automatically file an open report in `reports` if failed, complained, or meal unavailable
 *
 * POST /api/agent/complete-delivery
 * body: {
 *   order_id: "...",
 *   outcome: "delivered" | "failed",
 *   failure_reason?: "...",
 *   customer_complaint?: "...",
 *   meals?: [ { order_item_id: "...", is_available: true|false, complaint?: "..." } ]
 * }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/agent_dispatch.php';
require_once __DIR__ . '/../../modules/payment/PaymentGateway.php';

$claims = require_auth('agent');
$in = body_input();

$orderId           = trim((string) ($in['order_id'] ?? ''));
$outcome           = strtolower(trim((string) ($in['outcome'] ?? '')));
$failureReason     = trim((string) ($in['failure_reason'] ?? ''));
$customerComplaint = trim((string) ($in['customer_complaint'] ?? ''));
$mealsInput        = is_array($in['meals'] ?? null) ? $in['meals'] : [];

if ($orderId === '' || !in_array($outcome, ['delivered', 'failed'], true)) {
    json_error('order_id and outcome ("delivered" or "failed") are required.');
}

if ($outcome === 'failed' && $failureReason === '') {
    json_error('Please provide a reason why the delivery failed.');
}

$pdo = get_db();
ensure_agent_dispatch_schema($pdo);

$oStmt = $pdo->prepare(
    "SELECT o.id, o.status, o.delivery_status, o.assigned_agent_id,
            o.total_amount, o.commission_amount, o.approval_code, o.bus_name,
            r.id AS restaurant_id, r.name AS restaurant_name, r.owner_user_id,
            r.firebase_device_token AS rest_token,
            s.name AS stop_name,
            cust.full_name AS traveler_name, cust.phone AS traveler_phone,
            ag.full_name AS agent_name, ag.agent_number,
            p.method AS payment_method
     FROM orders o
     JOIN restaurants r ON r.id = o.restaurant_id
     JOIN stops s ON s.id = o.stop_id
     JOIN users cust ON cust.id = o.traveler_id
     LEFT JOIN users ag ON ag.id = o.assigned_agent_id
     LEFT JOIN payments p ON p.order_id = o.id
     WHERE o.id = ?
     LIMIT 1"
);
$oStmt->execute([$orderId]);
$order = $oStmt->fetch();

if (!$order) {
    json_error('Order not found', 404);
}
if ($order['assigned_agent_id'] !== $claims['sub']) {
    json_error('This order is not assigned to you.', 403);
}
if (in_array($order['delivery_status'], ['delivered', 'failed'], true)) {
    json_error('This order has already been marked as ' . $order['delivery_status'] . '.');
}

$agentTag = 'Agent #' . ($order['agent_number'] ?? '?') . ' (' . ($order['agent_name'] ?? 'Agent') . ')';
$refShort = strtoupper(substr($orderId, 0, 8));

$mealComplaintsSummary = [];
$unavailableMealsSummary = [];

$pdo->beginTransaction();
try {
    // Load existing items so we can validate & map meal feedback accurately
    $itemsStmt = $pdo->prepare('SELECT id, item_name, quantity, is_available_at_delivery FROM order_items WHERE order_id = ?');
    $itemsStmt->execute([$orderId]);
    $existingItems = [];
    foreach ($itemsStmt->fetchAll() as $itRow) {
        $existingItems[$itRow['id']] = $itRow;
    }

    $updMealStmt = $pdo->prepare(
        'UPDATE order_items
         SET is_available_at_delivery = ?,
             meal_status = ?,
             customer_complaint = ?
         WHERE id = ? AND order_id = ?'
    );

    $handledItemIds = [];
    foreach ($mealsInput as $m) {
        $itemId = trim((string) ($m['order_item_id'] ?? $m['id'] ?? ''));
        if ($itemId === '' || !isset($existingItems[$itemId])) {
            continue;
        }
        $handledItemIds[$itemId] = true;
        $isAvail = array_key_exists('is_available', $m)
            ? (bool) $m['is_available']
            : (bool) $existingItems[$itemId]['is_available_at_delivery'];
        $mealComplaint = trim((string) ($m['complaint'] ?? $m['customer_complaint'] ?? ''));

        $mealStatus = !$isAvail
            ? 'unavailable'
            : ($outcome === 'delivered' ? 'delivered' : 'ready');

        $updMealStmt->execute([
            $isAvail ? 'true' : 'false',
            $mealStatus,
            $mealComplaint !== '' ? $mealComplaint : null,
            $itemId,
            $orderId,
        ]);

        $label = $existingItems[$itemId]['quantity'] . 'x ' . $existingItems[$itemId]['item_name'];
        if (!$isAvail) {
            $unavailableMealsSummary[] = $label;
        }
        if ($mealComplaint !== '') {
            $mealComplaintsSummary[] = "{$label}: {$mealComplaint}";
        }
    }

    // For any meal items not explicitly listed in meals[], update their meal_status consistently
    foreach ($existingItems as $itemId => $itRow) {
        if (isset($handledItemIds[$itemId])) {
            continue;
        }
        $isAvail = (bool) $itRow['is_available_at_delivery'];
        if (!$isAvail) {
            $unavailableMealsSummary[] = $itRow['quantity'] . 'x ' . $itRow['item_name'];
        } elseif ($outcome === 'delivered') {
            $pdo->prepare("UPDATE order_items SET meal_status = 'delivered' WHERE id = ?")->execute([$itemId]);
        }
    }

    if ($outcome === 'delivered') {
        $pdo->prepare(
            "UPDATE orders
             SET status = 'picked_up',
                 delivery_status = 'delivered',
                 delivery_failure_reason = NULL,
                 customer_complaint = ?,
                 delivered_at = now(),
                 delivered_by = ?,
                 updated_at = now()
             WHERE id = ?"
        )->execute([
            $customerComplaint !== '' ? $customerComplaint : null,
            $claims['sub'],
            $orderId,
        ]);

        $histNote = "Delivered to customer by {$agentTag} at {$order['stop_name']}";
        if ($unavailableMealsSummary) {
            $histNote .= ' | Unavailable meal(s): ' . implode(', ', $unavailableMealsSummary);
        }
        if ($customerComplaint !== '') {
            $histNote .= ' | Delivery complaint: ' . $customerComplaint;
        }
        if ($mealComplaintsSummary) {
            $histNote .= ' | Meal complaint(s): ' . implode('; ', $mealComplaintsSummary);
        }

        $pdo->prepare("INSERT INTO order_status_history (order_id, status, changed_by, note) VALUES (?, 'picked_up', ?, ?)")
            ->execute([$orderId, $claims['sub'], $histNote]);

        // Settle payment just like vendor picked_up confirmation
        $payout = (float) $order['total_amount'] - (float) $order['commission_amount'];
        $method = (string) ($order['payment_method'] ?? 'whatsapp');
        if (empty($order['approval_code']) && $method !== 'whatsapp') {
            try {
                $provider = PaymentGateway::forMethod($method);
                $provider->payoutVendor($order['owner_user_id'], $payout);
            } catch (Throwable $e) {
                error_log('[AGENT PAYOUT WARNING] Order ' . $orderId . ': ' . $e->getMessage());
            }
        }
        $pdo->prepare("UPDATE payments SET status = 'paid_out', updated_at = now() WHERE order_id = ?")
            ->execute([$orderId]);
    } else {
        // outcome === 'failed'
        $pdo->prepare(
            "UPDATE orders
             SET delivery_status = 'failed',
                 delivery_failure_reason = ?,
                 customer_complaint = ?,
                 delivered_at = now(),
                 delivered_by = ?,
                 updated_at = now()
             WHERE id = ?"
        )->execute([
            $failureReason,
            $customerComplaint !== '' ? $customerComplaint : null,
            $claims['sub'],
            $orderId,
        ]);

        $histNote = "DELIVERY FAILED ({$agentTag}): {$failureReason}";
        if ($customerComplaint !== '') {
            $histNote .= ' | Customer complaint: ' . $customerComplaint;
        }
        if ($mealComplaintsSummary) {
            $histNote .= ' | Meal complaint(s): ' . implode('; ', $mealComplaintsSummary);
        }

        $pdo->prepare('INSERT INTO order_status_history (order_id, status, changed_by, note) VALUES (?, ?, ?, ?)')
            ->execute([$orderId, $order['status'], $claims['sub'], $histNote]);
    }

    // File an automatic Admin Report whenever delivery fails, a meal was unavailable, or a complaint was logged
    $hasIssue = ($outcome === 'failed')
        || ($customerComplaint !== '')
        || !empty($mealComplaintsSummary)
        || !empty($unavailableMealsSummary);

    if ($hasIssue) {
        $subjectParts = ["Order #{$refShort} ({$order['stop_name']})"];
        if ($outcome === 'failed') {
            $subjectParts[] = 'Delivery Failed';
        }
        if ($customerComplaint !== '' || $mealComplaintsSummary) {
            $subjectParts[] = 'Customer Complaint';
        } elseif ($unavailableMealsSummary) {
            $subjectParts[] = 'Unavailable Meal';
        }
        $reportSubject = substr(implode(' — ', $subjectParts), 0, 200);

        $lines = [
            "Order: #{$refShort} ({$orderId})",
            "Stop: {$order['stop_name']} | Restaurant: {$order['restaurant_name']}",
            "Customer: {$order['traveler_name']} ({$order['traveler_phone']})" . (!empty($order['bus_name']) ? " | Bus: {$order['bus_name']}" : ''),
            "Handled By: {$agentTag}",
            "Delivery Outcome: " . strtoupper($outcome),
        ];
        if ($failureReason !== '') {
            $lines[] = "Failure Reason: {$failureReason}";
        }
        if ($unavailableMealsSummary) {
            $lines[] = 'Unavailable Meal(s): ' . implode(', ', $unavailableMealsSummary);
        }
        if ($customerComplaint !== '') {
            $lines[] = "Delivery Complaint: {$customerComplaint}";
        }
        if ($mealComplaintsSummary) {
            $lines[] = "Per-Meal Complaints:\n- " . implode("\n- ", $mealComplaintsSummary);
        }

        $pdo->prepare(
            "INSERT INTO reports (user_id, role, subject, message, status)
             VALUES (?, 'agent', ?, ?, 'open')"
        )->execute([$claims['sub'], $reportSubject, implode("\n", $lines)]);
    }

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    json_error('Could not record delivery outcome: ' . $e->getMessage(), 500);
}

// Notify restaurant if delivery completed or failed
if (!empty($order['rest_token'])) {
    if ($outcome === 'delivered') {
        $body = "Delivered by {$agentTag} to {$order['traveler_name']}.";
        if ($customerComplaint !== '' || $mealComplaintsSummary) {
            $body .= ' (Customer feedback logged)';
        }
        firebase_send_push(
            (string) $order['rest_token'],
            "Order #{$refShort} Delivered",
            $body,
            ['order_id' => $orderId, 'type' => 'order_delivered']
        );
    } else {
        firebase_send_push(
            (string) $order['rest_token'],
            "Order #{$refShort} Delivery Failed",
            "{$failureReason} (Reported by {$agentTag})",
            ['order_id' => $orderId, 'type' => 'order_delivery_failed']
        );
    }
}

json_success([
    'order_id'        => $orderId,
    'status'          => $outcome === 'delivered' ? 'picked_up' : $order['status'],
    'delivery_status' => $outcome,
], $outcome === 'delivered' ? 'Order marked as Delivered!' : 'Failed delivery recorded and sent to Admin.');
