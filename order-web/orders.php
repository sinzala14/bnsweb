<?php
/**
 * busNstay Ordering Web — Orders Hub (All, Pending, Delivered & Payment History).
 */
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../backend/includes/agent_dispatch.php';

$pdo = order_db();
ensure_agent_dispatch_schema($pdo);
$user = customer_user();
$cart = cart_summary();

$view = $_GET['view'] ?? 'all';
if (!in_array($view, ['all', 'pending', 'delivered', 'payments'], true)) {
    $view = 'all';
}

$allOrders = [];
$pendingOrders = [];
$deliveredOrders = [];
$paymentHistory = [];
$totalSpent = 0.0;

if ($user) {
    $stmt = $pdo->prepare(
        "SELECT o.id, o.status, COALESCE(o.delivery_status, 'pending') AS delivery_status,
                o.bus_name, o.estimated_arrival, o.delivered_at, o.created_at,
                o.subtotal, o.fee_amount, o.platform_fee, o.bag_fee, o.total_amount,
                o.payment_channel, o.payment_reference,
                r.name AS restaurant_name, r.logo_url AS restaurant_logo,
                s.name AS stop_name,
                p.id AS payment_id, p.method AS payment_method, p.status AS payment_status,
                p.amount AS payment_amount, p.provider_reference, p.created_at AS payment_created_at,
                (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_lines
         FROM orders o
         JOIN restaurants r ON r.id = o.restaurant_id
         JOIN stops s ON s.id = o.stop_id
         LEFT JOIN LATERAL (
             SELECT id, method, status, amount, provider_reference, created_at
             FROM payments
             WHERE order_id = o.id
             ORDER BY created_at DESC
             LIMIT 1
         ) p ON true
         WHERE o.traveler_id = ?
         ORDER BY o.created_at DESC
         LIMIT 60"
    );
    $stmt->execute([$user['id']]);
    $allOrders = $stmt->fetchAll();

    foreach ($allOrders as $o) {
        $isDelivered = ($o['status'] === 'picked_up' || $o['delivery_status'] === 'delivered');
        $isCancelled = in_array($o['status'], ['cancelled', 'refunded'], true) || $o['delivery_status'] === 'failed';

        if ($isDelivered) {
            $deliveredOrders[] = $o;
        } elseif (!$isCancelled) {
            $pendingOrders[] = $o;
        }

        if (!in_array($o['status'], ['cancelled', 'refunded'], true)) {
            $totalSpent += (float) $o['total_amount'];
        }

        $paymentHistory[] = [
            'order_id'           => $o['id'],
            'order_ref'          => '#' . strtoupper(substr($o['id'], 0, 8)),
            'restaurant_name'    => $o['restaurant_name'],
            'restaurant_logo'    => $o['restaurant_logo'],
            'stop_name'          => $o['stop_name'],
            'method'             => $o['payment_method'] ?: ($o['payment_channel'] ?: 'whatsapp'),
            'status'             => $o['payment_status'] ?: ($o['status'] === 'placed' ? 'pending' : 'paid_out'),
            'amount'             => (float) ($o['payment_amount'] ?? $o['total_amount']),
            'subtotal'           => (float) ($o['subtotal'] ?? 0),
            'fees'               => (float) $o['fee_amount'] + (float) $o['platform_fee'] + (float) $o['bag_fee'],
            'provider_reference' => $o['provider_reference'] ?: $o['payment_reference'],
            'created_at'         => $o['payment_created_at'] ?: $o['created_at'],
        ];
    }
}

function format_payment_method_label(string $method): string {
    return match ($method) {
        'mtn_momo'     => 'MTN Mobile Money',
        'airtel_money' => 'Airtel Money',
        'card'         => 'Card Payment',
        default        => 'WhatsApp / Mobile Money',
    };
}

function order_badge_meta(array $o): array {
    if ($o['delivery_status'] === 'delivered' || $o['status'] === 'picked_up') {
        return ['Delivered', 'delivered'];
    }
    if ($o['delivery_status'] === 'out_for_delivery') {
        return ['Out for Delivery', 'blue'];
    }
    if ($o['delivery_status'] === 'failed') {
        return ['Delivery Failed', 'failed'];
    }
    return match ($o['status']) {
        'placed'    => ['Pending Payment', 'pending'],
        'confirmed' => ['Approved', 'blue'],
        'preparing' => ['Preparing', 'blue'],
        'ready'     => ['Ready at Stop', 'delivered'],
        'cancelled' => ['Cancelled', 'failed'],
        'refunded'  => ['Refunded', 'failed'],
        default     => [ucfirst(str_replace('_', ' ', $o['status'])), 'pending'],
    };
}

function payment_badge_meta(string $status): array {
    return match ($status) {
        'paid_out'    => ['Paid', 'delivered'],
        'held_escrow' => ['Confirmed', 'blue'],
        'pending'     => ['Pending', 'pending'],
        'refunded'    => ['Refunded', 'failed'],
        'failed'      => ['Failed', 'failed'],
        default       => [ucfirst(str_replace('_', ' ', $status)), 'pending'],
    };
}

$activeOrdersCount = count($pendingOrders);
$activeTab = 'orders';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>busNstay | Orders</title>
  <link rel="icon" type="image/jpeg" href="assets/img/busnstay-logo.jpg">
  <link rel="stylesheet" href="assets/css/style.css?v=12">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <a href="index.php" class="brand-stack">
        <span class="brand-wordmark">bus<span class="brand-n">N</span>stay</span>
        <span class="brand-sub">My Orders</span>
      </a>
      <div class="nav-actions">
        <?php if ($user): ?>
          <a href="logout.php" class="icon-btn" title="Sign Out">
            <svg class="ico" viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>
            <span>Sign Out</span>
          </a>
        <?php else: ?>
          <a href="auth.php?mode=login&amp;next=orders.php" class="cart-pill">
            <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>
            <span>Sign In</span>
          </a>
        <?php endif; ?>
      </div>
    </div>
  </header>

  <section class="hero">
    <div class="container">
      <div class="home-welcome" style="margin-top:0;">
        <h1>Orders &amp; Payments</h1>
        <p>Track active orders, view delivered meals, and check your payment history.</p>
      </div>
      <form class="search-bar" method="get" action="track.php" style="margin-top:12px;">
        <div class="search-wrap">
          <svg class="ico" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
          <input type="text" name="ref" placeholder="Track by Order Ref (e.g. A1B2C3D4)" required style="text-transform:uppercase;">
        </div>
        <button type="submit" class="btn" style="width:auto;padding:0 16px;">Track</button>
      </form>
    </div>
  </section>

  <main class="container" style="max-width:720px;margin-top:16px;">
    <?php if ($user): ?>
      <div class="order-kpi-grid">
        <div class="order-kpi">
          <div class="order-kpi-val orange"><?= count($pendingOrders) ?></div>
          <div class="order-kpi-lbl">Pending</div>
        </div>
        <div class="order-kpi">
          <div class="order-kpi-val green"><?= count($deliveredOrders) ?></div>
          <div class="order-kpi-lbl">Delivered</div>
        </div>
        <div class="order-kpi">
          <div class="order-kpi-val">K<?= number_format($totalSpent, 0) ?></div>
          <div class="order-kpi-lbl">Total Paid</div>
        </div>
      </div>

      <div class="segmented-bar" role="tablist" aria-label="Order filter">
        <a href="orders.php?view=all" class="seg-btn <?= $view === 'all' ? 'active' : '' ?>">
          All <span class="seg-count"><?= count($allOrders) ?></span>
        </a>
        <a href="orders.php?view=pending" class="seg-btn <?= $view === 'pending' ? 'active' : '' ?>">
          Pending <span class="seg-count"><?= count($pendingOrders) ?></span>
        </a>
        <a href="orders.php?view=delivered" class="seg-btn <?= $view === 'delivered' ? 'active' : '' ?>">
          Delivered <span class="seg-count"><?= count($deliveredOrders) ?></span>
        </a>
        <a href="orders.php?view=payments" class="seg-btn <?= $view === 'payments' ? 'active' : '' ?>">
          Payments <span class="seg-count"><?= count($paymentHistory) ?></span>
        </a>
      </div>

      <?php if ($view === 'payments'): ?>
        <?php if ($paymentHistory): ?>
          <div class="order-list">
            <?php foreach ($paymentHistory as $pm): ?>
              <?php
                [$pLabel, $pCls] = payment_badge_meta($pm['status']);
                $media = storefront_media($pm['restaurant_logo'] ?? null, $pm['restaurant_name']);
              ?>
              <a href="track.php?order_id=<?= h($pm['order_id']) ?>" class="order-card">
                <div class="order-card-head">
                  <div class="order-card-brand">
                    <div class="order-mini-logo mode-<?= h($media['mode']) ?>" style="background:<?= h($media['bg']) ?>;">
                      <?php if ($media['url']): ?>
                        <img src="<?= h($media['url']) ?>" alt="<?= h($pm['restaurant_name']) ?>">
                      <?php else: ?>
                        <span style="font-weight:800;font-size:13px;color:#fff;"><?= h(restaurant_initials($pm['restaurant_name'])) ?></span>
                      <?php endif; ?>
                    </div>
                    <div>
                      <div style="font-weight:800;color:var(--blue-dark);font-size:15px;">
                        <?= h(format_payment_method_label($pm['method'])) ?>
                      </div>
                      <div class="subtle" style="text-transform:capitalize;">
                        <?= h($pm['order_ref']) ?> &middot; <?= h($pm['restaurant_name']) ?> (<?= h($pm['stop_name']) ?>)
                      </div>
                    </div>
                  </div>
                  <div style="text-align:right;flex-shrink:0;">
                    <div style="font-family:'Plus Jakarta Sans',sans-serif;font-weight:800;font-size:16px;color:var(--blue-dark);">
                      K<?= number_format($pm['amount'], 2) ?>
                    </div>
                    <span class="status-pill <?= h($pCls) ?>" style="margin-top:4px;"><?= h($pLabel) ?></span>
                  </div>
                </div>
                <div class="order-card-meta">
                  <span><?= date('d M Y, H:i', strtotime($pm['created_at'])) ?></span>
                  <span>
                    <?php if (!empty($pm['provider_reference'])): ?>
                      Ref: <strong><?= h($pm['provider_reference']) ?></strong>
                    <?php else: ?>
                      Fees: K<?= number_format($pm['fees'], 2) ?>
                    <?php endif; ?>
                  </span>
                </div>
              </a>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <div class="card" style="text-align:center;padding:34px 18px;">
            <h3 style="color:var(--blue-dark);margin-bottom:6px;">No payment history yet</h3>
            <p class="subtle" style="margin:0 0 16px;">Your Mobile Money and WhatsApp order payments will appear here.</p>
            <a href="index.php" class="btn">Browse Storefronts</a>
          </div>
        <?php endif; ?>

      <?php else: ?>
        <?php
          $list = match ($view) {
              'pending'   => $pendingOrders,
              'delivered' => $deliveredOrders,
              default     => $allOrders,
          };
        ?>
        <?php if ($list): ?>
          <div class="order-list">
            <?php foreach ($list as $o): ?>
              <?php
                [$stLabel, $stCls] = order_badge_meta($o);
                $media = storefront_media($o['restaurant_logo'] ?? null, $o['restaurant_name']);
                $ref = '#' . strtoupper(substr($o['id'], 0, 8));
              ?>
              <a href="track.php?order_id=<?= h($o['id']) ?>" class="order-card">
                <div class="order-card-head">
                  <div class="order-card-brand">
                    <div class="order-mini-logo mode-<?= h($media['mode']) ?>" style="background:<?= h($media['bg']) ?>;">
                      <?php if ($media['url']): ?>
                        <img src="<?= h($media['url']) ?>" alt="<?= h($o['restaurant_name']) ?>">
                      <?php else: ?>
                        <span style="font-weight:800;font-size:13px;color:#fff;"><?= h(restaurant_initials($o['restaurant_name'])) ?></span>
                      <?php endif; ?>
                    </div>
                    <div>
                      <div style="font-weight:800;color:var(--blue-dark);font-size:15px;text-transform:capitalize;">
                        <?= h($o['restaurant_name']) ?>
                      </div>
                      <div class="subtle">
                        <?= h($ref) ?> &middot; <?= h($o['stop_name']) ?> &middot; <?= (int) $o['item_lines'] ?> item<?= (int) $o['item_lines'] === 1 ? '' : 's' ?>
                      </div>
                    </div>
                  </div>
                  <div style="text-align:right;flex-shrink:0;">
                    <span class="status-pill <?= h($stCls) ?>"><?= h($stLabel) ?></span>
                    <div style="font-family:'Plus Jakarta Sans',sans-serif;font-weight:800;font-size:15px;color:var(--blue-dark);margin-top:4px;">
                      K<?= number_format((float) $o['total_amount'], 2) ?>
                    </div>
                  </div>
                </div>
                <div class="order-card-meta">
                  <span>
                    <?= date('d M, H:i', strtotime($o['created_at'])) ?>
                    <?php if (!empty($o['bus_name'])): ?>
                      &middot; <?= h($o['bus_name']) ?>
                    <?php endif; ?>
                  </span>
                  <span style="font-weight:700;color:<?= $o['status'] === 'placed' ? 'var(--orange-hover)' : 'var(--blue)' ?>;">
                    <?= $o['status'] === 'placed' ? 'Pay / Track' : 'Track Live' ?> &rarr;
                  </span>
                </div>
              </a>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <div class="card" style="text-align:center;padding:34px 18px;">
            <h3 style="color:var(--blue-dark);margin-bottom:6px;">
              <?= $view === 'pending' ? 'No pending orders' : ($view === 'delivered' ? 'No delivered orders yet' : 'No orders yet') ?>
            </h3>
            <p class="subtle" style="margin:0 0 16px;">Pick a storefront on Home to pre-order food for your next bus stop.</p>
            <a href="index.php" class="btn">Explore Storefronts</a>
          </div>
        <?php endif; ?>
      <?php endif; ?>

    <?php else: ?>
      <div class="card" style="text-align:center;padding:30px 20px;">
        <div style="width:56px;height:56px;border-radius:18px;background:var(--blue-soft);color:var(--blue);display:inline-flex;align-items:center;justify-content:center;margin-bottom:12px;">
          <svg class="ico ico-lg" viewBox="0 0 24 24"><path d="M6 3h12a1 1 0 0 1 1 1v17l-3-2-2 2-2-2-2 2-2-2-3 2V4a1 1 0 0 1 1-1z"/><path d="M9 8h6M9 12h6M9 16h4"/></svg>
        </div>
        <h3 style="color:var(--blue-dark);font-size:19px;margin-bottom:6px;">Your Orders &amp; Payment History</h3>
        <p class="subtle" style="margin:0 0 18px;">Sign in to see your pending orders, delivered meals, and full payment receipts on any device.</p>
        <a href="auth.php?mode=login&amp;next=orders.php" class="btn btn-blue" style="width:100%;">
          <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>
          Sign In / Create Account
        </a>
      </div>
    <?php endif; ?>
  </main>

  <?php require __DIR__ . '/includes/bottom_nav.php'; ?>
</body>
</html>
