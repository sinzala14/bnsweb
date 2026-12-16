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
            $userStmt = $pdo->prepare(
                "INSERT INTO users (full_name, phone, email, password_hash, role) VALUES (?, ?, ?, ?, 'vendor') RETURNING id"
            );
            $userStmt->execute([
                $_POST['owner_name'], $_POST['owner_phone'], $_POST['owner_email'],
                password_hash($_POST['temp_password'], PASSWORD_BCRYPT),
            ]);
            $ownerId = $userStmt->fetchColumn();

            $restStmt = $pdo->prepare(
                "INSERT INTO restaurants (owner_user_id, name, description, stop_id, avg_prep_minutes, station_location, approval_status)
                 VALUES (?, ?, ?, ?, ?, ?, 'approved')"
            );
            $restStmt->execute([
                $ownerId, $_POST['restaurant_name'], $_POST['description'] ?: null,
                $_POST['stop_id'], $_POST['avg_prep_minutes'] ?: 15, $_POST['station_location'] ?? 0,
            ]);
            $pdo->commit();
            $message = 'Vendor "' . $_POST['restaurant_name'] . '" onboarded successfully.';
        } catch (Exception $e) {
            $pdo->rollBack();
            $message = 'Error: ' . $e->getMessage();
        }
    } elseif ($form === 'update_vendor') {
        $pdo->prepare('UPDATE restaurants SET name = ?, description = ?, stop_id = ?, avg_prep_minutes = ?, station_location = ? WHERE id = ?')
            ->execute([$_POST['name'], $_POST['description'] ?: null, $_POST['stop_id'], $_POST['avg_prep_minutes'] ?: 15, $_POST['station_location'] ?? 0, $_POST['restaurant_id']]);
        $message = 'Vendor updated.';
    } elseif ($form === 'toggle_freeze') {
        // Freezing a vendor freezes the owner's account, blocking their login immediately.
        $pdo->prepare('UPDATE users SET is_frozen = NOT is_frozen WHERE id = (SELECT owner_user_id FROM restaurants WHERE id = ?)')
            ->execute([$_POST['restaurant_id']]);
        $message = 'Vendor account status updated.';
    } elseif ($form === 'delete_vendor') {
        // Deletes the restaurant only; the owner's user account is kept
        // (in case they run other restaurants) but can be frozen from Users.
        $pdo->prepare('DELETE FROM restaurants WHERE id = ?')->execute([$_POST['restaurant_id']]);
        $message = 'Vendor deleted.';
    }
}

$vendors = $pdo->query(
    "SELECT r.id, r.name, r.description, r.is_open, r.avg_prep_minutes, r.stop_id, r.approval_status, r.station_location,
            s.name AS stop_name, u.id AS owner_id, u.full_name AS owner_name, u.phone AS owner_phone, u.is_frozen
     FROM restaurants r JOIN stops s ON s.id = r.stop_id JOIN users u ON u.id = r.owner_user_id ORDER BY r.name"
)->fetchAll();
$stops = $pdo->query('SELECT id, name FROM stops ORDER BY name')->fetchAll();

$pageTitle = 'Vendors â€” BusNstay Admin';
$active = 'vendors';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Vendors</h1></div>
<p class="subtle" style="margin-bottom:24px;">Onboard restaurants and manage which stop they serve.</p>

<?php if ($message): ?><div class="card" style="border-color:var(--yellow);"><?= htmlspecialchars($message) ?></div><?php endif; ?>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Onboard a new vendor</h2>
  <form method="post">
    <input type="hidden" name="form" value="new_vendor">
    <div class="form-row"><label>Restaurant name</label><input type="text" name="restaurant_name" required></div>
    <div class="form-row"><label>Description</label><textarea name="description" rows="2"></textarea></div>
    <div class="form-row">
      <label>Serves stop</label>
      <select name="stop_id" required>
        <?php foreach ($stops as $s): ?><option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['name']) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="form-row"><label>Average prep time (minutes)</label><input type="number" name="avg_prep_minutes" value="15" min="1"></div>
    <div class="form-row">
      <label>Station location</label>
      <select name="station_location">
        <option value="0">Inside the bus station (pickup â€” K10 fee)</option>
        <option value="1">Outside the bus station (delivery â€” K30 fee)</option>
      </select>
    </div>
    <div class="form-row"><label>Owner full name</label><input type="text" name="owner_name" required></div>
    <div class="form-row"><label>Owner email (login)</label><input type="email" name="owner_email" required></div>
    <div class="form-row"><label>Owner phone (contact only)</label><input type="text" name="owner_phone" required></div>
    <div class="form-row"><label>Temporary password</label><input type="text" name="temp_password" required></div>
    <button type="submit" class="btn">Onboard vendor</button>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">All vendors (<?= count($vendors) ?>)</h2>
  <table>
    <thead><tr><th>Restaurant</th><th>Stop</th><th>Owner</th><th>Prep time</th><th>Location</th><th>Open</th><th>Account</th><th></th></tr></thead>
    <tbody>
      <?php foreach ($vendors as $v): ?>
      <tr>
        <td><?= htmlspecialchars($v['name']) ?></td>
        <td><?= htmlspecialchars($v['stop_name']) ?></td>
        <td><?= htmlspecialchars($v['owner_name']) ?><br><span class="subtle"><?= htmlspecialchars($v['owner_phone']) ?></span></td>
        <td><?= $v['avg_prep_minutes'] ?> min</td>
        <td class="subtle"><?= $v['station_location'] == 0 ? 'Pickup (K10)' : 'Delivery (K30)' ?></td>
        <td><span class="badge badge-<?= $v['is_open'] ? 'picked_up' : 'cancelled' ?>"><?= $v['is_open'] ? 'Open' : 'Closed' ?></span></td>
        <td><span class="badge badge-<?= $v['is_frozen'] ? 'cancelled' : 'picked_up' ?>"><?= $v['is_frozen'] ? 'Frozen' : 'Active' ?></span></td>
        <td style="white-space:nowrap;">
          <button type="button" class="btn btn-outline" style="padding:4px 10px;font-size:12px;" onclick="document.getElementById('edit-<?= $v['id'] ?>').style.display='table-row'">Edit</button>
          <form method="post" style="display:inline;">
            <input type="hidden" name="form" value="toggle_freeze"><input type="hidden" name="restaurant_id" value="<?= $v['id'] ?>">
            <button type="submit" class="btn btn-outline" style="padding:4px 10px;font-size:12px;"><?= $v['is_frozen'] ? 'Unfreeze' : 'Freeze' ?></button>
          </form>
          <form method="post" style="display:inline;" onsubmit="return confirm('Delete this vendor? This cannot be undone.');">
            <input type="hidden" name="form" value="delete_vendor"><input type="hidden" name="restaurant_id" value="<?= $v['id'] ?>">
            <button type="submit" class="btn btn-danger" style="padding:4px 10px;font-size:12px;">Delete</button>
          </form>
        </td>
      </tr>
      <tr id="edit-<?= $v['id'] ?>" style="display:none;background:var(--cream);">
        <td colspan="8">
          <form method="post" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;padding:10px 0;">
            <input type="hidden" name="form" value="update_vendor"><input type="hidden" name="restaurant_id" value="<?= $v['id'] ?>">
            <div class="form-row" style="margin:0;"><label>Name</label><input type="text" name="name" value="<?= htmlspecialchars($v['name']) ?>"></div>
            <div class="form-row" style="margin:0;">
              <label>Stop</label>
              <select name="stop_id">
                <?php foreach ($stops as $s): ?><option value="<?= $s['id'] ?>" <?= $s['id'] === $v['stop_id'] ? 'selected' : '' ?>><?= htmlspecialchars($s['name']) ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="form-row" style="margin:0;"><label>Prep time</label><input type="number" name="avg_prep_minutes" value="<?= $v['avg_prep_minutes'] ?>" style="width:80px;"></div>
            <div class="form-row" style="margin:0;">
              <label>Location</label>
              <select name="station_location">
                <option value="0" <?= $v['station_location'] == 0 ? 'selected' : '' ?>>Inside (pickup)</option>
                <option value="1" <?= $v['station_location'] == 1 ? 'selected' : '' ?>>Outside (delivery)</option>
              </select>
            </div>
            <button type="submit" class="btn">Save</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$vendors): ?><tr><td colspan="8" class="subtle">No vendors yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
