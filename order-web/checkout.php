<?php
/**
 * BusNstay Ordering Web — Mobile-First Checkout.
 * Supports:
 *   - Ordering from any stop before the destination stop (bidirectional)
 *   - Live GPS "Use My Location" + Google Maps Distance Matrix / 90 km/h bus speed limit ETA
 *   - Same-stop / prep-time warning advising customers to choose a stop ahead or within their area
 */
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../backend/includes/integrations.php';

$pdo = order_db();
ensure_menu_options_schema($pdo);
$cart = cart_summary();
$user = customer_user();
$agentDutyEmail = get_agent_on_duty_email($pdo);
$error = '';

$allStops = $pdo->query(
    "SELECT s.id, s.name, s.sequence_no, s.latitude, s.longitude,
            COALESCE(rd.distance_km, CASE WHEN LOWER(s.name) = 'livingstone' THEN 0 ELSE NULL END) AS corridor_km
     FROM stops s
     LEFT JOIN route_distances rd ON rd.stop_id = s.id
     ORDER BY s.sequence_no ASC, s.name ASC"
)->fetchAll();

$stopsById = [];
foreach ($allStops as $s) {
    $stopsById[strtolower((string) $s['id'])] = $s;
}

// Fetch restaurant prep time (slowest kitchen in the cart) for the same-stop prep-time check
$restaurantPrepMin = 15;
$cartRestaurantIds = array_values(array_filter(array_map(static fn($g) => $g['restaurant_id'], $cart['restaurants'] ?? [])));
if ($cartRestaurantIds) {
    $ph = implode(',', array_fill(0, count($cartRestaurantIds), '?'));
    $pStmt = $pdo->prepare("SELECT MAX(avg_prep_minutes) FROM restaurants WHERE id IN ($ph)");
    $pStmt->execute($cartRestaurantIds);
    $pVal = $pStmt->fetchColumn();
    if ($pVal) $restaurantPrepMin = (int) $pVal;
}

// Default origin stop: pick a stop before the restaurant's stop if possible
$defaultOriginStopId = '';
if (!empty($cart['stop_id'])) {
    foreach ($allStops as $s) {
        if ($s['id'] !== $cart['stop_id']) {
            $defaultOriginStopId = $s['id'];
            break;
        }
    }
}

$defaultDeparture = date('Y-m-d\TH:i');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($cart['items'])) {
    if ($agentDutyEmail === '') {
        $error = 'Ordering is currently paused — no agent is on duty right now.';
    } elseif (!$user) {
        header('Location: auth.php?mode=register&next=checkout.php');
        exit;
    }

    if ($error === '') {
        $busCompany   = trim($_POST['bus_name'] ?? '');
        $seatNumber   = strtoupper(trim($_POST['seat_number'] ?? ''));
        $busName      = ($busCompany !== '' && $seatNumber !== '') ? "{$busCompany} (Seat {$seatNumber})" : $busCompany;
        $departureRaw = trim($_POST['departure_time'] ?? '');
        $originStopId = trim($_POST['origin_stop_id'] ?? '');
        $travelerLat  = isset($_POST['traveler_lat']) && is_numeric($_POST['traveler_lat']) ? (float) $_POST['traveler_lat'] : null;
        $travelerLng  = isset($_POST['traveler_lng']) && is_numeric($_POST['traveler_lng']) ? (float) $_POST['traveler_lng'] : null;
        $locConfirmed = !empty($_POST['location_confirmed']) && $_POST['location_confirmed'] === '1';
        $notes        = trim($_POST['special_instructions'] ?? '');
        $checkoutType = $_POST['checkout_type'] ?? 'whatsapp';
        $momoNetwork  = $_POST['momo_network'] ?? 'mtn_momo';
        $paymentPhone = trim($_POST['payment_phone'] ?? '');

        if ($travelerLat === null && $travelerLng === null && !$locConfirmed) {
            $error = 'Please tap "Tap to Detect My Location (GPS)" first before placing your order.';
        } elseif ($busCompany === '' || $seatNumber === '' || $departureRaw === '') {
            $error = 'Enter your bus name, seat number, and departure time.';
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
            $stopId = $cart['stop_id'];

            // Validate every restaurant + item in the cart and re-price from the DB.
            $restStmt = $pdo->prepare(
                "SELECT id, name, station_location, stop_id, avg_prep_minutes
                 FROM restaurants
                 WHERE id = ? AND approval_status = 'approved' AND is_open = true"
            );
            $mStmt = $pdo->prepare(
                "SELECT id, name, price, category, size_options, addon_options
                 FROM menu_items
                 WHERE id = ? AND restaurant_id = ? AND approval_status = 'approved' AND is_available = true"
            );

            $orderGroups = [];   // one order per restaurant
            $allPriced   = [];   // every line, for cart-level fees
            $maxPrep     = 0;
            foreach (cart_groups(array_values($cart['items'])) as $grp) {
                $restStmt->execute([$grp['restaurant_id']]);
                $restaurant = $restStmt->fetch();
                if (!$restaurant) {
                    throw new Exception(($grp['restaurant_name'] ?: 'A restaurant') . ' is closed. Remove its items to continue.');
                }
                if ($restaurant['stop_id'] !== $stopId) {
                    throw new Exception('All items must be collected at the same stop.');
                }
                $maxPrep = max($maxPrep, (int) $restaurant['avg_prep_minutes']);

                $gSubtotal = 0.0;
                $lineItems = [];
                $summaryParts = [];
                foreach ($grp['items'] as $ci) {
                    $mStmt->execute([$ci['id'], $restaurant['id']]);
                    $menuItem = $mStmt->fetch();
                    if (!$menuItem) {
                        throw new Exception('An item in your cart is unavailable.');
                    }
                    $qty = max(1, (int) $ci['qty']);
                    $resolved = resolve_item_customization(
                        $menuItem,
                        isset($ci['selected_size']) ? (string) $ci['selected_size'] : null,
                        is_array($ci['selected_addons'] ?? null) ? $ci['selected_addons'] : []
                    );
                    $unitPrice   = $resolved['unit_price'];
                    $displayName = mb_substr($resolved['display_name'], 0, 150);
                    $lineTotal   = round($unitPrice * $qty, 2);
                    $gSubtotal  += $lineTotal;
                    $optPayload  = ($resolved['selected_size'] !== null || !empty($resolved['selected_addons']))
                        ? json_encode([
                            'size'   => $resolved['selected_size'],
                            'addons' => $resolved['selected_addons'],
                        ])
                        : null;
                    $lineItems[] = [$menuItem['id'], $displayName, $unitPrice, $qty, $lineTotal, $optPayload];
                    $summaryParts[] = "{$qty} x {$displayName}";
                    $allPriced[] = ['price' => $unitPrice, 'qty' => $qty, 'category' => $menuItem['category'] ?? 'food'];
                }
                $orderGroups[] = [
                    'restaurant'   => $restaurant,
                    'subtotal'     => round($gSubtotal, 2),
                    'line_items'   => $lineItems,
                    'summary'      => implode(', ', $summaryParts),
                ];
            }
            if (!$orderGroups) {
                throw new Exception('Your cart is empty.');
            }

            $fees = FeeCalculator::breakdown($allPriced);
            if ($fees['food_count'] > FeeCalculator::MAX_FOOD_ITEMS) {
                throw new Exception('Maximum ' . FeeCalculator::MAX_FOOD_ITEMS . ' food items per order.');
            }
            $restaurant = $orderGroups[0]['restaurant'];
            $restaurant['avg_prep_minutes'] = $maxPrep;

            // Compute ETA using live GPS (Google Maps or Haversine) OR bidirectional stop-to-stop at 90 km/h bus speed limit
            $destStopKey = strtolower((string) $stopId);
            $originStopKey = strtolower((string) $originStopId);
            $destStop = $stopsById[$destStopKey] ?? null;
            $etaSource = 'distance_table';
            $durationSec = 45 * 60;
            $etaBaseTime = $departureTime;

            if ($travelerLat !== null && $travelerLng !== null && $destStop) {
                $etaBaseTime = new DateTimeImmutable('now');
                $gEst = google_maps_route_estimate($travelerLat, $travelerLng, (float) $destStop['latitude'], (float) $destStop['longitude']);
                if ($gEst) {
                    $durationSec = (int) $gEst['duration_seconds'];
                    $etaSource   = 'google_maps';
                } else {
                    $distKm      = haversine_km($travelerLat, $travelerLng, (float) $destStop['latitude'], (float) $destStop['longitude']) * 1.18;
                    $durationSec = (int) round(($distKm / 90.0) * 3600);
                    $etaSource   = 'gps';
                }
            } elseif ($originStopKey !== '' && isset($stopsById[$originStopKey]) && $destStop) {
                $orig = $stopsById[$originStopKey];
                if ($originStopKey === $destStopKey) {
                    $durationSec = max(15, (int) $restaurant['avg_prep_minutes']) * 60;
                } elseif ($orig['corridor_km'] !== null && $destStop['corridor_km'] !== null) {
                    $distKm      = abs((float) $destStop['corridor_km'] - (float) $orig['corridor_km']);
                    $durationSec = (int) round(($distKm / 90.0) * 3600);
                } else {
                    $distKm      = haversine_km((float) $orig['latitude'], (float) $orig['longitude'], (float) $destStop['latitude'], (float) $destStop['longitude']) * 1.18;
                    $durationSec = (int) round(($distKm / 90.0) * 3600);
                }
            }

            $estimatedArrival = $etaBaseTime->modify("+{$durationSec} seconds");
            if (!eta_within_operating_hours($estimatedArrival)) {
                throw new Exception(eta_closed_message($estimatedArrival));
            }
            $travelerId = $user['id'];

            if ($checkoutType === 'mobile_money') {
                $paymentMethod  = in_array($momoNetwork, ['mtn_momo', 'airtel_money'], true) ? $momoNetwork : 'mtn_momo';
                $paymentChannel = $paymentMethod;
            } else {
                $paymentMethod  = 'whatsapp';
                $paymentChannel = 'whatsapp';
            }

            // One order per restaurant. Cart-level fees (delivery, platform, plastic
            // bags) are charged once on the first (lead) order; linked orders share a
            // checkout_group and carry only their own items.
            $checkoutGroup = count($orderGroups) > 1 ? bin2hex(random_bytes(8)) : null;

            $orderStmt = $pdo->prepare(
                "INSERT INTO orders (
                    traveler_id, restaurant_id, stop_id, status,
                    traveler_lat, traveler_lng,
                    bus_name, order_summary, customer_time_track, estimated_arrival, eta_source,
                    subtotal, fee_type, fee_amount, total_amount, commission_amount,
                    special_instructions, approval_code, payment_channel
                 ) VALUES (
                    ?, ?, ?, 'placed',
                    ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, ?, ?
                 ) RETURNING id"
            );
            $itemStmt = $pdo->prepare(
                'INSERT INTO order_items (order_id, menu_item_id, item_name, unit_price, quantity, line_total, selected_options)
                 VALUES (?, ?, ?, ?, ?, ?, ?::jsonb)'
            );
            $histStmt = $pdo->prepare(
                "INSERT INTO order_status_history (order_id, status, changed_by, note)
                 VALUES (?, 'placed', ?, ?)"
            );
            $payStmt = $pdo->prepare(
                "INSERT INTO payments (order_id, method, status, amount, provider_reference, payload_raw)
                 VALUES (?, ?, 'pending', ?, ?, ?)"
            );
            $histNote = $checkoutType === 'whatsapp'
                ? 'Web order placed via WhatsApp — awaiting admin payment verification'
                : 'Web order placed via Mobile Money — awaiting admin payment verification';

            $created = [];
            foreach ($orderGroups as $idx => $og) {
                $isLead      = $idx === 0;
                $oSubtotal   = $og['subtotal'];
                $deliveryFee = $isLead ? $fees['delivery_fee'] : 0.0;
                $platformFee = $isLead ? $fees['platform_fee'] : 0.0;
                $bagFee      = $isLead ? $fees['bag_fee'] : 0.0;
                $bagCount    = $isLead ? $fees['bag_count'] : 0;
                $oTotal      = round($oSubtotal + $deliveryFee + $platformFee + $bagFee, 2);
                $commission  = round($oSubtotal * (PLATFORM_COMMISSION_PERCENT / 100), 2);
                $approvalCode = generate_approval_code($pdo);

                $orderStmt->execute([
                    $travelerId,
                    $og['restaurant']['id'],
                    $stopId,
                    $travelerLat,
                    $travelerLng,
                    $busName,
                    $og['summary'],
                    $departureTime->format(DateTimeInterface::ATOM),
                    $estimatedArrival->format(DateTimeInterface::ATOM),
                    $etaSource,
                    $oSubtotal,
                    'delivery',
                    $deliveryFee,
                    $oTotal,
                    $commission,
                    $notes ?: null,
                    $approvalCode,
                    $paymentChannel,
                ]);
                $orderId = (string) $orderStmt->fetchColumn();

                foreach ($og['line_items'] as $li) {
                    $itemStmt->execute([$orderId, ...$li]);
                }
                $histStmt->execute([
                    $orderId,
                    $travelerId,
                    $histNote . ($checkoutGroup ? ' (multi-restaurant checkout ' . $checkoutGroup . ')' : ''),
                ]);

                $payload = [
                    'source'         => 'order_web',
                    'checkout_type'  => $checkoutType,
                    'payment_phone'  => $paymentPhone ?: $user['phone'],
                    'whatsapp_to'    => WHATSAPP_ORDER_NUMBER,
                    'checkout_group' => $checkoutGroup,
                    'fees'           => $isLead ? $fees : null,
                ];
                $payStmt->execute([$orderId, $paymentMethod, $oTotal, 'web-' . substr($orderId, 0, 8), json_encode($payload)]);

                $created[] = [
                    'id'              => $orderId,
                    'restaurant_name' => $og['restaurant']['name'],
                    'line_items'      => $og['line_items'],
                    'platform_fee'    => $platformFee,
                    'bag_fee'         => $bagFee,
                    'bag_count'       => $bagCount,
                ];
            }

            $pdo->commit();

            foreach ($created as $co) {
                if ($seatNumber !== '') {
                    try {
                        $pdo->prepare('UPDATE orders SET seat_number = ? WHERE id = ?')->execute([$seatNumber, $co['id']]);
                    } catch (Throwable $e) {
                        // Safe fallback if migration 018 hasn't been executed yet; bus_name already includes the seat number.
                    }
                }
                try {
                    $pdo->prepare('UPDATE orders SET platform_fee = ?, bag_fee = ?, bag_count = ?, checkout_group = ? WHERE id = ?')
                        ->execute([$co['platform_fee'], $co['bag_fee'], $co['bag_count'], $checkoutGroup, $co['id']]);
                } catch (Throwable $e) {
                    // Migration 016 not yet applied; total_amount already includes every fee.
                }
            }
            cart_clear();

            // One approval email for the whole checkout (the lead order's code
            // approves every linked order in the group).
            $leadId    = $created[0]['id'];
            $leadCode  = $pdo->prepare('SELECT approval_code FROM orders WHERE id = ?');
            $leadCode->execute([$leadId]);
            $leadApprovalCode = (string) $leadCode->fetchColumn();
            $multi = count($created) > 1;
            $emailItems = [];
            foreach ($created as $co) {
                foreach ($co['line_items'] as $li) {
                    $emailItems[] = [
                        'item_name'  => ($multi ? $co['restaurant_name'] . ': ' : '') . $li[1],
                        'quantity'   => $li[3],
                        'line_total' => $li[4],
                    ];
                }
            }
            send_agent_approval_code_email(
                $agentDutyEmail,
                [
                    'id'              => $leadId,
                    'total_amount'    => $fees['grand_total'],
                    'traveler_name'   => $user['full_name'],
                    'traveler_phone'  => $user['phone'],
                    'restaurant_name' => implode(' + ', array_column($created, 'restaurant_name')),
                    'stop_name'       => $cart['stop_name'] ?? '',
                    'bus_name'        => $busName,
                ],
                $emailItems,
                $leadApprovalCode,
                admin_approval_link_by_order($leadId)
            );

            header('Location: order_confirmation.php?order_id=' . rawurlencode($leadId));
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
  <title>BusNstay | Checkout</title>
  <link rel="icon" type="image/jpeg" href="assets/img/busnstay-logo.jpg">
  <link rel="stylesheet" href="assets/css/style.css?v=8">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <a href="index.php" class="brand-stack">
        <span class="brand-wordmark">Bus<span class="brand-n">N</span>stay</span>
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

          <?php foreach ($cart['restaurants'] as $grp): ?>
            <?php if ($cart['restaurant_count'] > 1): ?>
              <div class="subtle" style="margin-top:10px;font-weight:700;text-transform:capitalize;color:var(--blue-dark);"><?= h($grp['restaurant_name']) ?></div>
            <?php endif; ?>
            <?php foreach ($grp['items'] as $item):
              $cKey = $item['cart_key'] ?? $item['id'];
            ?>
            <div class="summary-row" style="border-bottom:1px solid var(--line);">
              <div>
                <div style="font-weight:600;"><?= h($item['name']) ?></div>
                <div class="subtle">K<?= number_format((float) $item['price'], 2) ?><?= ($item['category'] ?? 'food') !== 'food' ? ' &middot; ' . h(ucfirst($item['category'])) : '' ?></div>
              </div>
              <div class="qty-ctrl">
                <button type="button" class="qty-btn" onclick="updateQty('<?= h($cKey) ?>', <?= (int) $item['qty'] - 1 ?>)">-</button>
                <span><?= (int) $item['qty'] ?></span>
                <button type="button" class="qty-btn" onclick="updateQty('<?= h($cKey) ?>', <?= (int) $item['qty'] + 1 ?>)">+</button>
              </div>
            </div>
            <?php endforeach; ?>
          <?php endforeach; ?>

          <div class="subtle" style="margin-top:8px;font-size:12px;">
            Food items: <?= (int) $cart['food_count'] ?>/<?= (int) $cart['max_food'] ?> &middot; drinks &amp; extras don't change the delivery fee
          </div>

          <div style="margin-top:8px;">
            <div class="summary-row">
              <span class="subtle">Subtotal</span>
              <span>K<?= number_format((float) $cart['subtotal'], 2) ?></span>
            </div>
            <div class="summary-row">
              <span class="subtle">Delivery (<?= (int) $cart['food_count'] ?> food item<?= (int) $cart['food_count'] === 1 ? '' : 's' ?>)</span>
              <span>K<?= number_format((float) $cart['delivery_fee'], 2) ?></span>
            </div>
            <div class="summary-row">
              <span class="subtle">Platform fee</span>
              <span>K<?= number_format((float) $cart['platform_fee'], 2) ?></span>
            </div>
            <div class="summary-row">
              <span class="subtle">Plastic bag<?= (int) $cart['bag_count'] === 1 ? '' : 's' ?> (<?= (int) $cart['bag_count'] ?> &times; K<?= number_format(FeeCalculator::BAG_PRICE, 2) ?>)</span>
              <span>K<?= number_format((float) $cart['bag_fee'], 2) ?></span>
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
                <a href="auth.php?mode=register&amp;next=checkout.php" class="btn" style="width:100%;">Create Account</a>
                <a href="auth.php?mode=login&amp;next=checkout.php" class="btn btn-outline" style="width:100%;">Sign In</a>
              </div>
            </div>
          <?php else: ?>
            <form method="post" class="card" id="checkoutForm">
              <input type="hidden" id="traveler_lat" name="traveler_lat" value="<?= h($_POST['traveler_lat'] ?? '') ?>">
              <input type="hidden" id="traveler_lng" name="traveler_lng" value="<?= h($_POST['traveler_lng'] ?? '') ?>">
              <input type="hidden" id="location_confirmed" name="location_confirmed" value="<?= (!empty($_POST['location_confirmed']) && $_POST['location_confirmed'] === '1') ? '1' : '0' ?>">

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

              <div class="form-row">
                <label for="origin_stop_id">
                  <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M12 21s-6-5.3-6-10a6 6 0 1 1 12 0c0 4.7-6 10-6 10z"/><circle cx="12" cy="11" r="2"/></svg>
                  Your Current Location (Tap for Accurate ETA) *
                </label>
                <button type="button" id="gpsBtn" class="btn btn-outline btn-sm" onclick="useLiveLocation(false)" style="width:100%;margin-bottom:6px;color:var(--blue);border-color:rgba(37,99,235,0.38);background:var(--blue-soft);font-weight:700;">
                  <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3"/></svg>
                  <span id="gpsBtnLabel">Tap to Detect My Location (GPS)</span>
                </button>
                <div id="gpsLocationCard" style="display:none;background:#EFF6FF;border:1px solid rgba(37,99,235,0.25);border-radius:12px;padding:10px 12px;margin-bottom:6px;font-size:13px;">
                  <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
                    <span><span class="subtle">You are in:</span> <strong id="gpsActualPlace" style="color:var(--blue-dark);">...</strong></span>
                    <span id="gpsNextStopBadge" style="background:#FFFFFF;border:1px solid rgba(37,99,235,0.2);color:var(--blue-dark);padding:2px 8px;border-radius:999px;font-size:11.5px;font-weight:700;"></span>
                  </div>
                </div>
                <div id="gpsStatusNote" class="subtle" style="font-size:12px;margin-bottom:6px;">Tap the button above for accurate GPS distance from your exact town.</div>
                <div id="manualStopWrap" style="display:none;margin-top:8px;padding:10px 12px;background:#FFFBEB;border:1.5px solid #F59E0B;border-radius:12px;">
                  <div style="font-size:12px;font-weight:700;color:#92400E;margin-bottom:6px;">Select your current stop manually:</div>
                  <select id="origin_stop_id" name="origin_stop_id" onchange="clearGpsAndEstimate()">
                    <?php foreach ($allStops as $s): ?>
                      <option value="<?= h($s['id']) ?>" <?= ($_POST['origin_stop_id'] ?? $defaultOriginStopId) === $s['id'] ? 'selected' : '' ?>>
                        <?= h($s['name']) ?><?= $s['id'] === $cart['stop_id'] ? ' (Same stop as restaurant)' : '' ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>

              <div class="form-row">
                <label>
                  <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M3 2v7c0 1.7 1.3 3 3 3h1v10M7 2v7M17 2v20M17 2c2.2 0 4 1.8 4 4v5h-4"/></svg>
                  Buying Food At (Pickup Stop)
                </label>
                <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;background:var(--field-bg);padding:12px 14px;border-radius:14px;">
                  <div>
                    <strong style="color:var(--blue-dark);"><?= h($cart['stop_name']) ?></strong>
                    <span class="subtle" style="text-transform:capitalize;"> &middot; <?= h($cart['restaurant_name']) ?></span>
                  </div>
                  <a href="index.php" style="font-size:12px;font-weight:700;color:var(--orange);white-space:nowrap;">Change Stop</a>
                </div>
              </div>

              <div id="sameStopWarning" class="info-box orange" style="display:none;flex-direction:column;align-items:flex-start;gap:8px;">
                <div style="display:flex;gap:8px;align-items:flex-start;">
                  <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                  <span id="sameStopWarningText"></span>
                </div>
                <div id="suggestedStopsRow" style="display:flex;flex-wrap:wrap;gap:6px;"></div>
              </div>

              <div class="form-grid">
                <div class="form-row">
                  <label for="bus_name">
                    <svg class="ico ico-sm" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="14" rx="3"/><path d="M3 10h18M7 18v2M17 18v2"/></svg>
                    Bus Name *
                  </label>
                  <input type="text" id="bus_name" name="bus_name" required placeholder="Mazhandu / Power Tools" value="<?= h($_POST['bus_name'] ?? '') ?>">
                </div>
                <div class="form-row">
                  <label for="seat_number">
                    <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M7 18v3M17 18v3M5 10V6a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v4"/><rect x="4" y="10" width="16" height="8" rx="2"/></svg>
                    Seat Number *
                  </label>
                  <input type="text" id="seat_number" name="seat_number" required placeholder="e.g. 14 or 12A" style="text-transform:uppercase;font-weight:700;letter-spacing:0.05em;" value="<?= h($_POST['seat_number'] ?? '') ?>">
                </div>
              </div>

              <div class="form-row">
                <label for="departure_time">
                  <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                  Departure Time *
                </label>
                <input type="datetime-local" id="departure_time" name="departure_time" required value="<?= h($_POST['departure_time'] ?? $defaultDeparture) ?>" onchange="refreshEta()">
              </div>

              <div class="info-box" style="justify-content:space-between;flex-wrap:wrap;gap:6px;">
                <div>
                  <div style="font-weight:700;display:inline-flex;align-items:center;gap:5px;">
                    <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                    Est. Arrival at <?= h($cart['stop_name']) ?>
                  </div>
                  <div class="subtle" id="etaMetaText">Calculating distance &amp; bus speed...</div>
                </div>
                <strong id="etaPreviewText" style="font-size:16px;color:var(--blue-dark);">...</strong>
              </div>

              <div id="etaClosedBanner" class="error-box" style="display:none;margin-bottom:14px;"></div>

              <div class="form-row">
                <label for="special_instructions">
                  <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                  Note (optional)
                </label>
                <input type="text" id="special_instructions" name="special_instructions" placeholder="No chili, extra sauce..." value="<?= h($_POST['special_instructions'] ?? '') ?>">
              </div>

              <div class="payment-options">
                <label class="pay-option whatsapp selected" id="optWhatsapp" onclick="selectCheckout('whatsapp')">
                  <input type="radio" name="checkout_type" value="whatsapp" checked>
                  <div class="pay-title">
                    <svg class="ico" style="color:var(--green);" viewBox="0 0 24 24"><path d="M21 11.5a8.4 8.4 0 0 1-12.5 7.4L3 20l1.2-5.2A8.5 8.5 0 1 1 21 11.5z"/></svg>
                    WhatsApp
                  </div>
                  <div class="pay-sub"><?= h(WHATSAPP_ORDER_NUMBER) ?></div>
                </label>

                <label class="pay-option" id="optMomo" style="opacity:0.78;cursor:pointer;" onclick="event.preventDefault(); showMomoComingSoon();">
                  <input type="radio" name="checkout_type" value="mobile_money" disabled>
                  <span style="position:absolute;top:8px;right:8px;background:var(--orange);color:#fff;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;padding:2px 7px;border-radius:999px;">Coming Soon</span>
                  <div class="pay-title">
                    <svg class="ico" style="color:var(--orange);" viewBox="0 0 24 24"><rect x="6" y="2" width="12" height="20" rx="2"/><path d="M12 18h.01"/></svg>
                    Mobile Money
                  </div>
                  <div class="pay-sub">Instant MTN / Airtel &middot; Coming Soon</div>
                </label>
              </div>

              <div id="momoComingSoonNotice" class="info-box orange" style="display:none;margin-bottom:14px;">
                <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <span><strong>Mobile Money is coming soon!</strong> For now, please use <strong>WhatsApp</strong> to place your order and pay through our agent.</span>
              </div>

              <div id="gpsRequiredError" class="error-box" style="display:none;margin-bottom:12px;">
                Please tap <strong>"Tap to Detect My Location (GPS)"</strong> above before placing your order.
              </div>

              <button type="submit" id="placeOrderBtn" class="btn" style="width:100%;font-size:15px;" data-default-label="Place Order · K<?= number_format((float) $cart['grand_total'], 2) ?>">
                <svg class="ico" viewBox="0 0 24 24"><path d="M20 6L9 17l-5-5"/></svg>
                <span id="placeOrderBtnText">Place Order &middot; K<?= number_format((float) $cart['grand_total'], 2) ?></span>
              </button>
            </form>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
  </main>

  <script>
    const destStopId = <?= json_encode($cart['stop_id'] ?? '') ?>;
    const prepMinutes = <?= (int) $restaurantPrepMin ?>;
    const allStopsData = <?= json_encode(array_values($allStops)) ?>;
    const corridorPlacesData = <?= json_encode(corridor_known_places()) ?>;
    const BUS_SPEED_KMH = 90;

    function haversineKm(lat1, lng1, lat2, lng2) {
      const toRad = (d) => d * Math.PI / 180;
      const dLat = toRad(lat2 - lat1), dLng = toRad(lng2 - lng1);
      const a = Math.sin(dLat / 2) ** 2 + Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.sin(dLng / 2) ** 2;
      return 6371 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
    }

    function renderEtaUi(data) {
      const out = document.getElementById('etaPreviewText');
      const meta = document.getElementById('etaMetaText');
      const warnBox = document.getElementById('sameStopWarning');
      const warnTxt = document.getElementById('sameStopWarningText');
      const sugRow = document.getElementById('suggestedStopsRow');

      if (out) out.textContent = data.eta_display;
      if (meta) {
        const hrs = Math.floor(data.travel_minutes / 60);
        const mins = data.travel_minutes % 60;
        const durStr = hrs > 0 ? `${hrs}h ${mins}m` : `${mins} min`;
        const srcLabel = data.source === 'google_maps' ? 'Google Maps' : `${data.speed_limit_kmh} km/h bus avg`;
        meta.textContent = `${data.origin_label} → ${data.dest_stop_name} · ${data.distance_km} km (${durStr}, ${srcLabel})`;
      }

      const locCard = document.getElementById('gpsLocationCard');
      const placeEl = document.getElementById('gpsActualPlace');
      const nextBadge = document.getElementById('gpsNextStopBadge');
      if (locCard && placeEl && nextBadge) {
        if (data.current_place) {
          placeEl.textContent = data.current_place;
          if (data.next_stop_name) {
            const kmTxt = data.next_stop_km !== null && data.next_stop_km !== undefined ? ` (${data.next_stop_km} km)` : '';
            nextBadge.textContent = `Next stop: ${data.next_stop_name}${kmTxt}`;
            nextBadge.style.display = 'inline-block';
          } else {
            nextBadge.style.display = 'none';
          }
          locCard.style.display = 'block';
        } else {
          locCard.style.display = 'none';
        }
      }

      const closedBanner = document.getElementById('etaClosedBanner');
      const submitBtn = document.getElementById('placeOrderBtn');
      const submitTxt = document.getElementById('placeOrderBtnText');
      if (closedBanner && submitBtn && submitTxt) {
        if (data.outside_hours) {
          closedBanner.textContent = data.closed_message || 'Restaurants are closed. Orders can only be placed for ETAs between 05:00 and 18:00.';
          closedBanner.style.display = 'block';
          submitBtn.disabled = true;
          submitBtn.style.opacity = '0.5';
          submitBtn.style.cursor = 'not-allowed';
          submitTxt.textContent = 'Restaurants Closed (05:00 – 18:00 ETA)';
        } else {
          closedBanner.style.display = 'none';
          submitBtn.disabled = false;
          submitBtn.style.opacity = '';
          submitBtn.style.cursor = '';
          submitTxt.textContent = submitBtn.getAttribute('data-default-label') || 'Place Order';
        }
      }

      if (warnBox && warnTxt && sugRow) {
        if (data.too_close && data.warning) {
          warnTxt.textContent = data.warning;
          sugRow.innerHTML = '';
          (data.suggested_stops || []).forEach((s) => {
            const a = document.createElement('a');
            a.href = 'index.php?stop_id=' + encodeURIComponent(s.id);
            a.className = 'chip';
            a.style.padding = '5px 10px';
            a.style.fontSize = '12px';
            a.textContent = 'Order at ' + s.name + ' â†’';
            sugRow.appendChild(a);
          });
          warnBox.style.display = 'flex';
        } else {
          warnBox.style.display = 'none';
        }
      }
    }

    let etaRequestSeq = 0;
    let etaAbortController = null;

    function formatEtaParts(eta) {
      const hhmm = String(eta.getHours()).padStart(2, '0') + ':' + String(eta.getMinutes()).padStart(2, '0');
      const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
      return {
        hhmm,
        etaMins: eta.getHours() * 60 + eta.getMinutes(),
        etaDisplay: `${hhmm}, ${String(eta.getDate()).padStart(2, '0')} ${months[eta.getMonth()]}`,
      };
    }

    function computeLocalStopEta() {
      const dest = allStopsData.find((s) => String(s.id).toLowerCase() === String(destStopId).toLowerCase());
      const originId = document.getElementById('origin_stop_id')?.value || '';
      const orig = allStopsData.find((s) => String(s.id).toLowerCase() === String(originId).toLowerCase());
      if (!dest || !orig) return;

      const depVal = document.getElementById('departure_time')?.value;
      const baseDate = depVal ? new Date(depVal) : new Date();
      let distKm = 0;
      const sameStop = String(orig.id).toLowerCase() === String(dest.id).toLowerCase();
      if (!sameStop) {
        const hasOrigKm = orig.corridor_km !== null && orig.corridor_km !== undefined && orig.corridor_km !== '';
        const hasDestKm = dest.corridor_km !== null && dest.corridor_km !== undefined && dest.corridor_km !== '';
        if (hasOrigKm && hasDestKm) {
          distKm = Math.round(Math.abs(Number(dest.corridor_km) - Number(orig.corridor_km)) * 10) / 10;
        } else {
          distKm = Math.round(haversineKm(Number(orig.latitude), Number(orig.longitude), Number(dest.latitude), Number(dest.longitude)) * 1.18 * 10) / 10;
        }
      }
      const travelMinutes = Math.round((distKm / BUS_SPEED_KMH) * 60);
      const eta = new Date(baseDate.getTime() + travelMinutes * 60000);
      const { hhmm, etaMins, etaDisplay } = formatEtaParts(eta);
      const outsideHours = etaMins < 300 || etaMins > 1080; // 05:00 to 18:00
      const tooClose = sameStop || travelMinutes < prepMinutes;
      renderEtaUi({
        origin_label: orig.name,
        dest_stop_name: dest.name,
        distance_km: distKm,
        speed_limit_kmh: BUS_SPEED_KMH,
        travel_minutes: travelMinutes,
        eta_display: etaDisplay,
        source: 'distance_table',
        too_close: tooClose,
        outside_hours: outsideHours,
        closed_message: outsideHours ? `Restaurants are closed for an estimated arrival of ${hhmm}. Orders can only be placed for ETAs between 05:00 and 18:00.` : null,
        warning: tooClose ? `You selected ${dest.name} — due to kitchen prep time (~${prepMinutes} min), choose a restaurant at an upcoming stop ahead or a location within your area.` : null,
        suggested_stops: allStopsData.filter((s) => String(s.id).toLowerCase() !== String(dest.id).toLowerCase()).slice(0, 5),
      });
    }

    function computeLocalGpsEta(lat, lng) {
      const dest = allStopsData.find((s) => String(s.id).toLowerCase() === String(destStopId).toLowerCase());
      if (!dest) return;

      let nearest = null;
      let bestDist = Infinity;
      allStopsData.forEach((s) => {
        const d = haversineKm(lat, lng, Number(s.latitude), Number(s.longitude));
        if (d < bestDist) {
          bestDist = d;
          nearest = s;
        }
      });

      // Match actual town along Livingstone <-> Kafue <-> Lusaka corridor instantly
      let nearestTown = null;
      let bestTownDist = Infinity;
      corridorPlacesData.forEach((p) => {
        const d = haversineKm(lat, lng, Number(p.lat), Number(p.lng));
        if (d < bestTownDist) {
          bestTownDist = d;
          nearestTown = p;
        }
      });
      const currentPlace = (nearestTown && bestTownDist <= 45)
        ? (bestTownDist <= 12 ? nearestTown.name : `Near ${nearestTown.name}`)
        : (nearest ? `Near ${nearest.name}` : 'Current GPS Location');

      // Find next bus stop ahead toward destination
      const straightKm = haversineKm(lat, lng, Number(dest.latitude), Number(dest.longitude));
      let nextStop = null;
      let bestNextDist = Infinity;
      allStopsData.forEach((s) => {
        const dUserToStop = haversineKm(lat, lng, Number(s.latitude), Number(s.longitude));
        const dStopToDest = haversineKm(Number(s.latitude), Number(s.longitude), Number(dest.latitude), Number(dest.longitude));
        const isDest = String(s.id).toLowerCase() === String(dest.id).toLowerCase();
        if ((isDest || dStopToDest < straightKm) && dUserToStop >= 3.0) {
          if (dUserToStop < bestNextDist) {
            bestNextDist = dUserToStop;
            nextStop = s;
          }
        }
      });
      if (!nextStop) {
        nextStop = nearest;
        bestNextDist = bestDist;
      }

      const originSel = document.getElementById('origin_stop_id');
      if (originSel && nearest) {
        originSel.value = nearest.id;
      }

      const distKm = Math.round(straightKm * 1.18 * 10) / 10;
      const travelMinutes = Math.round((distKm / BUS_SPEED_KMH) * 60);
      const eta = new Date(Date.now() + travelMinutes * 60000);
      const { hhmm, etaMins, etaDisplay } = formatEtaParts(eta);
      const outsideHours = etaMins < 300 || etaMins > 1080;
      const sameStop = distKm <= 12.0 || (nearest && String(nearest.id).toLowerCase() === String(dest.id).toLowerCase() && bestDist <= 15.0);
      const tooClose = sameStop || travelMinutes < prepMinutes;
      renderEtaUi({
        origin_label: currentPlace,
        current_place: currentPlace,
        next_stop_name: nextStop ? nextStop.name : null,
        next_stop_km: nextStop ? Math.round(bestNextDist * 1.18 * 10) / 10 : null,
        dest_stop_name: dest.name,
        distance_km: distKm,
        speed_limit_kmh: BUS_SPEED_KMH,
        travel_minutes: travelMinutes,
        eta_display: etaDisplay,
        source: 'gps',
        too_close: tooClose,
        outside_hours: outsideHours,
        closed_message: outsideHours ? `Restaurants are closed for an estimated arrival of ${hhmm}. Orders can only be placed for ETAs between 05:00 and 18:00.` : null,
        warning: tooClose ? `You are at or very close to ${dest.name} — due to kitchen prep time (~${prepMinutes} min), choose a restaurant at an upcoming stop ahead or a location within your area.` : null,
        suggested_stops: allStopsData.filter((s) => String(s.id).toLowerCase() !== String(dest.id).toLowerCase()).slice(0, 5),
      });
    }

    function showMomoComingSoon() {
      const notice = document.getElementById('momoComingSoonNotice');
      if (notice) notice.style.display = 'flex';
      selectCheckout('whatsapp');
    }

    function selectCheckout(type) {
      if (type === 'mobile_money') {
        showMomoComingSoon();
        return;
      }
      document.getElementById('optWhatsapp')?.classList.add('selected');
      document.getElementById('optMomo')?.classList.remove('selected');
      const r = document.querySelector('input[name="checkout_type"][value="whatsapp"]');
      if (r) r.checked = true;
    }

    function setGpsButtonState(state, label) {
      const btn = document.getElementById('gpsBtn');
      const lbl = document.getElementById('gpsBtnLabel');
      if (lbl) lbl.textContent = label;
      if (!btn) return;
      if (state === 'active') {
        btn.style.background = 'var(--green-soft)';
        btn.style.color = 'var(--green)';
        btn.style.borderColor = 'var(--green)';
      } else {
        btn.style.background = 'var(--blue-soft)';
        btn.style.color = 'var(--blue)';
        btn.style.borderColor = 'rgba(37,99,235,0.28)';
      }
    }

    function setGpsStatus(msg, tone = 'muted') {
      const note = document.getElementById('gpsStatusNote');
      if (!note) return;
      if (!msg) {
        note.style.display = 'none';
        note.textContent = '';
        return;
      }
      note.style.display = 'block';
      note.textContent = msg;
      note.style.color = tone === 'green' ? 'var(--green)' : (tone === 'warn' ? '#B45309' : 'var(--muted)');
      note.style.fontWeight = tone === 'muted' ? '500' : '600';
    }

    function markLocationConfirmed() {
      const locFlag = document.getElementById('location_confirmed');
      if (locFlag) locFlag.value = '1';
      const errBox = document.getElementById('gpsRequiredError');
      if (errBox) errBox.style.display = 'none';
    }

    function setManualStopVisible(visible) {
      const wrap = document.getElementById('manualStopWrap');
      if (wrap) wrap.style.display = visible ? 'block' : 'none';
      if (visible) {
        markLocationConfirmed();
        const locCard = document.getElementById('gpsLocationCard');
        if (locCard) locCard.style.display = 'none';
      }
    }

    function clearGpsAndEstimate() {
      const lat = document.getElementById('traveler_lat');
      const lng = document.getElementById('traveler_lng');
      if (lat) lat.value = '';
      if (lng) lng.value = '';
      setManualStopVisible(true);
      setGpsButtonState('idle', 'Use My Current Location (GPS)');
      setGpsStatus('Using manual stop selection. Tap GPS above anytime to switch back.', 'muted');
      refreshEta();
    }

    function useLiveLocation(isAuto = false) {
      if (!navigator.geolocation) {
        setManualStopVisible(true);
        setGpsButtonState('idle', 'Use My Current Location (GPS)');
        setGpsStatus('GPS is not supported on this browser — choose your current stop below.', 'warn');
        refreshEta();
        return;
      }
      if (!window.isSecureContext && location.hostname !== 'localhost' && location.hostname !== '127.0.0.1') {
        setManualStopVisible(true);
        setGpsButtonState('idle', 'Use My Current Location (GPS)');
        setGpsStatus('GPS requires HTTPS — choose your current stop below.', 'warn');
        refreshEta();
        return;
      }
      setManualStopVisible(false);
      setGpsButtonState('idle', 'Finding your GPS location...');
      setGpsStatus('Requesting GPS permission and location...', 'muted');

      const onSuccess = (pos) => {
        const lat = pos.coords.latitude;
        const lng = pos.coords.longitude;
        document.getElementById('traveler_lat').value = lat.toFixed(6);
        document.getElementById('traveler_lng').value = lng.toFixed(6);
        markLocationConfirmed();
        setManualStopVisible(false);
        setGpsButtonState('active', 'Live GPS Active (Tap to Refresh)');
        setGpsStatus('Tracking your live GPS location.', 'green');
        computeLocalGpsEta(lat, lng);
        refreshEta();
      };

      const onFinalError = (err) => {
        setManualStopVisible(true);
        setGpsButtonState('idle', 'Try GPS Location Again');
        if (err && err.code === 1) {
          setGpsStatus('GPS permission was denied — select your current stop below, or allow location and tap GPS again.', 'warn');
        } else if (err && err.code === 3) {
          setGpsStatus('GPS could not get a fix in time — select your current stop below, or tap GPS to retry.', 'warn');
        } else {
          setGpsStatus('GPS could not detect your location — select your current stop below.', 'warn');
        }
        refreshEta();
      };

      navigator.geolocation.getCurrentPosition(
        onSuccess,
        (err) => {
          if (err && err.code === 1) {
            onFinalError(err);
            return;
          }
          // Fallback to network/coarse location when high-accuracy GPS times out or is unavailable
          navigator.geolocation.getCurrentPosition(
            onSuccess,
            onFinalError,
            { enableHighAccuracy: false, timeout: 15000, maximumAge: 120000 }
          );
        },
        { enableHighAccuracy: true, timeout: 8000, maximumAge: 30000 }
      );
    }

    async function refreshEta() {
      if (!destStopId) return;
      const reqId = ++etaRequestSeq;
      if (etaAbortController) {
        try { etaAbortController.abort(); } catch (e) {}
      }
      etaAbortController = typeof AbortController !== 'undefined' ? new AbortController() : null;

      const lat = document.getElementById('traveler_lat')?.value || '';
      const lng = document.getElementById('traveler_lng')?.value || '';

      // Instant local calculation (zero lag for both stop-to-stop and GPS)
      if (lat && lng) {
        computeLocalGpsEta(Number(lat), Number(lng));
      } else {
        computeLocalStopEta();
      }

      const originStopId = document.getElementById('origin_stop_id')?.value || '';
      const dep = document.getElementById('departure_time')?.value || '';
      const params = new URLSearchParams({
        dest_stop_id: destStopId,
        prep_minutes: String(prepMinutes),
      });
      if (lat && lng) {
        params.set('lat', lat);
        params.set('lng', lng);
      } else if (originStopId) {
        params.set('origin_stop_id', originStopId);
        if (dep) params.set('departure', dep);
      }

      try {
        const res = await fetch('api/eta_estimate.php?' + params.toString(), {
          cache: 'no-store',
          signal: etaAbortController ? etaAbortController.signal : undefined,
        });
        const data = await res.json();
        if (reqId !== etaRequestSeq) return;
        if (data.success) {
          if (lat && lng && data.nearest_stop_id) {
            const originSel = document.getElementById('origin_stop_id');
            if (originSel) originSel.value = data.nearest_stop_id;
          }
          renderEtaUi(data);
        }
      } catch (e) {}
    }

    async function updateQty(cartKey, newQty) {
      const res = await fetch('api/cart.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'update', cart_key: cartKey, menu_item_id: cartKey, qty: newQty })
      });
      try {
        const data = await res.json();
        if (!data.success && data.error) {
          alert(data.error);
          return;
        }
      } catch (e) {}
      window.location.reload();
    }

    document.getElementById('checkoutForm')?.addEventListener('submit', (e) => {
      const lat = document.getElementById('traveler_lat')?.value || '';
      const lng = document.getElementById('traveler_lng')?.value || '';
      const confirmed = document.getElementById('location_confirmed')?.value === '1';
      if ((!lat || !lng) && !confirmed) {
        e.preventDefault();
        const errBox = document.getElementById('gpsRequiredError');
        if (errBox) errBox.style.display = 'block';
        setGpsStatus('Location required: please tap "Tap to Detect My Location (GPS)" before placing your order.', 'warn');
        const gpsBtn = document.getElementById('gpsBtn');
        if (gpsBtn) {
          gpsBtn.style.borderColor = '#DC2626';
          gpsBtn.style.background = '#FEF2F2';
          gpsBtn.style.color = '#B91C1C';
          gpsBtn.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
      }
    });

    refreshEta();
  </script>
</body>
</html>
