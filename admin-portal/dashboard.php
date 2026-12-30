<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();

$pdo = admin_db();
$approvedStatuses = "('confirmed','preparing','ready','picked_up')";
$monthStart = date('Y-m-01');
$monthLabel = date('F Y');

$monthlyRow = $pdo->query(
    "SELECT COUNT(*) AS orders_month,
            COALESCE(SUM(subtotal), 0) AS purchase_month,
            COALESCE(SUM(fee_amount), 0) AS delivery_month,
            COALESCE(SUM(COALESCE(platform_fee, 0) + COALESCE(bag_fee, 0)), 0) AS other_fees_month,
            COALESCE(SUM(total_amount), 0) AS revenue_month
     FROM orders
     WHERE status IN {$approvedStatuses}
       AND date_trunc('month', COALESCE(approved_at, created_at)) = date_trunc('month', CURRENT_TIMESTAMP)"
)->fetch() ?: [];

$stats = [
    'vendors'           => (int) $pdo->query('SELECT COUNT(*) FROM restaurants')->fetchColumn(),
    'pending_approvals' => (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE status = 'placed'")->fetchColumn(),
    'active_orders'     => (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE status IN ('confirmed','preparing','ready')")->fetchColumn(),
    'orders_month'      => (int) ($monthlyRow['orders_month'] ?? 0),
    'purchase_month'    => (float) ($monthlyRow['purchase_month'] ?? 0),
    'delivery_month'    => (float) ($monthlyRow['delivery_month'] ?? 0),
    'other_fees_month'  => (float) ($monthlyRow['other_fees_month'] ?? 0),
    'revenue_month'     => (float) ($monthlyRow['revenue_month'] ?? 0),
];
$recentOrders = $pdo->query(
    "SELECT o.id, o.status, o.subtotal, o.fee_amount, o.total_amount, o.estimated_arrival, r.name AS restaurant_name, s.name AS stop_name
     FROM orders o JOIN restaurants r ON r.id = o.restaurant_id JOIN stops s ON s.id = o.stop_id
     WHERE o.status IN {$approvedStatuses}
     ORDER BY COALESCE(o.approved_at, o.created_at) DESC LIMIT 8"
)->fetchAll();

$pageTitle = 'Overview — BusNstay | Admin';
$active = 'dashboard';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header" style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
  <div>
    <h1>Overview</h1>
    <p class="subtle">Signed in as <?= htmlspecialchars($_SESSION['admin_name']) ?> &middot; <?= htmlspecialchars($monthLabel) ?> metrics (approved orders only).</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;">
    <a href="orders_print.php?period=daily" target="_blank" class="btn btn-outline btn-sm">Print Daily Report</a>
    <a href="orders_print.php?period=weekly" target="_blank" class="btn btn-outline btn-sm">Print Weekly Report</a>
    <a href="orders_print.php?period=monthly" target="_blank" class="btn btn-sm">Print Monthly Report</a>
  </div>
</div>

<div class="route-strip">
  <div class="stop"><div class="dot"></div><span class="label">Livingstone</span></div>
  <div class="seg"></div>
  <div class="stop"><div class="dot"></div><span class="label">Choma</span></div>
  <div class="seg"></div>
  <div class="stop"><div class="dot"></div><span class="label">Mazabuka</span></div>
  <div class="seg"></div>
  <div class="stop"><div class="dot"></div><span class="label">Kafue</span></div>
  <div class="seg"></div>
  <div class="stop"><div class="dot"></div><span class="label">Lusaka</span></div>
</div>

<div class="stat-grid" style="grid-template-columns:repeat(auto-fit,minmax(180px,1fr));">
  <a href="approve_order.php" class="stat-card" style="text-decoration:none;border-color:<?= $stats['pending_approvals'] > 0 ? '#F97316' : 'var(--line)' ?>;">
    <div class="num" style="color:<?= $stats['pending_approvals'] > 0 ? '#F97316' : 'inherit' ?>;"><?= $stats['pending_approvals'] ?></div>
    <div class="label">Pending approval</div>
  </a>
  <div class="stat-card"><div class="num"><?= $stats['active_orders'] ?></div><div class="label">Active kitchen orders</div></div>
  <div class="stat-card"><div class="num"><?= $stats['orders_month'] ?></div><div class="label">Orders (<?= htmlspecialchars(date('M Y')) ?>)</div></div>
  <div class="stat-card">
    <div class="num" style="color:#0B2545;">K<?= number_format($stats['purchase_month'], 2) ?></div>
    <div class="label">Purchase / Meals (<?= htmlspecialchars(date('M')) ?>)</div>
  </div>
  <div class="stat-card">
    <div class="num" style="color:#16A34A;">K<?= number_format($stats['delivery_month'], 2) ?></div>
    <div class="label">Delivery Fees (<?= htmlspecialchars(date('M')) ?>)</div>
  </div>
  <div class="stat-card">
    <div class="num" style="color:#EA580C;">K<?= number_format($stats['revenue_month'], 2) ?></div>
    <div class="label">Total Monthly Revenue</div>
    <?php if ($stats['other_fees_month'] > 0): ?>
      <div class="subtle" style="font-size:11px;margin-top:2px;">Incl. K<?= number_format($stats['other_fees_month'], 2) ?> platform &amp; bags</div>
    <?php endif; ?>
  </div>
  <div class="stat-card"><div class="num"><?= $stats['vendors'] ?></div><div class="label">Restaurants</div></div>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Recent Approved Orders</h2>
  <table>
    <thead><tr><th>Order</th><th>Restaurant</th><th>Stop</th><th>ETA</th><th>Purchase</th><th>Delivery</th><th>Total</th><th>Status</th></tr></thead>
    <tbody>
      <?php foreach ($recentOrders as $o): ?>
      <tr>
        <td>#<?= strtoupper(substr($o['id'], 0, 8)) ?></td>
        <td><?= htmlspecialchars($o['restaurant_name']) ?></td>
        <td><?= htmlspecialchars($o['stop_name']) ?></td>
        <td><?= date('H:i, d M', strtotime($o['estimated_arrival'])) ?></td>
        <td>K<?= number_format((float) ($o['subtotal'] ?? 0), 2) ?></td>
        <td>K<?= number_format((float) ($o['fee_amount'] ?? 0), 2) ?></td>
        <td><strong>K<?= number_format((float) $o['total_amount'], 2) ?></strong></td>
        <td><span class="badge badge-<?= $o['status'] ?>"><?= ucfirst(str_replace('_',' ',$o['status'])) ?></span></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$recentOrders): ?><tr><td colspan="8" class="subtle">No approved orders yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
