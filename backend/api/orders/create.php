<?php
/**
 * Place an order: traveler picks a stop + restaurant + items + the bus's
 * departure time from Livingstone, then payment is initiated through
 * whichever direct provider handles the chosen method (see
 * backend/modules/payment/PaymentGateway.php).
 *
 * Arrival time is computed here, not supplied by the client — see
 * EtaCalculator (offline distance-table based) in backend/modules/eta/.
 * Pickup/delivery fee is computed from the restaurant's station_location —
 * see FeeCalculator in backend/modules/pricing/.
 *
 * POST /api/orders
 * body: {
 *   restaurant_id, stop_id, bus_name, customer_time_track (ISO8601 departure time),
 *   items: [{ menu_item_id, quantity }],
 *   payment_method: "mtn_momo" | "airtel_money" | "card",
 *   payment_phone?, traveler_lat?, traveler_lng?, special_instructions?
 * }
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/response.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/integrations.php';
require_once __DIR__ . '/../../includes/agent_dispatch.php';
require_once __DIR__ . '/../../modules/eta/EtaCalculator.php';
require_once __DIR__ . '/../../modules/pricing/FeeCalculator.php';
require_once __DIR__ . '/../../modules/payment/PaymentGateway.php';

$claims = require_auth('traveler');
$in = body_input();

$restaurantId = $in['restaurant_id'] ?? null;
$stopId       = $in['stop_id'] ?? null;
$busCompany   = trim($in['bus_name'] ?? '');
$seatNumber   = strtoupper(trim((string) ($in['seat_number'] ?? '')));
$busName      = ($busCompany !== '' && $seatNumber !== '' && stripos($busCompany, 'seat') === false)
    ? "{$busCompany} (Seat {$seatNumber})"
    : $busCompany;
$departureRaw = $in['customer_time_track'] ?? null;
$items        = $in['items'] ?? [];
$method       = $in['payment_method'] ?? null;
$paymentPhone = $in['payment_phone'] ?? null;

if (!$restaurantId || !$stopId || !$busName || !$departureRaw || !$items || !in_array($method, ['mtn_momo', 'airtel_money', 'card', 'test_payment'])) {
    json_error('restaurant_id, stop_id, bus_name, customer_time_track, items[], and a valid payment_method are required');
}
if (!in_array($method, ['card', 'test_payment']) && !$paymentPhone) {
    json_error('payment_phone is required for Mobile Money — the PIN prompt is sent to this number');
}

try {
    $departureTime = new DateTimeImmutable($departureRaw);
} catch (Exception $e) {
    json_error('customer_time_track must be a valid date/time');
}

$pdo = get_db();
$pdo->beginTransaction();

try {
    // Restaurant's station_location decides pickup vs delivery fee.
    $restStmt = $pdo->prepare('SELECT station_location FROM restaurants WHERE id = ?');
    $restStmt->execute([$restaurantId]);
    $restaurant = $restStmt->fetch();
    if (!$restaurant) throw new Exception('Restaurant not found');
    $fee = FeeCalculator::calculate((int) $restaurant['station_location']);

    // Distance from Livingstone (offline route_distances table — no
    // internet mapping service involved) drives the ETA calculation.
    $distStmt = $pdo->prepare('SELECT distance_km FROM route_distances WHERE stop_id = ?');
    $distStmt->execute([$stopId]);
    $distanceKm = $distStmt->fetchColumn();
    if ($distanceKm === false) {
        throw new Exception('No distance on file for this stop yet — ask an admin to add it in route_distances');
    }
    $estimatedArrival = EtaCalculator::estimateArrival($departureTime, (float) $distanceKm);
    $etaLocal = DateTimeImmutable::createFromInterface($estimatedArrival)->setTimezone(new DateTimeZone('Africa/Lusaka'));
    $etaMins = ((int) $etaLocal->format('H')) * 60 + (int) $etaLocal->format('i');
    if ($etaMins < 300 || $etaMins > 1080) {
        throw new Exception('Restaurants are closed for an estimated arrival of ' . $etaLocal->format('H:i') . '. Orders can only be placed for ETAs between 05:00 and 18:00.');
    }

    // Snapshot menu item prices at order time
    $subtotal = 0;
    $lineItems = [];
    $summaryParts = [];
    $pricedItems = [];
    foreach ($items as $item) {
        $stmt = $pdo->prepare('SELECT id, name, price, category FROM menu_items WHERE id = ? AND restaurant_id = ? AND is_available = true');
        $stmt->execute([$item['menu_item_id'], $restaurantId]);
        $menuItem = $stmt->fetch();
        if (!$menuItem) {
            throw new Exception('One or more menu items are unavailable');
        }
        $qty = max(1, (int) ($item['quantity'] ?? 1));
        $lineTotal = $menuItem['price'] * $qty;
        $subtotal += $lineTotal;
        $lineItems[] = [$menuItem['id'], $menuItem['name'], $menuItem['price'], $qty, $lineTotal];
        $summaryParts[] = "{$qty} x {$menuItem['name']}";
        $pricedItems[] = ['price' => $menuItem['price'], 'qty' => $qty, 'category' => $menuItem['category'] ?? 'food'];
    }
    $fees = FeeCalculator::breakdown($pricedItems);
    if ($fees['food_count'] > FeeCalculator::MAX_FOOD_ITEMS) {
        throw new Exception('Maximum ' . FeeCalculator::MAX_FOOD_ITEMS . ' food items per order.');
    }
    $orderSummary = implode(', ', $summaryParts);
    $fee['amount'] = $fees['delivery_fee'];
    $grandTotal = $fees['grand_total'];
    $commission = round($subtotal * (PLATFORM_COMMISSION_PERCENT / 100), 2);

    $orderStmt = $pdo->prepare(
        'INSERT INTO orders (traveler_id, restaurant_id, stop_id, status, traveler_lat, traveler_lng,
            bus_name, order_summary, customer_time_track, estimated_arrival, eta_source,
            subtotal, fee_type, fee_amount, total_amount, commission_amount, special_instructions)
         VALUES (?, ?, ?, \'placed\', ?, ?, ?, ?, ?, ?, \'distance_table\', ?, ?, ?, ?, ?, ?) RETURNING id'
    );
    $orderStmt->execute([
        $claims['sub'], $restaurantId, $stopId,
        $in['traveler_lat'] ?? null, $in['traveler_lng'] ?? null,
        $busName, $orderSummary, $departureTime->format(DateTimeInterface::ATOM), $estimatedArrival->format(DateTimeInterface::ATOM),
        $subtotal, $fee['type'], $fee['amount'], $grandTotal, $commission, $in['special_instructions'] ?? null,
    ]);
    $orderId = $orderStmt->fetchColumn();

    $itemStmt = $pdo->prepare(
        'INSERT INTO order_items (order_id, menu_item_id, item_name, unit_price, quantity, line_total)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    foreach ($lineItems as $li) {
        $itemStmt->execute([$orderId, ...$li]);
    }

    $historyStmt = $pdo->prepare(
        'INSERT INTO order_status_history (order_id, status, changed_by, note) VALUES (?, \'placed\', ?, \'Order placed by traveler\')'
    );
    $historyStmt->execute([$orderId, $claims['sub']]);

    // Initiate the charge through whichever direct provider handles this
    // method — see PaymentGateway. $paymentPhone is what the real PIN
    // prompt gets sent to. Funds are held in escrow until picked_up.
    $txRef = 'busnstay-' . $orderId;
    $provider = PaymentGateway::forMethod($method);
    $charge = $provider->initiateCharge($txRef, $grandTotal, (string) ($paymentPhone ?? ''));

    $initialStatus = (($charge['status'] ?? '') === 'successful') ? 'held_escrow' : 'pending';

    $payStmt = $pdo->prepare(
        'INSERT INTO payments (order_id, method, status, amount, provider_reference, payload_raw)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $payStmt->execute([$orderId, $method, $initialStatus, $grandTotal, $txRef, json_encode(['payment_phone' => $paymentPhone, 'charge' => $charge])]);

    if ($initialStatus === 'held_escrow') {
        $pdo->prepare("UPDATE orders SET status = 'confirmed', updated_at = now() WHERE id = ?")->execute([$orderId]);
        $pdo->prepare("INSERT INTO order_status_history (order_id, status, note) VALUES (?, 'confirmed', 'Payment confirmed immediately')")->execute([$orderId]);
    }

    $pdo->commit();

    if ($seatNumber !== '') {
        try {
            $pdo->prepare('UPDATE orders SET seat_number = ? WHERE id = ?')
                ->execute([$seatNumber, $orderId]);
        } catch (Throwable $e) {
            // Migration 018 not yet applied; bus_name already includes the seat number.
        }
    }

    try {
        $pdo->prepare('UPDATE orders SET platform_fee = ?, bag_fee = ?, bag_count = ? WHERE id = ?')
            ->execute([$fees['platform_fee'], $fees['bag_fee'], $fees['bag_count'], $orderId]);
    } catch (Throwable $e) {
        // Migration 016 not yet applied; total_amount already includes all fees.
    }

    if ($initialStatus === 'held_escrow') {
        try {
            assign_stop_agent_to_orders($pdo, [(string) $orderId], true);
        } catch (Throwable $e) {
            error_log('[AGENT DISPATCH CREATE] ' . $e->getMessage());
        }
    }

    json_success([
        'order_id' => $orderId,
        'subtotal' => $subtotal,
        'fee_type' => $fee['type'],
        'fee_amount' => $fee['amount'],
        'platform_fee' => $fees['platform_fee'],
        'bag_count' => $fees['bag_count'],
        'bag_fee' => $fees['bag_fee'],
        'grand_total' => $grandTotal,
        'estimated_arrival' => $estimatedArrival->format(DateTimeInterface::ATOM),
        'payment' => $charge,
    ], 'Order placed — complete payment to confirm');
} catch (Exception $e) {
    $pdo->rollBack();
    json_error('Could not place order: ' . $e->getMessage(), 400);
}
