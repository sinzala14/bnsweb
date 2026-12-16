<?php
/**
 * Admin Console â€” Manual Payment Approval (Gateway Bypass while Broadpay is pending).
 *
 * Reached either:
 *   1. Via the WhatsApp Quick Link: /approve_order.php?order_id=<ORDER_UUID>
 *   2. Directly from the Admin sidebar ("Approve Payments") using Order Ref / Order ID / Approval Code.
 *
 * Security: The Approval Code is strictly hidden from customers and shown ONLY
 * inside this authenticated Admin Portal. Entering the order's Approval Code
 * confirms payment was received in admin's account, bypasses the payment gateway
 * (marks payment as held_escrow + order as confirmed), and releases the order
 * straight to the restaurant's live incoming queue.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();

$pdo = admin_db();
$orderIdParam = trim($_REQUEST['order_id'] ?? '');
$lookupInput  = trim($_REQUEST['q'] ?? $_REQUEST['code'] ?? '');
$flashSuccess = '';
$flashError   = '';

// Handle Approve / Reject POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action         = $_POST['action'] ?? '';
    $orderId        = trim($_POST['order_id'] ?? '');
    $enteredCode    = strtoupper(trim($_POST['confirm_approval_code'] ?? ''));
    $paymentRef     = trim($_POST['payment_reference'] ?? '');
    $orderIdParam   = $orderId;

    if ($orderId && in_array($action, ['approve', 'reject'], true)) {
        $pdo->beginTransaction();
        try {
            $check = $pdo->prepare('SELECT id, status, approval_code, total_amount FROM orders WHERE id = ? FOR UPDATE');
            $check->execute([$orderId]);
            $target = $check->fetch();

            if (!$target) {
                throw new Exception('Order not found.');
            }
            if ($target['status'] !== 'placed') {
                throw new Exception('This order is already in "' . $target['status'] . '" status.');
            }

            if ($action === 'approve') {
                $expectedCode = strtoupper((string) ($target['approval_code'] ?? ''));
                if ($expectedCode !== '' && !hash_equals($expectedCode, $enteredCode)) {
                    throw new Exception('Invalid Approval Code. Enter the exact Approval Code shown for this order to confirm payment and send it to the restaurant.');
                }

                $pdo->prepare(
                    "UPDATE orders
                     SET status = 'confirmed',
                         approved_by = ?,
                         approved_at = now(),
                         payment_reference = ?,
                         updated_at = now()
                     WHERE id = ?"
                )->execute([$_SESSION['admin_id'], $paymentRef ?: 'Manual Admin Approval (Gateway Bypass)', $orderId]);

                $pdo->prepare(
                    "UPDATE payments
                     SET status = 'held_escrow',
                         provider_reference = COALESCE(NULLIF(?, ''), provider_reference),
                         updated_at = now()
                     WHERE order_id = ?"
                )->execute([$paymentRef, $orderId]);

                $note = 'Payment verified by admin (Code: ' . ($expectedCode ?: 'N/A') . ') â€” payment gateway bypassed, order sent to restaurant';
                if ($paymentRef !== '') {
                    $note .= ' â€” Ref: ' . $paymentRef;
                }
                $pdo->prepare(
                    "INSERT INTO order_status_history (order_id, status, changed_by, note)
                     VALUES (?, 'confirmed', ?, ?)"
                )->execute([$orderId, $_SESSION['admin_id'], $note]);

                $pdo->commit();
                $flashSuccess = 'Order #' . strtoupper(substr($orderId, 0, 8)) . ' APPROVED! Payment gateway bypassed and order has been sent straight to the restaurant.';
            } else {
                $pdo->prepare(
                    "UPDATE orders
                     SET status = 'cancelled',
                         approved_by = ?,
                         approved_at = now(),
                         payment_reference = ?,
                         updated_at = now()
                     WHERE id = ?"
                )->execute([$_SESSION['admin_id'], $paymentRef ?: 'Cancelled by admin', $orderId]);

                $pdo->prepare(
                    "UPDATE payments SET status = 'failed', updated_at = now() WHERE order_id = ?"
                )->execute([$orderId]);

                $pdo->prepare(
                    "INSERT INTO order_status_history (order_id, status, changed_by, note)
                     VALUES (?, 'cancelled', ?, ?)"
                )->execute([
                    $orderId,
                    $_SESSION['admin_id'],
                    'Order cancelled by admin (payment not received)' . ($paymentRef ? ' â€” ' . $paymentRef : ''),
                ]);

                $pdo->commit();
                $flashSuccess = 'Order #' . strtoupper(substr($orderId, 0, 8)) . ' has been cancelled.';
            }
        } catch (Exception $e) {
            $pdo->rollBack();
            $flashError = $e->getMessage();
        }
    }
}

// Look up the target order by order_id (from WhatsApp Quick Link) or search query (Order Ref / Approval Code)
$selectedOrder = null;
$selectedItems = [];
$baseSelect =
    "SELECT o.*, r.name AS restaurant_name, s.name AS stop_name,
            u.full_name AS traveler_name, u.phone AS traveler_phone, u.email AS traveler_email,
            p.method AS payment_method, p.status AS payment_status, p.payload_raw,
            adm.full_name AS approved_by_name
     FROM orders o
     JOIN restaurants r ON r.id = o.restaurant_id
     JOIN stops s ON s.id = o.stop_id
     JOIN users u ON u.id = o.traveler_id
     LEFT JOIN payments p ON p.order_id = o.id
     LEFT JOIN users adm ON adm.id = o.approved_by ";

if ($orderIdParam !== '' && preg_match('/^[0-9a-f-]{36}$/i', $orderIdParam)) {
    $stmt = $pdo->prepare($baseSelect . 'WHERE o.id = ? LIMIT 1');
    $stmt->execute([$orderIdParam]);
    $selectedOrder = $stmt->fetch();
} elseif ($lookupInput !== '') {
    $clean = ltrim($lookupInput, '#');
    if (preg_match('/^[0-9a-f-]{36}$/i', $clean)) {
        $stmt = $pdo->prepare($baseSelect . 'WHERE o.id = ? LIMIT 1');
        $stmt->execute([$clean]);
    } else {
        $stmt = $pdo->prepare(
            $baseSelect . 'WHERE UPPER(o.approval_code) = UPPER(?) OR UPPER(LEFT(o.id::text, 8)) = UPPER(?) ORDER BY o.created_at DESC LIMIT 1'
        );
        $stmt->execute([$clean, $clean]);
    }
    $selectedOrder = $stmt->fetch();
}

if ($selectedOrder) {
    $iStmt = $pdo->prepare('SELECT item_name, unit_price, quantity, line_total FROM order_items WHERE order_id = ?');
    $iStmt->execute([$selectedOrder['id']]);
    $selectedItems = $iStmt->fetchAll();
} elseif (($orderIdParam !== '' || $lookupInput !== '') && $flashError === '' && $flashSuccess === '') {
    $flashError = 'No matching order found for "' . ($orderIdParam ?: $lookupInput) . '".';
}

// Pending payment approval queue (shows admin-only Approval Codes)
$pendingOrders = $pdo->query(
    "SELECT o.id, o.approval_code, o.total_amount, o.payment_channel, o.bus_name, o.created_at,
            r.name AS restaurant_name, s.name AS stop_name,
            u.full_name AS traveler_name, u.phone AS traveler_phone,
            p.method AS payment_method, p.status AS payment_status
     FROM orders o
     JOIN restaurants r ON r.id = o.restaurant_id
     JOIN stops s ON s.id = o.stop_id
     JOIN users u ON u.id = o.traveler_id
     LEFT JOIN payments p ON p.order_id = o.id
     WHERE o.status = 'placed' AND o.approval_code IS NOT NULL
     ORDER BY o.created_at DESC
     LIMIT 50"
)->fetchAll();

$pageTitle = 'Approve Payments â€” BusNstay Admin';
$active = 'approve_order';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header">
  <h1>Approve Payments</h1>
</div>
<p class="subtle" style="margin-bottom:20px;">
  Approval codes are <strong>admin-only</strong> and hidden from customers. Open an order from the WhatsApp link (or search below), verify payment in your Mobile Money account, and enter the order's Approval Code to bypass the payment gateway and send it directly to the restaurant.
</p>

<?php if ($flashSuccess): ?>
  <div class="card" style="background:#DCFCE7;border-color:#86EFAC;color:#14532D;padding:14px 18px;font-weight:600;">
    <?= htmlspecialchars($flashSuccess) ?>
  </div>
<?php endif; ?>

<?php if ($flashError): ?>
  <div class="card" style="background:#FEE2E2;border-color:#FCA5A5;color:#991B1B;padding:14px 18px;font-weight:600;">
    <?= htmlspecialchars($flashError) ?>
  </div>
<?php endif; ?>

<div class="card">
  <h2 style="margin-top:0;font-size:17px;">Find Order by Order Ref or Approval Code</h2>
  <form method="get" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;">
    <div class="form-row" style="margin:0;flex:1;min-width:240px;">
      <label for="q">Order Reference (#XXXXXXXX) or Approval Code (BN-XXXXXX)</label>
      <input type="text" id="q" name="q" value="<?= htmlspecialchars($lookupInput) ?>" placeholder="e.g. A1B2C3D4 or BN-7K4X29" style="text-transform:uppercase;font-weight:600;letter-spacing:0.05em;" required>
    </div>
    <button type="submit" class="btn">Find Order</button>
    <?php if ($lookupInput || $orderIdParam): ?>
      <a href="approve_order.php" class="btn btn-outline">Clear</a>
    <?php endif; ?>
  </form>
</div>

<?php if ($selectedOrder): ?>
  <?php
    $payload = json_decode($selectedOrder['payload_raw'] ?? '{}', true) ?: [];
    $momoPhone = $payload['payment_phone'] ?? $selectedOrder['traveler_phone'];
    $isPending = ($selectedOrder['status'] === 'placed');
    $orderRef  = '#' . strtoupper(substr($selectedOrder['id'], 0, 8));
  ?>
  <div class="card" style="border:2px solid <?= $isPending ? '#F5B700' : '#86EFAC' ?>;">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:16px;">
      <div>
        <div class="subtle">Customer Order Reference</div>
        <h2 style="margin:2px 0;font-size:26px;"><?= htmlspecialchars($orderRef) ?></h2>
        <div class="subtle">
          Full ID: <?= htmlspecialchars($selectedOrder['id']) ?><br>
          Placed <?= date('H:i, d M Y', strtotime($selectedOrder['created_at'])) ?>
        </div>
      </div>
      <div style="text-align:right;">
        <span class="badge badge-<?= htmlspecialchars($selectedOrder['status']) ?>" style="font-size:13px;padding:6px 12px;">
          <?= ucfirst(str_replace('_', ' ', $selectedOrder['status'])) ?>
        </span>
        <div style="font-size:24px;font-weight:700;margin-top:8px;">
          K<?= number_format((float) $selectedOrder['total_amount'], 2) ?>
        </div>
        <div class="subtle">Amount to verify in admin account</div>
      </div>
    </div>

    <?php if (!empty($selectedOrder['approval_code'])): ?>
      <div style="background:#0B2545;color:#FFFFFF;border-radius:12px;padding:16px 20px;margin-bottom:18px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
        <div>
          <div style="font-size:11px;text-transform:uppercase;letter-spacing:0.1em;color:#C9D8EE;">Admin-Only Approval Code (Hidden from Customer)</div>
          <div style="font-family:'Space Grotesk',monospace;font-size:28px;font-weight:700;letter-spacing:0.08em;color:#F5B700;">
            <?= htmlspecialchars($selectedOrder['approval_code']) ?>
          </div>
        </div>
        <div style="font-size:12px;color:#C9D8EE;max-width:300px;">
          Enter this code below once you confirm <strong>K<?= number_format((float) $selectedOrder['total_amount'], 2) ?></strong> is in your account.
        </div>
      </div>
    <?php endif; ?>

    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(200px, 1fr));gap:14px;background:#FFFBF2;border:1px solid #EFE6D3;border-radius:10px;padding:14px;margin-bottom:18px;">
      <div>
        <div class="subtle">Customer</div>
        <strong><?= htmlspecialchars($selectedOrder['traveler_name']) ?></strong><br>
        <span class="subtle"><?= htmlspecialchars($selectedOrder['traveler_phone']) ?></span>
      </div>
      <div>
        <div class="subtle">Restaurant &amp; Stop</div>
        <strong style="text-transform:capitalize;"><?= htmlspecialchars($selectedOrder['restaurant_name']) ?></strong><br>
        <span class="subtle">Stop: <?= htmlspecialchars($selectedOrder['stop_name']) ?></span>
      </div>
      <div>
        <div class="subtle">Bus &amp; ETA</div>
        <strong><?= htmlspecialchars($selectedOrder['bus_name'] ?: 'N/A') ?></strong><br>
        <span class="subtle">ETA: <?= date('H:i, d M', strtotime($selectedOrder['estimated_arrival'])) ?></span>
      </div>
      <div>
        <div class="subtle">Payment Channel</div>
        <strong><?= htmlspecialchars(strtoupper(str_replace('_', ' ', $selectedOrder['payment_channel'] ?: $selectedOrder['payment_method'] ?: 'whatsapp'))) ?></strong><br>
        <span class="subtle">Sender phone: <?= htmlspecialchars($momoPhone) ?></span>
      </div>
    </div>

    <h3 style="font-size:15px;margin-bottom:8px;">Items</h3>
    <table style="margin-bottom:18px;">
      <thead><tr><th>Item</th><th>Qty</th><th>Unit Price</th><th>Line Total</th></tr></thead>
      <tbody>
        <?php foreach ($selectedItems as $it): ?>
          <tr>
            <td style="text-transform:capitalize;"><?= htmlspecialchars($it['item_name']) ?></td>
            <td><?= (int) $it['quantity'] ?></td>
            <td>K<?= number_format((float) $it['unit_price'], 2) ?></td>
            <td>K<?= number_format((float) $it['line_total'], 2) ?></td>
          </tr>
        <?php endforeach; ?>
        <tr>
          <td colspan="3" class="subtle">Subtotal</td>
          <td>K<?= number_format((float) $selectedOrder['subtotal'], 2) ?></td>
        </tr>
        <tr>
          <td colspan="3" class="subtle">Delivery Fee</td>
          <td>K<?= number_format((float) $selectedOrder['fee_amount'], 2) ?></td>
        </tr>
        <tr>
          <td colspan="3"><strong>Grand Total</strong></td>
          <td><strong>K<?= number_format((float) $selectedOrder['total_amount'], 2) ?></strong></td>
        </tr>
      </tbody>
    </table>

    <?php if ($isPending): ?>
      <form method="post" style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;padding:16px;">
        <input type="hidden" name="order_id" value="<?= htmlspecialchars($selectedOrder['id']) ?>">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
          <div class="form-row">
            <label for="confirm_approval_code">Enter Approval Code to Confirm *</label>
            <input type="text" id="confirm_approval_code" name="confirm_approval_code"
                   placeholder="Type <?= htmlspecialchars($selectedOrder['approval_code'] ?: 'BN-XXXXXX') ?>"
                   style="text-transform:uppercase;font-weight:700;letter-spacing:0.06em;" required>
          </div>
          <div class="form-row">
            <label for="payment_reference">MoMo Transaction ID / Receipt Note (optional)</label>
            <input type="text" id="payment_reference" name="payment_reference" placeholder="e.g. MP261216.1402.A9182">
          </div>
        </div>
        <div style="display:flex;gap:12px;flex-wrap:wrap;">
          <button type="submit" name="action" value="approve" class="btn" style="background:#15803D;color:#fff;padding:12px 22px;">
            Approve &amp; Send Order to Restaurant
          </button>
          <button type="submit" name="action" value="reject" class="btn btn-outline" style="color:#DC2626;border-color:#FCA5A5;"
                  formnovalidate
                  onclick="return confirm('Cancel this order and mark payment as failed?')">
            Reject / Cancel Order
          </button>
        </div>
      </form>
    <?php else: ?>
      <div style="background:#DCFCE7;border:1px solid #86EFAC;color:#14532D;border-radius:10px;padding:14px;">
        <strong>Status: <?= ucfirst(str_replace('_', ' ', $selectedOrder['status'])) ?></strong>
        <?php if ($selectedOrder['approved_at']): ?>
          &middot; Processed on <?= date('H:i, d M Y', strtotime($selectedOrder['approved_at'])) ?>
          <?php if ($selectedOrder['approved_by_name']): ?> by <?= htmlspecialchars($selectedOrder['approved_by_name']) ?><?php endif; ?>
        <?php endif; ?>
        <?php if ($selectedOrder['payment_reference']): ?>
          <br>Payment Ref: <strong><?= htmlspecialchars($selectedOrder['payment_reference']) ?></strong>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<div class="card">
  <h2 style="margin-top:0;font-size:17px;">Pending Approval Queue (<?= count($pendingOrders) ?>)</h2>
  <table>
    <thead>
      <tr>
        <th>Order Ref</th>
        <th>Admin Approval Code</th>
        <th>Customer</th>
        <th>Restaurant &amp; Stop</th>
        <th>Method</th>
        <th>Total</th>
        <th>Action</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($pendingOrders as $po): ?>
        <tr>
          <td><strong>#<?= strtoupper(substr($po['id'], 0, 8)) ?></strong><br><span class="subtle"><?= date('H:i, d M', strtotime($po['created_at'])) ?></span></td>
          <td><span style="background:#0B2545;color:#F5B700;padding:4px 9px;border-radius:6px;font-weight:700;font-family:monospace;letter-spacing:0.05em;"><?= htmlspecialchars($po['approval_code']) ?></span></td>
          <td><?= htmlspecialchars($po['traveler_name']) ?><br><span class="subtle"><?= htmlspecialchars($po['traveler_phone']) ?></span></td>
          <td><span style="text-transform:capitalize;"><?= htmlspecialchars($po['restaurant_name']) ?></span><br><span class="subtle"><?= htmlspecialchars($po['stop_name']) ?></span></td>
          <td><?= htmlspecialchars(strtoupper(str_replace('_', ' ', $po['payment_channel'] ?: $po['payment_method'] ?: 'whatsapp'))) ?></td>
          <td><strong>K<?= number_format((float) $po['total_amount'], 2) ?></strong></td>
          <td>
            <a href="approve_order.php?order_id=<?= rawurlencode($po['id']) ?>" class="btn">Review &amp; Approve</a>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$pendingOrders): ?>
        <tr><td colspan="7" class="subtle">No web orders are currently waiting for payment approval.</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
