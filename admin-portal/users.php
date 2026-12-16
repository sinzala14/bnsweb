<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();
$pdo = admin_db();

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form'] ?? '') === 'toggle_frozen') {
    $pdo->prepare('UPDATE users SET is_frozen = NOT is_frozen WHERE id = ?')->execute([$_POST['user_id']]);
    $message = 'Account status updated.';
}

$roleFilter = $_GET['role'] ?? 'traveler';
$stmt = $pdo->prepare('SELECT id, full_name, email, phone, role, is_frozen, created_at FROM users WHERE role = ? ORDER BY created_at DESC LIMIT 200');
$stmt->execute([$roleFilter]);
$users = $stmt->fetchAll();

$pageTitle = 'Users â€” BusNstay Admin';
$active = 'users';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Users</h1></div>
<p class="subtle" style="margin-bottom:20px;">Freeze an account to immediately block it from logging in or placing orders.</p>

<?php if ($message): ?><div class="card" style="border-color:var(--yellow);"><?= htmlspecialchars($message) ?></div><?php endif; ?>

<div style="margin-bottom:20px;">
  <a href="users.php?role=traveler" class="btn <?= $roleFilter === 'traveler' ? '' : 'btn-outline' ?>" style="margin-right:6px;">Travelers</a>
  <a href="users.php?role=vendor" class="btn <?= $roleFilter === 'vendor' ? '' : 'btn-outline' ?>">Vendors</a>
</div>

<div class="card">
  <table>
    <thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Joined</th><th>Status</th><th></th></tr></thead>
    <tbody>
      <?php foreach ($users as $u): ?>
      <tr>
        <td><?= htmlspecialchars($u['full_name']) ?></td>
        <td><?= htmlspecialchars($u['email'] ?? 'â€”') ?></td>
        <td><?= htmlspecialchars($u['phone']) ?></td>
        <td class="subtle"><?= date('d M Y', strtotime($u['created_at'])) ?></td>
        <td><span class="badge badge-<?= $u['is_frozen'] ? 'cancelled' : 'picked_up' ?>"><?= $u['is_frozen'] ? 'Frozen' : 'Active' ?></span></td>
        <td>
          <form method="post" style="margin:0;">
            <input type="hidden" name="form" value="toggle_frozen">
            <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
            <button type="submit" class="btn btn-outline" style="padding:4px 10px;font-size:12px;"><?= $u['is_frozen'] ? 'Unfreeze' : 'Freeze' ?></button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$users): ?><tr><td colspan="6" class="subtle">No users yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
