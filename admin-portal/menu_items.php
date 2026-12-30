<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../backend/includes/menu_options.php';
admin_require_login();
$pdo = admin_db();
ensure_menu_options_schema($pdo);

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
        $sizeOptions  = build_size_options_from_post($_POST);
        $addonOptions = build_addon_options_from_post($_POST);
        $basePrice = (float) ($_POST['price'] ?? 0);
        if ($basePrice <= 0 && !empty($sizeOptions)) {
            $basePrice = (float) min(array_column($sizeOptions, 'price'));
        }

        $pdo->prepare(
            "INSERT INTO menu_items (restaurant_id, name, description, price, category, is_featured, is_available, approval_status, image_url, size_options, addon_options)
             VALUES (?, ?, ?, ?, ?, ?, true, 'approved', ?, ?::jsonb, ?::jsonb)"
        )->execute([
            $_POST['restaurant_id'],
            trim($_POST['name']),
            trim($_POST['description'] ?? '') ?: null,
            $basePrice,
            in_array($_POST['category'] ?? '', ['food', 'drink', 'extra'], true) ? $_POST['category'] : 'food',
            isset($_POST['is_featured']) ? 't' : 'f',
            $imageUrl,
            json_encode($sizeOptions),
            json_encode($addonOptions),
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
        $sizeOptions  = build_size_options_from_post($_POST);
        $addonOptions = build_addon_options_from_post($_POST);
        $basePrice = (float) ($_POST['price'] ?? 0);
        if ($basePrice <= 0 && !empty($sizeOptions)) {
            $basePrice = (float) min(array_column($sizeOptions, 'price'));
        }

        if ($newImageUrl !== null) {
            $pdo->prepare(
                'UPDATE menu_items SET name = ?, description = ?, price = ?, category = ?, image_url = ?, size_options = ?::jsonb, addon_options = ?::jsonb WHERE id = ?'
            )->execute([
                trim($_POST['name']),
                trim($_POST['description'] ?? '') ?: null,
                $basePrice,
                in_array($_POST['category'] ?? '', ['food', 'drink', 'extra'], true) ? $_POST['category'] : 'food',
                $newImageUrl,
                json_encode($sizeOptions),
                json_encode($addonOptions),
                $_POST['item_id'],
            ]);
        } else {
            $pdo->prepare(
                'UPDATE menu_items SET name = ?, description = ?, price = ?, category = ?, size_options = ?::jsonb, addon_options = ?::jsonb WHERE id = ?'
            )->execute([
                trim($_POST['name']),
                trim($_POST['description'] ?? '') ?: null,
                $basePrice,
                in_array($_POST['category'] ?? '', ['food', 'drink', 'extra'], true) ? $_POST['category'] : 'food',
                json_encode($sizeOptions),
                json_encode($addonOptions),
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
    } elseif ($form === 'copy_menu_from_branch') {
        $targetId = trim($_POST['restaurant_id'] ?? '');
        $sourceId = trim($_POST['source_restaurant_id'] ?? '');
        if ($targetId !== '' && $sourceId !== '' && $targetId !== $sourceId) {
            $copyStmt = $pdo->prepare(
                "INSERT INTO menu_items (restaurant_id, name, description, price, category, is_featured, is_available, approval_status, image_url, size_options, addon_options)
                 SELECT ?, src.name, src.description, src.price, src.category, src.is_featured, src.is_available, 'approved', src.image_url, src.size_options, src.addon_options
                 FROM menu_items src
                 WHERE src.restaurant_id = ?
                   AND src.approval_status = 'approved'
                   AND NOT EXISTS (
                     SELECT 1 FROM menu_items dst
                     WHERE dst.restaurant_id = ? AND LOWER(dst.name) = LOWER(src.name)
                   )"
            );
            $copyStmt->execute([$targetId, $sourceId, $targetId]);
            $cnt = $copyStmt->rowCount();
            $message = $cnt > 0
                ? "Copied {$cnt} menu item(s) from the selected branch."
                : 'No new items to copy (all items already exist on this branch).';
        }
    } elseif ($form === 'delete_item') {
        $pdo->prepare('DELETE FROM menu_items WHERE id = ?')->execute([$_POST['item_id']]);
        $message = 'Item deleted.';
    }
}

$restaurants = $pdo->query(
    "SELECT r.id, r.name, s.name AS stop_name,
            (SELECT COUNT(*) FROM menu_items m WHERE m.restaurant_id = r.id AND m.approval_status = 'approved') AS menu_count
     FROM restaurants r JOIN stops s ON s.id = r.stop_id ORDER BY r.name, s.name"
)->fetchAll();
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
<p class="subtle" style="margin-bottom:20px;">Add, edit, feature, hide, or delete menu items for any restaurant. Configure optional meal sizes (Small / Medium / Large) and toppings/add-ons.</p>

<?php if ($message): ?><div class="card" style="border-color:<?= $messageIsError ? '#E8590C' : 'var(--yellow)' ?>;<?= $messageIsError ? ' color:#A33;' : '' ?>"><?= htmlspecialchars($message) ?></div><?php endif; ?>

<?php if (!$restaurants): ?>
  <div class="card">No restaurants yet — <a href="vendors.php">add a restaurant</a> first.</div>
<?php else: ?>

<div class="card">
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px;align-items:end;">
    <form method="get" style="display:flex;gap:10px;align-items:flex-end;">
      <div class="form-row" style="margin:0;flex:1;">
        <label>Restaurant</label>
        <select name="restaurant_id" onchange="this.form.submit()">
          <?php foreach ($restaurants as $r): ?>
            <option value="<?= $r['id'] ?>" <?= $r['id'] === $selectedRestaurantId ? 'selected' : '' ?>><?= htmlspecialchars($r['name'] . ' — ' . $r['stop_name'] . ' (' . (int) $r['menu_count'] . ')') ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </form>
    <form method="post" style="display:flex;gap:8px;align-items:flex-end;" onsubmit="return confirm('Copy all missing menu items from the selected branch into this restaurant?');">
      <input type="hidden" name="form" value="copy_menu_from_branch">
      <input type="hidden" name="restaurant_id" value="<?= htmlspecialchars($selectedRestaurantId) ?>">
      <div class="form-row" style="margin:0;flex:1;">
        <label>Copy Existing Menu From Another Branch</label>
        <select name="source_restaurant_id" required>
          <option value="">Choose branch...</option>
          <?php foreach ($restaurants as $r): ?>
            <?php if ($r['id'] !== $selectedRestaurantId && (int) $r['menu_count'] > 0): ?>
              <option value="<?= $r['id'] ?>"><?= htmlspecialchars($r['name'] . ' — ' . $r['stop_name'] . ' (' . (int) $r['menu_count'] . ' items)') ?></option>
            <?php endif; ?>
          <?php endforeach; ?>
        </select>
      </div>
      <button type="submit" class="btn btn-outline">Copy Menu</button>
    </form>
  </div>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Add a menu item</h2>
  <form method="post" enctype="multipart/form-data">
    <input type="hidden" name="form" value="new_item">
    <input type="hidden" name="restaurant_id" value="<?= htmlspecialchars($selectedRestaurantId) ?>">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;">
      <div class="form-row"><label>Name *</label><input type="text" name="name" required></div>
      <div class="form-row"><label>Base Price (ZMW) *</label><input type="number" name="price" step="0.01" min="0" required placeholder="e.g. 65.00"></div>
      <div class="form-row">
        <label>Category</label>
        <select name="category">
          <option value="food">Food</option>
          <option value="drink">Drink</option>
          <option value="extra">Extra (e.g. extra chips)</option>
        </select>
      </div>
      <div class="form-row"><label>Photo</label><input type="file" name="image" accept="image/png,image/jpeg,image/webp,image/gif"></div>
    </div>
    <div class="form-row"><label>Description</label><textarea name="description" rows="2"></textarea></div>

    <!-- Meal Sizes (Small / Medium / Large) -->
    <div style="background:var(--cream);border:1px solid var(--line);border-radius:10px;padding:12px 14px;margin-bottom:14px;">
      <label style="display:flex;align-items:center;gap:8px;margin:0;cursor:pointer;text-transform:none;font-weight:700;color:var(--blue-dark);">
        <input type="checkbox" name="enable_sizes" value="1" style="width:auto;" onchange="document.getElementById('new-sizes-fields').style.display=this.checked?'grid':'none';">
        Allow customers to choose sizes (Small / Medium / Large)
      </label>
      <div id="new-sizes-fields" style="display:none;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-top:12px;">
        <div class="form-row" style="margin:0;"><label>Small Price (ZMW)</label><input type="number" name="size_small_price" step="0.01" min="0" placeholder="e.g. 45.00"></div>
        <div class="form-row" style="margin:0;"><label>Medium Price (ZMW)</label><input type="number" name="size_medium_price" step="0.01" min="0" placeholder="e.g. 65.00"></div>
        <div class="form-row" style="margin:0;"><label>Large Price (ZMW)</label><input type="number" name="size_large_price" step="0.01" min="0" placeholder="e.g. 85.00"></div>
      </div>
    </div>

    <!-- Add-ons / Toppings -->
    <div style="background:var(--cream);border:1px solid var(--line);border-radius:10px;padding:12px 14px;margin-bottom:14px;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:8px;">
        <strong style="font-size:13px;color:var(--blue-dark);">Toppings / Add-ons (optional)</strong>
        <button type="button" class="btn btn-outline btn-sm" onclick="addAddonRow('new-addons-list')">+ Add Topping / Add-on</button>
      </div>
      <div id="new-addons-list" style="display:grid;gap:8px;"></div>
      <p class="subtle" style="margin:6px 0 0;font-size:12px;">Examples: Extra Cheese (K10), Bacon (K15), Chili Sauce (K5), Jalapenos (K5). Leave empty if none.</p>
    </div>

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
    <thead><tr><th>Photo</th><th>Name &amp; Options</th><th>Category</th><th>Price</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
      <?php foreach ($items as $i):
        $itemSizes  = parse_menu_option_list($i['size_options'] ?? []);
        $itemAddons = parse_menu_option_list($i['addon_options'] ?? []);
        $sizeMap = [];
        foreach ($itemSizes as $sz) { $sizeMap[strtolower($sz['name'])] = $sz['price']; }
      ?>
      <tr>
        <td>
          <?php if ($i['image_url']): ?>
            <img src="image.php?file=<?= rawurlencode(basename($i['image_url'])) ?>" alt="" style="width:44px;height:44px;object-fit:cover;border-radius:8px;">
          <?php else: ?>
            <div style="width:44px;height:44px;border-radius:8px;background:var(--yellow-soft);"></div>
          <?php endif; ?>
        </td>
        <td>
          <strong><?= htmlspecialchars($i['name']) ?></strong>
          <?php if (!empty($i['description'])): ?><br><span class="subtle"><?= htmlspecialchars($i['description']) ?></span><?php endif; ?>
          <?php if ($itemSizes): ?>
            <div style="margin-top:4px;font-size:12px;color:var(--blue-dark);">
              <strong>Sizes:</strong>
              <?= htmlspecialchars(implode(' · ', array_map(static fn($s) => $s['name'] . ' K' . number_format($s['price'], 2), $itemSizes))) ?>
            </div>
          <?php endif; ?>
          <?php if ($itemAddons): ?>
            <div style="margin-top:2px;font-size:12px;color:#9A3412;">
              <strong>Add-ons:</strong>
              <?= htmlspecialchars(implode(', ', array_map(static fn($a) => $a['name'] . ' (+K' . number_format($a['price'], 2) . ')', $itemAddons))) ?>
            </div>
          <?php endif; ?>
        </td>
        <td class="subtle" style="text-transform:capitalize;"><?= htmlspecialchars($i['category']) ?></td>
        <td>
          <?php if ($itemSizes): ?>
            <span class="subtle" style="font-size:11px;">From</span><br>
            K<?= number_format(menu_item_starting_price($i), 2) ?>
          <?php else: ?>
            K<?= number_format((float) $i['price'], 2) ?>
          <?php endif; ?>
        </td>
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
          <form method="post" enctype="multipart/form-data" style="padding:12px 0;">
            <input type="hidden" name="form" value="update_item">
            <input type="hidden" name="restaurant_id" value="<?= htmlspecialchars($selectedRestaurantId) ?>">
            <input type="hidden" name="item_id" value="<?= $i['id'] ?>">
            <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:12px;">
              <div class="form-row" style="margin:0;"><label>Name</label><input type="text" name="name" value="<?= htmlspecialchars($i['name']) ?>" required></div>
              <div class="form-row" style="margin:0;flex:1;min-width:180px;"><label>Description</label><input type="text" name="description" value="<?= htmlspecialchars($i['description'] ?? '') ?>"></div>
              <div class="form-row" style="margin:0;"><label>Base Price</label><input type="number" step="0.01" min="0" name="price" value="<?= htmlspecialchars($i['price']) ?>" style="width:95px;" required></div>
              <div class="form-row" style="margin:0;">
                <label>Category</label>
                <select name="category">
                  <option value="food" <?= $i['category'] === 'food' ? 'selected' : '' ?>>Food</option>
                  <option value="drink" <?= $i['category'] === 'drink' ? 'selected' : '' ?>>Drink</option>
                  <option value="extra" <?= $i['category'] === 'extra' ? 'selected' : '' ?>>Extra</option>
                </select>
              </div>
              <div class="form-row" style="margin:0;"><label>New Photo (optional)</label><input type="file" name="image" accept="image/png,image/jpeg,image/webp,image/gif"></div>
            </div>

            <div style="background:#fff;border:1px solid var(--line);border-radius:10px;padding:10px 12px;margin-bottom:10px;">
              <label style="display:flex;align-items:center;gap:8px;margin:0;cursor:pointer;text-transform:none;font-weight:700;color:var(--blue-dark);">
                <input type="checkbox" name="enable_sizes" value="1" <?= $itemSizes ? 'checked' : '' ?> style="width:auto;" onchange="document.getElementById('edit-sizes-<?= $i['id'] ?>').style.display=this.checked?'grid':'none';">
                Allow sizes (Small / Medium / Large)
              </label>
              <div id="edit-sizes-<?= $i['id'] ?>" style="display:<?= $itemSizes ? 'grid' : 'none' ?>;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:8px;margin-top:10px;">
                <div class="form-row" style="margin:0;"><label>Small (ZMW)</label><input type="number" name="size_small_price" step="0.01" min="0" value="<?= isset($sizeMap['small']) ? htmlspecialchars((string) $sizeMap['small']) : '' ?>"></div>
                <div class="form-row" style="margin:0;"><label>Medium (ZMW)</label><input type="number" name="size_medium_price" step="0.01" min="0" value="<?= isset($sizeMap['medium']) ? htmlspecialchars((string) $sizeMap['medium']) : '' ?>"></div>
                <div class="form-row" style="margin:0;"><label>Large (ZMW)</label><input type="number" name="size_large_price" step="0.01" min="0" value="<?= isset($sizeMap['large']) ? htmlspecialchars((string) $sizeMap['large']) : '' ?>"></div>
              </div>
            </div>

            <div style="background:#fff;border:1px solid var(--line);border-radius:10px;padding:10px 12px;margin-bottom:10px;">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:8px;">
                <strong style="font-size:13px;color:var(--blue-dark);">Toppings / Add-ons</strong>
                <button type="button" class="btn btn-outline btn-sm" onclick="addAddonRow('edit-addons-<?= $i['id'] ?>')">+ Add Topping / Add-on</button>
              </div>
              <div id="edit-addons-<?= $i['id'] ?>" style="display:grid;gap:8px;">
                <?php foreach ($itemAddons as $ad): ?>
                  <div class="addon-row" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <input type="text" name="addon_name[]" value="<?= htmlspecialchars($ad['name']) ?>" placeholder="Topping / Add-on name" style="flex:1;min-width:160px;">
                    <input type="number" name="addon_price[]" step="0.01" min="0" value="<?= htmlspecialchars((string) $ad['price']) ?>" placeholder="Price (ZMW)" style="width:120px;">
                    <button type="button" class="btn btn-outline btn-sm" onclick="this.parentElement.remove()">&times;</button>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>

            <button type="submit" class="btn">Save Changes</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$items): ?><tr><td colspan="6" class="subtle">No items yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<script>
function addAddonRow(containerId) {
  const box = document.getElementById(containerId);
  if (!box) return;
  const row = document.createElement('div');
  row.className = 'addon-row';
  row.style.cssText = 'display:flex;gap:8px;align-items:center;flex-wrap:wrap;';
  row.innerHTML =
    '<input type="text" name="addon_name[]" placeholder="Topping / Add-on name (e.g. Extra Cheese)" style="flex:1;min-width:160px;">' +
    '<input type="number" name="addon_price[]" step="0.01" min="0" value="0" placeholder="Price (ZMW)" style="width:120px;">' +
    '<button type="button" class="btn btn-outline btn-sm" onclick="this.parentElement.remove()">&times;</button>';
  box.appendChild(row);
}
</script>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
