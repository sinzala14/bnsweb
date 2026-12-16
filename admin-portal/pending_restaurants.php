<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();
$pdo = admin_db();

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') === 'approve') {
        $pdo->prepare("UPDATE restaurants SET approval_status = 'approved', rejection_reason = NULL WHERE id = ?")
            ->execute([$_POST['restaurant_id']]);
        $message = 'Restaurant approved â€” it\'s now live for travelers.';
    } elseif (($_POST['action'] ?? '') === 'reject') {
        $pdo->prepare("UPDATE restaurants SET approval_status = 'rejected', rejection_reason = ? WHERE id = ?")
            ->execute([$_POST['reason'] ?: null, $_POST['restaurant_id']]);
        $message = 'Restaurant rejected.';
    }
}

$pending = $pdo->query(
    "SELECT r.id, r.name, r.description, r.created_at, s.name AS stop_name, u.full_name AS owner_name, u.email AS owner_email, u.phone AS owner_phone
     FROM restaurants r JOIN stops s ON s.id = r.stop_id JOIN users u ON u.id = r.owner_user_id
     WHERE r.approval_status = 'pending' ORDER BY r.created_at ASC"
)->fetchAll();

$pageTitle = 'Pending Restaurants â€” BusNstay Admin';
$active = 'pending';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Pending Restaurants</h1></div>
<p class="subtle" style="margin-bottom:20px;">Restaurants that self-registered through the vendor app, waiting for your review.</p>

<?php if ($message): ?><div class="card" style="border-color:var(--yellow);"><?= htmlspecialchars($message) ?></div><?php endif; ?>

<?php if (!$pending): ?>
  <div class="card subtle">No pending restaurants right now.</div>
<?php endif; ?>

<?php foreach ($pending as $r): ?>
<div class="card">
  <h2 style="margin-top:0;font-size:16px;"><?= htmlspecialchars($r['name']) ?></h2>
  <p class="subtle" style="margin:4px 0 12px;"><?= htmlspecialchars($r['description'] ?? 'No description provided.') ?></p>
  <table style="margin-bottom:14px;">
    <tr><td class="subtle" style="width:120px;">Stop</td><td><?= htmlspecialchars($r['stop_name']) ?></td></tr>
    <tr><td class="subtle">Owner</td><td><?= htmlspecialchars($r['owner_name']) ?></td></tr>
    <tr><td class="subtle">Email</td><td><a href="mailto:<?= htmlspecialchars($r['owner_email']) ?>"><?= htmlspecialchars($r['owner_email']) ?></a></td></tr>
    <tr><td class="subtle">Phone</td><td><a href="tel:<?= htmlspecialchars($r['owner_phone']) ?>"><?= htmlspecialchars($r['owner_phone']) ?></a></td></tr>
    <tr><td class="subtle">Submitted</td><td><?= date('d M Y, H:i', strtotime($r['created_at'])) ?></td></tr>
  </table>
  <div style="display:flex;gap:10px;">
    <form method="post"><input type="hidden" name="action" value="approve"><input type="hidden" name="restaurant_id" value="<?= $r['id'] ?>">
      <button type="submit" class="btn">Approve</button>
    </form>
    <form method="post" style="display:flex;gap:8px;align-items:center;flex:1;">
      <input type="hidden" name="action" value="reject"><input type="hidden" name="restaurant_id" value="<?= $r['id'] ?>">
      <input type="text" name="reason" placeholder="Reason (optional)" style="flex:1;">
      <button type="submit" class="btn btn-outline">Reject</button>
    </form>
  </div>
</div>
<?php endforeach; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
