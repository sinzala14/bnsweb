<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();
$pdo = admin_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form'] ?? '') === 'resolve') {
    $pdo->prepare("UPDATE reports SET status = 'resolved' WHERE id = ?")->execute([$_POST['report_id']]);
}

$statusFilter = $_GET['status'] ?? 'open';
$stmt = $pdo->prepare(
    "SELECT rp.id, rp.role, rp.subject, rp.message, rp.status, rp.created_at, u.full_name, u.email
     FROM reports rp JOIN users u ON u.id = rp.user_id
     WHERE rp.status = ? ORDER BY rp.created_at DESC"
);
$stmt->execute([$statusFilter]);
$reports = $stmt->fetchAll();

$pageTitle = 'Reports — BusNstay | Admin';
$active = 'reports';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Reports</h1></div>
<p class="subtle" style="margin-bottom:20px;">Problems flagged by travelers or vendors from their Profile screen.</p>

<div class="filter-pills">
  <a href="reports.php?status=open" class="btn <?= $statusFilter === 'open' ? '' : 'btn-outline' ?> btn-sm">Open</a>
  <a href="reports.php?status=resolved" class="btn <?= $statusFilter === 'resolved' ? '' : 'btn-outline' ?>">Resolved</a>
</div>

<?php foreach ($reports as $r): ?>
<div class="card">
  <div class="page-header" style="margin-bottom:6px;">
    <h2 style="margin:0;font-size:15px;"><?= htmlspecialchars($r['subject']) ?></h2>
    <span class="badge badge-<?= $r['role'] === 'agent' ? 'preparing' : ($r['role'] === 'vendor' ? 'ready' : 'confirmed') ?>"><?= ucfirst($r['role']) ?></span>
  </div>
  <p class="subtle" style="margin:0 0 10px;"><?= htmlspecialchars($r['full_name']) ?> (<?= htmlspecialchars($r['email']) ?>) &bull; <?= date('d M Y, H:i', strtotime($r['created_at'])) ?></p>
  <p style="margin:0 0 14px;"><?= nl2br(htmlspecialchars($r['message'])) ?></p>
  <?php if ($statusFilter === 'open'): ?>
  <form method="post"><input type="hidden" name="form" value="resolve"><input type="hidden" name="report_id" value="<?= $r['id'] ?>">
    <button type="submit" class="btn btn-outline">Mark resolved</button>
  </form>
  <?php endif; ?>
</div>
<?php endforeach; ?>
<?php if (!$reports): ?><div class="card subtle">No <?= $statusFilter ?> reports.</div><?php endif; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
