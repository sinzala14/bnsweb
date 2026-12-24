<?php
/**
 * busNstay Ordering Web — Mobile-First Live Order Tracker & Cross-Device My Orders.
 */
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../backend/includes/agent_dispatch.php';

$pdo = order_db();
ensure_agent_dispatch_schema($pdo);
$user = customer_user();
$query = trim($_GET['order_id'] ?? $_GET['ref'] ?? '');
$cleanQuery = ltrim($query, '#');
$order = null;
$items = [];
$notFound = false;

if ($cleanQuery !== '') {
    $trackSelect =
        "SELECT o.id, o.status, o.delivery_status, o.delivery_failure_reason,
                o.bus_name, o.estimated_arrival, o.total_amount,
                o.approved_at, o.created_at,
                r.name AS restaurant_name, s.name AS stop_name,
                p.status AS payment_status,
                ag.full_name AS agent_name, ag.phone AS agent_phone, ag.agent_number
         FROM orders o
         JOIN restaurants r ON r.id = o.restaurant_id
         JOIN stops s ON s.id = o.stop_id
         LEFT JOIN payments p ON p.order_id = o.id
         LEFT JOIN users ag ON ag.id = o.assigned_agent_id ";
    if (preg_match('/^[0-9a-f-]{36}$/i', $cleanQuery)) {
        $stmt = $pdo->prepare($trackSelect . 'WHERE o.id = ? LIMIT 1');
        $stmt->execute([$cleanQuery]);
    } else {
        $stmt = $pdo->prepare($trackSelect . 'WHERE UPPER(LEFT(o.id::text, 8)) = UPPER(?) ORDER BY o.created_at DESC LIMIT 1');
        $stmt->execute([$cleanQuery]);
    }

    $order = $stmt->fetch();
    if ($order) {
        $iStmt = $pdo->prepare('SELECT item_name, quantity, line_total FROM order_items WHERE order_id = ?');
        $iStmt->execute([$order['id']]);
        $items = $iStmt->fetchAll();
    } else {
        $notFound = true;
    }
}

$myOrders = [];
if ($user) {
    $mStmt = $pdo->prepare(
        "SELECT o.id, o.status, o.total_amount, o.estimated_arrival, o.created_at,
                r.name AS restaurant_name, s.name AS stop_name
         FROM orders o
         JOIN restaurants r ON r.id = o.restaurant_id
         JOIN stops s ON s.id = o.stop_id
         WHERE o.traveler_id = ?
         ORDER BY o.created_at DESC
         LIMIT 20"
    );
    $mStmt->execute([$user['id']]);
    $myOrders = $mStmt->fetchAll();
}

$steps = [
    'placed'    => 'Pending',
    'confirmed' => 'Approved',
    'preparing' => 'Cooking',
    'ready'     => 'Ready',
    'picked_up' => 'Picked Up',
];
$stepKeys = array_keys($steps);
$currentIndex = $order ? array_search($order['status'], $stepKeys, true) : false;
$orderRef = $order ? '#' . strtoupper(substr($order['id'], 0, 8)) : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>busNstay | Track</title>
  <link rel="icon" type="image/jpeg" href="assets/img/busnstay-logo.jpg">
  <link rel="stylesheet" href="assets/css/style.css?v=12">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <a href="orders.php" class="brand-stack">
        <span class="brand-wordmark">bus<span class="brand-n">N</span>stay</span>
        <span class="brand-sub">Track</span>
      </a>
      <div class="nav-actions">
        <a href="orders.php" class="icon-btn">
          <svg class="ico" viewBox="0 0 24 24"><path d="M19 12H5M11 18l-6-6 6-6"/></svg>
          <span>My Orders</span>
        </a>
        <?php if ($user): ?>
          <a href="logout.php" class="icon-btn" title="Sign Out">
            <svg class="ico" viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>
          </a>
        <?php else: ?>
          <a href="auth.php?mode=login&amp;next=track.php" class="cart-pill">
            <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>
            <span>Sign In</span>
          </a>
        <?php endif; ?>
      </div>
    </div>
  </header>

  <main class="container" style="max-width:640px;margin-top:16px;">
    <div class="card">
      <form method="get" style="display:flex;gap:8px;">
        <div class="search-wrap">
          <svg class="ico" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
          <input type="text" name="ref" value="<?= h($cleanQuery) ?>" placeholder="Order Ref (e.g. A1B2C3D4)" required style="border:1px solid var(--line);text-transform:uppercase;">
        </div>
        <button type="submit" class="btn">Track</button>
      </form>
    </div>

    <?php if ($notFound): ?>
      <div class="error-box">Order <strong><?= h($query) ?></strong> not found.</div>
    <?php endif; ?>

    <?php if ($order): ?>
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;">
          <div>
            <h2 style="font-size:22px;color:var(--blue-dark);"><?= h($orderRef) ?></h2>
            <div class="subtle" style="text-transform:capitalize;"><?= h($order['restaurant_name']) ?> &middot; <?= h($order['stop_name']) ?></div>
          </div>
          <div style="text-align:right;">
            <span class="status-pill <?= in_array($order['status'], ['confirmed', 'preparing', 'ready', 'picked_up'], true) ? 'ok' : '' ?>">
              <?= h(ucfirst(str_replace('_', ' ', $order['status']))) ?>
            </span>
            <div class="subtle" style="margin-top:4px;">ETA <?= date('H:i', strtotime($order['estimated_arrival'])) ?></div>
          </div>
        </div>

        <?php if (in_array($order['status'], ['cancelled', 'refunded'], true)): ?>
          <div class="error-box" style="margin-top:14px;">Order <?= h($order['status']) ?>.</div>
        <?php else: ?>
          <div class="stepper">
            <?php foreach ($stepKeys as $idx => $key): ?>
              <?php
                $cls = '';
                if ($currentIndex !== false) {
                    if ($idx < $currentIndex) $cls = 'done';
                    elseif ($idx === $currentIndex) $cls = 'current';
                }
              ?>
              <div class="step-item <?= $cls ?>">
                <svg class="ico ico-sm" viewBox="0 0 24 24">
                  <?php if ($cls === 'done'): ?>
                    <path d="M20 6L9 17l-5-5"/>
                  <?php else: ?>
                    <circle cx="12" cy="12" r="8"/>
                  <?php endif; ?>
                </svg>
                <span><?= h($steps[$key]) ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <?php if (!empty($order['agent_name'])): ?>
          <div class="info-box" style="margin:12px 0;justify-content:space-between;">
            <span>
              <strong>Stop Agent #<?= (int) ($order['agent_number'] ?? 1) ?>: <?= h($order['agent_name']) ?></strong>
              <?php if (($order['delivery_status'] ?? 'pending') === 'out_for_delivery'): ?>
                <br><span class="subtle" style="color:var(--green);font-weight:600;">Out for delivery to your bus at <?= h($order['stop_name']) ?></span>
              <?php elseif (($order['delivery_status'] ?? 'pending') === 'delivered'): ?>
                <br><span class="subtle" style="color:var(--green);font-weight:600;">Delivered at <?= h($order['stop_name']) ?></span>
              <?php else: ?>
                <br><span class="subtle">Assigned to deliver at <?= h($order['stop_name']) ?></span>
              <?php endif; ?>
            </span>
            <?php if (!empty($order['agent_phone'])): ?>
              <a href="tel:<?= h($order['agent_phone']) ?>" class="btn btn-outline btn-sm"><?= h($order['agent_phone']) ?></a>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if (($order['delivery_status'] ?? '') === 'failed'): ?>
          <div class="error-box" style="margin-bottom:12px;">
            <strong>Delivery Failed:</strong> <?= h($order['delivery_failure_reason'] ?: 'Contact BusNstay support.') ?>
          </div>
        <?php endif; ?>

        <?php if ($order['status'] === 'placed'): ?>
          <a href="order_confirmation.php?order_id=<?= h($order['id']) ?>" class="btn btn-whatsapp" style="width:100%;margin-bottom:12px;">
            <svg class="ico" viewBox="0 0 24 24"><path d="M21 11.5a8.4 8.4 0 0 1-12.5 7.4L3 20l1.2-5.2A8.5 8.5 0 1 1 21 11.5z"/></svg>
            WhatsApp / Payment
          </a>
        <?php endif; ?>

        <?php foreach ($items as $it): ?>
          <div class="summary-row" style="border-bottom:1px solid var(--line);">
            <span><?= (int) $it['quantity'] ?>&times; <span style="text-transform:capitalize;"><?= h($it['item_name']) ?></span></span>
            <span>K<?= number_format((float) $it['line_total'], 2) ?></span>
          </div>
        <?php endforeach; ?>
        <div class="summary-row total">
          <span>Total</span>
          <span style="color:var(--orange);">K<?= number_format((float) $order['total_amount'], 2) ?></span>
        </div>
      </div>

      <script>
        const currentStatus = <?= json_encode($order['status']) ?>;
        const currentDeliveryStatus = <?= json_encode($order['delivery_status'] ?? 'pending') ?>;
        const orderId = <?= json_encode($order['id']) ?>;
        if (!['picked_up', 'cancelled', 'refunded'].includes(currentStatus) && !['delivered', 'failed'].includes(currentDeliveryStatus)) {
          setInterval(async () => {
            try {
              const res = await fetch('api/order_status.php?order_id=' + encodeURIComponent(orderId));
              const data = await res.json();
              if (data.success && data.order && (data.order.status !== currentStatus || (data.order.delivery_status || 'pending') !== currentDeliveryStatus)) {
                window.location.reload();
              }
            } catch (e) {}
          }, 10000);
        }
      </script>
    <?php endif; ?>

    <?php if ($user): ?>
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
          <h3 style="color:var(--blue-dark);">My Orders</h3>
          <span class="subtle"><?= h($user['full_name']) ?></span>
        </div>
        <?php if ($myOrders): ?>
          <?php foreach ($myOrders as $mo): ?>
            <a href="track.php?order_id=<?= h($mo['id']) ?>" class="summary-row" style="border-bottom:1px solid var(--line);padding:10px 0;">
              <div>
                <div style="font-weight:700;color:var(--blue-dark);">#<?= strtoupper(substr($mo['id'], 0, 8)) ?> &middot; <span style="text-transform:capitalize;"><?= h($mo['restaurant_name']) ?></span></div>
                <div class="subtle"><?= h($mo['stop_name']) ?> &middot; <?= date('d M, H:i', strtotime($mo['created_at'])) ?></div>
              </div>
              <div style="text-align:right;">
                <span class="status-pill <?= in_array($mo['status'], ['confirmed', 'preparing', 'ready', 'picked_up'], true) ? 'ok' : '' ?>">
                  <?= h(ucfirst(str_replace('_', ' ', $mo['status']))) ?>
                </span>
                <div style="font-weight:700;font-size:13px;margin-top:3px;">K<?= number_format((float) $mo['total_amount'], 2) ?></div>
              </div>
            </a>
          <?php endforeach; ?>
        <?php else: ?>
          <div class="subtle">No orders yet.</div>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="card" style="text-align:center;">
        <p class="subtle" style="margin:0 0 12px;">Sign in to view all your orders across any device.</p>
        <a href="auth.php?mode=login&amp;next=track.php" class="btn btn-blue" style="width:100%;">
          <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>
          Sign In / Create Account
        </a>
      </div>
    <?php endif; ?>
  </main>
  <?php
    $activeTab = 'orders';
    $activeOrdersCount = active_orders_count($pdo, $user);
    require __DIR__ . '/includes/bottom_nav.php';
  ?>
</body>
</html>
