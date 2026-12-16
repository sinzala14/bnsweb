<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();
$pdo = admin_db();

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form = $_POST['form'] ?? 'new_vendor';

    if ($form === 'new_vendor') {
        try {
            $pdo->beginTransaction();
            $ownerEmail = trim($_POST['owner_email'] ?? '');
            $ownerName  = trim($_POST['owner_name'] ?? '');
            $ownerPhone = trim($_POST['owner_phone'] ?? '');
            $tempPass   = $_POST['temp_password'] ?? '';

            if ($ownerEmail !== '' && $ownerPhone !== '') {
                $existing = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(?) OR phone = ? LIMIT 1');
                $existing->execute([$ownerEmail, $ownerPhone]);
                $ownerId = $existing->fetchColumn();
                if (!$ownerId) {
                    $userStmt = $pdo->prepare(
                        "INSERT INTO users (full_name, phone, email, password_hash, role) VALUES (?, ?, ?, ?, 'vendor') RETURNING id"
                    );
                    $userStmt->execute([
                        $ownerName ?: $_POST['restaurant_name'],
                        $ownerPhone,
                        $ownerEmail,
                        password_hash($tempPass ?: bin2hex(random_bytes(8)), PASSWORD_BCRYPT),
                    ]);
                    $ownerId = $userStmt->fetchColumn();
                }
            } else {
                // Admin-managed restaurant: attach directly to logged-in admin account
                $ownerId = $_SESSION['admin_id'];
            }

            $restStmt = $pdo->prepare(
                "INSERT INTO restaurants (owner_user_id, name, description, stop_id, avg_prep_minutes, station_location, is_open, approval_status)
                 VALUES (?, ?, ?, ?, ?, ?, true, 'approved')"
            );
            $restStmt->execute([
                $ownerId,
                trim($_POST['restaurant_name']),
                trim($_POST['description'] ?? '') ?: null,
                $_POST['stop_id'],
                (int) ($_POST['avg_prep_minutes'] ?: 15),
                (int) ($_POST['station_location'] ?? 1),
            ]);
            $pdo->commit();
            $message = 'Restaurant "' . trim($_POST['restaurant_name']) . '" added and live on the ordering web.';
        } catch (Exception $e) {
            $pdo->rollBack();
            $message = 'Error: ' . $e->getMessage();
        }
    } elseif ($form === 'update_vendor') {
        $pdo->prepare('UPDATE restaurants SET name = ?, description = ?, stop_id = ?, avg_prep_minutes = ?, station_location = ? WHERE id = ?')
            ->execute([
                trim($_POST['name']),
                trim($_POST['description'] ?? '') ?: null,
                $_POST['stop_id'],
                (int) ($_POST['avg_prep_minutes'] ?: 15),
                (int) ($_POST['station_location'] ?? 1),
                $_POST['restaurant_id'],
            ]);
        $message = 'Restaurant updated.';
    } elseif ($form === 'toggle_open') {
        $pdo->prepare('UPDATE restaurants SET is_open = NOT is_open WHERE id = ?')
            ->execute([$_POST['restaurant_id']]);
        $message = 'Restaurant open/closed status updated.';
    } elseif ($form === 'toggle_freeze') {
        $pdo->prepare('UPDATE users SET is_frozen = NOT is_frozen WHERE id = (SELECT owner_user_id FROM restaurants WHERE id = ?) AND role != \'admin\'')
            ->execute([$_POST['restaurant_id']]);
        $message = 'Vendor account status updated.';
    } elseif ($form === 'delete_vendor') {
        $pdo->prepare('DELETE FROM restaurants WHERE id = ?')->execute([$_POST['restaurant_id']]);
        $message = 'Restaurant deleted.';
    }
}

$vendors = $pdo->query(
    "SELECT r.id, r.name, r.description, r.is_open, r.avg_prep_minutes, r.stop_id, r.approval_status, r.station_location,
            s.name AS stop_name, u.id AS owner_id, u.full_name AS owner_name, u.phone AS owner_phone, u.role AS owner_role, u.is_frozen
     FROM restaurants r JOIN stops s ON s.id = r.stop_id JOIN users u ON u.id = r.owner_user_id ORDER BY r.name"
)->fetchAll();
$stops = $pdo->query('SELECT id, name FROM stops ORDER BY sequence_no, name')->fetchAll();

$pageTitle = 'Restaurants — BusNstay Admin';
$active = 'vendors';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Restaurants &amp; Vendors</h1></div>
<p class="subtle" style="margin-bottom:24px;">Add restaurants directly (goes live immediately on the ordering web), toggle Open/Closed, edit details, or jump straight to their menu.</p>

<?php if ($message): ?><div class="card" style="border-color:var(--yellow);"><?= htmlspecialchars($message) ?></div><?php endif; ?>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Add a Restaurant</h2>
  <form method="post">
    <input type="hidden" name="form" value="new_vendor">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;">
      <div class="form-row"><label>Restaurant name *</label><input type="text" name="restaurant_name" required></div>
      <div class="form-row">
        <label>Serves stop *</label>
        <select name="stop_id" required>
          <?php foreach ($stops as $s): ?><option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['name']) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="form-row"><label>Avg prep time (min)</label><input type="number" name="avg_prep_minutes" value="15" min="1"></div>
      <div class="form-row">
        <label>Station location</label>
        <select name="station_location">
          <option value="1">Outside station (K30 delivery)</option>
          <option value="0">Inside station (K30 delivery)</option>
        </select>
      </div>
    </div>
    <div class="form-row"><label>Description (optional)</label><textarea name="description" rows="2"></textarea></div>

    <details style="margin-bottom:14px;">
      <summary style="cursor:pointer;font-size:13px;font-weight:600;color:var(--muted);">Optional: Create separate vendor app login (leave blank for admin-managed restaurant)</summary>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin-top:10px;">
        <div class="form-row"><label>Owner full name</label><input type="text" name="owner_name"></div>
        <div class="form-row"><label>Owner email (login)</label><input type="email" name="owner_email"></div>
        <div class="form-row"><label>Owner phone</label><input type="text" name="owner_phone"></div>
        <div class="form-row"><label>Temporary password</label><input type="text" name="temp_password"></div>
      </div>
    </details>

    <button type="submit" class="btn">Add Restaurant</button>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">All Restaurants (<?= count($vendors) ?>)</h2>
  <table>
    <thead><tr><th>Restaurant</th><th>Stop</th><th>Owner</th><th>Prep</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
      <?php foreach ($vendors as $v): ?>
      <tr>
        <td><strong><?= htmlspecialchars($v['name']) ?></strong><?php if (!empty($v['description'])): ?><br><span class="subtle"><?= htmlspecialchars($v['description']) ?></span><?php endif; ?></td>
        <td><?= htmlspecialchars($v['stop_name']) ?></td>
        <td><?= htmlspecialchars($v['owner_name']) ?><br><span class="subtle"><?= htmlspecialchars($v['owner_phone']) ?></span></td>
        <td><?= (int) $v['avg_prep_minutes'] ?>m</td>
        <td>
          <span class="badge badge-<?= $v['is_open'] ? 'picked_up' : 'cancelled' ?>"><?= $v['is_open'] ? 'Open' : 'Closed' ?></span>
          <?php if ($v['is_frozen']): ?><span class="badge badge-cancelled">Frozen</span><?php endif; ?>
        </td>
        <td style="white-space:nowrap;">
          <a href="menu_items.php?restaurant_id=<?= rawurlencode($v['id']) ?>" class="btn" style="padding:4px 10px;font-size:12px;">Menu</a>
          <form method="post" style="display:inline;">
            <input type="hidden" name="form" value="toggle_open"><input type="hidden" name="restaurant_id" value="<?= $v['id'] ?>">
            <button type="submit" class="btn btn-outline" style="padding:4px 10px;font-size:12px;"><?= $v['is_open'] ? 'Close' : 'Open' ?></button>
          </form>
          <button type="button" class="btn btn-outline" style="padding:4px 10px;font-size:12px;" onclick="const r=document.getElementById('edit-<?= $v['id'] ?>');r.style.display=r.style.display==='table-row'?'none':'table-row'">Edit</button>
          <?php if ($v['owner_role'] !== 'admin'): ?>
            <form method="post" style="display:inline;">
              <input type="hidden" name="form" value="toggle_freeze"><input type="hidden" name="restaurant_id" value="<?= $v['id'] ?>">
              <button type="submit" class="btn btn-outline" style="padding:4px 10px;font-size:12px;"><?= $v['is_frozen'] ? 'Unfreeze' : 'Freeze' ?></button>
            </form>
          <?php endif; ?>
          <form method="post" style="display:inline;" onsubmit="return confirm('Delete this restaurant? This cannot be undone.');">
            <input type="hidden" name="form" value="delete_vendor"><input type="hidden" name="restaurant_id" value="<?= $v['id'] ?>">
            <button type="submit" class="btn btn-danger" style="padding:4px 10px;font-size:12px;">Delete</button>
          </form>
        </td>
      </tr>
      <tr id="edit-<?= $v['id'] ?>" style="display:none;background:var(--cream);">
        <td colspan="6">
          <form method="post" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;padding:10px 0;">
            <input type="hidden" name="form" value="update_vendor"><input type="hidden" name="restaurant_id" value="<?= $v['id'] ?>">
            <div class="form-row" style="margin:0;"><label>Name</label><input type="text" name="name" value="<?= htmlspecialchars($v['name']) ?>" required></div>
            <div class="form-row" style="margin:0;"><label>Description</label><input type="text" name="description" value="<?= htmlspecialchars($v['description'] ?? '') ?>"></div>
            <div class="form-row" style="margin:0;">
              <label>Stop</label>
              <select name="stop_id">
                <?php foreach ($stops as $s): ?><option value="<?= $s['id'] ?>" <?= $s['id'] === $v['stop_id'] ? 'selected' : '' ?>><?= htmlspecialchars($s['name']) ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="form-row" style="margin:0;"><label>Prep (min)</label><input type="number" name="avg_prep_minutes" value="<?= (int) $v['avg_prep_minutes'] ?>" style="width:80px;"></div>
            <button type="submit" class="btn">Save</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$vendors): ?><tr><td colspan="6" class="subtle">No restaurants yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
