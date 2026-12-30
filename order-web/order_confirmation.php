<?php
/**
 * BusNstay Ordering Web — Mobile-First Order Confirmation.
 * Approval code is strictly hidden from customers.
 */
require_once __DIR__ . '/includes/bootstrap.php';

$orderId = trim($_GET['order_id'] ?? '');
if ($orderId === '' || !preg_match('/^[0-9a-f-]{36}$/i', $orderId)) {
    header('Location: index.php');
    exit;
}

$pdo = order_db();
$orderSql =
    "SELECT o.*,
            r.name AS restaurant_name, s.name AS stop_name,
            u.full_name AS traveler_name, u.phone AS traveler_phone,
            p.method AS payment_method, p.status AS payment_status, p.payload_raw
     FROM orders o
     JOIN restaurants r ON r.id = o.restaurant_id
     JOIN stops s ON s.id = o.stop_id
     JOIN users u ON u.id = o.traveler_id
     LEFT JOIN payments p ON p.order_id = o.id";
$stmt = $pdo->prepare($orderSql . ' WHERE o.id = ? LIMIT 1');
$stmt->execute([$orderId]);
$order = $stmt->fetch();

if (!$order) {
    http_response_code(404);
    echo 'Order not found.';
    exit;
}

// Multi-restaurant checkout: load every linked order (lead order first).
$groupOrders = [$order];
if (!empty($order['checkout_group'])) {
    $gStmt = $pdo->prepare($orderSql . ' WHERE o.checkout_group = ? ORDER BY o.fee_amount DESC, o.created_at ASC');
    $gStmt->execute([$order['checkout_group']]);
    $groupOrders = $gStmt->fetchAll() ?: [$order];
}

$payload = json_decode($order['payload_raw'] ?? '{}', true) ?: [];
$order['payment_phone'] = $payload['payment_phone'] ?? $order['traveler_phone'];

$itemStmt = $pdo->prepare('SELECT item_name, unit_price, quantity, line_total FROM order_items WHERE order_id = ?');
$items = [];
$isMulti = count($groupOrders) > 1;
$totals = ['subtotal' => 0.0, 'fee_amount' => 0.0, 'platform_fee' => 0.0, 'bag_fee' => 0.0, 'bag_count' => 0, 'total_amount' => 0.0];
foreach ($groupOrders as $go) {
    $itemStmt->execute([$go['id']]);
    foreach ($itemStmt->fetchAll() as $it) {
        if ($isMulti) {
            $it['item_name'] = $go['restaurant_name'] . ': ' . $it['item_name'];
        }
        $items[] = $it;
    }
    foreach ($totals as $k => $_) {
        $totals[$k] += (float) ($go[$k] ?? 0);
    }
}

// Present the whole checkout as one order to the customer / WhatsApp message.
$lead = $groupOrders[0];
$order = array_merge($order, $totals, [
    'id'              => $lead['id'],
    'restaurant_name' => implode(' + ', array_column($groupOrders, 'restaurant_name')),
]);

$orderRef   = '#' . strtoupper(substr($order['id'], 0, 8));
$waMessage  = build_whatsapp_order_message($order, $items);
$waUrl      = build_whatsapp_url($waMessage);
$isApproved = ($lead['status'] !== 'placed' && $lead['payment_status'] === 'held_escrow');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>BusNstay | Order <?= h($orderRef) ?></title>
  <link rel="icon" type="image/jpeg" href="assets/img/busnstay-logo.jpg">
  <link rel="stylesheet" href="assets/css/style.css?v=8">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <a href="index.php" class="brand-stack">
        <span class="brand-wordmark">Bus<span class="brand-n">N</span>stay</span>
        <span class="brand-sub">Order Placed</span>
      </a>
      <div class="nav-actions">
        <a href="index.php" class="icon-btn">
          <svg class="ico" viewBox="0 0 24 24"><path d="M3 10.5L12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/></svg>
        </a>
        <a href="track.php?order_id=<?= h($order['id']) ?>" class="cart-pill">
          <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
          <span>Track</span>
        </a>
      </div>
    </div>
  </header>

  <main class="container" style="max-width:640px;margin-top:16px;">
    <div class="card">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;">
        <span class="status-pill <?= $isApproved ? 'ok' : '' ?>">
          <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
          <?= $isApproved ? 'Approved' : 'Pending Payment' ?>
        </span>
        <strong style="font-size:20px;color:var(--blue-dark);">K<?= number_format((float) $order['total_amount'], 2) ?></strong>
      </div>

      <div class="ref-banner">
        <div style="font-size:11px;text-transform:uppercase;letter-spacing:0.1em;color:#93C5FD;">Order Ref</div>
        <div class="ref-value"><?= h($orderRef) ?></div>
        <button type="button" class="btn btn-sm" onclick="copyText('<?= h(ltrim($orderRef, '#')) ?>', 'Copied')">
          <svg class="ico ico-sm" viewBox="0 0 24 24"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
          Copy Ref
        </button>
      </div>

      <?php if (!$isApproved): ?>
        <div style="background:#FFF7ED;border:2px solid #F97316;border-radius:14px;padding:14px 16px;margin:14px 0 12px;text-align:left;">
          <div style="display:flex;align-items:center;gap:8px;color:#C2410C;font-weight:800;font-size:14px;margin-bottom:4px;">
            <svg class="ico ico-sm" style="color:#EA580C;flex-shrink:0;" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
            Final Step: Send Your Order on WhatsApp
          </div>
          <p style="margin:0;font-size:13.5px;line-height:1.45;color:#7C2D12;">
            Please click <strong>Send Order on WhatsApp</strong> below to finish your order and get in touch with our BusNstay agent for payment and confirmation.
          </p>
        </div>
      <?php endif; ?>

      <?php if (($order['payment_channel'] ?? '') !== 'whatsapp'): ?>
        <div class="info-box orange">
          <svg class="ico" viewBox="0 0 24 24"><rect x="6" y="2" width="12" height="20" rx="2"/><path d="M12 18h.01"/></svg>
          <span>Send <strong>K<?= number_format((float) $order['total_amount'], 2) ?></strong> to <strong><?= h(ADMIN_MOMO_NUMBER) ?></strong> (Ref: <strong><?= h($orderRef) ?></strong>), then tap WhatsApp below.</span>
        </div>
      <?php endif; ?>

      <div style="display:grid;gap:10px;margin:12px 0 18px;">
        <a href="<?= h($waUrl) ?>" target="_blank" rel="noopener" class="btn btn-whatsapp" style="width:100%;font-size:15.5px;padding:14px 16px;box-shadow:0 8px 20px rgba(22,163,74,0.28);">
          <svg class="ico" viewBox="0 0 24 24"><path d="M21 11.5a8.4 8.4 0 0 1-12.5 7.4L3 20l1.2-5.2A8.5 8.5 0 1 1 21 11.5z"/></svg>
          Send Order on WhatsApp (<?= h(WHATSAPP_ORDER_NUMBER) ?>)
        </a>
        <a href="track.php?order_id=<?= h($order['id']) ?>" class="btn btn-blue" style="width:100%;">
          <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
          Track Order
        </a>
      </div>

      <div style="display:flex;flex-wrap:wrap;gap:12px;font-size:12px;color:var(--muted);padding-bottom:12px;border-bottom:1px solid var(--line);margin-bottom:10px;">
        <span class="meta-item" style="text-transform:capitalize;">
          <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M3 2v7c0 1.7 1.3 3 3 3h1v10M7 2v7M17 2v20M17 2c2.2 0 4 1.8 4 4v5h-4"/></svg>
          <?= h($order['restaurant_name']) ?>
        </span>
        <span class="meta-item">
          <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M12 21s-6-5.3-6-10a6 6 0 1 1 12 0c0 4.7-6 10-6 10z"/><circle cx="12" cy="11" r="2"/></svg>
          <?= h($order['stop_name']) ?>
        </span>
        <span class="meta-item">
          <svg class="ico ico-sm" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="14" rx="3"/><path d="M3 10h18M7 18v2M17 18v2"/></svg>
          <?= h($order['bus_name']) ?>
        </span>
      </div>

      <?php foreach ($items as $it): ?>
        <div class="summary-row" style="border-bottom:1px solid var(--line);">
          <span><?= (int) $it['quantity'] ?>&times; <strong style="text-transform:capitalize;"><?= h($it['item_name']) ?></strong></span>
          <span>K<?= number_format((float) $it['line_total'], 2) ?></span>
        </div>
      <?php endforeach; ?>
      <div class="summary-row">
        <span class="subtle">Delivery</span>
        <span>K<?= number_format((float) $order['fee_amount'], 2) ?></span>
      </div>
      <?php if ((float) $order['platform_fee'] > 0): ?>
        <div class="summary-row">
          <span class="subtle">Platform fee</span>
          <span>K<?= number_format((float) $order['platform_fee'], 2) ?></span>
        </div>
      <?php endif; ?>
      <?php if ((float) $order['bag_fee'] > 0): ?>
        <div class="summary-row">
          <span class="subtle">Plastic bags (<?= (int) $order['bag_count'] ?>)</span>
          <span>K<?= number_format((float) $order['bag_fee'], 2) ?></span>
        </div>
      <?php endif; ?>
      <div class="summary-row total">
        <span>Total</span>
        <span style="color:var(--orange);">K<?= number_format((float) $order['total_amount'], 2) ?></span>
      </div>

      <details style="margin-top:12px;">
        <summary style="cursor:pointer;font-weight:600;font-size:13px;color:var(--muted);">Message Preview</summary>
        <div class="msg-preview" style="margin-top:8px;"><?= h($waMessage) ?></div>
      </details>
    </div>
  </main>

  <div class="toast" id="toast"></div>
  <script>
    function copyText(text, msg) {
      navigator.clipboard?.writeText(text);
      const el = document.getElementById('toast');
      el.textContent = msg;
      el.style.display = 'block';
      setTimeout(() => { el.style.display = 'none'; }, 1800);
    }
  </script>
</body>
</html>
