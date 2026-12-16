<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();
$pdo = admin_db();

$flash = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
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
            }
            $pdo->commit();
            $flash = 'Order #' . strtoupper(substr($orderId, 0, 8)) . ' updated to "' . ucfirst(str_replace('_', ' ', $newStatus)) . '".';
        } catch (Exception $e) {
            $pdo->rollBack();
            $flash = 'Error: ' . $e->getMessage();
        }
    }
}

$statusFilter = $_GET['status'] ?? '';
$dateFilter = $_GET['date'] ?? '';
$restaurantFilter = $_GET['restaurant_id'] ?? '';
$emailFilter = trim($_GET['email'] ?? '');
$hasSearch = $dateFilter || $restaurantFilter || $emailFilter;

$sql = "SELECT o.id, o.status, o.total_amount, o.estimated_arrival, o.created_at,
               o.approval_code, o.payment_channel, o.order_summary, o.bus_name,
               r.name AS restaurant_name, s.name AS stop_name, u.full_name AS traveler_name, u.phone AS traveler_phone, u.email AS traveler_email
        FROM orders o
        JOIN restaurants r ON r.id = o.restaurant_id
        JOIN stops s ON s.id = o.stop_id
        JOIN users u ON u.id = o.traveler_id
        WHERE 1=1";
$params = [];
if ($statusFilter) { $sql .= ' AND o.status = ?'; $params[] = $statusFilter; }
if ($dateFilter) { $sql .= ' AND o.created_at::date = ?'; $params[] = $dateFilter; }
if ($restaurantFilter) { $sql .= ' AND o.restaurant_id = ?'; $params[] = $restaurantFilter; }
if ($emailFilter) { $sql .= ' AND u.email ILIKE ?'; $params[] = '%' . $emailFilter . '%'; }

$sql .= ' ORDER BY o.created_at DESC LIMIT ' . ($hasSearch ? 500 : 20);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll();

$statuses = ['placed', 'confirmed', 'preparing', 'ready', 'picked_up', 'cancelled', 'refunded'];
$restaurants = $pdo->query('SELECT id, name FROM restaurants ORDER BY name')->fetchAll();

$nextStepMap = [
    'confirmed' => ['preparing', 'Start Preparing'],
    'preparing' => ['ready',     'Mark Ready'],
    'ready'     => ['picked_up', 'Confirm Picked Up'],
];

$pageTitle = 'Orders — BusNstay Admin';
$active = 'orders';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Orders</h1></div>
<p class="subtle" style="margin-bottom:20px;">
  Manage all incoming orders — approve payments and advance kitchen statuses (Preparing &rarr; Ready &rarr; Picked Up) right here.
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

<div style="margin-bottom:20px;">
  <a href="orders.php" class="btn <?= !$statusFilter ? '' : 'btn-outline' ?>" style="margin-right:6px;">All</a>
  <?php foreach ($statuses as $s): ?>
    <a href="orders.php?status=<?= $s ?>" class="btn <?= $statusFilter === $s ? '' : 'btn-outline' ?>" style="margin-right:6px;"><?= ucfirst(str_replace('_',' ',$s)) ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <table>
    <thead><tr><th>Order</th><th>Approval Code</th><th>Traveler</th><th>Restaurant &amp; Items</th><th>ETA</th><th>Total</th><th>Status &amp; Kitchen Action</th></tr></thead>
    <tbody>
      <?php foreach ($orders as $o): ?>
      <tr>
        <td>#<?= strtoupper(substr($o['id'], 0, 8)) ?></td>
        <td>
          <?php if (!empty($o['approval_code'])): ?>
            <a href="approve_order.php?order_id=<?= rawurlencode($o['id']) ?>" style="font-weight:600;color:#0B2545;text-decoration:underline;">
              <?= $o['status'] === 'placed' ? 'Verify Code' : 'Verified' ?>
            </a>
          <?php else: ?>
            <span class="subtle">—</span>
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
        </td>
        <td><?= date('H:i, d M', strtotime($o['estimated_arrival'])) ?></td>
        <td>K<?= number_format((float) $o['total_amount'], 2) ?></td>
        <td>
          <span class="badge badge-<?= $o['status'] ?>"><?= $o['status'] === 'placed' ? 'Pending Approval' : ucfirst(str_replace('_',' ',$o['status'])) ?></span>
          <?php if ($o['status'] === 'placed' && !empty($o['approval_code'])): ?>
            <div style="margin-top:6px;">
              <a href="approve_order.php?order_id=<?= rawurlencode($o['id']) ?>" class="btn" style="padding:4px 10px;font-size:12px;">Approve Payment &rarr;</a>
            </div>
          <?php elseif (isset($nextStepMap[$o['status']])): ?>
            <?php [$nextStatus, $nextLabel] = $nextStepMap[$o['status']]; ?>
            <form method="post" style="margin-top:6px;">
              <input type="hidden" name="action" value="update_status">
              <input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>">
              <input type="hidden" name="new_status" value="<?= $nextStatus ?>">
              <button type="submit" class="btn" style="padding:4px 10px;font-size:12px;"><?= $nextLabel ?></button>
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
