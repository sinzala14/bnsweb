<?php
/**
 * busNstay Ordering Web ÃƒÂ¢Ã¢â€šÂ¬Ã¢â‚¬Â Mobile-First Checkout.
 * Requires a customer account to complete checkout so orders are tied to
 * a verified user and trackable across any device.
 */
require_once __DIR__ . '/includes/bootstrap.php';

$pdo = order_db();
$cart = cart_summary();
$user = customer_user();
$agentDutyEmail = get_agent_on_duty_email($pdo);
$error = '';

$stopDistanceKm = null;
if (!empty($cart['stop_id'])) {
    $dStmt = $pdo->prepare('SELECT distance_km FROM route_distances WHERE stop_id = ?');
    $dStmt->execute([$cart['stop_id']]);
    $val = $dStmt->fetchColumn();
    if ($val !== false) {
        $stopDistanceKm = (float) $val;
    }
}

$defaultDeparture = date('Y-m-d\TH:i');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($cart['items'])) {
    if ($agentDutyEmail === '') {
        $error = 'Ordering is currently paused Ã¢â‚¬â€ no agent is on duty right now.';
    } elseif (!$user) {
        header('Location: auth.php?mode=register&next=checkout.php');
        exit;
    }

    if ($error === '') {
    $busName      = trim($_POST['bus_name'] ?? '');
    $departureRaw = trim($_POST['departure_time'] ?? '');
    $notes        = trim($_POST['special_instructions'] ?? '');
    $checkoutType = $_POST['checkout_type'] ?? 'whatsapp';
    $momoNetwork  = $_POST['momo_network'] ?? 'mtn_momo';
    $paymentPhone = trim($_POST['payment_phone'] ?? '');

    if ($busName === '' || $departureRaw === '') {
        $error = 'Enter your bus name and departure time.';
    } elseif ($checkoutType === 'mobile_money' && $paymentPhone === '') {
        $error = 'Enter your Mobile Money phone number.';
    } else {
        try {
            $departureTime = new DateTimeImmutable($departureRaw);
        } catch (Exception $e) {
            $error = 'Enter a valid departure time.';
        }
    }
    }

    if ($error === '') {
        $pdo->beginTransaction();
        try {
            $restaurantId = $cart['restaurant_id'];
            $stopId       = $cart['stop_id'];

            $restStmt = $pdo->prepare(
                "SELECT id, name, station_location, stop_id
                 FROM restaurants
                 WHERE id = ? AND approval_status = 'approved' AND is_open = true"
            );
            $restStmt->execute([$restaurantId]);
            $restaurant = $restStmt->fetch();
            if (!$restaurant) {
                throw new Exception('Restaurant is closed.');
            }

            $subtotal = 0.0;
            $lineItems = [];
            $summaryParts = [];
            foreach ($cart['items'] as $ci) {
                $mStmt = $pdo->prepare(
                    "SELECT id, name, price
                     FROM menu_items
                     WHERE id = ? AND restaurant_id = ? AND approval_status = 'approved' AND is_available = true"
                );
                $mStmt->execute([$ci['id'], $restaurantId]);
                $menuItem = $mStmt->fetch();
                if (!$menuItem) {
                    throw new Exception('An item in your cart is unavailable.');
                }
                $qty = max(1, (int) $ci['qty']);
                $lineTotal = round((float) $menuItem['price'] * $qty, 2);
                $subtotal += $lineTotal;
                $lineItems[] = [$menuItem['id'], $menuItem['name'], $menuItem['price'], $qty, $lineTotal];
                $summaryParts[] = "{$qty} x {$menuItem['name']}";
            }

            $fee = FeeCalculator::calculate((int) $restaurant['station_location']);
            $grandTotal = FeeCalculator::grandTotal($subtotal, $fee['amount']);
            $commission = round($subtotal * (PLATFORM_COMMISSION_PERCENT / 100), 2);
            $orderSummary = implode(', ', $summaryParts);

            if ($stopDistanceKm !== null && $stopDistanceKm > 0) {
                $estimatedArrival = EtaCalculator::estimateArrival($departureTime, $stopDistanceKm);
            } else {
                $estimatedArrival = $departureTime->modify('+45 minutes');
            }

            $travelerId   = $user['id'];
            $approvalCode = generate_approval_code($pdo);

            if ($checkoutType === 'mobile_money') {
                $paymentMethod  = in_array($momoNetwork, ['mtn_momo', 'airtel_money'], true) ? $momoNetwork : 'mtn_momo';
                $paymentChannel = $paymentMethod;
            } else {
                $paymentMethod  = 'whatsapp';
                $paymentChannel = 'whatsapp';
            }

            $orderStmt = $pdo->prepare(
                "INSERT INTO orders (
                    traveler_id, restaurant_id, stop_id, status,
                    bus_name, order_summary, customer_time_track, estimated_arrival, eta_source,
                    subtotal, fee_type, fee_amount, total_amount, commission_amount,
                    special_instructions, approval_code, payment_channel
                 ) VALUES (
                    ?, ?, ?, 'placed',
                    ?, ?, ?, ?, 'distance_table',
                    ?, ?, ?, ?, ?,
                    ?, ?, ?
                 ) RETURNING id"
            );
            $orderStmt->execute([
                $travelerId,
                $restaurantId,
                $stopId,
                $busName,
                $orderSummary,
                $departureTime->format(DateTimeInterface::ATOM),
                $estimatedArrival->format(DateTimeInterface::ATOM),
                $subtotal,
                $fee['type'],
                $fee['amount'],
                $grandTotal,
                $commission,
                $notes ?: null,
                $approvalCode,
                $paymentChannel,
            ]);
            $orderId = (string) $orderStmt->fetchColumn();

            $itemStmt = $pdo->prepare(
                'INSERT INTO order_items (order_id, menu_item_id, item_name, unit_price, quantity, line_total)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($lineItems as $li) {
                $itemStmt->execute([$orderId, ...$li]);
            }

            $histNote = $checkoutType === 'whatsapp'
                ? 'Web order placed via WhatsApp ÃƒÂ¢Ã¢â€šÂ¬Ã¢â‚¬Â awaiting admin payment verification'
                : 'Web order placed via Mobile Money ÃƒÂ¢Ã¢â€šÂ¬Ã¢â‚¬Â awaiting admin payment verification';

            $pdo->prepare(
                "INSERT INTO order_status_history (order_id, status, changed_by, note)
                 VALUES (?, 'placed', ?, ?)"
            )->execute([$orderId, $travelerId, $histNote]);

            $txRef = 'web-' . substr($orderId, 0, 8);
            $payload = [
                'source'        => 'order_web',
                'checkout_type' => $checkoutType,
                'payment_phone' => $paymentPhone ?: $user['phone'],
                'whatsapp_to'   => WHATSAPP_ORDER_NUMBER,
            ];
            $pdo->prepare(
                "INSERT INTO payments (order_id, method, status, amount, provider_reference, payload_raw)
                 VALUES (?, ?, 'pending', ?, ?, ?)"
            )->execute([$orderId, $paymentMethod, $grandTotal, $txRef, json_encode($payload)]);

            $pdo->commit();
            cart_clear();

            // Email the secret Approval Code + direct Approval Form link to the Agent on Duty
            $emailItems = array_map(static fn($li) => [
                'item_name'  => $li[1],
                'quantity'   => $li[3],
                'line_total' => $li[4],
            ], $lineItems);
            send_agent_approval_code_email(
                $agentDutyEmail,
                [
                    'id'              => $orderId,
                    'total_amount'    => $grandTotal,
                    'traveler_name'   => $user['full_name'],
                    'traveler_phone'  => $user['phone'],
                    'restaurant_name' => $restaurant['name'],
                    'stop_name'       => $cart['stop_name'] ?? '',
                    'bus_name'        => $busName,
                ],
                $emailItems,
                $approvalCode,
                admin_approval_link_by_order($orderId)
            );

            header('Location: order_confirmation.php?order_id=' . rawurlencode($orderId));
            exit;
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>busNstay ÃƒÂ¢Ã¢â€šÂ¬Ã¢â‚¬Â Checkout</title>
  <link rel="icon" type="image/jpeg" href="assets/img/busnstay-logo.jpg">
  <link rel="stylesheet" href="assets/css/style.css?v=6">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <a href="index.php" class="brand-stack">
        <span class="brand-wordmark">bus<span class="brand-n">N</span>stay</span>
        <span class="brand-sub">Checkout</span>
      </a>
      <div class="nav-actions">
        <a href="index.php" class="icon-btn">
          <svg class="ico" viewBox="0 0 24 24"><path d="M19 12H5M11 18l-6-6 6-6"/></svg>
          <span>Menu</span>
        </a>
        <a href="track.php" class="icon-btn" title="My Orders">
          <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
        </a>
      </div>
    </div>
  </header>

  <main class="container">
    <?php if (empty($cart['items'])): ?>
      <div class="card" style="text-align:center;margin-top:24px;padding:38px 18px;">
        <svg class="ico ico-lg" style="color:var(--orange);margin-bottom:8px;" viewBox="0 0 24 24"><circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.4 11.2a2 2 0 0 0 2 1.6h8.8a2 2 0 0 0 2-1.6L22 7H6"/></svg>
        <h3 style="margin-bottom:14px;">Cart is empty</h3>
        <a href="index.php" class="btn">Browse Food</a>
      </div>
    <?php else: ?>
      <div class="checkout-grid">
        <aside class="card" style="order:-1;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
            <h3 style="text-transform:capitalize;"><?= h($cart['restaurant_name']) ?></h3>
            <span class="subtle" style="display:inline-flex;align-items:center;gap:4px;">
              <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M12 21s-6-5.3-6-10a6 6 0 1 1 12 0c0 4.7-6 10-6 10z"/><circle cx="12" cy="11" r="2"/></svg>
              <?= h($cart['stop_name']) ?>
            </span>
          </div>

          <?php foreach ($cart['items'] as $item): ?>
            <div class="summary-row" style="border-bottom:1px solid var(--line);">
              <div>
                <div style="font-weight:600;text-transform:capitalize;"><?= h($item['name']) ?></div>
                <div class="subtle">K<?= number_format((float) $item['price'], 2) ?></div>
              </div>
              <div class="qty-ctrl">
                <button type="button" class="qty-btn" onclick="updateQty('<?= h($item['id']) ?>', <?= (int) $item['qty'] - 1 ?>)">-</button>
                <span><?= (int) $item['qty'] ?></span>
                <button type="button" class="qty-btn" onclick="updateQty('<?= h($item['id']) ?>', <?= (int) $item['qty'] + 1 ?>)">+</button>
              </div>
            </div>
          <?php endforeach; ?>

          <div style="margin-top:8px;">
            <div class="summary-row">
              <span class="subtle">Subtotal</span>
              <span>K<?= number_format((float) $cart['subtotal'], 2) ?></span>
            </div>
            <div class="summary-row">
              <span class="subtle">Delivery</span>
              <span>K<?= number_format((float) $cart['delivery_fee'], 2) ?></span>
            </div>
            <div class="summary-row total">
              <span>Total</span>
              <span style="color:var(--orange);">K<?= number_format((float) $cart['grand_total'], 2) ?></span>
            </div>
          </div>
        </aside>

        <div>
          <?php if ($agentDutyEmail === ''): ?>
            <div class="card" style="text-align:center;padding:28px 18px;">
              <svg class="ico ico-lg" style="color:var(--orange);margin-bottom:8px;" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
              <h3 style="margin-bottom:6px;color:var(--blue-dark);">Ordering Paused</h3>
              <p class="subtle" style="margin:0 0 16px;">No agent is on duty right now to process orders. Please check back shortly.</p>
              <a href="index.php" class="btn btn-outline">Back to Menu</a>
            </div>
          <?php elseif (!$user): ?>
            <div class="card" style="text-align:center;padding:24px 18px;">
              <svg class="ico ico-lg" style="color:var(--orange);margin-bottom:8px;" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>
              <h3 style="margin-bottom:6px;color:var(--blue-dark);">Account Required</h3>
              <p class="subtle" style="margin:0 0 18px;">Create an account or sign in to finish checkout and track orders on any device.</p>
              <div style="display:grid;gap:10px;">
                <a href="auth.php?mode=register&amp;next=checkout.php" class="btn" style="width:100%;">
                  <svg class="ico" viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6M22 11h-6"/></svg>
                  Create Account
                </a>
                <a href="auth.php?mode=login&amp;next=checkout.php" class="btn btn-outline" style="width:100%;">
                  <svg class="ico" viewBox="0 0 24 24"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4M10 17l5-5-5-5M15 12H3"/></svg>
                  Sign In
                </a>
              </div>
            </div>
          <?php else: ?>
            <form method="post" class="card" id="checkoutForm">
              <div class="info-box" style="justify-content:space-between;">
                <span style="display:inline-flex;align-items:center;gap:8px;">
                  <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>
                  <span>
                    <strong><?= h($user['full_name']) ?></strong><br>
                    <span class="subtle"><?= h($user['phone']) ?></span>
                  </span>
                </span>
                <a href="logout.php" class="subtle" style="text-decoration:underline;">Switch</a>
              </div>

              <?php if ($error): ?>
                <div class="error-box"><?= h($error) ?></div>
              <?php endif; ?>

              <div class="form-grid">
                <div class="form-row">
                  <label for="bus_name">
                    <svg class="ico ico-sm" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="14" rx="3"/><path d="M3 10h18M7 18v2M17 18v2"/></svg>
                    Bus *
                  </label>
                  <input type="text" id="bus_name" name="bus_name" required placeholder="Mazhandu / Power Tools" value="<?= h($_POST['bus_name'] ?? '') ?>">
                </div>
                <div class="form-row">
                  <label for="departure_time">
                    <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                    Departure *
                  </label>
                  <input type="datetime-local" id="departure_time" name="departure_time" required value="<?= h($_POST['departure_time'] ?? $defaultDeparture) ?>" onchange="updateEtaPreview()">
                </div>
              </div>

              <div class="info-box" style="justify-content:space-between;">
                <span style="display:inline-flex;align-items:center;gap:6px;">
                  <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                  ETA (<?= h($cart['stop_name']) ?>)
                </span>
                <strong id="etaPreviewText">...</strong>
              </div>

              <div class="form-row">
                <label for="special_instructions">
                  <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                  Note (optional)
                </label>
                <input type="text" id="special_instructions" name="special_instructions" placeholder="Seat #, no chili..." value="<?= h($_POST['special_instructions'] ?? '') ?>">
              </div>

              <div class="payment-options">
                <label class="pay-option whatsapp <?= ($_POST['checkout_type'] ?? 'whatsapp') === 'whatsapp' ? 'selected' : '' ?>" id="optWhatsapp" onclick="selectCheckout('whatsapp')">
                  <input type="radio" name="checkout_type" value="whatsapp" <?= ($_POST['checkout_type'] ?? 'whatsapp') === 'whatsapp' ? 'checked' : '' ?>>
                  <div class="pay-title">
                    <svg class="ico" style="color:var(--green);" viewBox="0 0 24 24"><path d="M21 11.5a8.4 8.4 0 0 1-12.5 7.4L3 20l1.2-5.2A8.5 8.5 0 1 1 21 11.5z"/></svg>
                    WhatsApp
                  </div>
                  <div class="pay-sub"><?= h(WHATSAPP_ORDER_NUMBER) ?></div>
                </label>

                <label class="pay-option <?= ($_POST['checkout_type'] ?? '') === 'mobile_money' ? 'selected' : '' ?>" id="optMomo" onclick="selectCheckout('mobile_money')">
                  <input type="radio" name="checkout_type" value="mobile_money" <?= ($_POST['checkout_type'] ?? '') === 'mobile_money' ? 'checked' : '' ?>>
                  <span style="position:absolute;top:8px;right:8px;background:var(--orange);color:#fff;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;padding:2px 7px;border-radius:999px;">Coming Soon</span>
                  <div class="pay-title">
                    <svg class="ico" style="color:var(--orange);" viewBox="0 0 24 24"><rect x="6" y="2" width="12" height="20" rx="2"/><path d="M12 18h.01"/></svg>
                    Mobile Money
                  </div>
                  <div class="pay-sub">Instant MTN / Airtel &middot; Coming Soon</div>
                </label>
              </div>

              <div id="momoFields" style="display: <?= ($_POST['checkout_type'] ?? 'whatsapp') === 'mobile_money' ? 'block' : 'none' ?>;">
                <div class="form-grid">
                  <div class="form-row">
                    <label for="momo_network">Network</label>
                    <select id="momo_network" name="momo_network">
                      <option value="mtn_momo" <?= ($_POST['momo_network'] ?? '') === 'mtn_momo' ? 'selected' : '' ?>>MTN MoMo</option>
                      <option value="airtel_money" <?= ($_POST['momo_network'] ?? '') === 'airtel_money' ? 'selected' : '' ?>>Airtel Money</option>
                    </select>
                  </div>
                  <div class="form-row">
                    <label for="payment_phone">MoMo Number *</label>
                    <input type="tel" id="payment_phone" name="payment_phone" placeholder="0966123456" value="<?= h($_POST['payment_phone'] ?? $user['phone']) ?>">
                  </div>
                </div>
                <div class="info-box orange">
                  <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                  <span>Pay <strong>K<?= number_format((float) $cart['grand_total'], 2) ?></strong> to <strong><?= h(ADMIN_MOMO_NUMBER) ?></strong></span>
                </div>
              </div>

              <button type="submit" class="btn" style="width:100%;font-size:15px;">
                <svg class="ico" viewBox="0 0 24 24"><path d="M20 6L9 17l-5-5"/></svg>
                Place Order &middot; K<?= number_format((float) $cart['grand_total'], 2) ?>
              </button>
            </form>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
  </main>

  <script>
    const stopDistanceKm = <?= $stopDistanceKm !== null ? json_encode($stopDistanceKm) : 'null' ?>;

    function selectCheckout(type) {
      document.getElementById('optWhatsapp')?.classList.toggle('selected', type === 'whatsapp');
      document.getElementById('optMomo')?.classList.toggle('selected', type === 'mobile_money');
      const mf = document.getElementById('momoFields');
      if (mf) mf.style.display = type === 'mobile_money' ? 'block' : 'none';
      const r = document.querySelector('input[name="checkout_type"][value="' + type + '"]');
      if (r) r.checked = true;
    }

    function updateEtaPreview() {
      const val = document.getElementById('departure_time')?.value;
      const out = document.getElementById('etaPreviewText');
      if (!val || !out) return;
      const dep = new Date(val);
      if (isNaN(dep.getTime())) return;
      const addMs = (stopDistanceKm && stopDistanceKm > 0)
        ? Math.round((stopDistanceKm / 100) * 3600 * 1000)
        : 45 * 60 * 1000;
      const eta = new Date(dep.getTime() + addMs);
      out.textContent = eta.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) + ', ' +
                        eta.toLocaleDateString([], { day: '2-digit', month: 'short' });
    }

    async function updateQty(menuItemId, newQty) {
      await fetch('api/cart.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'update', menu_item_id: menuItemId, qty: newQty })
      });
      window.location.reload();
    }

    updateEtaPreview();
  </script>
</body>
</html>
