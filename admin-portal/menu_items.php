<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();
$pdo = admin_db();

$uploadsDir = realpath(__DIR__ . '/..') . '/uploads/menu';
if (!is_dir($uploadsDir)) mkdir($uploadsDir, 0755, true);

function handle_menu_photo_upload(string $fieldName, string $uploadsDir, ?string &$errorOut): ?string {
    $errorOut = null;
    if (empty($_FILES[$fieldName]['name'])) {
        return null;
    }
    if ($_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) {
        $errorOut = 'Photo upload failed (code ' . $_FILES[$fieldName]['error'] . ').';
        return null;
    }
    $ext = strtolower(pathinfo($_FILES[$fieldName]['name'], PATHINFO_EXTENSION));
    if (in_array($ext, ['heic', 'heif'], true)) {
        $errorOut = 'HEIC photos are not supported — please upload JPG, PNG, WEBP, or GIF.';
        return null;
    }
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'jfif'], true)) {
        $errorOut = 'Unsupported file type (.' . htmlspecialchars($ext) . '). Use JPG, PNG, WEBP, or GIF.';
        return null;
    }
    $filename = bin2hex(random_bytes(8)) . '.' . $ext;
    if (move_uploaded_file($_FILES[$fieldName]['tmp_name'], "$uploadsDir/$filename")) {
        return '/uploads/menu/' . $filename;
    }
    $errorOut = 'Photo upload failed unexpectedly.';
    return null;
}

$message = '';
$messageIsError = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form = $_POST['form'] ?? '';
    if ($form === 'new_item') {
        $imageError = null;
        $imageUrl = handle_menu_photo_upload('image', $uploadsDir, $imageError);

        $pdo->prepare(
            "INSERT INTO menu_items (restaurant_id, name, description, price, category, is_featured, is_available, approval_status, image_url)
             VALUES (?, ?, ?, ?, ?, ?, true, 'approved', ?)"
        )->execute([
            $_POST['restaurant_id'],
            trim($_POST['name']),
            trim($_POST['description'] ?? '') ?: null,
            (float) $_POST['price'],
            in_array($_POST['category'] ?? '', ['food', 'drink', 'extra'], true) ? $_POST['category'] : 'food',
            isset($_POST['is_featured']) ? 't' : 'f',
            $imageUrl,
        ]);
        if ($imageError) {
            $message = 'Menu item added, but photo warning: ' . $imageError;
            $messageIsError = true;
        } else {
            $message = 'Menu item added and live on the ordering web.';
        }
    } elseif ($form === 'update_item') {
        $imageError = null;
        $newImageUrl = handle_menu_photo_upload('image', $uploadsDir, $imageError);
        if ($newImageUrl !== null) {
            $pdo->prepare(
                'UPDATE menu_items SET name = ?, description = ?, price = ?, category = ?, image_url = ? WHERE id = ?'
            )->execute([
                trim($_POST['name']),
                trim($_POST['description'] ?? '') ?: null,
                (float) $_POST['price'],
                in_array($_POST['category'] ?? '', ['food', 'drink', 'extra'], true) ? $_POST['category'] : 'food',
                $newImageUrl,
                $_POST['item_id'],
            ]);
        } else {
            $pdo->prepare(
                'UPDATE menu_items SET name = ?, description = ?, price = ?, category = ? WHERE id = ?'
            )->execute([
                trim($_POST['name']),
                trim($_POST['description'] ?? '') ?: null,
                (float) $_POST['price'],
                in_array($_POST['category'] ?? '', ['food', 'drink', 'extra'], true) ? $_POST['category'] : 'food',
                $_POST['item_id'],
            ]);
        }
        $message = $imageError ? ('Item updated (photo skipped: ' . $imageError . ')') : 'Menu item updated.';
        $messageIsError = (bool) $imageError;
    } elseif ($form === 'toggle_item') {
        $pdo->prepare('UPDATE menu_items SET is_available = NOT is_available WHERE id = ?')
            ->execute([$_POST['item_id']]);
        $message = 'Item availability updated.';
    } elseif ($form === 'toggle_featured') {
        $pdo->prepare('UPDATE menu_items SET is_featured = NOT is_featured WHERE id = ?')
            ->execute([$_POST['item_id']]);
        $message = 'Featured status updated.';
    } elseif ($form === 'delete_item') {
        $pdo->prepare('DELETE FROM menu_items WHERE id = ?')->execute([$_POST['item_id']]);
        $message = 'Item deleted.';
    }
}

$restaurants = $pdo->query('SELECT id, name FROM restaurants ORDER BY name')->fetchAll();
$selectedRestaurantId = $_GET['restaurant_id'] ?? $_POST['restaurant_id'] ?? ($restaurants[0]['id'] ?? null);

$items = [];
if ($selectedRestaurantId) {
    $stmt = $pdo->prepare('SELECT * FROM menu_items WHERE restaurant_id = ? ORDER BY category, name');
    $stmt->execute([$selectedRestaurantId]);
    $items = $stmt->fetchAll();
}

$pageTitle = 'Menu Items — BusNstay | Admin';
$active = 'menu_items';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Menu Items</h1></div>
<p class="subtle" style="margin-bottom:20px;">Add, edit, feature, hide, or delete menu items for any restaurant. Items added here publish immediately to the ordering web.</p>

<?php if ($message): ?><div class="card" style="border-color:<?= $messageIsError ? '#E8590C' : 'var(--yellow)' ?>;<?= $messageIsError ? ' color:#A33;' : '' ?>"><?= htmlspecialchars($message) ?></div><?php endif; ?>

<?php if (!$restaurants): ?>
  <div class="card">No restaurants yet — <a href="vendors.php">add a restaurant</a> first.</div>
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
    <input type="hidden" name="restaurant_id" value="<?= htmlspecialchars($selectedRestaurantId) ?>">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;">
      <div class="form-row"><label>Name *</label><input type="text" name="name" required></div>
      <div class="form-row"><label>Price (ZMW) *</label><input type="number" name="price" step="0.01" min="0" required></div>
      <div class="form-row">
        <label>Category</label>
        <select name="category">
          <option value="food">Food</option>
          <option value="drink">Drink</option><option value="extra">Extra (e.g. extra chips)</option>
        </select>
      </div>
      <div class="form-row"><label>Photo</label><input type="file" name="image" accept="image/png,image/jpeg,image/webp,image/gif"></div>
    </div>
    <div class="form-row"><label>Description</label><textarea name="description" rows="2"></textarea></div>
    <div class="form-row" style="flex-direction:row;align-items:center;gap:8px;">
      <input type="checkbox" name="is_featured" id="is_featured" style="width:auto;">
      <label for="is_featured" style="margin:0;text-transform:none;font-weight:500;">Feature as Special</label>
    </div>
    <button type="submit" class="btn">Add item</button>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Menu (<?= count($items) ?>)</h2>
  <table>
    <thead><tr><th>Photo</th><th>Name</th><th>Category</th><th>Price</th><th>Status</th><th>Actions</th></tr></thead>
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
        <td><strong><?= htmlspecialchars($i['name']) ?></strong><?php if (!empty($i['description'])): ?><br><span class="subtle"><?= htmlspecialchars($i['description']) ?></span><?php endif; ?></td>
        <td class="subtle" style="text-transform:capitalize;"><?= htmlspecialchars($i['category']) ?></td>
        <td>K<?= number_format((float) $i['price'], 2) ?></td>
        <td>
          <span class="badge badge-<?= $i['is_available'] ? 'picked_up' : 'cancelled' ?>"><?= $i['is_available'] ? 'Available' : 'Hidden' ?></span>
          <?php if ($i['is_featured']): ?><span class="badge badge-confirmed">Special</span><?php endif; ?>
        </td>
        <td><div class="actions-wrap">
          <button type="button" class="btn btn-outline btn-sm" onclick="const r=document.getElementById('edit-item-<?= $i['id'] ?>');r.style.display=r.style.display==='table-row'?'none':'table-row'">Edit</button>
          <form method="post" style="display:inline;">
            <input type="hidden" name="form" value="toggle_featured">
            <input type="hidden" name="restaurant_id" value="<?= htmlspecialchars($selectedRestaurantId) ?>">
            <input type="hidden" name="item_id" value="<?= $i['id'] ?>">
            <button type="submit" class="btn btn-outline btn-sm"><?= $i['is_featured'] ? 'Unfeature' : 'Feature' ?></button>
          </form>
          <form method="post" style="display:inline;">
            <input type="hidden" name="form" value="toggle_item">
            <input type="hidden" name="restaurant_id" value="<?= htmlspecialchars($selectedRestaurantId) ?>">
            <input type="hidden" name="item_id" value="<?= $i['id'] ?>">
            <button type="submit" class="btn btn-outline btn-sm"><?= $i['is_available'] ? 'Hide' : 'Show' ?></button>
          </form>
          <form method="post" style="display:inline;" onsubmit="return confirm('Delete this menu item?');">
            <input type="hidden" name="form" value="delete_item">
            <input type="hidden" name="restaurant_id" value="<?= htmlspecialchars($selectedRestaurantId) ?>">
            <input type="hidden" name="item_id" value="<?= $i['id'] ?>">
            <button type="submit" class="btn btn-danger btn-sm">Delete</button>
          </form>
        </div></td>
      </tr>
      <tr id="edit-item-<?= $i['id'] ?>" style="display:none;background:var(--cream);">
        <td colspan="6">
          <form method="post" enctype="multipart/form-data" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;padding:10px 0;">
            <input type="hidden" name="form" value="update_item">
            <input type="hidden" name="restaurant_id" value="<?= htmlspecialchars($selectedRestaurantId) ?>">
            <input type="hidden" name="item_id" value="<?= $i['id'] ?>">
            <div class="form-row" style="margin:0;"><label>Name</label><input type="text" name="name" value="<?= htmlspecialchars($i['name']) ?>" required></div>
            <div class="form-row" style="margin:0;"><label>Description</label><input type="text" name="description" value="<?= htmlspecialchars($i['description'] ?? '') ?>"></div>
            <div class="form-row" style="margin:0;"><label>Price</label><input type="number" step="0.01" min="0" name="price" value="<?= htmlspecialchars($i['price']) ?>" style="width:95px;" required></div>
            <div class="form-row" style="margin:0;">
              <label>Category</label>
              <select name="category">
                <option value="food" <?= $i['category'] === 'food' ? 'selected' : '' ?>>Food</option>
                <option value="drink" <?= $i['category'] === 'drink' ? 'selected' : '' ?>>Drink</option>
                    <option value="extra" <?= $i['category'] === 'extra' ? 'selected' : '' ?>>Extra</option>
              </select>
            </div>
            <div class="form-row" style="margin:0;"><label>New Photo (optional)</label><input type="file" name="image" accept="image/png,image/jpeg,image/webp,image/gif"></div>
            <button type="submit" class="btn">Save</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$items): ?><tr><td colspan="6" class="subtle">No items yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
