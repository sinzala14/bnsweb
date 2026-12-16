<?php
/**
 * Admin / Agent Console — Order Payment Approval Form.
 *
 * Reached either:
 *   1. Via the WhatsApp link: approve_order.php?order_id=<ORDER_UUID>
 *   2. Directly by a logged-in Admin or Agent on Duty from Active Approvals.
 *
 * Security: The secret Approval Code is emailed ONLY to the Agent on Duty's email
 * via Resend (never shown to customers and never printed on this page). Entering
 * the emailed code verifies payment, bypasses the payment gateway, and sends
 * the order straight to the restaurant.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../backend/includes/mailer.php';
require_once __DIR__ . '/../backend/includes/integrations.php';
admin_require_login(true); // Both admin and agent on duty allowed

$pdo = admin_db();
$orderIdParam = trim($_REQUEST['order_id'] ?? '');
$lookupInput  = trim($_REQUEST['q'] ?? '');
$flashSuccess = '';
$flashError   = '';

$agentDutyEmail = trim((string) ($pdo->query("SELECT value FROM system_settings WHERE key = 'agent_on_duty_email'")->fetchColumn() ?: ''));

// Handle Approve / Reject / Resend Code POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action       = $_POST['action'] ?? '';
    $orderId      = trim($_POST['order_id'] ?? '');
    $enteredCode  = strtoupper(trim($_POST['confirm_approval_code'] ?? ''));
    $paymentRef   = trim($_POST['payment_reference'] ?? '');
    $orderIdParam = $orderId;

    if ($orderId && $action === 'resend_code') {
        if ($agentDutyEmail === '') {
            $flashError = 'No Agent on Duty email is configured.';
        } else {
            $oStmt = $pdo->prepare(
                "SELECT o.*, r.name AS restaurant_name, s.name AS stop_name,
                        u.full_name AS traveler_name, u.phone AS traveler_phone
                 FROM orders o
                 JOIN restaurants r ON r.id = o.restaurant_id
                 JOIN stops s ON s.id = o.stop_id
                 JOIN users u ON u.id = o.traveler_id
                 WHERE o.id = ? AND o.status = 'placed' LIMIT 1"
            );
            $oStmt->execute([$orderId]);
            $oRow = $oStmt->fetch();
            if (!$oRow || empty($oRow['approval_code'])) {
                $flashError = 'Pending order not found.';
            } else {
                $iStmt = $pdo->prepare('SELECT item_name, quantity, line_total FROM order_items WHERE order_id = ?');
                $iStmt->execute([$orderId]);
                $oItems = $iStmt->fetchAll();
                $approveLink = ADMIN_PORTAL_URL . '/approve_order.php?order_id=' . rawurlencode($orderId);
                $sent = send_agent_approval_code_email($agentDutyEmail, $oRow, $oItems, $oRow['approval_code'], $approveLink);
                if ($sent['ok']) {
                    $flashSuccess = 'Approval code resent to ' . $agentDutyEmail . '.';
                } else {
                    $flashError = 'Could not resend email: ' . ($sent['error'] ?? 'Unknown error');
                }
            }
        }
    } elseif ($orderId && in_array($action, ['approve', 'reject'], true)) {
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
                    throw new Exception('Invalid Approval Code. Enter the exact code emailed to the Agent on Duty.');
                }

                $pdo->prepare(
                    "UPDATE orders
                     SET status = 'confirmed',
                         approved_by = ?,
                         approved_at = now(),
                         payment_reference = ?,
                         updated_at = now()
                     WHERE id = ?"
                )->execute([$_SESSION['admin_id'], $paymentRef ?: 'Approved by ' . ($_SESSION['admin_name'] ?? 'Agent'), $orderId]);

                $pdo->prepare(
                    "UPDATE payments
                     SET status = 'held_escrow',
                         provider_reference = COALESCE(NULLIF(?, ''), provider_reference),
                         updated_at = now()
                     WHERE order_id = ?"
                )->execute([$paymentRef, $orderId]);

                $note = 'Payment verified using emailed approval code by ' . ($_SESSION['admin_name'] ?? 'Agent') . ' — sent to restaurant';
                if ($paymentRef !== '') {
                    $note .= ' — Ref: ' . $paymentRef;
                }
                $pdo->prepare(
                    "INSERT INTO order_status_history (order_id, status, changed_by, note)
                     VALUES (?, 'confirmed', ?, ?)"
                )->execute([$orderId, $_SESSION['admin_id'], $note]);

                $pdo->commit();

                // Notify the restaurant app immediately via Firebase Cloud Messaging
                $pushStmt = $pdo->prepare(
                    "SELECT r.firebase_device_token AS rest_token, u.firebase_device_token AS owner_token,
                            o.total_amount, cust.full_name AS customer_name
                     FROM orders o
                     JOIN restaurants r ON r.id = o.restaurant_id
                     JOIN users u ON u.id = r.owner_user_id
                     JOIN users cust ON cust.id = o.traveler_id
                     WHERE o.id = ?"
                );
                $pushStmt->execute([$orderId]);
                $pInfo = $pushStmt->fetch();
                $deviceToken = $pInfo['rest_token'] ?: ($pInfo['owner_token'] ?? '');
                if ($deviceToken !== '') {
                    $refShort = strtoupper(substr($orderId, 0, 8));
                    firebase_send_push(
                        $deviceToken,
                        'New Approved Order #' . $refShort,
                        ($pInfo['customer_name'] ?? 'Traveler') . ' — K' . number_format((float) ($pInfo['total_amount'] ?? 0), 2),
                        ['order_id' => $orderId, 'type' => 'new_order']
                    );
                }

                $flashSuccess = 'Order #' . strtoupper(substr($orderId, 0, 8)) . ' APPROVED and sent straight to the restaurant!';
            } else {
                $pdo->prepare(
                    "UPDATE orders
                     SET status = 'cancelled',
                         approved_by = ?,
                         approved_at = now(),
                         payment_reference = ?,
                         updated_at = now()
                     WHERE id = ?"
                )->execute([$_SESSION['admin_id'], $paymentRef ?: 'Cancelled by agent/admin', $orderId]);

                $pdo->prepare("UPDATE payments SET status = 'failed', updated_at = now() WHERE order_id = ?")
                    ->execute([$orderId]);

                $pdo->prepare(
                    "INSERT INTO order_status_history (order_id, status, changed_by, note)
                     VALUES (?, 'cancelled', ?, ?)"
                )->execute([
                    $orderId,
                    $_SESSION['admin_id'],
                    'Order cancelled (payment not received)' . ($paymentRef ? ' — ' . $paymentRef : ''),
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

// Look up the target order by order_id (from WhatsApp link) or search query (Order Ref)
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
            $baseSelect . 'WHERE UPPER(LEFT(o.id::text, 8)) = UPPER(?) ORDER BY o.created_at DESC LIMIT 1'
        );
        $stmt->execute([$clean]);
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

// Active approval orders queue (approval_code intentionally NOT shown here — check Agent on Duty email)
$pendingOrders = $pdo->query(
    "SELECT o.id, o.total_amount, o.payment_channel, o.bus_name, o.created_at,
            r.name AS restaurant_name, s.name AS stop_name,
            u.full_name AS traveler_name, u.phone AS traveler_phone,
            p.method AS payment_method
     FROM orders o
     JOIN restaurants r ON r.id = o.restaurant_id
     JOIN stops s ON s.id = o.stop_id
     JOIN users u ON u.id = o.traveler_id
     LEFT JOIN payments p ON p.order_id = o.id
     WHERE o.status = 'placed' AND o.approval_code IS NOT NULL
     ORDER BY o.created_at DESC
     LIMIT 50"
)->fetchAll();

$pageTitle = 'Active Approvals — BusNstay';
$active = 'approve_order';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header">
  <h1>Active Approval Orders</h1>
</div>
<p class="subtle" style="margin-bottom:20px;">
  Signed in as <strong><?= htmlspecialchars($_SESSION['admin_name'] ?? 'Admin') ?></strong>.
  <?php if ($agentDutyEmail): ?>
    Approval codes are being emailed to <strong><?= htmlspecialchars($agentDutyEmail) ?></strong>.
  <?php else: ?>
    <span style="color:#DC2626;font-weight:600;">No Agent on Duty email is set — customer checkout is currently paused.</span>
    <?php if (!admin_is_agent()): ?><a href="agent_duty.php" style="text-decoration:underline;margin-left:6px;">Set Agent on Duty &rarr;</a><?php endif; ?>
  <?php endif; ?>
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
  <form method="get" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;">
    <div class="form-row" style="margin:0;flex:1;min-width:220px;">
      <label for="q">Find Order by Reference (#XXXXXXXX)</label>
      <input type="text" id="q" name="q" value="<?= htmlspecialchars($lookupInput) ?>" placeholder="e.g. A1B2C3D4" style="text-transform:uppercase;font-weight:600;" required>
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
  <div class="card" style="border:2px solid <?= $isPending ? '#F97316' : '#86EFAC' ?>;">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:16px;">
      <div>
        <div class="subtle">Customer Order Reference</div>
        <h2 style="margin:2px 0;font-size:26px;"><?= htmlspecialchars($orderRef) ?></h2>
        <div class="subtle">Placed <?= date('H:i, d M Y', strtotime($selectedOrder['created_at'])) ?></div>
      </div>
      <div style="text-align:right;">
        <span class="badge badge-<?= htmlspecialchars($selectedOrder['status']) ?>" style="font-size:13px;padding:6px 12px;">
          <?= ucfirst(str_replace('_', ' ', $selectedOrder['status'])) ?>
        </span>
        <div style="font-size:24px;font-weight:700;margin-top:8px;">
          K<?= number_format((float) $selectedOrder['total_amount'], 2) ?>
        </div>
        <div class="subtle">Amount to verify before approving</div>
      </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(200px, 1fr));gap:14px;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:14px;margin-bottom:18px;">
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
        <span class="subtle">Phone: <?= htmlspecialchars($momoPhone) ?></span>
      </div>
    </div>

    <table style="margin-bottom:18px;">
      <thead><tr><th>Item</th><th>Qty</th><th>Unit</th><th>Total</th></tr></thead>
      <tbody>
        <?php foreach ($selectedItems as $it): ?>
          <tr>
            <td style="text-transform:capitalize;"><?= htmlspecialchars($it['item_name']) ?></td>
            <td><?= (int) $it['quantity'] ?></td>
            <td>K<?= number_format((float) $it['unit_price'], 2) ?></td>
            <td>K<?= number_format((float) $it['line_total'], 2) ?></td>
          </tr>
        <?php endforeach; ?>
        <tr><td colspan="3" class="subtle">Delivery Fee</td><td>K<?= number_format((float) $selectedOrder['fee_amount'], 2) ?></td></tr>
        <tr><td colspan="3"><strong>Grand Total</strong></td><td><strong>K<?= number_format((float) $selectedOrder['total_amount'], 2) ?></strong></td></tr>
      </tbody>
    </table>

    <?php if ($isPending): ?>
      <form method="post" style="background:#FFF7ED;border:1px solid #FED7AA;border-radius:12px;padding:16px;">
        <input type="hidden" name="order_id" value="<?= htmlspecialchars($selectedOrder['id']) ?>">
        <div style="font-size:13px;color:#9A3412;margin-bottom:12px;">
          Check <strong><?= htmlspecialchars($agentDutyEmail ?: 'the Agent on Duty email') ?></strong> for this order's secret Approval Code, verify payment landed in your account, then enter the code below:
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
          <div class="form-row">
            <label for="confirm_approval_code">Approval Code (from Agent Email) *</label>
            <input type="text" id="confirm_approval_code" name="confirm_approval_code"
                   placeholder="Enter BN-XXXXXX"
                   style="text-transform:uppercase;font-weight:700;letter-spacing:0.06em;" required>
          </div>
          <div class="form-row">
            <label for="payment_reference">MoMo Transaction ID / Note (optional)</label>
            <input type="text" id="payment_reference" name="payment_reference" placeholder="e.g. MP261216.1402">
          </div>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
          <button type="submit" name="action" value="approve" class="btn" style="background:#15803D;color:#fff;padding:12px 22px;">
            Approve &amp; Send to Restaurant
          </button>
          <button type="submit" name="action" value="resend_code" class="btn btn-outline" formnovalidate>
            Resend Code to Agent Email
          </button>
          <button type="submit" name="action" value="reject" class="btn btn-outline" style="color:#DC2626;border-color:#FCA5A5;"
                  formnovalidate
                  onclick="return confirm('Cancel this order?')">
            Reject / Cancel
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
          <br>Ref: <strong><?= htmlspecialchars($selectedOrder['payment_reference']) ?></strong>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<div class="card">
  <h2 style="margin-top:0;font-size:17px;">Active Approval Queue (<?= count($pendingOrders) ?>)</h2>
  <table>
    <thead>
      <tr>
        <th>Order Ref</th>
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
          <td><?= htmlspecialchars($po['traveler_name']) ?><br><span class="subtle"><?= htmlspecialchars($po['traveler_phone']) ?></span></td>
          <td><span style="text-transform:capitalize;"><?= htmlspecialchars($po['restaurant_name']) ?></span><br><span class="subtle"><?= htmlspecialchars($po['stop_name']) ?></span></td>
          <td><?= htmlspecialchars(strtoupper(str_replace('_', ' ', $po['payment_channel'] ?: $po['payment_method'] ?: 'whatsapp'))) ?></td>
          <td><strong>K<?= number_format((float) $po['total_amount'], 2) ?></strong></td>
          <td>
            <a href="approve_order.php?order_id=<?= rawurlencode($po['id']) ?>" class="btn">Open Approval Form</a>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$pendingOrders): ?>
        <tr><td colspan="6" class="subtle">No orders waiting for approval.</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
