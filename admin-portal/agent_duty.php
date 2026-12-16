<?php
/**
 * Admin Console — Agent on Duty & Employee Approval PINs.
 * Every admin or agent who approves orders must have an Employee PIN set here.
 * When they open a WhatsApp approval link, they simply enter their Employee PIN
 * + the emailed Approval Code (no full login needed).
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login(false); // Full admin only
$pdo = admin_db();

$flash = '';
$flashIsError = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'set_duty_email') {
        $email = strtolower(trim($_POST['agent_email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $flash = 'Please enter a valid email address (or leave blank to pause ordering).';
            $flashIsError = true;
        } else {
            $pdo->prepare(
                "INSERT INTO system_settings (key, value, updated_by, updated_at)
                 VALUES ('agent_on_duty_email', ?, ?, now())
                 ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now()"
            )->execute([$email, $_SESSION['admin_id']]);

            $flash = $email !== ''
                ? 'Agent on Duty set to ' . $email . '. Customers can now place orders and approval codes will be emailed there.'
                : 'Agent on Duty cleared. Customer web checkout is now paused until an agent email is set.';
        }
    } elseif ($action === 'set_employee_pin') {
        $userId = $_POST['user_id'] ?? '';
        $pin    = trim($_POST['employee_pin'] ?? '');
        if (!$userId || !preg_match('/^[0-9]{4,8}$/', $pin)) {
            $flash = 'Employee PIN must be 4 to 8 digits.';
            $flashIsError = true;
        } else {
            $pinHash = password_hash($pin, PASSWORD_BCRYPT);
            $pdo->prepare("UPDATE users SET employee_pin_hash = ?, updated_at = now() WHERE id = ? AND role IN ('admin', 'agent')")
                ->execute([$pinHash, $userId]);
            $flash = 'Employee PIN updated successfully.';
        }
    } elseif ($action === 'create_agent') {
        $fullName = trim($_POST['full_name'] ?? '');
        $email    = strtolower(trim($_POST['email'] ?? ''));
        $phone    = trim($_POST['phone'] ?? '');
        $password = $_POST['password'] ?? '';
        $pin      = trim($_POST['employee_pin'] ?? '');

        if ($fullName === '' || $email === '' || $phone === '' || strlen($password) < 6) {
            $flash = 'Fill in name, email, phone, and password (min 6 characters).';
            $flashIsError = true;
        } elseif (!preg_match('/^[0-9]{4,8}$/', $pin)) {
            $flash = 'Employee PIN is required (4 to 8 digits).';
            $flashIsError = true;
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $flash = 'Enter a valid email address.';
            $flashIsError = true;
        } else {
            try {
                $hash    = password_hash($password, PASSWORD_BCRYPT);
                $pinHash = password_hash($pin, PASSWORD_BCRYPT);
                $stmt = $pdo->prepare(
                    "INSERT INTO users (full_name, phone, email, password_hash, employee_pin_hash, role, email_verified, email_verified_at)
                     VALUES (?, ?, ?, ?, ?, 'agent', true, now())
                     ON CONFLICT (email) DO UPDATE
                     SET full_name = EXCLUDED.full_name,
                         password_hash = EXCLUDED.password_hash,
                         employee_pin_hash = EXCLUDED.employee_pin_hash,
                         role = 'agent',
                         is_frozen = false,
                         email_verified = true"
                );
                $stmt->execute([$fullName, $phone, $email, $hash, $pinHash]);

                if (!empty($_POST['set_on_duty'])) {
                    $pdo->prepare(
                        "INSERT INTO system_settings (key, value, updated_by, updated_at)
                         VALUES ('agent_on_duty_email', ?, ?, now())
                         ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now()"
                    )->execute([$email, $_SESSION['admin_id']]);
                }
                $flash = 'Agent account & Employee PIN ready for ' . $email . (!empty($_POST['set_on_duty']) ? ' (set as Agent on Duty)!' : '.');
            } catch (Exception $e) {
                $flash = 'Could not save agent: ' . $e->getMessage();
                $flashIsError = true;
            }
        }
    } elseif ($action === 'toggle_agent_freeze') {
        $pdo->prepare("UPDATE users SET is_frozen = NOT is_frozen WHERE id = ? AND role = 'agent'")
            ->execute([$_POST['user_id'] ?? '']);
        $flash = 'Agent account status updated.';
    }
}

$currentDutyEmail = trim((string) ($pdo->query("SELECT value FROM system_settings WHERE key = 'agent_on_duty_email'")->fetchColumn() ?: ''));
$agents = $pdo->query("SELECT id, full_name, email, phone, role, is_frozen, (employee_pin_hash IS NOT NULL) AS has_pin FROM users WHERE role IN ('agent', 'admin') ORDER BY role DESC, full_name ASC")->fetchAll();

$pageTitle = 'Agent on Duty — BusNstay Admin';
$active = 'agent_duty';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Agent on Duty &amp; Employee PINs</h1></div>
<p class="subtle" style="margin-bottom:20px;">
  Every employee who approves orders via the WhatsApp link must have an <strong>Employee PIN</strong> (4–8 digits). Approval codes are emailed to the active Agent on Duty email below.
</p>

<?php if ($flash): ?>
  <div class="card" style="background:<?= $flashIsError ? '#FEE2E2' : '#DCFCE7' ?>;border-color:<?= $flashIsError ? '#FCA5A5' : '#86EFAC' ?>;color:<?= $flashIsError ? '#991B1B' : '#14532D' ?>;font-weight:600;">
    <?= htmlspecialchars($flash) ?>
  </div>
<?php endif; ?>

<div class="card" style="border:2px solid <?= $currentDutyEmail ? '#16A34A' : '#DC2626' ?>;">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:14px;">
    <div>
      <div class="subtle">Web Ordering Status</div>
      <h2 style="margin:2px 0;font-size:20px;color:<?= $currentDutyEmail ? '#15803D' : '#DC2626' ?>;">
        <?= $currentDutyEmail ? 'ACTIVE — Codes sent to ' . htmlspecialchars($currentDutyEmail) : 'PAUSED — No Agent Email Set' ?>
      </h2>
    </div>
    <span class="badge badge-<?= $currentDutyEmail ? 'picked_up' : 'cancelled' ?>">
      <?= $currentDutyEmail ? 'Accepting Orders' : 'Checkout Blocked' ?>
    </span>
  </div>

  <form method="post" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
    <input type="hidden" name="action" value="set_duty_email">
    <div class="form-row" style="margin:0;flex:1;min-width:260px;">
      <label for="agent_email">Agent on Duty Email (receives Approval Codes)</label>
      <input type="email" id="agent_email" name="agent_email" value="<?= htmlspecialchars($currentDutyEmail) ?>" placeholder="agent@boigrify.store">
    </div>
    <button type="submit" class="btn">Save Agent on Duty</button>
    <?php if ($currentDutyEmail): ?>
      <button type="submit" name="agent_email" value="" class="btn btn-outline" style="color:#DC2626;border-color:#FCA5A5;"
              onclick="return confirm('Clear Agent on Duty email? This will pause customer checkout immediately.')">
        Pause Ordering
      </button>
    <?php endif; ?>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Add Approving Agent (with Employee PIN)</h2>
  <form method="post">
    <input type="hidden" name="action" value="create_agent">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;">
      <div class="form-row"><label>Full Name *</label><input type="text" name="full_name" required placeholder="e.g. Kelvin Phiri"></div>
      <div class="form-row"><label>Email *</label><input type="email" name="email" required placeholder="agent@boigrify.store"></div>
      <div class="form-row"><label>Phone *</label><input type="text" name="phone" required placeholder="0977000111"></div>
      <div class="form-row"><label>Portal Password *</label><input type="text" name="password" required minlength="6" placeholder="Min 6 chars"></div>
      <div class="form-row"><label>Employee PIN (4–8 digits) *</label><input type="text" name="employee_pin" required pattern="[0-9]{4,8}" inputmode="numeric" placeholder="e.g. 4829"></div>
    </div>
    <div class="form-row" style="flex-direction:row;align-items:center;gap:8px;">
      <input type="checkbox" name="set_on_duty" id="set_on_duty" value="1" checked style="width:auto;">
      <label for="set_on_duty" style="margin:0;font-weight:500;">Immediately set as Agent on Duty</label>
    </div>
    <button type="submit" class="btn">Create Agent &amp; Set PIN</button>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Approvers &amp; Employee PINs (<?= count($agents) ?>)</h2>
  <table>
    <thead><tr><th>Employee</th><th>Role</th><th>PIN Status</th><th>Update Employee PIN</th><th>Duty / Status</th></tr></thead>
    <tbody>
      <?php foreach ($agents as $ag): ?>
        <?php $isOnDuty = ($currentDutyEmail !== '' && strtolower((string) $ag['email']) === strtolower($currentDutyEmail)); ?>
        <tr>
          <td>
            <strong><?= htmlspecialchars($ag['full_name']) ?></strong><br>
            <span class="subtle"><?= htmlspecialchars($ag['email'] ?: $ag['phone']) ?></span>
          </td>
          <td><span class="badge badge-<?= $ag['role'] === 'admin' ? 'confirmed' : 'preparing' ?>"><?= ucfirst($ag['role']) ?></span></td>
          <td>
            <?php if ($ag['has_pin']): ?>
              <span class="badge badge-picked_up">PIN Set</span>
            <?php else: ?>
              <span class="badge badge-cancelled">No PIN</span>
            <?php endif; ?>
          </td>
          <td>
            <form method="post" style="display:flex;gap:6px;align-items:center;">
              <input type="hidden" name="action" value="set_employee_pin">
              <input type="hidden" name="user_id" value="<?= htmlspecialchars($ag['id']) ?>">
              <input type="text" name="employee_pin" pattern="[0-9]{4,8}" inputmode="numeric" placeholder="New 4–8 digit PIN" required style="width:130px;padding:6px 8px;font-size:12px;">
              <button type="submit" class="btn btn-outline" style="padding:5px 10px;font-size:12px;">Save PIN</button>
            </form>
          </td>
          <td style="white-space:nowrap;">
            <?php if ($isOnDuty): ?>
              <span class="badge badge-picked_up">On Duty</span>
            <?php elseif (!empty($ag['email']) && !$ag['is_frozen']): ?>
              <form method="post" style="display:inline;">
                <input type="hidden" name="action" value="set_duty_email">
                <input type="hidden" name="agent_email" value="<?= htmlspecialchars($ag['email']) ?>">
                <button type="submit" class="btn" style="padding:4px 10px;font-size:12px;">Set On Duty</button>
              </form>
            <?php endif; ?>
            <?php if ($ag['role'] === 'agent'): ?>
              <form method="post" style="display:inline;">
                <input type="hidden" name="action" value="toggle_agent_freeze">
                <input type="hidden" name="user_id" value="<?= htmlspecialchars($ag['id']) ?>">
                <button type="submit" class="btn btn-outline" style="padding:4px 10px;font-size:12px;"><?= $ag['is_frozen'] ? 'Unfreeze' : 'Freeze' ?></button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
