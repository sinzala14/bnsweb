<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../backend/includes/agent_dispatch.php';
admin_require_login();
$pdo = admin_db();
ensure_agent_dispatch_schema($pdo);

$flash = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'update_status') {
        $orderId   = $_POST['order_id'] ?? '';
        $newStatus = $_POST['new_status'] ?? '';
        $allowed   = ['confirmed', 'preparing', 'ready', 'picked_up', 'cancelled'];
        if ($orderId && in_array($newStatus, $allowed, true)) {
            $pdo->beginTransaction();
            try {
                $pdo->prepare('UPDATE orders SET status = ?, updated_at = now() WHERE id = ?')
                    ->execute([$newStatus, $orderId]);
                $pdo->prepare('INSERT INTO order_status_history (order_id, status, changed_by, note) VALUES (?, ?, ?, ?)')
                    ->execute([$orderId, $newStatus, $_SESSION['admin_id'], 'Status updated by admin to ' . $newStatus]);
                if ($newStatus === 'picked_up') {
                    $pdo->prepare("UPDATE payments SET status = 'paid_out', updated_at = now() WHERE order_id = ? AND status = 'held_escrow'")
                        ->execute([$orderId]);
                    $pdo->prepare("UPDATE orders SET delivery_status = 'delivered', delivered_at = COALESCE(delivered_at, now()) WHERE id = ? AND delivery_status IN ('pending', 'out_for_delivery')")
                        ->execute([$orderId]);
                }
                $pdo->commit();
                if ($newStatus === 'confirmed') {
                    assign_stop_agent_to_orders($pdo, [$orderId], true);
                }
                $flash = 'Order #' . strtoupper(substr($orderId, 0, 8)) . ' updated to "' . ucfirst(str_replace('_', ' ', $newStatus)) . '".';
            } catch (Exception $e) {
                $pdo->rollBack();
                $flash = 'Error: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'restore_order') {
        $orderId = trim($_POST['order_id'] ?? '');
        if ($orderId !== '') {
            $pdo->beginTransaction();
            try {
                $chk = $pdo->prepare('SELECT id, status, checkout_group FROM orders WHERE id = ? FOR UPDATE');
                $chk->execute([$orderId]);
                $target = $chk->fetch();
                if (!$target) {
                    throw new Exception('Order not found.');
                }
                if ($target['status'] !== 'cancelled') {
                    throw new Exception('Only cancelled orders can be restored.');
                }

                $groupIds = [$target['id']];
                if (!empty($target['checkout_group'])) {
                    $gStmt = $pdo->prepare("SELECT id FROM orders WHERE checkout_group = ? AND status = 'cancelled' FOR UPDATE");
                    $gStmt->execute([$target['checkout_group']]);
                    $foundIds = $gStmt->fetchAll(PDO::FETCH_COLUMN);
                    if ($foundIds) {
                        $groupIds = $foundIds;
                    }
                }

                foreach ($groupIds as $gid) {
                    $pdo->prepare(
                        "UPDATE orders
                         SET status = 'confirmed',
                             delivery_status = 'pending',
                             delivery_failure_reason = NULL,
                             approved_by = COALESCE(approved_by, ?),
                             approved_at = COALESCE(approved_at, now()),
                             updated_at = now()
                         WHERE id = ?"
                    )->execute([$_SESSION['admin_id'], $gid]);

                    $pdo->prepare(
                        "UPDATE payments
                         SET status = 'held_escrow', updated_at = now()
                         WHERE order_id = ? AND status != 'paid_out'"
                    )->execute([$gid]);

                    $pdo->prepare(
                        "INSERT INTO order_status_history (order_id, status, changed_by, note)
                         VALUES (?, 'confirmed', ?, 'Restored from cancelled and confirmed by admin')"
                    )->execute([$gid, $_SESSION['admin_id']]);
                }

                $pdo->commit();

                $assignedAgent = assign_stop_agent_to_orders($pdo, $groupIds, true);

                // Notify restaurant(s) via FCM push
                $pushStmt = $pdo->prepare(
                    "SELECT r.firebase_device_token AS rest_token, u.firebase_device_token AS owner_token,
                            o.total_amount, cust.full_name AS customer_name
                     FROM orders o
                     JOIN restaurants r ON r.id = o.restaurant_id
                     JOIN users u ON u.id = r.owner_user_id
                     JOIN users cust ON cust.id = o.traveler_id
                     WHERE o.id = ?"
                );
                foreach ($groupIds as $gid) {
                    $pushStmt->execute([$gid]);
                    $pInfo = $pushStmt->fetch();
                    $deviceToken = $pInfo ? ($pInfo['rest_token'] ?: ($pInfo['owner_token'] ?? '')) : '';
                    if ($deviceToken !== '') {
                        $refShort = strtoupper(substr($gid, 0, 8));
                        firebase_send_push(
                            $deviceToken,
                            'Restored Order #' . $refShort,
                            ($pInfo['customer_name'] ?? 'Traveler') . ' — K' . number_format((float) ($pInfo['total_amount'] ?? 0), 2),
                            ['order_id' => $gid, 'type' => 'new_order']
                        );
                    }
                }

                $refList = implode(', ', array_map(static fn($id) => '#' . strtoupper(substr($id, 0, 8)), $groupIds));
                $agentNote = $assignedAgent
                    ? ' Assigned to Agent #' . ($assignedAgent['agent_number'] ?? '?') . ' (' . $assignedAgent['full_name'] . ').'
                    : '';
                $flash = 'Restored & confirmed order ' . $refList . ' back to the kitchen.' . $agentNote;
            } catch (Exception $e) {
                $pdo->rollBack();
                $flash = 'Error: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'auto_assign_agent') {
        $orderId = trim($_POST['order_id'] ?? '');
        if ($orderId !== '') {
            $assigned = assign_stop_agent_to_orders($pdo, [$orderId], true);
            $flash = $assigned
                ? 'Assigned Order #' . strtoupper(substr($orderId, 0, 8)) . ' to Agent #' . ($assigned['agent_number'] ?? '?') . ' (' . $assigned['full_name'] . ').'
                : 'No on-duty Stop Agent is currently available for that stop.';
        }
    }
}

$statusFilter = $_GET['status'] ?? '';
$dateFilter = $_GET['date'] ?? '';
$restaurantFilter = $_GET['restaurant_id'] ?? '';
$emailFilter = trim($_GET['email'] ?? '');
$hasSearch = $dateFilter || $restaurantFilter || $emailFilter;

$sql = "SELECT o.id, o.status, o.delivery_status, o.delivery_failure_reason, o.customer_complaint,
               o.assigned_agent_id, o.total_amount, o.estimated_arrival, o.created_at,
               o.approval_code, o.payment_channel, o.order_summary, o.bus_name,
               r.name AS restaurant_name, s.name AS stop_name,
               u.full_name AS traveler_name, u.phone AS traveler_phone, u.email AS traveler_email,
               ag.full_name AS agent_name, ag.agent_number
        FROM orders o
        JOIN restaurants r ON r.id = o.restaurant_id
        JOIN stops s ON s.id = o.stop_id
        JOIN users u ON u.id = o.traveler_id
        LEFT JOIN users ag ON ag.id = o.assigned_agent_id
        WHERE 1=1";
$params = [];
if ($statusFilter) { $sql .= ' AND o.status = ?'; $params[] = $statusFilter; }
if ($dateFilter) { $sql .= ' AND o.created_at::date = ?'; $params[] = $dateFilter; }
if ($restaurantFilter) { $sql .= ' AND o.restaurant_id = ?'; $params[] = $restaurantFilter; }
if ($emailFilter) { $sql .= ' AND u.email ILIKE ?'; $params[] = '%' . $emailFilter . '%'; }

$sql .= ' ORDER BY o.created_at DESC LIMIT ' . ($hasSearch ? 500 : 25);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll();

// Fetch any per-meal issues (unavailable meals or meal complaints) for displayed orders
$mealIssuesByOrder = [];
if ($orders) {
    $oIds = array_column($orders, 'id');
    $ph = implode(',', array_fill(0, count($oIds), '?'));
    $miStmt = $pdo->prepare(
        "SELECT order_id, item_name, quantity, is_available_at_delivery, customer_complaint
         FROM order_items
         WHERE order_id IN ($ph)
           AND (is_available_at_delivery = false OR (customer_complaint IS NOT NULL AND customer_complaint <> ''))"
    );
    $miStmt->execute($oIds);
    foreach ($miStmt->fetchAll() as $mi) {
        $mealIssuesByOrder[$mi['order_id']][] = $mi;
    }
}

$statuses = ['placed', 'confirmed', 'preparing', 'ready', 'picked_up', 'cancelled', 'refunded'];
$restaurants = $pdo->query('SELECT id, name FROM restaurants ORDER BY name')->fetchAll();

$nextStepMap = [
    'confirmed' => ['preparing', 'Start Preparing'],
    'preparing' => ['ready',     'Mark Ready'],
    'ready'     => ['picked_up', 'Confirm Delivered'],
];

$pageTitle = 'Orders — BusNstay | Admin';
$active = 'orders';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header" style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
  <div><h1>Orders</h1></div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;">
    <a href="orders_print.php?period=daily<?= $restaurantFilter ? '&restaurant_id=' . rawurlencode($restaurantFilter) : '' ?>" target="_blank" class="btn btn-outline btn-sm">Print Daily</a>
    <a href="orders_print.php?period=weekly<?= $restaurantFilter ? '&restaurant_id=' . rawurlencode($restaurantFilter) : '' ?>" target="_blank" class="btn btn-outline btn-sm">Print Weekly</a>
    <a href="orders_print.php?period=monthly<?= $restaurantFilter ? '&restaurant_id=' . rawurlencode($restaurantFilter) : '' ?>" target="_blank" class="btn btn-sm">Print Monthly</a>
  </div>
</div>
<p class="subtle" style="margin-bottom:20px;">
  Manage all incoming orders — view assigned Stop Agents, track kitchen &amp; delivery outcomes, and review any failed deliveries or customer meal complaints.
</p>

<?php if ($flash): ?><div class="card" style="border-color:var(--yellow);"><?= htmlspecialchars($flash) ?></div><?php endif; ?>

<div class="card">
  <form method="get" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
    <?php if ($statusFilter): ?><input type="hidden" name="status" value="<?= htmlspecialchars($statusFilter) ?>"><?php endif; ?>
    <div class="form-row" style="margin:0;"><label>Date</label><input type="date" name="date" value="<?= htmlspecialchars($dateFilter) ?>"></div>
    <div class="form-row" style="margin:0;">
      <label>Restaurant</label>
      <select name="restaurant_id">
        <option value="">All restaurants</option>
        <?php foreach ($restaurants as $r): ?>
          <option value="<?= $r['id'] ?>" <?= $restaurantFilter === $r['id'] ? 'selected' : '' ?>><?= htmlspecialchars($r['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-row" style="margin:0;"><label>User email</label><input type="text" name="email" value="<?= htmlspecialchars($emailFilter) ?>" placeholder="traveler@example.com"></div>
    <button type="submit" class="btn">Search</button>
    <?php if ($hasSearch): ?><a href="orders.php" class="btn btn-outline">Clear</a><?php endif; ?>
    <?php if ($hasSearch): ?>
      <a href="orders_print.php?<?= http_build_query($_GET) ?>" class="btn btn-outline" target="_blank">Print / Save as PDF</a>
    <?php endif; ?>
  </form>
</div>

<div class="filter-pills">
  <a href="orders.php" class="btn <?= !$statusFilter ? '' : 'btn-outline' ?> btn-sm">All</a>
  <?php foreach ($statuses as $s): ?>
    <a href="orders.php?status=<?= $s ?>" class="btn <?= $statusFilter === $s ? '' : 'btn-outline' ?> btn-sm"><?= ucfirst(str_replace('_',' ',$s)) ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <table>
    <thead>
      <tr>
        <th>Order</th>
        <th>Traveler &amp; Bus</th>
        <th>Restaurant &amp; Items</th>
        <th>Stop Agent</th>
        <th>ETA</th>
        <th>Total</th>
        <th>Kitchen &amp; Delivery</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($orders as $o): ?>
      <?php $mealIssues = $mealIssuesByOrder[$o['id']] ?? []; ?>
      <tr>
        <td>
          <strong>#<?= strtoupper(substr($o['id'], 0, 8)) ?></strong>
          <?php if (!empty($o['approval_code'])): ?>
            <br>
            <a href="approve_order.php?order_id=<?= rawurlencode($o['id']) ?>" style="font-size:12px;font-weight:600;color:#0B2545;text-decoration:underline;">
              <?= $o['status'] === 'placed' ? 'Verify Code' : 'Verified' ?>
            </a>
          <?php endif; ?>
        </td>
        <td>
          <?= htmlspecialchars($o['traveler_name']) ?><br>
          <span class="subtle"><?= htmlspecialchars($o['traveler_phone']) ?></span>
          <?php if (!empty($o['bus_name'])): ?><br><span class="subtle">Bus: <?= htmlspecialchars($o['bus_name']) ?></span><?php endif; ?>
        </td>
        <td>
          <strong style="text-transform:capitalize;"><?= htmlspecialchars($o['restaurant_name']) ?></strong>
          <span class="subtle">(<?= htmlspecialchars($o['stop_name']) ?>)</span>
          <?php if (!empty($o['order_summary'])): ?><br><span class="subtle"><?= htmlspecialchars($o['order_summary']) ?></span><?php endif; ?>
          <?php if (!empty($o['delivery_failure_reason'])): ?>
            <div style="margin-top:6px;padding:6px 8px;background:#FEE2E2;color:#991B1B;border-radius:6px;font-size:12px;">
              <strong>Failed:</strong> <?= htmlspecialchars($o['delivery_failure_reason']) ?>
            </div>
          <?php endif; ?>
          <?php if (!empty($o['customer_complaint'])): ?>
            <div style="margin-top:6px;padding:6px 8px;background:#FEF3C7;color:#92400E;border-radius:6px;font-size:12px;">
              <strong>Complaint:</strong> <?= htmlspecialchars($o['customer_complaint']) ?>
            </div>
          <?php endif; ?>
          <?php foreach ($mealIssues as $mi): ?>
            <div style="margin-top:4px;padding:5px 8px;background:#FFF7ED;color:#9A3412;border-radius:6px;font-size:12px;">
              <strong><?= (int) $mi['quantity'] ?>x <?= htmlspecialchars($mi['item_name']) ?>:</strong>
              <?= !$mi['is_available_at_delivery'] ? '[Unavailable] ' : '' ?>
              <?= htmlspecialchars($mi['customer_complaint'] ?? '') ?>
            </div>
          <?php endforeach; ?>
        </td>
        <td>
          <?php if (!empty($o['assigned_agent_id'])): ?>
            <span class="badge badge-preparing">Agent #<?= (int) ($o['agent_number'] ?? 0) ?></span><br>
            <span style="font-size:13px;font-weight:600;"><?= htmlspecialchars($o['agent_name'] ?? 'Agent') ?></span>
          <?php elseif (!in_array($o['status'], ['placed', 'cancelled', 'refunded'], true)): ?>
            <span class="subtle">Unassigned</span>
            <form method="post" style="margin-top:4px;">
              <input type="hidden" name="action" value="auto_assign_agent">
              <input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>">
              <button type="submit" class="btn btn-outline btn-sm" style="padding:3px 8px;font-size:11px;">Auto-Assign</button>
            </form>
          <?php else: ?>
            <span class="subtle">—</span>
          <?php endif; ?>
        </td>
        <td><?= date('H:i, d M', strtotime($o['estimated_arrival'])) ?></td>
        <td>K<?= number_format((float) $o['total_amount'], 2) ?></td>
        <td>
          <span class="badge badge-<?= $o['status'] ?>"><?= $o['status'] === 'placed' ? 'Pending Approval' : ucfirst(str_replace('_',' ',$o['status'])) ?></span>
          <?php if (($o['delivery_status'] ?? 'pending') !== 'pending'): ?>
            <br>
            <span class="badge badge-<?= $o['delivery_status'] === 'delivered' ? 'picked_up' : ($o['delivery_status'] === 'failed' ? 'cancelled' : 'ready') ?>" style="margin-top:4px;display:inline-block;">
              <?= $o['delivery_status'] === 'out_for_delivery' ? 'Out for Delivery' : ('Delivery ' . ucfirst($o['delivery_status'])) ?>
            </span>
          <?php endif; ?>
          <?php if ($o['status'] === 'placed' && !empty($o['approval_code'])): ?>
            <div style="margin-top:6px;">
              <a href="approve_order.php?order_id=<?= rawurlencode($o['id']) ?>" class="btn btn-sm">Approve Payment &rarr;</a>
            </div>
          <?php elseif ($o['status'] === 'cancelled'): ?>
            <form method="post" style="margin-top:6px;" onsubmit="return confirm('Restore this cancelled order and confirm it back to the kitchen &amp; agent?');">
              <input type="hidden" name="action" value="restore_order">
              <input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>">
              <button type="submit" class="btn btn-sm" style="background:#16A34A;color:#fff;">Restore &amp; Confirm</button>
            </form>
          <?php elseif (isset($nextStepMap[$o['status']]) && ($o['delivery_status'] ?? 'pending') !== 'delivered'): ?>
            <?php [$nextStatus, $nextLabel] = $nextStepMap[$o['status']]; ?>
            <form method="post" style="margin-top:6px;">
              <input type="hidden" name="action" value="update_status">
              <input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>">
              <input type="hidden" name="new_status" value="<?= $nextStatus ?>">
              <button type="submit" class="btn btn-sm"><?= $nextLabel ?></button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$orders): ?><tr><td colspan="7" class="subtle">No orders match this filter.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
