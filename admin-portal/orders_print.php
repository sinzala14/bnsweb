<?php
/**
 * Print-friendly order & revenue report (Daily, Weekly, Monthly, or Custom Filter)
 * with split Purchase (Meals Subtotal), Delivery Fee, Platform/Bag Fees, and Total.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();
$pdo = admin_db();

$period           = strtolower(trim($_GET['period'] ?? ''));
$statusFilter     = $_GET['status'] ?? '';
$dateFilter       = $_GET['date'] ?? '';
$restaurantFilter = $_GET['restaurant_id'] ?? '';
$emailFilter      = trim($_GET['email'] ?? '');

$periodLabel = 'Custom Filter';
$dateFrom = null;
$dateTo   = null;
if ($period === 'daily') {
    $dateFrom = date('Y-m-d');
    $dateTo   = date('Y-m-d');
    $periodLabel = 'Daily Report — ' . date('d M Y');
} elseif ($period === 'weekly') {
    $dateFrom = date('Y-m-d', strtotime('monday this week'));
    $dateTo   = date('Y-m-d');
    $periodLabel = 'Weekly Report — ' . date('d M', strtotime($dateFrom)) . ' to ' . date('d M Y');
} elseif ($period === 'monthly') {
    $dateFrom = date('Y-m-01');
    $dateTo   = date('Y-m-d');
    $periodLabel = 'Monthly Report — ' . date('F Y');
}

$sql = "SELECT o.id, o.status, o.subtotal, o.fee_amount,
               COALESCE(o.platform_fee, 0) AS platform_fee,
               COALESCE(o.bag_fee, 0) AS bag_fee,
               o.total_amount, o.estimated_arrival, o.created_at, o.approved_at,
               r.name AS restaurant_name, s.name AS stop_name,
               u.full_name AS traveler_name, u.email AS traveler_email
        FROM orders o
        JOIN restaurants r ON r.id = o.restaurant_id
        JOIN stops s ON s.id = o.stop_id
        JOIN users u ON u.id = o.traveler_id
        WHERE 1=1";
$params = [];
if ($statusFilter) {
    $sql .= ' AND o.status = ?';
    $params[] = $statusFilter;
}
if ($dateFrom && $dateTo) {
    $sql .= ' AND COALESCE(o.approved_at, o.created_at)::date BETWEEN ? AND ?';
    $params[] = $dateFrom;
    $params[] = $dateTo;
} elseif ($dateFilter) {
    $sql .= ' AND o.created_at::date = ?';
    $params[] = $dateFilter;
    $periodLabel = 'Date: ' . $dateFilter;
}
if ($restaurantFilter) {
    $sql .= ' AND o.restaurant_id = ?';
    $params[] = $restaurantFilter;
}
if ($emailFilter) {
    $sql .= ' AND u.email ILIKE ?';
    $params[] = '%' . $emailFilter . '%';
}
$sql .= ' ORDER BY COALESCE(o.approved_at, o.created_at) DESC LIMIT 2000';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll();

$restaurantName = null;
if ($restaurantFilter) {
    $r = $pdo->prepare('SELECT name FROM restaurants WHERE id = ?');
    $r->execute([$restaurantFilter]);
    $restaurantName = $r->fetchColumn();
}

$approvedStatuses = ['confirmed', 'preparing', 'ready', 'picked_up'];
$approvedCount = 0;
$purchaseTotal = 0.0;
$deliveryTotal = 0.0;
$otherFeesTotal = 0.0;
$grandTotal = 0.0;

foreach ($orders as $ord) {
    if (in_array($ord['status'], $approvedStatuses, true)) {
        $approvedCount++;
        $purchaseTotal  += (float) ($ord['subtotal'] ?? 0);
        $deliveryTotal  += (float) ($ord['fee_amount'] ?? 0);
        $otherFeesTotal += (float) ($ord['platform_fee'] ?? 0) + (float) ($ord['bag_fee'] ?? 0);
        $grandTotal     += (float) ($ord['total_amount'] ?? 0);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>BusNstay | <?= htmlspecialchars($periodLabel) ?></title>
<style>
  body { font-family: -apple-system, Arial, sans-serif; color: #0F172A; margin: 36px; }
  h1 { font-size: 20px; margin: 0 0 4px; color: #0B2545; }
  .meta { color: #64748B; font-size: 13px; margin-bottom: 18px; }
  .summary-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 22px; }
  .summary-box { border: 1px solid #CBD5E1; border-radius: 10px; padding: 12px 14px; background: #F8FAFC; }
  .summary-box .k { font-size: 11px; text-transform: uppercase; color: #64748B; font-weight: 700; }
  .summary-box .v { font-size: 18px; font-weight: 800; color: #0B2545; margin-top: 4px; }
  table { width: 100%; border-collapse: collapse; }
  th, td { text-align: left; padding: 8px 9px; border-bottom: 1px solid #E2E8F0; font-size: 12.5px; }
  th { text-transform: uppercase; font-size: 10.5px; color: #64748B; background: #F8FAFC; }
  .num { text-align: right; white-space: nowrap; }
  .total-row td { font-weight: 800; border-top: 2px solid #0B2545; border-bottom: none; background: #F8FAFC; }
  .print-bar { display: flex; gap: 8px; align-items: center; margin-bottom: 18px; flex-wrap: wrap; }
  .print-bar a, .print-bar button { padding: 7px 12px; border-radius: 8px; border: 1px solid #CBD5E1; background: #fff; color: #0B2545; font-size: 12.5px; font-weight: 700; text-decoration: none; cursor: pointer; }
  .print-bar button.primary { background: #0B2545; color: #fff; border-color: #0B2545; }
  .print-bar a.active { background: #EFF6FF; border-color: #2563EB; color: #1D4ED8; }
  @media print { .print-bar { display: none; } body { margin: 18px; } }
</style>
</head>
<body>
  <div class="print-bar">
    <button class="primary" onclick="window.print()">Print / Save as PDF</button>
    <a href="orders_print.php?period=daily<?= $restaurantFilter ? '&restaurant_id=' . rawurlencode($restaurantFilter) : '' ?>" class="<?= $period === 'daily' ? 'active' : '' ?>">Daily</a>
    <a href="orders_print.php?period=weekly<?= $restaurantFilter ? '&restaurant_id=' . rawurlencode($restaurantFilter) : '' ?>" class="<?= $period === 'weekly' ? 'active' : '' ?>">Weekly</a>
    <a href="orders_print.php?period=monthly<?= $restaurantFilter ? '&restaurant_id=' . rawurlencode($restaurantFilter) : '' ?>" class="<?= $period === 'monthly' ? 'active' : '' ?>">Monthly</a>
  </div>

  <h1>BusNstay | <?= htmlspecialchars($periodLabel) ?><?= $restaurantName ? ' — ' . htmlspecialchars($restaurantName) : '' ?></h1>
  <div class="meta">
    <?= count($orders) ?> orders (<?= $approvedCount ?> approved) &bull; Generated <?= date('d M Y, H:i') ?> CAT
  </div>

  <div class="summary-grid">
    <div class="summary-box">
      <div class="k">Purchase / Meals Fee</div>
      <div class="v">K<?= number_format($purchaseTotal, 2) ?></div>
    </div>
    <div class="summary-box">
      <div class="k">Delivery Fees</div>
      <div class="v" style="color:#15803D;">K<?= number_format($deliveryTotal, 2) ?></div>
    </div>
    <div class="summary-box">
      <div class="k">Platform &amp; Bag Fees</div>
      <div class="v">K<?= number_format($otherFeesTotal, 2) ?></div>
    </div>
    <div class="summary-box">
      <div class="k">Total Approved Revenue</div>
      <div class="v" style="color:#EA580C;">K<?= number_format($grandTotal, 2) ?></div>
    </div>
  </div>

  <table>
    <thead>
      <tr>
        <th>Order</th>
        <th>Traveler</th>
        <th>Restaurant</th>
        <th>Stop</th>
        <th>Date</th>
        <th>Status</th>
        <th class="num">Purchase</th>
        <th class="num">Delivery</th>
        <th class="num">Other Fees</th>
        <th class="num">Total</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($orders as $o):
        $oOther = (float) ($o['platform_fee'] ?? 0) + (float) ($o['bag_fee'] ?? 0);
      ?>
      <tr>
        <td>#<?= strtoupper(substr($o['id'], 0, 8)) ?></td>
        <td><?= htmlspecialchars($o['traveler_name']) ?><br><span style="color:#64748B;"><?= htmlspecialchars($o['traveler_email']) ?></span></td>
        <td><?= htmlspecialchars($o['restaurant_name']) ?></td>
        <td><?= htmlspecialchars($o['stop_name']) ?></td>
        <td><?= date('d M Y, H:i', strtotime($o['created_at'])) ?></td>
        <td><?= $o['status'] === 'placed' ? 'Pending Approval' : ucfirst(str_replace('_', ' ', $o['status'])) ?></td>
        <td class="num">K<?= number_format((float) ($o['subtotal'] ?? 0), 2) ?></td>
        <td class="num">K<?= number_format((float) ($o['fee_amount'] ?? 0), 2) ?></td>
        <td class="num">K<?= number_format($oOther, 2) ?></td>
        <td class="num"><strong>K<?= number_format((float) $o['total_amount'], 2) ?></strong></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$orders): ?><tr><td colspan="10">No orders match this report period.</td></tr><?php endif; ?>
      <?php if ($orders): ?>
      <tr class="total-row">
        <td colspan="6">Approved Totals (excludes pending/cancelled)</td>
        <td class="num">K<?= number_format($purchaseTotal, 2) ?></td>
        <td class="num">K<?= number_format($deliveryTotal, 2) ?></td>
        <td class="num">K<?= number_format($otherFeesTotal, 2) ?></td>
        <td class="num">K<?= number_format($grandTotal, 2) ?></td>
      </tr>
      <?php endif; ?>
    </tbody>
  </table>
  <script>window.onload = () => window.print();</script>
</body>
</html>
