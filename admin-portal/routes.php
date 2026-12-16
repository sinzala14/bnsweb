<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login();
$pdo = admin_db();

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['form'] ?? '') === 'new_route') {
        $pdo->prepare('INSERT INTO routes (name, origin, destination) VALUES (?, ?, ?)')
            ->execute([$_POST['name'], $_POST['origin'], $_POST['destination']]);
        $message = 'Route added.';
    } elseif (($_POST['form'] ?? '') === 'new_stop') {
        // GOOGLE MAPS PLACEHOLDER: geocode $_POST['stop_name'] into lat/lng automatically
        // instead of requiring manual coordinate entry below.
        $pdo->prepare('INSERT INTO stops (route_id, name, sequence_no, latitude, longitude) VALUES (?, ?, ?, ?, ?)')
            ->execute([$_POST['route_id'], $_POST['stop_name'], $_POST['sequence_no'], $_POST['latitude'] ?: 0, $_POST['longitude'] ?: 0]);
        $message = 'Stop added.';
    }
}

$routes = $pdo->query('SELECT * FROM routes ORDER BY name')->fetchAll();
foreach ($routes as &$r) {
    $s = $pdo->prepare('SELECT * FROM stops WHERE route_id = ? ORDER BY sequence_no');
    $s->execute([$r['id']]);
    $r['stops'] = $s->fetchAll();
}

$pageTitle = 'Routes & Stops â€” BusNstay Admin';
$active = 'routes';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Routes &amp; Stops</h1></div>
<p class="subtle" style="margin-bottom:24px;">Manage the Livingstoneâ€“Lusaka corridor, and add new routes as coverage grows.</p>

<?php if ($message): ?><div class="card" style="border-color:var(--yellow);"><?= htmlspecialchars($message) ?></div><?php endif; ?>

<?php foreach ($routes as $r): ?>
<div class="card">
  <h2 style="margin-top:0;font-size:16px;"><?= htmlspecialchars($r['name']) ?></h2>
  <div class="route-strip">
    <?php foreach ($r['stops'] as $i => $stop): ?>
      <?php if ($i > 0): ?><div class="seg"></div><?php endif; ?>
      <div class="stop"><div class="dot"></div><span class="label"><?= htmlspecialchars($stop['name']) ?></span></div>
    <?php endforeach; ?>
    <?php if (!$r['stops']): ?><span class="subtle">No stops added yet.</span><?php endif; ?>
  </div>

  <form method="post" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
    <input type="hidden" name="form" value="new_stop">
    <input type="hidden" name="route_id" value="<?= $r['id'] ?>">
    <div class="form-row" style="margin:0;"><label>Stop name</label><input type="text" name="stop_name" required></div>
    <div class="form-row" style="margin:0;"><label>Order (1,2,3â€¦)</label><input type="number" name="sequence_no" value="<?= count($r['stops']) + 1 ?>" style="width:80px;"></div>
    <div class="form-row" style="margin:0;"><label>Latitude</label><input type="text" name="latitude" placeholder="-15.42" style="width:110px;"></div>
    <div class="form-row" style="margin:0;"><label>Longitude</label><input type="text" name="longitude" placeholder="28.28" style="width:110px;"></div>
    <button type="submit" class="btn btn-outline">Add stop</button>
  </form>
</div>
<?php endforeach; ?>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Add a new route</h2>
  <form method="post">
    <input type="hidden" name="form" value="new_route">
    <div class="form-row"><label>Route name</label><input type="text" name="name" placeholder="e.g. Kitwe - Lusaka" required></div>
    <div class="form-row"><label>Origin</label><input type="text" name="origin" required></div>
    <div class="form-row"><label>Destination</label><input type="text" name="destination" required></div>
    <button type="submit" class="btn">Add route</button>
  </form>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
