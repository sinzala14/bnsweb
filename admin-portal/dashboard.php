<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();

$pdo = admin_db();
$stats = [
    'vendors' => $pdo->query('SELECT COUNT(*) FROM restaurants')->fetchColumn(),
    'orders_today' => $pdo->query("SELECT COUNT(*) FROM orders WHERE created_at::date = CURRENT_DATE")->fetchColumn(),
    'active_orders' => $pdo->query("SELECT COUNT(*) FROM orders WHERE status IN ('placed','confirmed','preparing','ready')")->fetchColumn(),
    'gmv_today' => $pdo->query("SELECT COALESCE(SUM(total_amount),0) FROM orders WHERE created_at::date = CURRENT_DATE")->fetchColumn(),
];
$recentOrders = $pdo->query(
    "SELECT o.id, o.status, o.total_amount, o.estimated_arrival, r.name AS restaurant_name, s.name AS stop_name
     FROM orders o JOIN restaurants r ON r.id = o.restaurant_id JOIN stops s ON s.id = o.stop_id
     ORDER BY o.created_at DESC LIMIT 8"
)->fetchAll();

$pageTitle = 'Overview â€” BusNstay Admin';
$active = 'dashboard';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header">
  <div>
    <h1>Overview</h1>
    <p class="subtle">Signed in as <?= htmlspecialchars($_SESSION['admin_name']) ?></p>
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

<div class="stat-grid">
  <div class="stat-card"><div class="num"><?= $stats['vendors'] ?></div><div class="label">Vendors onboarded</div></div>
  <div class="stat-card"><div class="num"><?= $stats['orders_today'] ?></div><div class="label">Orders today</div></div>
  <div class="stat-card"><div class="num"><?= $stats['active_orders'] ?></div><div class="label">Active orders</div></div>
  <div class="stat-card"><div class="num">K<?= number_format($stats['gmv_today'], 2) ?></div><div class="label">Revenue today</div></div>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Recent orders</h2>
  <table>
    <thead><tr><th>Order</th><th>Restaurant</th><th>Stop</th><th>ETA</th><th>Total</th><th>Status</th></tr></thead>
    <tbody>
      <?php foreach ($recentOrders as $o): ?>
      <tr>
        <td>#<?= substr($o['id'], 0, 8) ?></td>
        <td><?= htmlspecialchars($o['restaurant_name']) ?></td>
        <td><?= htmlspecialchars($o['stop_name']) ?></td>
        <td><?= date('H:i, d M', strtotime($o['estimated_arrival'])) ?></td>
        <td>K<?= number_format($o['total_amount'], 2) ?></td>
        <td><span class="badge badge-<?= $o['status'] ?>"><?= ucfirst(str_replace('_',' ',$o['status'])) ?></span></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$recentOrders): ?><tr><td colspan="6" class="subtle">No orders yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
