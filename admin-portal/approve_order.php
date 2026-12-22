<?php
/**
 * Quick Order Payment Verification Page (NO LOGIN REQUIRED when opened via WhatsApp link).
 *
 * Security:
 *   - Approving or rejecting an order requires BOTH:
 *       1. A valid Employee PIN belonging to an active (non-frozen) admin or agent.
 *       2. The order's secret Approval Code (emailed ONLY to the Agent on Duty).
 *   - Records the exact approving employee in orders.approved_by and order_status_history.
 *   - If the visitor IS already logged into Admin Portal, also shows the sidebar + Active Queue.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../backend/includes/mailer.php';
require_once __DIR__ . '/../backend/includes/integrations.php';
require_once __DIR__ . '/../backend/includes/agent_dispatch.php';

$pdo = admin_db();
$isLoggedIn   = !empty($_SESSION['admin_id']);
$orderIdParam = trim($_REQUEST['order_id'] ?? '');
$lookupInput  = trim($_REQUEST['q'] ?? '');
$flashSuccess = '';
$flashError   = '';

$agentDutyEmail = trim((string) ($pdo->query("SELECT value FROM system_settings WHERE key = 'agent_on_duty_email'")->fetchColumn() ?: ''));

/**
 * Finds an active admin or agent matching the entered Employee PIN.
 */
function find_employee_by_pin(PDO $pdo, string $pin): ?array {
    $cleanPin = trim($pin);
    if ($cleanPin === '' || !preg_match('/^[0-9]{4,8}$/', $cleanPin)) {
        return null;
    }
    $rows = $pdo->query(
        "SELECT id, full_name, email, role, employee_pin_hash
         FROM users
         WHERE role IN ('admin', 'agent')
           AND is_frozen = false
           AND employee_pin_hash IS NOT NULL"
    )->fetchAll();

    foreach ($rows as $emp) {
        if (password_verify($cleanPin, (string) $emp['employee_pin_hash'])) {
            return $emp;
        }
    }
    return null;
}

// Handle Approve / Reject / Resend Code POST actions (NO login required — verified via Employee PIN + Approval Code)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action       = $_POST['action'] ?? '';
    $orderId      = trim($_POST['order_id'] ?? '');
    $employeePin  = trim($_POST['employee_pin'] ?? '');
    $enteredCode  = strtoupper(trim($_POST['confirm_approval_code'] ?? ''));
    $paymentRef   = trim($_POST['payment_reference'] ?? '');
    $orderIdParam = $orderId;

    if ($orderId && $action === 'resend_code') {
        $emp = find_employee_by_pin($pdo, $employeePin);
        if (!$emp && !$isLoggedIn) {
            $flashError = 'Enter your valid Employee PIN to resend the Approval Code.';
        } elseif ($agentDutyEmail === '') {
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
        $employee = find_employee_by_pin($pdo, $employeePin);
        if (!$employee) {
            $flashError = 'Invalid Employee PIN. Enter your assigned 4–8 digit Employee PIN.';
        } else {
            $pdo->beginTransaction();
            try {
                $check = $pdo->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
                $check->execute([$orderId]);
                $target = $check->fetch();

                if (!$target) {
                    throw new Exception('Order not found.');
                }
                if ($target['status'] !== 'placed') {
                    throw new Exception('This order is already "' . $target['status'] . '".');
                }

                // Multi-restaurant checkout: approving/rejecting one order applies to
                // every still-pending order in the same checkout group.
                $groupOrders = [['id' => $target['id'], 'approval_code' => $target['approval_code']]];
                if (!empty($target['checkout_group'])) {
                    $gStmt = $pdo->prepare("SELECT id, approval_code FROM orders WHERE checkout_group = ? AND status = 'placed' FOR UPDATE");
                    $gStmt->execute([$target['checkout_group']]);
                    $groupOrders = $gStmt->fetchAll() ?: $groupOrders;
                }
                $groupIds = array_column($groupOrders, 'id');
                $refList  = implode(', ', array_map(static fn($id) => '#' . strtoupper(substr($id, 0, 8)), $groupIds));

                if ($action === 'approve') {
                    $validCodes = array_filter(array_map(static fn($g) => strtoupper((string) ($g['approval_code'] ?? '')), $groupOrders));
                    if ($validCodes) {
                        $codeOk = false;
                        foreach ($validCodes as $vc) {
                            if (hash_equals($vc, $enteredCode)) {
                                $codeOk = true;
                            }
                        }
                        if (!$codeOk) {
                            throw new Exception('Invalid Approval Code. Enter the exact code emailed to the Agent on Duty.');
                        }
                    }

                    $note = 'Approved via Employee PIN (' . $employee['full_name'] . ') & emailed approval code — sent to restaurant';
                    if ($paymentRef !== '') {
                        $note .= ' — Ref: ' . $paymentRef;
                    }
                    if (count($groupIds) > 1) {
                        $note .= ' — multi-restaurant checkout ' . $refList;
                    }

                    foreach ($groupIds as $gid) {
                        $pdo->prepare(
                            "UPDATE orders
                             SET status = 'confirmed',
                                 approved_by = ?,
                                 approved_at = now(),
                                 payment_reference = ?,
                                 updated_at = now()
                             WHERE id = ?"
                        )->execute([$employee['id'], $paymentRef ?: 'Approved by ' . $employee['full_name'], $gid]);

                        $pdo->prepare(
                            "UPDATE payments
                             SET status = 'held_escrow',
                                 provider_reference = COALESCE(NULLIF(?, ''), provider_reference),
                                 updated_at = now()
                             WHERE order_id = ?"
                        )->execute([$paymentRef, $gid]);

                        $pdo->prepare(
                            "INSERT INTO order_status_history (order_id, status, changed_by, note)
                             VALUES (?, 'confirmed', ?, ?)"
                        )->execute([$gid, $employee['id'], $note]);
                    }

                    $pdo->commit();

                    // Auto-assign to the next on-duty stop agent (lowest agent_number round-robin) & send push
                    $assignedAgent = assign_stop_agent_to_orders($pdo, $groupIds, true);

                    // Push notification to each restaurant via FCM HTTP v1
                    $pushStmt = $pdo->prepare(
                        "SELECT r.firebase_device_token AS rest_token, u.firebase_device_token AS owner_token,
                                o.total_amount, cust.full_name AS customer_name
                         FROM orders o
                         JOIN restaurants r ON r.id = o.restaurant_id
                         JOIN users u ON u.id = r.owner_user_id
                         JOIN users cust ON cust.id = o.traveler_id
                         WHERE o.id = ?"
                    );
                    foreach ($groupIds as $gid) {
                        $pushStmt->execute([$gid]);
                        $pInfo = $pushStmt->fetch();
                        $deviceToken = $pInfo ? ($pInfo['rest_token'] ?: ($pInfo['owner_token'] ?? '')) : '';
                        if ($deviceToken !== '') {
                            $refShort = strtoupper(substr($gid, 0, 8));
                            firebase_send_push(
                                $deviceToken,
                                'New Approved Order #' . $refShort,
                                ($pInfo['customer_name'] ?? 'Traveler') . ' — K' . number_format((float) ($pInfo['total_amount'] ?? 0), 2),
                                ['order_id' => $gid, 'type' => 'new_order']
                            );
                        }
                    }

                    $agentSuffix = $assignedAgent
                        ? ' Assigned to Stop Agent #' . ($assignedAgent['agent_number'] ?? '?') . ' (' . $assignedAgent['full_name'] . ').'
                        : ' (No on-duty stop agent currently linked to this stop.)';
                    $flashSuccess = 'Order ' . $refList . ' APPROVED by ' . $employee['full_name'] . ' and sent straight to the restaurant' . (count($groupIds) > 1 ? 's' : '') . '!' . $agentSuffix;
                } else {
                    foreach ($groupIds as $gid) {
                        $pdo->prepare(
                            "UPDATE orders
                             SET status = 'cancelled',
                                 approved_by = ?,
                                 approved_at = now(),
                                 payment_reference = ?,
                                 updated_at = now()
                             WHERE id = ?"
                        )->execute([$employee['id'], $paymentRef ?: 'Cancelled by ' . $employee['full_name'], $gid]);

                        $pdo->prepare("UPDATE payments SET status = 'failed', updated_at = now() WHERE order_id = ?")
                            ->execute([$gid]);

                        $pdo->prepare(
                            "INSERT INTO order_status_history (order_id, status, changed_by, note)
                             VALUES (?, 'cancelled', ?, ?)"
                        )->execute([$gid, $employee['id'], 'Order cancelled by ' . $employee['full_name']]);
                    }

                    $pdo->commit();
                    $flashSuccess = 'Order ' . $refList . ' cancelled by ' . $employee['full_name'] . '.';
                }
            } catch (Exception $e) {
                $pdo->rollBack();
                $flashError = $e->getMessage();
            }
        }
    }
}

// Look up target order by order_id (from WhatsApp link) or search ref
$selectedOrder = null;
$selectedItems = [];
$baseSelect =
    "SELECT o.*, r.name AS restaurant_name, s.name AS stop_name,
            u.full_name AS traveler_name, u.phone AS traveler_phone,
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
        $stmt = $pdo->prepare($baseSelect . 'WHERE UPPER(LEFT(o.id::text, 8)) = UPPER(?) ORDER BY o.created_at DESC LIMIT 1');
        $stmt->execute([$clean]);
    }
    $selectedOrder = $stmt->fetch();
}

if ($selectedOrder) {
    $iStmt = $pdo->prepare('SELECT item_name, unit_price, quantity, line_total FROM order_items WHERE order_id = ?');
    $groupRows = [$selectedOrder];
    if (!empty($selectedOrder['checkout_group'])) {
        // Multi-restaurant checkout: show (and verify) the whole group as one payment.
        $gStmt = $pdo->prepare($baseSelect . 'WHERE o.checkout_group = ? ORDER BY o.fee_amount DESC, o.created_at ASC');
        $gStmt->execute([$selectedOrder['checkout_group']]);
        $groupRows = $gStmt->fetchAll() ?: $groupRows;
    }
    $isMultiGroup = count($groupRows) > 1;
    $sum = ['subtotal' => 0.0, 'fee_amount' => 0.0, 'platform_fee' => 0.0, 'bag_fee' => 0.0, 'bag_count' => 0, 'total_amount' => 0.0];
    foreach ($groupRows as $gr) {
        $iStmt->execute([$gr['id']]);
        foreach ($iStmt->fetchAll() as $it) {
            if ($isMultiGroup) {
                $it['item_name'] = $gr['restaurant_name'] . ': ' . $it['item_name'];
            }
            $selectedItems[] = $it;
        }
        foreach ($sum as $k => $_) {
            $sum[$k] += (float) ($gr[$k] ?? 0);
        }
    }
    if ($isMultiGroup) {
        $selectedOrder = array_merge($selectedOrder, $sum, [
            'restaurant_name' => implode(' + ', array_column($groupRows, 'restaurant_name')),
        ]);
    }
} elseif (($orderIdParam !== '' || $lookupInput !== '') && $flashError === '' && $flashSuccess === '') {
    $flashError = 'No matching order found.';
}

// Only show full pending queue table if logged into Admin Portal
$pendingOrders = [];
if ($isLoggedIn) {
    $pendingOrders = $pdo->query(
        "SELECT o.id, o.total_amount, o.payment_channel, o.created_at,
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
}

// Standalone mobile-first view when opened directly from WhatsApp (no login needed!)
if (!$isLoggedIn):
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>busNstay - Approve Order</title>
  <link rel="stylesheet" href="../order-web/assets/css/style.css?v=6">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <div class="brand-stack">
        <span class="brand-wordmark">bus<span class="brand-n">N</span>stay</span>
        <span class="brand-sub">Order Approval</span>
      </div>
      <a href="index.php" class="icon-btn">Admin Login</a>
    </div>
  </header>

  <main class="container" style="max-width:520px;margin-top:18px;">
    <?php if ($flashSuccess): ?>
      <div class="info-box green" style="font-weight:700;"><?= htmlspecialchars($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($flashError): ?>
      <div class="error-box"><?= htmlspecialchars($flashError) ?></div>
    <?php endif; ?>

    <?php if (!$selectedOrder): ?>
      <div class="card">
        <h3 style="margin-bottom:10px;color:var(--blue-dark);">Find Order</h3>
        <form method="get" style="display:flex;gap:8px;">
          <input type="text" name="q" value="<?= htmlspecialchars($lookupInput) ?>" placeholder="Order Ref (e.g. A1B2C3D4)" required style="flex:1;height:46px;padding:0 14px;border-radius:12px;border:1px solid var(--line);text-transform:uppercase;">
          <button type="submit" class="btn">Find</button>
        </form>
      </div>
    <?php else: ?>
      <?php
        $orderRef  = '#' . strtoupper(substr($selectedOrder['id'], 0, 8));
        $isPending = ($selectedOrder['status'] === 'placed');
      ?>
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
          <div>
            <div class="subtle">Order</div>
            <h2 style="font-size:24px;color:var(--blue-dark);"><?= htmlspecialchars($orderRef) ?></h2>
          </div>
          <div style="text-align:right;">
            <span class="status-pill <?= $isPending ? '' : 'ok' ?>">
              <?= $isPending ? 'Pending Approval' : ucfirst(str_replace('_', ' ', $selectedOrder['status'])) ?>
            </span>
            <div style="font-size:20px;font-weight:800;color:var(--orange);margin-top:4px;">
              K<?= number_format((float) $selectedOrder['total_amount'], 2) ?>
            </div>
          </div>
        </div>

        <div class="info-box" style="flex-direction:column;align-items:flex-start;gap:4px;">
          <div><strong><?= htmlspecialchars($selectedOrder['traveler_name']) ?></strong> &middot; <?= htmlspecialchars($selectedOrder['traveler_phone']) ?></div>
          <div><strong style="text-transform:capitalize;"><?= htmlspecialchars($selectedOrder['restaurant_name']) ?></strong> &middot; <?= htmlspecialchars($selectedOrder['stop_name']) ?> &middot; Bus: <?= htmlspecialchars($selectedOrder['bus_name'] ?: 'N/A') ?></div>
        </div>

        <?php foreach ($selectedItems as $it): ?>
          <div class="summary-row" style="border-bottom:1px solid var(--line);">
            <span><?= (int) $it['quantity'] ?>&times; <strong style="text-transform:capitalize;"><?= htmlspecialchars($it['item_name']) ?></strong></span>
            <span>K<?= number_format((float) $it['line_total'], 2) ?></span>
          </div>
        <?php endforeach; ?>
        <div class="summary-row"><span class="subtle">Delivery Fee</span><span>K<?= number_format((float) $selectedOrder['fee_amount'], 2) ?></span></div>
        <?php if ((float) ($selectedOrder['platform_fee'] ?? 0) > 0): ?>
          <div class="summary-row"><span class="subtle">Platform Fee</span><span>K<?= number_format((float) $selectedOrder['platform_fee'], 2) ?></span></div>
        <?php endif; ?>
        <?php if ((float) ($selectedOrder['bag_fee'] ?? 0) > 0): ?>
          <div class="summary-row"><span class="subtle">Plastic Bags (<?= (int) $selectedOrder['bag_count'] ?>)</span><span>K<?= number_format((float) $selectedOrder['bag_fee'], 2) ?></span></div>
        <?php endif; ?>
        <div class="summary-row total" style="margin-bottom:16px;">
          <span>Verify Total</span>
          <span style="color:var(--orange);">K<?= number_format((float) $selectedOrder['total_amount'], 2) ?></span>
        </div>

        <?php if ($isPending): ?>
          <form method="post">
            <input type="hidden" name="order_id" value="<?= htmlspecialchars($selectedOrder['id']) ?>">

            <div class="form-row">
              <label for="employee_pin">Employee PIN *</label>
              <input type="password" id="employee_pin" name="employee_pin" inputmode="numeric" pattern="[0-9]{4,8}" required placeholder="Enter your 4–8 digit PIN"
                     style="text-align:center;font-size:20px;font-weight:700;letter-spacing:0.2em;">
            </div>

            <div class="form-row">
              <label for="confirm_approval_code">Approval Code (from Agent Email) *</label>
              <input type="text" id="confirm_approval_code" name="confirm_approval_code" required placeholder="BN-XXXXXX"
                     style="text-align:center;font-size:20px;font-weight:800;letter-spacing:0.12em;text-transform:uppercase;">
            </div>

            <div class="form-row">
              <label for="payment_reference">MoMo Ref / Note (optional)</label>
              <input type="text" id="payment_reference" name="payment_reference" placeholder="Optional transaction ref">
            </div>

            <div style="display:grid;gap:10px;">
              <button type="submit" name="action" value="approve" class="btn btn-whatsapp" style="width:100%;font-size:16px;">
                Approve &amp; Send to Restaurant
              </button>
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                <button type="submit" name="action" value="resend_code" class="btn btn-outline btn-sm" formnovalidate>Resend Code</button>
                <button type="submit" name="action" value="reject" class="btn btn-outline btn-sm" style="color:var(--red);" formnovalidate onclick="return confirm('Cancel this order?')">Cancel Order</button>
              </div>
            </div>
          </form>
        <?php else: ?>
          <div class="info-box green" style="font-weight:600;">
            Processed: <?= ucfirst(str_replace('_', ' ', $selectedOrder['status'])) ?>
            <?php if ($selectedOrder['approved_by_name']): ?> by <?= htmlspecialchars($selectedOrder['approved_by_name']) ?><?php endif; ?>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </main>
</body>
</html>
<?php
exit;
endif;

// Logged-in Admin / Agent view with sidebar + Active Queue
$pageTitle = 'Active Approvals — BusNstay';
$active = 'approve_order';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Active Approval Orders</h1></div>
<p class="subtle" style="margin-bottom:20px;">
  Enter your <strong>Employee PIN</strong> + the <strong>Approval Code</strong> emailed to
  <strong><?= htmlspecialchars($agentDutyEmail ?: 'the Agent on Duty') ?></strong> to approve an order.
</p>

<?php if ($flashSuccess): ?>
  <div class="card" style="background:#DCFCE7;border-color:#86EFAC;color:#14532D;font-weight:600;"><?= htmlspecialchars($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError): ?>
  <div class="card" style="background:#FEE2E2;border-color:#FCA5A5;color:#991B1B;font-weight:600;"><?= htmlspecialchars($flashError) ?></div>
<?php endif; ?>

<div class="card">
  <form method="get" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;">
    <div class="form-row" style="margin:0;flex:1;min-width:220px;">
      <label for="q">Find Order by Reference (#XXXXXXXX)</label>
      <input type="text" id="q" name="q" value="<?= htmlspecialchars($lookupInput) ?>" placeholder="e.g. A1B2C3D4" style="text-transform:uppercase;font-weight:600;" required>
    </div>
    <button type="submit" class="btn">Find Order</button>
    <?php if ($lookupInput || $orderIdParam): ?><a href="approve_order.php" class="btn btn-outline">Clear</a><?php endif; ?>
  </form>
</div>

<?php if ($selectedOrder): ?>
  <?php
    $isPending = ($selectedOrder['status'] === 'placed');
    $orderRef  = '#' . strtoupper(substr($selectedOrder['id'], 0, 8));
  ?>
  <div class="card" style="border:2px solid <?= $isPending ? '#F97316' : '#86EFAC' ?>;">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:14px;">
      <div>
        <div class="subtle">Order Reference</div>
        <h2 style="margin:2px 0;font-size:26px;"><?= htmlspecialchars($orderRef) ?></h2>
        <div class="subtle"><?= htmlspecialchars($selectedOrder['traveler_name']) ?> (<?= htmlspecialchars($selectedOrder['traveler_phone']) ?>) &middot; <?= htmlspecialchars($selectedOrder['restaurant_name']) ?></div>
      </div>
      <div style="text-align:right;">
        <span class="badge badge-<?= htmlspecialchars($selectedOrder['status']) ?>"><?= $isPending ? 'Pending Approval' : ucfirst(str_replace('_', ' ', $selectedOrder['status'])) ?></span>
        <div style="font-size:24px;font-weight:700;margin-top:6px;">K<?= number_format((float) $selectedOrder['total_amount'], 2) ?></div>
      </div>
    </div>

    <table style="margin-bottom:16px;">
      <thead><tr><th>Item</th><th>Qty</th><th>Total</th></tr></thead>
      <tbody>
        <?php foreach ($selectedItems as $it): ?>
          <tr><td style="text-transform:capitalize;"><?= htmlspecialchars($it['item_name']) ?></td><td><?= (int) $it['quantity'] ?></td><td>K<?= number_format((float) $it['line_total'], 2) ?></td></tr>
        <?php endforeach; ?>
        <tr><td colspan="2" class="subtle">Delivery Fee</td><td>K<?= number_format((float) $selectedOrder['fee_amount'], 2) ?></td></tr>
              <?php if ((float) ($selectedOrder['platform_fee'] ?? 0) > 0): ?>
                <tr><td colspan="2" class="subtle">Platform Fee</td><td>K<?= number_format((float) $selectedOrder['platform_fee'], 2) ?></td></tr>
              <?php endif; ?>
              <?php if ((float) ($selectedOrder['bag_fee'] ?? 0) > 0): ?>
                <tr><td colspan="2" class="subtle">Plastic Bags (<?= (int) $selectedOrder['bag_count'] ?>)</td><td>K<?= number_format((float) $selectedOrder['bag_fee'], 2) ?></td></tr>
              <?php endif; ?>
        <tr><td colspan="2"><strong>Grand Total</strong></td><td><strong>K<?= number_format((float) $selectedOrder['total_amount'], 2) ?></strong></td></tr>
      </tbody>
    </table>

    <?php if ($isPending): ?>
      <form method="post" style="background:#FFF7ED;border:1px solid #FED7AA;border-radius:12px;padding:16px;">
        <input type="hidden" name="order_id" value="<?= htmlspecialchars($selectedOrder['id']) ?>">
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;">
          <div class="form-row">
            <label for="employee_pin">Employee PIN *</label>
            <input type="password" id="employee_pin" name="employee_pin" inputmode="numeric" pattern="[0-9]{4,8}" required placeholder="Your 4–8 digit PIN">
          </div>
          <div class="form-row">
            <label for="confirm_approval_code">Approval Code (from Email) *</label>
            <input type="text" id="confirm_approval_code" name="confirm_approval_code" required placeholder="BN-XXXXXX" style="text-transform:uppercase;font-weight:700;">
          </div>
          <div class="form-row">
            <label for="payment_reference">MoMo Ref (optional)</label>
            <input type="text" id="payment_reference" name="payment_reference" placeholder="Optional note">
          </div>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;">
          <button type="submit" name="action" value="approve" class="btn" style="background:#15803D;color:#fff;">Approve &amp; Send to Restaurant</button>
          <button type="submit" name="action" value="resend_code" class="btn btn-outline" formnovalidate>Resend Code</button>
          <button type="submit" name="action" value="reject" class="btn btn-outline" style="color:#DC2626;border-color:#FCA5A5;" formnovalidate onclick="return confirm('Cancel this order?')">Cancel Order</button>
        </div>
      </form>
    <?php else: ?>
      <div style="background:#DCFCE7;border:1px solid #86EFAC;color:#14532D;border-radius:10px;padding:12px;">
        <strong><?= ucfirst(str_replace('_', ' ', $selectedOrder['status'])) ?></strong>
        <?php if ($selectedOrder['approved_by_name']): ?> by <?= htmlspecialchars($selectedOrder['approved_by_name']) ?><?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<div class="card">
  <h2 style="margin-top:0;font-size:17px;">Pending Approval Queue (<?= count($pendingOrders) ?>)</h2>
  <table>
    <thead><tr><th>Order Ref</th><th>Customer</th><th>Restaurant &amp; Stop</th><th>Total</th><th>Action</th></tr></thead>
    <tbody>
      <?php foreach ($pendingOrders as $po): ?>
        <tr>
          <td><strong>#<?= strtoupper(substr($po['id'], 0, 8)) ?></strong><br><span class="subtle"><?= date('H:i, d M', strtotime($po['created_at'])) ?></span></td>
          <td><?= htmlspecialchars($po['traveler_name']) ?><br><span class="subtle"><?= htmlspecialchars($po['traveler_phone']) ?></span></td>
          <td><span style="text-transform:capitalize;"><?= htmlspecialchars($po['restaurant_name']) ?></span><br><span class="subtle"><?= htmlspecialchars($po['stop_name']) ?></span></td>
          <td><strong>K<?= number_format((float) $po['total_amount'], 2) ?></strong></td>
          <td><a href="approve_order.php?order_id=<?= rawurlencode($po['id']) ?>" class="btn">Approve</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$pendingOrders): ?><tr><td colspan="5" class="subtle">No pending orders.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
