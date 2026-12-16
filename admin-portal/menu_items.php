<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();
$pdo = admin_db();

// Shared uploads folder at the project root â€” also served by the API
// backend at /uploads/... (see backend/index.php) so both the traveler
// app and the web demo can load these images.
$uploadsDir = realpath(__DIR__ . '/..') . '/uploads/menu';
if (!is_dir($uploadsDir)) mkdir($uploadsDir, 0755, true);

$message = '';
$messageIsError = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['form'] ?? '') === 'new_item') {
        // Price is set once here at creation and is intentionally NOT
        // editable afterwards â€” there is no "update price" action anywhere
        // in this admin portal by design.
        $imageUrl = null;
        $imageError = null;
        if (!empty($_FILES['image']['name'])) {
            if ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
                $imageError = 'Photo upload failed (upload error code ' . $_FILES['image']['error'] . ') â€” item was still added without a photo.';
            } else {
                $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
                // jfif covers photos saved by Windows; heic/heif are iPhone's
                // default format and can't be safely converted here, so we
                // reject those with a clear message instead of failing silently.
                if (in_array($ext, ['heic', 'heif'])) {
                    $imageError = 'iPhone photos in HEIC format aren\'t supported yet â€” in your phone\'s camera settings, switch to "Most Compatible" (JPG) format, or edit the photo and re-save/export it as JPG before uploading. Item was still added without a photo.';
                } elseif (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'jfif'])) {
                    $imageError = 'That file type (.' . htmlspecialchars($ext) . ') isn\'t supported â€” use JPG, PNG, WEBP, or GIF. Item was still added without a photo.';
                } else {
                    $filename = bin2hex(random_bytes(8)) . '.' . $ext;
                    if (move_uploaded_file($_FILES['image']['tmp_name'], "$uploadsDir/$filename")) {
                        $imageUrl = '/uploads/menu/' . $filename;
                    } else {
                        $imageError = 'Photo upload failed unexpectedly â€” item was still added without a photo.';
                    }
                }
            }
        }

        $pdo->prepare(
            'INSERT INTO menu_items (restaurant_id, name, description, price, category, is_featured, image_url)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $_POST['restaurant_id'], $_POST['name'], $_POST['description'] ?: null, $_POST['price'],
            in_array($_POST['category'] ?? '', ['food', 'drink']) ? $_POST['category'] : 'food',
            isset($_POST['is_featured']) ? 't' : 'f',
            $imageUrl,
        ]);
        if ($imageError) {
            $message = $imageError;
            $messageIsError = true;
        } else {
            $message = 'Menu item added.';
        }
    } elseif (($_POST['form'] ?? '') === 'toggle_item') {
        $pdo->prepare('UPDATE menu_items SET is_available = NOT is_available WHERE id = ?')
            ->execute([$_POST['item_id']]);
        $message = 'Item availability updated.';
    } elseif (($_POST['form'] ?? '') === 'toggle_featured') {
        $pdo->prepare('UPDATE menu_items SET is_featured = NOT is_featured WHERE id = ?')
            ->execute([$_POST['item_id']]);
        $message = 'Featured status updated.';
    } elseif (($_POST['form'] ?? '') === 'delete_item') {
        $pdo->prepare('DELETE FROM menu_items WHERE id = ?')->execute([$_POST['item_id']]);
        $message = 'Item deleted.';
    }
}

$restaurants = $pdo->query('SELECT id, name FROM restaurants ORDER BY name')->fetchAll();
$selectedRestaurantId = $_GET['restaurant_id'] ?? ($restaurants[0]['id'] ?? null);

$items = [];
if ($selectedRestaurantId) {
    $stmt = $pdo->prepare('SELECT * FROM menu_items WHERE restaurant_id = ? ORDER BY category, name');
    $stmt->execute([$selectedRestaurantId]);
    $items = $stmt->fetchAll();
}

$pageTitle = 'Menu Items â€” BusNstay Admin';
$active = 'menu_items';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Menu Items</h1></div>
<p class="subtle" style="margin-bottom:20px;">Add dishes and drinks to a restaurant's menu, with a photo travelers see in the app. Prices are set once here and can't be edited afterwards â€” add a new item instead if a price changes.</p>

<?php if ($message): ?><div class="card" style="border-color:<?= $messageIsError ? '#E8590C' : 'var(--yellow)' ?>;<?= $messageIsError ? ' color:#A33;' : '' ?>"><?= htmlspecialchars($message) ?></div><?php endif; ?>

<?php if (!$restaurants): ?>
  <div class="card">No restaurants yet â€” <a href="vendors.php">onboard a vendor</a> first.</div>
<?php else: ?>

<div class="card">
  <form method="get" style="display:flex;gap:10px;align-items:flex-end;">
    <div class="form-row" style="margin:0;flex:1;">
      <label>Restaurant</label>
      <select name="restaurant_id" onchange="this.form.submit()">
        <?php foreach ($restaurants as $r): ?>
          <option value="<?= $r['id'] ?>" <?= $r['id'] === $selectedRestaurantId ? 'selected' : '' ?>><?= htmlspecialchars($r['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Add a menu item</h2>
  <form method="post" enctype="multipart/form-data">
    <input type="hidden" name="form" value="new_item">
    <input type="hidden" name="restaurant_id" value="<?= $selectedRestaurantId ?>">
    <div class="form-row"><label>Name</label><input type="text" name="name" required></div>
    <div class="form-row"><label>Description</label><textarea name="description" rows="2"></textarea></div>
    <div class="form-row"><label>Price (ZMW)</label><input type="number" name="price" step="0.01" min="0" required></div>
    <div class="form-row">
      <label>Category</label>
      <select name="category">
        <option value="food">Food</option>
        <option value="drink">Drink</option>
      </select>
    </div>
    <div class="form-row"><label>Photo</label><input type="file" name="image" accept="image/png,image/jpeg,image/webp,image/gif"><p class="subtle" style="margin:4px 0 0;">JPG, PNG, WEBP, or GIF. iPhone photos: switch your camera to "Most Compatible" format first, or they'll be rejected.</p></div>
    <div class="form-row" style="flex-direction:row;align-items:center;gap:8px;">
      <input type="checkbox" name="is_featured" id="is_featured" style="width:auto;">
      <label for="is_featured" style="margin:0;text-transform:none;font-weight:500;">Feature on the Home screen ("Today's Specials")</label>
    </div>
    <button type="submit" class="btn">Add item</button>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Menu (<?= count($items) ?>)</h2>
  <table>
    <thead><tr><th>Photo</th><th>Name</th><th>Category</th><th>Price</th><th>Status</th><th>Featured</th><th></th><th></th></tr></thead>
    <tbody>
      <?php foreach ($items as $i): ?>
      <tr>
        <td>
          <?php if ($i['image_url']): ?>
            <img src="image.php?file=<?= rawurlencode(basename($i['image_url'])) ?>" alt="" style="width:44px;height:44px;object-fit:cover;border-radius:8px;">
          <?php else: ?>
            <div style="width:44px;height:44px;border-radius:8px;background:var(--yellow-soft);"></div>
          <?php endif; ?>
        </td>
        <td><?= htmlspecialchars($i['name']) ?><br><span class="subtle"><?= htmlspecialchars($i['description'] ?? '') ?></span></td>
        <td class="subtle" style="text-transform:capitalize;"><?= htmlspecialchars($i['category']) ?></td>
        <td>K<?= number_format($i['price'], 2) ?></td>
        <td><span class="badge badge-<?= $i['is_available'] ? 'picked_up' : 'cancelled' ?>"><?= $i['is_available'] ? 'Available' : 'Hidden' ?></span></td>
        <td>
          <form method="post" style="margin:0;">
            <input type="hidden" name="form" value="toggle_featured">
            <input type="hidden" name="item_id" value="<?= $i['id'] ?>">
            <button type="submit" class="btn btn-outline" style="padding:4px 10px;font-size:12px;"><?= $i['is_featured'] ? 'â˜… Featured' : 'Feature it' ?></button>
          </form>
        </td>
        <td>
          <form method="post" style="margin:0;">
            <input type="hidden" name="form" value="toggle_item">
            <input type="hidden" name="item_id" value="<?= $i['id'] ?>">
            <button type="submit" class="btn btn-outline" style="padding:4px 10px;font-size:12px;"><?= $i['is_available'] ? 'Hide' : 'Show' ?></button>
          </form>
        </td>
        <td>
          <form method="post" style="margin:0;" onsubmit="return confirm('Delete this menu item?');">
            <input type="hidden" name="form" value="delete_item">
            <input type="hidden" name="item_id" value="<?= $i['id'] ?>">
            <button type="submit" class="btn btn-danger" style="padding:4px 10px;font-size:12px;">Delete</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$items): ?><tr><td colspan="8" class="subtle">No items yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
