<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../backend/includes/integrations.php';
admin_require_login();
$pdo = admin_db();

$message = '';
$error = '';

/** Parses a coordinate typed by an admin ("-15.42" or "-15,42"); returns null if invalid. */
function parse_coordinate(string $raw, float $min, float $max): ?float {
    $raw = str_replace(',', '.', trim($raw));
    if ($raw === '' || !is_numeric($raw)) {
        return null;
    }
    $value = (float) $raw;
    return ($value < $min || $value > $max) ? null : $value;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $form = $_POST['form'] ?? '';
        if ($form === 'new_route') {
            $name = trim($_POST['name'] ?? '');
            $origin = trim($_POST['origin'] ?? '');
            $destination = trim($_POST['destination'] ?? '');
            if ($name === '' || $origin === '' || $destination === '') {
                $error = 'Route name, origin and destination are all required.';
            } else {
                $pdo->prepare('INSERT INTO routes (name, origin, destination) VALUES (?, ?, ?)')
                    ->execute([$name, $origin, $destination]);
                $message = 'Route added.';
            }
        } elseif ($form === 'new_stop') {
            $routeId  = trim($_POST['route_id'] ?? '');
            $stopName = trim($_POST['stop_name'] ?? '');
            $latRaw   = trim((string) ($_POST['latitude'] ?? ''));
            $lngRaw   = trim((string) ($_POST['longitude'] ?? ''));
            $distRaw  = trim((string) ($_POST['distance_km'] ?? ''));

            // Allow pasting "lat, lng" into the latitude box
            if ($latRaw !== '' && $lngRaw === '' && str_contains($latRaw, ',')) {
                $parts = array_map('trim', explode(',', $latRaw, 2));
                $latRaw = $parts[0] ?? '';
                $lngRaw = $parts[1] ?? '';
            }

            $lat = $latRaw !== '' ? parse_coordinate($latRaw, -90, 90) : null;
            $lng = $lngRaw !== '' ? parse_coordinate($lngRaw, -180, 180) : null;

            $routeCheck = $pdo->prepare('SELECT COUNT(*) FROM routes WHERE id::text = ?');
            $routeCheck->execute([$routeId]);

            if ((int) $routeCheck->fetchColumn() === 0) {
                $error = 'That route no longer exists. Refresh the page and try again.';
            } elseif ($stopName === '') {
                $error = 'Stop name is required.';
            } else {
                // Auto-geocode stop name in Zambia when latitude/longitude are omitted
                $geoSource = '';
                if ($lat === null || $lng === null || ($lat == 0 && $lng == 0)) {
                    $geo = geocode_place_in_zambia($stopName);
                    if ($geo) {
                        $lat = $geo['lat'];
                        $lng = $geo['lng'];
                        $geoSource = ' (coordinates auto-detected)';
                    }
                }

                if ($lat === null || $lng === null || ($lat == 0 && $lng == 0)) {
                    $error = 'Could not auto-detect coordinates for "' . $stopName . '". Please enter Latitude and Longitude (e.g. -16.81 and 26.98).';
                } else {
                    $countStmt = $pdo->prepare('SELECT COALESCE(MAX(sequence_no), 0) FROM stops WHERE route_id = ?');
                    $countStmt->execute([$routeId]);
                    $nextSeq = (int) $countStmt->fetchColumn() + 1;

                    $seqRaw = trim((string) ($_POST['sequence_no'] ?? ''));
                    $seq = ctype_digit($seqRaw) && (int) $seqRaw > 0 ? min((int) $seqRaw, $nextSeq) : $nextSeq;

                    $pdo->beginTransaction();
                    // Two-step shift avoids PostgreSQL unique constraint collisions on (route_id, sequence_no)
                    $pdo->prepare('UPDATE stops SET sequence_no = sequence_no + 100000 WHERE route_id = ? AND sequence_no >= ?')
                        ->execute([$routeId, $seq]);
                    $pdo->prepare('UPDATE stops SET sequence_no = sequence_no - 99999 WHERE route_id = ? AND sequence_no >= 100000')
                        ->execute([$routeId]);

                    $ins = $pdo->prepare('INSERT INTO stops (route_id, name, sequence_no, latitude, longitude) VALUES (?, ?, ?, ?, ?) RETURNING id');
                    $ins->execute([$routeId, $stopName, $seq, $lat, $lng]);
                    $newStopId = (string) $ins->fetchColumn();

                    // Also record road distance from Livingstone in route_distances so ETA works immediately
                    $distKm = ($distRaw !== '' && is_numeric($distRaw) && (float) $distRaw >= 0)
                        ? round((float) $distRaw, 1)
                        : round(haversine_km(-17.8419, 25.8543, $lat, $lng) * 1.18, 1);
                    if ($newStopId !== '' && strtolower($stopName) !== 'livingstone') {
                        try {
                            $pdo->prepare(
                                'INSERT INTO route_distances (stop_id, distance_km) VALUES (?, ?)
                                 ON CONFLICT (stop_id) DO UPDATE SET distance_km = EXCLUDED.distance_km'
                            )->execute([$newStopId, $distKm]);
                        } catch (Throwable $e) {
                            // Ignore if route_distances table not present
                        }
                    }

                    $pdo->commit();
                    $message = 'Stop "' . $stopName . '" added at position ' . $seq . $geoSource . '.';
                }
            }
        } elseif ($form === 'delete_stop') {
            $stopId = trim($_POST['stop_id'] ?? '');
            if ($stopId !== '') {
                try {
                    $pdo->prepare('DELETE FROM stops WHERE id = ?')->execute([$stopId]);
                    $message = 'Stop deleted.';
                } catch (PDOException $e) {
                    $error = 'Cannot delete this stop because restaurants or orders are still linked to it.';
                }
            }
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('routes.php save failed: ' . $e->getMessage());
        $error = 'Could not save: ' . $e->getMessage();
    }
}

$routes = $pdo->query('SELECT * FROM routes ORDER BY name')->fetchAll();
foreach ($routes as &$r) {
    $s = $pdo->prepare(
        'SELECT s.*, rd.distance_km
         FROM stops s
         LEFT JOIN route_distances rd ON rd.stop_id = s.id
         WHERE s.route_id = ?
         ORDER BY s.sequence_no, s.name'
    );
    $s->execute([$r['id']]);
    $r['stops'] = $s->fetchAll();
}
unset($r);

$pageTitle = 'Routes & Stops — BusNstay | Admin';
$active = 'routes';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Routes &amp; Stops</h1></div>
<p class="subtle" style="margin-bottom:24px;">Manage the Livingstone–Lusaka corridor, and add new stops or routes as coverage grows. Leave Latitude &amp; Longitude blank to auto-detect coordinates for any Zambian town.</p>

<?php if ($message): ?><div class="card" style="border-color:var(--yellow);font-weight:600;"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="card" style="border-color:#DC2626;color:#B91C1C;font-weight:600;"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<?php foreach ($routes as $r): ?>
<div class="card">
  <h2 style="margin-top:0;font-size:16px;"><?= htmlspecialchars($r['name']) ?></h2>
  <div class="route-strip">
    <?php foreach ($r['stops'] as $i => $stop): ?>
      <?php if ($i > 0): ?><div class="seg"></div><?php endif; ?>
      <div class="stop">
        <div class="dot"></div>
        <span class="label"><?= htmlspecialchars($stop['name']) ?></span>
      </div>
    <?php endforeach; ?>
    <?php if (!$r['stops']): ?><span class="subtle">No stops added yet.</span><?php endif; ?>
  </div>

  <?php if ($r['stops']): ?>
    <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px;">
      <?php foreach ($r['stops'] as $stop): ?>
        <div style="display:inline-flex;align-items:center;gap:6px;background:var(--cream);border:1px solid var(--line);border-radius:999px;padding:4px 10px;font-size:12px;">
          <strong>#<?= (int) $stop['sequence_no'] ?> <?= htmlspecialchars($stop['name']) ?></strong>
          <span class="subtle"><?= $stop['distance_km'] !== null ? ((float) $stop['distance_km'] . ' km') : '' ?></span>
          <form method="post" style="display:inline;margin:0;" onsubmit="return confirm('Delete stop <?= htmlspecialchars($stop['name'], ENT_QUOTES) ?>?');">
            <input type="hidden" name="form" value="delete_stop">
            <input type="hidden" name="stop_id" value="<?= $stop['id'] ?>">
            <button type="submit" title="Delete stop" style="background:none;border:none;color:#DC2626;font-weight:800;cursor:pointer;padding:0 2px;">&times;</button>
          </form>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <form method="post" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
    <input type="hidden" name="form" value="new_stop">
    <input type="hidden" name="route_id" value="<?= $r['id'] ?>">
    <div class="form-row" style="margin:0;"><label>Stop name *</label><input type="text" name="stop_name" placeholder="e.g. Kalomo" required></div>
    <div class="form-row" style="margin:0;"><label>Order</label><input type="number" name="sequence_no" min="1" value="<?= count($r['stops']) + 1 ?>" style="width:75px;"></div>
    <div class="form-row" style="margin:0;"><label>Lat (optional)</label><input type="text" name="latitude" placeholder="Auto" inputmode="decimal" style="width:105px;"></div>
    <div class="form-row" style="margin:0;"><label>Lng (optional)</label><input type="text" name="longitude" placeholder="Auto" inputmode="decimal" style="width:105px;"></div>
    <div class="form-row" style="margin:0;"><label>Km from L/stone (opt)</label><input type="number" step="0.1" min="0" name="distance_km" placeholder="Auto" style="width:115px;"></div>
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
