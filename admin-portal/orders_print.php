<?php
/**
 * Print-friendly order report — opened in a new tab from orders.php's
 * "Print / Save as PDF" link. Uses the browser's own print dialog (which
 * every browser can save as a PDF) rather than a server-side PDF library,
 * so there's no extra dependency to install.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();
$pdo = admin_db();

$statusFilter = $_GET['status'] ?? '';
$dateFilter = $_GET['date'] ?? '';
$restaurantFilter = $_GET['restaurant_id'] ?? '';
$emailFilter = trim($_GET['email'] ?? '');

$sql = "SELECT o.id, o.status, o.total_amount, o.estimated_arrival, o.created_at,
               r.name AS restaurant_name, s.name AS stop_name, u.full_name AS traveler_name, u.email AS traveler_email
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
$sql .= ' ORDER BY o.created_at DESC LIMIT 1000';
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
$total = 0.0;
foreach ($orders as $ord) {
    if (in_array($ord['status'], $approvedStatuses, true)) {
        $total += (float) $ord['total_amount'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>BusNstay | Order Report</title>
<style>
  body { font-family: -apple-system, Arial, sans-serif; color: #241C15; margin: 40px; }
  h1 { font-size: 20px; margin-bottom: 4px; }
  .meta { color: #8A7F6B; font-size: 13px; margin-bottom: 24px; }
  table { width: 100%; border-collapse: collapse; }
  th, td { text-align: left; padding: 8px 10px; border-bottom: 1px solid #EFE6D3; font-size: 13px; }
  th { text-transform: uppercase; font-size: 11px; color: #8A7F6B; }
  .total-row td { font-weight: 700; border-top: 2px solid #241C15; border-bottom: none; }
  .print-bar { margin-bottom: 20px; }
  @media print { .print-bar { display: none; } }
</style>
</head>
<body>
  <div class="print-bar"><button onclick="window.print()">Print / Save as PDF</button></div>
  <h1>BusNstay | Order Report<?= $restaurantName ? ' — ' . htmlspecialchars($restaurantName) : '' ?></h1>
  <div class="meta">
    <?= $dateFilter ? 'Date: ' . htmlspecialchars($dateFilter) . ' &bull; ' : '' ?>
    <?= count($orders) ?> orders &bull; Generated <?= date('d M Y, H:i') ?>
  </div>
  <table>
    <thead><tr><th>Order</th><th>Traveler</th><th>Restaurant</th><th>Stop</th><th>Date</th><th>Status</th><th>Total</th></tr></thead>
    <tbody>
      <?php foreach ($orders as $o): ?>
      <tr>
        <td>#<?= substr($o['id'], 0, 8) ?></td>
        <td><?= htmlspecialchars($o['traveler_name']) ?><br><span style="color:#8A7F6B;"><?= htmlspecialchars($o['traveler_email']) ?></span></td>
        <td><?= htmlspecialchars($o['restaurant_name']) ?></td>
        <td><?= htmlspecialchars($o['stop_name']) ?></td>
        <td><?= date('d M Y, H:i', strtotime($o['created_at'])) ?></td>
        <td><?= $o['status'] === 'placed' ? 'Pending Approval' : ucfirst(str_replace('_', ' ', $o['status'])) ?></td>
        <td>K<?= number_format($o['total_amount'], 2) ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$orders): ?><tr><td colspan="7">No orders match this filter.</td></tr><?php endif; ?>
      <?php if ($orders): ?>
      <tr class="total-row"><td colspan="6">Approved Revenue Total (excludes pending/cancelled)</td><td>K<?= number_format($total, 2) ?></td></tr>
      <?php endif; ?>
    </tbody>
  </table>
  <script>window.onload = () => window.print();</script>
</body>
</html>
