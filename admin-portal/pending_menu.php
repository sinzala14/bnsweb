<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();
$pdo = admin_db();
$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = $_POST['item_id'] ?? '';
    if (($_POST['action'] ?? '') === 'approve') {
        $stmt = $pdo->prepare("UPDATE menu_items SET approval_status = 'approved', rejection_reason = NULL WHERE id = ? AND approval_status = 'pending'");
        $stmt->execute([$id]);
        $message = $stmt->rowCount() ? 'Menu item approved and published.' : 'That pending item could not be found.';
    } elseif (($_POST['action'] ?? '') === 'reject') {
        $stmt = $pdo->prepare("UPDATE menu_items SET approval_status = 'rejected', rejection_reason = ? WHERE id = ? AND approval_status = 'pending'");
        $stmt->execute([trim($_POST['reason'] ?? '') ?: null, $id]);
        $message = $stmt->rowCount() ? 'Menu item rejected.' : 'That pending item could not be found.';
    }
}
$items = $pdo->query(
    "SELECT m.*, r.name AS restaurant_name, u.full_name AS owner_name, u.email AS owner_email, u.phone AS owner_phone
     FROM menu_items m JOIN restaurants r ON r.id = m.restaurant_id JOIN users u ON u.id = r.owner_user_id
     WHERE m.approval_status = 'pending' ORDER BY m.created_at ASC"
)->fetchAll();
$pageTitle = 'Pending Menu Items â€” BusNstay Admin';
$active = 'pending_menu';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Pending Menu Items</h1></div>
<p class="subtle" style="margin-bottom:20px;">Review each vendor submission and its photo before publishing it to travelers. Contact the restaurant by email or phone if you need clarification.</p>
<?php if ($message): ?><div class="card" style="border-color:var(--yellow);margin-bottom:16px;"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<?php if (!$items): ?><div class="card subtle">No menu items are waiting for review.</div><?php endif; ?>
<?php foreach ($items as $item): ?>
<div class="card" style="display:grid;grid-template-columns:150px 1fr;gap:18px;align-items:start;">
  <?php if ($item['image_url']): ?><img src="image.php?file=<?= rawurlencode(basename($item['image_url'])) ?>" alt="<?= htmlspecialchars($item['name']) ?>" style="width:150px;height:150px;object-fit:cover;border-radius:12px;"><?php endif; ?>
  <div>
    <h2 style="margin:0;font-size:18px;"><?= htmlspecialchars($item['name']) ?> <span class="subtle" style="font-size:14px;">K<?= number_format((float)$item['price'], 2) ?></span></h2>
    <p class="subtle" style="margin:6px 0 12px;"><?= htmlspecialchars($item['description'] ?: 'No description') ?> Â· <?= htmlspecialchars(ucfirst($item['category'])) ?></p>
    <table style="margin-bottom:14px;">
      <tr><td class="subtle">Restaurant</td><td><?= htmlspecialchars($item['restaurant_name']) ?></td></tr>
      <tr><td class="subtle">Contact</td><td><?= htmlspecialchars($item['owner_name']) ?> Â· <a href="mailto:<?= htmlspecialchars($item['owner_email']) ?>"><?= htmlspecialchars($item['owner_email']) ?></a> Â· <a href="tel:<?= htmlspecialchars($item['owner_phone']) ?>"><?= htmlspecialchars($item['owner_phone']) ?></a></td></tr>
      <tr><td class="subtle">Submitted</td><td><?= date('d M Y, H:i', strtotime($item['created_at'])) ?></td></tr>
    </table>
    <div style="display:flex;gap:10px;">
      <form method="post"><input type="hidden" name="action" value="approve"><input type="hidden" name="item_id" value="<?= htmlspecialchars($item['id']) ?>"><button class="btn" type="submit">Approve &amp; publish</button></form>
      <form method="post" style="display:flex;gap:8px;flex:1;"><input type="hidden" name="action" value="reject"><input type="hidden" name="item_id" value="<?= htmlspecialchars($item['id']) ?>"><input name="reason" placeholder="Reason (optional)" style="flex:1;"><button class="btn btn-outline" type="submit">Decline</button></form>
    </div>
  </div>
</div>
<?php endforeach; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
